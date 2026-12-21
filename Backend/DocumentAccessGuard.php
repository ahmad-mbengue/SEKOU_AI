<?php
// Garde centralisé d'accès documentaire (Lot 2 + extensions académiques Lot 8)
// Principe absolu : contrôle 100 % côté serveur, deny-by-default, parité stricte PHP / SQL.

final class DocumentAccessGuard {
    public const VALID_ROLES = ['student', 'delegue', 'admin', 'super_admin'];
    public const ROLE_RANK = [
        'student'     => 1,
        'delegue'     => 2,
        'admin'       => 3,
        'super_admin' => 4,
    ];
    public const VALID_SCOPES = ['promotion', 'department', 'esp'];
    public const VALID_CATEGORIES = ['reglement', 'cours', 'emploi_du_temps', 'examens', 'vie_esp', 'autre'];
    // Niveaux valides : DUT1, DUT2, L1, L2, L3 + compatibilité descendante '2A' + 'Tous' (pour department/esp).
    // ZÉRO niveau DIC dans le périmètre actuel.
    public const VALID_LEVELS = ['2A', 'DUT1', 'DUT2', 'L1', 'L2', 'L3', 'Tous'];

    public static function norm(mixed $value): string {
        return trim((string) ($value ?? ''));
    }

    public static function allowedDepartments(?array $cfg = null): array {
        global $config;
        $c = $cfg ?? $config ?? [];
        $list = $c['allowed_departments'] ?? ['Genie Informatique', 'ESP'];
        $clean = [];
        foreach ($list as $d) {
            $d = self::norm($d);
            if ($d !== '' && !in_array($d, $clean, true)) {
                $clean[] = $d;
            }
        }
        if (!in_array('Genie Informatique', $clean, true)) {
            $clean[] = 'Genie Informatique';
        }
        if (!in_array('ESP', $clean, true)) {
            $clean[] = 'ESP';
        }
        return $clean;
    }

    /**
     * Résout le rôle effectif normalisé ou null si inconnu/invalide (deny-by-default).
     * Seul point de compatibilité transitoire avec ADMIN_EMAILS avant suppression complète au Lot 6.
     */
    public static function resolveRole(?array $user, ?array $cfg = null): ?string {
        if (!$user || !is_array($user)) {
            return null;
        }
        if (array_key_exists('is_active', $user) && !$user['is_active']) {
            return null;
        }
        $role = strtolower(self::norm($user['role'] ?? ''));
        if ($role === '' || !in_array($role, self::VALID_ROLES, true)) {
            return null;
        }
        if ($role === 'student') {
            global $config;
            $c = $cfg ?? $config ?? [];
            $email = strtolower(self::norm($user['email'] ?? ''));
            $adminEmails = $c['admin_emails'] ?? [];
            if ($email !== '' && in_array($email, $adminEmails, true)) {
                $bridge = strtolower(self::norm($c['admin_emails_role'] ?? 'admin'));
                return $bridge === 'super_admin' ? 'super_admin' : 'admin';
            }
        }
        return $role;
    }

    public static function isDocManager(?array $user, ?array $cfg = null): bool {
        $role = self::resolveRole($user, $cfg);
        return $role !== null && in_array($role, ['delegue', 'admin', 'super_admin'], true);
    }

    public static function hasValidUserScope(?array $user, ?array $cfg = null, bool $allowSynthetic = false): bool {
        $role = self::resolveRole($user, $cfg);
        if ($role === null) {
            return false;
        }
        if (!$allowSynthetic && (int) ($user['id'] ?? 0) <= 0) {
            return false;
        }
        if ($role === 'super_admin') {
            return true;
        }
        $dept = self::norm($user['department'] ?? '');
        if ($dept === '' || $dept === 'ESP') {
            return false;
        }
        if (in_array($role, ['student', 'delegue'], true)) {
            $level = self::norm($user['level'] ?? '');
            if ($level === '' || $level === 'Tous') {
                return false;
            }
        }
        return true;
    }

    public static function isDocActive(array $doc): bool {
        if (array_key_exists('is_active', $doc) && !$doc['is_active']) {
            return false;
        }
        if (!empty($doc['deleted_at'])) {
            return false;
        }
        return true;
    }

    public static function resolveDocScope(array $doc): ?string {
        $scope = strtolower(self::norm($doc['visibility_scope'] ?? ''));
        if (in_array($scope, self::VALID_SCOPES, true)) {
            return $scope;
        }
        // Rétrocompatibilité stricte (sans élargissement silencieux) si colonne absente sur un DTO
        $dept  = self::norm($doc['department'] ?? '');
        $level = self::norm($doc['level'] ?? '');
        if ($dept === 'ESP' && $level === 'Tous') {
            return 'esp';
        }
        if ($dept !== '' && $dept !== 'ESP' && $level === 'Tous') {
            return 'department';
        }
        if ($dept !== '' && $dept !== 'ESP' && $level !== '' && $level !== 'Tous') {
            return 'promotion';
        }
        return null;
    }

