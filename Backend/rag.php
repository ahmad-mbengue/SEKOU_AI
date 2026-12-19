<?php
// Moteur RAG hybride natif PostgreSQL + Gemini Embeddings (recherche lexicale + sémantique + citations précises)

function rag_normalize_vector(array $vec): array {
    $normSq = 0.0;
    foreach ($vec as $v) {
        $f = (float) $v;
        $normSq += $f * $f;
    }
    if ($normSq <= 0.0) {
        return [];
    }
    $inv = 1.0 / sqrt($normSq);
    $out = [];
    foreach ($vec as $v) {
        $out[] = round(((float) $v) * $inv, 6);
    }
    return $out;
}

function rag_cosine_similarity(array $a, array $b): float {
    $n = min(count($a), count($b));
    if ($n === 0) {
        return 0.0;
    }
    $dot = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $dot += ((float) $a[$i]) * ((float) $b[$i]);
    }
    return $dot;
}

function rag_format_citation(array $row): string {
    $parts = [trim((string) ($row['title'] ?? 'Document'))];
    $page = trim((string) ($row['page_label'] ?? ''));
    $sec  = trim((string) ($row['section_title'] ?? ''));
    if ($page !== '') {
        $parts[] = $page;
    }
    if ($sec !== '') {
        $parts[] = $sec;
    }
    return implode(' — ', array_filter($parts, fn($p) => $p !== ''));
}

