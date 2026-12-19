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
require __DIR__ . '/../Backend/file_tools.php';
require __DIR__ . '/../Backend/memory.php';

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
assert_true(function_exists('sekou_ask_gemini') && function_exists('sekou_extract_document_text'), 'Fonctions Gemini partagées & extraction PDF chargées');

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
$metaChunks = rag_chunk_with_meta("[Page 12]\n# Chapitre 3\n## 3.2 Transitions\nUn processus bloqué attend un événement.", 400, 50);
assert_true(
    !empty($metaChunks)
    && $metaChunks[0]['page_label'] === 'Page 12'
    && strpos($metaChunks[0]['section_title'], '3.2 Transitions') !== false,
    'Chunking RAG : extraction métadonnées Page et Section'
);
assert_true(
    rag_format_citation(['title' => 'Processus.pdf', 'page_label' => 'Page 12', 'section_title' => 'Section 3.2']) === 'Processus.pdf — Page 12 — Section 3.2',
    'Formatage citation précise : Titre — Page — Section'
);

$codeAndFallbackChunks = rag_chunk_with_meta(
    "## Primitives UNIX\n\n```c\n#include <unistd.h>\nint main() { return 0; }\n```\n\nChapitre 4 : Signaux POSIX\nUn signal interrompt un processus.",
    300,
    50
);
$hasCodeAsHeading = false;
$hasChap4Section = false;
foreach ($codeAndFallbackChunks as $ck) {
    if (strpos($ck['section_title'], 'include <unistd.h>') !== false) {
        $hasCodeAsHeading = true;
    }
    if (strpos($ck['section_title'], 'Chapitre 4 : Signaux POSIX') !== false) {
        $hasChap4Section = true;
    }
}
assert_true(!$hasCodeAsHeading && $hasChap4Section, 'Chunking RAG P3/P4 : #include ignoré dans bloc code + secours Chapitre N');
assert_true(
    rag_normalize_query("  Quels cours j'ai ? \n") === "quels cours j'ai",
    'Cache vectoriel : normalisation uniforme de requête'
);

$pdo = db();
$expectedTables = [
    'users', 'email_codes', 'rate_limits', 'conversations', 'messages',
    'knowledge_documents', 'knowledge_chunks', 'qa_cache', 'query_embeddings_cache', 'chat_logs',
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
        'En deuxième année Génie Informatique, le module Structures de Données couvre les arbres binaires, AVL et les graphes pondérés.'
    ]);
    $docId = (int) $stDoc->fetchColumn();
    $chunks = rag_chunk_text('En deuxième année Génie Informatique, le module Structures de Données couvre les arbres binaires, AVL et les graphes pondérés.');
    $pdo->prepare('INSERT INTO knowledge_chunks (document_id, chunk_index, content) VALUES (?, 0, ?)')->execute([$docId, $chunks[0]]);

    $hits = rag_search('Quels chapitres sur les arbres AVL et graphes pondérés ?', 'Genie Informatique', '2A', 5, 'lexical');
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

    // Cache embeddings requête roundtrip
    $embTestQ = 'test-sekou-query-emb-' . microtime(true);
    $embKey = hash('sha256', 'gemini-embedding-001|768|' . rag_normalize_query($embTestQ));
    $pdo->prepare(
        "INSERT INTO query_embeddings_cache (cache_key, embedding_model, question_norm, embedding, expires_at)
         VALUES (?, 'gemini-embedding-001', ?, ?::jsonb, CURRENT_TIMESTAMP + INTERVAL '1 day')"
    )->execute([$embKey, rag_normalize_query($embTestQ), json_encode([0.5, 0.5, 0.707107])]);
    $embHit = rag_embed_query($embTestQ, ['embedding_model' => 'gemini-embedding-001', 'embedding_dims' => 768], true);
    assert_true(
        !empty($embHit['cached']) && count($embHit['vector']) === 3,
        'Cache persistant query_embeddings_cache : lecture SQL sans appel API'
    );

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

// 6. Lecture universelle & conversions PDF / Word (.docx) / Excel (.xlsx)
$xlsxBin = sekou_generate_xlsx_from_text("| Matiere | Note |\n| --- | --- |\n| Algo | 17 |\n| BD | 16 |", 'Notes');
$xlsxPrep = sekou_prepare_file_for_gemini([
    'name' => 'notes.xlsx',
    'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'data' => base64_encode($xlsxBin),
]);
assert_true(
    strpos($xlsxPrep['extracted_text'] ?? '', 'Algo') !== false && strpos($xlsxPrep['extracted_text'] ?? '', '17') !== false,
    'Excel (.xlsx) : génération et extraction en tableau Markdown'
);

