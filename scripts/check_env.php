<?php
// Vérification strictement en LECTURE SEULE de l'environnement local (n'affiche JAMAIS de secrets).
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$config = require __DIR__ . '/../Backend/config.php';

echo "=== SEKOU AI — Vérification environnement local (LECTURE SEULE) ===\n";
echo "Note : ce script inspecte UNIQUEMENT l'environnement local courant.\n";
echo "       Les vérifications Render / assistant_ia_eida nécessitent docs/render_checklist.md.\n\n";

echo "[PHP]\n";
echo "  Version    : " . PHP_VERSION . " (" . (version_compare(PHP_VERSION, '8.2.0', '>=') ? 'OK' : 'WARN < 8.2') . ")\n";
$requiredExt = ['pdo', 'pdo_pgsql', 'curl', 'mbstring', 'json', 'openssl'];
foreach ($requiredExt as $ext) {
    echo sprintf("  Ext %-10s : %s\n", $ext, extension_loaded($ext) ? 'OK' : 'MISSING');
}

echo "\n[Variables d'environnement — présence uniquement, ZÉRO secret affiché]\n";
$envKeys = [
    'GEMINI_API_KEY',
    'GEMINI_MODEL',
    'GEMINI_FALLBACK_MODEL',
    'GEMINI_EMBEDDING_MODEL',
    'GEMINI_EMBEDDING_DIMS',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASS',
    'DATABASE_URL',
    'ALLOWED_ORIGIN',
    'ADMIN_EMAILS',
    'QUOTA_ENFORCEMENT_MODE',
    'SESSION_DRIVER',
    'ASYNC_JOBS_ENABLED',
    'ORCHESTRATOR_ENABLED',
    'CLAUDE_API_KEY',
    'OPENAI_API_KEY',
];
foreach ($envKeys as $k) {
    $v = getenv($k);
    $set = ($v !== false && trim((string) $v) !== '');
    echo sprintf("  %-26s : %s\n", $k, $set ? '[SET]' : '[MISSING]');
}

echo "\n[PostgreSQL local — lecture seule]\n";
$c = $config['db'];
echo "  Base cible configurée : " . ($c['name'] ?: '(vide)') . " (host=" . ($c['host'] ?: '?') . ", port=" . ($c['port'] ?: '?') . ")\n";

try {
    $pdo = new PDO(
        "pgsql:host={$c['host']};port={$c['port']};dbname={$c['name']}",
        $c['user'],
        $c['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->beginTransaction();
    $pdo->exec('SET TRANSACTION READ ONLY');

    $ver = (string) $pdo->query('SELECT version()')->fetchColumn();
    $maxConn = (string) $pdo->query('SHOW max_connections')->fetchColumn();
    echo "  Connexion  : OK\n";
    echo "  Version    : " . explode(',', $ver)[0] . "\n";
    echo "  max_conn   : {$maxConn}\n";

    $tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename")->fetchAll(PDO::FETCH_COLUMN);
    echo "  Tables (" . count($tables) . ") : " . implode(', ', $tables) . "\n";

    $exts = $pdo->query("SELECT name, installed_version FROM pg_available_extensions WHERE name IN ('vector', 'pg_trgm', 'unaccent') ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    if (empty($exts)) {
        echo "  Extensions : aucune parmi vector/pg_trgm/unaccent détectée\n";
    } else {
        foreach ($exts as $e) {
            echo sprintf("  Ext %-9s : disponible (installed=%s)\n", $e['name'], $e['installed_version'] ?: 'no');
        }
    }
    $hasVector = false;
    foreach ($exts as $e) {
        if ($e['name'] === 'vector') {
            $hasVector = true;
        }
    }
    if (!$hasVector) {
        echo "  Ext vector    : NON DISPONIBLE localement\n";
    }

    $pdo->rollBack();
} catch (Throwable $e) {
    echo "  Connexion  : ECHEC (" . $e->getMessage() . ")\n";
    exit(1);
}

echo "\nVérification locale terminée sans erreur.\n";
exit(0);
