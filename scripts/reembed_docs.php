<?php
// Ré-indexe les documents RAG existants avec sections/pages et embeddings Gemini
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/../Backend/bootstrap.php';
require __DIR__ . '/../Backend/rag.php';

$force = in_array('--force', $argv ?? [], true);
$t0 = microtime(true);
$res = rag_reindex_all($force);
$ms = (int) round((microtime(true) - $t0) * 1000);

echo "Ré-indexation terminée ({$ms} ms) :\n";
echo "  Documents mis à jour : {$res['documents_updated']}\n";
echo "  Morceaux vectorisés  : {$res['chunks_embedded']}\n";
echo "  Modèle d'embeddings  : {$res['embedding_model']}\n";
