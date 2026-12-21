<?php
// Worker CLI pour la file asynchrone PostgreSQL (Lot 9)
// Usage :
//   php scripts/job_worker.php --once     (traite 1 cycle puis quitte — utile pour cron/tests)
//   php scripts/job_worker.php            (boucle continue — Background Worker Render)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';
require_once __DIR__ . '/../Backend/ai_core.php';
require_once __DIR__ . '/../Backend/Jobs/JobQueue.php';

$once = in_array('--once', $argv ?? [], true);
$workerId = gethostname() . '-' . getmypid();
$pdo = db();

do {
    $recovered = JobQueue::recoverExpiredLeases($pdo, $config);
    if ($recovered > 0) {
        echo "[{$workerId}] {$recovered} job(s) expiré(s) récupéré(s).\n";
    }

    $job = JobQueue::claimNext($pdo, $workerId, 120);
    if ($job) {
        echo "[{$workerId}] Exécution job #{$job['id']} ({$job['job_type']}, tentative #{$job['attempts']})...\n";
        $res = JobQueue::executeClaimedJob($pdo, $job, $config);
        echo "[{$workerId}] Job #{$job['id']} -> {$res['status']}\n";
        continue;
    }

    if ($once) {
        break;
    }
    sleep(3);
} while (true);
