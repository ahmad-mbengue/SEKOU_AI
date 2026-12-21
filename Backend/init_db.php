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

    // Option 2 (Render sans Shell) : bootstrap unique du premier super_admin via variable d'environnement temporaire.
    // Aucun e-mail code en dur ; se desactive definitivement des qu'au moins un super_admin actif existe en base.
    $bootstrapEmail = strtolower(trim((string) (getenv('BOOTSTRAP_SUPER_ADMIN_EMAIL') ?: '')));
    if ($bootstrapEmail !== '' && filter_var($bootstrapEmail, FILTER_VALIDATE_EMAIL)) {
        $pdo->beginTransaction();
        try {
            $existing = $pdo->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = TRUE FOR UPDATE")
                ->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($existing)) {
                $pdo->commit();
                fwrite(STDOUT, "Bootstrap super_admin ignore (au moins un super_admin actif existe deja). Supprimez BOOTSTRAP_SUPER_ADMIN_EMAIL de Render.\n");
            } else {
                $st = $pdo->prepare('SELECT id, role, is_active, email_verified_at FROM users WHERE email = ? FOR UPDATE');
                $st->execute([$bootstrapEmail]);
                $target = $st->fetch(PDO::FETCH_ASSOC);
                if ($target && $target['is_active'] && !empty($target['email_verified_at'])) {
                    $oldRole = (string) $target['role'];
                    $tid = (int) $target['id'];
                    $pdo->prepare("UPDATE users SET role = 'super_admin', session_version = session_version + 1 WHERE id = ?")
                        ->execute([$tid]);
                    $pdo->prepare("UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP, payload = '' WHERE user_id = ? AND revoked_at IS NULL")
                        ->execute([$tid]);
                    $pdo->prepare(
                        'INSERT INTO admin_audit_logs (actor_user_id, action, target_type, target_id, before_state, after_state, reason)
                         VALUES (NULL, \'super_admin.bootstrapped_env\', \'user\', ?, ?::jsonb, ?::jsonb, ?)'
                    )->execute([
                        (string) $tid,
                        json_encode(['role' => $oldRole], JSON_UNESCAPED_UNICODE),
                        json_encode(['role' => 'super_admin'], JSON_UNESCAPED_UNICODE),
                        'Bootstrap initial via variable temporaire BOOTSTRAP_SUPER_ADMIN_EMAIL',
                    ]);
                    $pdo->commit();
                    fwrite(STDOUT, "Bootstrap super_admin effectue pour utilisateur #{$tid}. Supprimez maintenant BOOTSTRAP_SUPER_ADMIN_EMAIL de Render.\n");
                } else {
                    $pdo->commit();
                    fwrite(STDOUT, "Bootstrap super_admin en attente : compte cible introuvable, inactif ou non verifie.\n");
                }
            }
        } catch (Throwable $be) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fwrite(STDERR, "Avertissement bootstrap super_admin ignore : " . $be->getMessage() . "\n");
        }
    }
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
