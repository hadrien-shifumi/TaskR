<?php

/**
 * Fake OpenAI-compatible embeddings endpoint for the image smoke test
 * (see smoke-test-image.sh): answers POST …/embeddings with one
 * fixed-dimension vector per input, so the embedded queue worker can
 * process VectorizeKnowledgePage jobs without any external provider.
 *
 * The dimension (8) must match KNOWLEDGE_EMBEDDINGS_DIMENSIONS in the
 * smoke stack's .env — the client refuses vectors of another size.
 */
$payload = json_decode((string) file_get_contents('php://input'), true) ?? [];
$inputs = $payload['input'] ?? [''];
$inputs = is_array($inputs) ? array_values($inputs) : [$inputs];

$dimensions = 8;
$data = [];
foreach ($inputs as $index => $input) {
    $data[] = ['embedding' => array_fill(0, $dimensions, 0.1), 'index' => $index];
}

header('Content-Type: application/json');
echo json_encode(['data' => $data, 'model' => 'fake', 'object' => 'list']);
