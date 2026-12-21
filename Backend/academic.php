<?php
// API Référentiel Académique ESP & Gestion des parcours étudiants (Lot 8)
// RÈGLES IMPÉRATIVES :
// - Périmètre strict : DUT1, DUT2, L1, L2, L3 uniquement. ZÉRO enregistrement DIC.
// - Parcours GLSI et TR uniquement pour DUT et Licence.
// - Changement de parcours étudiant : choix initial non compté, max 3 modifications effectives / mois,
//   annulations / valeurs identiques non comptées, exception traçable par admin/super_admin.

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Rbac.php';

$user = require_active_user();
$pdo  = db();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
$input  = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
if ($action === '' && isset($input['action'])) {
    $action = (string) $input['action'];
}

if ($method === 'GET') {
    if ($action === '' || $action === 'referential') {
        $depts     = $pdo->query('SELECT id, code, name FROM academic_departments WHERE is_active = TRUE ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $levels    = $pdo->query('SELECT id, code, label, cycle FROM academic_levels WHERE is_active = TRUE ORDER BY sort_order ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $tracks    = $pdo->query('SELECT id, code, name, department_id FROM academic_tracks WHERE is_active = TRUE ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $years     = $pdo->query('SELECT id, label, is_current FROM academic_years ORDER BY is_current DESC, label DESC')->fetchAll(PDO::FETCH_ASSOC);
        $semesters = $pdo->query('SELECT id, code, label, level_id FROM academic_semesters ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $subjects  = $pdo->query('SELECT id, code, name, department_id FROM academic_subjects WHERE is_active = TRUE ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);

        // Compteur de changements de parcours de l'utilisateur pour le mois en cours
        $chgSt = $pdo->prepare(
            "SELECT COUNT(*)::int FROM user_track_changes
             WHERE user_id = ?
               AND is_admin_exception = FALSE
               AND is_initial_choice = FALSE
               AND changed_at >= date_trunc('month', CURRENT_TIMESTAMP)"
        );
        $chgSt->execute([(int) $user['id']]);
        $usedChanges = (int) $chgSt->fetchColumn();

        echo json_encode([
            'departments'        => $depts,
            'levels'             => $levels,
            'tracks'             => $tracks,
            'academic_years'     => $years,
            'semesters'          => $semesters,
            'subjects'           => $subjects,
            'user_track_id'      => $user['track_id'] !== null ? (int) $user['track_id'] : null,
            'track_changes_used' => $usedChanges,
            'track_changes_max'  => 3,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'track_history') {
        $targetUid = (int) ($_GET['user_id'] ?? $user['id']);
        if ($targetUid !== (int) $user['id']) {
            Rbac::requirePermission($user, 'track.grant_exception', $config);
        }
        $st = $pdo->prepare(
            'SELECT h.id, h.old_track_id, ot.code AS old_track_code,
                    h.new_track_id, nt.code AS new_track_code,
                    h.is_initial_choice, h.is_admin_exception, h.approved_by, h.reason, h.changed_at
             FROM user_track_changes h
             LEFT JOIN academic_tracks ot ON ot.id = h.old_track_id
             LEFT JOIN academic_tracks nt ON nt.id = h.new_track_id
             WHERE h.user_id = ?
             ORDER BY h.changed_at DESC LIMIT 50'
        );
        $st->execute([$targetUid]);
        echo json_encode(['history' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    fail(400, 'Action GET non reconnue.');
}

if ($method !== 'POST') {
    fail(405, 'Méthode non autorisée.');
}

if ($action === 'set_track') {
    $newTrackId = (int) ($input['track_id'] ?? 0);
    if ($newTrackId <= 0) {
        fail(422, 'Parcours invalide.');
    }

    $isAdminException = !empty($input['admin_exception']);
    $targetUid = isset($input['user_id']) && (int) $input['user_id'] !== (int) $user['id']
        ? (int) $input['user_id']
        : (int) $user['id'];
    $reason = mb_substr(trim((string) ($input['reason'] ?? '')), 0, 400);

    if ($targetUid !== (int) $user['id'] || $isAdminException) {
        Rbac::requirePermission($user, 'track.grant_exception', $config);
        $isAdminException = true;
    }

    // Vérifie que le parcours existe et est actif
    $trSt = $pdo->prepare('SELECT id, code, name FROM academic_tracks WHERE id = ? AND is_active = TRUE');
    $trSt->execute([$newTrackId]);
    $track = $trSt->fetch(PDO::FETCH_ASSOC);
    if (!$track) {
        fail(404, 'Parcours introuvable ou inactif.');
    }

    $pdo->beginTransaction();
    try {
        $uSt = $pdo->prepare('SELECT id, level, track_id FROM users WHERE id = ? FOR UPDATE');
        $uSt->execute([$targetUid]);
        $targetUser = $uSt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            $pdo->rollBack();
            fail(404, 'Utilisateur introuvable.');
        }

        // Garde-fou périmètre : parcours GLSI/TR interdits pour DIC
        if (preg_match('/^DIC[123]?$/i', (string) ($targetUser['level'] ?? '')) === 1) {
            $pdo->rollBack();
            fail(422, 'Les parcours TR et GLSI ne concernent que les classes DUT et Licence (hors périmètre DIC).');
        }

        $oldTrackId = $targetUser['track_id'] !== null ? (int) $targetUser['track_id'] : null;

        // Changement identique (annulé / sans effet) : ne PAS comptabiliser !
        if ($oldTrackId === $newTrackId) {
            $pdo->commit();
            echo json_encode([
                'ok'      => true,
                'changed' => false,
                'track'   => $track,
                'message' => 'Parcours inchangé (aucune modification comptabilisée).',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $isInitial = ($oldTrackId === null);

        if (!$isInitial && !$isAdminException) {
            $cntSt = $pdo->prepare(
                "SELECT COUNT(*)::int FROM user_track_changes
                 WHERE user_id = ?
                   AND is_initial_choice = FALSE
                   AND is_admin_exception = FALSE
                   AND changed_at >= date_trunc('month', CURRENT_TIMESTAMP)"
            );
            $cntSt->execute([$targetUid]);
            $used = (int) $cntSt->fetchColumn();
            if ($used >= 3) {
                $pdo->rollBack();
                fail(429, "Limite de 3 changements de parcours ce mois-ci atteinte. Contacte l'administration pour une autorisation exceptionnelle.");
            }
        }

        $pdo->prepare('UPDATE users SET track_id = ? WHERE id = ?')->execute([$newTrackId, $targetUid]);
        $pdo->prepare(
            'INSERT INTO user_track_changes (user_id, old_track_id, new_track_id, is_initial_choice, is_admin_exception, approved_by, reason)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $targetUid,
            $oldTrackId,
            $newTrackId,
            $isInitial ? 'true' : 'false',
            $isAdminException ? 'true' : 'false',
            $isAdminException ? (int) $user['id'] : null,
            $reason,
        ]);

        if ($isAdminException) {
            Rbac::auditLog($pdo, (int) $user['id'], 'track.admin_exception', 'user', (string) $targetUid, ['track_id' => $oldTrackId], ['track_id' => $newTrackId], $reason);
        }

        $pdo->commit();
        echo json_encode([
            'ok'                => true,
            'changed'           => true,
            'is_initial_choice' => $isInitial,
            'is_admin_exception'=> $isAdminException,
            'track'             => $track,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// Gestion du référentiel par admin/super_admin (ajout d'années, semestres validés, matières validées)
Rbac::requirePermission($user, 'academic.manage', $config);

if ($action === 'create_year') {
    $label = trim((string) ($input['label'] ?? ''));
    $isCurrent = !empty($input['is_current']);
    if (!preg_match('/^\d{4}-\d{4}$/', $label)) {
        fail(422, 'Format d’année universitaire invalide (attendu : YYYY-YYYY).');
    }
    $pdo->beginTransaction();
    try {
        if ($isCurrent) {
            $pdo->exec('UPDATE academic_years SET is_current = FALSE WHERE is_current = TRUE');
        }
        $st = $pdo->prepare(
            'INSERT INTO academic_years (label, is_current) VALUES (?, ?)
             ON CONFLICT (label) DO UPDATE SET is_current = EXCLUDED.is_current
             RETURNING id'
        );
        $st->execute([$label, $isCurrent ? 'true' : 'false']);
        $id = (int) $st->fetchColumn();
        $pdo->commit();
        echo json_encode(['ok' => true, 'id' => $id, 'label' => $label], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'create_semester') {
    $code    = strtoupper(trim((string) ($input['code'] ?? '')));
    $label   = trim((string) ($input['label'] ?? ''));
    $levelId = (int) ($input['level_id'] ?? 0);
    if ($code === '' || $label === '' || $levelId <= 0) {
        fail(422, 'code, label et level_id obligatoires.');
    }
    try {
        $st = $pdo->prepare('INSERT INTO academic_semesters (code, label, level_id) VALUES (?, ?, ?) RETURNING id');
        $st->execute([mb_substr($code, 0, 16), mb_substr($label, 0, 80), $levelId]);
        echo json_encode(['ok' => true, 'id' => (int) $st->fetchColumn()], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        if ($e->getCode() === '23505') fail(409, 'Ce semestre existe déjà pour ce niveau.');
        if ($e->getCode() === '23503') fail(422, 'Niveau académique introuvable.');
        throw $e;
    }
    exit;
}

if ($action === 'create_subject') {
    $code   = strtoupper(trim((string) ($input['code'] ?? '')));
    $name   = trim((string) ($input['name'] ?? ''));
    $deptId = (int) ($input['department_id'] ?? 0);
    if ($name === '' || $deptId <= 0) {
        fail(422, 'name et department_id obligatoires.');
    }
    try {
        $st = $pdo->prepare('INSERT INTO academic_subjects (code, name, department_id) VALUES (?, ?, ?) RETURNING id');
        $st->execute([mb_substr($code ?: strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 10)), 0, 32), mb_substr($name, 0, 140), $deptId]);
        echo json_encode(['ok' => true, 'id' => (int) $st->fetchColumn()], JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        if ($e->getCode() === '23505') fail(409, 'Une matière avec ce code existe déjà dans ce département.');
        if ($e->getCode() === '23503') fail(422, 'Département académique introuvable.');
        throw $e;
    }
    exit;
}

fail(400, 'Action POST non reconnue.');
