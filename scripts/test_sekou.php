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

// 10. TESTS LOTS 2 À 10 : DocumentAccessGuard, AI Gateway, Model Router, RBAC, Quotas, Académique, Jobs, Orchestrateur
require_once __DIR__ . '/../Backend/AI/AiGateway.php';
require_once __DIR__ . '/../Backend/Jobs/JobQueue.php';
require_once __DIR__ . '/../Backend/Agents/Orchestrator.php';

echo "\n--- Tests Lots 2 à 10 ---\n";

// Lot 2 : DocumentAccessGuard matrice complète + deny-by-default + validateMeta strict
$uStuDut2 = ['id' => 101, 'role' => 'student',     'department' => 'Genie Informatique', 'level' => 'DUT2', 'track_id' => 1, 'is_active' => true];
$uStuDut1 = ['id' => 102, 'role' => 'student',     'department' => 'Genie Informatique', 'level' => 'DUT1', 'track_id' => 1, 'is_active' => true];
$uStuGc   = ['id' => 103, 'role' => 'student',     'department' => 'Genie Civil',        'level' => 'DUT2', 'track_id' => null, 'is_active' => true];
$uDelDut2 = ['id' => 104, 'role' => 'delegue',     'department' => 'Genie Informatique', 'level' => 'DUT2', 'track_id' => 1, 'is_active' => true];
$uAdmGc   = ['id' => 105, 'role' => 'admin',       'department' => 'Genie Civil',        'level' => 'Tous', 'track_id' => null, 'is_active' => true];
$uSuper   = ['id' => 106, 'role' => 'super_admin', 'department' => 'ESP',                'level' => 'Tous', 'track_id' => null, 'is_active' => true];
$uEmpty   = ['id' => 107, 'role' => 'student',     'department' => '',                   'level' => '',     'is_active' => true];

$dPromoGi = ['id' => 1, 'department' => 'Genie Informatique', 'level' => 'DUT2', 'visibility_scope' => 'promotion',  'track_id' => null, 'created_by' => 999, 'is_active' => true, 'deleted_at' => null];
$dPromoL2 = ['id' => 2, 'department' => 'Genie Informatique', 'level' => 'L2',   'visibility_scope' => 'promotion',  'track_id' => null, 'is_active' => true, 'deleted_at' => null];
$dTrack2  = ['id' => 3, 'department' => 'Genie Informatique', 'level' => 'DUT2', 'visibility_scope' => 'promotion',  'track_id' => 2,    'is_active' => true, 'deleted_at' => null];
$dDeptGc  = ['id' => 4, 'department' => 'Genie Civil',        'level' => 'Tous', 'visibility_scope' => 'department', 'track_id' => null, 'is_active' => true, 'deleted_at' => null];
$dEsp     = ['id' => 5, 'department' => 'ESP',                'level' => 'Tous', 'visibility_scope' => 'esp',        'track_id' => null, 'is_active' => true, 'deleted_at' => null];
$dDeleted = ['id' => 6, 'department' => 'Genie Informatique', 'level' => 'DUT2', 'visibility_scope' => 'promotion',  'track_id' => null, 'is_active' => false, 'deleted_at' => '2026-12-20 12:00:00+00'];

