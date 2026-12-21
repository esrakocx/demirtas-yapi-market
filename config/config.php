<?php

declare(strict_types=1);

return [
    'app_name' => 'Demirtaş Yapı Market — Ön Muhasebe & Saha Satış',
    'env' => getenv('APP_ENV') ?: 'local',
    'debug' => (getenv('APP_DEBUG') ?: '1') === '1',
    'secret_key' => getenv('APP_SECRET') ?: 'demirtas-dev-secret-key-change-in-prod-2026',
    'db' => [
        // 'mysql' or 'sqlite'
        'driver' => getenv('DB_DRIVER') ?: 'sqlite',
        'sqlite_path' => getenv('DB_SQLITE_PATH') ?: __DIR__ . '/../storage/database.sqlite',
        'mysql' => [
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int)(getenv('DB_PORT') ?: 3306),
            'database' => getenv('DB_NAME') ?: 'demirtas_yapi',
            'username' => getenv('DB_USER') ?: 'root',
            'password' => getenv('DB_PASS') ?: '',
            'charset' => 'utf8mb4',
        ],
    ],
    'tcmb' => [
        'url' => 'https://www.tcmb.gov.tr/kurlar/today.xml',
        'fallback_eur_rate' => 38.5000,
    ],
    'llm' => [
        // Optional free-tier Gemini or OpenAI-compatible API key; falls back to built-in deterministic NL-SQL engine if empty.
        'provider' => getenv('LLM_PROVIDER') ?: 'gemini',
        'api_key' => getenv('LLM_API_KEY') ?: '',
        'model' => getenv('LLM_MODEL') ?: 'gemini-2.0-flash',
    ],
    'demo_notify' => [
        // Optional email notification when a demo request is submitted from the marketing site.
        // Can also be set/changed from the Patron panel at /demo-talepleri.
        'email' => getenv('DEMO_NOTIFY_EMAIL') ?: '',
        'from_email' => getenv('MAIL_FROM') ?: 'bildirim@santiyeakis.com.tr',
        'resend_api_key' => getenv('RESEND_API_KEY') ?: '',
    ],
    'company' => [
        'title' => 'DEMİRTAŞ YAPI MARKET İNŞAAT MALZEMELERİ TİC. LTD. ŞTİ.',
        'vkn' => '1234567890',
        'tax_office' => 'Sivas Kale Vergi Dairesi',
        'address' => 'Organize Sanayi Bölgesi 2. Cadde No:14, Merkez / Sivas',
        'city' => 'Sivas',
        'country' => 'Türkiye',
        'phone' => '+90 346 221 00 00',
        'email' => 'muhasebe@demirtasyapi.com',
        'mersis' => '0123456789000011',
    ],
];
