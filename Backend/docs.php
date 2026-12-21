<?php
// API Base documentaire ESP — Sécurisée par DocumentAccessGuard & RBAC (Lots 2, 6, 8)
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/rag.php';
require __DIR__ . '/ai_core.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $user = require_active_user();
    $role = Rbac::role($user, $config);
    $action = $_GET['action'] ?? 'list';

    if ($action === 'search') {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            echo json_encode(['matches' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $matches = rag_search_for_user($q, $user, 5, 'hybrid');
        echo json_encode(['matches' => $matches], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'view' || $action === 'download') {
        $docId = (int) ($_GET['id'] ?? 0);
        if ($docId <= 0) {
            fail(400, 'Identifiant de document invalide.');
        }

        $filter = DocumentAccessGuard::buildReadableSqlFilter($user, 'd', $config);
        $sql = "SELECT d.id, d.title, d.category, d.department, d.level, d.visibility_scope,
                       d.track_id, d.academic_year_id, d.semester_id, d.subject_id,
                       d.source_info, d.raw_content, d.is_active, d.deleted_at,
                       CAST(d.updated_at AS timestamp(0)) AS updated_at
                FROM knowledge_documents d
                WHERE d.id = ? AND {$filter['sql']}";
        $st = db()->prepare($sql);
        $st->execute(array_merge([$docId], $filter['params']));
        $doc = $st->fetch(PDO::FETCH_ASSOC);

        // 404 uniforme anti-énumération (inexistant, supprimé ou hors périmètre)
        if (!$doc || !DocumentAccessGuard::canView($user, $doc, $config)) {
            fail(404, 'Document introuvable.');
        }

        if ($action === 'download') {
            if (!DocumentAccessGuard::canDownload($user, $doc, $config)) {
                fail(404, 'Document introuvable.');
            }
            $safeBase = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $doc['title']) ?: ('document_' . $docId);
            $safeName = trim(mb_substr($safeBase, 0, 80), '._') . '.md';
            header('Content-Type: text/markdown; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $safeName) . '"');
            header('X-Content-Type-Options: nosniff');
            header('Access-Control-Expose-Headers: Content-Disposition');
            echo (string) $doc['raw_content'];
            exit;
        }

        $doc['can_manage'] = DocumentAccessGuard::canManage($user, $doc, null, $config);
        $doc['can_delete'] = DocumentAccessGuard::canDelete($user, $doc, $config);
        unset($doc['is_active'], $doc['deleted_at']);
        echo json_encode(['document' => $doc], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Liste filtrée strictement côté serveur via DocumentAccessGuard
    $includeDeleted = !empty($_GET['include_deleted']) && $role === 'super_admin';
    try {
        if ($includeDeleted) {
            $st = db()->query("
                SELECT d.id, d.title, d.category, d.department, d.level, d.visibility_scope,
                       d.track_id, d.academic_year_id, d.source_info, d.is_active, d.deleted_at,
                       LEFT(d.raw_content, 180) AS excerpt,
                       CAST(d.updated_at AS timestamp(0)) AS updated_at,
                       (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id) AS chunk_count,
                       (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id AND c.embedding IS NOT NULL) AS embedded_count
                FROM knowledge_documents d
                WHERE d.deleted_at IS NOT NULL OR d.is_active = FALSE
                ORDER BY d.deleted_at DESC NULLS LAST, d.id DESC
                LIMIT 100
            ");
            $docs = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $filter = DocumentAccessGuard::buildReadableSqlFilter($user, 'd', $config);
            $sql = "
                SELECT d.id, d.title, d.category, d.department, d.level, d.visibility_scope,
                       d.track_id, d.academic_year_id, d.source_info, d.is_active, d.deleted_at,
                       LEFT(d.raw_content, 180) AS excerpt,
                       CAST(d.updated_at AS timestamp(0)) AS updated_at,
                       (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id) AS chunk_count,
                       (SELECT COUNT(*) FROM knowledge_chunks c WHERE c.document_id = d.id AND c.embedding IS NOT NULL) AS embedded_count
                FROM knowledge_documents d
                WHERE {$filter['sql']}
                ORDER BY d.updated_at DESC, d.id DESC
                LIMIT 100
            ";
            $st = db()->prepare($sql);
            $st->execute($filter['params']);
            $docs = $st->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        error_log('Docs list error: ' . $e->getMessage());
        $docs = [];
    }

    foreach ($docs as &$d) {
        $d['can_manage']  = DocumentAccessGuard::canManage($user, $d, null, $config);
        $d['can_delete']  = DocumentAccessGuard::canDelete($user, $d, $config);
        $d['can_restore'] = DocumentAccessGuard::canRestore($user, $d, $config);
        $d['can_purge']   = DocumentAccessGuard::canPurge($user, $d, $config);
    }
    unset($d);

    $canManage = DocumentAccessGuard::isDocManager($user, $config);
    // Statistiques globales réservées aux admin / super_admin (plus exposées aux delegue)
    $stats = null;
    if (Rbac::hasPermission($user, 'monitoring.view_general', $config)) {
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
        'documents'           => $docs,
        'can_manage_docs'     => $canManage,
        'role'                => $role,
        'can_view_monitoring' => Rbac::hasPermission($user, 'monitoring.view_general', $config),
        'is_super_admin'      => $role === 'super_admin',
        'stats'               => $stats,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

function docs_validate_academic_refs(PDO $pdo, array $meta): void {
    $checks = [
        'track_id'         => ['academic_tracks', 'Parcours introuvable.'],
        'academic_year_id' => ['academic_years', 'Année universitaire introuvable.'],
        'semester_id'      => ['academic_semesters', 'Semestre introuvable.'],
        'subject_id'       => ['academic_subjects', 'Matière introuvable.'],
    ];
    foreach ($checks as $field => [$table, $errMsg]) {
        if (!empty($meta[$field])) {
            $st = $pdo->prepare("SELECT 1 FROM {$table} WHERE id = ?");
            $st->execute([(int) $meta[$field]]);
            if (!$st->fetchColumn()) {
                fail(422, $errMsg);
            }
        }
    }
}

$manager = require_doc_manager();
$input   = json_decode(file_get_contents('php://input'), true) ?: [];
$action  = $_GET['action'] ?? ($input['action'] ?? '');

if ($action === 'create') {
    $title   = trim((string) ($input['title'] ?? ''));
    $content = trim((string) ($input['content'] ?? ''));
    if ($title === '' || $content === '') {
        fail(400, 'Le titre et le contenu sont obligatoires.');
    }
    if (mb_strlen($content) > 250000) {
        fail(413, 'Document texte trop volumineux (max 250 000 caractères).');
    }

    $val = DocumentAccessGuard::validateMeta($input, $manager, $config);
    if (empty($val['ok'])) {
        fail((int) ($val['status'] ?? 422), (string) $val['error']);
    }
    $meta = $val['meta'];
    if (!DocumentAccessGuard::canCreate($manager, $meta, $config)) {
        fail(403, 'Tu ne disposes pas des permissions nécessaires pour publier dans ce périmètre.');
    }
    docs_validate_academic_refs(db(), $meta);

    $created = rag_save_document(
        $title,
        $meta['category'],
        $meta['department'],
        $meta['level'],
        $meta['source_info'],
        $content,
        (int) $manager['id'],
        $meta['visibility_scope'],
        $meta
    );
    sekou_cache_invalidate_scope($meta['visibility_scope'], $meta['department'], $meta['level']);

    echo json_encode([
        'ok'               => true,
        'id'               => $created['id'],
        'chunk_count'      => $created['chunk_count'],
        'visibility_scope' => $meta['visibility_scope'],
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

    $val = DocumentAccessGuard::validateMeta($input, $manager, $config);
    if (empty($val['ok'])) {
        fail((int) ($val['status'] ?? 422), (string) $val['error']);
    }
    $meta = $val['meta'];
    if (!DocumentAccessGuard::canCreate($manager, $meta, $config)) {
        fail(403, 'Tu ne disposes pas des permissions nécessaires pour importer dans ce périmètre.');
    }
    docs_validate_academic_refs(db(), $meta);
    if ($meta['source_info'] === '') {
        $meta['source_info'] = mb_substr($fileName, 0, 255);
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
        $content = sekou_extract_document_text($effectiveMime, $data, $fileName, $config, (int) $manager['id']);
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

    $created = rag_save_document(
        $title,
        $meta['category'],
        $meta['department'],
        $meta['level'],
        $meta['source_info'],
        $content,
        (int) $manager['id'],
        $meta['visibility_scope'],
        $meta
    );
    sekou_cache_invalidate_scope($meta['visibility_scope'], $meta['department'], $meta['level']);

    echo json_encode([
        'ok'               => true,
        'id'               => $created['id'],
        'title'            => $title,
        'chunk_count'      => $created['chunk_count'],
        'extracted_chars'  => mb_strlen($content),
        'visibility_scope' => $meta['visibility_scope'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'update') {
    $docId = (int) ($input['id'] ?? 0);
    if ($docId <= 0) {
        fail(400, 'Identifiant de document invalide.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT id, title, category, department, level, visibility_scope, source_info,
                    track_id, academic_year_id, semester_id, subject_id, is_active, deleted_at
             FROM knowledge_documents WHERE id = ? FOR UPDATE'
        );
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !DocumentAccessGuard::isDocActive($doc)) {
            $pdo->rollBack();
            fail(404, 'Document introuvable.');
        }

        $mergedInput = [
            'category'         => $input['category'] ?? $doc['category'],
            'department'       => $input['department'] ?? $doc['department'],
            'level'            => $input['level'] ?? $doc['level'],
            'visibility_scope' => $input['visibility_scope'] ?? $doc['visibility_scope'],
            'source_info'      => $input['source_info'] ?? $doc['source_info'],
            'track_id'         => array_key_exists('track_id', $input) ? $input['track_id'] : $doc['track_id'],
            'academic_year_id' => array_key_exists('academic_year_id', $input) ? $input['academic_year_id'] : $doc['academic_year_id'],
            'semester_id'      => array_key_exists('semester_id', $input) ? $input['semester_id'] : $doc['semester_id'],
            'subject_id'       => array_key_exists('subject_id', $input) ? $input['subject_id'] : $doc['subject_id'],
        ];
        $val = DocumentAccessGuard::validateMeta($mergedInput, $manager, $config);
        if (empty($val['ok'])) {
            $pdo->rollBack();
            fail((int) ($val['status'] ?? 422), (string) $val['error']);
        }
        $meta = $val['meta'];
        if (!DocumentAccessGuard::canManage($manager, $doc, $meta, $config)) {
            $pdo->rollBack();
            fail(403, 'Tu ne peux pas modifier ce document ni déplacer son périmètre.');
        }
        docs_validate_academic_refs($pdo, $meta);

        $newTitle = trim((string) ($input['title'] ?? $doc['title']));
        if ($newTitle === '') {
            $pdo->rollBack();
            fail(400, 'Le titre ne peut pas être vide.');
        }

        $pdo->prepare(
            'UPDATE knowledge_documents
             SET title = ?, category = ?, department = ?, level = ?, visibility_scope = ?, source_info = ?,
                 track_id = ?, academic_year_id = ?, semester_id = ?, subject_id = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        )->execute([
            mb_substr($newTitle, 0, 180),
            $meta['category'],
            $meta['department'],
            $meta['level'],
            $meta['visibility_scope'],
            $meta['source_info'],
            $meta['track_id'],
            $meta['academic_year_id'],
            $meta['semester_id'],
            $meta['subject_id'],
            $docId,
        ]);
        $pdo->commit();

        sekou_cache_invalidate_scope((string) $doc['visibility_scope'], (string) $doc['department'], (string) $doc['level']);
        sekou_cache_invalidate_scope($meta['visibility_scope'], $meta['department'], $meta['level']);
        echo json_encode(['ok' => true, 'id' => $docId], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'reindex') {
    $force = !empty($input['force']);
    $singleId = isset($input['id']) && (int) $input['id'] > 0 ? (int) $input['id'] : null;

    if (!DocumentAccessGuard::canReindex($manager, null, $config)) {
        fail(403, 'Permission insuffisante pour réindexer.');
    }
    if ($singleId !== null) {
        $st = db()->prepare('SELECT id, department, level, visibility_scope, is_active, deleted_at FROM knowledge_documents WHERE id = ?');
        $st->execute([$singleId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !DocumentAccessGuard::canReindex($manager, $doc, $config)) {
            fail(403, 'Tu ne peux pas réindexer ce document.');
        }
    }

    $res = rag_reindex_scope($manager, $force, $singleId, $config);
    // M-03 : invalide qa_cache pour le périmètre réindexé
    $mgrRole = Rbac::role($manager, $config);
    if ($mgrRole === 'super_admin') {
        sekou_cache_invalidate_scope('esp', 'ESP', 'Tous');
    } elseif ($mgrRole === 'admin') {
        sekou_cache_invalidate_scope('department', DocumentAccessGuard::norm($manager['department'] ?? ''), 'Tous');
    } else {
        sekou_cache_invalidate_scope('promotion', DocumentAccessGuard::norm($manager['department'] ?? ''), DocumentAccessGuard::norm($manager['level'] ?? ''));
    }
    echo json_encode(['ok' => true] + $res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'delete') {
    // Soft-delete strict (préserve les chunks pour restauration Lot 6, retire immédiatement du RAG et de la bibliothèque)
    $docId = (int) ($input['id'] ?? 0);
    if ($docId <= 0) {
        fail(400, 'Identifiant de document invalide.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT id, title, department, level, visibility_scope, is_active, deleted_at
             FROM knowledge_documents WHERE id = ? FOR UPDATE'
        );
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !DocumentAccessGuard::isDocActive($doc)) {
            $pdo->rollBack();
            fail(404, 'Document introuvable.');
        }
        if (!DocumentAccessGuard::canDelete($manager, $doc, $config)) {
            $pdo->rollBack();
            fail(403, 'Tu ne disposes pas des droits pour supprimer ce document.');
        }

        $upd = $pdo->prepare(
            'UPDATE knowledge_documents
             SET is_active = FALSE, deleted_at = CURRENT_TIMESTAMP, deleted_by = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND is_active = TRUE AND deleted_at IS NULL'
        );
        $upd->execute([(int) $manager['id'], $docId]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            fail(404, 'Document introuvable ou déjà supprimé.');
        }

        Rbac::auditLog(
            $pdo,
            (int) $manager['id'],
            'doc.soft_deleted',
            'knowledge_document',
            (string) $docId,
            ['title' => $doc['title'], 'scope' => $doc['visibility_scope'], 'department' => $doc['department'], 'level' => $doc['level']],
            ['is_active' => false],
            (string) ($input['reason'] ?? '')
        );
        $pdo->commit();

        sekou_cache_invalidate_scope((string) $doc['visibility_scope'], (string) $doc['department'], (string) $doc['level']);
        echo json_encode(['ok' => true, 'soft_deleted' => true], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'restore') {
    // Réservé exclusivement à super_admin (Lot 6)
    Rbac::requirePermission($manager, 'docs.restore', $config);
    $docId = (int) ($input['id'] ?? 0);
    if ($docId <= 0) {
        fail(400, 'Identifiant de document invalide.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT id, title, department, level, visibility_scope, is_active, deleted_at
             FROM knowledge_documents WHERE id = ? FOR UPDATE'
        );
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !DocumentAccessGuard::canRestore($manager, $doc, $config)) {
            $pdo->rollBack();
            fail(404, 'Document supprimé introuvable.');
        }
        $pdo->prepare(
            'UPDATE knowledge_documents
             SET is_active = TRUE, deleted_at = NULL, deleted_by = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        )->execute([$docId]);

        Rbac::auditLog($pdo, (int) $manager['id'], 'doc.restored', 'knowledge_document', (string) $docId, ['is_active' => false], ['is_active' => true], (string) ($input['reason'] ?? ''));
        $pdo->commit();

        sekou_cache_invalidate_scope((string) $doc['visibility_scope'], (string) $doc['department'], (string) $doc['level']);
        echo json_encode(['ok' => true, 'restored' => true], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'purge') {
    // Purge définitive réservée exclusivement à super_admin (Lot 6)
    Rbac::requirePermission($manager, 'docs.purge', $config);
    $docId = (int) ($input['id'] ?? 0);
    if ($docId <= 0) {
        fail(400, 'Identifiant de document invalide.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT id, title, department, level, visibility_scope, is_active, deleted_at
             FROM knowledge_documents WHERE id = ? FOR UPDATE'
        );
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc || !DocumentAccessGuard::canPurge($manager, $doc, $config)) {
            $pdo->rollBack();
            fail(404, 'Seul un document déjà supprimé logiquement peut être purgé définitivement.');
        }
        $pdo->prepare('DELETE FROM knowledge_documents WHERE id = ?')->execute([$docId]);

        Rbac::auditLog($pdo, (int) $manager['id'], 'doc.purged', 'knowledge_document', (string) $docId, ['title' => $doc['title']], ['purged' => true], (string) ($input['reason'] ?? ''));
        $pdo->commit();

        sekou_cache_invalidate_scope((string) $doc['visibility_scope'], (string) $doc['department'], (string) $doc['level']);
        echo json_encode(['ok' => true, 'purged' => true], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

fail(400, 'Action non reconnue.');
