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

try {
    $pdo = new PDO(
        "pgsql:host={$c['host']};port={$c['port']};dbname={$c['name']}",
        $c['user'],
        $c['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $sql = file_get_contents(__DIR__ . '/schema.sql');
    if ($sql !== false) {
        $pdo->exec($sql);
        fwrite(STDOUT, "Schema PostgreSQL initialise/verifie avec succes.\n");
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Initialisation schema ignoree : " . $e->getMessage() . "\n");
}
