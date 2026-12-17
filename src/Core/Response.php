<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function redirect(string $url): never
    {
        header('Location: ' . $url);
        exit;
    }

    public static function render(string $view, array $data = [], ?array $user = null): void
    {
        extract($data, EXTR_SKIP);
        $currentUser = $user;
        $viewsDir = __DIR__ . '/../../views';
        ob_start();
        require $viewsDir . '/' . $view . '.php';
        $content = ob_get_clean();

        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        require $viewsDir . '/layout.php';
    }
}
