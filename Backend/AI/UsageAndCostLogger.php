<?php
// Journalisation technique (ai_call_logs) & Coûts fournisseurs versionnés (provider_cost_entries) — Lot 3
// Règles absolues :
// - AUCUN texte privé de conversation enregistré dans le monitoring.
// - Un coût non vérifiable a TOUJOURS cost_usd = NULL (JAMAIS 0).
// - provider_cost_entries supporte les réconciliations/ajustements multiples par call_log_id via is_current + supersedes_entry_id.

require_once __DIR__ . '/AiContracts.php';

final class UsageAndCostLogger {
    /**
     * Enregistre l'appel technique dans ai_call_logs puis son entrée de coût initiale dans provider_cost_entries.
     */
    public static function logCallAndCost(PDO $pdo, array $meta, AiResponse $response): ?int {
        $status = 'success';
        $errCode = null;
        if (!$response->ok) {
            $errCode = $response->error?->code ?? 'unknown_error';
            if ($errCode === 'timeout_uncertain') {
                $status = 'timeout_uncertain';
            } elseif ($response->error?->isProviderFault) {
                $status = 'provider_error';
            } else {
                $status = 'client_error';
            }
        }

        try {
            $st = $pdo->prepare(
                'INSERT INTO ai_call_logs (
                    request_correlation_id, user_id, conversation_id, operation_type,
                    agent_name, requested_mode, resolved_tier, routing_reason,
                    provider_code, model_key, attempt_number, is_fallback,
                    status, http_status, error_code,
                    input_tokens, output_tokens, reasoning_tokens, usage_source, latency_ms
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 RETURNING id'
            );
            $st->execute([
                mb_substr((string) ($meta['correlation_id'] ?? bin2hex(random_bytes(8))), 0, 64),
                isset($meta['user_id']) && (int) $meta['user_id'] > 0 ? (int) $meta['user_id'] : null,
                isset($meta['conversation_id']) ? mb_substr((string) $meta['conversation_id'], 0, 36) : null,
                mb_substr((string) ($meta['operation_type'] ?? 'chat'), 0, 32),
                isset($meta['agent_name']) ? mb_substr((string) $meta['agent_name'], 0, 40) : null,
                isset($meta['requested_mode']) ? mb_substr((string) $meta['requested_mode'], 0, 16) : null,
                isset($meta['resolved_tier']) ? mb_substr((string) $meta['resolved_tier'], 0, 16) : null,
                isset($meta['routing_reason']) ? mb_substr((string) $meta['routing_reason'], 0, 80) : null,
                mb_substr($response->providerCode, 0, 32),
                mb_substr($response->modelKey, 0, 80),
                max(1, $response->attempts),
                !empty($meta['is_fallback']) ? 'true' : 'false',
                $status,
                $response->httpStatus,
                $errCode !== null ? mb_substr($errCode, 0, 40) : null,
                $response->inputTokens,
                $response->outputTokens,
                $response->reasoningTokens,
                $response->usageSource,
                max(0, $response->latencyMs),
            ]);
            $callLogId = (int) $st->fetchColumn();
            if ($callLogId > 0) {
                self::recordInitialCostEntry($pdo, $callLogId, $response, $status);
            }
            return $callLogId > 0 ? $callLogId : null;
        } catch (Throwable $e) {
            error_log('UsageAndCostLogger error: ' . $e->getMessage());
            return null;
        }
    }

