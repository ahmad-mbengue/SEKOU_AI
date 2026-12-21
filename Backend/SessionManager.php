<?php
// Gestionnaire de sessions révocables (file par défaut, option pgsql conditionnée aux capacités Render)
// Garantit : révocation immédiate sur désactivation/changement de rôle, rotation d'ID, expiration & GC.

final class PgSqlSessionHandler implements SessionHandlerInterface {
    private PDO $pdo;
    private int $lifetime;

    public function __construct(PDO $pdo, int $lifetime) {
        $this->pdo = $pdo;
        $this->lifetime = max(300, $lifetime);
    }

    public function open(string $path, string $name): bool {
        return true;
    }

    public function close(): bool {
        return true;
    }

    public function read(string $id): string|false {
        try {
            $st = $this->pdo->prepare(
                'SELECT payload FROM user_sessions
                 WHERE session_id = ? AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP'
            );
            $st->execute([$id]);
            $data = $st->fetchColumn();
            return is_string($data) ? $data : '';
        } catch (Throwable $e) {
            error_log('PgSqlSessionHandler read error: ' . $e->getMessage());
            return '';
        }
    }

    public function write(string $id, string $data): bool {
        try {
            $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
            $ipHash = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            $uaHash = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

            // Refuse de ressusciter une session explicitement révoquée
            $chk = $this->pdo->prepare('SELECT revoked_at FROM user_sessions WHERE session_id = ?');
            $chk->execute([$id]);
            $revoked = $chk->fetchColumn();
            if ($revoked !== false && $revoked !== null) {
                return false;
            }

            $st = $this->pdo->prepare(
                "INSERT INTO user_sessions (session_id, user_id, payload, ip_hash, user_agent_hash, last_activity_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP + (CAST(? AS integer) * INTERVAL '1 second'))
                 ON CONFLICT (session_id) DO UPDATE SET
                    user_id = EXCLUDED.user_id,
                    payload = EXCLUDED.payload,
                    last_activity_at = CURRENT_TIMESTAMP,
                    expires_at = EXCLUDED.expires_at
                 WHERE user_sessions.revoked_at IS NULL"
            );
            return $st->execute([$id, $uid, $data, $ipHash, $uaHash, $this->lifetime]);
        } catch (Throwable $e) {
            error_log('PgSqlSessionHandler write error: ' . $e->getMessage());
            return false;
        }
    }

    public function destroy(string $id): bool {
        try {
            $st = $this->pdo->prepare(
                'UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP, payload = \'\' WHERE session_id = ?'
            );
            return $st->execute([$id]);
        } catch (Throwable $e) {
            error_log('PgSqlSessionHandler destroy error: ' . $e->getMessage());
            return false;
        }
    }

    public function gc(int $max_lifetime): int|false {
        try {
            $st = $this->pdo->prepare(
                "DELETE FROM user_sessions WHERE expires_at <= CURRENT_TIMESTAMP OR (revoked_at IS NOT NULL AND revoked_at < CURRENT_TIMESTAMP - INTERVAL '7 days')"
            );
            $st->execute();
            return $st->rowCount();
        } catch (Throwable $e) {
            error_log('PgSqlSessionHandler gc error: ' . $e->getMessage());
            return 0;
        }
    }
}

final class SessionManager {
    public static function configure(array $config, int $lifetime): void {
        $driver = strtolower(trim((string) ($config['session_driver'] ?? 'file')));
        if ($driver === 'pgsql' && PHP_SAPI !== 'cli') {
            try {
                $pdo = db();
                $handler = new PgSqlSessionHandler($pdo, $lifetime);
                session_set_save_handler($handler, true);
            } catch (Throwable $e) {
                error_log('SessionManager pgsql fallback to file: ' . $e->getMessage());
            }
        }
    }

    public static function bindAuthenticatedUser(array $user): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id']         = (int) $user['id'];
        $_SESSION['session_version'] = (int) ($user['session_version'] ?? 1);
        $_SESSION['role']            = (string) ($user['role'] ?? 'student');
        $_SESSION['bound_at']        = time();
    }

    /**
     * Valide qu'une session active n'a pas été révoquée (compte désactivé ou privilèges modifiés).
     */
    public static function validateActiveSession(array $session, ?array $user): array {
        if (!$user) {
            return ['valid' => false, 'reason' => 'account_missing'];
        }
        if (array_key_exists('is_active', $user) && !$user['is_active']) {
            return ['valid' => false, 'reason' => 'account_disabled'];
        }
        $dbVersion = (int) ($user['session_version'] ?? 1);
        // E-05 : une session héritée sans session_version est traitée comme version 1 -> immédiatement révoquée dès que session_version > 1
        $sessVersion = isset($session['session_version']) ? (int) $session['session_version'] : 1;
        if ($sessVersion !== $dbVersion) {
            return ['valid' => false, 'reason' => 'session_revoked'];
        }
        if (isset($session['role']) && (string) $session['role'] !== (string) ($user['role'] ?? 'student')) {
            return ['valid' => false, 'reason' => 'role_changed'];
        }
        return ['valid' => true, 'reason' => 'ok'];
    }

    public static function invalidateCurrentSessionCookie(): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', [
                    'expires'  => time() - 3600,
                    'path'     => $p['path'] ?? '/',
                    'secure'   => (bool) ($p['secure'] ?? false),
                    'httponly' => true,
                    'samesite' => $p['samesite'] ?? 'Lax',
                ]);
            }
            @session_destroy();
        }
    }

    public static function revokeUserSessions(PDO $pdo, int $userId): void {
        try {
            $pdo->prepare(
                "UPDATE user_sessions SET revoked_at = CURRENT_TIMESTAMP, payload = ''
                 WHERE user_id = ? AND revoked_at IS NULL"
            )->execute([$userId]);
        } catch (Throwable $e) {
            // Table user_sessions peut être vide ou driver=file : session_version sur users assure déjà la révocation immédiate
            error_log('SessionManager revokeUserSessions ignored: ' . $e->getMessage());
        }
    }
}
