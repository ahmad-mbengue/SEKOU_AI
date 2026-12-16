<?php
// Suite de tests de non-régression Sekou (à lancer avant chaque push / déploiement)
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';
require __DIR__ . '/../Backend/rag.php';
require __DIR__ . '/../Backend/ai_core.php';

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[OK]   $label\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] $label\n");
    }
}

echo "=== Tests Sekou · ESP Dakar (Génie Informatique 2A) ===\n\n";

// 1. Sécurité : aucun secret en dur dans config.php
$configSource = file_get_contents(__DIR__ . '/../Backend/config.php') ?: '';
assert_true(
    strpos($configSource, 'AQ.') === false && strpos($configSource, 'AIza') === false,
    'Aucune clé Gemini en dur dans Backend/config.php'
);

// 2. Prompt système & garde-fous
$prompt = sekou_system_prompt();
assert_true(strpos($prompt, 'ESP') !== false && strpos($prompt, 'Génie Informatique') !== false, 'Prompt spécialisé ESP / Génie Informatique');
assert_true(strpos($prompt, '<esp_knowledge_base>') !== false && strpos($prompt, 'anti-injection') !== false, 'Garde-fous anti-injection et RAG présents dans le prompt');
assert_true(strpos($prompt, "N'invente JAMAIS") !== false, 'Règle anti-hallucination présente dans le prompt');

// 3. Aiguilleur de modèles
$rFaq = sekou_select_route('Quels sont les horaires de la scolarité ?', [], [], $config);
assert_true($rFaq['tier'] === 'lite', 'Aiguilleur : question FAQ simple -> modèle léger (lite)');

$rCode = sekou_select_route('Corrige cet algorithme de tri rapide en C et calcule sa complexité', [], [], $config);
assert_true($rCode['tier'] === 'flash', 'Aiguilleur : question technique/algo -> modèle complet (flash)');

$rFile = sekou_select_route('Explique ça', [['name' => 'cours.pdf', 'type' => 'application/pdf', 'data' => 'abc']], [], $config);
assert_true($rFile['tier'] === 'flash', 'Aiguilleur : avec pièce jointe -> modèle complet (flash)');

$rHist = sekou_select_route('Oui continue', [], [['role'=>'user'],['role'=>'assistant'],['role'=>'user'],['role'=>'assistant']], $config);
assert_true($rHist['tier'] === 'flash', 'Aiguilleur : conversation longue -> modèle complet (flash)');

// 4. Cache FAQ & invalidation
$k1 = sekou_cache_key('  Quel est le règlement ? ', 'Genie Informatique', '2A', '1:2026');
$k2 = sekou_cache_key('quel est le règlement', 'Genie Informatique', '2A', '1:2026');
$k3 = sekou_cache_key('quel est le règlement', 'Genie Informatique', '2A', '2:2026');
assert_true($k1 === $k2, 'Cache : normalisation question identique');
assert_true($k1 !== $k3, 'Cache : invalidation automatique quand la base RAG change');
assert_true(!sekou_is_cacheable('Explique', [['name'=>'a.png']], []), 'Cache désactivé si pièce jointe présente');
assert_true(!sekou_is_cacheable('Explique le point 2', [], [['role'=>'user','content'=>'hi']]), 'Cache désactivé si historique présent');
assert_true(sekou_is_cacheable('Combien de crédits pour valider le semestre ?', [], []), 'Cache activé pour question FAQ autonome');

// 5. Base PostgreSQL : tables + RAG + Cache + Logs (dans une transaction annulée)
$pdo = db();
$expectedTables = [
    'users', 'email_codes', 'rate_limits', 'conversations', 'messages',
    'knowledge_documents', 'knowledge_chunks', 'qa_cache', 'chat_logs',
];
$stTables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");
$existing = $stTables->fetchAll(PDO::FETCH_COLUMN);
$missing = array_diff($expectedTables, $existing);
assert_true(empty($missing), 'Toutes les tables PostgreSQL existent (' . count($expectedTables) . ' tables)');

$pdo->beginTransaction();
try {
    // RAG
    $stDoc = $pdo->prepare(
        'INSERT INTO knowledge_documents (title, category, department, level, source_info, raw_content)
         VALUES (?, ?, ?, ?, ?, ?) RETURNING id'
    );
    $stDoc->execute([
        'Test Suite Syllabus 2A',
        'cours',
        'Genie Informatique',
        '2A',
        'Test',
        'En deuxième année Génie Informatique, le module Structures de Données couvre les arbres et les graphes.'
    ]);
    $docId = (int) $stDoc->fetchColumn();
    $chunks = rag_chunk_text('En deuxième année Génie Informatique, le module Structures de Données couvre les arbres et les graphes.');
    $pdo->prepare('INSERT INTO knowledge_chunks (document_id, chunk_index, content) VALUES (?, 0, ?)')->execute([$docId, $chunks[0]]);

    $hits = rag_search('Quels chapitres en structures de données génie informatique ?', 'Genie Informatique', '2A', 3);
    $foundDoc = false;
    foreach ($hits as $h) {
        if ((int) $h['document_id'] === $docId) {
            $foundDoc = true;
            break;
        }
    }
    assert_true($foundDoc, 'RAG : insertion et recherche plein-texte PostgreSQL');

    // Cache DB roundtrip
    $testKey = hash('sha256', 'test-sekou-roundtrip-' . microtime(true));
    sekou_cache_put($testKey, 'Genie Informatique', '2A', 'question test', 'Réponse test', ['Test Suite Syllabus 2A'], 'gemini-3.1-flash-lite');
    $hit = sekou_cache_get($testKey);
    assert_true($hit !== null && $hit['reply'] === 'Réponse test' && $hit['sources'] === ['Test Suite Syllabus 2A'], 'Cache DB : écriture et lecture');

    // Log DB roundtrip
    sekou_log_chat([
        'user_id'         => null,
        'conversation_id' => '00000000-0000-4000-8000-000000000000',
        'route_tier'      => 'lite',
        'model_used'      => 'gemini-3.1-flash-lite',
        'cache_hit'       => false,
        'rag_count'       => count($hits),
        'rag_sources'     => ['Test Suite Syllabus 2A'],
        'has_files'       => false,
        'latency_ms'      => 42,
        'status_code'     => 200,
    ]);
    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM chat_logs WHERE conversation_id = '00000000-0000-4000-8000-000000000000'")->fetchColumn();
    assert_true($cnt === 1, 'Journal chat_logs : insertion réussie');

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    assert_true(false, 'Test DB transactionnel : ' . $e->getMessage());
}

echo "\nRésultat : $passed réussi(s), $failed échoué(s).\n";
exit($failed > 0 ? 1 : 0);
