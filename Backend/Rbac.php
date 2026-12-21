<?php
// Moteur RBAC & Journalisation d'audit administratif (Lot 6)
// Hiérarchie : student < delegue < admin < super_admin

require_once __DIR__ . '/DocumentAccessGuard.php';

final class Rbac {
    public const PERMISSIONS = [
        'student' => [
            'docs.read',
            'docs.download',
            'chat.use',
            'jobs.use',
            'track.self_update',
        ],
        'delegue' => [
            'docs.read',
            'docs.download',
            'docs.create_promo',
            'docs.update_promo',
            'docs.soft_delete_promo',
            'docs.reindex_promo',
            'chat.use',
            'jobs.use',
            'track.self_update',
        ],
        'admin' => [
            'docs.read',
            'docs.download',
            'docs.create_dept',
            'docs.update_dept',
            'docs.soft_delete_dept',
            'docs.reindex_dept',
            'users.view_dept',
            'users.disable_student',
            'academic.manage',
            'track.grant_exception',
            'monitoring.view_general',
            'chat.use',
            'jobs.use',
            'track.self_update',
        ],
        'super_admin' => [
            'docs.read',
            'docs.download',
            'docs.create_all',
            'docs.update_all',
            'docs.soft_delete_all',
            'docs.restore',
            'docs.purge',
            'docs.reindex_global',
            'users.view_all',
            'users.disable_any',
            'roles.assign',
            'quotas.manage',
            'budgets.manage',
            'providers.manage',
            'academic.manage',
            'track.grant_exception',
            'monitoring.view_general',
            'monitoring.view_financial',
            'audit.view',
            'chat.use',
            'jobs.use',
            'track.self_update',
        ],
    ];

    public static function role(?array $user, ?array $cfg = null): ?string {
        return DocumentAccessGuard::resolveRole($user, $cfg);
    }

    public static function hasPermission(?array $user, string $permission, ?array $cfg = null): bool {
        $role = self::role($user, $cfg);
        if ($role === null) {
            return false;
        }
        return in_array($permission, self::PERMISSIONS[$role] ?? [], true);
    }

    public static function requirePermission(array $user, string $permission, ?array $cfg = null): void {
        if (!self::hasPermission($user, $permission, $cfg)) {
            fail(403, 'Permission insuffisante pour cette opération.');
        }
    }

    public static function isAtLeast(?array $user, string $minRole, ?array $cfg = null): bool {
        $role = self::role($user, $cfg);
        if ($role === null || !isset(DocumentAccessGuard::ROLE_RANK[$minRole])) {
            return false;
        }
        return (DocumentAccessGuard::ROLE_RANK[$role] ?? 0) >= DocumentAccessGuard::ROLE_RANK[$minRole];
    }

    /**
     * Journalise de manière immuable toute opération administrative ou de sécurité.
     */
    public static function auditLog(
        PDO $pdo,
        ?int $actorUserId,
        string $action,
        string $targetType,
        string $targetId,
        array $beforeState = [],
        array $afterState = [],
        string $reason = ''
    ): void {
        try {
            $st = $pdo->prepare(
                'INSERT INTO admin_audit_logs (actor_user_id, action, target_type, target_id, before_state, after_state, reason)
                 VALUES (?, ?, ?, ?, ?::jsonb, ?::jsonb, ?)'
            );
            $st->execute([
                $actorUserId,
                mb_substr($action, 0, 80),
                mb_substr($targetType, 0, 40),
                mb_substr($targetId, 0, 80),
                json_encode($beforeState, JSON_UNESCAPED_UNICODE),
                json_encode($afterState, JSON_UNESCAPED_UNICODE),
                mb_substr(trim($reason), 0, 500),
            ]);
        } catch (Throwable $e) {
            error_log('Admin audit log failed: ' . $e->getMessage());
        }
    }

