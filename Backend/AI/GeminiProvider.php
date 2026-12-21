<?php
// Adaptateur Google Gemini — seul fournisseur actif au lancement (Lot 3)
require_once __DIR__ . '/AiContracts.php';

final class GeminiProvider implements AiProviderInterface {
    private array $config;
    private $transport; // Callable optionnel injectable pour les tests unitaires sans réseau

    public function __construct(array $config, ?callable $transport = null) {
        $this->config = $config;
        $this->transport = $transport;
    }

    public function getProviderCode(): string {
        return 'gemini';
    }

    public function isEnabled(): bool {
        $enabled = $this->config['providers']['gemini']['enabled'] ?? true;
        return (bool) $enabled && trim((string) ($this->config['api_key'] ?? '')) !== '';
    }

    public function getCapabilities(): array {
        return [
            'chat'       => true,
            'multimodal' => true,
            'embeddings' => true,
            'search'     => (bool) ($this->config['use_search'] ?? false),
        ];
    }

    private function postJson(string $url, array $body, int $timeoutSeconds): array {
        $apiKey = trim((string) ($this->config['api_key'] ?? ''));
        if ($this->transport !== null) {
            return ($this->transport)($url, $body, $timeoutSeconds, $apiKey);
        }
        // Libère la connexion PostgreSQL avant tout appel HTTP long (Lot 4)
        if (function_exists('db_release')) {
            db_release();
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeoutSeconds,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'content-type: application/json',
                'x-goog-api-key: ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        $res   = curl_exec($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err   = curl_error($ch);
        curl_close($ch);
        return [$code, $res, $err, $errno];
    }

    public static function classifyError(int $httpCode, int $curlErrno, string $curlErr, string $apiMsg = ''): AiError {
        if ($httpCode === 0) {
            $isTimeout = ($curlErrno === CURLE_OPERATION_TIMEDOUT || stripos($curlErr, 'timed out') !== false);
            return new AiError(
                code: $isTimeout ? 'timeout_uncertain' : 'network_error',
                httpStatus: 0,
                message: $curlErr ?: 'Connexion au fournisseur impossible.',
                isProviderFault: true,
                isRetryable: !$isTimeout, // Évite double facturation aveugle sur timeout incertain
                isUncertainBilling: $isTimeout
            );
        }
        if ($httpCode === 429) {
            return new AiError('rate_limit_429', 429, $apiMsg ?: 'Limite de requêtes Gemini atteinte.', true, true, false);
        }
        if ($httpCode >= 500 && $httpCode <= 599) {
            return new AiError('server_error_5xx', $httpCode, $apiMsg ?: "Erreur serveur Gemini ($httpCode).", true, true, false);
        }
        if ($httpCode === 401 || $httpCode === 403) {
            return new AiError('auth_error', $httpCode, $apiMsg ?: 'Erreur d’authentification fournisseur.', true, false, false);
        }
        return new AiError('client_error_4xx', $httpCode, $apiMsg ?: "Requête invalide ($httpCode).", false, false, false);
    }

    public function generate(AiRequest $request): AiResponse {
        if (!$this->isEnabled()) {
            throw new ProviderDisabledException('Le fournisseur Gemini est désactivé ou sans clé API.');
        }

        $t0 = microtime(true);
        $payload = $request->payload;
        if ($request->maxOutputTokens !== null && $request->maxOutputTokens > 0) {
            $payload['generationConfig'] = ($payload['generationConfig'] ?? []) + [
                'maxOutputTokens' => $request->maxOutputTokens,
            ];
        }

        $useSearch = $request->allowSearch && (bool) ($this->config['use_search'] ?? false);
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($request->modelKey) . ':generateContent';
        $maxAttempts = 2;
        $lastErr = null;
        $httpCode = 0;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $body = $useSearch ? $payload + ['tools' => [['google_search' => new stdClass()]]] : $payload;
            [$httpCode, $raw, $curlErr, $curlErrno] = $this->postJson($url, $body, $request->timeoutSeconds);

            if ($useSearch && in_array($httpCode, [400, 403, 429], true)) {
                [$httpCode, $raw, $curlErr, $curlErrno] = $this->postJson($url, $payload, $request->timeoutSeconds);
            }

            $decoded = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            if ($httpCode === 200) {
                $text = '';
                foreach ($decoded['candidates'][0]['content']['parts'] ?? [] as $part) {
                    $text .= (string) ($part['text'] ?? '');
                }
                $usage = $decoded['usageMetadata'] ?? null;
                $hasUsage = is_array($usage) && (isset($usage['promptTokenCount']) || isset($usage['candidatesTokenCount']));
                $inTok  = $hasUsage ? (int) ($usage['promptTokenCount'] ?? 0) : null;
                $outTok = $hasUsage ? (int) ($usage['candidatesTokenCount'] ?? 0) : null;
                $reasTok = (is_array($usage) && isset($usage['thoughtsTokenCount']))
                    ? (int) $usage['thoughtsTokenCount']
                    : null;

                return new AiResponse(
                    ok: true,
                    providerCode: 'gemini',
                    modelKey: $request->modelKey,
                    httpStatus: 200,
                    text: $text,
                    rawDecoded: $decoded,
                    inputTokens: $inTok,
                    outputTokens: $outTok,
                    reasoningTokens: $reasTok,
                    usageSource: $hasUsage ? 'provider_metadata' : 'unavailable',
                    latencyMs: (int) round((microtime(true) - $t0) * 1000),
                    attempts: $attempt
                );
            }

            $apiMsg = (string) ($decoded['error']['message'] ?? '');
            $lastErr = self::classifyError($httpCode, (int) $curlErrno, (string) $curlErr, $apiMsg);

            if (!$lastErr->isRetryable || $attempt >= $maxAttempts) {
                return new AiResponse(
                    ok: false,
                    providerCode: 'gemini',
                    modelKey: $request->modelKey,
                    httpStatus: $httpCode,
                    rawDecoded: $decoded,
                    usageSource: 'unavailable',
                    latencyMs: (int) round((microtime(true) - $t0) * 1000),
                    attempts: $attempt,
                    error: $lastErr
                );
            }
            usleep(1200000); // backoff borné 1.2s sur erreur transitoire
        }

        return new AiResponse(
            ok: false,
            providerCode: 'gemini',
            modelKey: $request->modelKey,
            httpStatus: $httpCode,
            latencyMs: (int) round((microtime(true) - $t0) * 1000),
            attempts: $maxAttempts,
            error: $lastErr ?? new AiError('network_error', 0, 'Échec fournisseur Gemini.', true, false)
        );
    }