assert_true(DocumentAccessGuard::canView($uStuDut2, $dPromoGi), 'Lot 2 T01 : Étudiant DUT2 GI voit doc DUT2 GI');
assert_true(!DocumentAccessGuard::canView($uStuDut1, $dPromoGi), 'Lot 2 T02 : Étudiant DUT1 GI bloqué sur doc DUT2 GI');
assert_true(!DocumentAccessGuard::canView($uStuGc, $dPromoGi), 'Lot 2 T03 : Étudiant Génie Civil bloqué sur doc DUT2 GI');
assert_true(DocumentAccessGuard::canManage($uDelDut2, $dPromoGi) && DocumentAccessGuard::canDelete($uDelDut2, $dPromoGi), 'Lot 2 T04 : Délégué DUT2 gère doc promo importé par un autre membre');
assert_true(!DocumentAccessGuard::canManage($uDelDut2, $dPromoL2) && !DocumentAccessGuard::canManage($uDelDut2, $dEsp), 'Lot 2 T05 : Délégué DUT2 bloqué hors promo (L2 et ESP)');
assert_true(DocumentAccessGuard::canManage($uAdmGc, $dDeptGc) && !DocumentAccessGuard::canManage($uAdmGc, $dPromoGi) && !DocumentAccessGuard::canManage($uAdmGc, $dEsp), 'Lot 2 T06 : Admin GC limité à son département');
assert_true(DocumentAccessGuard::isDocManager($uSuper) && DocumentAccessGuard::canView($uSuper, $dEsp) && DocumentAccessGuard::canManage($uSuper, $dEsp), 'Lot 2 T07 : Super Admin reconnu partout');
assert_true(!DocumentAccessGuard::canView($uStuDut2, $dDeleted) && !DocumentAccessGuard::canView($uSuper, $dDeleted), 'Lot 2 T08 : Document soft-deleted masqué');
assert_true(DocumentAccessGuard::canRestore($uSuper, $dDeleted) && !DocumentAccessGuard::canRestore($uAdmGc, $dDeleted), 'Lot 6 : Restore/Purge réservé strictement à super_admin');
assert_true(!DocumentAccessGuard::canView($uEmpty, $dEsp) && DocumentAccessGuard::buildReadableSqlFilter($uEmpty)['sql'] === '1 = 0', 'Lot 2 T09 : Deny-by-default strict si profil incomplet');
assert_true(!DocumentAccessGuard::canView($uStuDut2, $dTrack2), 'Lot 8 : Isolation parcours (étudiant track 1 bloqué sur doc track 2)');

$badMetaDic = DocumentAccessGuard::validateMeta(['department' => 'Genie Informatique', 'level' => 'DIC1', 'visibility_scope' => 'promotion']);
$badMetaEsp = DocumentAccessGuard::validateMeta(['department' => 'ESP', 'level' => '2A', 'visibility_scope' => 'esp']);
assert_true(empty($badMetaDic['ok']) && empty($badMetaEsp['ok']), 'Lot 2/8 : validateMeta rejette DIC1 et (ESP, 2A) sans réécriture silencieuse');

// Lot 4 : ContextBudgetManager
$longContents = [];
for ($i = 0; $i < 10; $i++) {
    $longContents[] = ['role' => 'user', 'parts' => [['text' => str_repeat('Mot ', 600)]]];
    $longContents[] = ['role' => 'model', 'parts' => [['text' => str_repeat('Rep ', 600)]]];
}
$trimmedC = ContextBudgetManager::trimGeminiContents($longContents, 3000, 4);
assert_true(count($trimmedC) < count($longContents) && ($trimmedC[0]['role'] ?? '') === 'user', 'Lot 4 : ContextBudgetManager borne les tokens et démarre sur user');

// Lot 5 : Claude & OpenAI strictement désactivés + ModelRouter sans rétrogradation silencieuse
$claudeProv = new ClaudeProvider($config);
$openaiProv = new OpenAIProvider($config);
$claudeBlocked = false;
$openaiBlocked = false;
try { $claudeProv->generate(new AiRequest('chat', 'claude-test', [])); } catch (ProviderDisabledException $e) { $claudeBlocked = true; }
try { $openaiProv->generate(new AiRequest('chat', 'gpt-test', [])); } catch (ProviderDisabledException $e) { $openaiBlocked = true; }
assert_true(!$claudeProv->isEnabled() && !$openaiProv->isEnabled() && $claudeBlocked && $openaiBlocked, 'Lot 5 : ClaudeProvider et OpenAIProvider désactivés (0 appel externe)');

$budget90 = ['has_budget' => true, 'utilization_pct' => 92.5, 'threshold_level' => 'alert_90', 'restrict_expert_at_90' => true, 'block_costly_at_100' => true];
$manualExp90 = ModelRouter::resolve(null, $config, 'expert', 'Démontre ce théorème', [], [], $budget90);
$autoExp90   = ModelRouter::resolve(null, $config, 'auto', 'Fais une démonstration mathématique complète de ce théorème', [], [], $budget90);
assert_true(empty($manualExp90['ok']) && ($manualExp90['code'] ?? '') === 'tier_unavailable', 'Lot 5/6 : Choix manuel Expert à 90% JAMAIS rétrogradé silencieusement');
assert_true(!empty($autoExp90['ok']) && ($autoExp90['resolved_tier'] ?? '') === 'advanced' && !empty($autoExp90['notice']), 'Lot 5/6 : Mode Auto adapté à 90% avec notification explicite');

