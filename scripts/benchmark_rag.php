<?php
// Phase 4 — Benchmark réel du moteur RAG sur les documents ESP Dakar (Génie Informatique 2A)
// Mesure : Recall@5, MRR, latence moyenne et comportement hors-scope (Lexical vs Hybride)
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';
require __DIR__ . '/../Backend/rag.php';
require __DIR__ . '/../Backend/ai_core.php';

$withLlm = in_array('--with-llm', $argv ?? [], true);

$cases = [
    // 1. Directes
    ['cat' => 'directe',     'q' => 'Quel est le programme du TP1 Javascript du Dr Mouhamed DIOP ?',                        'expected_ids' => [10]],
    ['cat' => 'directe',     'q' => 'Quels cours avons-nous le mercredi en DUT-INFO-2 ?',                                   'expected_ids' => [9]],
    ['cat' => 'directe',     'q' => 'Comment fonctionne la primitive fork() et les processus zombies sous UNIX ?',          'expected_ids' => [6]],
    ['cat' => 'directe',     'q' => 'Quelle est la différence entre agrégation et composition en UML ?',                    'expected_ids' => [8]],

    // 2. Reformulées
    ['cat' => 'reformulee',  'q' => 'Dans quel groupe se trouve la classe DUT2 INF pour le planning alternance présentiel ?', 'expected_ids' => [11]],
    ['cat' => 'reformulee',  'q' => 'Quels sont les trois auteurs à l origine du langage de modélisation unifié ?',          'expected_ids' => [8]],
    ['cat' => 'reformulee',  'q' => 'Qui enseigne la programmation back-end en CM et en TP dans notre emploi du temps ?',   'expected_ids' => [9]],
    ['cat' => 'reformulee',  'q' => 'Quel rôle joue le système opérant face au système de pilotage dans une organisation ?', 'expected_ids' => [7]],

    // 3. Synonymes / sans mots-clés exacts
    ['cat' => 'synonyme',    'q' => 'Comment le processeur répartit le temps d exécution entre plusieurs programmes prêts ?', 'expected_ids' => [5, 4]],
    ['cat' => 'synonyme',    'q' => 'Que se passe-t-il quand un programme enfant se termine avant que son parent ne l attende ?', 'expected_ids' => [6]],
    ['cat' => 'synonyme',    'q' => 'Comment demander une saisie à l utilisateur dans une fenêtre pop-up côté navigateur ?',   'expected_ids' => [10]],
    ['cat' => 'synonyme',    'q' => 'À quelle semaine démarre la rotation en présentiel ou distanciel pour les deuxièmes années ?', 'expected_ids' => [11]],

    // 4. Ambiguës / transversales
    ['cat' => 'ambigue',     'q' => 'Explique la modélisation et les méthodes orientées objet vues avec Samba Diaw',         'expected_ids' => [7, 8, 9]],
    ['cat' => 'ambigue',     'q' => 'Cycle de vie, états et lancement de nouveaux programmes en système d exploitation',       'expected_ids' => [4, 6]],

    // 5. Absentes des documents (vérifier scores bas / aucune hallucination)
    ['cat' => 'absente',     'q' => 'Quel est le montant exact des frais de scolarité et de restauration au campus UCAD ?', 'expected_ids' => []],
    ['cat' => 'absente',     'q' => 'Quelle est la date exacte du prochain devoir sur table de recherche opérationnelle ?',  'expected_ids' => []],
];

