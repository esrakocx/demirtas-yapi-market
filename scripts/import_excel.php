<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Services\ExcelImportService;
use App\Services\TcmbService;

$filePath = $argv[1] ?? null;
if (!$filePath || !is_file($filePath)) {
    fwrite(STDERR, "Kullanım: php scripts/import_excel.php <dosya.xlsx>\n");
    exit(1);
}

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config['db']);
$audit = new AuditLogger($db);
$tcmb = new TcmbService($db, $config);
$importer = new ExcelImportService($db, $audit, $tcmb);

$systemUser = $db->fetchOne("SELECT * FROM users WHERE role = 'patron' LIMIT 1")
    ?? ['id' => 1, 'username' => 'cli', 'role' => 'patron'];

$result = $importer->importFromFile($filePath, basename($filePath), $systemUser);
echo json_encode($result['stats'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