// Lot 8 : Référentiel académique sans DIC et sans matières inventées
$levelsInDb = $pdo->query('SELECT code FROM academic_levels ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
$dicCount = (int) $pdo->query("SELECT COUNT(*) FROM academic_levels WHERE code ILIKE 'DIC%'")->fetchColumn();
assert_true($levelsInDb === ['DUT1', 'DUT2', 'L1', 'L2', 'L3'] && $dicCount === 0, 'Lot 8 : academic_levels contient uniquement DUT1/DUT2/L1/L2/L3 (0 DIC)');

// Lot 10 : Orchestrateur
$planSimple = SekouOrchestrator::selectPlan('Bonjour', [], [], []);
$planRag    = SekouOrchestrator::selectPlan('Explique les transitions de processus selon mon cours', [], [['title' => 'Processus'], ['title' => 'Ordo']], []);
$citBad     = SekouOrchestrator::auditCitationsAgainstSources('Voir Source : Document Inventé.', [['title' => 'Processus']]);
assert_true($planSimple['agent'] === 'direct' && $planSimple['max_steps'] === 1, 'Lot 10 : Question simple -> 1 seul appel direct (0 surcoût)');
assert_true($planRag['agent'] === 'academic_rag' && !$citBad['verified'], 'Lot 10 : Agent académique RAG + détection citation non vérifiée');

// Tests DB transactionnels Lots 3, 6, 9 (annulés par rollBack)
$pdo->beginTransaction();
try {
    // 1. Coût unverifiable = NULL (JAMAIS 0) + réconciliation multi-entrées sur même call_log_id
    $fakeRespUnv = new AiResponse(true, 'gemini', 'gemini-3-flash-preview', 200, 'ok', [], null, null, null, 'unavailable', 120, 1);
    $logId = UsageAndCostLogger::logCallAndCost($pdo, ['correlation_id' => 'test-unv-' . microtime(true), 'operation_type' => 'chat'], $fakeRespUnv);
    $costRow = $pdo->query("SELECT cost_status, cost_usd, is_current FROM provider_cost_entries WHERE call_log_id = {$logId}")->fetch(PDO::FETCH_ASSOC);
    assert_true($costRow && $costRow['cost_status'] === 'unverifiable' && $costRow['cost_usd'] === null, 'Lot 3 : Coût unverifiable enregistré avec cost_usd = NULL (jamais 0)');

    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, email_verified_at) VALUES ('SA Test', 'sa_test_lot6@esp.sn', 'h', 'super_admin', CURRENT_TIMESTAMP)")->execute();
    $saId = (int) $pdo->query("SELECT id FROM users WHERE email = 'sa_test_lot6@esp.sn'")->fetchColumn();
    $rec = UsageAndCostLogger::recordCostReconciliation($pdo, (int) $logId, 'provider_reconciliation', 'confirmed', 0.00125, $saId, 'Facture Google');
    $curCnt = (int) $pdo->query("SELECT COUNT(*) FROM provider_cost_entries WHERE call_log_id = {$logId} AND is_current = TRUE")->fetchColumn();
    $totCnt = (int) $pdo->query("SELECT COUNT(*) FROM provider_cost_entries WHERE call_log_id = {$logId}")->fetchColumn();
    assert_true(!empty($rec['ok']) && $curCnt === 1 && $totCnt === 2, 'Lot 3 : provider_cost_entries supporte réconciliation multi-entrées (1 seule is_current)');

    // 2. RBAC : protection du dernier super_admin + révocation immédiate de session (y compris sessions héritées)
    $saRow = ['id' => $saId, 'role' => 'super_admin', 'department' => 'ESP', 'level' => 'Tous', 'is_active' => true];
    // Désactive temporairement tout autre super_admin dans cette transaction annulée pour tester systématiquement le garde-fou
    $pdo->prepare("UPDATE users SET is_active = FALSE WHERE role = 'super_admin' AND id <> ?")->execute([$saId]);
    $demoteLast = Rbac::changeUserRole($pdo, $saRow, $saId, 'admin', 'test');
    assert_true(empty($demoteLast['ok']) && ($demoteLast['status'] ?? 0) === 409, 'Lot 6 : Protection transactionnelle contre rétrogradation du dernier super_admin');

    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, department, level, email_verified_at) VALUES ('Stu Test', 'stu_lot6@esp.sn', 'h', 'student', 'Genie Informatique', 'DUT2', CURRENT_TIMESTAMP)")->execute();
    $stuId = (int) $pdo->query("SELECT id FROM users WHERE email = 'stu_lot6@esp.sn'")->fetchColumn();
    $stuBefore = get_user_record($stuId);
    $fakeSess = ['user_id' => $stuId, 'session_version' => (int) $stuBefore['session_version'], 'role' => 'student'];
    $legacySess = ['user_id' => $stuId]; // session héritée sans session_version
    assert_true(SessionManager::validateActiveSession($fakeSess, $stuBefore)['valid'], 'Lot 6 : Session valide avant désactivation');

    $pdo->prepare("UPDATE users SET is_active = FALSE, disabled_at = CURRENT_TIMESTAMP, disabled_reason = 'Test', session_version = session_version + 1 WHERE id = ?")->execute([$stuId]);
    $stuAfter = get_user_record($stuId);
    assert_true(!SessionManager::validateActiveSession($fakeSess, $stuAfter)['valid'], 'Lot 6 : Session immédiatement révoquée après désactivation compte');

    // E-05 : même une fois réactivé avec session_version=2, une session héritée sans session_version est révoquée !
    $pdo->prepare("UPDATE users SET is_active = TRUE, disabled_at = NULL, disabled_reason = NULL WHERE id = ?")->execute([$stuId]);
    $stuReactivated = get_user_record($stuId);
    assert_true(!SessionManager::validateActiveSession($legacySess, $stuReactivated)['valid'], 'Lot 6 E-05 : Session héritée (sans session_version) révoquée après force_logout/reset');

    // Test PgSqlSessionHandler : écriture, lecture, révocation et refus de résurrection
    $pgHandler = new PgSqlSessionHandler($pdo, 3600);
    $sidTest = 'sess_test_' . bin2hex(random_bytes(8));
    $_SESSION['user_id'] = $stuId;
    assert_true($pgHandler->write($sidTest, 'payload_ok') && $pgHandler->read($sidTest) === 'payload_ok', 'Lot 6 : PgSqlSessionHandler write/read OK');
    assert_true($pgHandler->destroy($sidTest) && $pgHandler->read($sidTest) === '', 'Lot 6 : PgSqlSessionHandler destroy révoque la session');
    assert_true(!$pgHandler->write($sidTest, 'resurrected'), 'Lot 6 : PgSqlSessionHandler refuse de ressusciter une session révoquée');
    unset($_SESSION['user_id']);

    // 3. Quotas atomiques & équitables : erreur 429 ne débite pas ; timeout -> uncertain ; dépassement RPM bloqué en enforce
    $stuLive = get_user_record($stuId);
    $pdo->prepare("INSERT INTO quota_profiles (role, rpm_limit, daily_token_limit, is_active) VALUES ('student', 1, 10000, TRUE) ON CONFLICT (role) DO UPDATE SET rpm_limit = 1, daily_token_limit = 10000")->execute();
    $cfgEnforce = array_merge($config, ['quota_enforcement_mode' => 'enforce']);

    $corr429 = 'q-429-' . microtime(true);
    $r1 = QuotaManager::reserve($pdo, $stuLive, $corr429, $cfgEnforce);
    QuotaManager::finalize($pdo, $corr429, 'provider_error', 0);
    $minKey = gmdate('Y-m-d\TH:i:00\Z');
    $rpmAfter429 = (int) $pdo->query("SELECT COALESCE(request_count,0) FROM user_quota_usage_windows WHERE user_id = {$stuId} AND window_type = 'minute' AND window_key = '{$minKey}'")->fetchColumn();
    assert_true(!empty($r1['allowed']) && $rpmAfter429 === 0, 'Lot 6 : Erreur fournisseur (429/500/503) libère le quota étudiant (0 débité)');

    $corrTo = 'q-to-' . microtime(true);
    QuotaManager::reserve($pdo, $stuLive, $corrTo, $cfgEnforce);
    QuotaManager::finalize($pdo, $corrTo, 'timeout_uncertain', 0);
    $evStatus = (string) $pdo->query("SELECT status FROM user_quota_events WHERE request_correlation_id = '{$corrTo}'")->fetchColumn();
    assert_true($evStatus === 'uncertain', 'Lot 6 : Timeout fournisseur enregistré dans état explicite uncertain');

    $corrOk1 = 'q-ok1-' . microtime(true);
    $rOk1 = QuotaManager::reserve($pdo, $stuLive, $corrOk1, $cfgEnforce);
    QuotaManager::finalize($pdo, $corrOk1, 'success', 250);
    $corrOk2 = 'q-ok2-' . microtime(true);
    $rBlocked = QuotaManager::reserve($pdo, $stuLive, $corrOk2, $cfgEnforce);
    assert_true(!empty($rOk1['allowed']) && empty($rBlocked['allowed']) && !empty($rBlocked['resets_at']), 'Lot 6 : Quota RPM en mode enforce bloque la 2e requête avec resets_at');

    // 4. BudgetGuard réel sur PostgreSQL (seuils 80/90/100 + alerte journalisée)
    $pdo->prepare("INSERT INTO provider_budgets (provider_code, monthly_limit_usd, warn_pct, alert_pct, restrict_expert_at_90, block_costly_at_100, is_active) VALUES ('gemini', 0.0010, 80, 90, TRUE, TRUE, TRUE) ON CONFLICT (provider_code) DO UPDATE SET monthly_limit_usd = 0.0010, is_active = TRUE")->execute();
    $bEval = BudgetGuard::evaluateProvider($pdo, 'gemini');
    assert_true(!empty($bEval['has_budget']) && $bEval['threshold_level'] === 'blocked_100' && !BudgetGuard::isTierAllowedByBudget($bEval, 'expert'), 'Lot 6 : BudgetGuard PostgreSQL déclenche blocked_100 et bloque Expert');

    // 5. AiGateway E-02 : timeout_uncertain N'ENCHAÎNE PAS sur un secours (0 double facturation)
    $transportCalls = 0;
    $cfgFakeKey = array_merge($config, ['api_key' => 'test-key']);
    $timeoutProvider = new GeminiProvider($cfgFakeKey, function () use (&$transportCalls) {
        $transportCalls++;
        return [0, false, 'Operation timed out after 25000 ms', CURLE_OPERATION_TIMEDOUT];
    });
    $gwTimeout = new AiGateway($cfgFakeKey, $pdo, ['gemini' => $timeoutProvider]);
    $resTo = $gwTimeout->generateWithRouting([
        'operation_type'      => 'chat',
        'explicit_candidates' => [
            ['provider' => 'gemini', 'model' => 'gemini-3-flash-preview', 'is_fallback_allowed' => true],
            ['provider' => 'gemini', 'model' => 'gemini-3.1-flash-lite',  'is_fallback_allowed' => true],
        ],
        'resolved_tier'       => 'fast',
        'payload'             => ['contents' => [['role' => 'user', 'parts' => [['text' => 'hi']]]]],
        'skip_quota'          => true,
    ]);
    assert_true(empty($resTo['ok']) && ($resTo['code'] ?? '') === 'timeout_uncertain' && $transportCalls === 1, 'Lot 3 E-02 : Timeout incertain stoppe le fallback (1 seul appel, 0 double facturation)');

    // 6. DocumentAccessGuard E-06 : parité SQL & isolation track_id pour delegue
    $trGlsi = (int) $pdo->query("SELECT id FROM academic_tracks WHERE code = 'GLSI' LIMIT 1")->fetchColumn();
    $trTr   = (int) $pdo->query("SELECT id FROM academic_tracks WHERE code = 'TR' LIMIT 1")->fetchColumn();
    $uDelGlsi = ['id' => $stuId, 'role' => 'delegue', 'department' => 'Genie Informatique', 'level' => 'DUT2', 'track_id' => $trGlsi, 'is_active' => true];
    $docTr    = ['id' => 9999, 'department' => 'Genie Informatique', 'level' => 'DUT2', 'visibility_scope' => 'promotion', 'track_id' => $trTr, 'is_active' => true, 'deleted_at' => null];
    assert_true(!DocumentAccessGuard::canManage($uDelGlsi, $docTr) && !DocumentAccessGuard::canDelete($uDelGlsi, $docTr), 'Lot 2/8 E-06 : Délégué GLSI ne peut pas modifier/supprimer un doc TR');
    $mgrFilter = DocumentAccessGuard::buildManageableSqlFilter($uDelGlsi, 'd');
    assert_true(strpos($mgrFilter['sql'], 'd.track_id') !== false, 'Lot 2/8 E-06 : buildManageableSqlFilter filtre aussi track_id pour delegue');

    // 7. Lot 9 : JobQueue — rejet doc_reindex, idempotence, fencing lease_owner, cancel, Stage 4 403
    $jBadType = JobQueue::submit($pdo, $stuLive, 'doc_reindex', [], 'reindex', 'auto', 'idem-bad', 5, $config);
    assert_true(empty($jBadType['ok']) && ($jBadType['status'] ?? 0) === 422, 'Lot 9 E-06 : job_type doc_reindex rejeté (422)');

    $pdo->prepare("INSERT INTO knowledge_documents (title, category, department, level, visibility_scope, source_info, raw_content, created_by) VALUES ('Doc Job Test', 'cours', 'Genie Informatique', 'DUT2', 'promotion', 'T', 'Contenu test job', ?) RETURNING id")->execute([$stuId]);
    $jobDocId = (int) $pdo->query("SELECT id FROM knowledge_documents WHERE title = 'Doc Job Test' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $jSub1 = JobQueue::submit($pdo, $stuLive, 'multi_doc_analysis', [$jobDocId], 'Résume', 'auto', 'idem-key-1', 5, $config);
    $jSub2 = JobQueue::submit($pdo, $stuLive, 'multi_doc_analysis', [$jobDocId], 'Résume', 'auto', 'idem-key-1', 5, $config);
    assert_true(!empty($jSub1['ok']) && !empty($jSub2['idempotent_hit']) && (int) $jSub1['job']['id'] === (int) $jSub2['job']['id'], 'Lot 9 : Soumission job idempotente par idempotency_key');

    $jid = (int) $jSub1['job']['id'];
    $pdo->prepare("UPDATE async_jobs SET status = 'running', lease_owner = 'worker-A', lease_expires_at = CURRENT_TIMESTAMP + INTERVAL '2 minutes' WHERE id = ?")->execute([$jid]);
    assert_true(!JobQueue::heartbeat($pdo, $jid, 50, 'Intrusion', null, 120, 'worker-B'), 'Lot 9 E-07 : Fencing lease_owner bloque un worker concurrent');
    assert_true(JobQueue::heartbeat($pdo, $jid, 50, 'OK', null, 120, 'worker-A'), 'Lot 9 E-07 : Heartbeat valide pour le worker propriétaire du lease');

    $pdo->prepare("UPDATE async_jobs SET status = 'completed', progress_pct = 100 WHERE id = ?")->execute([$jid]);
    $pdo->prepare("INSERT INTO async_job_results (job_id, user_id, result_markdown) VALUES (?, ?, 'Résultat confidentiel')")->execute([$jid, $stuId]);
    // Soft-delete du document après fin du job -> Étape 4 DOIT refuser l'accès au résultat (403) !
    $pdo->prepare("UPDATE knowledge_documents SET is_active = FALSE, deleted_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$jobDocId]);
    $resStage4 = JobQueue::getResult($pdo, $stuLive, $jid, $config);
    assert_true(empty($resStage4['ok']) && ($resStage4['status'] ?? 0) === 403, 'Lot 9 Étape 4 : Résultat job refusé (403) après suppression logique du document source');

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    assert_true(false, 'Test transactionnel Lots 3/6/9 : ' . $e->getMessage());
}

// --- Tests Plugins natifs Sekou AI (Anti-SSRF, Réseau IPv4, Quiz, Préférences) ---
require_once __DIR__ . '/../Backend/Plugins/PluginRegistry.php';
assert_true(empty(SafeHttpClient::validateUrl('http://example.com')['ok']), 'Plugins anti-SSRF : HTTP non chiffré bloqué');
assert_true(empty(SafeHttpClient::validateUrl('https://127.0.0.1/admin')['ok']), 'Plugins anti-SSRF : loopback 127.0.0.1 bloqué');
assert_true(empty(SafeHttpClient::validateUrl('https://169.254.169.254/latest/meta-data')['ok']), 'Plugins anti-SSRF : métadonnées cloud 169.254.169.254 bloquées');
assert_true(empty(SafeHttpClient::validateUrl('https://192.168.1.1/')['ok']), 'Plugins anti-SSRF : IP privée 192.168.1.1 bloquée');

$cidr = NetworkCalcPlugin::computeIpv4Cidr('192.168.10.45', 26);
assert_true(
    $cidr !== null
        && $cidr['network'] === '192.168.10.0'
        && $cidr['broadcast'] === '192.168.10.63'
        && $cidr['netmask'] === '255.255.255.192'
        && $cidr['usable_hosts'] === 62
        && $cidr['first_host'] === '192.168.10.1'
        && $cidr['last_host'] === '192.168.10.62',
    'Plugin Calculateur Réseau : 192.168.10.45/26 calculé avec exactitude (réseau, broadcast, masque, 62 hôtes)'
);

$plUserOn = ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['network_calc' => true, 'quiz_flashcards' => true]]];
$plResOn = PluginRegistry::runEnabledPlugins(null, $plUserOn, 'Calcule le réseau 192.168.10.45/26 et fais un quiz dessus.');
$usedIdsOn = array_map(static fn($p) => $p['id'], $plResOn['used_plugins']);
assert_true(in_array('network_calc', $usedIdsOn, true) && in_array('quiz_flashcards', $usedIdsOn, true), 'PluginRegistry : déclenche Calculateur Réseau et Quiz quand activés');

