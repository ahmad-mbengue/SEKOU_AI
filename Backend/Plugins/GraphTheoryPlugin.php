<?php
// Plugin 8 : Théorie des Graphes & Recherche Opérationnelle (Graphes orientés/non orientés, pondérés, Dijkstra, PERT, Nim, Automates)
require_once __DIR__ . '/PluginInterface.php';

final class GraphTheoryPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'graph_theory';
    }

    public function getMeta(): array {
        return [
            'id'              => 'graph_theory',
            'name'            => 'Théorie des Graphes & RO',
            'tagline'         => 'Graphes orientés/non orientés, pondérés, Dijkstra, PERT/MPM, Nim, coloriage, automates',
            'description'     => 'Trace des graphes mathématiques natifs propres (sommets circulaires/pilules, arêtes pondérées, arcs bidirectionnels courbés, boucles réflexives, mise en évidence de plus court chemin / positions gagnantes-perdantes / chemin critique / coloriage, layouts Niveaux, Circulaire et Biparti).',
            'category'        => 'Maths & Algo ESP',
            'default_enabled' => true,
            'sample_prompt'   => 'Dessine le graphe pondéré orienté pour Dijkstra avec 6 sommets (A à F), mets en évidence le plus court chemin de A à F et affiche les distances finales sur chaque sommet.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        $gtRegex = '/\b(?:th[eé]orie\s+des\s+graphes|graphe(?:s)?\s+(?:orient[eé]s?|non[- ]orient[eé]s?|pond[eé]r[eé]s?|valu[eé]s?|bipartis?|planaires?|complets?|connexes?|eul[eé]riens?|hamiltoniens?|cycliques?|acycliques?|de\s+jeu|d\'?[eé]tats?|de\s+flot|de\s+d[eé]pendances?|pert|mpm)|jeu\s+de\s+nim|positions?\s+(?:gagnantes?|perdantes?)|noyau\s+d\'?un\s+graphe|grundy|dijkstra|bellman[- ]?ford|floyd[- ]?warshall|kruskal|prim|ford[- ]?fulkerson|flot\s+max(?:imum)?|coupe\s+min(?:imale)?|arbre\s+couvrant|plus\s+court\s+chemin|chemin\s+critique|m[eé]thode\s+(?:pert|mpm)|coloriage\s+(?:de\s+)?graphe|nombre\s+chromatique|matrice\s+d\'?adjacence|liste\s+d\'?adjacence|parcours\s+(?:bfs|dfs|en\s+largeur|en\s+profondeur)|tri\s+topologique|automate\s+(?:fini|d[eé]terministe|non[- ]d[eé]terministe|afd|afn)|cha[iî]ne\s+de\s+markov|arbre\s+(?:binaire|avl|rouge[- ]noir)|sommets?\s+et\s+(?:ar[eê]tes?|arcs?)|sekou_theory_graph)\b/iu';
        if (preg_match($gtRegex, $message) === 1) {
            return true;
        }

        // Suivi conversationnel ou document joint de Théorie des Graphes / RO
        if (preg_match('/\b(?:graphe|sommet|ar[eê]te|arc|chemin|arbre|automate|refais|recommence|corrige|dessine|trace|affiche|colore|ajoute)\b/iu', $message) === 1) {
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
            if ($ctxBlob !== '' && preg_match($gtRegex, $ctxBlob) === 1) {
                return true;
            }
        }

        return false;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"graph_theory\">\n"
            . "PLUGIN ACTIF : Théorie des Graphes & Recherche Opérationnelle (moteur graphique vectoriel natif dédié — NE PAS utiliser Mermaid ni [[SEKOU_CHART]]).\n"
            . "Génère OBLIGATOIREMENT un bloc JSON valide entre [[SEKOU_THEORY_GRAPH]] et [[/SEKOU_THEORY_GRAPH]] :\n"
            . "[[SEKOU_THEORY_GRAPH]]\n"
            . "{\n"
            . "  \"title\": \"Graphe du jeu de Nim (3, 3) — Positions gagnantes et perdantes\",\n"
            . "  \"directed\": true,\n"
            . "  \"layout\": \"dag\",\n"
            . "  \"nodes\": [\n"
            . "    {\"id\":\"S\",\"label\":\"(3, 3)\",\"role\":\"start\",\"sublabel\":\"Début\"},\n"
            . "    {\"id\":\"N1\",\"label\":\"(3, 2)\",\"role\":\"winning\"},\n"
            . "    {\"id\":\"N4\",\"label\":\"(2, 2)\",\"role\":\"losing\",\"sublabel\":\"Noyau\"},\n"
            . "    {\"id\":\"P1\",\"label\":\"(1, 0)\",\"role\":\"winning\"},\n"
            . "    {\"id\":\"P0\",\"label\":\"(0, 0)\",\"role\":\"losing\",\"double\":true,\"sublabel\":\"Perdant\"}\n"
            . "  ],\n"
            . "  \"edges\": [\n"
            . "    {\"from\":\"S\",\"to\":\"N1\",\"label\":\"-1\"},\n"
            . "    {\"from\":\"N1\",\"to\":\"N4\",\"label\":\"-1\",\"highlight\":true},\n"
            . "    {\"from\":\"N4\",\"to\":\"P1\",\"label\":\"-1\"},\n"
            . "    {\"from\":\"P1\",\"to\":\"P0\",\"label\":\"-1\",\"highlight\":true}\n"
            . "  ],\n"
            . "  \"legend\": [\n"
            . "    {\"label\":\"Position gagnante\",\"color\":\"#16a34a\"},\n"
            . "    {\"label\":\"Position perdante (noyau)\",\"color\":\"#dc2626\"}\n"
            . "  ]\n"
            . "}\n"
            . "[[/SEKOU_THEORY_GRAPH]]\n"
            . "Options supportées :\n"
            . "- `directed` : `true` (graphe orienté avec flèches) ou `false` (graphe non orienté sans flèches).\n"
            . "- `layout` : `\"dag\"` (niveaux topologiques : idéal pour arbres, jeux de Nim, PERT/MPM, flots, DAG), `\"circular\"` (cercle régulier : idéal pour Dijkstra, Kruskal/Prim, graphes complets, coloriage, Markov), `\"bipartite\"` (2 colonnes gauche/droite avec `group: \"A\"` et `group: \"B\"`).\n"
            . "- Sommets (`nodes`) : `id`, `label` (peut contenir parenthèses, indices, tuples `(3, 2)` sans aucun souci !), `role` (`start`, `end`, `winning`, `losing`, `highlight`, `neutral`), ou `color` (hexadécimal pour coloriage de graphe), `sublabel` (badge externe : ex. `d = 7`, `t=2 | T=4`, `Noyau`), `double`: `true` (double cercle pour état final/acceptant d'automate), `group` (`A`/`B` pour biparti).\n"
            . "- Arêtes / Arcs (`edges`) : `from`, `to`, `weight` ou `label` (ex. `\"5\"`, `\"3/8\"`, `\"Prendre 1\"`), `highlight`: `true` (met en valeur un plus court chemin / arbre couvrant / chemin critique), `dashed`: `true` (arête écartée ou fictive PERT), `color` optionnel. Les arcs bidirectionnels (`A→B` et `B→A`) et boucles réflexives (`A→A`) sont courbés automatiquement !\n"
            . "- N'utilise JAMAIS Mermaid (`flowchart TD`) pour un graphe de théorie des graphes : utilise toujours `[[SEKOU_THEORY_GRAPH]]` et accompagne-le d'explications mathématiques rigoureuses en KaTeX.\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Théorie des Graphes',
            'summary'       => 'Graphe mathématique natif',
            'context_block' => $block,
        ];
    }
}
