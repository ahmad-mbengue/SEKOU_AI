<?php
// Adaptateur OpenAI — STRICTEMENT DÉSACTIVÉ au lancement (Lot 5)
// Aucun appel réseau externe ne peut être déclenché tant qu'il n'est pas explicitement activé et validé.
require_once __DIR__ . '/AiContracts.php';

final class OpenAIProvider implements AiProviderInterface {
    private array $config;

    public function __construct(array $config) {
        $this->config = $config;
    }

    public function getProviderCode(): string {
        return 'openai';
    }

    public function isEnabled(): bool {
        $explicitlyEnabled = (bool) ($this->config['providers']['openai']['enabled'] ?? false);
        $hasKey = trim((string) ($this->config['providers']['openai']['api_key'] ?? '')) !== '';
        return $explicitlyEnabled && $hasKey;
    }

    public function getCapabilities(): array {
        return [
            'chat'       => true,
            'multimodal' => true,
            'embeddings' => true,
            'search'     => false,
        ];
    }

    public function generate(AiRequest $request): AiResponse {
        if (!$this->isEnabled()) {
            throw new ProviderDisabledException('OpenAIProvider est désactivé : aucun appel externe autorisé.');
        }
        throw new ProviderDisabledException('OpenAIProvider nécessite une validation explicite avant mise en service.');
    }

    public function embed(array $texts, string $taskType, string $modelKey, int $dims): AiResponse {
        throw new ProviderDisabledException('OpenAIProvider est désactivé : aucun appel externe autorisé.');
    }
}