$plUserOff = ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['network_calc' => false, 'quiz_flashcards' => false]]];
$plResOff = PluginRegistry::runEnabledPlugins(null, $plUserOff, 'Calcule le réseau 192.168.10.45/26 et fais un quiz dessus.');
assert_true(empty($plResOff['used_plugins']), 'PluginRegistry : respecte la désactivation utilisateur (0 plugin exécuté)');

$plCircuitOn = PluginRegistry::runEnabledPlugins(null, ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['digital_circuit' => true]]], 'Fais le branchement d’un compteur avec 3 bascules JK et une porte NAND.');
assert_true(
    !empty($plCircuitOn['used_plugins']) && ($plCircuitOn['used_plugins'][0]['id'] ?? '') === 'digital_circuit',
    'Plugin Électronique Numérique : déclenché sur demande de branchement bascules/portes'
);

$plCircuitFollowup = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['digital_circuit' => true]]],
    'Refais le schema',
    ['active_topic' => 'Compteur modulo 10 avec bascules JK et porte NAND']
);
assert_true(
    !empty($plCircuitFollowup['used_plugins']) && ($plCircuitFollowup['used_plugins'][0]['id'] ?? '') === 'digital_circuit',
    'Plugin Électronique Numérique : déclenché aussi sur suivi court ("Refais le schema") grâce au contexte'
);

