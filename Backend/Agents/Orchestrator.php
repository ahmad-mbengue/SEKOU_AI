<?php
// Orchestrateur Multi-Agents contrôlé (Lot 10)
// RÈGLES ABSOLUES :
// - Partage AiGateway et ModelRouter (pas d'instance ou de modèle dédié par agent).
// - Question simple = 1 seul appel LLM (0 surcoût).
// - Plafond strict max_steps = 2 (génération + vérification sélective sur tâches complexes avec RAG).
// - AUCUN droit autonome sur la production, la sécurité, le RBAC, les budgets ou les configurations.
// - AUCUN entraînement automatique sur les conversations privées.

require_once __DIR__ . '/../AI/AiGateway.php';

final class SekouOrchestrator {
    public const MAX_STEPS = 2;

    public const AGENT_DIRECTIVES = [
        'direct'             => '',
        'academic_rag'       => "Mode Agent Académique ESP : appuie-toi en priorité sur les extraits <esp_knowledge_base> fournis et cite précisément document/page/section. Si l'étudiant demande un logigramme, un organigramme ou un diagramme d'un concept/protocole/procédure issu des supports (même si le support est purement textuel), génère-le directement avec le moteur graphique adapté (```mermaid flowchart TD/sequenceDiagram, etc.) sans jamais refuser.",
        'code_tech'          => "Mode Agent Code & Architecture : produis un code propre, compilable, commenté, analyse la complexité et propose des diagrammes Mermaid propres uniquement si demandés.",
        'math_science'       => "Mode Agent Mathématiques & Sciences : rédige chaque étape rigoureusement, vérifie les calculs et utilise exclusivement des délimiteurs LaTeX/KaTeX valides.",
        'document_redaction' => "Mode Agent Analyse & Rédaction : structure clairement la synthèse, compare rigoureusement les éléments fournis (CV, lettres, documents multiples) sans inventer de faits.",
    ];

    /**
     * Choisit l'agent spécialisé pertinent (ou 'direct' pour les requêtes simples -> 1 seul appel).
     */
    public static function selectPlan(string $message, array $files, array $ragHits, array $turnAnalysis): array {
        $msg = trim($message);
        $hasRag = !empty($ragHits);

        $agent = 'direct';
        if (count($files) >= 1 || preg_match('/\b(cv|lettre\s+de\s+motivation|compar(?:e|er|aison)|synth[eè]se|r[eé]sume|rapport)\b/iu', $msg) === 1) {
            $agent = 'document_redaction';
        } elseif ($hasRag) {
            $agent = 'academic_rag';
        } elseif (preg_match('/\b(int[eé]grale|d[eé]riv[eé]e|matrice|th[eé]or[eè]me|d[eé]montre|limite|probabilit[eé]|statistique|[eé]quation|polyn[oô]me)\b/iu', $msg) === 1) {
            $agent = 'math_science';
        } elseif (strpos($msg, '```') !== false || preg_match('/\b(code|bug|debug|algorithme|sql|php|python|java|javascript|c\+\+|pointeur|socket|docker|uml|architecture)\b/iu', $msg) === 1) {
            $agent = 'code_tech';
        }

        // Le vérificateur ne se déclenche QUE sur des réponses académiques RAG complexes (jamais sur question simple)
        $needsVerifier = ($agent === 'academic_rag' && count($ragHits) >= 2 && mb_strlen($msg) >= 35 && empty($turnAnalysis['is_followup']));

        return [
            'agent'          => $agent,
            'directive'      => self::AGENT_DIRECTIVES[$agent] ?? '',
            'needs_verifier' => $needsVerifier,
            'max_steps'      => $needsVerifier ? self::MAX_STEPS : 1,
        ];
    }

    /**
     * Charge la mémoire opérationnelle structurée (isolée par conversation_id + user_id).
     */
    public static function loadOperationalMemory(PDO $pdo, string $conversationId, int $userId): array {
        try {
            $st = $pdo->prepare(
                'SELECT state_json FROM conversation_operational_memory WHERE conversation_id = ? AND user_id = ?'
            );
            $st->execute([$conversationId, $userId]);
            $raw = $st->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (Throwable $e) {
            // Table facultative avant migration
        }
        return [];
    }

    public static function saveOperationalMemory(PDO $pdo, string $conversationId, int $userId, array $state): void {
        try {
            $st = $pdo->prepare(
                'INSERT INTO conversation_operational_memory (conversation_id, user_id, state_json, updated_at)
                 VALUES (?, ?, ?::jsonb, CURRENT_TIMESTAMP)
                 ON CONFLICT (conversation_id) DO UPDATE SET
                    state_json = EXCLUDED.state_json,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE conversation_operational_memory.user_id = EXCLUDED.user_id'
            );
            $st->execute([$conversationId, $userId, json_encode($state, JSON_UNESCAPED_UNICODE)]);
        } catch (Throwable $e) {
            error_log('Operational memory save ignored: ' . $e->getMessage());
        }
    }

    /**
     * Vérification de fiabilité des citations (zéro appel LLM supplémentaire pour le contrôle déterministe de base,
     * afin de maîtriser coût et latence, avec option de passe vérificateur si demandé).
     */
    public static function auditCitationsAgainstSources(string $reply, array $ragHits): array {
        if (empty($ragHits)) {
            return ['verified' => true, 'unverified_refs' => []];
        }
        $allowedTitles = array_map(fn($h) => mb_strtolower(trim((string) ($h['title'] ?? ''))), $ragHits);
        $warnings = [];
        if (preg_match_all('/Source\s*:\s*([^\n—|]+)/iu', $reply, $m)) {
            foreach ($m[1] as $cited) {
                $norm = mb_strtolower(trim($cited));
                $matched = false;
                foreach ($allowedTitles as $t) {
                    if ($t !== '' && (str_contains($norm, $t) || str_contains($t, $norm))) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched && $norm !== '') {
                    $warnings[] = trim($cited);
                }
            }
        }
        return ['verified' => empty($warnings), 'unverified_refs' => $warnings];
    }

    /**
     * Exécute le plan via AiGateway sous contrôle strict des quotas, budgets et max_steps.
     */
    public static function execute(AiGateway $gateway, array $params, array $ragHits = [], array $turnAnalysis = []): array {
        $enabled = (bool) ($params['orchestrator_enabled'] ?? true);
        $plan = $enabled
            ? self::selectPlan((string) ($params['message'] ?? ''), (array) ($params['files'] ?? []), $ragHits, $turnAnalysis)
            : ['agent' => 'direct', 'directive' => '', 'needs_verifier' => false, 'max_steps' => 1];

        $payload = $params['payload'];
        if ($plan['directive'] !== '' && !empty($payload['contents'])) {
            $lastIdx = count($payload['contents']) - 1;
            if (($payload['contents'][$lastIdx]['role'] ?? '') === 'user') {
                array_unshift($payload['contents'][$lastIdx]['parts'], [
                    'text' => "<agent_directive>\n" . $plan['directive'] . "\n</agent_directive>\n\n",
                ]);
            }
        }

        $params['payload']    = $payload;
        $params['agent_name'] = $plan['agent'];

        $res = $gateway->generateWithRouting($params);
        if (empty($res['ok'])) {
            return $res + ['agent' => $plan['agent']];
        }

        $citationAudit = self::auditCitationsAgainstSources($res['response']->text, $ragHits);
        return $res + [
            'agent'          => $plan['agent'],
            'citation_audit' => $citationAudit,
        ];
    }
}
