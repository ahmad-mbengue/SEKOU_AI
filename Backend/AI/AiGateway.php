<?php
// AI Gateway centralisée — point d'entrée unique pour tous les appels LLM et embeddings (Lots 3 à 6)
require_once __DIR__ . '/AiContracts.php';
require_once __DIR__ . '/GeminiProvider.php';
require_once __DIR__ . '/ClaudeProvider.php';
require_once __DIR__ . '/OpenAIProvider.php';
require_once __DIR__ . '/ContextBudgetManager.php';
require_once __DIR__ . '/UsageAndCostLogger.php';
require_once __DIR__ . '/BudgetGuard.php';
require_once __DIR__ . '/QuotaManager.php';
require_once __DIR__ . '/ModelRouter.php';

final class AiGateway {
    private array $config;
    private ?PDO $injectedPdo;
    /** @var array<string, AiProviderInterface> */
    private array $providers = [];

    public function __construct(array $config, ?PDO $injectedPdo = null, ?array $customProviders = null) {
        $this->config      = $config;
        $this->injectedPdo = $injectedPdo;
        if ($customProviders !== null) {
            $this->providers = $customProviders;
        } else {
            $this->providers = [
                'gemini' => new GeminiProvider($config),
                'claude' => new ClaudeProvider($config),
                'openai' => new OpenAIProvider($config),
            ];
        }
    }

    /**
     * Résout PDO à la demande (sans retenir de référence membre pendant les appels cURL longs en production).
     */
    private function resolvePdo(): ?PDO {
        if ($this->injectedPdo !== null) {
            return $this->injectedPdo;
        }
        return function_exists('db') ? db() : null;
    }

    public function getProvider(string $code): AiProviderInterface {
        if (!isset($this->providers[$code])) {
            throw new ProviderDisabledException("Fournisseur inconnu : {$code}.");
        }
        $p = $this->providers[$code];
        if (!$p->isEnabled()) {
            throw new ProviderDisabledException("Le fournisseur '{$code}' est désactivé.");
        }
        return $p;
    }

