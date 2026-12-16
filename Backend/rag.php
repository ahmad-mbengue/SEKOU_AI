<?php
// Moteur RAG natif PostgreSQL (découpage + recherche plein texte français sans extension externe)

function rag_chunk_text(string $text, int $maxChars = 900, int $overlap = 120): array {
    $normalized = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if ($normalized === '') {
        return [];
    }

    $paragraphs = preg_split("/\n{2,}/", $normalized) ?: [$normalized];
    $chunks = [];
    $buffer = '';

    $pushHardSplits = function (string $longPara) use (&$chunks, $maxChars, $overlap): void {
        $len = mb_strlen($longPara);
        $step = max(200, $maxChars - $overlap);
        for ($start = 0; $start < $len; $start += $step) {
            $slice = trim(mb_substr($longPara, $start, $maxChars));
            if ($slice !== '') {
                $chunks[] = $slice;
            }
            if ($start + $maxChars >= $len) {
                break;
            }
        }
    };

    foreach ($paragraphs as $para) {
        $para = trim($para);
        if ($para === '') {
            continue;
        }
        if (mb_strlen($para) > $maxChars) {
            if ($buffer !== '') {
                $chunks[] = $buffer;
                $buffer = '';
            }
            $pushHardSplits($para);
            continue;
        }

        $candidate = $buffer === '' ? $para : ($buffer . "\n\n" . $para);
        if (mb_strlen($candidate) <= $maxChars) {
            $buffer = $candidate;
        } else {
            $chunks[] = $buffer;
            $buffer = $para;
        }
    }

    if ($buffer !== '') {
        $chunks[] = $buffer;
    }

    return $chunks;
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
        'bonjour', 'salut', 'sekou', 'stp', 'merci',
    ];

    $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $terms = [];
    foreach ($words as $w) {
        if (mb_strlen($w) < 2 || in_array($w, $stopwords, true)) {
            continue;
        }
        // Préfixe :* utile pour trouver "rattrapage" avec "rattrapages", etc.
        $terms[$w] = $w . ':*';
        if (count($terms) >= 12) {
            break;
        }
    }

    return implode(' | ', array_values($terms));
}

function rag_search(
    string $question,
    string $department = 'Genie Informatique',
    string $level = '2A',
    int $limit = 5
): array {
    $safeLimit = max(1, min(10, $limit));
    $tsQuery = rag_build_tsquery($question);
    if ($tsQuery === '') {
        return [];
    }

    try {
        $sql = "
            WITH q AS (SELECT to_tsquery('french', ?) AS query)
            SELECT
                d.id AS document_id,
                d.title,
                d.category,
                d.department,
                d.level,
                d.source_info,
                c.chunk_index,
                c.content,
                ts_rank_cd(
                    setweight(to_tsvector('french', d.title || ' ' || d.category), 'A')
                    || setweight(to_tsvector('french', c.content), 'B'),
                    q.query
                ) AS score
            FROM knowledge_chunks c
            JOIN knowledge_documents d ON d.id = c.document_id
            CROSS JOIN q
            WHERE d.is_active = TRUE
              AND (d.department = ? OR d.department = 'ESP')
              AND (d.level = ? OR d.level = 'Tous')
              AND (
                  to_tsvector('french', d.title || ' ' || d.category || ' ' || c.content) @@ q.query
              )
            ORDER BY score DESC, d.updated_at DESC, c.chunk_index ASC
            LIMIT ?
        ";
        $st = db()->prepare($sql);
        $st->execute([$tsQuery, $department, $level, $safeLimit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('RAG search fallback: ' . $e->getMessage());
        return [];
    }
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
    $chunks = rag_chunk_text($content);
    if (empty($chunks)) {
        fail(400, 'Le contenu du document est vide.');
    }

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
            'INSERT INTO knowledge_chunks (document_id, chunk_index, content) VALUES (?, ?, ?)'
        );
        foreach ($chunks as $idx => $chunkText) {
            $insChunk->execute([$docId, $idx, $chunkText]);
        }
        $pdo->commit();
        return ['id' => $docId, 'chunk_count' => count($chunks)];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
