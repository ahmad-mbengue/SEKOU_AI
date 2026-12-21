<?php
// API Monitoring IA intégré au tableau de bord administrateur existant (Lot 7)
// RÈGLES ABSOLUES :
// - Aucune conversation privée ni clé API exposée.
// - Séparation stricte : admin (stats générales) vs super_admin (coûts, budgets, quotas, top consommateurs, réconciliation).
// - Distinction impérative : coût estimé vs coût confirmé vs nombre d'appels à coût non vérifiable (JAMAIS 0).

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Rbac.php';
require_once __DIR__ . '/AI/BudgetGuard.php';
require_once __DIR__ . '/AI/QuotaManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    fail(405, 'Méthode non autorisée.');
}

$user = require_active_user();
Rbac::requirePermission($user, 'monitoring.view_general', $config);

$isSuperAdmin = Rbac::hasPermission($user, 'monitoring.view_financial', $config);
$period = strtolower(trim((string) ($_GET['period'] ?? 'month')));
$intervalSql = match ($period) {
    'day'   => "INTERVAL '1 day'",
    'week'  => "INTERVAL '7 days'",
    default => "INTERVAL '30 days'",
};
$period = in_array($period, ['day', 'week', 'month'], true) ? $period : 'month';

$pdo = db();

// 1. Statistiques générales (admin + super_admin) — ZÉRO texte privé
$general = $pdo->query(
    "SELECT
        COUNT(*)::int AS total_calls,
        COUNT(*) FILTER (WHERE status = 'success')::int AS success_calls,
        COUNT(*) FILTER (WHERE status = 'provider_error')::int AS provider_errors,
        COUNT(*) FILTER (WHERE status = 'timeout_uncertain')::int AS uncertain_timeouts,
        COUNT(*) FILTER (WHERE status = 'client_error')::int AS client_errors,
        COUNT(*) FILTER (WHERE is_fallback = TRUE)::int AS fallback_calls,
        COALESCE(SUM(input_tokens), 0)::bigint AS total_input_tokens,
        COALESCE(SUM(output_tokens), 0)::bigint AS total_output_tokens,
        COALESCE(SUM(reasoning_tokens), 0)::bigint AS total_reasoning_tokens,
        COALESCE(ROUND(AVG(latency_ms))::int, 0) AS avg_latency_ms,
        COALESCE(PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY latency_ms)::int, 0) AS p95_latency_ms
     FROM ai_call_logs
     WHERE created_at >= CURRENT_TIMESTAMP - {$intervalSql}"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$byModel = $pdo->query(
    "SELECT
        provider_code,
        model_key,
        COALESCE(resolved_tier, 'n/a') AS tier,
        COUNT(*)::int AS calls,
        COALESCE(SUM(input_tokens), 0)::bigint AS input_tokens,
        COALESCE(SUM(output_tokens), 0)::bigint AS output_tokens,
        COALESCE(SUM(reasoning_tokens), 0)::bigint AS reasoning_tokens,
        COALESCE(ROUND(AVG(latency_ms))::int, 0) AS avg_latency_ms,
        COUNT(*) FILTER (WHERE status <> 'success')::int AS errors
     FROM ai_call_logs
     WHERE created_at >= CURRENT_TIMESTAMP - {$intervalSql}
     GROUP BY 1, 2, 3
     ORDER BY calls DESC
     LIMIT 30"
)->fetchAll(PDO::FETCH_ASSOC);

