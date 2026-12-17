<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/rag.php';
require __DIR__ . '/ai_core.php';

$allowedCategories = ['reglement', 'cours', 'emploi_du_temps', 'examens', 'vie_esp', 'autre'];
$allowedDepartments = ['Genie Informatique', 'ESP'];
$allowedLevels = ['2A', 'Tous'];

function normalize_doc_meta(array $input, array $allowedCategories, array $allowedDepartments, array $allowedLevels): array {
    $category   = trim((string) ($input['category'] ?? 'cours'));
    $department = trim((string) ($input['department'] ?? 'Genie Informatique'));
    $level      = trim((string) ($input['level'] ?? '2A'));
    $sourceInfo = trim((string) ($input['source_info'] ?? ''));

    if (!in_array($category, $allowedCategories, true)) {
        $category = 'autre';
    }
    if (!in_array($department, $allowedDepartments, true)) {
        $department = 'Genie Informatique';
    }
    if (!in_array($level, $allowedLevels, true)) {
        $level = '2A';
    }
    return [$category, $department, $level, $sourceInfo];
}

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

    if ($action === 'view') {
        $docId = (int) ($_GET['id'] ?? 0);
        if ($docId <= 0) {
            fail(400, 'Identifiant de document invalide.');
        }
        $st = db()->prepare(
            'SELECT id, title, category, department, level, source_info, raw_content, CAST(updated_at AS timestamp(0)) AS updated_at
             FROM knowledge_documents WHERE id = ? AND is_active = TRUE'
        );
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) {
            fail(404, 'Document introuvable.');
        }
        echo json_encode(['document' => $doc], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $st = db()->query("
            SELECT d.id, d.title, d.category, d.department, d.level, d.source_info,
                   LEFT(d.raw_content, 180) AS excerpt,
                   CAST(d.updated_at AS timestamp(0)) AS updated_at,
                   (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id) AS chunk_count,
                   (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id AND c.embedding IS NOT NULL) AS embedded_count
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
    $title   = trim((string) ($input['title'] ?? ''));
    $content = trim((string) ($input['content'] ?? ''));
    [$category, $department, $level, $sourceInfo] = normalize_doc_meta(
        $input,
        $allowedCategories,
        $allowedDepartments,
        $allowedLevels
    );

    if ($title === '' || $content === '') {
        fail(400, 'Le titre et le contenu sont obligatoires.');
    }
    if (mb_strlen($content) > 250000) {
        fail(413, 'Document texte trop volumineux (max 250 000 caractères).');
    }

    $created = rag_save_document($title, $category, $department, $level, $sourceInfo, $content, (int) $manager['id']);
    echo json_encode([
        'ok'          => true,
        'id'          => $created['id'],
        'chunk_count' => $created['chunk_count'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'import_file') {
    $file = $input['file'] ?? null;
    if (!is_array($file)) {
        fail(400, 'Fichier manquant.');
    }

    $fileName = trim((string) ($file['name'] ?? 'Document'));
    $mime     = strtolower(trim((string) ($file['type'] ?? '')));
    $data     = (string) ($file['data'] ?? '');
    $title    = trim((string) ($input['title'] ?? ''));
    if ($title === '') {
        $title = preg_replace('/\.[^.]+$/', '', $fileName) ?: $fileName;
    }

    [$category, $department, $level, $sourceInfo] = normalize_doc_meta(
        $input,
        $allowedCategories,
        $allowedDepartments,
        $allowedLevels
    );
    if ($sourceInfo === '') {
        $sourceInfo = $fileName;
    }

    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $isPdfOrImage = $mime === 'application/pdf'
        || $ext === 'pdf'
        || strpos($mime, 'image/') === 0
        || in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true);

    if ($isPdfOrImage) {
        $effectiveMime = $mime;
        if ($ext === 'pdf' || $effectiveMime === '' || $effectiveMime === 'application/octet-stream') {
            $effectiveMime = $ext === 'pdf' ? 'application/pdf' : ('image/' . ($ext === 'jpg' ? 'jpeg' : $ext));
        }
        $content = sekou_extract_document_text($effectiveMime, $data, $fileName, $config);
    } else {
        $content = trim((string) ($input['content'] ?? ''));
        if ($content === '' && $data !== '') {
            if (strpos($data, ',') !== false) {
                $data = explode(',', $data, 2)[1];
            }
            $decoded = base64_decode($data, true);
            $content = $decoded !== false ? trim($decoded) : '';
        }
    }

    if ($content === '') {
        fail(400, "Le fichier {$fileName} ne contient aucun texte exploitable.");
    }
    if (mb_strlen($content) > 250000) {
        $content = mb_substr($content, 0, 250000);
    }

    $created = rag_save_document($title, $category, $department, $level, $sourceInfo, $content, (int) $manager['id']);
    echo json_encode([
        'ok'              => true,
        'id'              => $created['id'],
        'title'           => $title,
        'chunk_count'     => $created['chunk_count'],
        'extracted_chars' => mb_strlen($content),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'reindex') {
    $force = !empty($input['force']);
    $res = rag_reindex_all($force);
    echo json_encode(['ok' => true] + $res, JSON_UNESCAPED_UNICODE);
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
