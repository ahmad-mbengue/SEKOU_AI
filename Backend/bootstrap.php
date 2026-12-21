<?php
$config = require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
$allowedOrigins = array_values(array_filter(array_map('trim', explode(',', (string) ($config['allowed_origin'] ?? '')))));
$requestOrigin  = $_SERVER['HTTP_ORIGIN'] ?? '';
$isHttpsReq     = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$sameOrigin     = !empty($_SERVER['HTTP_HOST']) ? (($isHttpsReq ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']) : '';

$allowOrigin = $allowedOrigins[0] ?? '';
if ($requestOrigin !== '' && ($requestOrigin === $sameOrigin || in_array($requestOrigin, $allowedOrigins, true))) {
    $allowOrigin = $requestOrigin;
}
if ($allowOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $allowOrigin);
}
header('Access-Control-Allow-Credentials: true'); // nécessaire pour le cookie de session
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Vary: Origin');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

// Les POST doivent être du JSON (protection simple contre les formulaires venus d'autres sites)
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    fail(415, 'Content-Type application/json requis.');
}

require_once __DIR__ . '/DocumentAccessGuard.php';
require_once __DIR__ . '/Rbac.php';
require_once __DIR__ . '/SessionManager.php';

// Session : cookie gardé 30 jours, illisible par le JavaScript
$lifetime = 60 * 60 * 24 * 30;
ini_set('session.gc_maxlifetime', (string) $lifetime);
session_set_cookie_params([
    'lifetime' => $lifetime,
    'path'     => '/',
    'httponly' => true,
    'secure'   => (bool) ($config['cookie_secure'] ?? false),
    'samesite' => $config['cookie_samesite'] ?? 'Lax',
]);
SessionManager::configure($config, $lifetime);
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    session_start();
}

$GLOBALS['__sekou_pdo'] = null;

