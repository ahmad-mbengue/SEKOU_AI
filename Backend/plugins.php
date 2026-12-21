<?php
// API Catalogue & Gestion des Plugins natifs Sekou AI
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Rbac.php';
require_once __DIR__ . '/Plugins/PluginRegistry.php';

$user = require_active_user();
$role = Rbac::role($user, $config);
$pdo  = db();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
if ($action === '' && isset($input['action'])) {
    $action = (string) $input['action'];
}

if ($method === 'GET') {
    echo json_encode([
        'plugins'        => PluginRegistry::catalogForUser($pdo, $user),
        'is_super_admin' => $role === 'super_admin',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

$pluginId = trim((string) ($input['plugin_id'] ?? ''));
if (!in_array($pluginId, PluginRegistry::validIds(), true)) {
    fail(404, 'Plugin introuvable.');
}
$enabled = !empty($input['enabled']);

if ($action === 'toggle_user') {
    $prefs = sekou_sanitize_user_preferences($user['preferences_json'] ?? []);
    $prefs['enabled_plugins'][$pluginId] = $enabled;
    $pdo->prepare('UPDATE users SET preferences_json = ?::jsonb WHERE id = ?')
        ->execute([json_encode($prefs, JSON_UNESCAPED_UNICODE), (int) $user['id']]);
    $user['preferences_json'] = $prefs;

    echo json_encode([
        'ok'      => true,
        'plugins' => PluginRegistry::catalogForUser($pdo, $user),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'toggle_global') {
    Rbac::requireRole($user, 'super_admin', $config);
    $prev = PluginRegistry::globalStates($pdo)[$pluginId] ?? true;

    $pdo->prepare(
        'INSERT INTO plugin_settings (plugin_id, globally_enabled, updated_by, updated_at)
         VALUES (?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT (plugin_id) DO UPDATE SET
            globally_enabled = EXCLUDED.globally_enabled,
            updated_by = EXCLUDED.updated_by,
            updated_at = CURRENT_TIMESTAMP'
    )->execute([$pluginId, $enabled ? 'true' : 'false', (int) $user['id']]);

    try {
        Rbac::audit(
            $pdo,
            (int) $user['id'],
            'plugin.toggle_global',
            'plugin',
            $pluginId,
            ['globally_enabled' => $prev],
            ['globally_enabled' => $enabled],
            'Changement de disponibilité globale depuis le catalogue Plugins'
        );
    } catch (Throwable $e) {
        // Non bloquant
    }

    echo json_encode([
        'ok'      => true,
        'plugins' => PluginRegistry::catalogForUser($pdo, $user),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

fail(400, 'Action plugin inconnue.');
