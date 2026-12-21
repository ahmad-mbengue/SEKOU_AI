<?php
// Outil CLI de mesure tokens / latence / coûts sur ai_call_logs (Lot 4 — LECTURE SEULE)
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';

$pdo = db();
$pdo->beginTransaction();
$pdo->exec('SET TRANSACTION READ ONLY');

echo "=== SEKOU AI — Rapport Consommation & Latence (30 derniers jours) ===\n\n";
$rows = $pdo->query(
    "SELECT
        operation_type,
        resolved_tier,
        model_key,
        COUNT(*)::int AS calls,
        COALESCE(ROUND(AVG(input_tokens))::int, 0) AS avg_in,
        COALESCE(ROUND(AVG(output_tokens))::int, 0) AS avg_out,
        COALESCE(ROUND(AVG(latency_ms))::int, 0) AS avg_ms,
        COUNT(*) FILTER (WHERE status <> 'success')::int AS errors
     FROM ai_call_logs
     WHERE created_at >= CURRENT_TIMESTAMP - INTERVAL '30 days'
     GROUP BY 1, 2, 3
     ORDER BY calls DESC"
)->fetchAll(PDO::FETCH_ASSOC);

if (empty($rows)) {
    echo "Aucun appel enregistré dans ai_call_logs pour les 30 derniers jours.\n";
} else {
    foreach ($rows as $r) {
        echo sprintf(
            "%-12s | tier=%-8s | %-26s | calls=%4d | avg_in=%5d | avg_out=%5d | avg_ms=%5d | err=%d\n",
            $r['operation_type'],
            $r['resolved_tier'] ?? '-',
            $r['model_key'],
            $r['calls'],
            $r['avg_in'],
            $r['avg_out'],
            $r['avg_ms'],
            $r['errors']
        );
    }
}
$pdo->rollBack();