function rag_chunk_with_meta(string $text, int $maxChars = 900, int $overlap = 120): array {
    $normalized = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if ($normalized === '') {
        return [];
    }

    $lines = explode("\n", $normalized);
    $blocks = [];
    $curLines = [];
    $headings = []; // level => title
    $currentPage = '';
    $inCodeFence = false;

    $getSectionLabel = function (array $hd): string {
        if (empty($hd)) {
            return '';
        }
        ksort($hd);
        $vals = array_values($hd);
        if (count($vals) > 2) {
            $vals = array_slice($vals, -2);
        }
        return mb_substr(implode(' > ', $vals), 0, 250);
    };

    $flushBlock = function () use (&$curLines, &$blocks, &$headings, &$currentPage, $getSectionLabel): void {
        $txt = trim(implode("\n", $curLines));
        $curLines = [];
        if ($txt !== '') {
            $blocks[] = [
                'text'    => $txt,
                'section' => $getSectionLabel($headings),
                'page'    => $currentPage,
            ];
        }
    };

    foreach ($lines as $line) {
        $trimmed = trim($line);

        // Suivi des blocs de code ``` pour ne jamais prendre #include / # comment pour un titre
        if (preg_match('/^```/', $trimmed)) {
            $inCodeFence = !$inCodeFence;
            $curLines[] = $line;
            continue;
        }
        if ($inCodeFence) {
            $curLines[] = $line;
            continue;
        }

        // Détection des marqueurs de page / diapositive ([Page 12], --- Page 12 ---, Diapositive 3)
        if (preg_match('/^(?:---\s*)?(?:\*\*|\[)?\s*(Page|Slide|Diapositive)\s+(\d{1,4})\s*(?:\*\*|\])?(?:\s*---)?$/iu', $trimmed, $pm)) {
            $flushBlock();
            $labelKind = mb_strtolower($pm[1]) === 'slide' ? 'Page' : ucfirst(mb_strtolower($pm[1]));
            $currentPage = $labelKind . ' ' . $pm[2];
            continue;
        }
        if (preg_match('/\[(?:Page|Slide|Diapositive)\s+(\d{1,4})\]/iu', $trimmed, $pmInline)) {
            $currentPage = 'Page ' . $pmInline[1];
        }

        // Détection des titres Markdown (# titre, ## titre, ###1 titre ; exclut #include sans espace)
        if (preg_match('/^(#{2,6}|#(?=\s))(?!#)\s*(.+)$/', $trimmed, $hm)) {
            $flushBlock();
            $lvl = strlen($hm[1]);
            $hText = trim(str_replace(['**', '__', '`'], '', $hm[2]));
            if ($hText !== '') {
                $headings[$lvl] = $hText;
                foreach (array_keys($headings) as $k) {
                    if ($k > $lvl) {
                        unset($headings[$k]);
                    }
                }
            }
            $curLines[] = $line;
            continue;
        }

        // Secours pour PDF peu structurés sans # (ex: "Chapitre 3 : ...", "Article 5 : ...", "Exercice 2 : ...")
        if (mb_strlen($trimmed) <= 85 && preg_match('/^(Chapitre|Section|Article|Exercice|Partie)\s+[0-9IVX]+(?:\s*[:.\-–]\s*.+)?$/iu', $trimmed)) {
            $flushBlock();
            $cleanSec = trim(str_replace(['**', '__', '`'], '', $trimmed));
            $headings[2] = $cleanSec;
            unset($headings[3], $headings[4]);
            $curLines[] = $line;
            continue;
        }

        if ($trimmed === '') {
            $flushBlock();
            continue;
        }

        $curLines[] = $line;
    }
    $flushBlock();

    if (empty($blocks)) {
        return [];
    }

    $chunks = [];
    $bufferText = '';
    $bufferSection = '';
    $bufferPage = '';

    $pushHardSplits = function (string $longPara, string $sec, string $page) use (&$chunks, $maxChars, $overlap): void {
        $len = mb_strlen($longPara);
        $step = max(200, $maxChars - $overlap);
        for ($start = 0; $start < $len; $start += $step) {
            $slice = trim(mb_substr($longPara, $start, $maxChars));
            if ($slice !== '') {
                $chunks[] = [
                    'content'       => $slice,
                    'section_title' => $sec,
                    'page_label'    => $page,
                ];
            }
            if ($start + $maxChars >= $len) {
                break;
            }
        }
    };

    foreach ($blocks as $blk) {
        $para = $blk['text'];
        $sec  = $blk['section'];
        $page = $blk['page'];

        if (mb_strlen($para) > $maxChars) {
            if ($bufferText !== '') {
                $chunks[] = [
                    'content'       => $bufferText,
                    'section_title' => $bufferSection,
                    'page_label'    => $bufferPage,
                ];
                $bufferText = '';
            }
            $pushHardSplits($para, $sec, $page);
            continue;
        }

        $candidate = $bufferText === '' ? $para : ($bufferText . "\n\n" . $para);
        $samePage = ($bufferPage === $page) || ($bufferPage === '');
        $isBufferOnlyHeader = mb_strlen($bufferText) < 120 && strpos($bufferText, "\n") === false;
        $canMergeSmallSection = $samePage && $isBufferOnlyHeader && mb_strlen($candidate) <= $maxChars;
        $sameScope = ($bufferText === '')
            || ($sec === $bufferSection && $samePage)
            || ($bufferSection === '' && $samePage)
            || $canMergeSmallSection;

        if ($sameScope && mb_strlen($candidate) <= $maxChars) {
            $bufferText = $candidate;
            if ($sec !== '' && ($bufferSection === '' || $isBufferOnlyHeader || mb_strlen($para) > mb_strlen($bufferText) / 2)) {
                $bufferSection = $sec;
            }
            if ($bufferPage === '' && $page !== '') {
                $bufferPage = $page;
            }
        } else {
            if ($bufferText !== '') {
                $chunks[] = [
                    'content'       => $bufferText,
                    'section_title' => $bufferSection,
                    'page_label'    => $bufferPage,
                ];
            }
            $bufferText    = $para;
            $bufferSection = $sec;
            $bufferPage    = $page;
        }
    }

    if ($bufferText !== '') {
        $chunks[] = [
            'content'       => $bufferText,
            'section_title' => $bufferSection,
            'page_label'    => $bufferPage,
        ];
    }

    return $chunks;
}

function rag_chunk_text(string $text, int $maxChars = 900, int $overlap = 120): array {
    return array_map(fn($c) => $c['content'], rag_chunk_with_meta($text, $maxChars, $overlap));
}

