<?php
// Contrat commun des plugins natifs Sekou AI

interface SekouPluginInterface {
    public function getId(): string;

    /**
     * Métadonnées publiques du catalogue :
     * id, name, tagline, description, category, default_enabled, sample_prompt
     */
    public function getMeta(): array;

    public function shouldTrigger(string $message, array $context = []): bool;

    /**
     * Exécute le plugin et retourne :
     * ['plugin_id' => string, 'plugin_name' => string, 'summary' => string, 'context_block' => string]
     * ou null si rien à injecter.
     */
    public function execute(string $message, array $context = []): ?array;
}