    public function embed(array $texts, string $taskType, string $modelKey, int $dims): AiResponse {
        if (!$this->isEnabled()) {
            throw new ProviderDisabledException('Le fournisseur Gemini est désactivé ou sans clé API.');
        }
        if (empty($texts)) {
            return new AiResponse(true, 'gemini', $modelKey, 200, vectors: []);
        }

        $t0 = microtime(true);
        $dims = max(128, min(3072, $dims));
        $allVectors = [];
        $totalInputChars = 0;
        foreach ($texts as $t) {
            $totalInputChars += mb_strlen((string) $t);
        }

        if (count($texts) === 1) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($modelKey) . ":embedContent";
            [$code, $raw, $curlErr, $curlErrno] = $this->postJson($url, [
                'content'              => ['parts' => [['text' => (string) $texts[0]]]],
                'taskType'             => $taskType,
                'outputDimensionality' => $dims,
            ], 35);
            $decoded = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            if ($code === 200 && !empty($decoded['embedding']['values'])) {
                $vec = function_exists('rag_normalize_vector')
                    ? rag_normalize_vector($decoded['embedding']['values'])
                    : $decoded['embedding']['values'];
                return new AiResponse(
                    ok: true,
                    providerCode: 'gemini',
                    modelKey: $modelKey,
                    httpStatus: 200,
                    rawDecoded: $decoded,
                    inputTokens: null, // L'API embedContent ne retourne pas usageMetadata
                    outputTokens: 0,
                    usageSource: 'unavailable',
                    latencyMs: (int) round((microtime(true) - $t0) * 1000),
                    attempts: 1,
                    vectors: [$vec]
                );
            }
            $err = self::classifyError($code, (int) $curlErrno, (string) $curlErr, (string) ($decoded['error']['message'] ?? ''));
            return new AiResponse(false, 'gemini', $modelKey, $code, latencyMs: (int) round((microtime(true) - $t0) * 1000), error: $err);
        }

        $batches = array_chunk($texts, 15);
        foreach ($batches as $bIdx => $batch) {
            if ($bIdx > 0) {
                usleep(200000);
            }
            $requests = [];
            foreach ($batch as $txt) {
                $requests[] = [
                    'model'                => "models/{$modelKey}",
                    'content'              => ['parts' => [['text' => (string) $txt]]],
                    'taskType'             => $taskType,
                    'outputDimensionality' => $dims,
                ];
            }
            $url = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($modelKey) . ":batchEmbedContents";
            [$code, $raw, $curlErr, $curlErrno] = $this->postJson($url, ['requests' => $requests], 35);
            $decoded = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $embs = $decoded['embeddings'] ?? [];
            if ($code !== 200 || count($embs) !== count($batch)) {
                $err = self::classifyError($code, (int) $curlErrno, (string) $curlErr, (string) ($decoded['error']['message'] ?? ''));
                return new AiResponse(false, 'gemini', $modelKey, $code, latencyMs: (int) round((microtime(true) - $t0) * 1000), error: $err);
            }
            foreach ($embs as $e) {
                $vals = $e['values'] ?? [];
                $allVectors[] = function_exists('rag_normalize_vector') ? rag_normalize_vector($vals) : $vals;
            }
        }

        return new AiResponse(
            ok: true,
            providerCode: 'gemini',
            modelKey: $modelKey,
            httpStatus: 200,
            inputTokens: null,
            outputTokens: 0,
            usageSource: 'unavailable',
            latencyMs: (int) round((microtime(true) - $t0) * 1000),
            attempts: 1,
            vectors: $allVectors
        );
    }
}
