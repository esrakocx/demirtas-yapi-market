<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Rbac;
use App\Core\Security;
use App\Domain\AgingCalculator;
use App\Domain\TaxAndDiscountCalculator;
use App\Domain\UnitConverter;
use App\Services\AiAssistantService;
use App\Services\CariService;
use App\Services\DashboardService;
use App\Services\DemoRequestService;
use App\Services\ExcelImportService;
use App\Services\OrderWorkflowService;
use App\Services\PdfGenerator;
use App\Services\StockService;
use App\Services\TcmbService;
use App\Services\UblTrGenerator;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
}

function assertSameFloat(float $expected, float $actual, string $msg = ''): void
{
    if (abs($expected - $actual) > 0.005) {
        throw new RuntimeException("{$msg} Beklenen: {$expected}, Gerçek: {$actual}");
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function assertThrows(callable $fn, string $msg = 'Expected exception was not thrown'): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($msg);
}

function createMemoryDb(): Database
{
    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => ':memory:']);
    $db->migrate(__DIR__ . '/../migrations');
    $db->insert("INSERT INTO warehouses (code, name) VALUES ('MERKEZ', 'Merkez Depo')");
    $db->insert("INSERT INTO warehouses (code, name) VALUES ('OSB', 'OSB Depo')");
    $db->insert("INSERT INTO users (username, full_name, role, password_hash) VALUES ('patron', 'Patron', 'patron', 'x')");
    $db->insert("INSERT INTO users (username, full_name, role, password_hash) VALUES ('satisci', 'Satışçı', 'satisci', 'x')");
    return $db;
}

/**
 * Helper to create a real minimal .xlsx file for end-to-end ZipArchive + SimpleXML testing.
 */
function buildTestXlsx(string $path, array $carilerRows, array $urunlerRows): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create test xlsx');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Cariler" sheetId="1" r:id="rId1"/>
    <sheet name="Ürünler" sheetId="2" r:id="rId2"/>
  </sheets>