    /**
     * Exécute un appel LLM complet : Budget -> Quota atomique -> Modèles candidats -> Logs & Coûts.
     */
    public function generateWithRouting(array $params): array {
        $user          = $params['user'] ?? null;
        $operationType = (string) ($params['operation_type'] ?? 'chat');
        $requestedMode = (string) ($params['requested_mode'] ?? 'auto');
        $message       = (string) ($params['message'] ?? '');
        $files         = (array) ($params['files'] ?? []);
        $history       = (array) ($params['history'] ?? []);
        $payload       = (array) ($params['payload'] ?? []);
        $allowSearch   = (bool) ($params['allow_search'] ?? false);
        $timeout       = (int) ($params['timeout_seconds'] ?? 45);
        $convId        = $params['conversation_id'] ?? null;
        $correlationId = (string) ($params['correlation_id'] ?? bin2hex(random_bytes(12)));
        $agentName     = $params['agent_name'] ?? null;
        $skipQuota     = (bool) ($params['skip_quota'] ?? false);

        // 1. Routage + garde budgétaire (sans rétrogradation silencieuse d'un choix manuel)
        $prePdo = $this->resolvePdo();
        if (isset($params['explicit_candidates'])) {
            $resolvedTier = (string) ($params['resolved_tier'] ?? 'advanced');
            $firstProv = (string) ($params['explicit_candidates'][0]['provider'] ?? 'gemini');
            if ($prePdo !== null) {
                $bState = BudgetGuard::evaluateProvider($prePdo, $firstProv);
                if (!BudgetGuard::isTierAllowedByBudget($bState, $resolvedTier)) {
                    return [
                        'ok'             => false,
                        'http_status'    => 429,
                        'code'           => 'budget_exhausted',
                        'error'          => "Opération '{$operationType}' restreinte par le seuil budgétaire fournisseur ({$bState['utilization_pct']} %).",
                        'alternatives'   => [],
                        'requested_mode' => $requestedMode,
                        'correlation_id' => $correlationId,
                    ];
                }
            }
            $route = [
                'ok'             => true,
                'requested_mode' => $requestedMode,
                'resolved_tier'  => $resolvedTier,
                'routing_reason' => (string) ($params['routing_reason'] ?? 'explicit'),
                'notice'         => null,
                'candidates'     => $params['explicit_candidates'],
            ];
        } else {
            $route = ModelRouter::resolve($prePdo, $this->config, $requestedMode, $message, $files, $history);
        }

        if (empty($route['ok'])) {
            return [
                'ok'             => false,
                'http_status'    => 429,
                'code'           => $route['code'] ?? 'tier_unavailable',
                'error'          => $route['error'] ?? 'Niveau IA indisponible.',
                'alternatives'   => $route['alternatives'] ?? [],
                'requested_mode' => $route['requested_mode'] ?? $requestedMode,
                'correlation_id' => $correlationId,
            ];
        }

        // 2. Réservation atomique de quota utilisateur (mode observe par défaut, enforce si activé)
        $quotaReserved = false;
        if (!$skipQuota && $prePdo !== null && is_array($user) && (int) ($user['id'] ?? 0) > 0) {
            $qRes = QuotaManager::reserve($prePdo, $user, $correlationId, $this->config);
            if (empty($qRes['allowed'])) {
                return [
                    'ok'             => false,
                    'http_status'    => 429,
                    'code'           => 'quota_exceeded',
                    'error'          => ($qRes['reason'] ?? 'Quota atteint.') . ' Renouvellement prévu : ' . ($qRes['resets_at'] ?? 'bientôt') . '.',
                    'resets_at'      => $qRes['resets_at'] ?? null,
                    'correlation_id' => $correlationId,
                ];
            }
            $quotaReserved = !empty($qRes['reserved']);
        }
        // Libère la référence locale $prePdo AVANT les appels HTTP externes pour que db_release() ferme réellement la socket PG
        unset($prePdo);

        // 3. Budget de contexte & maxOutputTokens (Lot 4)
        if (!empty($payload['contents']) && is_array($payload['contents'])) {
            $maxIn = (int) ($params['max_input_tokens'] ?? 14000);
            $payload['contents'] = ContextBudgetManager::trimGeminiContents($payload['contents'], $maxIn);
        }
        $maxOut = (int) ($params['max_output_tokens'] ?? ContextBudgetManager::maxOutputTokensFor($operationType, $route['resolved_tier']));

        // 4. Exécution sur les modèles candidats autorisés (Gemini uniquement tant que Claude/OpenAI désactivés)
        $candidates = $route['candidates'];
        $totalCand  = count($candidates);
        $lastResp   = null;

        foreach ($candidates as $idx => $cand) {
            $provCode = (string) ($cand['provider'] ?? 'gemini');
            $modelKey = (string) ($cand['model'] ?? '');
            if ($modelKey === '') {
                continue;
            }
            // Jamais d'appel vers un fournisseur désactivé même en fallback
            if (!isset($this->providers[$provCode]) || !$this->providers[$provCode]->isEnabled()) {
                continue;
            }
            $provider = $this->providers[$provCode];
            // Garde le timeout complet pour éviter d'avorter prématurément les réponses Gemini (thinking + RAG + Search)
            $callTimeout = $timeout;

            $req = new AiRequest(
                operationType: $operationType,
                modelKey: $modelKey,
                payload: $payload,
                timeoutSeconds: $callTimeout,
                maxOutputTokens: $maxOut,
                allowSearch: $allowSearch
            );

            $resp = $provider->generate($req);
            $lastResp = $resp;

            // Réouverture PDO propre après libération avant cURL
            $logPdo = $this->resolvePdo();
            if ($logPdo !== null) {
                UsageAndCostLogger::logCallAndCost($logPdo, [
                    'correlation_id'  => $correlationId,
                    'user_id'         => is_array($user) ? ($user['id'] ?? null) : null,
                    'conversation_id' => $convId,
                    'operation_type'  => $operationType,
                    'agent_name'      => $agentName,
                    'requested_mode'  => $route['requested_mode'],
                    'resolved_tier'   => $route['resolved_tier'],
                    'routing_reason'  => $route['routing_reason'],
                    'is_fallback'     => $idx > 0,
                ], $resp);
            }

            if ($resp->ok) {
                if ($quotaReserved && $logPdo !== null) {
                    $confirmedTok = (int) ($resp->inputTokens ?? 0) + (int) ($resp->outputTokens ?? 0) + (int) ($resp->reasoningTokens ?? 0);
                    QuotaManager::finalize($logPdo, $correlationId, 'success', $confirmedTok);
                }
                unset($logPdo);
                return [
                    'ok'             => true,
                    'response'       => $resp,
                    'requested_mode' => $route['requested_mode'],
                    'resolved_tier'  => $route['resolved_tier'],
                    'routing_reason' => $route['routing_reason'],
                    'notice'         => $route['notice'] ?? null,
                    'is_fallback'    => $idx > 0,
                    'correlation_id' => $correlationId,
                ];
            }
            unset($logPdo);

            // E-02 : Interruption sur erreur client 4xx OU timeout à facturation incertaine (évite double facturation!)
            if ($resp->error && (!$resp->error->isProviderFault || $resp->error->isUncertainBilling)) {
                break;
            }
        }

        // Finalisation équitable du quota en cas d'échec
        $logPdo = $this->resolvePdo();
        if ($quotaReserved && $logPdo !== null) {
            $errCode = $lastResp?->error?->code ?? 'provider_error';
            $outcome = ($errCode === 'timeout_uncertain')
                ? 'timeout_uncertain'
                : (($lastResp?->error?->isProviderFault ?? true) ? 'provider_error' : 'client_error');
            QuotaManager::finalize($logPdo, $correlationId, $outcome, 0);
        }
        unset($logPdo);

        $errCode = $lastResp?->error?->code ?? 'provider_error';
        $userErrMsg = $errCode === 'timeout_uncertain'
            ? "Le service IA met trop de temps à répondre (délai de {$timeout}s dépassé). Clique sur « Réessayer » ou passe en mode Rapide."
            : ($lastResp?->error?->message ?? 'Fournisseur IA temporairement indisponible.');

        return [
            'ok'             => false,
            'http_status'    => $errCode === 'timeout_uncertain' ? 504 : 502,
            'code'           => $errCode,
            'error'          => $userErrMsg,
            'response'       => $lastResp,
            'requested_mode' => $route['requested_mode'],
            'resolved_tier'  => $route['resolved_tier'],
            'correlation_id' => $correlationId,
        ];
    }