    /**
     * Changement de rôle sécurisé :
     * - Un admin classique ne peut JAMAIS attribuer super_admin ni toucher un super_admin.
     * - Protection transactionnelle contre la rétrogradation du dernier super_admin actif.
     * - Incrémente session_version + révoque immédiatement les sessions de l'utilisateur cible.
     */
    public static function changeUserRole(
        PDO $pdo,
        array $actor,
        int $targetUserId,
        string $newRole,
        string $reason = ''
    ): array {
        $actorRole = self::role($actor);
        if ($actorRole !== 'super_admin') {
            return ['ok' => false, 'status' => 403, 'error' => 'Seul un super administrateur peut modifier les rôles.'];
        }
        $newRole = strtolower(trim($newRole));
        if (!in_array($newRole, DocumentAccessGuard::VALID_ROLES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Rôle cible invalide.'];
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare('SELECT id, role, is_active, session_version FROM users WHERE id = ? FOR UPDATE');
            $st->execute([$targetUserId]);
            $target = $st->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                if ($ownTx) $pdo->rollBack();
                return ['ok' => false, 'status' => 404, 'error' => 'Utilisateur introuvable.'];
            }

            $oldRole = (string) $target['role'];
            if ($oldRole === 'super_admin' && $newRole !== 'super_admin') {
                $cntSt = $pdo->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = TRUE FOR UPDATE");
                $activeSuperAdmins = $cntSt->fetchAll(PDO::FETCH_COLUMN);
                if (count($activeSuperAdmins) <= 1) {
                    if ($ownTx) $pdo->rollBack();
                    return ['ok' => false, 'status' => 409, 'error' => 'Impossible de rétrograder le dernier super administrateur actif.'];
                }
            }

            $pdo->prepare(
                'UPDATE users SET role = ?, session_version = session_version + 1 WHERE id = ?'
            )->execute([$newRole, $targetUserId]);

            SessionManager::revokeUserSessions($pdo, $targetUserId);
            self::auditLog(
                $pdo,
                (int) $actor['id'],
                'role.changed',
                'user',
                (string) $targetUserId,
                ['role' => $oldRole],
                ['role' => $newRole],
                $reason
            );
            if ($ownTx) {
                $pdo->commit();
            }
            return ['ok' => true, 'old_role' => $oldRole, 'new_role' => $newRole];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Désactivation / réactivation d'un compte avec motif (disabled_reason),
     * protection du dernier super_admin actif et révocation immédiate des sessions.
     */
    public static function setUserActive(
        PDO $pdo,
        array $actor,
        int $targetUserId,
        bool $active,
        string $disabledReason = ''
    ): array {
        $actorRole = self::role($actor);
        if (!in_array($actorRole, ['admin', 'super_admin'], true)) {
            return ['ok' => false, 'status' => 403, 'error' => 'Action réservée aux administrateurs.'];
        }
        $disabledReason = trim($disabledReason);
        if (!$active && $disabledReason === '') {
            return ['ok' => false, 'status' => 422, 'error' => 'Un motif de désactivation (disabled_reason) est obligatoire.'];
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare('SELECT id, role, department, is_active, disabled_reason FROM users WHERE id = ? FOR UPDATE');
            $st->execute([$targetUserId]);
            $target = $st->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                if ($ownTx) $pdo->rollBack();
                return ['ok' => false, 'status' => 404, 'error' => 'Utilisateur introuvable.'];
            }

            if ($actorRole === 'admin') {
                if ((string) $target['role'] !== 'student' || DocumentAccessGuard::norm($target['department']) !== DocumentAccessGuard::norm($actor['department'] ?? '')) {
                    if ($ownTx) $pdo->rollBack();
                    return ['ok' => false, 'status' => 403, 'error' => 'Un administrateur ne peut désactiver que les étudiants de son département.'];
                }
            }

            if (!$active && (string) $target['role'] === 'super_admin' && $target['is_active']) {
                $cntSt = $pdo->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = TRUE FOR UPDATE");
                $activeSuperAdmins = $cntSt->fetchAll(PDO::FETCH_COLUMN);
                if (count($activeSuperAdmins) <= 1) {
                    if ($ownTx) $pdo->rollBack();
                    return ['ok' => false, 'status' => 409, 'error' => 'Impossible de désactiver le dernier super administrateur actif.'];
                }
            }

            if ($active) {
                $pdo->prepare(
                    'UPDATE users SET is_active = TRUE, disabled_at = NULL, disabled_reason = NULL, session_version = session_version + 1 WHERE id = ?'
                )->execute([$targetUserId]);
            } else {
                $pdo->prepare(
                    'UPDATE users SET is_active = FALSE, disabled_at = CURRENT_TIMESTAMP, disabled_reason = ?, session_version = session_version + 1 WHERE id = ?'
                )->execute([mb_substr($disabledReason, 0, 500), $targetUserId]);
                SessionManager::revokeUserSessions($pdo, $targetUserId);
            }

            self::auditLog(
                $pdo,
                (int) $actor['id'],
                $active ? 'user.enabled' : 'user.disabled',
                'user',
                (string) $targetUserId,
                ['is_active' => (bool) $target['is_active'], 'disabled_reason' => $target['disabled_reason']],
                ['is_active' => $active, 'disabled_reason' => $active ? null : $disabledReason],
                $disabledReason
            );
            if ($ownTx) {
                $pdo->commit();
            }
            return ['ok' => true, 'is_active' => $active];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
