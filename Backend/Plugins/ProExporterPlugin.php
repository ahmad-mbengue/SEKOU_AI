<?php
// Plugin 5 : Convertisseur & Export Pro (PDF, Word .docx, Excel .xlsx, CSV, Draw.io)
require_once __DIR__ . '/PluginInterface.php';

final class ProExporterPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'pro_exporter';
    }

    public function getMeta(): array {
        return [
            'id'              => 'pro_exporter',
            'name'            => 'Convertisseur & Export Pro',
            'tagline'         => 'Génère et convertit vers PDF, Word (.docx), Excel (.xlsx) et CSV',
            'description'     => 'Active la génération directe de documents téléchargeables structurés (fiches PDF, rapports Word, tableaux Excel/CSV, conversion d’images en PDF).',
            'category'        => 'Productivité',
            'default_enabled' => true,
            'sample_prompt'   => 'Génère un fichier Excel (.xlsx) récapitulant un planning de révisions sur 5 jours pour les examens de Génie Informatique.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        return preg_match('/\b(?:export(?:e|er)?|converti(?:s|r)?|t[eé]l[eé]chargeable|g[eé]n[eè]re[\s\S]{0,25}(?:pdf|word|docx|excel|xlsx|csv)|en\s+(?:pdf|word|docx|excel|xlsx|csv))\b/iu', $message) === 1;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"pro_exporter\">\n"
            . "PLUGIN ACTIF : Convertisseur & Export Pro. Privilégie la livraison d'un vrai fichier téléchargeable complet via [[SEKOU_FILE:nom.ext]]...[[/SEKOU_FILE]] (ou [[SEKOU_EXPORT_IMAGES:nom.pdf]] pour des images jointes), avec une mise en forme soignée (titres, tableaux Markdown, listes).\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Export Pro',
            'summary'       => 'Export multi-formats',
            'context_block' => $block,
        ];
    }
}
