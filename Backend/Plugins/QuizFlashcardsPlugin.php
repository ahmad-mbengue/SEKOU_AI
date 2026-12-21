<?php
// Plugin 4 : Quiz & Flashcards Interactifs (rendu QCM noté + cartes retournables dans le chat)
require_once __DIR__ . '/PluginInterface.php';

final class QuizFlashcardsPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'quiz_flashcards';
    }

    public function getMeta(): array {
        return [
            'id'              => 'quiz_flashcards',
            'name'            => 'Quiz & Flashcards Interactifs',
            'tagline'         => 'QCM cliquables notés et cartes de révision recto-verso',
            'description'     => 'Transforme n’importe quel cours, PDF ou sujet d’examen en vrai QCM interactif avec score en direct, explications détaillées et mode Flashcards recto-verso.',
            'category'        => 'Révisions ESP',
            'default_enabled' => true,
            'sample_prompt'   => 'Crée-moi un quiz interactif de 5 questions sur les pointeurs et l’allocation dynamique en C.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        return preg_match('/\b(?:quiz|qcm|flashcards?|cartes?\s+de\s+r[eé]vision|teste(?:-moi|\s+mes\s+connaissances)|auto[- ]?[eé]valuation|questionnaire\s+interactif)\b/iu', $message) === 1;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"quiz_flashcards\">\n"
            . "PLUGIN ACTIF : Quiz & Flashcards Interactifs.\n"
            . "Pour cette demande de quiz / QCM / flashcards, inclus OBLIGATOIREMENT un bloc JSON interactif valide entre les balises suivantes :\n"
            . "[[SEKOU_QUIZ]]\n"
            . "{\"title\":\"Titre du quiz\",\"mode\":\"quiz\",\"questions\":[{\"question\":\"Question précise ?\",\"options\":[\"Option A\",\"Option B\",\"Option C\",\"Option D\"],\"answer\":0,\"explanation\":\"Explication pédagogique courte et exacte.\"}]}\n"
            . "[[/SEKOU_QUIZ]]\n"
            . "Règles strictes :\n"
            . "- Entre 4 et 8 questions pertinentes (sauf si l'étudiant précise un autre nombre).\n"
            . "- `answer` est l'index 0-based (0, 1, 2 ou 3) de la bonne réponse dans `options`.\n"
            . "- JSON strictement valide (sans commentaires ni virgule finale). Si l'étudiant demande des flashcards, mets `\"mode\":\"flashcards\"`.\n"
            . "- Ajoute une courte phrase d'introduction avant le bloc ; ne répète pas les questions en texte brut après le bloc.\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Quiz & Flashcards',
            'summary'       => 'QCM / Flashcards interactifs',
            'context_block' => $block,
        ];
    }
}