$byOperation = $pdo->query(
    "SELECT
        operation_type,
        COUNT(*)::int AS calls,
        COALESCE(SUM(input_tokens), 0)::bigint AS input_tokens,
        COALESCE(SUM(output_tokens), 0)::bigint AS output_tokens
     FROM ai_call_logs
     WHERE created_at >= CURRENT_TIMESTAMP - {$intervalSql}
     GROUP BY 1
     ORDER BY calls DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$cacheStats = $pdo->query(
    "SELECT
        COUNT(*)::int AS total_chat_requests,
        COUNT(*) FILTER (WHERE cache_hit = TRUE)::int AS cache_hits
     FROM chat_logs
     WHERE created_at >= CURRENT_TIMESTAMP - {$intervalSql}"
)->fetch(PDO::FETCH_ASSOC) ?: ['total_chat_requests' => 0, 'cache_hits' => 0];

// Comparaisons jour / semaine / mois
$comparisons = $pdo->query(
    "SELECT
        COUNT(*) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '1 day')::int AS calls_day,
        COUNT(*) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days')::int AS calls_week,
        COUNT(*) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days')::int AS calls_month,
        COALESCE(SUM(COALESCE(input_tokens,0) + COALESCE(output_tokens,0)) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '1 day'), 0)::bigint AS tokens_day,
        COALESCE(SUM(COALESCE(input_tokens,0) + COALESCE(output_tokens,0)) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'), 0)::bigint AS tokens_week,
        COALESCE(SUM(COALESCE(input_tokens,0) + COALESCE(output_tokens,0)) FILTER (WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'), 0)::bigint AS tokens_month
     FROM ai_call_logs
     WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'"
)->fetch(PDO::FETCH_ASSOC) ?: [];

// Alertes anomalies de volume (pics > 3x moyenne horaire récente)
$anomalies = $pdo->query(
    "WITH hourly AS (
        SELECT date_trunc('hour', created_at) AS h, COUNT(*)::int AS c
        FROM ai_call_logs
        WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'
        GROUP BY 1
     ), stats AS (
        SELECT COALESCE(AVG(c), 0) AS avg_c FROM hourly
     )
     SELECT h AS hour_bucket, c AS call_count
     FROM hourly, stats
     WHERE avg_c > 0 AND c >= GREATEST(20, avg_c * 3)
     ORDER BY h DESC LIMIT 10"
)->fetchAll(PDO::FETCH_ASSOC);

$response = [
    'period'             => $period,
    'role'               => Rbac::role($user, $config),
    'can_view_financial' => $isSuperAdmin,
    'general'            => $general + $cacheStats,
    'comparisons'        => $comparisons,
    'by_model'           => $byModel,
    'by_operation'       => $byOperation,
    'anomalies'          => $anomalies,
];

// 2. Section financière, budgets et top consommateurs : STRICTEMENT réservée à super_admin
if ($isSuperAdmin) {
    $costSummary = $pdo->query(
        "SELECT
            provider_code,
            COALESCE(SUM(cost_usd) FILTER (WHERE cost_status = 'estimated'), 0)::numeric(12,6) AS estimated_usd,
            COALESCE(SUM(cost_usd) FILTER (WHERE cost_status = 'confirmed'), 0)::numeric(12,6) AS confirmed_usd,
            COUNT(*) FILTER (WHERE cost_status = 'estimated')::int AS estimated_calls,
            COUNT(*) FILTER (WHERE cost_status = 'confirmed')::int AS confirmed_calls,
            COUNT(*) FILTER (WHERE cost_status = 'unverifiable')::int AS unverifiable_calls
         FROM provider_cost_entries
         WHERE is_current = TRUE
           AND created_at >= CURRENT_TIMESTAMP - {$intervalSql}
         GROUP BY provider_code
         ORDER BY provider_code ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $dailySpend = $pdo->query(
        "SELECT
            to_char(date_trunc('day', created_at), 'YYYY-MM-DD') AS day,
            provider_code,
            COALESCE(SUM(cost_usd) FILTER (WHERE cost_status = 'estimated'), 0)::numeric(12,6) AS estimated_usd,
            COALESCE(SUM(cost_usd) FILTER (WHERE cost_status = 'confirmed'), 0)::numeric(12,6) AS confirmed_usd,
            COUNT(*) FILTER (WHERE cost_status = 'unverifiable')::int AS unverifiable_calls
         FROM provider_cost_entries
         WHERE is_current = TRUE
           AND created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'
         GROUP BY 1, 2
         ORDER BY 1 DESC LIMIT 60"
    )->fetchAll(PDO::FETCH_ASSOC);

    $topUsers = $pdo->query(
        "SELECT
            l.user_id,
            u.name,
            u.role,
            u.department,
            u.level,
            COUNT(*)::int AS calls,
            COALESCE(SUM(l.input_tokens), 0)::bigint AS input_tokens,
            COALESCE(SUM(l.output_tokens), 0)::bigint AS output_tokens,
            COALESCE(SUM(c.cost_usd) FILTER (WHERE c.cost_status IN ('estimated', 'confirmed')), 0)::numeric(12,6) AS tracked_usd,
            COUNT(*) FILTER (WHERE c.cost_status = 'unverifiable')::int AS unverifiable_calls
         FROM ai_call_logs l
         LEFT JOIN users u ON u.id = l.user_id
         LEFT JOIN provider_cost_entries c ON c.call_log_id = l.id AND c.is_current = TRUE
         WHERE l.created_at >= CURRENT_TIMESTAMP - {$intervalSql}
         GROUP BY l.user_id, u.name, u.role, u.department, u.level
         ORDER BY (COALESCE(SUM(l.input_tokens), 0) + COALESCE(SUM(l.output_tokens), 0)) DESC
         LIMIT 25"
    )->fetchAll(PDO::FETCH_ASSOC);

    $budgets = [];
    foreach (['gemini', 'claude', 'openai'] as $prov) {
        $budgets[] = BudgetGuard::evaluateProvider($pdo, $prov);
    }

    $missingPricing = $pdo->query(
        "SELECT m.id, m.provider_code, m.model_key, m.tier
         FROM ai_models m
         JOIN ai_providers p ON p.code = m.provider_code
         WHERE p.is_enabled = TRUE AND m.is_enabled = TRUE
           AND NOT EXISTS (
               SELECT 1 FROM ai_model_pricing pr
               WHERE pr.model_id = m.id
                 AND pr.effective_from <= CURRENT_TIMESTAMP
                 AND (pr.effective_to IS NULL OR pr.effective_to > CURRENT_TIMESTAMP)
           )
         ORDER BY m.provider_code, m.model_key"
    )->fetchAll(PDO::FETCH_ASSOC);

    $response['financial'] = [
        'quota_mode'             => QuotaManager::mode($config),
        'cost_summary'           => $costSummary,
        'daily_spend'            => $dailySpend,
        'top_users'              => $topUsers,
        'budgets'                => $budgets,
        'missing_pricing_models' => $missingPricing,
    ];
}

echo json_encode($response, JSON_UNESCAPED_UNICODE);