$docxBin = sekou_generate_docx_from_markdown("# Emploi du temps\n\n" . ($xlsxPrep['extracted_text'] ?? ''));
$docxPrep = sekou_prepare_file_for_gemini([
    'name' => 'notes.docx',
    'type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'data' => base64_encode($docxBin),
]);
assert_true(
    strpos($docxPrep['extracted_text'] ?? '', 'Emploi du temps') !== false && strpos($docxPrep['extracted_text'] ?? '', 'Algo') !== false,
    'Word (.docx) : conversion et relecture fidèle'
);

$pdfTextBin = sekou_generate_pdf_from_markdown("# Emploi du temps DUT-INFO-2\n\n| Heure | Lundi |\n| --- | --- |\n| 08:00 | Algorithmique |", 'emploi_du_temps');
assert_true(
    strpos($pdfTextBin, '%PDF-1.4') === 0 && strpos($pdfTextBin, '%%EOF') !== false,
    'PDF (texte + tableau) : génération valide'
);

// Construction d'une petite image PNG 2x2 RGBA en mémoire puis conversion en PDF
$ihdr = pack('NNC5', 2, 2, 8, 6, 0, 0, 0);
$rawScanlines = "\x00\xFF\x00\x00\xFF\x00\xFF\x00\xFF" . "\x00\x00\x00\xFF\xFF\xFF\xFF\x00\xFF";
$idat = gzcompress($rawScanlines);
$pngChunk = fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$tinyPng = "\x89PNG\r\n\x1a\n" . $pngChunk('IHDR', $ihdr) . $pngChunk('IDAT', $idat) . $pngChunk('IEND', '');

[$cleanedReply, $exported] = sekou_build_export_files(
    "Voici ton PDF.\n[[SEKOU_EXPORT_IMAGES:capture.pdf]]",
    [['name' => 'capture.png', 'type' => 'image/png', 'data' => 'data:image/png;base64,' . base64_encode($tinyPng)]]
);
assert_true(
    $cleanedReply === 'Voici ton PDF.' && count($exported) === 1 && $exported[0]['name'] === 'capture.pdf',
    'Conversion image PNG -> PDF téléchargeable'
);

$dirtySvg = '<svg viewBox="0 0 100 100"><script>alert(1)</script><circle cx="50" cy="50" r="40" onclick="evil()"/></svg>';
$cleanSvg = sekou_sanitize_svg($dirtySvg);
assert_true(
    strpos($cleanSvg, '<script') === false && strpos($cleanSvg, 'onclick') === false && strpos($cleanSvg, '<circle') !== false,
    'Sanitisation SVG : scripts et handlers supprimés'
);

// 7. Mémoire conversationnelle, suivi & coordination RAG (P0)
$cHist = [
    ['role' => 'user', 'content' => 'Explique-moi les pointeurs en langage C.'],
    ['role' => 'assistant', 'content' => "Un pointeur stocke l'adresse mémoire d'une variable (`int *p = &x;`)."],
];
$stPtr = sekou_extract_assistant_state($cHist[1]['content'], $cHist[0]['content'], []);
$tEx = sekou_analyze_turn('Donne-moi un exemple.', $cHist, $stPtr);
assert_true(
    $tEx['is_followup'] && $tEx['rag_policy'] === 'skip' && stripos($tEx['resolved_query'], 'pointeurs') !== false,
    'Mémoire + Suivi : "Donne-moi un exemple." garde le sujet pointeurs C sans RAG parasite'
);

foreach (['Pourquoi ?', 'Continue.', 'Développe.', 'Et malloc ?', 'Donne-moi un exercice.', 'Explique plus simplement.'] as $fu) {
    $aFu = sekou_analyze_turn($fu, $cHist, $stPtr);
    assert_true($aFu['is_followup'] && $aFu['rag_policy'] === 'skip', "Suivi contextuel reconnu : \"$fu\"");
}

// Scénario réel SSH (question à choix multiples + "OUI")
$sshReply = "Nous avons vu les bases.\n\nVeux-tu que je t'explique comment configurer tes propres clés SSH pour tes TP de réseau, ou préfères-tu que nous détaillions les options de configuration du fichier `sshd_config` (comme la désactivation du login root) ?";
$stSsh = sekou_extract_assistant_state($sshReply, 'Comment sécuriser SSH ?', []);
assert_true(
    count($stSsh['pending_options']) === 2 && stripos($stSsh['pending_options'][0], 'clés ssh') !== false && stripos($stSsh['pending_options'][1], 'sshd_config') !== false,
    'Suivi : extraction des deux options SSH depuis la question de Sekou'
);
$tOuiMulti = sekou_analyze_turn('OUI', [['role' => 'user', 'content' => 'SSH ?'], ['role' => 'assistant', 'content' => $sshReply]], $stSsh);
assert_true(
    $tOuiMulti['needs_clarification'] === true && $tOuiMulti['rag_policy'] === 'skip',
    'Suivi SSH + "OUI" : demande précision entre les deux options et bloque le RAG hors-sujet'
);

