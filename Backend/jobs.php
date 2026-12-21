<?php
// API Jobs asynchrones (Lot 9) : soumission, suivi, annulation et lecture sécurisée des résultats
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ai_core.php';
require_once __DIR__ . '/Jobs/JobQueue.php';

if (empty($config['async_jobs_enabled'])) {
    fail(503, 'Les traitements asynchrones sont temporairement désactivés.');
}

$user   = require_active_user();
$pdo    = db();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
if ($action === '' && isset($input['action'])) {
    $action = (string) $input['action'];
}

if ($method === 'GET') {
    if ($action === '' || $action === 'list') {
        $st = $pdo->prepare(
            'SELECT id, job_type, status, progress_pct, current_step, last_error, created_at, completed_at
             FROM async_jobs
             WHERE user_id = ?
             ORDER BY created_at DESC LIMIT 30'
        );
        $st->execute([(int) $user['id']]);
        echo json_encode(['jobs' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'result' || $action === 'status') {
        $jobId = (int) ($_GET['id'] ?? 0);
        if ($jobId <= 0) {
            fail(400, 'Identifiant de tâche invalide.');
        }
        $res = JobQueue::getResult($pdo, $user, $jobId, $config);
        if (empty($res['ok'])) {
            fail((int) ($res['status'] ?? 403), (string) ($res['error'] ?? 'Accès refusé.'));
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    fail(400, 'Action GET non reconnue.');
}

if ($method !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

if ($action === 'submit') {
    $res = JobQueue::submit(
        $pdo,
        $user,
        (string) ($input['job_type'] ?? 'multi_doc_analysis'),
        (array) ($input['document_ids'] ?? []),
        (string) ($input['prompt'] ?? ''),
        (string) ($input['requested_mode'] ?? 'auto'),
        (string) ($input['idempotency_key'] ?? ''),
        (int) ($input['priority'] ?? 5),
        $config
    );
    if (empty($res['ok'])) {
        fail((int) ($res['status'] ?? 400), (string) ($res['error'] ?? 'Soumission impossible.'));
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'cancel') {
    $jobId = (int) ($input['id'] ?? 0);
    if ($jobId <= 0) {
        fail(400, 'Identifiant de tâche invalide.');
    }
    $st = $pdo->prepare(
        "UPDATE async_jobs
         SET cancel_requested_at = CURRENT_TIMESTAMP,
             status = CASE WHEN status = 'pending' THEN 'cancelled' ELSE status END,
             current_step = CASE WHEN status = 'pending' THEN 'Annulé par l’utilisateur' ELSE 'Annulation demandée…' END,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND user_id = ? AND status IN ('pending', 'running')"
    );
    $st->execute([$jobId, (int) $user['id']]);
    if ($st->rowCount() === 0) {
        fail(404, 'Tâche introuvable ou déjà terminée.');
    }
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

fail(400, 'Action POST non reconnue.');
