<?php

declare(strict_types=1);

use App\Utils\Env;

return [
    'app' => [
        'name' => Env::get('APP_NAME', 'CampusFix API'),
        'env' => strtolower((string) Env::get('APP_ENV', 'local')),
        'debug' => Env::getBool('APP_DEBUG', false),
        'url' => rtrim((string) Env::get('APP_URL', 'http://campusfix-api.local'), '/'),
        'api_prefix' => '/' . trim((string) Env::get('API_PREFIX', '/api/v1'), '/'),
        'timezone' => Env::get('APP_TIMEZONE', 'Asia/Jakarta'),
    ],
    'database' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::getInt('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', 'campusfix_db'),
        'username' => Env::get('DB_USERNAME', 'root'),
        'password' => Env::get('DB_PASSWORD', ''),
        'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
    ],
    'auth' => [
        'token_secret' => Env::get('AUTH_TOKEN_SECRET', ''),
        'token_ttl_seconds' => Env::getInt('AUTH_TOKEN_TTL_SECONDS', 86400),
    ],
    'upload' => [
        'max_size_bytes' => Env::getInt('UPLOAD_MAX_SIZE_BYTES', 5242880),
        'allowed_mime_types' => Env::getArray('UPLOAD_ALLOWED_MIME_TYPES', [
            'image/jpeg',
            'image/png',
            'image/webp',
        ]),
        'base_path' => trim((string) Env::get('UPLOAD_BASE_PATH', 'storage/uploads'), '/\\'),
    ],
    'cors' => [
        'allowed_origins' => Env::getArray('CORS_ALLOWED_ORIGINS', ['*']),
    ],
];