    private static function trackMatches(array $user, array $doc): bool {
        $docTrackId = isset($doc['track_id']) && $doc['track_id'] !== null && $doc['track_id'] !== ''
            ? (int) $doc['track_id']
            : null;
        if ($docTrackId === null) {
            return true; // Matière / ressource commune
        }
        $userTrackId = isset($user['track_id']) && $user['track_id'] !== null && $user['track_id'] !== ''
            ? (int) $user['track_id']
            : null;
        return $userTrackId !== null && $userTrackId === $docTrackId;
    }

    public static function canView(?array $user, array $doc, ?array $cfg = null): bool {
        if (!self::isDocActive($doc) || !self::hasValidUserScope($user, $cfg)) {
            return false;
        }
        $role = self::resolveRole($user, $cfg);
        $scope = self::resolveDocScope($doc);
        if ($role === null || $scope === null) {
            return false;
        }
        if ($role === 'super_admin') {
            return true;
        }
        if ($scope === 'esp') {
            return true; // Utilisateur authentifié et valide ESP
        }

        $uDept = self::norm($user['department'] ?? '');
        $dDept = self::norm($doc['department'] ?? '');
        if ($uDept === '' || $dDept === '' || $uDept !== $dDept) {
            return false;
        }

        if ($role === 'admin') {
            return in_array($scope, ['promotion', 'department'], true);
        }

        // student ou delegue
        if ($scope === 'department') {
            return self::trackMatches($user, $doc);
        }
        if ($scope === 'promotion') {
            $uLevel = self::norm($user['level'] ?? '');
            $dLevel = self::norm($doc['level'] ?? '');
            return $uLevel !== '' && $uLevel === $dLevel && self::trackMatches($user, $doc);
        }
        return false;
    }

    public static function canDownload(?array $user, array $doc, ?array $cfg = null): bool {
        return self::canView($user, $doc, $cfg);
    }

    /**
     * Valide strictement les métadonnées soumises SANS réécriture silencieuse élargissant le périmètre.
     * Retourne ['ok' => true, 'meta' => [...]] ou ['ok' => false, 'error' => string, 'status' => 400|422].
     */
    public static function validateMeta(array $input, ?array $user = null, ?array $cfg = null): array {
        $allowedDepts = self::allowedDepartments($cfg);
        $category     = self::norm($input['category'] ?? 'cours');
        $sourceInfo   = mb_substr(self::norm($input['source_info'] ?? ''), 0, 255);
        $department   = self::norm($input['department'] ?? '');
        $level        = self::norm($input['level'] ?? '');
        $scope        = strtolower(self::norm($input['visibility_scope'] ?? ''));

        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Catégorie documentaire invalide.'];
        }

        // Déduction explicite de visibility_scope uniquement si non fourni mais couple (department, level) cohérent
        if ($scope === '') {
            if ($department === 'ESP' && $level === 'Tous') {
                $scope = 'esp';
            } elseif ($department !== '' && $department !== 'ESP' && $level === 'Tous') {
                $scope = 'department';
            } elseif ($department !== '' && $department !== 'ESP' && $level !== '' && $level !== 'Tous') {
                $scope = 'promotion';
            } elseif ($user !== null) {
                $uRole = self::resolveRole($user, $cfg);
                if ($uRole === 'super_admin' && $department === '' && $level === '') {
                    $scope      = 'esp';
                    $department = 'ESP';
                    $level      = 'Tous';
                } else {
                    $scope      = 'promotion';
                    $department = $department !== '' ? $department : self::norm($user['department'] ?? '');
                    $level      = $level !== '' ? $level : self::norm($user['level'] ?? '');
                }
            }
        }

        if (!in_array($scope, self::VALID_SCOPES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => 'Visibilité documentaire invalide (promotion, department ou esp attendu).'];
        }

        // Aucun niveau DIC autorisé dans le périmètre actuel
        if (preg_match('/^DIC[123]?$/i', $level) === 1) {
            return ['ok' => false, 'status' => 422, 'error' => 'Les classes DIC sont hors périmètre actuel.'];
        }