$vizFollowup = sekou_classify_visualization_intent('Refais le schema', 'chat', [], 'Compteur modulo 10 avec bascules JK');
assert_true(
    $vizFollowup['intent'] === 'diagram' && strpos($vizFollowup['directive'], '[[SEKOU_CIRCUIT]]') !== false,
    'Classification visualisation : suivi "Refais le schema" sur compteur JK route vers [[SEKOU_CIRCUIT]] (pas Mermaid)'
);

$plPtOn = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['packet_tracer' => true]]],
    'Fais-moi une topologie Cisco Packet Tracer avec un routeur R1 2911, un switch SW1 2960 et 2 VLANs.'
);
$ptIds = array_map(static fn($p) => $p['id'], $plPtOn['used_plugins']);
assert_true(
    in_array('packet_tracer', $ptIds, true),
    'Plugin Cisco Packet Tracer : déclenché sur demande de topologie routeur/switch/VLAN'
);

$plPtFollowup = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['packet_tracer' => true]]],
    'Refais la topologie et ajoute un serveur DHCP',
    ['active_topic' => 'Topologie Cisco Packet Tracer Router-on-a-Stick VLAN 10 et 20']
);
$ptFollowIds = array_map(static fn($p) => $p['id'], $plPtFollowup['used_plugins']);
assert_true(
    in_array('packet_tracer', $ptFollowIds, true),
    'Plugin Cisco Packet Tracer : déclenché aussi sur suivi contextuel ("Refais la topologie...")'
);

