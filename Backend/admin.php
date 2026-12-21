<?php
// API Administration RBAC, Quotas, Budgets & Réconciliation de coûts (Lot 6)
// Séparation stricte : admin (gestion quotidienne de son département) vs super_admin (rôles, quotas, budgets, audit).
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Rbac.php';
require_once __DIR__ . '/SessionManager.php';
require_once __DIR__ . '/AI/UsageAndCostLogger.php';
require_once __DIR__ . '/AI/BudgetGuard.php';
require_once __DIR__ . '/AI/QuotaManager.php';

$user = require_active_user();
$role = Rbac::role($user, $config);
if (!in_array($role, ['admin', 'super_admin'], true)) {
    fail(403, 'Accès réservé aux administrateurs.');
}

$pdo    = db();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
if ($action === '' && isset($input['action'])) {
    $action = (string) $input['action'];
}

if ($method === 'GET') {
    if ($action === 'users') {
        if ($role === 'super_admin') {
            $st = $pdo->query(
                'SELECT u.id, u.name, u.email, u.role, u.department, u.level, u.track_id,
                        u.is_active, u.disabled_at, u.disabled_reason, u.created_at
                 FROM users u
                 ORDER BY u.id DESC LIMIT 200'
            );
            echo json_encode(['users' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $st = $pdo->prepare(
            'SELECT u.id, u.name, u.email, u.role, u.department, u.level, u.track_id,
                    u.is_active, u.disabled_at, u.disabled_reason, u.created_at
             FROM users u
             WHERE u.department = ?
             ORDER BY u.id DESC LIMIT 200'
        );
        $st->execute([DocumentAccessGuard::norm($user['department'] ?? '')]);
        echo json_encode(['users' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'quotas') {
        Rbac::requirePermission($user, 'quotas.manage', $config);
        $profiles  = $pdo->query('SELECT * FROM quota_profiles ORDER BY role ASC')->fetchAll(PDO::FETCH_ASSOC);
        $overrides = $pdo->query(
            'SELECT o.*, u.name, u.email FROM user_quota_overrides o JOIN users u ON u.id = o.user_id ORDER BY o.id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode([
            'enforcement_mode' => QuotaManager::mode($config),
            'profiles'         => $profiles,
            'overrides'        => $overrides,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'budgets') {
        Rbac::requirePermission($user, 'budgets.manage', $config);
        $providers = $pdo->query('SELECT code, display_name, is_enabled FROM ai_providers ORDER BY code ASC')->fetchAll(PDO::FETCH_ASSOC);
        $budgets = [];
        foreach ($providers as $p) {
            $budgets[] = BudgetGuard::evaluateProvider($pdo, (string) $p['code']);
        }
        $alerts = $pdo->query('SELECT * FROM budget_alerts_log ORDER BY created_at DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['providers' => $providers, 'budgets' => $budgets, 'alerts' => $alerts], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'pricing') {
        Rbac::requirePermission($user, 'budgets.manage', $config);
        $rows = $pdo->query(
            'SELECT m.id AS model_id, m.provider_code, m.model_key, m.tier, m.is_enabled,
                    p.id AS pricing_id, p.input_per_1m_usd, p.output_per_1m_usd, p.reasoning_per_1m_usd,
                    p.effective_from, p.effective_to, p.source_note
             FROM ai_models m
             LEFT JOIN ai_model_pricing p
               ON p.model_id = m.id
              AND p.effective_from <= CURRENT_TIMESTAMP
              AND (p.effective_to IS NULL OR p.effective_to > CURRENT_TIMESTAMP)
             ORDER BY m.provider_code, m.tier, m.model_key'
        )->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['pricing' => $rows], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'audit') {
        Rbac::requirePermission($user, 'audit.view', $config);
        $logs = $pdo->query(
            'SELECT a.*, u.email AS actor_email
             FROM admin_audit_logs a
             LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.created_at DESC LIMIT 150'
        )->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['audit_logs' => $logs], JSON_UNESCAPED_UNICODE);
        exit;
    }

    fail(400, 'Action GET non reconnue.');
}

if ($method !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

if ($action === 'change_role') {
    Rbac::requirePermission($user, 'roles.assign', $config);
    $res = Rbac::changeUserRole(
        $pdo,
        $user,
        (int) ($input['user_id'] ?? 0),
        (string) ($input['role'] ?? ''),
        (string) ($input['reason'] ?? '')
    );
    if (empty($res['ok'])) {
        fail((int) ($res['status'] ?? 400), (string) ($res['error'] ?? 'Erreur.'));
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'set_active') {
    $res = Rbac::setUserActive(
        $pdo,
        $user,
        (int) ($input['user_id'] ?? 0),
        (bool) ($input['is_active'] ?? false),
        (string) ($input['disabled_reason'] ?? '')
    );
    if (empty($res['ok'])) {
        fail((int) ($res['status'] ?? 400), (string) ($res['error'] ?? 'Erreur.'));
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'force_logout') {
    $targetId = (int) ($input['user_id'] ?? 0);
    if ($targetId <= 0) {
        fail(400, 'user_id invalide.');
    }
    if ($role !== 'super_admin') {
        $chk = $pdo->prepare('SELECT role, department FROM users WHERE id = ?');
        $chk->execute([$targetId]);
        $t = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$t || $t['role'] !== 'student' || DocumentAccessGuard::norm($t['department']) !== DocumentAccessGuard::norm($user['department'] ?? '')) {
            fail(403, 'Accès refusé pour déconnecter cet utilisateur.');
        }
    }
    $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$targetId]);
    SessionManager::revokeUserSessions($pdo, $targetId);
    Rbac::auditLog($pdo, (int) $user['id'], 'user.force_logout', 'user', (string) $targetId, [], [], (string) ($input['reason'] ?? ''));
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'set_quota_profile') {
    Rbac::requirePermission($user, 'quotas.manage', $config);
    $targetRole = strtolower(trim((string) ($input['role'] ?? '')));
    if (!in_array($targetRole, DocumentAccessGuard::VALID_ROLES, true)) {
        fail(422, 'Rôle invalide.');
    }
    $rpm   = isset($input['rpm_limit']) && $input['rpm_limit'] !== '' ? max(1, (int) $input['rpm_limit']) : null;
    $daily = isset($input['daily_token_limit']) && $input['daily_token_limit'] !== '' ? max(1000, (int) $input['daily_token_limit']) : null;

    $pdo->prepare(
        'INSERT INTO quota_profiles (role, rpm_limit, daily_token_limit, is_active, updated_at)
         VALUES (?, ?, ?, TRUE, CURRENT_TIMESTAMP)
         ON CONFLICT (role) DO UPDATE SET
            rpm_limit = EXCLUDED.rpm_limit,
            daily_token_limit = EXCLUDED.daily_token_limit,
            is_active = TRUE,
            updated_at = CURRENT_TIMESTAMP'
    )->execute([$targetRole, $rpm, $daily]);
    Rbac::auditLog($pdo, (int) $user['id'], 'quota.profile_updated', 'quota_profile', $targetRole, [], ['rpm_limit' => $rpm, 'daily_token_limit' => $daily], (string) ($input['reason'] ?? ''));
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'set_quota_override') {
    Rbac::requirePermission($user, 'quotas.manage', $config);
    $targetId = (int) ($input['user_id'] ?? 0);
    if ($targetId <= 0) {
        fail(400, 'user_id invalide.');
    }
    $rpm   = isset($input['rpm_limit']) && $input['rpm_limit'] !== '' ? max(1, (int) $input['rpm_limit']) : null;
    $daily = isset($input['daily_token_limit']) && $input['daily_token_limit'] !== '' ? max(1000, (int) $input['daily_token_limit']) : null;
    $exp   = !empty($input['expires_at']) ? (string) $input['expires_at'] : null;
    $reason = mb_substr(trim((string) ($input['reason'] ?? '')), 0, 400);

    $pdo->prepare(
        'INSERT INTO user_quota_overrides (user_id, rpm_limit, daily_token_limit, expires_at, granted_by, reason)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$targetId, $rpm, $daily, $exp, (int) $user['id'], $reason]);
    Rbac::auditLog($pdo, (int) $user['id'], 'quota.override_granted', 'user', (string) $targetId, [], ['rpm_limit' => $rpm, 'daily_token_limit' => $daily, 'expires_at' => $exp], $reason);
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'set_budget') {
    Rbac::requirePermission($user, 'budgets.manage', $config);
    $provCode = strtolower(trim((string) ($input['provider_code'] ?? '')));
    if (!in_array($provCode, ['gemini', 'claude', 'openai'], true)) {
        fail(422, 'Fournisseur invalide.');
    }
    $limitUsd = isset($input['monthly_limit_usd']) && $input['monthly_limit_usd'] !== '' ? (float) $input['monthly_limit_usd'] : null;
    if ($limitUsd !== null && $limitUsd <= 0) {
        fail(422, 'monthly_limit_usd doit être strictement positif.');
    }
    $restrict90 = array_key_exists('restrict_expert_at_90', $input) ? (bool) $input['restrict_expert_at_90'] : true;
    $block100   = array_key_exists('block_costly_at_100', $input) ? (bool) $input['block_costly_at_100'] : true;
    $isActive   = $limitUsd !== null;

    $pdo->prepare(
        'INSERT INTO provider_budgets (provider_code, monthly_limit_usd, warn_pct, alert_pct, restrict_expert_at_90, block_costly_at_100, is_active, updated_at)
         VALUES (?, ?, 80, 90, ?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT (provider_code) DO UPDATE SET
            monthly_limit_usd = EXCLUDED.monthly_limit_usd,
            restrict_expert_at_90 = EXCLUDED.restrict_expert_at_90,
            block_costly_at_100 = EXCLUDED.block_costly_at_100,
            is_active = EXCLUDED.is_active,
            updated_at = CURRENT_TIMESTAMP'
    )->execute([$provCode, $limitUsd, $restrict90 ? 'true' : 'false', $block100 ? 'true' : 'false', $isActive ? 'true' : 'false']);

    Rbac::auditLog($pdo, (int) $user['id'], 'budget.updated', 'provider', $provCode, [], ['monthly_limit_usd' => $limitUsd, 'restrict_expert_at_90' => $restrict90, 'block_costly_at_100' => $block100], (string) ($input['reason'] ?? ''));
    echo json_encode(['ok' => true, 'budget' => BudgetGuard::evaluateProvider($pdo, $provCode)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'set_pricing') {
    Rbac::requirePermission($user, 'budgets.manage', $config);
    $modelId = (int) ($input['model_id'] ?? 0);
    $inRate  = isset($input['input_per_1m_usd']) && $input['input_per_1m_usd'] !== '' ? (float) $input['input_per_1m_usd'] : -1;
    $outRate = isset($input['output_per_1m_usd']) && $input['output_per_1m_usd'] !== '' ? (float) $input['output_per_1m_usd'] : -1;
    $reasRate = isset($input['reasoning_per_1m_usd']) && $input['reasoning_per_1m_usd'] !== '' ? (float) $input['reasoning_per_1m_usd'] : null;
    $note    = mb_substr(trim((string) ($input['source_note'] ?? '')), 0, 255);

    if ($modelId <= 0 || $inRate < 0 || $outRate < 0 || ($reasRate !== null && $reasRate < 0)) {
        fail(422, 'model_id et tarifs >= 0 obligatoires.');
    }

    $pdo->beginTransaction();
    try {
        $chk = $pdo->prepare('SELECT id, provider_code, model_key FROM ai_models WHERE id = ?');
        $chk->execute([$modelId]);
        $modelRow = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$modelRow) {
            $pdo->rollBack();
            fail(404, 'Modèle introuvable.');
        }
        $pdo->prepare(
            'UPDATE ai_model_pricing SET effective_to = CURRENT_TIMESTAMP WHERE model_id = ? AND effective_to IS NULL'
        )->execute([$modelId]);
        $ins = $pdo->prepare(
            'INSERT INTO ai_model_pricing (model_id, input_per_1m_usd, output_per_1m_usd, reasoning_per_1m_usd, source_note)
             VALUES (?, ?, ?, ?, ?) RETURNING id'
        );
        $ins->execute([$modelId, $inRate, $outRate, $reasRate, $note]);
        $pid = (int) $ins->fetchColumn();
        Rbac::auditLog($pdo, (int) $user['id'], 'pricing.updated', 'ai_model', (string) $modelId, [], [
            'pricing_id' => $pid, 'input_per_1m_usd' => $inRate, 'output_per_1m_usd' => $outRate, 'reasoning_per_1m_usd' => $reasRate,
        ], $note);
        $pdo->commit();
        echo json_encode(['ok' => true, 'pricing_id' => $pid], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'reconcile_cost') {
    Rbac::requirePermission($user, 'budgets.manage', $config);
    $res = UsageAndCostLogger::recordCostReconciliation(
        $pdo,
        (int) ($input['call_log_id'] ?? 0),
        (string) ($input['entry_type'] ?? 'provider_reconciliation'),
        (string) ($input['cost_status'] ?? 'confirmed'),
        array_key_exists('cost_usd', $input) && $input['cost_usd'] !== null && $input['cost_usd'] !== '' ? (float) $input['cost_usd'] : null,
        (int) $user['id'],
        (string) ($input['note'] ?? '')
    );
    if (empty($res['ok'])) {
        fail(422, (string) ($res['error'] ?? 'Erreur de réconciliation.'));
    }
    Rbac::auditLog($pdo, (int) $user['id'], 'cost.reconciled', 'ai_call_log', (string) ($input['call_log_id'] ?? ''), [], $res, (string) ($input['note'] ?? ''));
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

fail(400, 'Action POST non reconnue.');
