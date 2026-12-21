<?php
// Moteur de Quotas atomiques & équitables (Lot 6)
// - Mode observation par défaut (QUOTA_ENFORCEMENT_MODE=observe)
// - Comptage atomique PostgreSQL (idempotent via request_correlation_id)
// - Erreurs fournisseur (429/500/503) -> 0 requête et 0 token imputé à l'étudiant
// - Timeout incertain -> statut 'uncertain' explicite, sans pénaliser injustement le quota étudiant

require_once __DIR__ . '/../DocumentAccessGuard.php';

final class QuotaManager {
    public static function mode(?array $cfg = null): string {
        global $config;
        $c = $cfg ?? $config ?? [];
        $m = strtolower(trim((string) ($c['quota_enforcement_mode'] ?? 'observe')));
        return $m === 'enforce' ? 'enforce' : 'observe';
    }

    public static function getEffectiveLimits(PDO $pdo, array $user, ?array $cfg = null): array {
        $role = DocumentAccessGuard::resolveRole($user, $cfg) ?? 'student';
        $uid  = (int) ($user['id'] ?? 0);

        $limits = [
            'role'           => $role,
            'rpm_limit'      => null, // null = illimité tant que non défini après observation
            'daily_tokens'   => null,
            'source'         => 'default_unbounded',
        ];

        try {
            $st = $pdo->prepare('SELECT rpm_limit, daily_token_limit FROM quota_profiles WHERE role = ? AND is_active = TRUE');
            $st->execute([$role]);
            $prof = $st->fetch(PDO::FETCH_ASSOC);
            if ($prof) {
                $limits['rpm_limit']    = $prof['rpm_limit'] !== null ? (int) $prof['rpm_limit'] : null;
                $limits['daily_tokens'] = $prof['daily_token_limit'] !== null ? (int) $prof['daily_token_limit'] : null;
                $limits['source']       = 'role_profile';
            }

            if ($uid > 0) {
                $ovSt = $pdo->prepare(
                    'SELECT rpm_limit, daily_token_limit, expires_at
                     FROM user_quota_overrides
                     WHERE user_id = ? AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)
                     ORDER BY id DESC LIMIT 1'
                );
                $ovSt->execute([$uid]);
                $ov = $ovSt->fetch(PDO::FETCH_ASSOC);
                if ($ov) {
                    if ($ov['rpm_limit'] !== null) {
                        $limits['rpm_limit'] = (int) $ov['rpm_limit'];
                    }
                    if ($ov['daily_token_limit'] !== null) {
                        $limits['daily_tokens'] = (int) $ov['daily_token_limit'];
                    }
                    $limits['source'] = 'user_override';
                }
            }
        } catch (Throwable $e) {
            error_log('QuotaManager getEffectiveLimits ignored: ' . $e->getMessage());
        }