function rag_embed_texts(array $texts, string $taskType = 'RETRIEVAL_DOCUMENT', ?array $cfg = null): array {
    global $config;
    $c = $cfg ?? $config ?? [];
    $apiKey = trim((string) ($c['api_key'] ?? ''));
    if ($apiKey === '' || empty($texts)) {
        return ['model' => '', 'vectors' => []];
    }

    $dims  = max(128, min(3072, (int) ($c['embedding_dims'] ?? 768)));
    $model = trim((string) ($c['embedding_model'] ?? 'gemini-embedding-001')) ?: 'gemini-embedding-001';

    $postEmbed = function (string $url, array $payload) use ($apiKey): array {
        for ($try = 0; $try < 3; $try++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 35,
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER     => [
                    'content-type: application/json',
                    'x-goog-api-key: ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]);
            $res  = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200) {
                return [200, json_decode((string) $res, true)];
            }
            if (!in_array($code, [0, 429, 500, 503], true) || $try === 2) {
                return [$code, json_decode((string) $res, true)];
            }
            $wait = 2 * ($try + 1);
            if ($code === 429 && is_string($res) && preg_match('/retry\s+in\s+([\d.]+)s/i', $res, $rm)) {
                $wait = max($wait, min(62, (int) ceil((float) $rm[1]) + 1));
            } elseif ($code === 429 && PHP_SAPI === 'cli') {
                $wait = 20 * ($try + 1);
            }
            set_time_limit(max(90, $wait + 30));
            sleep($wait);
        }
        return [0, null];
    };

    if (count($texts) === 1) {
        [$code, $decoded] = $postEmbed(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent",
            [
                'content'              => ['parts' => [['text' => (string) $texts[0]]]],
                'taskType'             => $taskType,
                'outputDimensionality' => $dims,
            ]
        );
        if ($code === 200 && !empty($decoded['embedding']['values'])) {
            return [
                'model'   => $model,
                'vectors' => [rag_normalize_vector($decoded['embedding']['values'])],
            ];
        }
        return ['model' => '', 'vectors' => []];
    }

    $allVectors = [];
    $batches = array_chunk($texts, 15);
    foreach ($batches as $bIdx => $batch) {
        if ($bIdx > 0) {
            usleep(250000);
        }
        $requests = [];
        foreach ($batch as $txt) {
            $requests[] = [
                'model'                => "models/{$model}",
                'content'              => ['parts' => [['text' => (string) $txt]]],
                'taskType'             => $taskType,
                'outputDimensionality' => $dims,
            ];
        }
        [$code, $decoded] = $postEmbed(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:batchEmbedContents",
            ['requests' => $requests]
        );
        $embs = $decoded['embeddings'] ?? [];
        if ($code !== 200 || count($embs) !== count($batch)) {
            error_log("Embedding batch error ($model HTTP $code)");
            return ['model' => '', 'vectors' => []];
        }
        foreach ($embs as $e) {
            $allVectors[] = rag_normalize_vector($e['values'] ?? []);
        }
    }

    return ['model' => $model, 'vectors' => $allVectors];
}

function rag_normalize_query(string $question): string {
    $norm = mb_strtolower(trim($question));
    $norm = preg_replace('/\s+/u', ' ', $norm) ?? $norm;
    $norm = preg_replace('/[?!.\s]+$/u', '', $norm) ?? $norm;
    return trim($norm);
}

