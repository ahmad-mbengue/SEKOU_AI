<?php
// Model Router — 3 niveaux (Rapide, Avancé, Expert) + mode Auto par défaut (Lot 5)
// RÈGLE ABSOLUE : ne JAMAIS rétrograder silencieusement un niveau choisi manuellement par l'utilisateur.

require_once __DIR__ . '/BudgetGuard.php';

final class ModelRouter {
    public const VALID_MODES = ['auto', 'fast', 'advanced', 'expert'];
    public const TIER_LABELS = [
        'fast'     => 'Rapide',
        'advanced' => 'Avancé',
        'expert'   => 'Expert',
    ];

    /**
     * Résout les modèles activés par niveau depuis PostgreSQL (ai_models) avec repli sur $config.
     * Seuls les fournisseurs explicitement activés (Gemini au lancement) sont retenus.
     */
    public static function getConfiguredTierModels(?PDO $pdo, array $config): array {
        $fallbackFast = trim((string) ($config['fallback_model'] ?? 'gemini-3.1-flash-lite')) ?: 'gemini-3.1-flash-lite';
        $primaryAdv   = trim((string) ($config['model'] ?? 'gemini-3-flash-preview')) ?: 'gemini-3-flash-preview';
        $expertModel  = trim((string) ($config['expert_model'] ?? $primaryAdv)) ?: $primaryAdv;

        $map = [
            'fast'     => [['provider' => 'gemini', 'model' => $fallbackFast, 'is_fallback_allowed' => true]],
            'advanced' => [['provider' => 'gemini', 'model' => $primaryAdv,   'is_fallback_allowed' => true]],
            'expert'   => [['provider' => 'gemini', 'model' => $expertModel,  'is_fallback_allowed' => true]],
        ];

        if ($pdo === null) {
            return $map;
        }

        try {
            $rows = $pdo->query(
                "SELECT m.tier, m.provider_code, m.model_key, m.is_fallback_allowed
                 FROM ai_models m
                 JOIN ai_providers p ON p.code = m.provider_code
                 WHERE p.is_enabled = TRUE AND m.is_enabled = TRUE AND m.tier IN ('fast', 'advanced', 'expert')
                 ORDER BY m.priority ASC, m.id ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($rows)) {
                $dbMap = ['fast' => [], 'advanced' => [], 'expert' => []];
                foreach ($rows as $r) {
                    $dbMap[$r['tier']][] = [
                        'provider'            => (string) $r['provider_code'],
                        'model'               => (string) $r['model_key'],
                        'is_fallback_allowed' => (bool) $r['is_fallback_allowed'],
                    ];
                }
                foreach (['fast', 'advanced', 'expert'] as $t) {
                    if (!empty($dbMap[$t])) {
                        $map[$t] = $dbMap[$t];
                    }
                }
            }
        } catch (Throwable $e) {
            // Table pas encore initialisée : repli propre sur $config
        }

        return $map;
    }

    public static function classifyAutoTier(string $message, array $files, array $history): array {
        $msg = trim($message);
        $len = mb_strlen($msg);

        // Expert : raisonnement complexe, multi-documents, preuves mathématiques, architecture avancée
        $isExpert = count($files) >= 2
            || $len > 600
            || preg_match(
                '/\b(d[eé]monstration|d[eé]montre|preuve\s+math|compar(?:e|aison)\s+(?:de\s+)?(?:plusieurs|ces)\s+documents|architecture\s+compl[eè]te|audit\s+complet|th[eé]or[eè]me|optimisation\s+avanc[eé]e|raisonnement\s+approfondi|synth[eè]se\s+compl[eè]te)\b/iu',
                $msg
            ) === 1;
        if ($isExpert) {
            return ['tier' => 'expert', 'reason' => 'auto_complex_reasoning'];
        }

        // Avancé : code, maths, sciences, fichiers joints, UML, conversation suivie
        $isAdvanced = !empty($files)
            || $len > 200
            || count($history) >= 4
            || strpos($msg, '```') !== false
            || preg_match('/[{};]/', $msg) === 1
            || preg_match(
                '/\b(code|algorithme|algo|complexit[eé]|corrige|correction|exercice|tp|td|projet|architecture|uml|mermaid|sql|requ[eê]te|programme|fonction|classe|erreur|bug|debug|compare|diff[eé]rence|analyse|r[eé]sume|synth[eè]se|impl[eé]mente|java|python|php|javascript|c\+\+|pdf|word|docx|excel|xlsx|converti|export|format|graphe|graphique|courbe|diagramme|math|int[eé]grale|matrice|d[eé]riv[eé]e|cv|lettre\s+de\s+motivation)\b/iu',
                $msg
            ) === 1;
        if ($isAdvanced) {
            return ['tier' => 'advanced', 'reason' => !empty($files) ? 'auto_files' : 'auto_technical'];
        }

        return ['tier' => 'fast', 'reason' => 'auto_simple_query'];
    }