        if ($scope === 'esp') {
            if ($department === '') {
                $department = 'ESP';
            }
            if ($level === '') {
                $level = 'Tous';
            }
            if ($department !== 'ESP' || $level !== 'Tous') {
                return ['ok' => false, 'status' => 422, 'error' => "Un document de visibilité 'esp' exige department='ESP' et level='Tous'."];
            }
        } elseif ($scope === 'department') {
            if ($level === '') {
                $level = 'Tous';
            }
            if ($department === '' || $department === 'ESP' || !in_array($department, $allowedDepts, true)) {
                return ['ok' => false, 'status' => 422, 'error' => 'Département invalide ou non autorisé.'];
            }
            if ($level !== 'Tous') {
                return ['ok' => false, 'status' => 422, 'error' => "Un document de visibilité 'department' exige level='Tous'."];
            }
        } else { // promotion
            if ($department === '' || $department === 'ESP' || !in_array($department, $allowedDepts, true)) {
                return ['ok' => false, 'status' => 422, 'error' => 'Département invalide ou non autorisé.'];
            }
            if ($level === '' || $level === 'Tous' || !in_array($level, self::VALID_LEVELS, true)) {
                return ['ok' => false, 'status' => 422, 'error' => 'Niveau académique invalide (attendu : DUT1, DUT2, L1, L2, L3 ou 2A).'];
            }
        }

        $trackId        = isset($input['track_id']) && $input['track_id'] !== '' && $input['track_id'] !== null ? (int) $input['track_id'] : null;
        $academicYearId = isset($input['academic_year_id']) && $input['academic_year_id'] !== '' && $input['academic_year_id'] !== null ? (int) $input['academic_year_id'] : null;
        $semesterId     = isset($input['semester_id']) && $input['semester_id'] !== '' && $input['semester_id'] !== null ? (int) $input['semester_id'] : null;
        $subjectId      = isset($input['subject_id']) && $input['subject_id'] !== '' && $input['subject_id'] !== null ? (int) $input['subject_id'] : null;