function rag_embed_query(string $question, ?array $cfg = null, bool $usePersistentCache = true): array {
    static $memo = [];
    global $config;
    $c = $cfg ?? $config ?? [];
    $model = trim((string) ($c['embedding_model'] ?? 'gemini-embedding-001')) ?: 'gemini-embedding-001';
    $dims  = max(128, min(3072, (int) ($c['embedding_dims'] ?? 768)));
    $normQ = rag_normalize_query($question);
    if ($normQ === '') {
        return ['model' => $model, 'vector' => [], 'cached' => false];
    }

    $cacheKey = hash('sha256', $model . '|' . $dims . '|' . $normQ);
    if (isset($memo[$cacheKey])) {
        return $memo[$cacheKey] + ['cached' => true];
    }

    // 1. Vérification du cache persistant PostgreSQL
    if ($usePersistentCache) {
        try {
            $st = db()->prepare(
                'SELECT embedding::text AS emb_json
                 FROM query_embeddings_cache
                 WHERE cache_key = ? AND embedding_model = ? AND expires_at > CURRENT_TIMESTAMP'
            );
            $st->execute([$cacheKey, $model]);
            $embJson = $st->fetchColumn();
            if (is_string($embJson) && $embJson !== '') {
                $vec = json_decode($embJson, true);
                if (is_array($vec) && !empty($vec)) {
                    db()->prepare('UPDATE query_embeddings_cache SET hit_count = hit_count + 1 WHERE cache_key = ?')
                        ->execute([$cacheKey]);
                    $memo[$cacheKey] = ['model' => $model, 'vector' => $vec];
                    return ['model' => $model, 'vector' => $vec, 'cached' => true];
                }
            }
        } catch (Throwable $e) {
            // La table peut ne pas encore exister avant migration : on poursuit sans bloquer
        }
    }

    // 2. Appel Gemini Embeddings si absent du cache
    $res = rag_embed_texts([$question], 'RETRIEVAL_QUERY', $c);
    $vec = $res['vectors'][0] ?? [];
    $usedModel = $res['model'] ?: $model;

    if (!empty($vec) && $usePersistentCache) {
        try {
            $ins = db()->prepare(
                "INSERT INTO query_embeddings_cache (cache_key, embedding_model, question_norm, embedding, expires_at)
                 VALUES (?, ?, ?, ?::jsonb, CURRENT_TIMESTAMP + INTERVAL '30 days')
                 ON CONFLICT (cache_key) DO UPDATE SET
                    embedding = EXCLUDED.embedding,
                    created_at = CURRENT_TIMESTAMP,
                    expires_at = EXCLUDED.expires_at"
            );
            $ins->execute([$cacheKey, $usedModel, mb_substr($normQ, 0, 500), json_encode($vec)]);
            if (random_int(1, 50) === 1) {
                db()->exec('DELETE FROM query_embeddings_cache WHERE expires_at <= CURRENT_TIMESTAMP');
            }
        } catch (Throwable $e) {
            error_log('Query embedding cache write ignored: ' . $e->getMessage());
        }
    }

    $memo[$cacheKey] = ['model' => $usedModel, 'vector' => $vec];
    return ['model' => $usedModel, 'vector' => $vec, 'cached' => false];
}

function rag_build_tsquery(string $question): string {
    static $stopwords = [
        'le', 'la', 'les', 'de', 'des', 'du', 'un', 'une', 'et', 'ou', 'est', 'sont',
        'quel', 'quelle', 'quels', 'quelles', 'comment', 'pourquoi', 'quand', 'combien',
        'pour', 'dans', 'sur', 'avec', 'sans', 'par', 'que', 'qui', 'quoi', 'au', 'aux',
        'ce', 'cet', 'cette', 'ces', 'mon', 'ma', 'mes', 'ton', 'ta', 'tes', 'son', 'sa',
        'ses', 'notre', 'nos', 'votre', 'vos', 'il', 'elle', 'on', 'je', 'tu', 'nous',
        'vous', 'ils', 'elles', 'ai', 'as', 'ont', 'etre', 'avoir', 'faire', 'plus',
        'moins', 'estce', 'peut', 'peux', 'faut', 'dois', 'doit', 'y', 'en', 'ne', 'pas',
        'bonjour', 'salut', 'sekou', 'stp', 'svp', 'merci', 'moi', 'toi',
        'brievement', 'brièvement', 'rapidement', 'simplement', 'clairement',
        'oui', 'ouais', 'non', 'ok', 'okay', 'daccord', 'bien', 'sur',
        'continue', 'continuez', 'developpe', 'approfondis', 'explique', 'detaille',
        'exemple', 'exemples', 'exercice', 'exercices', 'simple', 'simplement',
        'debut', 'compris', 'reprends', 'suite', 'premier', 'premiere',
        'deuxieme', 'second', 'seconde', 'deux', 'ensuite', 'apres',
    ];

    $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $terms = [];
    foreach ($words as $w) {
        if (mb_strlen($w) < 2 || in_array($w, $stopwords, true)) {
            continue;
        }
        $terms[$w] = $w . ':*';
        if (count($terms) >= 12) {
            break;
        }
    }

    return implode(' | ', array_values($terms));
}

function rag_extract_query_tokens(string $question): array {
    $ts = rag_build_tsquery($question);
    if ($ts === '') {
        return [];
    }
    return array_map(fn($p) => rtrim(trim($p), ':*'), explode(' | ', $ts));
}