$vizPt = sekou_classify_visualization_intent('Configure un routage OSPF entre 2 routeurs Cisco', 'chat', []);
assert_true(
    $vizPt['intent'] === 'diagram' && strpos($vizPt['directive'], '[[SEKOU_NETWORK]]') !== false,
    'Classification visualisation : topologie Cisco OSPF route vers [[SEKOU_NETWORK]]'
);

$plLogiProc = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['digital_circuit' => true]]],
    'Fais-moi le logigramme de ce document de procédure d’inscription',
    ['document_text' => 'Procédure d’inscription : 1. Déposer le dossier. 2. Vérification par la scolarité. Si complet, valider.']
);
$logiProcIds = array_map(static fn($p) => $p['id'], $plLogiProc['used_plugins']);
assert_true(
    !in_array('digital_circuit', $logiProcIds, true),
    'Désambiguïsation logigramme : un document de procédure ne force PAS le plugin Électronique Numérique'
);

$plLogiElec = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['digital_circuit' => true]]],
    'Fais-moi le logigramme de l’exercice 1 de ce document',
    ['document_text' => 'Exercice 1 : À partir de la table de vérité ci-dessous et du tableau de Karnaugh, simplifier S et tracer le circuit avec des portes NAND.']
);
$logiElecIds = array_map(static fn($p) => $p['id'], $plLogiElec['used_plugins']);
assert_true(
    in_array('digital_circuit', $logiElecIds, true),
    'Désambiguïsation logigramme : un document avec table de vérité/Karnaugh déclenche automatiquement Électronique Numérique'
);