        return [
            'ok'   => true,
            'meta' => [
                'category'         => $category,
                'department'       => $department,
                'level'            => $level,
                'visibility_scope' => $scope,
                'source_info'      => $sourceInfo,
                'track_id'         => $trackId && $trackId > 0 ? $trackId : null,
                'academic_year_id' => $academicYearId && $academicYearId > 0 ? $academicYearId : null,
                'semester_id'      => $semesterId && $semesterId > 0 ? $semesterId : null,
                'subject_id'       => $subjectId && $subjectId > 0 ? $subjectId : null,
            ],
        ];
    }

    public static function canCreate(?array $user, array $targetMeta, ?array $cfg = null): bool {
        if (!self::hasValidUserScope($user, $cfg)) {
            return false;
        }
        $role  = self::resolveRole($user, $cfg);
        $scope = self::resolveDocScope($targetMeta);
        if ($role === null || $scope === null) {
            return false;
        }
        if ($role === 'super_admin') {
            return true;
        }
        if ($role === 'student') {
            return false;
        }
        $uDept = self::norm($user['department'] ?? '');
        $tDept = self::norm($targetMeta['department'] ?? '');
        if ($role === 'admin') {
            return in_array($scope, ['promotion', 'department'], true) && $uDept !== '' && $uDept === $tDept;
        }
        if ($role === 'delegue') {
            $uLevel = self::norm($user['level'] ?? '');
            $tLevel = self::norm($targetMeta['level'] ?? '');
            return $scope === 'promotion'
                && $uDept !== '' && $uDept === $tDept
                && $uLevel !== '' && $uLevel === $tLevel
                && self::trackMatches($user, $targetMeta);
        }
        return false;
    }

    public static function canManage(?array $user, array $doc, ?array $newMeta = null, ?array $cfg = null): bool {
        if (!self::isDocActive($doc) || !self::hasValidUserScope($user, $cfg)) {
            return false;
        }
        if (!self::canCreate($user, $doc, $cfg)) {
            return false;
        }
        if ($newMeta !== null && !self::canCreate($user, $newMeta, $cfg)) {
            return false;
        }
        return true;
    }

    public static function canDelete(?array $user, array $doc, ?array $cfg = null): bool {
        return self::canManage($user, $doc, null, $cfg);
    }

    public static function canReindex(?array $user, ?array $doc = null, ?array $cfg = null): bool {
        if (!self::hasValidUserScope($user, $cfg)) {
            return false;
        }
        $role = self::resolveRole($user, $cfg);
        if ($role === null || $role === 'student') {
            return false;
        }
        if ($doc !== null) {
            return self::canManage($user, $doc, null, $cfg);
        }
        return in_array($role, ['delegue', 'admin', 'super_admin'], true);
    }

    public static function canRestore(?array $user, array $doc, ?array $cfg = null): bool {
        $role = self::resolveRole($user, $cfg);
        if ($role !== 'super_admin') {
            return false;
        }
        return !empty($doc['deleted_at']) || (array_key_exists('is_active', $doc) && !$doc['is_active']);
    }

    public static function canPurge(?array $user, array $doc, ?array $cfg = null): bool {
        return self::canRestore($user, $doc, $cfg);
    }

    /**
     * Construit le prédicat SQL strict pour toutes les lectures (list, view, download, search, RAG, rag_version).
     * Retourne ['sql' => string, 'params' => array].
     */
    public static function buildReadableSqlFilter(?array $user, string $alias = 'd', ?array $cfg = null, bool $allowSynthetic = false): array {
        if (!self::hasValidUserScope($user, $cfg, $allowSynthetic)) {
            return ['sql' => '1 = 0', 'params' => []];
        }
        $role = self::resolveRole($user, $cfg);
        $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'd';
        $activeClause = "({$a}.is_active = TRUE AND {$a}.deleted_at IS NULL)";

        if ($role === 'super_admin') {
            return ['sql' => $activeClause, 'params' => []];
        }

        $uDept = self::norm($user['department'] ?? '');
        if ($role === 'admin') {
            return [
                'sql' => "{$activeClause} AND (
                    {$a}.visibility_scope = 'esp'
                    OR ({$a}.visibility_scope IN ('department', 'promotion') AND {$a}.department = ?)
                )",
                'params' => [$uDept],
            ];
        }

        // student ou delegue
        $uLevel = self::norm($user['level'] ?? '');
        $uTrackId = isset($user['track_id']) && $user['track_id'] !== null && $user['track_id'] !== ''
            ? (int) $user['track_id']
            : null;

        if ($uTrackId !== null && $uTrackId > 0) {
            $trackSql = "({$a}.track_id IS NULL OR {$a}.track_id = ?)";
            return [
                'sql' => "{$activeClause} AND (
                    {$a}.visibility_scope = 'esp'
                    OR ({$a}.visibility_scope = 'department' AND {$a}.department = ? AND {$trackSql})
                    OR ({$a}.visibility_scope = 'promotion' AND {$a}.department = ? AND {$a}.level = ? AND {$trackSql})
                )",
                'params' => [$uDept, $uTrackId, $uDept, $uLevel, $uTrackId],
            ];
        }

        $trackSql = "({$a}.track_id IS NULL)";
        return [
            'sql' => "{$activeClause} AND (
                {$a}.visibility_scope = 'esp'
                OR ({$a}.visibility_scope = 'department' AND {$a}.department = ? AND {$trackSql})
                OR ({$a}.visibility_scope = 'promotion' AND {$a}.department = ? AND {$a}.level = ? AND {$trackSql})
            )",
            'params' => [$uDept, $uDept, $uLevel],
        ];
    }

    /**
     * Prédicat SQL pour les scripts CLI/tests rétrocompatibles appelant rag_search(q, dept, level).
     */
    public static function buildScopeSqlFilter(string $role, string $department, string $level, string $alias = 'd', ?int $trackId = null): array {
        $syntheticUser = [
            'id'         => 0,
            'role'       => $role,
            'department' => self::norm($department),
            'level'      => self::norm($level),
            'track_id'   => $trackId,
            'is_active'  => true,
        ];
        return self::buildReadableSqlFilter($syntheticUser, $alias, null, true);
    }

    /**
     * Construit le prédicat SQL strict pour les opérations de gestion en lot (ex: rag_reindex_scope).
     */
    public static function buildManageableSqlFilter(?array $user, string $alias = 'd', ?array $cfg = null): array {
        if (!self::hasValidUserScope($user, $cfg)) {
            return ['sql' => '1 = 0', 'params' => []];
        }
        $role = self::resolveRole($user, $cfg);
        $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'd';
        $activeClause = "({$a}.is_active = TRUE AND {$a}.deleted_at IS NULL)";

        if ($role === 'super_admin') {
            return ['sql' => $activeClause, 'params' => []];
        }
        if ($role === 'admin') {
            return [
                'sql'    => "{$activeClause} AND {$a}.visibility_scope IN ('promotion', 'department') AND {$a}.department = ?",
                'params' => [self::norm($user['department'] ?? '')],
            ];
        }
        if ($role === 'delegue') {
            $uTrackId = isset($user['track_id']) && $user['track_id'] !== null && $user['track_id'] !== ''
                ? (int) $user['track_id']
                : null;
            if ($uTrackId !== null && $uTrackId > 0) {
                return [
                    'sql'    => "{$activeClause} AND {$a}.visibility_scope = 'promotion' AND {$a}.department = ? AND {$a}.level = ? AND ({$a}.track_id IS NULL OR {$a}.track_id = ?)",
                    'params' => [self::norm($user['department'] ?? ''), self::norm($user['level'] ?? ''), $uTrackId],
                ];
            }
            return [
                'sql'    => "{$activeClause} AND {$a}.visibility_scope = 'promotion' AND {$a}.department = ? AND {$a}.level = ? AND {$a}.track_id IS NULL",
                'params' => [self::norm($user['department'] ?? ''), self::norm($user['level'] ?? '')],
            ];
        }
        return ['sql' => '1 = 0', 'params' => []];
    }
}