function rag_search_lexical(
    string $question,
    string $department = 'Genie Informatique',
    string $level = '2A',
    int $limit = 15
): array {
    $safeLimit = max(1, min(30, $limit));
    $tsQuery = rag_build_tsquery($question);
    if ($tsQuery === '') {
        return [];
    }

    try {
        $sql = "
            WITH q AS (SELECT to_tsquery('french', ?) AS query)
            SELECT
                c.id AS chunk_id,
                d.id AS document_id,
                d.title,
                d.category,
                d.department,
                d.level,
                d.source_info,
                c.chunk_index,
                c.section_title,
                c.page_label,
                c.content,
                ts_rank_cd(
                    setweight(to_tsvector('french', d.title || ' ' || d.category || ' ' || c.section_title), 'A')
                    || setweight(to_tsvector('french', c.content), 'B'),
                    q.query
                ) AS lexical_score
            FROM knowledge_chunks c
            JOIN knowledge_documents d ON d.id = c.document_id
            CROSS JOIN q
            WHERE d.is_active = TRUE
              AND (d.department = ? OR d.department = 'ESP')
              AND (d.level = ? OR d.level = 'Tous')
              AND (
                  to_tsvector('french', d.title || ' ' || d.category || ' ' || c.section_title || ' ' || c.content) @@ q.query
              )
            ORDER BY lexical_score DESC, d.updated_at DESC, c.chunk_index ASC
            LIMIT ?
        ";
        $st = db()->prepare($sql);
        $st->execute([$tsQuery, $department, $level, $safeLimit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('RAG lexical fallback: ' . $e->getMessage());
        return [];
    }
}

function rag_search_semantic(
    string $question,
    string $department = 'Genie Informatique',
    string $level = '2A',
    int $limit = 15,
    float $minSim = 0.58
): array {
    $qData = rag_embed_query($question);
    $qVec  = $qData['vector'] ?? [];
    $qMod  = $qData['model'] ?? '';
    if (empty($qVec) || $qMod === '') {
        return [];
    }

    try {
        $sql = "
            SELECT
                c.id AS chunk_id,
                d.id AS document_id,
                d.title,
                d.category,
                d.department,
                d.level,
                d.source_info,
                c.chunk_index,
                c.section_title,
                c.page_label,
                c.content,
                c.embedding::text AS embedding_json
            FROM knowledge_chunks c
            JOIN knowledge_documents d ON d.id = c.document_id
            WHERE d.is_active = TRUE
              AND c.embedding IS NOT NULL
              AND c.embedding_model = ?
              AND (d.department = ? OR d.department = 'ESP')
              AND (d.level = ? OR d.level = 'Tous')
        ";
        $st = db()->prepare($sql);
        $st->execute([$qMod, $department, $level]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('RAG semantic fallback: ' . $e->getMessage());
        return [];
    }

    $scored = [];
    foreach ($rows as $row) {
        $vec = json_decode((string) ($row['embedding_json'] ?? ''), true);
        unset($row['embedding_json']);
        if (!is_array($vec) || empty($vec)) {
            continue;
        }
        $sim = rag_cosine_similarity($qVec, $vec);
        if ($sim >= $minSim) {
            $row['vector_score'] = round($sim, 6);
            $scored[] = $row;
        }
    }

    usort($scored, fn($a, $b) => $b['vector_score'] <=> $a['vector_score']);
    return array_slice($scored, 0, max(1, min(30, $limit)));
}

function rag_search(
    string $question,
    string $department = 'Genie Informatique',
    string $level = '2A',
    int $limit = 5,
    string $mode = 'hybrid'
): array {
    $safeLimit = max(1, min(10, $limit));

    if ($mode === 'lexical') {
        $lex = rag_search_lexical($question, $department, $level, $safeLimit);
        foreach ($lex as &$r) {
            $r['score'] = (float) ($r['lexical_score'] ?? 0);
            $r['citation'] = rag_format_citation($r);
        }
        return $lex;
    }

    if ($mode === 'semantic') {
        $sem = rag_search_semantic($question, $department, $level, $safeLimit, 0.58);
        foreach ($sem as &$r) {
            $r['score'] = (float) ($r['vector_score'] ?? 0);
            $r['citation'] = rag_format_citation($r);
        }
        return $sem;
    }

    // Mode hybride : fusion RRF (Reciprocal Rank Fusion) lexical + sémantique
    $lexHits = rag_search_lexical($question, $department, $level, 18);
    $semHits = rag_search_semantic($question, $department, $level, 18, 0.63);

    if (empty($lexHits) && empty($semHits)) {
        return [];
    }

    $candidates = [];
    foreach ($lexHits as $rank => $row) {
        $cid = (int) $row['chunk_id'];
        $candidates[$cid] = $row + [
            'lex_rank'     => $rank + 1,
            'sem_rank'     => null,
            'vector_score' => 0.0,
        ];
    }

    foreach ($semHits as $rank => $row) {
        $cid = (int) $row['chunk_id'];
        if (isset($candidates[$cid])) {
            $candidates[$cid]['sem_rank'] = $rank + 1;
            $candidates[$cid]['vector_score'] = (float) $row['vector_score'];
        } else {
            $candidates[$cid] = $row + [
                'lex_rank'      => null,
                'sem_rank'      => $rank + 1,
                'lexical_score' => 0.0,
            ];
        }
    }

    // Filtrage de pertinence minimale pour éviter d'injecter des documents sans rapport
    $queryTokens = rag_extract_query_tokens($question);
    $tokenCount  = count($queryTokens);
    $candidates = array_filter($candidates, function ($cand) use ($queryTokens, $tokenCount) {
        $hasLex = $cand['lex_rank'] !== null;
        $hasSem = $cand['sem_rank'] !== null;
        if ($hasLex && $hasSem) {
            return true;
        }
        if ($hasLex) {
            if ((float) ($cand['lexical_score'] ?? 0.0) < 0.015) {
                return false;
            }
            // Si la requête contient >= 2 termes significatifs mais aucune similarité sémantique,
            // exige qu'au moins 2 termes distincts apparaissent dans le chunk/titre (évite les faux positifs sur un seul mot générique)
            if ($tokenCount >= 2) {
                $haystack = mb_strtolower(
                    ($cand['title'] ?? '') . ' ' . ($cand['section_title'] ?? '') . ' ' . ($cand['content'] ?? '')
                );
                $matched = 0;
                foreach ($queryTokens as $tk) {
                    $stem = mb_strlen($tk) > 5 ? mb_substr($tk, 0, -1) : $tk;
                    if (mb_strpos($haystack, $stem) !== false) {
                        $matched++;
                    }
                }
                return $matched >= 2;
            }
            return true;
        }
        return (float) ($cand['vector_score'] ?? 0.0) >= 0.66;
    });

    if (empty($candidates)) {
        return [];
    }

    $k = 60.0;
    foreach ($candidates as &$cand) {
        $rrfLex = $cand['lex_rank'] !== null ? (0.48 / ($k + $cand['lex_rank'])) : 0.0;
        $rrfSem = $cand['sem_rank'] !== null ? (0.52 / ($k + $cand['sem_rank'])) : 0.0;
        $lexBonus = min(0.006, ((float) ($cand['lexical_score'] ?? 0.0)) * 0.01);
        $simBonus = ((float) ($cand['vector_score'] ?? 0.0)) * 0.008;
        $cand['score'] = round($rrfLex + $rrfSem + $lexBonus + $simBonus, 6);
        $cand['citation'] = rag_format_citation($cand);
    }
    unset($cand);

    $list = array_values($candidates);
    usort($list, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($list, 0, $safeLimit);
}

function rag_save_document(
    string $title,
    string $category,
    string $department,
    string $level,
    string $sourceInfo,
    string $content,
    int $userId
): array {
    $chunks = rag_chunk_with_meta($content);
    if (empty($chunks)) {
        fail(400, 'Le contenu du document est vide.');
    }

    // Calcul des embeddings en amont de la transaction DB (préfixés par titre + section)
    $textsToEmbed = array_map(function ($ch) use ($title) {
        $header = "Document : {$title}";
        if ($ch['section_title'] !== '') {
            $header .= " — Section : {$ch['section_title']}";
        }
        if ($ch['page_label'] !== '') {
            $header .= " ({$ch['page_label']})";
        }
        return $header . "\n" . $ch['content'];
    }, $chunks);
    $embResult = rag_embed_texts($textsToEmbed, 'RETRIEVAL_DOCUMENT');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'INSERT INTO knowledge_documents (title, category, department, level, source_info, raw_content, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             RETURNING id'
        );
        $st->execute([
            mb_substr($title, 0, 180),
            mb_substr($category, 0, 60),
            mb_substr($department, 0, 80),
            mb_substr($level, 0, 20),
            mb_substr($sourceInfo, 0, 255),
            $content,
            $userId,
        ]);
        $docId = (int) $st->fetchColumn();

        $insChunk = $pdo->prepare(
            'INSERT INTO knowledge_chunks (document_id, chunk_index, section_title, page_label, content, embedding, embedding_model)
             VALUES (?, ?, ?, ?, ?, ?::jsonb, ?)'
        );
        foreach ($chunks as $idx => $ch) {
            $vec = $embResult['vectors'][$idx] ?? null;
            $insChunk->execute([
                $docId,
                $idx,
                mb_substr($ch['section_title'], 0, 255),
                mb_substr($ch['page_label'], 0, 40),
                $ch['content'],
                !empty($vec) ? json_encode($vec) : null,
                !empty($vec) ? $embResult['model'] : '',
            ]);
        }
        $pdo->commit();
        return [
            'id'              => $docId,
            'chunk_count'     => count($chunks),
            'embedded_count'  => count($embResult['vectors']),
            'embedding_model' => $embResult['model'],
        ];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function rag_reindex_all(bool $forceRechunk = false): array {
    $pdo = db();
    $docs = $pdo->query(
        'SELECT id, title, raw_content FROM knowledge_documents WHERE is_active = TRUE ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $updatedDocs = 0;
    $embeddedChunks = 0;
    $modelUsed = '';

    foreach ($docs as $doc) {
        $docId = (int) $doc['id'];
        $title = (string) $doc['title'];

        if ($forceRechunk) {
            $chunks = rag_chunk_with_meta((string) $doc['raw_content']);
            if (empty($chunks)) {
                continue;
            }
            $textsToEmbed = array_map(function ($ch) use ($title) {
                $header = "Document : {$title}";
                if ($ch['section_title'] !== '') $header .= " — Section : {$ch['section_title']}";
                if ($ch['page_label'] !== '') $header .= " ({$ch['page_label']})";
                return $header . "\n" . $ch['content'];
            }, $chunks);
            $embResult = rag_embed_texts($textsToEmbed, 'RETRIEVAL_DOCUMENT');
            if ($embResult['model'] !== '') {
                $modelUsed = $embResult['model'];
            }

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM knowledge_chunks WHERE document_id = ?')->execute([$docId]);
            $ins = $pdo->prepare(
                'INSERT INTO knowledge_chunks (document_id, chunk_index, section_title, page_label, content, embedding, embedding_model)
                 VALUES (?, ?, ?, ?, ?, ?::jsonb, ?)'
            );
            foreach ($chunks as $idx => $ch) {
                $vec = $embResult['vectors'][$idx] ?? null;
                $ins->execute([
                    $docId,
                    $idx,
                    mb_substr($ch['section_title'], 0, 255),
                    mb_substr($ch['page_label'], 0, 40),
                    $ch['content'],
                    !empty($vec) ? json_encode($vec) : null,
                    !empty($vec) ? $embResult['model'] : '',
                ]);
                if (!empty($vec)) {
                    $embeddedChunks++;
                }
            }
            $pdo->commit();
            $updatedDocs++;
        } else {
            $missing = $pdo->prepare(
                'SELECT id, section_title, page_label, content FROM knowledge_chunks WHERE document_id = ? AND embedding IS NULL ORDER BY chunk_index ASC'
            );
            $missing->execute([$docId]);
            $rows = $missing->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) {
                continue;
            }
            $textsToEmbed = array_map(function ($r) use ($title) {
                $header = "Document : {$title}";
                if (!empty($r['section_title'])) $header .= " — Section : {$r['section_title']}";
                if (!empty($r['page_label'])) $header .= " ({$r['page_label']})";
                return $header . "\n" . $r['content'];
            }, $rows);
            $embResult = rag_embed_texts($textsToEmbed, 'RETRIEVAL_DOCUMENT');
            if (empty($embResult['vectors'])) {
                continue;
            }
            $modelUsed = $embResult['model'];
            $upd = $pdo->prepare('UPDATE knowledge_chunks SET embedding = ?::jsonb, embedding_model = ? WHERE id = ?');
            foreach ($rows as $idx => $r) {
                if (!empty($embResult['vectors'][$idx])) {
                    $upd->execute([json_encode($embResult['vectors'][$idx]), $embResult['model'], (int) $r['id']]);
                    $embeddedChunks++;
                }
            }
            $updatedDocs++;
        }
    }

    return [
        'documents_updated' => $updatedDocs,
        'chunks_embedded'   => $embeddedChunks,
        'embedding_model'   => $modelUsed,
    ];
}
