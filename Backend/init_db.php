<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$config = require __DIR__ . '/config.php';
$c = $config['db'];

if (empty($c['host']) || empty($c['name']) || empty($c['user'])) {
    exit(0);
}

$allowFail = filter_var(getenv('INIT_DB_ALLOW_FAIL') ?: false, FILTER_VALIDATE_BOOLEAN);

$pdo = null;
$lastError = null;
for ($attempt = 1; $attempt <= 5; $attempt++) {
    try {
        $pdo = new PDO(
            "pgsql:host={$c['host']};port={$c['port']};dbname={$c['name']}",
            $c['user'],
            $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        break;
    } catch (Throwable $e) {
        $lastError = $e;
        if ($attempt < 5) {
            sleep(2);
        }
    }
}

if (!$pdo) {
    fwrite(STDERR, "ERREUR init_db : connexion PostgreSQL impossible (" . ($lastError ? $lastError->getMessage() : 'inconnue') . ")\n");
    exit($allowFail ? 0 : 1);
}

$lockKey = 73452101;
$locked = false;
try {
    // Verrou consultatif PostgreSQL : empêche deux conteneurs Render en démarrage simultané d'exécuter les DDL en parallèle
    $pdo->exec("SELECT pg_advisory_lock({$lockKey})");
    $locked = true;

    $sql = file_get_contents(__DIR__ . '/schema.sql');
    if ($sql === false) {
        throw new RuntimeException('Fichier Backend/schema.sql illisible.');
    }
    $pdo->exec($sql);
    fwrite(STDOUT, "Schema PostgreSQL initialise/verifie avec succes.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "ERREUR init_db : echec initialisation schema PostgreSQL : " . $e->getMessage() . "\n");
    exit($allowFail ? 0 : 1);
} finally {
    if ($locked) {
        try {
            $pdo->exec("SELECT pg_advisory_unlock({$lockKey})");
        } catch (Throwable $e) {
            // Libération automatique à la fermeture de session
        }
    }
}