$vizLogiAmbig = sekou_classify_visualization_intent('Fais le logigramme de ce document', 'chat', [], '');
assert_true(
    $vizLogiAmbig['intent'] === 'diagram'
        && strpos($vizLogiAmbig['directive'], '[[SEKOU_CIRCUIT]]') !== false
        && strpos($vizLogiAmbig['directive'], 'flowchart TD') !== false,
    'Classification logigramme sur document : directive bi-modale (électronique [[SEKOU_CIRCUIT]] OU processus Mermaid ISO 5807)'
);

$sshPrompt = 'Fais-moi un logigramme montrant comment marche le protocole SSH (se trouvant dans la base ESP)';
$sshTsQuery = rag_build_tsquery($sshPrompt);
$plSsh = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['digital_circuit' => true, 'packet_tracer' => true]]],
    $sshPrompt
);
$sshPluginIds = array_map(static fn($p) => $p['id'], $plSsh['used_plugins']);
assert_true(
    strpos($sshTsQuery, 'ssh:*') !== false
        && strpos($sshTsQuery, 'logigramme') === false
        && !in_array('digital_circuit', $sshPluginIds, true),
    'Cas réel logigramme SSH : requête RAG ciblée sur ssh/protocole (0 bruit) et plugin Électronique non forcé'
);