    /**
     * Centralise aussi les embeddings via GeminiProvider + garde budgétaire + télémétrie ai_call_logs.
     */
    public function embed(array $texts, string $taskType = 'RETRIEVAL_DOCUMENT', ?int $userId = null): AiResponse {
        $model = trim((string) ($this->config['embedding_model'] ?? 'gemini-embedding-001')) ?: 'gemini-embedding-001';
        $dims  = max(128, min(3072, (int) ($this->config['embedding_dims'] ?? 768)));

        $prePdo = $this->resolvePdo();
        if ($prePdo !== null) {
            $bState = BudgetGuard::evaluateProvider($prePdo, 'gemini');
            if (($bState['threshold_level'] ?? 'ok') === 'blocked_100' && !empty($bState['block_costly_at_100']) && $taskType === 'RETRIEVAL_DOCUMENT') {
                unset($prePdo);
                return new AiResponse(
                    false,
                    'gemini',
                    $model,
                    429,
                    error: new AiError('budget_exhausted', 429, 'Budget fournisseur atteint : indexation vectorielle suspendue.', false, false)
                );
            }
        }
        unset($prePdo);

        $provider = $this->getProvider('gemini');
        $resp = $provider->embed($texts, $taskType, $model, $dims);

        $logPdo = $this->resolvePdo();
        if ($logPdo !== null) {
            UsageAndCostLogger::logCallAndCost($logPdo, [
                'correlation_id' => 'emb-' . bin2hex(random_bytes(8)),
                'user_id'        => $userId,
                'operation_type' => 'embedding',
                'requested_mode' => 'auto',
                'resolved_tier'  => 'fast',
                'routing_reason' => 'rag_embedding',
                'is_fallback'    => false,
            ], $resp);
        }
        unset($logPdo);
        return $resp;
    }
}
