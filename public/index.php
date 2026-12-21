<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Controllers\ApiController;
use App\Controllers\AuthController;
use App\Controllers\WebController;
use App\Core\AuditLogger;
use App\Core\Database;
use App\Services\AiAssistantService;
use App\Services\CariService;
use App\Services\DashboardService;
use App\Services\DemoRequestService;
use App\Services\ExcelImportService;
use App\Services\OrderWorkflowService;
use App\Services\StockService;
use App\Services\TcmbService;
use App\Services\UblTrGenerator;

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config['db']);

// Auto-run migrations on fresh SQLite if needed
$hasUsersTable = $db->driver() === 'sqlite'
    ? (bool)$db->fetchOne("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")
    : true;
if (!$hasUsersTable) {
    require __DIR__ . '/../migrations/migrate.php';
}

$audit = new AuditLogger($db);
$tcmb = new TcmbService($db, $config);
$stock = new StockService($db, $audit);
$cari = new CariService($db, $audit, $tcmb);
$orders = new OrderWorkflowService($db, $audit, $stock, $cari);
$dashboard = new DashboardService($db, $cari, $stock);
$importer = new ExcelImportService($db, $audit, $tcmb);
$ubl = new UblTrGenerator($db, $config);
$ai = new AiAssistantService($db, $config);
$demoRequests = new DemoRequestService($db, $audit, $config);
$auth = new AuthController($db, $audit, $config);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Serve static assets cleanly when using PHP built-in server
if (php_sapi_name() === 'cli-server' && str_starts_with($uriPath, '/assets/')) {
    $file = __DIR__ . $uriPath;
    if (is_file($file)) {
        if (str_ends_with($file, '.css')) {
            header('Content-Type: text/css; charset=utf-8');
        } elseif (str_ends_with($file, '.js')) {
            header('Content-Type: application/javascript; charset=utf-8');
        }
        readfile($file);
        exit;
    }
}

if (str_starts_with($uriPath, '/api/')) {
    $api = new ApiController($db, $audit, $auth, $cari, $stock, $orders, $demoRequests, $config);
    $api->handle($method, $uriPath);
}

$web = new WebController($db, $audit, $auth, $cari, $stock, $orders, $dashboard, $importer, $tcmb, $ubl, $ai, $demoRequests, $config);
$web->handle($method, $uriPath);