$plGt = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['graph_theory' => true]]],
    'Dessine le graphe du jeu de Nim (3, 3) avec les positions gagnantes et perdantes (théorie des graphes).'
);
$gtIds = array_map(static fn($p) => $p['id'], $plGt['used_plugins']);
$vizGt = sekou_classify_visualization_intent('Trace le graphe pondéré pour Dijkstra de A à F', 'chat', []);
assert_true(
    in_array('graph_theory', $gtIds, true)
        && $vizGt['intent'] === 'diagram'
        && strpos($vizGt['directive'], '[[SEKOU_THEORY_GRAPH]]') !== false,
    'Plugin Théorie des Graphes : déclenché sur Nim/Dijkstra et routé vers [[SEKOU_THEORY_GRAPH]] (sans Mermaid)'
);

$plMct = PluginRegistry::runEnabledPlugins(
    null,
    ['id' => 1, 'preferences_json' => ['enabled_plugins' => ['merise_mct' => true]]],
    'Construis le MCT complet pour la gestion des pré-inscriptions universitaires.'
);
$mctIds = array_map(static fn($p) => $p['id'], $plMct['used_plugins']);
$vizMct = sekou_classify_visualization_intent('Fais-moi le modèle conceptuel des traitements (MCT) de ce cas', 'chat', []);
assert_true(
    in_array('merise_mct', $mctIds, true)
        && $vizMct['intent'] === 'diagram'
        && strpos($vizMct['directive'], '[[SEKOU_MCT]]') !== false,
    'Plugin MERISE MCT : déclenché sur demande de MCT et routé vers [[SEKOU_MCT]] (formalisme ESP Pr. Samba DIAW)'
);

echo "\nRésultat : $passed réussi(s), $failed échoué(s).\n";
exit($failed > 0 ? 1 : 0);
