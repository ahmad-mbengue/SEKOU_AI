<?php
// Chargement optionnel d'un fichier .env à la racine s'il existe
$envFile = __DIR__ . '/../.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (strpos($line, '=') !== false) {
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if (!isset($_ENV[$k]) && getenv($k) === false) {
                putenv("$k=$v");
                $_ENV[$k] = $v;
            }
        }
    }
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$cookieSecureEnv = getenv('COOKIE_SECURE');

$dbUrl = getenv('DATABASE_URL');
$dbParts = ($dbUrl !== false && $dbUrl !== '') ? parse_url($dbUrl) : [];

return [
    'api_key'        => getenv('GEMINI_API_KEY') ?: '', 
    'allowed_origin' => getenv('ALLOWED_ORIGIN') ?: 'http://localhost:5500,http://127.0.0.1:5500', // origines frontend autorisées (séparées par des virgules)
    'model'                => getenv('GEMINI_MODEL') ?: 'gemini-3.8-flash',   // Modèle Google AI Studio actif
    'fallback_model'       => getenv('GEMINI_FALLBACK_MODEL') ?: 'gemini-3.1-flash-lite', // Modèle de secours
    'embedding_model'      => getenv('GEMINI_EMBEDDING_MODEL') ?: 'gemini-embedding-001',   // Modèle d'embeddings RAG (rapide et fiable en français)
    'embedding_dims'       => (int) (getenv('GEMINI_EMBEDDING_DIMS') ?: 768),             // Dimension compatible pgvector(768)
    'image_model'          => getenv('GEMINI_IMAGE_MODEL') ?: 'gemini-3.1-flash-image',   // Modèle d'image Gemini (si facturation active)
    'hf_api_key'           => getenv('HF_API_KEY') ?: '', // Clé optionnelle Hugging Face pour images photoréalistes gratuites
    'hf_image_model'       => getenv('HF_IMAGE_MODEL') ?: 'black-forest-labs/FLUX.1-schnell',
    'pollinations_api_key' => getenv('POLLINATIONS_API_KEY') ?: '', // Clé optionnelle Pollinations (supprime limite 45s et débloque HD)
    'use_search'     => filter_var(getenv('USE_SEARCH') ?: false, FILTER_VALIDATE_BOOLEAN),
    'debug'          => filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOLEAN),
    'admin_emails'   => array_values(array_filter(array_map(
        fn($e) => strtolower(trim($e)),
        explode(',', (string) (getenv('ADMIN_EMAILS') ?: ''))
    ))),
    'esp_department' => getenv('ESP_DEPARTMENT') ?: 'Genie Informatique',
    'esp_level'      => getenv('ESP_LEVEL') ?: '2A',
    'cookie_secure'   => $cookieSecureEnv !== false && $cookieSecureEnv !== ''
        ? filter_var($cookieSecureEnv, FILTER_VALIDATE_BOOLEAN)
        : $isHttps, // true automatiquement en HTTPS (Render), false en HTTP local
    'cookie_samesite' => getenv('COOKIE_SAMESITE') ?: 'Lax', // 'None' uniquement si frontend et backend sont sur des domaines différents
    'mail' => [
        'driver'     => getenv('MAIL_DRIVER') ?: 'log',  // 'log' = logs/mail.log ; 'brevo' = vrais emails
        'api_key'    => getenv('BREVO_API_KEY') ?: '',
        'from_email' => getenv('BREVO_FROM_EMAIL') ?: '',
        'from_name'  => getenv('BREVO_FROM_NAME') ?: 'Sekou',
    ],
    'db' => [
        'host' => getenv('DB_HOST') ?: ($dbParts['host'] ?? '127.0.0.1'),
        'port' => (int) (getenv('DB_PORT') ?: ($dbParts['port'] ?? 5432)),
        'name' => getenv('DB_NAME') ?: (isset($dbParts['path']) ? ltrim($dbParts['path'], '/') : 'assistant_ia'),
        'user' => getenv('DB_USER') ?: (isset($dbParts['user']) ? urldecode($dbParts['user']) : 'postgres'),
        'pass' => getenv('DB_PASS') ?: (isset($dbParts['pass']) ? urldecode($dbParts['pass']) : ''),
    ],
];