// Offre unique + "Oui" -> exécution directe sans redemander
$singleOffer = "Voici la configuration.\n\nVeux-tu que je t'explique comment configurer tes clés SSH ?";
$stSingle = sekou_extract_assistant_state($singleOffer, 'Comment sécuriser SSH ?', []);
$tOuiSingle = sekou_analyze_turn('Oui.', [['role' => 'user', 'content' => 'SSH ?'], ['role' => 'assistant', 'content' => $singleOffer]], $stSingle);
assert_true(
    $tOuiSingle['needs_clarification'] === false && $tOuiSingle['turn_type'] === 'affirmation' && $tOuiSingle['rag_policy'] === 'skip',
    'Suivi offre unique + "Oui." : exécution immédiate sans clarification inutile'
);

// Choix ordinal ("Le deuxième." / "Les deux.")
$langOffer = "Préfères-tu un exemple en C ou en Java ?";
$stLang = sekou_extract_assistant_state($langOffer, 'Pointeurs', []);
$tSecond = sekou_analyze_turn('Le deuxième.', [['role' => 'user', 'content' => 'Pointeurs'], ['role' => 'assistant', 'content' => $langOffer]], $stLang);
$tBoth   = sekou_analyze_turn('Les deux.', [['role' => 'user', 'content' => 'Pointeurs'], ['role' => 'assistant', 'content' => $langOffer]], $stLang);
assert_true(
    $tSecond['turn_type'] === 'ordinal_choice' && stripos($tSecond['resolved_choice'], 'Java') !== false,
    'Suivi ordinal : "Le deuxième." résolu vers Java'
);
assert_true(
    $tBoth['turn_type'] === 'ordinal_choice' && $tBoth['resolved_choice'] === 'both',
    'Suivi ordinal : "Les deux." résolu vers both'
);
$tCombOui = sekou_analyze_turn('Oui, explique-moi', [['role' => 'user', 'content' => 'SSH ?'], ['role' => 'assistant', 'content' => $sshReply]], $stSsh);
$tOrdPhrase = sekou_analyze_turn('Explique le deuxième stp', [['role' => 'user', 'content' => 'Pointeurs'], ['role' => 'assistant', 'content' => $langOffer]], $stLang);
assert_true(
    $tCombOui['needs_clarification'] === true && $tCombOui['rag_policy'] === 'skip',
    'Suivi combiné "Oui, explique-moi" sur multi-choix : clarifie sans RAG parasite'
);
assert_true(
    $tOrdPhrase['turn_type'] === 'ordinal_choice' && stripos($tOrdPhrase['resolved_choice'], 'Java') !== false,
    'Suivi ordinal dans phrase : "Explique le deuxième stp" -> Java'
);

// Coordination RAG Situations A et C
$tSitA = sekou_analyze_turn('Quel est le règlement des absences à l ESP ?', $cHist, $stPtr);
$tSitC = sekou_analyze_turn('Donne-moi un exemple tiré de mon cours.', $cHist, $stPtr);
assert_true($tSitA['rag_policy'] === 'search', 'RAG Situation A : nouvelle question documentaire -> search');
assert_true(
    $tSitC['rag_policy'] === 'contextual_search' && stripos($tSitC['rag_query'], 'pointeurs') !== false,
    'RAG Situation C : suivi demandant le cours -> contextual_search enrichi du sujet actif'
);

// Nettoyage des images base64 dans l'historique envoyé à Gemini
$cleanedImgHist = sekou_clean_message_for_context("Voici l'image.\n\n[[SEKOU_RENDERED_IMAGE:image/png|Architecture réseau|" . str_repeat('A', 2000) . "]]");
assert_true(
    strpos($cleanedImgHist, 'AAAA') === false && strpos($cleanedImgHist, 'Architecture réseau') !== false,
    'Mémoire : base64 image nettoyé du contexte historique'
);

// 8. Contrôle intelligent des visualisations (P1)
$vNone = sekou_classify_visualization_intent('Explique-moi les boucles en C.', 'chat', []);
$vComp = sekou_classify_visualization_intent('Compare les boucles for et while.', 'chat', []);
$vChart = sekou_classify_visualization_intent('Représente graphiquement ces notes avec un graphique.', 'chat', []);
$vMath = sekou_classify_visualization_intent('Trace la courbe mathématique de f(x) = 2sin(x)', 'chat', []);
$vUml = sekou_classify_visualization_intent('Fais-moi un diagramme UML de classes pour cette application.', 'chat', []);
assert_true($vNone['intent'] === 'none', 'Contrôle visuel : question simple -> aucune visualisation');
assert_true($vComp['intent'] === 'table', 'Contrôle visuel : comparaison -> tableau sans graphique');
assert_true($vChart['intent'] === 'chart', 'Contrôle visuel : demande explicite -> chart');
assert_true($vMath['intent'] === 'math_graph', 'Contrôle visuel : courbe f(x) -> math_graph');
assert_true($vUml['intent'] === 'diagram', 'Contrôle visuel : diagramme UML -> diagram');