</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
</Relationships>');

    $toSheetXml = static function (array $rows): string {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rIdx => $row) {
            $rNum = $rIdx + 1;
            $xml .= '<row r="' . $rNum . '">';
            foreach ($row as $cIdx => $val) {
                $colLetter = '';
                $n = $cIdx;
                while ($n >= 0) {
                    $colLetter = chr(($n % 26) + 65) . $colLetter;
                    $n = intdiv($n, 26) - 1;
                }
                $esc = htmlspecialchars((string)$val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<c r="' . $colLetter . $rNum . '" t="inlineStr"><is><t>' . $esc . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData></worksheet>';
        return $xml;
    };

    $zip->addFromString('xl/worksheets/sheet1.xml', $toSheetXml($carilerRows));
    $zip->addFromString('xl/worksheets/sheet2.xml', $toSheetXml($urunlerRows));
    $zip->close();
}

// 1. Mixed VAT + Line & General Discount Tests
test('KDV ve iskonto: satır iskontosu + genel iskonto + karışık %20/%10/%1 KDV', function (): void {
    $res = TaxAndDiscountCalculator::calculate([
        // 10 * 100 = 1000, %10 satır isk = 900 -> %10 genel isk (90) -> matrah 810, %20 KDV = 162
        ['quantity' => 10, 'unit_price' => 100.0, 'line_discount_pct' => 10.0, 'vat_rate' => 20.0],
        // 5 * 200 = 1000, %0 satır isk = 1000 -> %10 genel isk (100) -> matrah 900, %10 KDV = 90
        ['quantity' => 5, 'unit_price' => 200.0, 'line_discount_pct' => 0.0, 'vat_rate' => 10.0],
        // 100 * 10 = 1000, %0 satır isk = 1000 -> %10 genel isk (100) -> matrah 900, %1 KDV = 9
        ['quantity' => 100, 'unit_price' => 10.0, 'line_discount_pct' => 0.0, 'vat_rate' => 1.0],
    ], 10.0);

    assertSameFloat(3000.00, $res['ara_toplam'], 'Ara toplam');
    assertSameFloat(100.00, $res['satir_iskonto_toplam'], 'Satır iskonto');
    assertSameFloat(290.00, $res['genel_iskonto_toplam'], 'Genel iskonto');
    assertSameFloat(2610.00, $res['kdv_matrahi'], 'KDV matrahı');
    assertSameFloat(261.00, $res['kdv_toplam'], 'KDV toplamı (162 + 90 + 9)');
    assertSameFloat(2871.00, $res['genel_toplam'], 'Genel toplam');
    assertTrue(count($res['vat_breakdown']) === 3, '3 ayrı KDV grubu olmalı');
});

test('KDV ve iskonto: kuruş yuvarlama farkı genel iskonto ile birebir tutmalı', function (): void {
    $res = TaxAndDiscountCalculator::calculate([
        ['quantity' => 3, 'unit_price' => 33.33, 'line_discount_pct' => 0, 'vat_rate' => 20],
        ['quantity' => 3, 'unit_price' => 33.33, 'line_discount_pct' => 0, 'vat_rate' => 10],
        ['quantity' => 3, 'unit_price' => 33.33, 'line_discount_pct' => 0, 'vat_rate' => 1],
    ], 7.5);

    $sumShares = array_sum(array_map(static fn($l) => $l['general_discount_share'], $res['lines']));
    assertSameFloat($res['genel_iskonto_toplam'], round($sumShares, 2), 'Oransal dağıtım toplamı');
    assertSameFloat(round($res['kdv_matrahi'] + $res['kdv_toplam'], 2), $res['genel_toplam'], 'Matrah + KDV = Genel Toplam');
});

// 2. Unit Conversion Tests
test('Birim dönüşümleri: torba <-> kg, ton <-> kg, kutu <-> m2', function (): void {
    // 1 torba = 50 kg
    assertSameFloat(2.0, UnitConverter::toBaseQuantity(100, 'KG', 'TORBA', 'KG', 50), '100 kg = 2 torba');
    assertSameFloat(20.0, UnitConverter::toBaseQuantity(1, 'TON', 'TORBA', 'KG', 50), '1 ton = 20 torba (50 kg)');
    assertSameFloat(500.0, UnitConverter::fromBaseQuantity(10, 'KG', 'TORBA', 'KG', 50), '10 torba = 500 kg');

    // İnşaat demiri: baz KG, 1 ton = 1000 kg
    assertSameFloat(2500.0, UnitConverter::toBaseQuantity(2.5, 'TON', 'KG', 'TON', 1000), '2.5 ton = 2500 kg');
    assertSameFloat(0.75, UnitConverter::fromBaseQuantity(750, 'TON', 'KG', 'TON', 1000), '750 kg = 0.75 ton');

    // Seramik: baz M2, 1 kutu = 1.44 m2
    assertSameFloat(14.4, UnitConverter::toBaseQuantity(10, 'KUTU', 'M2', 'KUTU', 1.44), '10 kutu = 14.4 m2');
});

// 3. Aging Calculator Tests
test('Yaşlandırma raporu: FIFO tahsilat mahsubu ve 0-30/31-60/61-90/90+ dilimleri', function (): void {
    $aging = AgingCalculator::calculate([
        ['islem_tarihi' => '2026-01-01', 'vade_tarihi' => '2026-01-15', 'borc_try' => 1000.0, 'alacak_try' => 0.0], // 120+ gün
        ['islem_tarihi' => '2026-03-01', 'vade_tarihi' => '2026-03-10', 'borc_try' => 2000.0, 'alacak_try' => 0.0], // 61-90 gün
        ['islem_tarihi' => '2026-04-01', 'vade_tarihi' => '2026-04-15', 'borc_try' => 1500.0, 'alacak_try' => 0.0], // 31-60 gün
        ['islem_tarihi' => '2026-05-01', 'vade_tarihi' => '2026-05-20', 'borc_try' => 3000.0, 'alacak_try' => 0.0], // 0-30 gün
        ['islem_tarihi' => '2026-05-10', 'vade_tarihi' => '2026-06-20', 'borc_try' => 500.0, 'alacak_try' => 0.0],  // vadesi gelmemiş
        ['islem_tarihi' => '2026-05-15', 'vade_tarihi' => '2026-05-15', 'borc_try' => 0.0, 'alacak_try' => 1500.0], // 1000 + 500 FIFO kapanır
    ], '2026-06-01');

    assertSameFloat(0.0, $aging['90_plus'], 'İlk fatura FIFO ile kapandı');
    assertSameFloat(1500.0, $aging['61_90'], '61-90 dilimi');
    assertSameFloat(1500.0, $aging['31_60'], '31-60 dilimi');
    assertSameFloat(3000.0, $aging['0_30'], '0-30 dilimi');
    assertSameFloat(500.0, $aging['vadesi_gelmemis'], 'Vadesi gelmemiş');
    assertSameFloat(6500.0, $aging['toplam_acik_alacak'], 'Toplam açık alacak');
});

// 4. Stock Movements, Transfer & Historical Stock Tests
test('Stok: depolar arası transfer ve geriye dönük tarihli stok sorgusu', function (): void {
    $db = createMemoryDb();
    $audit = new AuditLogger($db);
    $stock = new StockService($db, $audit);
    $patron = $db->fetchOne("SELECT * FROM users WHERE username = 'patron'");

    $pid = $db->insert("INSERT INTO urunler (stok_kodu, urun_adi, birim, satis_fiyati, kdv_orani, kritik_stok) VALUES ('CMN-1', 'Çimento 50 kg', 'TORBA', 300, 20, 50)");
    $stock->recordMovement($pid, 1, 'acilis', 200, 240, null, null, 'Açılış', (int)$patron['id'], '2026-01-01 10:00:00');
    $stock->recordMovement($pid, 1, 'satis', -40, 240, null, null, 'Ocak satış', (int)$patron['id'], '2026-01-15 10:00:00');

    assertSameFloat(200.0, $stock->getStockAtDate($pid, 1, '2026-01-10'), '10 Ocak stoku 200 olmalı');
    assertSameFloat(160.0, $stock->getStockAtDate($pid, 1, '2026-01-20'), '20 Ocak stoku 160 olmalı');

    $stock->transferBetweenWarehouses($pid, 1, 2, 60, 'OSB sevk', $patron);
    assertSameFloat(100.0, $stock->getCurrentStock($pid, 1), 'Merkez stok 100 olmalı');
    assertSameFloat(60.0, $stock->getCurrentStock($pid, 2), 'OSB stok 60 olmalı');

    assertThrows(fn() => $stock->transferBetweenWarehouses($pid, 1, 2, 500, 'Fazla', $patron), 'Yetersiz stok transferi reddedilmeli');
});

// 5. Order -> Risk Limit -> Partial Dispatch -> Invoice (No Double Stock Deduction) -> Cheque & Cash Flow
test('Sipariş -> Risk Onayı -> Kısmi Sevk -> Fatura -> Tahsilat/Çek akışı', function (): void {
    $db = createMemoryDb();
    $audit = new AuditLogger($db);
    $tcmb = new TcmbService($db, ['tcmb' => ['fallback_eur_rate' => 38.5]]);
    $stock = new StockService($db, $audit);
    $cari = new CariService($db, $audit, $tcmb);
    $wf = new OrderWorkflowService($db, $audit, $stock, $cari);
    $dash = new DashboardService($db, $cari, $stock);

    $patron = $db->fetchOne("SELECT * FROM users WHERE username = 'patron'");
    $satisci = $db->fetchOne("SELECT * FROM users WHERE username = 'satisci'");

    $cid = $db->insert("INSERT INTO cariler (cari_kodu, unvan, tipi, risk_limiti, durum) VALUES ('120.01.001', 'Test İnşaat', 'musteri', 10000, 'aktif')");
    $blockedId = $db->insert("INSERT INTO cariler (cari_kodu, unvan, tipi, risk_limiti, durum) VALUES ('120.01.002', 'Konkordato Firma', 'musteri', 50000, 'konkordato')");
    $pid = $db->insert("INSERT INTO urunler (stok_kodu, urun_adi, birim, alis_fiyati, satis_fiyati, kdv_orani) VALUES ('CMN-1', 'Çimento 50kg', 'TORBA', 150, 200, 20)");
    $stock->recordMovement($pid, 1, 'acilis', 500, 150, null, null, 'Açılış', (int)$patron['id']);

    // Konkordato customer must be blocked
    assertThrows(fn() => $wf->createOrder([
        'cari_id' => $blockedId, 'warehouse_id' => 1,
        'lines' => [['urun_id' => $pid, 'miktar' => 10, 'birim' => 'TORBA']],
    ], $satisci, 'mobil'), 'Konkordato cari sipariş açamamalı');

    // 100 torba * 200 TL * 1.20 KDV = 24,000 TL (> 10,000 risk limit) -> patron_onayi_bekliyor
    $res1 = $wf->createOrder([
        'client_uuid' => 'mobile-uuid-123',
        'cari_id' => $cid,
        'warehouse_id' => 1,
        'lines' => [['urun_id' => $pid, 'miktar' => 100, 'birim' => 'TORBA']],
    ], $satisci, 'mobil');

    assertTrue($res1['order']['durum'] === 'patron_onayi_bekliyor', 'Risk limiti aşımında patron onayına düşmeli');

    // Idempotent duplicate mobile sync check
    $resDup = $wf->createOrder([
        'client_uuid' => 'mobile-uuid-123',
        'cari_id' => $cid,
        'warehouse_id' => 1,
        'lines' => [['urun_id' => $pid, 'miktar' => 100, 'birim' => 'TORBA']],
    ], $satisci, 'mobil');
    assertTrue($resDup['duplicate_skipped'] === true, 'Aynı client_uuid ikinci kez sipariş oluşturmamalı');

    // Satisci cannot approve own risk override
    assertThrows(fn() => $wf->decideRiskApproval((int)$res1['order']['id'], true, $satisci), 'Satışçı risk onayı verememeli');

    // Patron approves
    $wf->decideRiskApproval((int)$res1['order']['id'], true, $patron);

    // Partial dispatch: 60 today, 40 later
    $orderLines = $db->fetchAll('SELECT * FROM siparis_satirlari WHERE siparis_id = :id', [':id' => (int)$res1['order']['id']]);
    $lineId = (int)$orderLines[0]['id'];
    $irs1 = $wf->createDispatch((int)$res1['order']['id'], [$lineId => 60], $patron);
    assertSameFloat(440.0, $stock->getCurrentStock($pid, 1), '60 sevk sonrası stok 440 olmalı');

    $orderAfter1 = $db->fetchOne('SELECT durum FROM siparisler WHERE id = :id', [':id' => (int)$res1['order']['id']]);
    assertTrue($orderAfter1['durum'] === 'kismi_sevk', 'Durum kismi_sevk olmalı');

    // Invoice dispatch 1 -> must NOT deduct stock again!
    $wf->createInvoiceFromDispatch($irs1, $patron, date('Y-m-d'), date('Y-m-d', strtotime('+10 days')));
    assertSameFloat(440.0, $stock->getCurrentStock($pid, 1), 'İrsaliyeden faturada stok ikinci kez düşmemeli!');

    // Customer balance should be 60 * 200 * 1.20 = 14,400 TL
    $riskSummary = $cari->getRiskSummary($cid);
    assertSameFloat(14400.0, $riskSummary['bakiye_try'], 'Fatura sonrası cari bakiye 14.400 TL olmalı');

    // Record cheque collection of 4,400 TL maturing in +15 days
    $wf->recordCollection([
        'cari_id' => $cid,
        'yontem' => 'cek',
        'tutar' => 4400,
        'cek_no' => 'CHK-999',
        'banka' => 'Ziraat',
        'vade_tarihi' => date('Y-m-d', strtotime('+15 days')),
    ], $patron);

    $forecast = $dash->get30DayCashFlowForecast(date('Y-m-d'));
    assertSameFloat(4400.0, $forecast['total_cheque_inflow'], '30 günlük çek tahsilat beklentisi');
    assertSameFloat(10000.0, $forecast['total_invoice_inflow'], '30 günlük açık fatura beklentisi');
    assertSameFloat(14400.0, $forecast['total_expected_inflow'], 'Toplam 30 günlük nakit beklentisi');
});

// 6. Excel Dirty-Data Import & Idempotency Tests
test('Excel aktarımı: kirli veri temizliği, gerekçeli rapor ve idempotent tekrar çalıştırma', function (): void {
    $db = createMemoryDb();
    $audit = new AuditLogger($db);
    $tcmb = new TcmbService($db, ['tcmb' => ['fallback_eur_rate' => 38.5]]);
    $importer = new ExcelImportService($db, $audit, $tcmb);
    $patron = $db->fetchOne("SELECT * FROM users WHERE username = 'patron'");

    $tmpXlsx = sys_get_temp_dir() . '/demirtas_test_' . uniqid() . '.xlsx';
    $cariler = [
        ['Cari Kodu', 'Ünvan', 'Tipi', 'VKN / TCKN', 'Vergi Dairesi', 'Telefon', 'E-posta', 'İl', 'İlçe', 'Risk Limiti', 'Açılış Bakiyesi', 'B/A', 'Döviz', 'Son İşlem Tarihi', 'Satışçı', 'Not'],
        ['120.01.001', 'Temiz İnşaat A.Ş.', 'Müşteri', '1234567890', 'Kale', '05321112233', 'info@temiz.com', 'Sivas', 'Merkez', '100.000', '50.000,00', 'B', 'TL', '15.12.2025', 'Emre Doğan', ''],
        ['120.01.002', 'Bozuk Veri Ltd.', 'M', '123456789', 'Site', '055544', 'bozuk@@mail.com', 'sivas', 'Merkez', '25 bin', '4.500 (ödeme sözü var)', 'B', '₺', '31.02.2025', 'E. Doğan', 'Konkordato ilan etti, mal verme!'],
        ['120.01.003', 'Soru İşaretli A.Ş.', 'M', '9988776655', 'Kale', '05331112233', '', 'Sivas', 'Merkez', 'limitsiz', '?', 'B', 'TL', '10.12.2025', '', ''],
        ['', 'Temiz İnşaat (eski kayıt)', 'Müşteri', '1234567890', 'Kale', '05321112233', '', 'Sivas', 'Merkez', '100.000', '1000', 'B', 'TL', '01.01.2024', '', 'mükerrer?'],
    ];
    $urunler = [
        ['Stok Kodu', 'Ürün Adı', 'Kategori', 'Birim', 'Birim Çevrim', 'Alış Fiyatı', 'Satış Fiyatı', 'KDV', 'Merkez Depo', 'OSB Depo', 'Kritik Stok', 'Barkod', 'Tedarikçi'],
        ['CMN-0001', 'Çimento 50 kg', 'Çimento', 'TORBA', '1 torba = 50 kg', '245', '310,00', '%20', '100', '50', '20', '8690000000001', 'Doğan'],
        ['', 'KDV Dahil Ürün', 'İnşaat Demiri', 'kg', '1 ton = 1000 kg', '20', '24 KDV dahil', '20', '-15', 'yok', '10', '8,60E+12', 'Kara'],
        ['BOY-99', 'Eski Boya (KULLANMA - SATIŞTAN KALKTI)', 'Boya', 'Kova', '', '100', 'sorulacak', '%18', '10', '0', '5', '8690000000001', ''],
    ];
    buildTestXlsx($tmpXlsx, $cariler, $urunler);

    $res1 = $importer->importFromFile($tmpXlsx, 'test.xlsx', $patron);
    assertTrue($res1['stats']['cariler']['aktarildi'] === 1, '1 temiz cari');
    assertTrue($res1['stats']['cariler']['duzeltildi'] === 1, '1 düzeltilmiş cari (konkordato + tarih + bakiye notu)');
    assertTrue($res1['stats']['cariler']['aktarilamadi'] === 2, '2 aktarılamayan (? bakiye ve mükerrer VKN)');
    assertTrue($res1['stats']['urunler']['aktarilamadi'] === 0, 'Tüm ürünler temiz/düzeltilerek aktarıldı');

    // Verify KDV dahil stripping (24 / 1.20 = 20.00) and konkordato status
    $konkordatoCari = $db->fetchOne("SELECT durum, risk_limiti FROM cariler WHERE cari_kodu = '120.01.002'");
    assertTrue($konkordatoCari['durum'] === 'konkordato', 'Konkordato notundan durum işaretlenmeli');
    assertSameFloat(25000.0, (float)$konkordatoCari['risk_limiti'], '25 bin risk limiti çevrilmeli');

    $kdvDahilUrun = $db->fetchOne("SELECT satis_fiyati, barkod FROM urunler WHERE urun_adi = 'KDV Dahil Ürün'");
    assertSameFloat(20.0, (float)$kdvDahilUrun['satis_fiyati'], '24 KDV dahil -> 20 net olmalı');
    assertTrue($kdvDahilUrun['barkod'] === null, '8,60E+12 bozuk barkod temizlenmeli');

    // Run second time -> must be 100% idempotent
    $res2 = $importer->importFromFile($tmpXlsx, 'test.xlsx', $patron);
    assertTrue($res2['stats']['cariler']['aktarildi'] === 0 && $res2['stats']['cariler']['zaten_mevcut'] === 2, 'İkinci çalıştırmada cariler çoğalmamalı');
    assertTrue($res2['stats']['urunler']['aktarildi'] === 0 && $res2['stats']['urunler']['zaten_mevcut'] === 3, 'İkinci çalıştırmada ürünler çoğalmamalı');
    @unlink($tmpXlsx);
});

// 7. UBL-TR 1.2 XML, PDF & Read-Only AI Assistant Security Tests
test('UBL-TR 1.2 XML, PDF Ekstre ve Salt-Okunur Yapay Zekâ SQL Koruması', function (): void {
    $db = createMemoryDb();
    $audit = new AuditLogger($db);
    $tcmb = new TcmbService($db, ['tcmb' => ['fallback_eur_rate' => 38.5]]);
    $stock = new StockService($db, $audit);
    $cari = new CariService($db, $audit, $tcmb);
    $wf = new OrderWorkflowService($db, $audit, $stock, $cari);
    $config = require __DIR__ . '/../config/config.php';
    $ubl = new UblTrGenerator($db, $config);

    $patron = $db->fetchOne("SELECT * FROM users WHERE username = 'patron'");
    $cid = $db->insert("INSERT INTO cariler (cari_kodu, unvan, tipi, vkn_tckn, vergi_dairesi) VALUES ('120.01.500', 'Alıcı Ltd.', 'musteri', '1111111111', 'Kale')");
    $pid = $db->insert("INSERT INTO urunler (stok_kodu, urun_adi, birim, satis_fiyati, kdv_orani) VALUES ('HRD-1', 'Vida', 'KUTU', 100, 20)");
    $stock->recordMovement($pid, 1, 'acilis', 50, 70);

    $fid = $wf->createDirectInvoice([
        'cari_id' => $cid, 'warehouse_id' => 1, 'genel_iskonto_orani' => 5,
        'lines' => [['urun_id' => $pid, 'miktar' => 2, 'birim' => 'KUTU', 'satir_iskonto_orani' => 10]],
    ], $patron);

    $xml = $ubl->generateInvoiceXml($fid);
    $dom = new DOMDocument();
    assertTrue($dom->loadXML($xml), 'Üretilen UBL-TR XML geçerli XML olmalı');
    assertTrue(str_contains($xml, '<cbc:CustomizationID>TR1.2</cbc:CustomizationID>'), 'TR1.2 etiketi içermeli');
    assertTrue(str_contains($xml, '<cbc:TaxTypeCode>0015</cbc:TaxTypeCode>'), 'KDV kodu 0015 içermeli');

    $pdf = PdfGenerator::generateCariStatement($cari->getStatement($cid), $config['company']);
    assertTrue(str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '%%EOF'), 'Geçerli PDF 1.4 üretilmeli');

    // AI Assistant Read-Only SQL Guard
    assertThrows(fn() => AiAssistantService::assertReadOnlySql('DELETE FROM cariler'), 'DELETE engellenmeli');
    assertThrows(fn() => AiAssistantService::assertReadOnlySql('UPDATE urunler SET satis_fiyati = 1'), 'UPDATE engellenmeli');
    assertThrows(fn() => AiAssistantService::assertReadOnlySql('SELECT 1; DROP TABLE users'), 'Stacked SQL engellenmeli');

    $ai = new AiAssistantService($db, $config);
    $aiRes = $ai->ask('Bu ay en çok borcu olan 5 müşteri kim?');
    assertTrue(count($aiRes['rows']) === 1 && $aiRes['rows'][0]['cari_kodu'] === '120.01.500', 'Asistan borçlu müşteriyi doğru döndürmeli');

    // RBAC check
    assertTrue(Rbac::can('patron', 'assistant.query') === true, 'Patron asistana erişebilmeli');
    assertTrue(Rbac::can('satisci', 'assistant.query') === false, 'Satışçı asistana erişememeli');
    assertTrue(Rbac::can('depo', 'fatura.create') === false, 'Depo fatura kesememeli');
});

