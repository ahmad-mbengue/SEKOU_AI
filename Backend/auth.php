<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/mailer.php';

// Hash factice : le temps de réponse est le même si l'email n'existe pas
const DUMMY_HASH = '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZabcde';

const CODE_TTL          = 900; // un code est valable 15 minutes
const CODE_MAX_ATTEMPTS = 5;   // 5 essais par code
const RESEND_COOLDOWN   = 60;  // 1 minute entre deux envois

$action = $_GET['action'] ?? '';
$input  = json_decode(file_get_contents('php://input'), true) ?: [];

//Outils

function out(array $data): void {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}

function require_post(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        fail(405, 'Méthode non autorisée.');
    }
}

function client_ip(): string {
    $trustProxy = filter_var(getenv('TRUST_PROXY') ?: false, FILTER_VALIDATE_BOOLEAN);
    if ($trustProxy) {
        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded !== '') {
            // M-02 : prend l'IP la plus à droite ajoutée par le reverse proxy de confiance (anti-spoofing client)
            $parts = array_reverse(array_map('trim', explode(',', $forwarded)));
            foreach ($parts as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'inconnue';
}

function clean_email($value): string {
    return strtolower(trim((string) $value));
}

function check_email(string $email): void {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        fail(400, 'Adresse email invalide.');
    }
}

function check_new_password(string $password, string $confirm): void {
    if (strlen($password) < 8 || strlen($password) > 72) {
        fail(400, 'Le mot de passe doit faire entre 8 et 72 caractères.');
    }
    if ($password !== $confirm) {
        fail(400, 'Les deux mots de passe ne sont pas identiques.');
    }
}

function find_user(string $email) {
    $st = db()->prepare(
        'SELECT id, name, first_name, last_name, email, password_hash, role, department, level,
                academic_year, track_id, is_active, disabled_at, disabled_reason, session_version,
                email_verified_at
         FROM users WHERE email = ?'
    );
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function clean_person_name($value, string $fieldLabel): string {
    $v = trim(preg_replace('/\s+/u', ' ', (string) ($value ?? '')) ?? '');
    if (mb_strlen($v) < 2 || mb_strlen($v) > 80) {
        fail(400, "Le champ {$fieldLabel} doit contenir entre 2 et 80 caractères.");
    }
    if (!preg_match('/^[\p{L}\'\-\s]+$/u', $v)) {
        fail(400, "Le champ {$fieldLabel} contient des caractères non autorisés.");
    }
    return $v;
}

function check_academic_year($value): string {
    $y = trim((string) ($value ?? ''));
    if (!preg_match('/^(20[2-4][0-9])-(20[2-4][0-9])$/', $y, $m)) {
        fail(400, "Année universitaire invalide (format attendu : AAAA-AAAA, ex. 2025-2026).");
    }
    if ((int) $m[2] !== (int) $m[1] + 1) {
        fail(400, "Année universitaire incohérente (ex. 2025-2026 ou 2026-2027).");
    }
    return $y;
}

function sekou_register_options(PDO $pdo): array {
    $depts = [];
    $levels = [];
    $tracks = [];
    $years = [];

    try {
        $depts = $pdo->query("SELECT id, code, name FROM academic_departments WHERE is_active = TRUE AND name <> 'ESP' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $levels = $pdo->query("SELECT id, code, label, cycle FROM academic_levels WHERE is_active = TRUE ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $tracks = $pdo->query("SELECT t.id, t.code, t.name, d.name AS department_name FROM academic_tracks t JOIN academic_departments d ON d.id = t.department_id WHERE t.is_active = TRUE ORDER BY t.id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $years = $pdo->query("SELECT label, is_current FROM academic_years ORDER BY is_current DESC, label DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('register_options fallback: ' . $e->getMessage());
    }

    if (empty($depts)) {
        $depts = [['id' => 1, 'code' => 'DGI', 'name' => 'Genie Informatique']];
    }
    if (empty($levels)) {
        $levels = [
            ['id' => 1, 'code' => 'DUT1', 'label' => 'DUT 1ère année', 'cycle' => 'DUT'],
            ['id' => 2, 'code' => 'DUT2', 'label' => 'DUT 2ème année', 'cycle' => 'DUT'],
            ['id' => 3, 'code' => 'L1',   'label' => 'Licence 1',      'cycle' => 'Licence'],
            ['id' => 4, 'code' => 'L2',   'label' => 'Licence 2',      'cycle' => 'Licence'],
            ['id' => 5, 'code' => 'L3',   'label' => 'Licence 3',      'cycle' => 'Licence'],
        ];
    }

    $curYear = (int) date('Y');
    $curMonth = (int) date('n');
    $startYear = $curMonth >= 9 ? $curYear : ($curYear - 1);
    $defaultYear = "{$startYear}-" . ($startYear + 1);

    $yearLabels = [];
    foreach ($years as $yr) {
        $lbl = trim((string) ($yr['label'] ?? ''));
        if ($lbl !== '' && !in_array($lbl, $yearLabels, true)) {
            $yearLabels[] = $lbl;
            if (!empty($yr['is_current'])) {
                $defaultYear = $lbl;
            }
        }
    }
    foreach ([$startYear + 1, $startYear, $startYear - 1, $startYear - 2] as $sy) {
        $lbl = "{$sy}-" . ($sy + 1);
        if (!in_array($lbl, $yearLabels, true)) {
            $yearLabels[] = $lbl;
        }
    }
    rsort($yearLabels);

    return [
        'departments'    => $depts,
        'levels'         => $levels,
        'tracks'         => $tracks,
        'academic_years' => $yearLabels,
        'default_year'   => $defaultYear,
    ];
}

function start_session(array $u): void {
    SessionManager::bindAuthenticatedUser($u);
}

function user_role_label(string $role): string {
    return match ($role) {
        'super_admin' => 'Super Admin',
        'admin'       => 'Administrateur',
        'delegue'     => 'Délégué',
        default       => 'Étudiant',
    };
}

function user_role_capabilities(string $role): array {
    return match ($role) {
        'super_admin' => [
            'Accès complet à tous les documents ESP, départements et promotions',
            'Importation, modification, suppression logique, restauration et purge définitive',
            'Gestion globale des utilisateurs, rôles RBAC et sessions',
            'Accès complet au Monitoring IA, coûts financiers, budgets et quotas',
        ],
        'admin' => [
            'Consultation et gestion des documents de ton département',
            'Importation, modification et suppression logique dans ton département',
            'Gestion quotidienne des étudiants et exceptions de parcours',
            'Accès aux statistiques générales du Monitoring IA',
        ],
        'delegue' => [
            'Consultation et téléchargement des documents de ta promotion et de l’ESP',
            'Importation, modification et suppression logique des documents de ta promotion',
            'Réindexation RAG des documents de ta promotion',
        ],
        default => [
            'Assistant IA Sekou (Auto, Rapide, Avancé, Expert)',
            'Consultation, recherche RAG et téléchargement des cours autorisés',
            'Gestion de ton parcours académique (3 modifications / mois) et de tes discussions',
        ],
    };
}

function user_payload(array $u): array {
    global $config;
    $effRole = DocumentAccessGuard::resolveRole($u, $config) ?? 'student';
    return [
        'id'                  => (int) $u['id'],
        'name'                => $u['name'],
        'first_name'          => (string) ($u['first_name'] ?? ''),
        'last_name'           => (string) ($u['last_name'] ?? ''),
        'email'               => $u['email'],
        'role'                => $effRole,
        'role_label'          => user_role_label($effRole),
        'department'          => $u['department'] ?? 'Genie Informatique',
        'level'               => $u['level'] ?? '2A',
        'academic_year'       => (string) ($u['academic_year'] ?? ''),
        'track_id'            => isset($u['track_id']) && $u['track_id'] !== null ? (int) $u['track_id'] : null,
        'track_code'          => $u['track_code'] ?? null,
        'track_name'          => $u['track_name'] ?? null,
        'email_verified'      => !empty($u['email_verified_at']),
        'is_active'           => array_key_exists('is_active', $u) ? (bool) $u['is_active'] : true,
        'created_at'          => $u['created_at'] ?? null,
        'can_manage_docs'     => is_doc_manager($u),
        'can_view_monitoring' => Rbac::hasPermission($u, 'monitoring.view_general', $config),
        'is_super_admin'      => $effRole === 'super_admin',
        'capabilities'        => user_role_capabilities($effRole),
        'preferences'         => sekou_sanitize_user_preferences($u['preferences_json'] ?? []),
    ];
}

//Limites de tentatives
function throttle_check(string $bucket, int $max, int $windowSeconds): void {
    $st = db()->prepare(
        "SELECT COUNT(*) FROM rate_limits
         WHERE bucket = ? AND created_at > CURRENT_TIMESTAMP - (CAST(? AS integer) * INTERVAL '1 second')"
    );
    $st->execute([$bucket, $windowSeconds]);
    if ((int) $st->fetchColumn() >= $max) {
        fail(429, 'Trop de tentatives. Réessaie dans quelques minutes.');
    }
}

function throttle_hit(string $bucket): void {
    db()->prepare('INSERT INTO rate_limits (bucket) VALUES (?)')->execute([$bucket]);
    if (random_int(1, 50) === 1) { // ménage de temps en temps
        db()->exec("DELETE FROM rate_limits WHERE created_at < CURRENT_TIMESTAMP - INTERVAL '1 day'");
    }
}

//Codes envoyés par email
// Renvoie 'sent', 'wait' (trop de demandes) ou 'error' (email non parti)
function issue_code(int $userId, string $purpose, string $email): string {
    $pdo = db();

    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM rate_limits
         WHERE bucket = ? AND created_at > CURRENT_TIMESTAMP - (CAST(? AS integer) * INTERVAL '1 second')"
    );
    $st->execute(["send:$email", 3600]);
    if ((int) $st->fetchColumn() >= 5) { // 5 codes par heure et par adresse
        return 'wait';
    }

    $st = $pdo->prepare(
        "SELECT 1 FROM email_codes
        WHERE user_id = ? AND purpose = ?
           AND created_at > CURRENT_TIMESTAMP - (CAST(? AS integer) * INTERVAL '1 second')"
    );
    $st->execute([$userId, $purpose, RESEND_COOLDOWN]);
    if ($st->fetchColumn()) {
        return 'wait';
    }

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

    $pdo->prepare('DELETE FROM email_codes WHERE user_id = ? AND purpose = ?')->execute([$userId, $purpose]);
    $pdo->prepare(
        "INSERT INTO email_codes (user_id, purpose, code_hash, expires_at)
         VALUES (?, ?, ?, CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'))"
    )->execute([$userId, $purpose, password_hash($code, PASSWORD_DEFAULT), CODE_TTL]);
    throttle_hit("send:$email");

    if ($purpose === 'verify') {
        $subject = 'Ton code de vérification';
        $intro   = 'Voici ton code pour confirmer ton adresse email :';
    } else {
        $subject = 'Réinitialisation de ton mot de passe';
        $intro   = 'Voici ton code pour choisir un nouveau mot de passe :';
    }
    $text = "$intro\n\n    $code\n\nCe code est valable 15 minutes. "
        . "Si tu n'es pas à l'origine de cette demande, ignore simplement ce message.";

    if (!send_mail($email, $subject, $text)) {
        $pdo->prepare('DELETE FROM email_codes WHERE user_id = ? AND purpose = ?')->execute([$userId, $purpose]);
        return 'error';
    }
    return 'sent';
}

// Vérifie un code ; il est supprimé s'il est bon, expiré ou essayé trop de fois
function check_code(int $userId, string $purpose, string $code): bool {
    $pdo = db();
    $st = $pdo->prepare(
        'SELECT id, code_hash, attempts,
                CASE WHEN expires_at > CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS valid
        FROM email_codes WHERE user_id = ? AND purpose = ?
        ORDER BY id DESC LIMIT 1'
    );
    $st->execute([$userId, $purpose]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }
    if ((int) $row['valid'] !== 1 || (int) $row['attempts'] >= CODE_MAX_ATTEMPTS) {
        $pdo->prepare('DELETE FROM email_codes WHERE id = ?')->execute([$row['id']]);
        return false;
    }
    $pdo->prepare('UPDATE email_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
    if (!password_verify($code, $row['code_hash'])) {
        return false;
    }
    $pdo->prepare('DELETE FROM email_codes WHERE id = ?')->execute([$row['id']]);
    return true;
}

// ===== Actions =====

switch ($action) {

    case 'register_options':
        out(sekou_register_options(db()));
        break;

    case 'save_preferences':
        require_post();
        $u = require_active_user();
        $cleanPrefs = sekou_sanitize_user_preferences($input['preferences'] ?? $input);
        db()->prepare('UPDATE users SET preferences_json = ?::jsonb WHERE id = ?')
            ->execute([json_encode($cleanPrefs, JSON_UNESCAPED_UNICODE), (int) $u['id']]);
        out(['ok' => true, 'preferences' => $cleanPrefs]);
        break;

    case 'me':
        $u = require_active_user();
        out(['user' => user_payload($u)]);
        break;

    case 'profile':
        $u = require_active_user();
        $pdo = db();
        $uid = (int) $u['id'];

        $convCount = 0;
        $msgCount  = 0;
        $trackUsed = 0;
        $todayReqs = 0;
        $todayToks = 0;
        $quotaLimits = ['rpm_limit' => null, 'daily_tokens' => null];
        $quotaMode   = 'observe';

        try {
            $stC = $pdo->prepare('SELECT COUNT(*)::int FROM conversations WHERE user_id = ?');
            $stC->execute([$uid]);
            $convCount = (int) $stC->fetchColumn();

            $stM = $pdo->prepare(
                'SELECT COUNT(*)::int FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = ?'
            );
            $stM->execute([$uid]);
            $msgCount = (int) $stM->fetchColumn();

            $stT = $pdo->prepare(
                "SELECT COUNT(*)::int FROM user_track_changes
                 WHERE user_id = ? AND is_initial_choice = FALSE AND is_admin_exception = FALSE
                   AND changed_at >= date_trunc('month', CURRENT_TIMESTAMP)"
            );
            $stT->execute([$uid]);
            $trackUsed = (int) $stT->fetchColumn();

            $dayKey = gmdate('Y-m-d');
            $stQ = $pdo->prepare(
                "SELECT request_count, token_count FROM user_quota_usage_windows
                 WHERE user_id = ? AND window_type = 'day' AND window_key = ?"
            );
            $stQ->execute([$uid, $dayKey]);
            $qRow = $stQ->fetch(PDO::FETCH_ASSOC);
            if ($qRow) {
                $todayReqs = (int) $qRow['request_count'];
                $todayToks = (int) $qRow['token_count'];
            }

            require_once __DIR__ . '/AI/QuotaManager.php';
            $quotaMode   = QuotaManager::mode($config);
            $quotaLimits = QuotaManager::getEffectiveLimits($pdo, $u, $config);
        } catch (Throwable $e) {
            error_log('Profile stats fallback: ' . $e->getMessage());
        }

        out([
            'user' => user_payload($u),
            'activity' => [
                'conversations_count' => $convCount,
                'messages_count'      => $msgCount,
                'track_changes_used'  => $trackUsed,
                'track_changes_max'   => 3,
                'today_requests'      => $todayReqs,
                'today_tokens'        => $todayToks,
                'quota_mode'          => $quotaMode,
                'rpm_limit'           => $quotaLimits['rpm_limit'] ?? null,
                'daily_token_limit'   => $quotaLimits['daily_tokens'] ?? null,
            ],
        ]);
        break;

    // Étape 1 de l'inscription : crée le compte (non vérifié) avec le profil académique ESP et envoie le code par email
    case 'register':
        require_post();
        $firstName    = clean_person_name($input['first_name'] ?? '', 'Prénom');
        $lastName     = clean_person_name($input['last_name'] ?? '', 'Nom');
        $department   = trim((string) ($input['department'] ?? ''));
        $level        = strtoupper(trim((string) ($input['level'] ?? '')));
        $academicYear = check_academic_year($input['academic_year'] ?? '');
        $trackIdRaw   = $input['track_id'] ?? null;
        $trackId      = ($trackIdRaw !== null && $trackIdRaw !== '') ? (int) $trackIdRaw : null;
        $email        = clean_email($input['email'] ?? '');
        $password     = (string) ($input['password'] ?? '');
        $confirm      = (string) ($input['confirm'] ?? '');

        check_email($email);
        check_new_password($password, $confirm);

        $pdo = db();
        $opts = sekou_register_options($pdo);

        // Validation stricte du département contre le référentiel actif (jamais 'ESP')
        $validDepts = array_map(static fn($d) => (string) $d['name'], $opts['departments']);
        if ($department === '' || !in_array($department, $validDepts, true)) {
            fail(400, 'Département invalide ou non disponible.');
        }

        // Validation stricte de la classe contre le référentiel actif (DUT1, DUT2, L1, L2, L3 uniquement — ZÉRO DIC)
        $validLevels = array_map(static fn($l) => strtoupper((string) $l['code']), $opts['levels']);
        if ($level === '' || !in_array($level, $validLevels, true)) {
            fail(400, 'Classe invalide. Choisis une classe du périmètre autorisé (DUT1, DUT2, L1, L2 ou L3).');
        }

        // Validation du parcours optionnel (GLSI / TR) lié au département choisi
        if ($trackId !== null) {
            $matchingTrack = false;
            foreach ($opts['tracks'] as $tr) {
                if ((int) $tr['id'] === $trackId && (string) ($tr['department_name'] ?? '') === $department) {
                    $matchingTrack = true;
                    break;
                }
            }
            if (!$matchingTrack) {
                fail(400, 'Parcours académique invalide pour ce département.');
            }
        }

        $bucket = 'register:' . client_ip();
        throttle_check($bucket, 10, 3600);
        throttle_hit($bucket);

        $u = find_user($email);
        if ($u && array_key_exists('is_active', $u) && !$u['is_active']) {
            fail(403, 'Ce compte a été désactivé. Contacte un administrateur.');
        }
        if ($u && $u['email_verified_at'] !== null) {
            fail(409, 'Cette adresse email est déjà utilisée.');
        }

        $fullName = mb_substr($firstName . ' ' . $lastName, 0, 100);
        $hash = password_hash($password, PASSWORD_DEFAULT);

        if ($u) { // inscription commencée mais jamais confirmée : on met à jour le profil complet
            $pdo->prepare(
                'UPDATE users
                 SET name = ?, first_name = ?, last_name = ?, department = ?, level = ?,
                     academic_year = ?, track_id = ?, password_hash = ?
                 WHERE id = ?'
            )->execute([$fullName, $firstName, $lastName, $department, $level, $academicYear, $trackId, $hash, $u['id']]);
            $userId = (int) $u['id'];
        } else {
            $st = $pdo->prepare(
                'INSERT INTO users (name, first_name, last_name, email, password_hash, role, department, level, academic_year, track_id)
                 VALUES (?, ?, ?, ?, ?, \'student\', ?, ?, ?, ?) RETURNING id'
            );
            $st->execute([$fullName, $firstName, $lastName, $email, $hash, $department, $level, $academicYear, $trackId]);
            $userId = (int) $st->fetchColumn();
        }

        if ($trackId !== null) {
            try {
                $pdo->prepare(
                    'INSERT INTO user_track_changes (user_id, old_track_id, new_track_id, is_initial_choice, is_admin_exception, reason)
                     VALUES (?, NULL, ?, TRUE, FALSE, ?)'
                )->execute([$userId, $trackId, 'Choix initial lors de l\'inscription']);
            } catch (Throwable $e) {
                // Non bloquant
            }
        }

        if (issue_code($userId, 'verify', $email) === 'error') {
            fail(502, "L'email n'a pas pu être envoyé. Réessaie plus tard.");
        }
        out(['status' => 'verify_needed', 'email' => $email]);
        break;

    // Étape 2 : l'utilisateur saisit le code reçu par email pour activer son compte puis se connecter
    case 'verify':
        require_post();
        $email = clean_email($input['email'] ?? '');
        $code  = preg_replace('/\D/', '', (string) ($input['code'] ?? ''));

        $bucket = 'verify:' . client_ip();
        throttle_check($bucket, 30, 3600);
        throttle_hit($bucket);

        $u = find_user($email);
        if (!$u) {
            fail(400, 'Code incorrect ou expiré.');
        }
        if ($u['email_verified_at'] !== null) {
            fail(409, 'Ce compte est déjà vérifié. Connecte-toi.');
        }
        if (strlen($code) !== 6 || !check_code((int) $u['id'], 'verify', $code)) {
            fail(400, 'Code incorrect ou expiré.');
        }

        db()->prepare('UPDATE users SET email_verified_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$u['id']]);
        out([
            'ok'       => true,
            'verified' => true,
            'email'    => $u['email'],
            'message'  => 'Compte vérifié avec succès ! Tu peux maintenant te connecter.',
        ]);
        break;

    case 'resend':
        require_post();
        $email = clean_email($input['email'] ?? '');

        $bucket = 'resend:' . client_ip();
        throttle_check($bucket, 10, 3600);
        throttle_hit($bucket);

        $u = find_user($email);
        if ($u && $u['email_verified_at'] === null) {
            $r = issue_code((int) $u['id'], 'verify', $email);
            if ($r === 'wait') {
                fail(429, 'Patiente une minute avant de redemander un code.');
            }
            if ($r === 'error') {
                fail(502, "L'email n'a pas pu être envoyé. Réessaie plus tard.");
            }
        }
        out(['ok' => true]); // même réponse que le compte existe ou non
        break;

    case 'login':
        require_post();
        $email    = clean_email($input['email'] ?? '');
        $password = (string) ($input['password'] ?? '');

        $byEmail = 'login:' . $email;
        $byIp    = 'loginip:' . client_ip();
        throttle_check($byEmail, 5, 900); // 5 échecs par adresse et par 15 minutes
        throttle_check($byIp, 30, 900);

        $u  = find_user($email);
        $ok = password_verify($password, $u['password_hash'] ?? DUMMY_HASH) && $u;
        if (!$ok) {
            throttle_hit($byEmail);
            throttle_hit($byIp);
            usleep(500000);
            fail(401, 'Email ou mot de passe incorrect.');
        }

        if (array_key_exists('is_active', $u) && !$u['is_active']) {
            $reason = trim((string) ($u['disabled_reason'] ?? ''));
            $msg = 'Ce compte a été désactivé.' . ($reason !== '' ? " Motif : {$reason}" : '');
            fail(403, $msg);
        }

        if ($u['email_verified_at'] === null) { // bon mot de passe mais email jamais confirmé
            issue_code((int) $u['id'], 'verify', $email);
            http_response_code(403);
            out([
                'error'              => "Ton adresse email n'est pas encore vérifiée. Un code vient de t'être envoyé.",
                'needs_verification' => true,
                'email'              => $email,
            ]);
            exit;
        }

        start_session($u);
        out(['user' => user_payload($u)]);
        break;

    // Mot de passe oublié : on envoie un code (même réponse si le compte n'existe pas)
    case 'forgot':
        require_post();
        $email = clean_email($input['email'] ?? '');

        $bucket = 'forgot:' . client_ip();
        throttle_check($bucket, 10, 3600);
        throttle_hit($bucket);

        $u = find_user($email);
        if ($u && $u['email_verified_at'] !== null) {
            issue_code((int) $u['id'], 'reset', $email);
        }
        out(['ok' => true]);
        break;

    case 'reset':
        require_post();
        $email    = clean_email($input['email'] ?? '');
        $code     = preg_replace('/\D/', '', (string) ($input['code'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $confirm  = (string) ($input['confirm'] ?? '');
        check_new_password($password, $confirm);

        $bucket = 'reset:' . client_ip();
        throttle_check($bucket, 30, 3600);
        throttle_hit($bucket);

        $u = find_user($email);
        if (!$u || $u['email_verified_at'] === null
            || strlen($code) !== 6 || !check_code((int) $u['id'], 'reset', $code)) {
            fail(400, 'Code incorrect ou expiré.');
        }

        // E-05 : réinitialiser le mot de passe révoque immédiatement toutes les sessions actives
        db()->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        SessionManager::revokeUserSessions(db(), (int) $u['id']);
        db()->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute(['login:' . $email]); // lève un éventuel blocage
        out(['ok' => true]);
        break;

    case 'logout':
        require_post();
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => $p['samesite'],
        ]);
        session_destroy();
        out(['ok' => true]);
        break;

    default:
        fail(400, 'Action inconnue.');
}