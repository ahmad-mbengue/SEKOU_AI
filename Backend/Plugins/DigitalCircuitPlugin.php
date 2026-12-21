<?php
// Plugin 6 : Schémas d'Électronique Numérique (Bascules D/JK/T/SR-RS, Portes logiques, Horloge, DCD_HEX)
require_once __DIR__ . '/PluginInterface.php';

final class DigitalCircuitPlugin implements SekouPluginInterface {
    public function getId(): string {
        return 'digital_circuit';
    }

    public function getMeta(): array {
        return [
            'id'              => 'digital_circuit',
            'name'            => 'Électronique Numérique & Logique',
            'tagline'         => 'Schémas style Multisim : bascules D/JK/T/SR, portes logiques, horloge, DCD_HEX',
            'description'     => 'Dessine des branchements numériques propres avec les vrais symboles Multisim/IEEE (D_FF, JK_FF, T_FF, SR_FF/RS, AND, NAND, OR, NOR, XOR, XNOR, NOT, CLOCK, sondes et afficheur 7 segments DCD_HEX).',
            'category'        => 'Électronique ESP',
            'default_enabled' => true,
            'sample_prompt'   => 'Fais-moi le schéma de branchement d’un compteur binaire synchrone modulo 8 avec des bascules JK, une horloge, une porte AND et des sondes de sortie.',
        ];
    }

    public function shouldTrigger(string $message, array $context = []): bool {
        $digitalRegex = '/\b(?:bascule(?:s)?|flip[- ]?flop|d_ff|jk_ff|t_ff|sr_ff|rs_ff|registre\s+[àa]\s+d[eé]calage|compteur(?:\s+(?:binaire|synchrone|asynchrone|johnson|en\s+anneau|modulo|d[eé]cimal|bcd))?|d[eé]compteur|porte(?:s)?\s+(?:logique(?:s)?|and|nand|or|nor|xor|xnor|not|et|ou|non)|branchement(?:s)?|logigramme|circuit\s+(?:logique|num[eé]rique|s[eé]quentiel|combinatoire)|dcd_hex|7\s*segments?|additionneur|multiplexeur|d[eé]codeur|multisim|sekou_circuit)\b/iu';
        if (preg_match($digitalRegex, $message) === 1) {
            return true;
        }

        // Suivi conversationnel ("Refais le schema", "Corrige le schéma", "Dessine le montage", etc.)
        if (preg_match('/\b(?:sch[eé]ma|branchement|circuit|logigramme|montage|diagramme|refais|recommence|corrige|affiche|dessine|am[eé]liore)\b/iu', $message) === 1) {
            $ctxParts = [];
            if (!empty($context['active_topic']) && is_string($context['active_topic'])) {
                $ctxParts[] = $context['active_topic'];
            }
            if (!empty($context['rag_query']) && is_string($context['rag_query'])) {
                $ctxParts[] = $context['rag_query'];
            }
            if (!empty($context['history']) && is_array($context['history'])) {
                foreach (array_slice($context['history'], -4) as $h) {
                    if (is_array($h) && !empty($h['content'])) {
                        $ctxParts[] = mb_substr((string) $h['content'], 0, 500);
                    }
                }
            }
            $ctxBlob = implode("\n", $ctxParts);
            if ($ctxBlob !== '' && preg_match($digitalRegex, $ctxBlob) === 1) {
                return true;
            }
        }

        return false;
    }

    public function execute(string $message, array $context = []): ?array {
        $block = "<plugin_context plugin=\"digital_circuit\">\n"
            . "PLUGIN ACTIF : Schémas d'Électronique Numérique (moteur graphique natif style Multisim).\n"
            . "Lorsque l'étudiant demande un branchement, un logigramme, un compteur, un registre ou un circuit avec bascules/portes logiques, génère OBLIGATOIREMENT un bloc JSON valide entre [[SEKOU_CIRCUIT]] et [[/SEKOU_CIRCUIT]] :\n"
            . "[[SEKOU_CIRCUIT]]\n"
            . "{\n"
            . "  \"title\": \"Titre du montage\",\n"
            . "  \"components\": [\n"
            . "    {\"id\":\"U6\",\"type\":\"CLOCK\",\"label\":\"1 Hz\",\"x\":1,\"y\":3},\n"
            . "    {\"id\":\"U1\",\"type\":\"D_FF\",\"x\":2,\"y\":2},\n"
            . "    {\"id\":\"X1\",\"type\":\"PROBE\",\"label\":\"Q0\",\"active\":true,\"x\":2,\"y\":1}\n"
            . "  ],\n"
            . "  \"wires\": [\n"
            . "    {\"from\":\"U6.OUT\",\"to\":\"U1.CLK\"},\n"
            . "    {\"from\":\"U1.Q\",\"to\":\"X1.IN\"}\n"
            . "  ]\n"
            . "}\n"
            . "[[/SEKOU_CIRCUIT]]\n"
            . "Composants officiels supportés et leurs broches exactes :\n"
            . "- Bascules : `D_FF` (broches: `D`, `CLK`, `SET`, `RESET`, `Q`, `~Q`), `JK_FF` (`J`, `CLK`, `K`, `SET`, `RESET`, `Q`, `~Q`), `T_FF` (`T`, `CLK`, `SET`, `RESET`, `Q`, `~Q`), `SR_FF` ou `RS_FF` (`S`, `R`, `CLK` optionnel, `Q`, `~Q`).\n"
            . "- Portes logiques : `NOT` (`A`, `Y`), `AND` (`A`, `B`, `C` optionnel, `Y`), `NAND` (`A`, `B`, `C`, `Y`), `OR` (`A`, `B`, `C`, `Y`), `NOR` (`A`, `B`, `C`, `Y`), `XOR` (`A`, `B`, `Y`), `XNOR` (`A`, `B`, `Y`).\n"
            . "- Sources & affichages : `CLOCK` (`OUT`, label ex. `15 Hz`), `VCC` (`OUT`, niveau logique 1), `GND` (`OUT`, niveau logique 0), `INPUT` (`OUT`, label ex. `E` ou `A`), `PROBE` (`IN`, label ex. `2.5 V` ou `Q0`, `active`: true/false), `DCD_HEX` (afficheur 7 segments, broches bas `D3`, `D2`, `D1`, `D0` de MSB à LSB, `value` ex. `1`).\n"
            . "Règles de placement (grille `x` = colonne 1..8 de gauche à droite, `y` = ligne 1..4 de haut en bas) :\n"
            . "- Place les sondes `PROBE` et `DCD_HEX` en ligne `y: 1` au-dessus des bascules.\n"
            . "- Place les bascules (`U1`, `U2`, `U3`…) et portes principales en ligne `y: 2` (et portes auxiliaires/feedback en `y: 2` ou `y: 3`).\n"
            . "- Place l'horloge `CLOCK` et les sources `VCC`/`GND` à gauche en `x: 1, y: 3`.\n"
            . "- Ne dessine PAS de diagramme Mermaid ou ASCII à la place de [[SEKOU_CIRCUIT]] ; accompagne simplement le schéma d'une explication pédagogique claire (table de vérité / équations d'entrée / fonctionnement).\n"
            . "</plugin_context>\n\n";

        return [
            'plugin_id'     => $this->getId(),
            'plugin_name'   => 'Électronique Numérique',
            'summary'       => 'Schéma logique Multisim',
            'context_block' => $block,
        ];
    }
}