    private static function findActivePricing(PDO $pdo, string $providerCode, string $modelKey): ?array {
        $st = $pdo->prepare(
            'SELECT p.id, p.input_per_1m_usd, p.output_per_1m_usd, p.reasoning_per_1m_usd
             FROM ai_model_pricing p
             JOIN ai_models m ON m.id = p.model_id
             WHERE m.provider_code = ? AND m.model_key = ?
               AND p.effective_from <= CURRENT_TIMESTAMP
               AND (p.effective_to IS NULL OR p.effective_to > CURRENT_TIMESTAMP)
             ORDER BY p.effective_from DESC
             LIMIT 1'
        );
        $st->execute([$providerCode, $modelKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function recordInitialCostEntry(PDO $pdo, int $callLogId, AiResponse $response, string $callStatus): void {
        $pricingId  = null;
        $costStatus = 'unverifiable';
        $costUsd    = null;
        $note       = null;

        if ($callStatus === 'timeout_uncertain') {
            $costStatus = 'unverifiable';
            $costUsd    = null; // JAMAIS 0 : facturation fournisseur incertaine sur timeout
            $note       = 'Timeout réseau : facturation fournisseur non vérifiable sans réconciliation.';
        } elseif ($callStatus === 'provider_error' || $callStatus === 'client_error') {
            if ($response->usageSource === 'provider_metadata' && $response->inputTokens !== null) {
                $pricing = self::findActivePricing($pdo, $response->providerCode, $response->modelKey);
                if ($pricing) {
                    $pricingId  = (int) $pricing['id'];
                    $costStatus = 'estimated';
                    $costUsd    = self::computeUsd($pricing, $response->inputTokens, $response->outputTokens ?? 0, $response->reasoningTokens ?? 0);
                } else {
                    $note = 'Tarif modèle absent pour calculer une estimation.';
                }
            } else {
                // Erreur avant génération (ex: 429/503 sans usageMetadata) -> non vérifiable tant que non confirmé, ou NULL
                $costStatus = 'unverifiable';
                $costUsd    = null;
                $note       = 'Appel en échec sans usageMetadata fournisseur.';
            }
        } elseif ($response->usageSource === 'provider_metadata' && $response->inputTokens !== null) {
            $pricing = self::findActivePricing($pdo, $response->providerCode, $response->modelKey);
            if ($pricing) {
                $pricingId  = (int) $pricing['id'];
                $costStatus = 'estimated';
                $costUsd    = self::computeUsd($pricing, $response->inputTokens, $response->outputTokens ?? 0, $response->reasoningTokens ?? 0);
            } else {
                $costStatus = 'unverifiable';
                $costUsd    = null;
                $note       = 'Aucun tarif actif dans ai_model_pricing pour ce modèle.';
            }
        } else {
            $costStatus = 'unverifiable';
            $costUsd    = null;
            $note       = 'Métadonnées tokens (usageMetadata) indisponibles.';
        }

        $st = $pdo->prepare(
            'INSERT INTO provider_cost_entries (
                call_log_id, provider_code, model_key, entry_type, cost_status,
                cost_usd, pricing_id, supersedes_entry_id, is_current, note
             ) VALUES (?, ?, ?, \'initial_estimate\', ?, ?, ?, NULL, TRUE, ?)'
        );
        $st->execute([
            $callLogId,
            mb_substr($response->providerCode, 0, 32),
            mb_substr($response->modelKey, 0, 80),
            $costStatus,
            $costUsd !== null ? number_format($costUsd, 8, '.', '') : null,
            $pricingId,
            $note,
        ]);
    }

    public static function computeUsd(array $pricing, int $inputTokens, int $outputTokens, int $reasoningTokens = 0): float {
        $inRate   = (float) ($pricing['input_per_1m_usd'] ?? 0.0);
        $outRate  = (float) ($pricing['output_per_1m_usd'] ?? 0.0);
        $reasRate = $pricing['reasoning_per_1m_usd'] !== null ? (float) $pricing['reasoning_per_1m_usd'] : $outRate;
        return round(
            ($inputTokens * $inRate + $outputTokens * $outRate + $reasoningTokens * $reasRate) / 1_000_000.0,
            8
        );
    }

    /**
     * Enregistre une réconciliation fournisseur ou un ajustement sur un call_log_id existant.
     * Remplace l'ancienne entrée courante (is_current=FALSE) tout en conservant l'historique complet.
     */
    public static function recordCostReconciliation(
        PDO $pdo,
        int $callLogId,
        string $entryType,   // provider_reconciliation | adjustment
        string $costStatus,  // estimated | confirmed | unverifiable
        ?float $costUsd,
        int $recordedBy,
        string $note = ''
    ): array {
        if (!in_array($entryType, ['provider_reconciliation', 'adjustment'], true)) {
            return ['ok' => false, 'error' => 'Type d’entrée de coût invalide.'];
        }
        if (!in_array($costStatus, ['estimated', 'confirmed', 'unverifiable'], true)) {
            return ['ok' => false, 'error' => 'Statut de coût invalide.'];
        }
        if ($costStatus === 'unverifiable') {
            $costUsd = null; // Garanti : jamais 0
        } elseif ($costUsd === null || $costUsd < 0) {
            return ['ok' => false, 'error' => 'Montant cost_usd valide (>= 0) requis pour un coût estimé ou confirmé.'];
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $curSt = $pdo->prepare(
                'SELECT id, provider_code, model_key FROM provider_cost_entries
                 WHERE call_log_id = ? AND is_current = TRUE
                 FOR UPDATE'
            );
            $curSt->execute([$callLogId]);
            $prev = $curSt->fetch(PDO::FETCH_ASSOC);

            if ($prev) {
                $providerCode = (string) $prev['provider_code'];
                $modelKey     = (string) $prev['model_key'];
                $prevId       = (int) $prev['id'];
                $pdo->prepare('UPDATE provider_cost_entries SET is_current = FALSE WHERE id = ?')->execute([$prevId]);
            } else {
                $logSt = $pdo->prepare('SELECT provider_code, model_key FROM ai_call_logs WHERE id = ?');
                $logSt->execute([$callLogId]);
                $log = $logSt->fetch(PDO::FETCH_ASSOC);
                if (!$log) {
                    if ($ownTx) $pdo->rollBack();
                    return ['ok' => false, 'error' => 'Appel ai_call_logs introuvable.'];
                }
                $providerCode = (string) $log['provider_code'];
                $modelKey     = (string) $log['model_key'];
                $prevId       = null;
            }

            $ins = $pdo->prepare(
                'INSERT INTO provider_cost_entries (
                    call_log_id, provider_code, model_key, entry_type, cost_status,
                    cost_usd, pricing_id, supersedes_entry_id, is_current, note, recorded_by
                 ) VALUES (?, ?, ?, ?, ?, ?, NULL, ?, TRUE, ?, ?)
                 RETURNING id'
            );
            $ins->execute([
                $callLogId,
                $providerCode,
                $modelKey,
                $entryType,
                $costStatus,
                $costUsd !== null ? number_format($costUsd, 8, '.', '') : null,
                $prevId,
                mb_substr(trim($note), 0, 500),
                $recordedBy,
            ]);
            $newId = (int) $ins->fetchColumn();
            if ($ownTx) {
                $pdo->commit();
            }
            return ['ok' => true, 'entry_id' => $newId, 'supersedes_entry_id' => $prevId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
