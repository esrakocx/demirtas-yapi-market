<?php

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('format_money')) {
    function format_money(float $amount, string $currency = 'TRY'): string
    {
        $symbol = match (strtoupper($currency)) {
            'EUR', '€' => '€',
            default => '₺',
        };
        return number_format($amount, 2, ',', '.') . ' ' . $symbol;
    }
}

if (!function_exists('today_iso')) {
    function today_iso(): string
    {
        return date('Y-m-d');
    }
}
