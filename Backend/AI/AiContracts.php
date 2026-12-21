<?php
// Contrats centraux de l'AI Gateway (Lot 3 & Lot 5)

final class ProviderDisabledException extends RuntimeException {}

final class AiRequest {
    public function __construct(
        public readonly string $operationType,       // chat | summary | embedding | image_prompt | extract | job
        public readonly string $modelKey,
        public readonly array $payload,
        public readonly int $timeoutSeconds = 45,
        public readonly ?int $maxOutputTokens = null,
        public readonly bool $allowSearch = false,
        public readonly array $metadata = []
    ) {}
}

final class AiError {
    public function __construct(
        public readonly string $code,                // rate_limit_429 | server_error_5xx | timeout_uncertain | auth_error | client_error_4xx | network_error | provider_disabled
        public readonly int $httpStatus,
        public readonly string $message,
        public readonly bool $isProviderFault,
        public readonly bool $isRetryable,
        public readonly bool $isUncertainBilling = false
    ) {}
}

final class AiResponse {
    public function __construct(
        public readonly bool $ok,
        public readonly string $providerCode,
        public readonly string $modelKey,
        public readonly int $httpStatus,
        public readonly string $text = '',
        public readonly array $rawDecoded = [],
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $reasoningTokens = null,
        public readonly string $usageSource = 'unavailable', // provider_metadata | unavailable
        public readonly int $latencyMs = 0,
        public readonly int $attempts = 1,
        public readonly ?AiError $error = null,
        public readonly array $vectors = []
    ) {}
}

interface AiProviderInterface {
    public function getProviderCode(): string;
    public function isEnabled(): bool;
    public function getCapabilities(): array;
    public function generate(AiRequest $request): AiResponse;
    public function embed(array $texts, string $taskType, string $modelKey, int $dims): AiResponse;
}
