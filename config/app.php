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
        'jwt_secret' => trim((string) Env::get('JWT_SECRET', '')) !== ''
            ? trim((string) Env::get('JWT_SECRET', ''))
            : (string) Env::get('AUTH_TOKEN_SECRET', ''),
        'jwt_algorithm' => strtoupper(trim((string) Env::get('JWT_ALGORITHM', 'HS256'))),
        'jwt_issuer' => trim((string) Env::get('JWT_ISSUER', rtrim((string) Env::get('APP_URL', 'http://campusfix-api.local'), '/'))),
        'jwt_audience' => trim((string) Env::get('JWT_AUDIENCE', 'campusfix-client')),
        'access_token_ttl_seconds' => Env::getInt('JWT_ACCESS_TTL_SECONDS', 900),
        'refresh_token_ttl_seconds' => Env::getInt('REFRESH_TOKEN_TTL_SECONDS', 604800),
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