test('Demo talepleri: kayıt, e-posta doğrulama, opsiyonel bildirim ayarı ve durum güncelleme', function (): void {
    $db = createMemoryDb();
    $audit = new AuditLogger($db);
    $config = require __DIR__ . '/../config/config.php';
    $svc = new DemoRequestService($db, $audit, $config);
    $patron = $db->fetchOne("SELECT * FROM users WHERE username = 'patron'");

    // Invalid email must fail
    assertThrows(fn() => $svc->create([
        'firma' => 'Test Yapı',
        'yetkili' => 'Ali',
        'telefon' => '05321112233',
        'eposta' => 'gecersiz-eposta',
        'il' => 'Sivas',
    ]), 'Geçersiz e-posta reddedilmeli');

    // Save without notify email (email optional)
    $saved = $svc->create([
        'firma' => 'Anadolu Yapı Market',
        'yetkili' => 'Ayşe Yılmaz',
        'telefon' => '0532 555 44 33',
        'eposta' => 'ayse@anadoluyapi.com',
        'il' => 'Sivas',
    ], '127.0.0.1', 'https://santiyeakis-esrakocx.fly.dev');

    assertTrue((int)$saved['id'] > 0, 'Demo talebi DB tablosuna kaydedilmeli');
    assertTrue((int)$saved['email_sent'] === 0, 'Bildirim e-postası boşken e-posta gönderilmemeli');
    assertTrue($saved['durum'] === 'yeni', 'Başlangıç durumu yeni olmalı');

    $svc->updateStatus((int)$saved['id'], 'arandi', $patron);
    $list = $svc->listAll();
    assertTrue(count($list) === 1 && $list[0]['durum'] === 'arandi', 'Durum arandi olarak güncellenmeli');

    $svc->saveNotifyEmail('satis@demirtasyapi.com', $patron);
    assertTrue($svc->getNotifyEmail() === 'satis@demirtasyapi.com', 'Bildirim e-postası kaydedilmeli');

    assertTrue(Rbac::can('patron', 'demo.view') === true, 'Patron demo taleplerini görebilmeli');
    assertTrue(Rbac::can('satisci', 'demo.view') === false, 'Satışçı demo taleplerini görememeli');
});

echo "\nToplam: {$passed} başarılı, {$failed} başarısız.\n";
exit($failed > 0 ? 1 : 0);