        return $limits;
    }

    /**
     * Réservation atomique avant l'appel fournisseur (idempotente par correlationId).
     * En mode 'observe', ne bloque jamais mais enregistre la trace pour statistiques.
     */
    public static function reserve(PDO $pdo, array $user, string $correlationId, ?array $cfg = null): array {
        $uid  = (int) ($user['id'] ?? 0);
        $mode = self::mode($cfg);
        $limits = self::getEffectiveLimits($pdo, $user, $cfg);

        if ($uid <= 0) {
            return ['allowed' => true, 'mode' => $mode, 'reserved' => false];
        }

        $minuteWindow = gmdate('Y-m-d\TH:i:00\Z');
        $dayWindow    = gmdate('Y-m-d');
        $minuteReset  = gmdate('Y-m-d\TH:i:00\Z', (int) (floor(time() / 60) * 60 + 60));
        $dayReset     = gmdate('Y-m-d\T00:00:00\Z', strtotime('tomorrow UTC'));

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Protection idempotente contre les doubles comptabilisations
            $dup = $pdo->prepare('SELECT status FROM user_quota_events WHERE request_correlation_id = ? FOR UPDATE');
            $dup->execute([$correlationId]);
            if ($dup->fetchColumn() !== false) {
                if ($ownTx) $pdo->commit();
                return ['allowed' => true, 'mode' => $mode, 'reserved' => true, 'idempotent_hit' => true];
            }

            // Crée/verrouille la fenêtre minute et la fenêtre jour atomiquement
            $pdo->prepare(
                "INSERT INTO user_quota_usage_windows (user_id, window_type, window_key, request_count, token_count)
                 VALUES (?, 'minute', ?, 0, 0), (?, 'day', ?, 0, 0)
                 ON CONFLICT (user_id, window_type, window_key) DO NOTHING"
            )->execute([$uid, $minuteWindow, $uid, $dayWindow]);

            $winSt = $pdo->prepare(
                "SELECT window_type, request_count, token_count
                 FROM user_quota_usage_windows
                 WHERE user_id = ? AND ((window_type = 'minute' AND window_key = ?) OR (window_type = 'day' AND window_key = ?))
                 FOR UPDATE"
            );
            $winSt->execute([$uid, $minuteWindow, $dayWindow]);
            $rows = $winSt->fetchAll(PDO::FETCH_ASSOC);
            $curRpm = 0;
            $curDayTokens = 0;
            foreach ($rows as $r) {
                if ($r['window_type'] === 'minute') {
                    $curRpm = (int) $r['request_count'];
                } elseif ($r['window_type'] === 'day') {
                    $curDayTokens = (int) $r['token_count'];
                }
            }

            if ($mode === 'enforce') {
                if ($limits['rpm_limit'] !== null && $curRpm >= $limits['rpm_limit']) {
                    if ($ownTx) $pdo->rollBack();
                    return [
                        'allowed'  => false,
                        'mode'     => $mode,
                        'reason'   => 'Quota de requêtes par minute atteint.',
                        'limit'    => $limits['rpm_limit'],
                        'current'  => $curRpm,
                        'resets_at'=> $minuteReset,
                    ];
                }
                if ($limits['daily_tokens'] !== null && $curDayTokens >= $limits['daily_tokens']) {
                    if ($ownTx) $pdo->rollBack();
                    return [
                        'allowed'  => false,
                        'mode'     => $mode,
                        'reason'   => 'Quota quotidien de tokens atteint.',
                        'limit'    => $limits['daily_tokens'],
                        'current'  => $curDayTokens,
                        'resets_at'=> $dayReset,
                    ];
                }
            }

            // Réservation atomique +1 requête sur la fenêtre minute
            $pdo->prepare(
                "UPDATE user_quota_usage_windows
                 SET request_count = request_count + 1, updated_at = CURRENT_TIMESTAMP
                 WHERE user_id = ? AND window_type = 'minute' AND window_key = ?"
            )->execute([$uid, $minuteWindow]);

            $pdo->prepare(
                "INSERT INTO user_quota_events (request_correlation_id, user_id, minute_window_key, day_window_key, status, tokens_charged)
                 VALUES (?, ?, ?, ?, 'reserved', 0)"
            )->execute([$correlationId, $uid, $minuteWindow, $dayWindow]);

            if ($ownTx) {
                $pdo->commit();
            }
            return ['allowed' => true, 'mode' => $mode, 'reserved' => true, 'limits' => $limits];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('QuotaManager reserve error: ' . $e->getMessage());
            // M-01 : fail-closed en mode enforce (ne jamais contourner les quotas sur erreur DB)
            if ($mode === 'enforce') {
                return [
                    'allowed'   => false,
                    'mode'      => $mode,
                    'reserved'  => false,
                    'reason'    => 'Vérification des quotas momentanément indisponible. Réessaie dans un instant.',
                    'resets_at' => $minuteReset,
                ];
            }
            return ['allowed' => true, 'mode' => $mode, 'reserved' => false];
        }
    }

    /**
     * Finalisation atomique et équitable après réponse du fournisseur.
     * - success           -> confirme la requête + ajoute les tokens confirmés
     * - provider_error    -> rembourse atomiquement la requête réservée (0 requête, 0 token)
     * - timeout_uncertain -> statut explicite 'uncertain', rembourse la requête réservée (sans affirmer 0 coût fournisseur)
     * - client_error      -> rembourse la requête réservée si aucun token consommé
     */
    public static function finalize(PDO $pdo, string $correlationId, string $outcome, int $confirmedTokens = 0): void {
        $confirmedTokens = max(0, $confirmedTokens);
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare(
                'SELECT id, user_id, minute_window_key, day_window_key, status
                 FROM user_quota_events
                 WHERE request_correlation_id = ?
                 FOR UPDATE'
            );
            $st->execute([$correlationId]);
            $ev = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ev || $ev['status'] !== 'reserved') {
                if ($ownTx) $pdo->commit(); // Déjà finalisé -> idempotent
                return;
            }

            $uid    = (int) $ev['user_id'];
            $minKey = (string) $ev['minute_window_key'];
            $dayKey = (string) $ev['day_window_key'];

            if ($outcome === 'success') {
                $pdo->prepare(
                    "UPDATE user_quota_usage_windows
                     SET request_count = request_count + 1, token_count = token_count + ?, updated_at = CURRENT_TIMESTAMP
                     WHERE user_id = ? AND window_type = 'day' AND window_key = ?"
                )->execute([$confirmedTokens, $uid, $dayKey]);
                $pdo->prepare(
                    "UPDATE user_quota_events SET status = 'committed', tokens_charged = ?, finalized_at = CURRENT_TIMESTAMP WHERE id = ?"
                )->execute([$confirmedTokens, $ev['id']]);
            } elseif ($outcome === 'timeout_uncertain') {
                // État explicite 'uncertain' : ne pénalise pas l'étudiant tant que non confirmé,
                // tout en gardant la trace de l'incertitude côté monitoring.
                $pdo->prepare(
                    "UPDATE user_quota_usage_windows
                     SET request_count = GREATEST(0, request_count - 1), updated_at = CURRENT_TIMESTAMP
                     WHERE user_id = ? AND window_type = 'minute' AND window_key = ?"
                )->execute([$uid, $minKey]);
                $pdo->prepare(
                    "UPDATE user_quota_events SET status = 'uncertain', tokens_charged = 0, finalized_at = CURRENT_TIMESTAMP WHERE id = ?"
                )->execute([$ev['id']]);
            } else {
                // provider_error (429/500/503) ou client_error sans conso : 0 requête, 0 token imputé à l'étudiant
                $pdo->prepare(
                    "UPDATE user_quota_usage_windows
                     SET request_count = GREATEST(0, request_count - 1), updated_at = CURRENT_TIMESTAMP
                     WHERE user_id = ? AND window_type = 'minute' AND window_key = ?"
                )->execute([$uid, $minKey]);
                $pdo->prepare(
                    "UPDATE user_quota_events SET status = 'released_provider_fault', tokens_charged = 0, finalized_at = CURRENT_TIMESTAMP WHERE id = ?"
                )->execute([$ev['id']]);
            }

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('QuotaManager finalize ignored: ' . $e->getMessage());
        }
    }
}