    /**
     * Sélectionne le niveau et les modèles candidats.
     * - Si mode manuel (fast/advanced/expert) et niveau indisponible (budget ou modèle désactivé) :
     *   NE RÉTROGRADE JAMAIS SILENCIEUSEMENT -> retourne ok=false avec alternatives explicites.
     * - Si mode auto : adapte selon les règles budgétaires et informe l'utilisateur via 'notice'.
     */
    public static function resolve(
        ?PDO $pdo,
        array $config,
        string $requestedMode,
        string $message,
        array $files = [],
        array $history = [],
        ?array $budgetState = null
    ): array {
        $reqMode = strtolower(trim($requestedMode));
        if (!in_array($reqMode, self::VALID_MODES, true)) {
            $reqMode = 'auto';
        }

        $tierModels = self::getConfiguredTierModels($pdo, $config);
        $activeProvider = (string) ($tierModels['advanced'][0]['provider'] ?? $tierModels['fast'][0]['provider'] ?? 'gemini');
        $budget = $budgetState ?? ($pdo ? BudgetGuard::evaluateProvider($pdo, $activeProvider) : ['has_budget' => false, 'threshold_level' => 'ok']);

        // --- MODE MANUEL : aucune rétrogradation silencieuse autorisée ---
        if ($reqMode !== 'auto') {
            $candidates = $tierModels[$reqMode] ?? [];
            $budgetOk   = BudgetGuard::isTierAllowedByBudget($budget, $reqMode);

            if (empty($candidates) || !$budgetOk) {
                $alternatives = [];
                foreach (['advanced', 'fast'] as $alt) {
                    if ($alt !== $reqMode && !empty($tierModels[$alt]) && BudgetGuard::isTierAllowedByBudget($budget, $alt)) {
                        $alternatives[] = [
                            'mode'  => $alt,
                            'label' => self::TIER_LABELS[$alt],
                        ];
                    }
                }
                $label = self::TIER_LABELS[$reqMode] ?? $reqMode;
                $why = !$budgetOk
                    ? "Le mode {$label} est temporairement restreint en raison du seuil budgétaire fournisseur ({$budget['utilization_pct']} %)."
                    : "Aucun modèle n'est actuellement activé pour le mode {$label}.";
                return [
                    'ok'             => false,
                    'code'           => 'tier_unavailable',
                    'requested_mode' => $reqMode,
                    'error'          => $why . " Aucune rétrogradation automatique n'a été appliquée : choisis un autre niveau ou passe en mode Auto.",
                    'alternatives'   => $alternatives,
                    'budget_level'   => $budget['threshold_level'] ?? 'ok',
                ];
            }

            $primary = $candidates[0];
            $chain = [$primary];
            // Secours interne uniquement vers un modèle Gemini explicitement autorisé en fallback du même niveau
            foreach (array_slice($candidates, 1) as $fb) {
                if (!empty($fb['is_fallback_allowed']) && $fb['provider'] === $primary['provider']) {
                    $chain[] = $fb;
                }
            }

            return [
                'ok'             => true,
                'requested_mode' => $reqMode,
                'resolved_tier'  => $reqMode,
                'routing_reason' => 'manual_' . $reqMode,
                'notice'         => null,
                'candidates'     => $chain,
            ];
        }

        // --- MODE AUTO : adaptation transparente selon complexité et budget ---
        $auto = self::classifyAutoTier($message, $files, $history);
        $tier = $auto['tier'];
        $reason = $auto['reason'];
        $notice = null;

        if (!BudgetGuard::isTierAllowedByBudget($budget, $tier)) {
            $originalLabel = self::TIER_LABELS[$tier] ?? $tier;
            if ($tier === 'expert' && BudgetGuard::isTierAllowedByBudget($budget, 'advanced')) {
                $tier   = 'advanced';
                $reason = 'auto_budget_adapted_to_advanced';
                $notice = "Mode Auto adapté en niveau Avancé (restriction budgétaire active sur {$originalLabel}).";
            } elseif (BudgetGuard::isTierAllowedByBudget($budget, 'fast')) {
                $tier   = 'fast';
                $reason = 'auto_budget_adapted_to_fast';
                $notice = "Mode Auto adapté en niveau Rapide (seuil budgétaire atteint).";
            } else {
                return [
                    'ok'             => false,
                    'code'           => 'budget_exhausted',
                    'requested_mode' => 'auto',
                    'error'          => 'Le budget fournisseur IA est temporairement atteint. Les services essentiels (bibliothèque, historique) restent disponibles.',
                    'alternatives'   => [],
                    'budget_level'   => $budget['threshold_level'] ?? 'blocked_100',
                ];
            }
        }

        // Chaîne de secours Gemini uniquement sur modèles explicitement activés et autorisés en fallback
        $chain = [];
        $seen = [];
        $order = match ($tier) {
            'expert'   => ['expert', 'advanced', 'fast'],
            'advanced' => ['advanced', 'fast'],
            default    => ['fast', 'advanced'],
        };
        foreach ($order as $tIdx => $t) {
            if ($tIdx > 0 && !BudgetGuard::isTierAllowedByBudget($budget, $t)) {
                continue;
            }
            foreach ($tierModels[$t] ?? [] as $cand) {
                if ($tIdx > 0 && empty($cand['is_fallback_allowed'])) {
                    continue;
                }
                $key = $cand['provider'] . ':' . $cand['model'];
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $chain[] = $cand;
                }
            }
        }

        return [
            'ok'             => !empty($chain),
            'requested_mode' => 'auto',
            'resolved_tier'  => $tier,
            'routing_reason' => $reason,
            'notice'         => $notice,
            'candidates'     => $chain,
        ];
    }
}
