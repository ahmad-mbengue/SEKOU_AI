<?php
// Bootstrap sécurisé du tout premier Super Admin (Lot 6)
// RÈGLES :
// - Exécutable uniquement en CLI par un opérateur contrôlé.
// - AUCUN e-mail ni identifiant codé en dur dans le code source.
// - Refuse définitivement de s'exécuter dès qu'au moins un super_admin actif existe en base.
// - Journalisé dans admin_audit_logs + incrémente session_version.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';
require_once __DIR__ . '/../Backend/Rbac.php';
require_once __DIR__ . '/../Backend/SessionManager.php';

$email = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--email=')) {
        $email = strtolower(trim(substr($arg, 8)));
    }
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage : php scripts/bootstrap_super_admin.php --email=\"utilisateur@domaine\"\n");
    exit(2);
}

$pdo = db();
$pdo->beginTransaction();
try {
    // Verrouille les éventuels super_admin existants
    $existing = $pdo->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = TRUE FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($existing)) {
        $pdo->rollBack();
        fwrite(STDERR, "REFUSÉ : au moins un super_admin actif existe déjà en base. Utilisez l'interface d'administration super_admin.\n");
        exit(1);
    }

    $st = $pdo->prepare('SELECT id, name, email, role, is_active, email_verified_at FROM users WHERE email = ? FOR UPDATE');
    $st->execute([$email]);
    $target = $st->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        $pdo->rollBack();
        fwrite(STDERR, "REFUSÉ : aucun compte trouvé pour cet e-mail.\n");
        exit(1);
    }
    if (empty($target['email_verified_at'])) {
        $pdo->rollBack();
        fwrite(STDERR, "REFUSÉ : le compte cible doit avoir une adresse e-mail vérifiée.\n");
        exit(1);
    }
    if (!$target['is_active']) {
        $pdo->rollBack();
        fwrite(STDERR, "REFUSÉ : le compte cible est désactivé.\n");
        exit(1);
    }

    $oldRole = (string) $target['role'];
    $pdo->prepare("UPDATE users SET role = 'super_admin', session_version = session_version + 1 WHERE id = ?")
        ->execute([$target['id']]);
    SessionManager::revokeUserSessions($pdo, (int) $target['id']);

    Rbac::auditLog(
        $pdo,
        null,
        'super_admin.bootstrapped',
        'user',
        (string) $target['id'],
        ['role' => $oldRole],
        ['role' => 'super_admin'],
        'Bootstrap initial CLI du premier super_admin'
    );
    $pdo->commit();
    fwrite(STDOUT, "SUCCÈS : utilisateur #{$target['id']} promu super_admin (bootstrap initial verrouillé désormais).\n");
    exit(0);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "ERREUR : " . $e->getMessage() . "\n");
    exit(1);
}
