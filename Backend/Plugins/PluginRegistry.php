<?php
// Registre central des plugins natifs Sekou AI (gouvernance Super Admin + préférences utilisateur)
require_once __DIR__ . '/PluginInterface.php';
require_once __DIR__ . '/NetworkCalcPlugin.php';
require_once __DIR__ . '/GitHubExplorerPlugin.php';
require_once __DIR__ . '/WebReaderPlugin.php';
require_once __DIR__ . '/QuizFlashcardsPlugin.php';
require_once __DIR__ . '/ProExporterPlugin.php';
require_once __DIR__ . '/DigitalCircuitPlugin.php';
require_once __DIR__ . '/PacketTracerPlugin.php';
require_once __DIR__ . '/GraphTheoryPlugin.php';
require_once __DIR__ . '/MeriseMctPlugin.php';

final class PluginRegistry {
    /** @return SekouPluginInterface[] */
    public static function all(): array {
        return [
            new MeriseMctPlugin(),
            new GraphTheoryPlugin(),
            new PacketTracerPlugin(),
            new DigitalCircuitPlugin(),
            new NetworkCalcPlugin(),
            new GitHubExplorerPlugin(),
            new WebReaderPlugin(),
            new QuizFlashcardsPlugin(),
            new ProExporterPlugin(),
        ];
    }

    /** @return string[] */
    public static function validIds(): array {
        return array_map(static fn(SekouPluginInterface $p) => $p->getId(), self::all());
    }

    public static function globalStates(?PDO $pdo): array {
        $states = [];
        foreach (self::all() as $p) {
            $states[$p->getId()] = true;
        }
        if ($pdo === null) {
            return $states;
        }
        try {
            $rows = $pdo->query('SELECT plugin_id, globally_enabled FROM plugin_settings')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $pid = (string) ($r['plugin_id'] ?? '');
                if (array_key_exists($pid, $states)) {
                    $states[$pid] = (bool) $r['globally_enabled'];
                }
            }
        } catch (Throwable $e) {
            // Table pas encore initialisée : fallback tout actif par défaut
        }
        return $states;
    }

    public static function userPreferencesMap(array $user): array {
        $prefs = $user['preferences_json'] ?? [];
        if (is_string($prefs)) {
            $prefs = json_decode($prefs, true) ?: [];
        }
        $raw = is_array($prefs['enabled_plugins'] ?? null) ? $prefs['enabled_plugins'] : [];
        $map = [];
        foreach (self::all() as $p) {
            $id = $p->getId();
            $meta = $p->getMeta();
            $map[$id] = array_key_exists($id, $raw) ? (bool) $raw[$id] : (bool) ($meta['default_enabled'] ?? true);
        }
        return $map;
    }

    public static function catalogForUser(?PDO $pdo, array $user): array {
        $global = self::globalStates($pdo);
        $userMap = self::userPreferencesMap($user);
        $list = [];
        foreach (self::all() as $p) {
            $meta = $p->getMeta();
            $id   = $p->getId();
            $gOn  = (bool) ($global[$id] ?? true);
            $uOn  = (bool) ($userMap[$id] ?? true);
            $list[] = $meta + [
                'globally_enabled'  => $gOn,
                'user_enabled'      => $uOn,
                'effective_enabled' => $gOn && $uOn,
            ];
        }
        return $list;
    }

    /**
     * Exécute les plugins actifs pertinents pour un message utilisateur.
     * Un plugin qui échoue n'interrompt jamais le chat.
     */
    public static function runEnabledPlugins(?PDO $pdo, array $user, string $message, array $context = []): array {
        $global  = self::globalStates($pdo);
        $userMap = self::userPreferencesMap($user);
        $blocks  = [];
        $used    = [];

        foreach (self::all() as $plugin) {
            $id = $plugin->getId();
            if (empty($global[$id]) || empty($userMap[$id])) {
                continue;
            }
            try {
                if (!$plugin->shouldTrigger($message, $context)) {
                    continue;
                }
                $res = $plugin->execute($message, $context);
                if (is_array($res) && !empty($res['context_block'])) {
                    $blocks[] = (string) $res['context_block'];
                    $used[] = [
                        'id'      => (string) ($res['plugin_id'] ?? $id),
                        'name'    => (string) ($res['plugin_name'] ?? $id),
                        'summary' => (string) ($res['summary'] ?? ''),
                    ];
                }
            } catch (Throwable $e) {
                error_log("Plugin {$id} ignored error: " . $e->getMessage());
            }
        }

        return [
            'blocks'       => $blocks,
            'used_plugins' => $used,
        ];
    }
}
