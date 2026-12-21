<?php
// Queue asynchrone PostgreSQL pour tâches longues (Lot 9 : analyse multi-documents, synthèses, réindexations)
// SÉCURITÉ IMPÉRATIVE — RE-VÉRIFICATION DES PERMISSIONS AUX 4 ÉTAPES :
//   1. Soumission du job (submit)
//   2. Démarrage de l'exécution (executeJob / verifyJobPermissions)
//   3. Reprise après crash / retry (recoverExpiredLeases + verifyJobPermissions)
//   4. Accès aux résultats (getResult) -> un utilisateur ne peut JAMAIS lire un résultat lié à un doc dont l'accès a été révoqué.

require_once __DIR__ . '/../DocumentAccessGuard.php';
require_once __DIR__ . '/../AI/AiGateway.php';

final class JobQueue {
    // E-06 : uniquement les tâches d'analyse documentaire (pas de 'doc_reindex' accessible aux étudiants)
    public const VALID_TYPES = ['multi_doc_analysis', 'doc_synthesis'];

    /**
     * Recharge l'utilisateur et TOUS les documents référencés depuis la base, puis vérifie les permissions.
     */
    public static function verifyJobPermissions(PDO $pdo, int $userId, array $documentIds, ?array $cfg = null): array {
        $uSt = $pdo->prepare('SELECT id, name, email, role, department, level, track_id, is_active, session_version FROM users WHERE id = ?');
        $uSt->execute([$userId]);
        $user = $uSt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !$user['is_active'] || !DocumentAccessGuard::hasValidUserScope($user, $cfg)) {
            return ['ok' => false, 'reason' => 'user_inactive_or_invalid', 'user' => null, 'docs' => []];
        }

