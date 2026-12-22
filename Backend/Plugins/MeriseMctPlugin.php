<?php
// Plugin 9 : MERISE MCT — Modèle Conceptuel des Traitements (formalisme exact ESP Dakar / Pr. Samba DIAW)
require_once __DIR__ . '/PluginInterface.php';

final class MeriseMctPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'merise_mct';
    }

    public function getMeta(): array {
        return [
            'id'              => 'merise_mct',
            'name'            => 'MERISE · MCT (Traitements)',
            'tagline'         => 'Modèle Conceptuel des Traitements fidèle au cours ESP (ovales ext/int, synchro ▼, OP, règles d’émission)',
            'description'     => 'Dessine des MCT MERISE conformes au cours de Modélisation des Systèmes Informatiques (ESP Dakar) : événements externes (ovales pointillés ext i), événements internes/résultats (ovales pleins int j), triangles de synchronisation inversés ▼ avec condition booléenne et condition d’émission, blocs Opération en 3 compartiments (Nom, Actions, Règles d’émission) et flèches de bouclage.',
            'category'        => 'Modélisation ESP',
            'default_enabled' => true,
            'sample_prompt'   => 'Construis le MCT complet pour la gestion des pré-inscriptions universitaires (dépôt dossier, mise en attente 15 jours, complément, validation, rejet et suppression).',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        $mctRegex = '/\b(?:mct|mod[eè]le\s+conceptuel\s+des?\s+traitements?|r[eè]gle(?:s)?\s+d\'?[eé]mission|synchronisation\s+(?:mct|merise)|[eé]v[eé]nement(?:s)?\s+(?:externe|interne)s?\s+d[eé]clencheur|sekou_mct)\b/iu';
        if (preg_match($mctRegex, $message) === 1) {
            return true;
        }

        // Suivi conversationnel ou document joint contenant MCT
        if (preg_match('/\b(?:mct|sch[eé]ma|diagramme|op[eé]ration|synchronisation|refais|recommence|corrige|dessine|affiche|ajoute|compl[eè]te)\b/iu', $message) === 1) {
            $ctxParts = [];
            if (!empty($context['active_topic']) && is_string($context['active_topic'])) {
                $ctxParts[] = $context['active_topic'];
            }
            if (!empty($context['rag_query']) && is_string($context['rag_query'])) {
                $ctxParts[] = $context['rag_query'];
            }
            if (!empty($context['document_text']) && is_string($context['document_text'])) {
                $ctxParts[] = mb_substr($context['document_text'], 0, 2500);
            }
            if (!empty($context['history']) && is_array($context['history'])) {
                foreach (array_slice($context['history'], -4) as $h) {
                    if (is_array($h) && !empty($h['content'])) {
                        $ctxParts[] = mb_substr((string) $h['content'], 0, 500);
                    }
                }
            }
            $ctxBlob = implode("\n", $ctxParts);
            if ($ctxBlob !== '' && preg_match($mctRegex, $ctxBlob) === 1) {
                return true;
            }
        }

        return false;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"merise_mct\">\n"
            . "PLUGIN ACTIF : MERISE — Modèle Conceptuel des Traitements (MCT) — Moteur graphique SVG natif fidèle au cours ESP Dakar (Pr. Samba DIAW).\n"
            . "NE DIS JAMAIS que tu ne peux pas dessiner un MCT et N'UTILISE PAS Mermaid ni de l'ASCII à la place !\n"
            . "Génère OBLIGATOIREMENT un bloc JSON valide entre [[SEKOU_MCT]] et [[/SEKOU_MCT]] respectant les 5 concepts officiels du MCT :\n"
            . "1. Événements externes déclencheurs (`type: \"external\"`, code `ext 1`, `ext 2`…) → dessinés en ovales POINTILLÉS (tout flux entrant dans l'organisation).\n"
            . "2. Événements internes / résultats (`type: \"internal\"`, code `int 1`, `int 2`…) → dessinés en ovales à trait PLEIN (résultats d'une opération / flux sortants).\n"
            . "3. Synchronisation (`sync`) → dessinée en TRIANGLE INVERSÉ ▼ avec la condition booléenne en rouge (ex. `ext 1`, `ext 2 et int 2`, `ext 3 et int 2`).\n"
            . "4. Condition d'émission / précision de synchronisation (`sync_condition`, optionnel) → affichée en rouge à côté du triangle (ex. `ext2.NumDossier = int2.NumDossier` ou `ext3 = int2.JJ/MM/AAAA + 15 à 00h`).\n"
            . "5. Opération (`OP1`, `OP2`…) → rectangle en 3 compartiments : en-tête `OP1: Nom`, corps `actions` numérotées, pied `rules` (cases séparées de règles d'émission comme `Complet` / `NON Complet`, ou `Toujours`, chacune reliée par flèche à son/ses événement(s) résultat(s) — y compris les boucles vers un événement déjà existant).\n\n"
            . "Format JSON exact à respecter :\n"
            . "[[SEKOU_MCT]]\n"
            . "{\n"
            . "  \"title\": \"MCT — Gestion des Pré-inscriptions\",\n"
            . "  \"events\": [\n"
            . "    {\"id\":\"ext1\",\"code\":\"ext 1\",\"label\":\"Dépôt de Dossier\",\"type\":\"external\"},\n"
            . "    {\"id\":\"ext2\",\"code\":\"ext 2\",\"label\":\"Complément du dossier\",\"type\":\"external\"},\n"
            . "    {\"id\":\"ext3\",\"code\":\"ext 3\",\"label\":\"Date du jour\",\"type\":\"external\"},\n"
            . "    {\"id\":\"int1\",\"code\":\"int 1\",\"label\":\"Pré-inscription validée\",\"type\":\"internal\"},\n"
            . "    {\"id\":\"int2\",\"code\":\"int 2\",\"label\":\"Dossier mis en attente\",\"type\":\"internal\"},\n"
            . "    {\"id\":\"int3\",\"code\":\"int 3\",\"label\":\"Dossier rejeté\",\"type\":\"internal\"},\n"
            . "    {\"id\":\"int4\",\"code\":\"int 4\",\"label\":\"Dossier supprimé\",\"type\":\"internal\"}\n"
            . "  ],\n"
            . "  \"operations\": [\n"
            . "    {\n"
            . "      \"id\":\"OP1\",\n"
            . "      \"name\":\"Traitement du Dossier\",\n"
            . "      \"inputs\":[\"ext1\"],\n"
            . "      \"sync\":\"ext 1\",\n"
            . "      \"sync_condition\":\"\",\n"
            . "      \"actions\":[\"Vérification complétude des pièces\",\"Avis\"],\n"
            . "      \"rules\":[\n"
            . "        {\"label\":\"Complet\",\"outputs\":[\"int1\"]},\n"
            . "        {\"label\":\"NON Complet\",\"outputs\":[\"int2\"]}\n"
            . "      ]\n"
            . "    },\n"
            . "    {\n"
            . "      \"id\":\"OP2\",\n"
            . "      \"name\":\"Re-Traitement du Dossier\",\n"
            . "      \"inputs\":[\"ext2\",\"int2\"],\n"
            . "      \"sync\":\"ext 2 et int 2\",\n"
            . "      \"sync_condition\":\"ext2.NumDossier = int2.NumDossier\",\n"
            . "      \"actions\":[\"Vérification des pièces\",\"Avis\"],\n"
            . "      \"rules\":[\n"
            . "        {\"label\":\"Complet\",\"outputs\":[\"int1\"]},\n"
            . "        {\"label\":\"NON Complet\",\"outputs\":[\"int2\"]}\n"
            . "      ]\n"
            . "    }\n"
            . "  ]\n"
            . "}\n"
            . "[[/SEKOU_MCT]]\n"
            . "Si l'étudiant demande aussi le MOT (Modèle Organisationnel des Traitements), complète ta réponse par le tableau officiel du cours à 5 colonnes : `Opération | Acteur interne (Qui ?) | Temps (Quand ?) | Lieu / Poste de travail (Où ?) | Nature (Comment ?)`. Accompagne toujours le MCT d'une explication pédagogique concise des règles de gestion.\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'MERISE · MCT',
            'summary'       => 'Modèle Conceptuel des Traitements (ESP)',
            'context_block' => $block,
        ];
    }
}