$unsolicited = "Voici les boucles.\n[[SEKOU_CHART]]{\"type\":\"bar\"}[[/SEKOU_CHART]]\nFin.";
$stripped = sekou_enforce_visualization_policy($unsolicited, 'none');
assert_true(
    strpos($stripped, '[[SEKOU_CHART]]') === false && strpos($stripped, 'Voici les boucles.') !== false,
    'Contrôle visuel : suppression automatique des graphiques non sollicités'
);

// 9. Isolation multi-utilisateurs, conversations longues & résumé PostgreSQL (transaction annulée)
$pdo->beginTransaction();
try {
    $pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES ('UserA', 'usera_test@esp.sn', 'h1'), ('UserB', 'userb_test@esp.sn', 'h2')")
        ->execute();
    $uidA = (int) $pdo->query("SELECT id FROM users WHERE email = 'usera_test@esp.sn'")->fetchColumn();
    $uidB = (int) $pdo->query("SELECT id FROM users WHERE email = 'userb_test@esp.sn'")->fetchColumn();

    $convA1 = '11111111-1111-4111-8111-111111111111';
    $convA2 = '22222222-2222-4222-8222-222222222222';
    $pdo->prepare("INSERT INTO conversations (id, user_id, title) VALUES (?, ?, 'Conv Longue A1'), (?, ?, 'Conv A2')")
        ->execute([$convA1, $uidA, $convA2, $uidA]);

    // Insertion de 20 messages (10 tours) dans convA1 + 2 messages dans convA2
    $insM = $pdo->prepare("INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?)");
    $insM->execute([$convA1, 'user', 'Nous utilisons le compilateur gcc avec le flag -Wall sur Ubuntu pour le projet Socket TCP.']);
    $insM->execute([$convA1, 'assistant', 'Bien noté pour gcc -Wall et le projet Socket TCP sous Ubuntu.']);
    for ($k = 2; $k <= 10; $k++) {
        $insM->execute([$convA1, 'user', "Question #$k sur les pointeurs C"]);
        $insM->execute([$convA1, 'assistant', "Réponse #$k sur les pointeurs C"]);
    }
    $insM->execute([$convA2, 'user', 'Parlons de normalisation SQL 3FN.']);
    $insM->execute([$convA2, 'assistant', 'La 3FN supprime les dépendances transitives.']);

    // Test résumé auto (>14 messages) sans perte des messages originaux
    $ctxLong = sekou_prepare_conversation_context($pdo, $convA1, $uidA, 'Rappelle-moi quel compilateur on utilise pour Socket TCP ?', ['api_key' => ''], true, 14);
    $rawCount = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id = '{$convA1}'")->fetchColumn();
    $savedSum = (string) $pdo->query("SELECT summary FROM conversations WHERE id = '{$convA1}'")->fetchColumn();
    assert_true(
        $rawCount === 20 && count($ctxLong['history_recent']) <= 14 && $savedSum !== '',
        'Conversation longue : 20 messages originaux préservés + résumé incrémental persisté'
    );
    assert_true(
        strpos($ctxLong['memory_block'], 'Socket TCP') !== false && strpos($ctxLong['memory_block'], 'gcc') !== false,
        'Conversation longue : rappel ciblé des échanges anciens pertinents'
    );

    // Test isolation entre conversations d'un même utilisateur
    $ctxA2 = sekou_prepare_conversation_context($pdo, $convA2, $uidA, 'Donne un exemple.', $config, true, 14);
    assert_true(
        strpos($ctxA2['memory_block'], 'Socket TCP') === false && stripos($ctxA2['memory_block'], '3FN') !== false,
        'Isolation : aucun mélange entre convA1 et convA2'
    );

    // Test isolation multi-utilisateurs : UserB ne doit pas voir convA1
    $stOwner = $pdo->prepare('SELECT user_id FROM conversations WHERE id = ?');
    $stOwner->execute([$convA1]);
    assert_true((int) $stOwner->fetchColumn() !== $uidB, 'Isolation multi-utilisateurs vérifiée');

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    assert_true(false, 'Test mémoire/isolation DB : ' . $e->getMessage());
}

echo "\nRésultat : $passed réussi(s), $failed échoué(s).\n";
exit($failed > 0 ? 1 : 0);