        $docs = [];
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $documentIds), fn($id) => $id > 0)));
        if (!empty($uniqueIds)) {
            $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
            $dSt = $pdo->prepare(
                "SELECT id, title, category, department, level, visibility_scope, track_id, source_info, raw_content, is_active, deleted_at
                 FROM knowledge_documents
                 WHERE id IN ({$placeholders})"
            );
            $dSt->execute($uniqueIds);
            $foundById = [];
            foreach ($dSt->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $foundById[(int) $d['id']] = $d;
            }
            foreach ($uniqueIds as $did) {
                if (!isset($foundById[$did]) || !DocumentAccessGuard::canView($user, $foundById[$did], $cfg)) {
                    return [
                        'ok'            => false,
                        'reason'        => 'document_access_revoked',
                        'revoked_doc_id'=> $did,
                        'user'          => $user,
                        'docs'          => [],
                    ];
                }
                $docs[] = $foundById[$did];
            }
        }

        return ['ok' => true, 'reason' => 'ok', 'user' => $user, 'docs' => $docs];
    }

    /**
     * ÉTAPE 1 : Soumission idempotente d'un job asynchrone avec contrôle d'accès immédiat.
     */
    public static function submit(
        PDO $pdo,
        array $user,
        string $jobType,
        array $documentIds,
        string $prompt,
        string $requestedMode = 'auto',
        string $idempotencyKey = '',
        int $priority = 5,
        ?array $cfg = null
    ): array {
        if (!in_array($jobType, self::VALID_TYPES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Type de job invalide.'];
        }
        $uid = (int) ($user['id'] ?? 0);
        $perm = self::verifyJobPermissions($pdo, $uid, $documentIds, $cfg);
        if (empty($perm['ok'])) {
            return ['ok' => false, 'status' => 403, 'error' => 'Accès refusé sur un ou plusieurs documents demandés.'];
        }

        $cleanDocIds = array_values(array_unique(array_filter(array_map('intval', $documentIds), fn($id) => $id > 0)));
        if ($jobType === 'multi_doc_analysis' && count($cleanDocIds) < 1) {
            return ['ok' => false, 'status' => 422, 'error' => 'Sélectionne au moins un document autorisé à analyser.'];
        }
        if (count($cleanDocIds) > 10) {
            return ['ok' => false, 'status' => 422, 'error' => 'Maximum 10 documents par tâche asynchrone.'];
        }

        $idem = trim($idempotencyKey) !== '' ? mb_substr(trim($idempotencyKey), 0, 80) : bin2hex(random_bytes(16));
        $priority = max(1, min(10, $priority));

        // Idempotence : retourne le job existant si (user_id, idempotency_key) déjà soumis
        $dupSt = $pdo->prepare('SELECT id, status, progress_pct, current_step FROM async_jobs WHERE user_id = ? AND idempotency_key = ?');
        $dupSt->execute([$uid, $idem]);
        $existing = $dupSt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return ['ok' => true, 'idempotent_hit' => true, 'job' => $existing];
        }

        $payload = [
            'document_ids'   => $cleanDocIds,
            'prompt'         => mb_substr(trim($prompt), 0, 4000),
            'requested_mode' => in_array($requestedMode, ModelRouter::VALID_MODES, true) ? $requestedMode : 'auto',
        ];

        $ins = $pdo->prepare(
            "INSERT INTO async_jobs (user_id, idempotency_key, job_type, status, priority, payload_json, referenced_doc_ids, max_attempts, current_step)
             VALUES (?, ?, ?, 'pending', ?, ?::jsonb, ?::jsonb, 3, 'En attente de prise en charge')
             RETURNING id, status, progress_pct, current_step, created_at"
        );
        $ins->execute([
            $uid,
            $idem,
            $jobType,
            $priority,
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            json_encode($cleanDocIds),
        ]);
        return ['ok' => true, 'idempotent_hit' => false, 'job' => $ins->fetch(PDO::FETCH_ASSOC)];
    }

    /**
     * ÉTAPE 3 : Récupération des tâches dont le lease a expiré (crash worker),
     * avec passage en DLQ si max_attempts atteint ou révocation si permissions perdues.
     */
    public static function recoverExpiredLeases(PDO $pdo, ?array $cfg = null): int {
        $recovered = 0;
        $pdo->beginTransaction();
        try {
            $st = $pdo->query(
                "SELECT id, user_id, referenced_doc_ids, attempts, max_attempts, payload_json
                 FROM async_jobs
                 WHERE status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= CURRENT_TIMESTAMP
                 FOR UPDATE SKIP LOCKED"
            );
            $expired = $st->fetchAll(PDO::FETCH_ASSOC);

            foreach ($expired as $job) {
                $jid = (int) $job['id'];
                $docIds = json_decode((string) $job['referenced_doc_ids'], true) ?: [];
                $perm = self::verifyJobPermissions($pdo, (int) $job['user_id'], $docIds, $cfg);

                if (empty($perm['ok'])) {
                    self::moveToDlq($pdo, $jid, 'permission_revoked_on_recovery', 'Permissions révoquées lors de la reprise après crash.');
                    $recovered++;
                    continue;
                }

                if ((int) $job['attempts'] >= (int) $job['max_attempts']) {
                    self::moveToDlq($pdo, $jid, 'max_attempts_exceeded', 'Nombre maximal de tentatives atteint après expiration de lease.');
                    $recovered++;
                    continue;
                }

                $backoffSec = min(300, 15 * (2 ** max(0, (int) $job['attempts'] - 1)));
                $pdo->prepare(
                    "UPDATE async_jobs
                     SET status = 'pending',
                         lease_owner = NULL,
                         lease_expires_at = NULL,
                         next_run_at = CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'),
                         current_step = 'Reprise planifiée après interruption',
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$backoffSec, $jid]);
                $recovered++;
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('JobQueue recoverExpiredLeases error: ' . $e->getMessage());
        }
        return $recovered;
    }

    /**
     * ÉTAPE 2 : Acquisition atomique anti-concurrence (SKIP LOCKED) avec vieillissement anti-famine.
     */
    public static function claimNext(PDO $pdo, string $workerId, int $leaseSeconds = 120): ?array {
        $pdo->beginTransaction();
        try {
            // Priorité effective avec vieillissement (aging) : +1 point toutes les 5 min d'attente -> aucune famine
            $st = $pdo->query(
                "SELECT *
                 FROM async_jobs
                 WHERE status = 'pending'
                   AND cancel_requested_at IS NULL
                   AND (next_run_at IS NULL OR next_run_at <= CURRENT_TIMESTAMP)
                 ORDER BY (priority + LEAST(10, EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - created_at)) / 300.0)) DESC, id ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED"
            );
            $job = $st->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                $pdo->commit();
                return null;
            }

            $jid = (int) $job['id'];
            $attemptNo = (int) $job['attempts'] + 1;
            $pdo->prepare(
                "UPDATE async_jobs
                 SET status = 'running',
                     attempts = ?,
                     lease_owner = ?,
                     lease_expires_at = CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'),
                     started_at = COALESCE(started_at, CURRENT_TIMESTAMP),
                     current_step = 'Vérification des permissions et préparation',
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            )->execute([$attemptNo, mb_substr($workerId, 0, 80), $leaseSeconds, $jid]);

            $pdo->prepare(
                "INSERT INTO async_job_attempts (job_id, attempt_number, worker_id, status)
                 VALUES (?, ?, ?, 'running')"
            )->execute([$jid, $attemptNo, mb_substr($workerId, 0, 80)]);

            $pdo->commit();
            $job['attempts'] = $attemptNo;
            return $job;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function finishAttempt(PDO $pdo, int $jobId, int $attemptNo, string $status): void {
        try {
            $pdo->prepare(
                'UPDATE async_job_attempts
                 SET status = ?, finished_at = CURRENT_TIMESTAMP
                 WHERE job_id = ? AND attempt_number = ? AND finished_at IS NULL'
            )->execute([mb_substr($status, 0, 24), $jobId, $attemptNo]);
        } catch (Throwable $e) {
            error_log('JobQueue finishAttempt ignored: ' . $e->getMessage());
        }
    }

    public static function heartbeat(PDO $pdo, int $jobId, int $progressPct, string $step, ?array $intermediate = null, int $leaseSeconds = 120, ?string $leaseOwner = null): bool {
        $chk = $pdo->prepare('SELECT status, lease_owner, cancel_requested_at FROM async_jobs WHERE id = ?');
        $chk->execute([$jobId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'running') {
            return false;
        }
        // E-07 : fencing sur lease_owner (si un autre worker a repris le lease, on abandonne immédiatement)
        if ($leaseOwner !== null && $leaseOwner !== '' && (string) ($row['lease_owner'] ?? '') !== $leaseOwner) {
            return false;
        }
        if ($row['cancel_requested_at'] !== null) {
            $pdo->prepare(
                "UPDATE async_jobs SET status = 'cancelled', lease_owner = NULL, lease_expires_at = NULL, current_step = 'Annulé par l’utilisateur', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'running'"
            )->execute([$jobId]);
            return false;
        }

        $sql = "UPDATE async_jobs
                SET progress_pct = ?,
                    current_step = ?,
                    intermediate_result_json = COALESCE(?::jsonb, intermediate_result_json),
                    lease_expires_at = CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ? AND status = 'running' AND cancel_requested_at IS NULL";
        $params = [
            max(0, min(100, $progressPct)),
            mb_substr($step, 0, 160),
            $intermediate !== null ? json_encode($intermediate, JSON_UNESCAPED_UNICODE) : null,
            $leaseSeconds,
            $jobId,
        ];
        if ($leaseOwner !== null && $leaseOwner !== '') {
            $sql .= ' AND lease_owner = ?';
            $params[] = $leaseOwner;
        }
        $upd = $pdo->prepare($sql);
        $upd->execute($params);
        return $upd->rowCount() === 1;
    }

    public static function executeClaimedJob(PDO $pdo, array $job, array $config, ?AiGateway $gateway = null): array {
        $jid       = (int) $job['id'];
        $uid       = (int) $job['user_id'];
        $attemptNo = (int) ($job['attempts'] ?? 1);
        $owner     = isset($job['lease_owner']) ? (string) $job['lease_owner'] : null;
        $payload   = json_decode((string) ($job['payload_json'] ?? '{}'), true) ?: [];
        $docIds    = json_decode((string) ($job['referenced_doc_ids'] ?? '[]'), true) ?: [];

        // ÉTAPE 2 / 3 : Re-vérification impérative des permissions au démarrage/reprise
        $perm = self::verifyJobPermissions($pdo, $uid, $docIds, $config);
        if (empty($perm['ok'])) {
            self::finishAttempt($pdo, $jid, $attemptNo, 'failed');
            self::moveToDlq($pdo, $jid, (string) $perm['reason'], 'Permissions révoquées avant exécution.');
            return ['ok' => false, 'status' => 'failed', 'reason' => $perm['reason']];
        }

        if (!self::heartbeat($pdo, $jid, 20, 'Chargement des documents autorisés', null, 120, $owner)) {
            self::finishAttempt($pdo, $jid, $attemptNo, 'cancelled');
            return ['ok' => false, 'status' => 'cancelled'];
        }

        $docs = $perm['docs'];
        $user = $perm['user'];
        $blocks = [];
        $citations = [];
        foreach ($docs as $d) {
            $citations[] = ['document_id' => (int) $d['id'], 'title' => (string) $d['title']];
            $blocks[] = "=== Document #{$d['id']} : {$d['title']} ({$d['department']} · {$d['level']}) ===\n"
                . mb_substr((string) $d['raw_content'], 0, 12000);
        }

        if (!self::heartbeat($pdo, $jid, 45, 'Analyse IA en cours', ['documents_loaded' => count($docs)], 180, $owner)) {
            self::finishAttempt($pdo, $jid, $attemptNo, 'cancelled');
            return ['ok' => false, 'status' => 'cancelled'];
        }

        $gw = $gateway ?? new AiGateway($config);
        $userPrompt = (string) ($payload['prompt'] ?? 'Compare et synthétise ces documents avec des citations précises.');
        $fullPrompt = "<esp_knowledge_base>\n" . implode("\n\n---\n\n", $blocks) . "\n</esp_knowledge_base>\n\n"
            . "Consigne d'analyse multi-documents (cite systématiquement les titres et sections exactes, n'invente rien) :\n"
            . $userPrompt;

        $res = $gw->generateWithRouting([
            'user'            => $user,
            'operation_type'  => 'job',
            'requested_mode'  => (string) ($payload['requested_mode'] ?? 'auto'),
            'message'         => $userPrompt,
            'payload'         => [
                'systemInstruction' => ['parts' => [['text' => function_exists('sekou_system_prompt') ? sekou_system_prompt() : 'Tu es Sekou AI.']]],
                'contents'          => [['role' => 'user', 'parts' => [['text' => $fullPrompt]]]],
            ],
            'timeout_seconds' => 60,
            'correlation_id'  => "job-{$jid}-att-{$attemptNo}",
        ]);

        if (empty($res['ok'])) {
            $errCode = (string) ($res['code'] ?? 'provider_error');
            $errMsg  = (string) ($res['error'] ?? 'Erreur pendant le traitement.');

            if ($errCode === 'timeout_uncertain') {
                self::finishAttempt($pdo, $jid, $attemptNo, 'uncertain_timeout');
                $pdo->prepare(
                    "UPDATE async_jobs
                     SET status = 'uncertain_timeout', lease_owner = NULL, lease_expires_at = NULL,
                         last_error = ?, current_step = 'Timeout fournisseur (résultat incertain)', updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status = 'running'" . ($owner ? ' AND lease_owner = ?' : '')
                )->execute($owner ? [mb_substr($errMsg, 0, 500), $jid, $owner] : [mb_substr($errMsg, 0, 500), $jid]);
                return ['ok' => false, 'status' => 'uncertain_timeout', 'error' => $errMsg];
            }

            $retryable = in_array($errCode, ['rate_limit_429', 'server_error_5xx', 'network_error'], true)
                && $attemptNo < (int) $job['max_attempts'];

            if ($retryable) {
                self::finishAttempt($pdo, $jid, $attemptNo, 'retry_scheduled');
                $backoff = min(300, 15 * (2 ** max(0, $attemptNo - 1)));
                $pdo->prepare(
                    "UPDATE async_jobs
                     SET status = 'pending', lease_owner = NULL, lease_expires_at = NULL,
                         last_error = ?, next_run_at = CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'),
                         current_step = 'Nouvelle tentative planifiée', updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status = 'running'" . ($owner ? ' AND lease_owner = ?' : '')
                )->execute($owner ? [mb_substr($errMsg, 0, 500), $backoff, $jid, $owner] : [mb_substr($errMsg, 0, 500), $backoff, $jid]);
                return ['ok' => false, 'status' => 'pending_retry', 'error' => $errMsg];
            }

            self::finishAttempt($pdo, $jid, $attemptNo, 'failed');
            self::moveToDlq($pdo, $jid, $errCode, $errMsg);
            return ['ok' => false, 'status' => 'failed', 'error' => $errMsg];
        }

        // E-07 : écriture finale protégée par fencing lease_owner + vérification cancel_requested_at IS NULL
        $aiResp = $res['response'];
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $updSql = "UPDATE async_jobs
                       SET status = 'completed', progress_pct = 100, current_step = 'Terminé',
                           lease_owner = NULL, lease_expires_at = NULL, completed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                       WHERE id = ? AND status = 'running' AND cancel_requested_at IS NULL";
            $updParams = [$jid];
            if ($owner !== null && $owner !== '') {
                $updSql .= ' AND lease_owner = ?';
                $updParams[] = $owner;
            }
            $upd = $pdo->prepare($updSql);
            $upd->execute($updParams);
            if ($upd->rowCount() !== 1) {
                if ($ownTx) $pdo->rollBack();
                self::finishAttempt($pdo, $jid, $attemptNo, 'lease_lost_or_cancelled');
                return ['ok' => false, 'status' => 'cancelled'];
            }

            $pdo->prepare(
                "INSERT INTO async_job_results (job_id, user_id, result_markdown, citations_json, meta_json)
                 VALUES (?, ?, ?, ?::jsonb, ?::jsonb)
                 ON CONFLICT (job_id) DO UPDATE SET
                    result_markdown = EXCLUDED.result_markdown,
                    citations_json = EXCLUDED.citations_json,
                    meta_json = EXCLUDED.meta_json,
                    created_at = CURRENT_TIMESTAMP"
            )->execute([
                $jid,
                $uid,
                $aiResp->text,
                json_encode($citations, JSON_UNESCAPED_UNICODE),
                json_encode([
                    'model'         => $aiResp->modelKey,
                    'resolved_tier' => $res['resolved_tier'] ?? 'advanced',
                    'latency_ms'    => $aiResp->latencyMs,
                ], JSON_UNESCAPED_UNICODE),
            ]);

            self::finishAttempt($pdo, $jid, $attemptNo, 'completed');
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        return ['ok' => true, 'status' => 'completed', 'job_id' => $jid];
    }

    /**
     * ÉTAPE 4 : Accès au résultat — revérifie propriété, compte actif ET accès à CHAQUE document référencé !
     */
    public static function getResult(PDO $pdo, array $user, int $jobId, ?array $cfg = null): array {
        $uid = (int) ($user['id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM async_jobs WHERE id = ? AND user_id = ?');
        $st->execute([$jobId, $uid]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            return ['ok' => false, 'status' => 404, 'error' => 'Tâche introuvable.'];
        }

        $docIds = json_decode((string) ($job['referenced_doc_ids'] ?? '[]'), true) ?: [];
        $perm = self::verifyJobPermissions($pdo, $uid, $docIds, $cfg);
        if (empty($perm['ok'])) {
            return [
                'ok'     => false,
                'status' => 403,
                'error'  => "Accès au résultat refusé : tu n'as plus accès à l'un des documents utilisés pour cette analyse.",
            ];
        }

        if ($job['status'] !== 'completed') {
            return ['ok' => true, 'job' => $job, 'result' => null];
        }

        $rSt = $pdo->prepare('SELECT result_markdown, citations_json, meta_json, created_at FROM async_job_results WHERE job_id = ? AND user_id = ?');
        $rSt->execute([$jobId, $uid]);
        $result = $rSt->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['ok' => true, 'job' => $job, 'result' => $result];
    }

    public static function moveToDlq(PDO $pdo, int $jobId, string $errorCode, string $errorMessage): void {
        $st = $pdo->prepare('SELECT user_id, job_type, payload_json, attempts FROM async_jobs WHERE id = ?');
        $st->execute([$jobId]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if ($job) {
            $pdo->prepare(
                'INSERT INTO async_job_dlq (job_id, user_id, job_type, payload_json, error_code, error_message, attempts)
                 VALUES (?, ?, ?, ?::jsonb, ?, ?, ?)'
            )->execute([
                $jobId,
                (int) $job['user_id'],
                (string) $job['job_type'],
                (string) $job['payload_json'],
                mb_substr($errorCode, 0, 60),
                mb_substr($errorMessage, 0, 500),
                (int) $job['attempts'],
            ]);
        }
        $pdo->prepare(
            "UPDATE async_jobs
             SET status = 'failed', lease_owner = NULL, lease_expires_at = NULL,
                 last_error = ?, current_step = 'Échec définitif (DLQ)', updated_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        )->execute([mb_substr($errorMessage, 0, 500), $jobId]);
    }
}
