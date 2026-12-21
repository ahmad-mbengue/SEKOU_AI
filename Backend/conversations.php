<?php
require __DIR__ . '/bootstrap.php';

$uid = require_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input  = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $_GET['action'] ?? ($input['action'] ?? '');
    $convId = $input['conversation_id'] ?? '';

    if (!valid_conversation_id($convId)) {
        fail(400, 'Identifiant de conversation invalide.');
    }

    if ($action === 'delete') {
        $st = db()->prepare('DELETE FROM conversations WHERE id = ? AND user_id = ?');
        $st->execute([$convId, $uid]);
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'rename') {
        $title = trim($input['title'] ?? '');
        if ($title === '') {
            fail(400, 'Le titre ne peut pas être vide.');
        }
        $st = db()->prepare('UPDATE conversations SET title = ? WHERE id = ? AND user_id = ?');
        $st->execute([mb_substr($title, 0, 100), $convId, $uid]);
        echo json_encode(['ok' => true, 'title' => $title], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'truncate_from') {
        $fromId = (int) ($input['from_message_id'] ?? 0);
        if ($fromId <= 0) {
            fail(400, 'Identifiant de message invalide.');
        }
        if (check_access($convId, $uid)) {
            $pdo = db();
            $st = $pdo->prepare('DELETE FROM messages WHERE conversation_id = ? AND id >= ?');
            $st->execute([$convId, $fromId]);
            try {
                $pdo->prepare(
                    "UPDATE conversations
                     SET pending_question = '',
                         pending_options = '[]'::jsonb,
                         summary = CASE WHEN summary_up_to_msg_id >= ? THEN '' ELSE summary END,
                         summary_up_to_msg_id = CASE WHEN summary_up_to_msg_id >= ? THEN 0 ELSE summary_up_to_msg_id END,
                         active_topic = CASE WHEN summary_up_to_msg_id >= ? THEN '' ELSE active_topic END,
                         key_facts = CASE WHEN summary_up_to_msg_id >= ? THEN '[]'::jsonb ELSE key_facts END
                     WHERE id = ? AND user_id = ?"
                )->execute([$fromId, $fromId, $fromId, $fromId, $convId, $uid]);
            } catch (Throwable $e) {
                error_log('Conversation truncate state reset ignored: ' . $e->getMessage());
            }
        }
        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    fail(400, 'Action non reconnue.');
}

// Galerie des images générées par l'utilisateur (strictement isolée par user_id)
if (($_GET['action'] ?? '') === 'images') {
    $stImg = db()->prepare("
        SELECT m.id, m.conversation_id, c.title AS conversation_title, m.content,
               CAST(m.created_at AS timestamp(0)) AS created_at
        FROM messages m
        JOIN conversations c ON c.id = m.conversation_id
        WHERE c.user_id = ?
          AND m.role = 'assistant'
          AND position('[[SEKOU_RENDERED_IMAGE:' IN m.content) > 0
        ORDER BY m.id DESC
        LIMIT 30
    ");
    $stImg->execute([$uid]);
    $images = [];
    foreach ($stImg->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (preg_match_all('/\[\[SEKOU_RENDERED_IMAGE:([^|\]]+)\|([^|\]]*)\|([^\]]+)\]\]/', (string) $row['content'], $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $images[] = [
                    'message_id'         => (int) $row['id'],
                    'conversation_id'    => (string) $row['conversation_id'],
                    'conversation_title' => (string) ($row['conversation_title'] ?: 'Discussion'),
                    'mime'               => trim($m[1]),
                    'title'              => trim($m[2]) ?: 'Image générée',
                    'data'               => trim($m[3]),
                    'created_at'         => (string) $row['created_at'],
                ];
                if (count($images) >= 30) {
                    break 2;
                }
            }
        }
    }
    echo json_encode(['images' => $images], JSON_UNESCAPED_UNICODE);
    exit;
}

// Seulement TES conversations, la plus récente en premier
$st = db()->prepare("
    SELECT c.id AS conversation_id,
        c.title,
        CAST(c.updated_at AS timestamp(0)) AS last_at,
        (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS nb
    FROM conversations c
    WHERE c.user_id = ?
    ORDER BY c.updated_at DESC
    LIMIT 50
");
$st->execute([$uid]);

echo json_encode(['conversations' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
