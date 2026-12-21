<?php
// Garde budgétaire indépendant par fournisseur IA (Lot 6)
// Seuils validés :
// - 80 % : avertissement
// - 90 % : alerte renforcée + limitation des opérations coûteuses selon règles Super Admin
// - 100 % : blocage des nouvelles opérations coûteuses, préservation des services essentiels
// Ne modifie JAMAIS silencieusement un niveau choisi manuellement par l'utilisateur.

final class BudgetGuard {
    public static function evaluateProvider(PDO $pdo, string $providerCode): array {
        $default = [
            'provider_code'         => $providerCode,
            'has_budget'            => false,
            'monthly_limit_usd'     => null,
            'spent_estimated_usd'   => 0.0,
            'spent_confirmed_usd'   => 0.0,
            'total_tracked_usd'     => 0.0,
            'unverifiable_calls'    => 0,
            'utilization_pct'       => 0.0,
            'threshold_level'       => 'ok', // ok | warning_80 | alert_90 | blocked_100
            'restrict_expert_at_90' => true,
            'block_costly_at_100'   => true,
        ];

        try {
            $bSt = $pdo->prepare(
                'SELECT monthly_limit_usd, warn_pct, alert_pct, restrict_expert_at_90, block_costly_at_100, is_active
                 FROM provider_budgets
                 WHERE provider_code = ?'
            );
            $bSt->execute([$providerCode]);
            $budget = $bSt->fetch(PDO::FETCH_ASSOC);

            $sSt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN cost_status = 'estimated' THEN cost_usd ELSE 0 END), 0) AS est_usd,
                    COALESCE(SUM(CASE WHEN cost_status = 'confirmed' THEN cost_usd ELSE 0 END), 0) AS conf_usd,
                    COUNT(*) FILTER (WHERE cost_status = 'unverifiable')::int AS unv_calls
                 FROM provider_cost_entries
                 WHERE provider_code = ?
                   AND is_current = TRUE
                   AND created_at >= date_trunc('month', CURRENT_TIMESTAMP)"
            );
            $sSt->execute([$providerCode]);
            $spend = $sSt->fetch(PDO::FETCH_ASSOC) ?: [];

            $est  = (float) ($spend['est_usd'] ?? 0.0);
            $conf = (float) ($spend['conf_usd'] ?? 0.0);
            $tot  = round($est + $conf, 6);
            $default['spent_estimated_usd'] = round($est, 6);
            $default['spent_confirmed_usd'] = round($conf, 6);
            $default['total_tracked_usd']   = $tot;
            $default['unverifiable_calls']  = (int) ($spend['unv_calls'] ?? 0);

            if (!$budget || !$budget['is_active'] || $budget['monthly_limit_usd'] === null || (float) $budget['monthly_limit_usd'] <= 0) {
                return $default;
            }

            $limit = (float) $budget['monthly_limit_usd'];
            $warnPct  = max(1, (int) ($budget['warn_pct'] ?? 80));
            $alertPct = max($warnPct, (int) ($budget['alert_pct'] ?? 90));
            $pct = round(($tot / $limit) * 100.0, 2);

            $level = 'ok';
            if ($pct >= 100.0) {
                $level = 'blocked_100';
            } elseif ($pct >= $alertPct) {
                $level = 'alert_90';
            } elseif ($pct >= $warnPct) {
                $level = 'warning_80';
            }

            if ($level !== 'ok') {
                self::recordAlertIfNew($pdo, $providerCode, $level, $pct, $tot, $limit);
            }

            return [
                'provider_code'         => $providerCode,
                'has_budget'            => true,
                'monthly_limit_usd'     => $limit,
                'spent_estimated_usd'   => round($est, 6),
                'spent_confirmed_usd'   => round($conf, 6),
                'total_tracked_usd'     => $tot,
                'unverifiable_calls'    => (int) ($spend['unv_calls'] ?? 0),
                'utilization_pct'       => $pct,
                'threshold_level'       => $level,
                'restrict_expert_at_90' => (bool) ($budget['restrict_expert_at_90'] ?? true),
                'block_costly_at_100'   => (bool) ($budget['block_costly_at_100'] ?? true),
            ];
        } catch (Throwable $e) {
            error_log('BudgetGuard evaluateProvider ignored: ' . $e->getMessage());
            return $default;
        }
    }

    public static function isTierAllowedByBudget(array $budgetState, string $tier): bool {
        if (empty($budgetState['has_budget'])) {
            return true;
        }
        $lvl = $budgetState['threshold_level'] ?? 'ok';
        if ($lvl === 'blocked_100' && !empty($budgetState['block_costly_at_100'])) {
            // À 100 % : bloque les opérations coûteuses (expert, advanced) ; préserve services essentiels / fast si autorisé
            return $tier === 'fast';
        }
        if ($lvl === 'alert_90' && !empty($budgetState['restrict_expert_at_90'])) {
            // À 90 % : limite le niveau le plus coûteux (expert) selon règle Super Admin
            return $tier !== 'expert';
        }
        return true;
    }

    private static function recordAlertIfNew(
        PDO $pdo,
        string $providerCode,
        string $thresholdLevel,
        float $pct,
        float $spentUsd,
        float $limitUsd
    ): void {
        try {
            $monthKey = date('Y-m');
            $st = $pdo->prepare(
                'INSERT INTO budget_alerts_log (provider_code, period_key, threshold_level, utilization_pct, spent_usd, limit_usd)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (provider_code, period_key, threshold_level) DO NOTHING'
            );
            $st->execute([$providerCode, $monthKey, $thresholdLevel, $pct, $spentUsd, $limitUsd]);
        } catch (Throwable $e) {
            // Ignore les erreurs d'alerte pour ne pas bloquer le flux
        }
    }
}
