<?php
// Gestionnaire déterministe du budget de contexte & maxOutputTokens (Lot 4)

final class ContextBudgetManager {
    public const DEFAULT_OUTPUT_LIMITS = [
        'chat_fast'     => 1400,
        'chat_advanced' => 3200,
        'chat_expert'   => 4800,
        'summary'       => 600,
        'image_prompt'  => 250,
        'extract'       => 6000,
        'job'           => 4096,
        'verifier'      => 1200,
    ];

    public static function estimateTokens(string $text): int {
        if ($text === '') {
            return 0;
        }
        // Heuristique prudente en français/code (~3.6 caractères/token)
        return max(1, (int) ceil(mb_strlen($text) / 3.6));
    }

    public static function maxOutputTokensFor(string $operationType, string $tier = 'advanced'): int {
        if ($operationType === 'chat') {
            return self::DEFAULT_OUTPUT_LIMITS['chat_' . $tier] ?? self::DEFAULT_OUTPUT_LIMITS['chat_advanced'];
        }
        return self::DEFAULT_OUTPUT_LIMITS[$operationType] ?? 2400;
    }

    /**
     * Troncature déterministe de l'historique Gemini pour respecter un budget d'entrée cible,
     * en préservant TOUJOURS le tour utilisateur courant et les derniers échanges immédiats.
     */
    public static function trimGeminiContents(array $contents, int $maxInputTokens = 14000, int $preserveLastTurns = 4): array {
        if (count($contents) <= $preserveLastTurns) {
            return $contents;
        }

        $calcTokens = static function (array $turn): int {
            $sum = 0;
            foreach ($turn['parts'] ?? [] as $p) {
                if (isset($p['text'])) {
                    $sum += self::estimateTokens((string) $p['text']);
                } elseif (isset($p['inlineData']['data'])) {
                    // Estimation conservatrice pour média joint
                    $sum += min(3000, max(256, (int) ceil(strlen((string) $p['inlineData']['data']) / 400)));
                }
            }
            return $sum;
        };

        $total = 0;
        $perTurn = [];
        foreach ($contents as $idx => $turn) {
            $tk = $calcTokens($turn);
            $perTurn[$idx] = $tk;
            $total += $tk;
        }

        if ($total <= $maxInputTokens) {
            return $contents;
        }

        // Supprime d'abord les tours les plus anciens hors fenêtre protégée
        $keepFrom = 0;
        $maxDrop = max(0, count($contents) - $preserveLastTurns);
        while ($total > $maxInputTokens && $keepFrom < $maxDrop) {
            $total -= $perTurn[$keepFrom];
            $keepFrom++;
        }

        $trimmed = array_values(array_slice($contents, $keepFrom));
        // L'API Gemini exige un premier tour de rôle 'user'
        while (count($trimmed) > 1 && ($trimmed[0]['role'] ?? '') !== 'user') {
            array_shift($trimmed);
        }
        return $trimmed;
    }

    /**
     * Borne le bloc RAG injecté afin d'éviter l'explosion de tokens d'entrée tout en préservant les citations.
     */
    public static function trimRagBlocks(array $blocks, int $maxChars = 6500): array {
        $out = [];
        $used = 0;
        foreach ($blocks as $blk) {
            $len = mb_strlen($blk);
            if ($used + $len <= $maxChars) {
                $out[] = $blk;
                $used += $len;
            } elseif ($used < $maxChars - 300) {
                $out[] = mb_substr($blk, 0, $maxChars - $used - 20) . '…';
                break;
            } else {
                break;
            }
        }
        return $out;
    }
}
