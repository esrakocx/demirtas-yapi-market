<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Core\Database;
use App\Core\Security;

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config['db']);
$db->migrate(__DIR__);

// Seed default warehouses (Merkez + OSB)
$warehouses = [
    ['code' => 'MERKEZ', 'name' => 'Merkez Depo', 'address' => 'Sivas Merkez Sanayi'],
    ['code' => 'OSB', 'name' => 'Organize Sanayi Depo', 'address' => 'Sivas Organize Sanayi Bölgesi'],
];

foreach ($warehouses as $wh) {
    $exists = $db->fetchOne('SELECT id FROM warehouses WHERE code = :code', [':code' => $wh['code']]);
    if (!$exists) {
        $db->insert(
            'INSERT INTO warehouses (code, name, address) VALUES (:code, :name, :address)',
            [':code' => $wh['code'], ':name' => $wh['name'], ':address' => $wh['address']]
        );
    }
}

// Seed default users (1 per role + sales reps matching Excel)
$users = [
    ['username' => 'patron', 'full_name' => 'Kemal Demirtaş (Patron)', 'role' => 'patron', 'pass' => 'Patron123!'],
    ['username' => 'muhasebe', 'full_name' => 'Ayşe Kaya (Muhasebe)', 'role' => 'muhasebe', 'pass' => 'Muhasebe123!'],
    ['username' => 'depo', 'full_name' => 'Hasan Demir (Depo Sorumlusu)', 'role' => 'depo', 'pass' => 'Depo123!'],
    ['username' => 'satisci', 'full_name' => 'Emre Doğan (Saha Satış)', 'role' => 'satisci', 'pass' => 'Satis123!'],
    ['username' => 'mehmet', 'full_name' => 'Mehmet Kaya (Saha Satış)', 'role' => 'satisci', 'pass' => 'Satis123!'],
    ['username' => 'ahmet', 'full_name' => 'Ahmet Yılmaz (Saha Satış)', 'role' => 'satisci', 'pass' => 'Satis123!'],
    ['username' => 'serkan', 'full_name' => 'Serkan Öztürk (Saha Satış)', 'role' => 'satisci', 'pass' => 'Satis123!'],
    ['username' => 'hakan', 'full_name' => 'Hakan Bey (Ayrıldı)', 'role' => 'satisci', 'pass' => 'Satis123!', 'active' => 0],
];

foreach ($users as $u) {
    $exists = $db->fetchOne('SELECT id FROM users WHERE username = :u', [':u' => $u['username']]);
    if (!$exists) {
        $db->insert(
            'INSERT INTO users (username, full_name, role, password_hash, is_active) VALUES (:u, :fn, :r, :ph, :act)',
            [
                ':u' => $u['username'],
                ':fn' => $u['full_name'],
                ':r' => $u['role'],
                ':ph' => Security::hashPassword($u['pass']),
                ':act' => $u['active'] ?? 1,
            ]
        );
    }
}

// Seed initial EUR fallback rate if none exists
$rateExists = $db->fetchOne("SELECT id FROM exchange_rates WHERE currency = 'EUR' LIMIT 1");
if (!$rateExists) {
    $fallback = (float)$config['tcmb']['fallback_eur_rate'];
    $db->insert(
        "INSERT INTO exchange_rates (currency, rate_date, forex_buying, forex_selling, source) VALUES ('EUR', :d, :b, :s, 'SEED_FALLBACK')",
        [
            ':d' => date('Y-m-d'),
            ':b' => round($fallback - 0.15, 4),
            ':s' => $fallback,
        ]
    );
}

// The migration file is also included during the first web request on a new
// SQLite volume. Never write to the response in that case: output prevents
// session cookies and redirects from being sent.
if (PHP_SAPI === 'cli') {
    echo "Migration and seed completed successfully.\n";
}
