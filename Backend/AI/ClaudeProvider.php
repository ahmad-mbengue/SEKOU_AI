<?php
// Adaptateur Anthropic Claude — STRICTEMENT DÉSACTIVÉ au lancement (Lot 5)
// Aucun appel réseau externe ne peut être déclenché tant qu'il n'est pas explicitement activé et validé.
require_once __DIR__ . '/AiContracts.php';

final class ClaudeProvider implements AiProviderInterface {
    private array $config;

    public function __construct(array $config) {
        $this->config = $config;
    }

    public function getProviderCode(): string {
        return 'claude';
    }

    public function isEnabled(): bool {
        // Double verrou : désactivé par défaut, exige activation explicite + clé configurée
        $explicitlyEnabled = (bool) ($this->config['providers']['claude']['enabled'] ?? false);
        $hasKey = trim((string) ($this->config['providers']['claude']['api_key'] ?? '')) !== '';
        return $explicitlyEnabled && $hasKey;
    }

    public function getCapabilities(): array {
        return [
            'chat'       => true,
            'multimodal' => true,
            'embeddings' => false,
            'search'     => false,
        ];
    }

    public function generate(AiRequest $request): AiResponse {
        if (!$this->isEnabled()) {
            throw new ProviderDisabledException('ClaudeProvider est désactivé : aucun appel externe autorisé.');
        }
        // Même si activé manuellement en config, aucune exécution non validée n'est effectuée sans activation complète dédiée
        throw new ProviderDisabledException('ClaudeProvider nécessite une validation explicite avant mise en service.');
    }

    public function embed(array $texts, string $taskType, string $modelKey, int $dims): AiResponse {
        throw new ProviderDisabledException('ClaudeProvider ne prend pas en charge les embeddings et reste désactivé.');
    }
}
