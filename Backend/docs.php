<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/rag.php';

$allowedCategories = ['reglement', 'cours', 'emploi_du_temps', 'examens', 'vie_esp', 'autre'];
$allowedDepartments = ['Genie Informatique', 'ESP'];
$allowedLevels = ['2A', 'Tous'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $uid = require_user();
    $user = get_user_record($uid);
    if (!$user) {
        fail(401, 'Non connecté.');
    }

    $action = $_GET['action'] ?? 'list';
    if ($action === 'search') {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            echo json_encode(['matches' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $matches = rag_search(
            $q,
            $user['department'] ?? ($config['esp_department'] ?? 'Genie Informatique'),
            $user['level'] ?? ($config['esp_level'] ?? '2A'),
            5
        );
        echo json_encode(['matches' => $matches], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $st = db()->query("
            SELECT d.id, d.title, d.category, d.department, d.level, d.source_info,
                   LEFT(d.raw_content, 180) AS excerpt,
                   CAST(d.updated_at AS timestamp(0)) AS updated_at,
                   (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id) AS chunk_count
            FROM knowledge_documents d
            WHERE d.is_active = TRUE
            ORDER BY d.updated_at DESC, d.id DESC
            LIMIT 100
        ");
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Docs list error: ' . $e->getMessage());
        $docs = [];
    }

    $canManage = is_doc_manager($user);
    $stats = null;
    if ($canManage) {
        try {
            $stStats = db()->query("
                SELECT
                    COUNT(*)::int AS total_requests,
                    COUNT(*) FILTER (WHERE cache_hit = TRUE)::int AS cache_hits,
                    COUNT(*) FILTER (WHERE route_tier = 'lite')::int AS lite_requests,
                    COUNT(*) FILTER (WHERE route_tier = 'flash')::int AS flash_requests,
                    COALESCE(ROUND(AVG(latency_ms))::int, 0) AS avg_latency_ms
                FROM chat_logs
                WHERE created_at > CURRENT_TIMESTAMP - INTERVAL '30 days'
            ");
            $stats = $stStats->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $stats = null;
        }
    }

    echo json_encode([
        'documents'       => $docs,
        'can_manage_docs' => $canManage,
        'stats'           => $stats,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

$manager = require_doc_manager();
$input   = json_decode(file_get_contents('php://input'), true) ?: [];
$action  = $_GET['action'] ?? ($input['action'] ?? '');

if ($action === 'create') {
    $title      = trim((string) ($input['title'] ?? ''));
    $category   = trim((string) ($input['category'] ?? 'cours'));
    $department = trim((string) ($input['department'] ?? 'Genie Informatique'));
    $level      = trim((string) ($input['level'] ?? '2A'));
    $sourceInfo = trim((string) ($input['source_info'] ?? ''));
    $content    = trim((string) ($input['content'] ?? ''));

    if ($title === '' || $content === '') {
        fail(400, 'Le titre et le contenu sont obligatoires.');
    }
    if (mb_strlen($content) > 250000) {
        fail(413, 'Document texte trop volumineux (max 250 000 caractères).');
    }
    if (!in_array($category, $allowedCategories, true)) {
        $category = 'autre';
    }
    if (!in_array($department, $allowedDepartments, true)) {
        $department = 'Genie Informatique';
    }
    if (!in_array($level, $allowedLevels, true)) {
        $level = '2A';
    }

    $created = rag_save_document($title, $category, $department, $level, $sourceInfo, $content, (int) $manager['id']);
    echo json_encode([
        'ok'          => true,
        'id'          => $created['id'],
        'chunk_count' => $created['chunk_count'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'delete') {
    $docId = (int) ($input['id'] ?? 0);
    if ($docId <= 0) {
        fail(400, 'Identifiant de document invalide.');
    }
    $st = db()->prepare('DELETE FROM knowledge_documents WHERE id = ?');
    $st->execute([$docId]);
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

fail(400, 'Action non reconnue.');