function db(): PDO {
    global $config;
    if ($GLOBALS['__sekou_pdo'] === null) {
        $c = $config['db'];
        try {
            $GLOBALS['__sekou_pdo'] = new PDO(
                "pgsql:host={$c['host']};port={$c['port']};dbname={$c['name']}",
                $c['user'],
                $c['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $detail = !empty($config['debug']) ? ' : ' . $e->getMessage() : '.';
            fail(500, 'Connexion PostgreSQL impossible' . $detail);
        }
    }
    return $GLOBALS['__sekou_pdo'];
}

// Libère la connexion PostgreSQL avant un appel HTTP long (Lot 4 : évite saturation pool)
function db_release(): void {
    $pdo = $GLOBALS['__sekou_pdo'] ?? null;
    if ($pdo instanceof PDO && !$pdo->inTransaction()) {
        $GLOBALS['__sekou_pdo'] = null;
    }
}

function get_user_record(int $uid): ?array {
    $st = db()->prepare(
        'SELECT u.id, u.name, u.first_name, u.last_name, u.email, u.role, u.department, u.level,
                u.academic_year, u.track_id,
                t.code AS track_code, t.name AS track_name,
                u.is_active, u.disabled_at, u.disabled_reason, u.session_version,
                u.email_verified_at, CAST(u.created_at AS timestamp(0)) AS created_at,
                u.preferences_json
         FROM users u
         LEFT JOIN academic_tracks t ON t.id = u.track_id
         WHERE u.id = ?'
    );
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function sekou_sanitize_user_preferences(mixed $raw): array {
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $in = is_array($raw) ? $raw : [];

    $theme = (string) ($in['theme'] ?? 'auto');
    if (!in_array($theme, ['auto', 'light', 'dark'], true)) $theme = 'auto';

    $fontSize = (string) ($in['font_size'] ?? 'normal');
    if (!in_array($fontSize, ['compact', 'normal', 'large'], true)) $fontSize = 'normal';

    $depth = (string) ($in['response_depth'] ?? 'balanced');
    if (!in_array($depth, ['concise', 'balanced', 'detailed', 'revision'], true)) $depth = 'balanced';

    $style = (string) ($in['pedagogy_style'] ?? 'pedagogical');
    if (!in_array($style, ['pedagogical', 'formal', 'coach'], true)) $style = 'pedagogical';

    $aiMode = (string) ($in['default_ai_mode'] ?? 'auto');
    if (!in_array($aiMode, ['auto', 'fast', 'advanced', 'expert'], true)) $aiMode = 'auto';

    $allowedLangs = ['C', 'C++', 'Java', 'Python', 'JavaScript', 'PHP', 'SQL', 'HTML/CSS', 'Bash', 'TypeScript'];
    $langs = [];
    if (is_array($in['preferred_languages'] ?? null)) {
        foreach ($in['preferred_languages'] as $l) {
            $ls = trim((string) $l);
            if (in_array($ls, $allowedLangs, true) && !in_array($ls, $langs, true)) {
                $langs[] = $ls;
                if (count($langs) >= 8) break;
            }
        }
    }

    $custom = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', ' ', (string) ($in['custom_instructions'] ?? '')) ?? '');
    $custom = mb_substr($custom, 0, 400);

    $voiceRate = isset($in['voice_rate']) ? (float) $in['voice_rate'] : 1.0;
    if ($voiceRate < 0.75 || $voiceRate > 1.5) $voiceRate = 1.0;
    $voiceRate = round($voiceRate, 2);

    $voiceName = mb_substr(trim((string) ($in['voice_name'] ?? '')), 0, 120);

    $shortcut = (string) ($in['send_shortcut'] ?? 'enter');
    if (!in_array($shortcut, ['enter', 'ctrl_enter'], true)) $shortcut = 'enter';

    $showMeta = array_key_exists('show_meta_badges', $in) ? (bool) $in['show_meta_badges'] : true;

    $rawSb = is_array($in['sidebar_items'] ?? null) ? $in['sidebar_items'] : [];
    $sidebarItems = [
        'images'  => array_key_exists('images', $rawSb) ? (bool) $rawSb['images'] : true,
        'library' => array_key_exists('library', $rawSb) ? (bool) $rawSb['library'] : true,
        'plugins' => array_key_exists('plugins', $rawSb) ? (bool) $rawSb['plugins'] : true,
        'tools'   => array_key_exists('tools', $rawSb) ? (bool) $rawSb['tools'] : true,
    ];

    $allowedPlugins = ['digital_circuit', 'network_calc', 'github_explorer', 'web_reader', 'quiz_flashcards', 'pro_exporter'];
    $rawPl = is_array($in['enabled_plugins'] ?? null) ? $in['enabled_plugins'] : [];
    $enabledPlugins = [];
    foreach ($allowedPlugins as $pid) {
        $enabledPlugins[$pid] = array_key_exists($pid, $rawPl) ? (bool) $rawPl[$pid] : true;
    }

    return [
        'theme'               => $theme,
        'font_size'           => $fontSize,
        'response_depth'      => $depth,
        'pedagogy_style'      => $style,
        'default_ai_mode'     => $aiMode,
        'preferred_languages' => $langs,
        'custom_instructions' => $custom,
        'voice_rate'          => $voiceRate,
        'voice_name'          => $voiceName,
        'send_shortcut'       => $shortcut,
        'show_meta_badges'    => $showMeta,
        'sidebar_items'       => $sidebarItems,
        'enabled_plugins'     => $enabledPlugins,
    ];
}

// Renvoie l'utilisateur connecté et vérifie que son compte est actif et sa session non révoquée (Lot 6)
function require_active_user(): array {
    $sessSnapshot = $_SESSION ?? [];
    $id = $sessSnapshot['user_id'] ?? null;
    if (!$id) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        fail(401, 'Non connecté.');
    }
    $u = get_user_record((int) $id);
    $check = SessionManager::validateActiveSession($sessSnapshot, $u);
    if (empty($check['valid'])) {
        SessionManager::invalidateCurrentSessionCookie();
        $msg = $check['reason'] === 'account_disabled'
            ? 'Ce compte a été désactivé. Contacte un administrateur.'
            : 'Session expirée ou révoquée. Reconnecte-toi.';
        fail(401, $msg);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    return $u;
}

// Renvoie l'id de l'utilisateur connecté (vérifie aussi compte actif et session non révoquée).
function require_user(): int {
    $u = require_active_user();
    return (int) $u['id'];
}

function is_doc_manager(array $u): bool {
    global $config;
    return DocumentAccessGuard::isDocManager($u, $config);
}

function require_doc_manager(): array {
    global $config;
    $u = require_active_user();
    if (!DocumentAccessGuard::isDocManager($u, $config)) {
        fail(403, 'Accès réservé aux délégués et administrateurs.');
    }
    return $u;
}

function valid_conversation_id($id): bool {
    return is_string($id) && preg_match('/^[a-zA-Z0-9-]{8,36}$/', $id) === 1;
}

// true = la conversation existe et t'appartient ; false = elle n'existe pas encore ;
// erreur 404 si elle existe mais appartient à quelqu'un d'autre (ou à personne)
function check_access(string $convId, int $userId): bool {
    $st = db()->prepare('SELECT user_id FROM conversations WHERE id = ?');
    $st->execute([$convId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return false;
    }
    if ($row['user_id'] === null || (int) $row['user_id'] !== $userId) {
        fail(404, 'Conversation introuvable.');
    }
    return true;
}

// Derniers messages d'une conversation 
function load_messages(string $conversationId, int $limit = 20): array {
    $safeLimit = max(1, min(500, $limit));
    $st = db()->prepare(
        'SELECT id, role, content FROM (
            SELECT id, role, content FROM messages
            WHERE conversation_id = ? ORDER BY id DESC LIMIT ?
        ) t ORDER BY id ASC'
    );
    $st->execute([$conversationId, $safeLimit]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // L'API veut une conversation qui commence par l'utilisateur
    while ($rows && $rows[0]['role'] !== 'user') {
        array_shift($rows);
    }
    return $rows;
}