function eval_mode(array $cases, string $mode): array {
    $answerable = 0;
    $recallAt5 = 0;
    $mrrSum = 0.0;
    $absentFiltered = 0;
    $absentTotal = 0;
    $latencies = [];
    $perCase = [];

    foreach ($cases as $c) {
        $t0 = microtime(true);
        $hits = rag_search($c['q'], 'Genie Informatique', '2A', 5, $mode);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $latencies[] = $ms;

        $expected = $c['expected_ids'];
        if (empty($expected)) {
            $absentTotal++;
            $topVec = (float) ($hits[0]['vector_score'] ?? 0.0);
            $topScore = (float) ($hits[0]['score'] ?? 0.0);
            if (empty($hits) || $topVec < 0.62) {
                $absentFiltered++;
            }
            $perCase[] = [
                'cat' => $c['cat'], 'q' => $c['q'], 'rank' => null,
                'top_citation' => $hits[0]['citation'] ?? '(aucune)',
                'top_vec' => $topVec, 'top_score' => $topScore, 'ms' => $ms,
            ];
            continue;
        }

        $answerable++;
        $rank = null;
        foreach ($hits as $idx => $h) {
            if (in_array((int) $h['document_id'], $expected, true)) {
                $rank = $idx + 1;
                break;
            }
        }
        if ($rank !== null) {
            $recallAt5++;
            $mrrSum += 1.0 / $rank;
        }
        $perCase[] = [
            'cat' => $c['cat'], 'q' => $c['q'], 'rank' => $rank,
            'top_citation' => $hits[0]['citation'] ?? '(aucune)',
            'top_vec' => (float) ($hits[0]['vector_score'] ?? 0), 'ms' => $ms,
        ];
    }

    return [
        'mode'            => $mode,
        'recall_at_5'     => $answerable > 0 ? round($recallAt5 / $answerable, 4) : 0.0,
        'recall_hits'     => "$recallAt5/$answerable",
        'mrr'             => $answerable > 0 ? round($mrrSum / $answerable, 4) : 0.0,
        'absent_low_conf' => "$absentFiltered/$absentTotal",
        'avg_ms'          => !empty($latencies) ? (int) round(array_sum($latencies) / count($latencies)) : 0,
        'cases'           => $perCase,
    ];
}

echo "=== Phase 4 — Benchmark RAG réel (8 documents ESP · 153 morceaux) ===\n\n";

$lexRes = eval_mode($cases, 'lexical');
$hybRes = eval_mode($cases, 'hybrid');

foreach ([$lexRes, $hybRes] as $res) {
    echo sprintf(
        "Mode %-8s | Recall@5 = %s (%.1f%%) | MRR = %.4f | Latence moy = %d ms\n",
        strtoupper($res['mode']),
        $res['recall_hits'],
        $res['recall_at_5'] * 100,
        $res['mrr'],
        $res['avg_ms']
    );
}

echo "\nDétail comparatif par question :\n";
foreach ($cases as $i => $c) {
    $l = $lexRes['cases'][$i];
    $h = $hybRes['cases'][$i];
    $lStatus = empty($c['expected_ids']) ? 'absent' : ($l['rank'] ? "#{$l['rank']}" : 'MISS');
    $hStatus = empty($c['expected_ids']) ? ('vec=' . round($h['top_vec'], 3)) : ($h['rank'] ? "#{$h['rank']}" : 'MISS');
    echo sprintf(
        "[%-10s] Lex=%-6s | Hyb=%-9s | Top citation : %s\n",
        $c['cat'],
        $lStatus,
        $hStatus,
        $h['top_citation']
    );
}

// Vérification d'isolation département / niveau
$isoHits = rag_search('Ordonnancement des processus et TP1 Javascript', 'Genie Civil', '1A', 5, 'hybrid');
echo "\nIsolation département ('Genie Civil' / '1A') : " . count($isoHits) . " fuite(s) trouvée(s).\n";

if ($withLlm) {
    echo "\n=== Vérification anti-hallucination de bout en bout avec Gemini ===\n";
    $qAbsent = 'Quelle est la date exacte du prochain devoir sur table de recherche opérationnelle ?';
    $hits = rag_search($qAbsent, 'Genie Informatique', '2A', 5, 'hybrid');
    $blocks = array_map(fn($h) => "[Citation : {$h['citation']}]\n{$h['content']}", $hits);
    $ctx = !empty($blocks) ? "<esp_knowledge_base>\n" . implode("\n---\n", $blocks) . "\n</esp_knowledge_base>\n\n" : '';
    $payload = [
        'systemInstruction' => ['parts' => [['text' => sekou_system_prompt()]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => $ctx . $qAbsent]]]],
    ];
    $models = array_values(array_filter([$config['model'], $config['fallback_model'] ?? null]));
    [$st, $raw] = sekou_ask_gemini($payload, $config, $models, false, 30);
    $txt = json_decode((string)$raw, true)['candidates'][0]['content']['parts'][0]['text'] ?? '';
    echo "Réponse HTTP $st : " . mb_substr(trim($txt), 0, 280) . "...\n";
}
