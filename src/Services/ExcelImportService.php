<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Domain\UnitConverter;
use DateTimeImmutable;

final class ExcelImportService
{
    private const OPENING_BALANCE_DATE = '2025-12-31';

    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private TcmbService $tcmb
    ) {
    }

    /**
     * Imports Cariler & Ürünler from an .xlsx file idempotently.
     * Re-running on the same file does NOT duplicate records or opening movements.
     */
    public function importFromFile(string $filePath, string $originalFilename, array $user): array
    {
        $sheets = XlsxReader::readSheets($filePath);
        return $this->importFromSheets($sheets, $originalFilename, $user);
    }

    public function importFromSheets(array $sheets, string $sourceName, array $user): array
    {
        $carilerRows = $sheets['Cariler'] ?? [];
        $urunlerRows = $sheets['Ürünler'] ?? ($sheets['Urunler'] ?? []);

        $reportItems = [];
        $stats = [
            'cariler' => ['toplam' => 0, 'aktarildi' => 0, 'duzeltildi' => 0, 'aktarilamadi' => 0, 'zaten_mevcut' => 0],
            'urunler' => ['toplam' => 0, 'aktarildi' => 0, 'duzeltildi' => 0, 'aktarilamadi' => 0, 'zaten_mevcut' => 0],
        ];

        $eurRateRow = $this->tcmb->getLatestEurRate();
        $eurRate = (float)$eurRateRow['forex_selling'];

        $salesRepMap = $this->loadSalesRepMap();
        $warehouses = $this->loadWarehouseMap();

        $this->db->transaction(function () use ($carilerRows, $urunlerRows, $eurRate, $salesRepMap, $warehouses, &$reportItems, &$stats, $sourceName, $user): void {
            // 1. Import Cariler
            $seenCariCodes = [];
            $seenVkns = [];
            $autoCariSeq = 1;

            // Pre-seed seen maps from DB for idempotency across runs
            foreach ($this->db->fetchAll('SELECT cari_kodu, vkn_tckn FROM cariler') as $ex) {
                $seenCariCodes[$ex['cari_kodu']] = true;
                if (!empty($ex['vkn_tckn'])) {
                    $seenVkns[$ex['vkn_tckn']] = $ex['cari_kodu'];
                }
            }

            foreach ($carilerRows as $rowNum => $cols) {
                if ((int)$rowNum === 1) {
                    continue; // Header row
                }
                $unvan = trim((string)($cols[1] ?? ''));
                $rawCode = trim((string)($cols[0] ?? ''));
                if ($unvan === '' && $rawCode === '') {
                    continue;
                }

                $stats['cariler']['toplam']++;
                $reasons = [];
                $rawTipi = trim((string)($cols[2] ?? ''));
                $rawVkn = preg_replace('/\s+/', '', trim((string)($cols[3] ?? '')));
                $vergiDairesi = trim((string)($cols[4] ?? '')) ?: null;
                $rawPhone = trim((string)($cols[5] ?? ''));
                $rawEmail = trim((string)($cols[6] ?? ''));
                $il = $this->normalizeCity(trim((string)($cols[7] ?? '')));
                $ilce = trim((string)($cols[8] ?? '')) ?: null;
                $rawRisk = trim((string)($cols[9] ?? ''));
                $rawBal = trim((string)($cols[10] ?? ''));
                $rawBa = trim((string)($cols[11] ?? ''));
                $rawDoviz = trim((string)($cols[12] ?? ''));
                $rawDate = trim((string)($cols[13] ?? ''));
                $rawRep = trim((string)($cols[14] ?? ''));
                $rawNote = trim((string)($cols[15] ?? ''));

                $importKey = 'cari_row_' . $rowNum . '_' . md5($rawCode . '|' . $unvan);

                // Check idempotency first
                $already = $this->db->fetchOne('SELECT id FROM cariler WHERE import_key = :ik', [':ik' => $importKey]);
                if ($already) {
                    $stats['cariler']['zaten_mevcut']++;
                    $reportItems[] = [
                        'sheet' => 'Cariler',
                        'row' => $rowNum,
                        'code' => $rawCode,
                        'name' => $unvan,
                        'status' => 'zaten_mevcut',
                        'reasons' => ['Önceki aktarımdan zaten mevcut (tekrar çoğaltılmadı).'],
                    ];
                    continue;
                }

                // Duplicate detection: "mükerrer?" / "(eski kayıt)" / same VKN without primary code
                $isSuspectedDuplicate = str_contains(mb_strtolower($rawNote, 'UTF-8'), 'mükerrer')
                    || str_contains(mb_strtolower($unvan, 'UTF-8'), 'eski kayıt')
                    || str_contains(mb_strtolower($rawNote, 'UTF-8'), 'eski sistem');

                if ($rawCode === '' && $rawVkn !== '' && isset($seenVkns[$rawVkn])) {
                    $stats['cariler']['aktarilamadi']++;
                    $reportItems[] = [
                        'sheet' => 'Cariler',
                        'row' => $rowNum,
                        'code' => '-',
                        'name' => $unvan,
                        'status' => 'aktarilamadi',
                        'reasons' => ["Cari kodu boş ve VKN ({$rawVkn}) zaten {$seenVkns[$rawVkn]} carisinde mevcut (mükerrer kayıt engellendi)."],
                    ];
                    continue;
                }
                if ($isSuspectedDuplicate && $rawVkn !== '' && isset($seenVkns[$rawVkn])) {
                    $stats['cariler']['aktarilamadi']++;
                    $reportItems[] = [
                        'sheet' => 'Cariler',
                        'row' => $rowNum,
                        'code' => $rawCode ?: '-',
                        'name' => $unvan,
                        'status' => 'aktarilamadi',
                        'reasons' => ["Mükerrer / eski kayıt tespit edildi (VKN {$rawVkn} -> {$seenVkns[$rawVkn]})."],
                    ];
                    continue;
                }

                // Parse Opening Balance
                $parsedBal = $this->parseMoney($rawBal);
                if ($parsedBal['error'] !== null) {
                    $stats['cariler']['aktarilamadi']++;
                    $reportItems[] = [
                        'sheet' => 'Cariler',
                        'row' => $rowNum,
                        'code' => $rawCode ?: '-',
                        'name' => $unvan,
                        'status' => 'aktarilamadi',
                        'reasons' => ["Açılış bakiyesi okunamadı ('{$rawBal}'): {$parsedBal['error']}"],
                    ];
                    continue;
                }
                if ($parsedBal['corrected_note'] !== null) {
                    $reasons[] = $parsedBal['corrected_note'];
                }
                if ($parsedBal['extracted_text'] !== null) {
                    $rawNote = trim($rawNote . ' | ' . $parsedBal['extracted_text'], ' |');
                    $reasons[] = "Bakiye içindeki metin notlara taşındı: {$parsedBal['extracted_text']}";
                }

                // Normalize Tipi
                $tipi = $this->normalizeCariType($rawTipi);
                if ($rawCode !== '' && str_starts_with($rawCode, '120.') && $tipi === 'tedarikci') {
                    $reasons[] = "Cari kodu '120' (müşteri) ile başlamasına rağmen tipi 'Tedarikçi' olarak işaretlenmiş.";
                }

                // Normalize / assign Cari Kodu
                $cariKodu = $rawCode;
                if ($cariKodu === '') {
                    $prefix = $tipi === 'tedarikci' ? '320.99.' : '120.99.';
                    do {
                        $cariKodu = $prefix . str_pad((string)$autoCariSeq++, 3, '0', STR_PAD_LEFT);
                    } while (isset($seenCariCodes[$cariKodu]));
                    $reasons[] = "Boş Cari Kodu yerine otomatik kod atandı: {$cariKodu}";
                } elseif (isset($seenCariCodes[$cariKodu])) {
                    $suffix = 2;
                    while (isset($seenCariCodes[$cariKodu . '-' . $suffix])) {
                        $suffix++;
                    }
                    $newCode = $cariKodu . '-' . $suffix;
                    $reasons[] = "Çakışan Cari Kodu ({$cariKodu}) yeniden adlandırıldı: {$newCode}";
                    $cariKodu = $newCode;
                }
                $seenCariCodes[$cariKodu] = true;

                // Validate VKN/TCKN
                $vkn = $rawVkn !== '' ? $rawVkn : null;
                if ($vkn === null) {
                    $reasons[] = 'VKN/TCKN eksik.';
                } elseif (!preg_match('/^\d{10,11}$/', $vkn)) {
                    $reasons[] = "VKN/TCKN formatı hatalı ({$vkn}, 10 veya 11 hane olmalı).";
                } else {
                    if (!isset($seenVkns[$vkn])) {
                        $seenVkns[$vkn] = $cariKodu;
                    }
                }

                // Email & Phone validation
                $eposta = $this->cleanEmail($rawEmail, $reasons);
                $telefon = $this->cleanPhone($rawPhone, $reasons);

                // Risk limit
                $riskLimiti = $this->parseRiskLimit($rawRisk, $reasons);

                // Currency
                $doviz = $this->normalizeCurrency($rawDoviz);

                // B/A & Balance direction
                $balance = $parsedBal['amount'];
                $ba = $this->normalizeBa($rawBa);
                if ($balance < 0) {
                    // Negative debit balance means credit (Alacak)
                    $balance = abs($balance);
                    $ba = ($ba === 'A') ? 'B' : 'A';
                    $reasons[] = 'Negatif bakiye ters işaretli (Alacak/Borç çevrimi) olarak düzeltildi.';
                } elseif ($balance > 0 && $ba === null) {
                    $ba = $tipi === 'tedarikci' ? 'A' : 'B';
                    $reasons[] = "B/A sütunu boştu; cari tipine göre '{$ba}' varsayıldı.";
                }

                // Last Transaction Date
                $sonIslemTarihi = $this->parseDate($rawDate, $reasons);

                // Extract business rules from Note
                $durum = 'aktif';
                $odemeKisiti = 'serbest';
                $lowerNote = mb_strtolower($rawNote, 'UTF-8');
                if (str_contains($lowerNote, 'konkordato')) {
                    $durum = 'konkordato';
                    $reasons[] = 'Not alanından "konkordato" tespit edildi -> sipariş/fatura blokajı aktif.';
                } elseif (str_contains($lowerNote, 'kapandi') || str_contains($lowerNote, 'kapandı') || str_contains($lowerNote, 'kapalı')) {
                    $durum = 'kapali';
                    $reasons[] = 'Not alanından "kapalı hesap" tespit edildi -> pasif/bloke edildi.';
                }
                if (str_contains($lowerNote, 'peşin') || str_contains($lowerNote, 'pesin')) {
                    $odemeKisiti = 'pesin';
                } elseif (str_contains($lowerNote, 'çek') || str_contains($lowerNote, 'cek')) {
                    $odemeKisiti = 'cek';
                }

                // Sales rep
                $satisciId = $this->resolveSalesRep($rawRep, $salesRepMap, $reasons);

                $cariId = $this->db->insert(
                    'INSERT INTO cariler (cari_kodu, unvan, tipi, vkn_tckn, vergi_dairesi, telefon, eposta, il, ilce, risk_limiti, doviz, durum, odeme_kisiti, satisci_id, son_islem_tarihi, notlar, import_key)
                     VALUES (:ck, :unv, :tp, :vkn, :vd, :tel, :ep, :il, :ilce, :rl, :dv, :dr, :ok, :sid, :sit, :nt, :ik)',
                    [
                        ':ck' => $cariKodu,
                        ':unv' => $unvan,
                        ':tp' => $tipi,
                        ':vkn' => $vkn,
                        ':vd' => $vergiDairesi,
                        ':tel' => $telefon,
                        ':ep' => $eposta,
                        ':il' => $il ?: null,
                        ':ilce' => $ilce,
                        ':rl' => $riskLimiti,
                        ':dv' => $doviz,
                        ':dr' => $durum,
                        ':ok' => $odemeKisiti,
                        ':sid' => $satisciId,
                        ':sit' => $sonIslemTarihi,
                        ':nt' => $rawNote ?: null,
                        ':ik' => $importKey,
                    ]
                );

                // Opening ledger movement
                if ($balance > 0) {
                    $kur = $doviz === 'EUR' ? $eurRate : 1.0;
                    $tutarTry = round($balance * $kur, 2);
                    $borcDoviz = $ba === 'B' ? $balance : 0.0;
                    $alacakDoviz = $ba === 'A' ? $balance : 0.0;
                    $borcTry = $ba === 'B' ? $tutarTry : 0.0;
                    $alacakTry = $ba === 'A' ? $tutarTry : 0.0;

                    $this->db->insert(
                        'INSERT INTO cari_hareketler (cari_id, islem_tarihi, vade_tarihi, belge_turu, belge_no, aciklama, doviz, kur, borc_doviz, alacak_doviz, borc_try, alacak_try, import_key, created_by)
                         VALUES (:cid, :idt, :vdt, :bt, :bno, :ac, :dv, :kur, :bd, :ad, :btry, :atry, :ik, :cb)',
                        [
                            ':cid' => $cariId,
                            ':idt' => $sonIslemTarihi ?: self::OPENING_BALANCE_DATE,
                            ':vdt' => $sonIslemTarihi ?: self::OPENING_BALANCE_DATE,
                            ':bt' => 'acilis_devri',
                            ':bno' => 'DEVIR-2025',
                            ':ac' => '31.12.2025 Excel Açılış Bakiyesi',
                            ':dv' => $doviz,
                            ':kur' => $kur,
                            ':bd' => $borcDoviz,
                            ':ad' => $alacakDoviz,
                            ':btry' => $borcTry,
                            ':atry' => $alacakTry,
                            ':ik' => 'ch_open_' . $importKey,
                            ':cb' => (int)$user['id'],
                        ]
                    );
                }

                $status = empty($reasons) ? 'aktarildi' : 'duzeltildi';
                $stats['cariler'][$status]++;
                $reportItems[] = [
                    'sheet' => 'Cariler',
                    'row' => $rowNum,
                    'code' => $cariKodu,
                    'name' => $unvan,
                    'status' => $status,
                    'reasons' => $reasons ?: ['Temiz kayıt, doğrudan aktarıldı.'],
                ];
            }

            // 2. Import Ürünler
            $seenStockCodes = [];
            $seenBarcodes = [];
            $autoProductSeq = 1;

            foreach ($this->db->fetchAll('SELECT stok_kodu, barkod FROM urunler') as $ex) {
                $seenStockCodes[$ex['stok_kodu']] = true;
                if (!empty($ex['barkod'])) {
                    $seenBarcodes[$ex['barkod']] = $ex['stok_kodu'];
                }
            }

            foreach ($urunlerRows as $rowNum => $cols) {
                if ((int)$rowNum === 1) {
                    continue;
                }
                $rawName = trim((string)($cols[1] ?? ''));
                $rawCode = trim((string)($cols[0] ?? ''));
                if ($rawName === '' && $rawCode === '') {
                    continue;
                }

                $stats['urunler']['toplam']++;
                $reasons = [];

                $rawCat = trim((string)($cols[2] ?? 'Genel'));
                $rawUnit = trim((string)($cols[3] ?? 'ADET'));
                $rawConv = trim((string)($cols[4] ?? ''));
                $rawBuy = trim((string)($cols[5] ?? ''));
                $rawSell = trim((string)($cols[6] ?? ''));
                $rawVat = trim((string)($cols[7] ?? '20'));
                $rawMerkez = trim((string)($cols[8] ?? '0'));
                $rawOsb = trim((string)($cols[9] ?? '0'));
                $rawCrit = trim((string)($cols[10] ?? '0'));
                $rawBarcode = trim((string)($cols[11] ?? ''));
                $rawSupplier = trim((string)($cols[12] ?? ''));

                $importKey = 'urun_row_' . $rowNum . '_' . md5($rawCode . '|' . $rawName);
                $already = $this->db->fetchOne('SELECT id FROM urunler WHERE import_key = :ik', [':ik' => $importKey]);
                if ($already) {
                    $stats['urunler']['zaten_mevcut']++;
                    $reportItems[] = [
                        'sheet' => 'Ürünler',
                        'row' => $rowNum,
                        'code' => $rawCode,
                        'name' => $rawName,
                        'status' => 'zaten_mevcut',
                        'reasons' => ['Önceki aktarımdan zaten mevcut (tekrar çoğaltılmadı).'],
                    ];
                    continue;
                }

                // Stock code cleanup
                $stokKodu = $rawCode;
                if ($stokKodu === '') {
                    do {
                        $stokKodu = 'AUTO-' . str_pad((string)$autoProductSeq++, 4, '0', STR_PAD_LEFT);
                    } while (isset($seenStockCodes[$stokKodu]));
                    $reasons[] = "Boş Stok Kodu yerine otomatik kod üretildi: {$stokKodu}";
                } elseif (isset($seenStockCodes[$stokKodu])) {
                    $suffix = 2;
                    while (isset($seenStockCodes[$stokKodu . '-' . $suffix])) {
                        $suffix++;
                    }
                    $newCode = $stokKodu . '-' . $suffix;
                    $reasons[] = "Çakışan Stok Kodu ({$stokKodu}) yeniden adlandırıldı: {$newCode}";
                    $stokKodu = $newCode;
                }
                $seenStockCodes[$stokKodu] = true;

                // Discontinued check
                $aktif = 1;
                if (str_contains(mb_strtoupper($rawName, 'UTF-8'), 'SATIŞTAN KALKTI') || str_contains(mb_strtoupper($rawName, 'UTF-8'), 'KULLANMA')) {
                    $aktif = 0;
                    $reasons[] = 'Ürün adındaki ibare nedeniyle satışa kapalı (pasif) olarak aktarıldı.';
                }

                // Category & Unit normalization
                $kategori = $this->normalizeTitleCase($rawCat ?: 'Genel');
                $birim = UnitConverter::normalizeUnit($rawUnit ?: 'ADET');
                $conv = UnitConverter::parseConversionRule($birim, $rawConv, $rawName);
                if (!empty($conv['inferred'])) {
                    $reasons[] = "Eksik birim çevrimi ürün adından türetildi (1 {$birim} / {$conv['factor']} {$conv['alt_birim']}).";
                }

                // VAT rate
                $kdv = $this->parseVatRate($rawVat, $reasons);

                // Purchase & Sales prices
                $alisFiyati = $this->parseProductPrice($rawBuy, $kdv, $reasons, 'Alış fiyatı');
                $satisFiyati = $this->parseProductPrice($rawSell, $kdv, $reasons, 'Satış fiyatı');

                if ($alisFiyati !== null && $satisFiyati !== null && $satisFiyati < $alisFiyati) {
                    $reasons[] = sprintf('UYARI: Satış fiyatı (%.2f) alış fiyatından (%.2f) düşük (zararına satış kontrol edilmeli).', $satisFiyati, $alisFiyati);
                }

                // Critical stock
                $critParsed = $this->parseMoney($rawCrit);
                $kritikStok = $critParsed['error'] === null ? max(0.0, $critParsed['amount']) : 0.0;

                // Barcode validation (scientific notation 8,60E+12 or duplicate)
                $barkod = $this->cleanBarcode($rawBarcode, $seenBarcodes, $stokKodu, $reasons);

                // Warehouses stock
                $merkezQty = $this->parseStockQuantity($rawMerkez, $birim, 'Merkez Depo', $reasons);
                $osbQty = $this->parseStockQuantity($rawOsb, $birim, 'OSB Depo', $reasons);

                // Supplier match (best effort)
                $supplierId = $this->matchSupplierId($rawSupplier);

                $urunId = $this->db->insert(
                    'INSERT INTO urunler (stok_kodu, urun_adi, kategori, birim, alt_birim, cevrim_katsayisi, alis_fiyati, satis_fiyati, kdv_orani, kritik_stok, barkod, tedarikci_id, tedarikci_adi_ham, aktif, import_key)
                     VALUES (:sk, :ua, :kat, :bir, :ab, :ck, :af, :sf, :kdv, :ks, :bar, :tid, :tah, :act, :ik)',
                    [
                        ':sk' => $stokKodu,
                        ':ua' => $rawName,
                        ':kat' => $kategori,
                        ':bir' => $birim,
                        ':ab' => $conv['alt_birim'],
                        ':ck' => $conv['factor'],
                        ':af' => $alisFiyati,
                        ':sf' => $satisFiyati,
                        ':kdv' => $kdv,
                        ':ks' => $kritikStok,
                        ':bar' => $barkod,
                        ':tid' => $supplierId,
                        ':tah' => $rawSupplier ?: null,
                        ':act' => $aktif,
                        ':ik' => $importKey,
                    ]
                );

                foreach ([['code' => 'MERKEZ', 'qty' => $merkezQty], ['code' => 'OSB', 'qty' => $osbQty]] as $whStock) {
                    if ($whStock['qty'] != 0.0 && isset($warehouses[$whStock['code']])) {
                        $this->db->insert(
                            'INSERT INTO stok_hareketleri (urun_id, warehouse_id, hareket_turu, miktar_degisimi, birim_maliyet, referans_turu, aciklama, import_key, created_by, created_at)
                             VALUES (:uid, :wid, :ht, :md, :bm, :rt, :ac, :ik, :cb, :ca)',
                            [
                                ':uid' => $urunId,
                                ':wid' => $warehouses[$whStock['code']],
                                ':ht' => 'acilis',
                                ':md' => $whStock['qty'],
                                ':bm' => $alisFiyati,
                                ':rt' => 'excel_import',
                                ':ac' => 'Excel açılış stok devri',
                                ':ik' => 'sh_open_' . $whStock['code'] . '_' . $importKey,
                                ':cb' => (int)$user['id'],
                                ':ca' => self::OPENING_BALANCE_DATE . ' 23:59:59',
                            ]
                        );
                    }
                }

                $status = empty($reasons) ? 'aktarildi' : 'duzeltildi';
                $stats['urunler'][$status]++;
                $reportItems[] = [
                    'sheet' => 'Ürünler',
                    'row' => $rowNum,
                    'code' => $stokKodu,
                    'name' => $rawName,
                    'status' => $status,
                    'reasons' => $reasons ?: ['Temiz kayıt, doğrudan aktarıldı.'],
                ];
            }

            $this->db->insert(
                'INSERT INTO import_runs (filename, finished_at, summary_json, report_json, created_by)
                 VALUES (:fn, :fa, :sj, :rj, :cb)',
                [
                    ':fn' => $sourceName,
                    ':fa' => date('Y-m-d H:i:s'),
                    ':sj' => json_encode($stats, JSON_UNESCAPED_UNICODE),
                    ':rj' => json_encode($reportItems, JSON_UNESCAPED_UNICODE),
                    ':cb' => (int)$user['id'],
                ]
            );

            $this->audit->log($user, 'excel_import', 'import_runs', null, null, ['filename' => $sourceName, 'stats' => $stats]);
        });

        return [
            'filename' => $sourceName,
            'stats' => $stats,
            'items' => $reportItems,
        ];
    }

    private function parseMoney(string $raw): array
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '-') {
            return ['amount' => 0.0, 'error' => null, 'corrected_note' => null, 'extracted_text' => null];
        }
        if ($clean === '?' || str_contains(mb_strtolower($clean, 'UTF-8'), 'yaklaşık')) {
            return ['amount' => 0.0, 'error' => 'Kesin tutar içermiyor', 'corrected_note' => null, 'extracted_text' => null];
        }

        $extractedText = null;
        if (preg_match('/^([0-9.,\-\s]+)\(([^)]+)\)$/', $clean, $m)) {
            $clean = trim($m[1]);
            $extractedText = trim($m[2]);
        }

        $clean = str_ireplace(['TL', 'TRY', '₺', 'EUR', '€'], '', $clean);
        $clean = trim($clean);

        // Fix anomalies like "12,500,00" (two commas) or "1.250.50" (two dots) or "1.250.000"
        $correctedNote = null;
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean)) {
            $clean = str_replace('.', '', $clean);
        } elseif (substr_count($clean, ',') === 2 && !str_contains($clean, '.')) {
            $lastPos = strrpos($clean, ',');
            $clean = str_replace(',', '', substr($clean, 0, $lastPos)) . '.' . substr($clean, $lastPos + 1);
            $correctedNote = "Hatalı virgül ayıracı düzeltildi ('{$raw}').";
        } elseif (substr_count($clean, '.') === 2 && !str_contains($clean, ',')) {
            $lastPos = strrpos($clean, '.');
            $clean = str_replace('.', '', substr($clean, 0, $lastPos)) . '.' . substr($clean, $lastPos + 1);
            $correctedNote = "Hatalı nokta ayıracı düzeltildi ('{$raw}').";
        } elseif (str_contains($clean, ',') && str_contains($clean, '.')) {
            // Turkish 150.000,00 -> remove thousand dots, comma -> dot
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        }

        if (!is_numeric($clean)) {
            return ['amount' => 0.0, 'error' => "Sayıya çevrilemedi: {$raw}", 'corrected_note' => null, 'extracted_text' => null];
        }

        return ['amount' => round((float)$clean, 2), 'error' => null, 'corrected_note' => $correctedNote, 'extracted_text' => $extractedText];
    }

    private function parseRiskLimit(string $raw, array &$reasons): ?float
    {
        $clean = mb_strtolower(trim($raw), 'UTF-8');
        if ($clean === '' || $clean === '-' || $clean === 'limitsiz') {
            return null;
        }
        if (preg_match('/^(\d+)\s*bin$/u', $clean, $m)) {
            $reasons[] = "Metinsel risk limiti ('{$raw}') sayıya çevrildi.";
            return (float)$m[1] * 1000.0;
        }
        $parsed = $this->parseMoney($raw);
        if ($parsed['error'] === null) {
            return $parsed['amount'];
        }
        $reasons[] = "Risk limiti okunamadı ('{$raw}'), limitsiz kabul edildi.";
        return null;
    }

    private function parseDate(string $raw, array &$reasons): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        if (str_contains(mb_strtolower($clean, 'UTF-8'), 'geçen yıl')) {
            $reasons[] = "Belirsiz tarih ('{$clean}') temizlendi.";
            return null;
        }

        $dt = null;
        // YYYY-MM-DD
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $clean, $m)) {
            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                $dt = "{$m[1]}-{$m[2]}-{$m[3]}";
            }
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $clean, $m)) {
            if (checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
                $dt = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
            }
        } elseif (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/', $clean, $m)) {
            $p1 = (int)$m[1];
            $p2 = (int)$m[2];
            $yr = (int)$m[3];
            if ($yr < 100) {
                $yr += 2000;
            }
            // Handle both DD/MM/YY and US MM/DD/YYYY (e.g. 10/13/2025)
            if ($p2 > 12 && checkdate($p1, $p2, $yr)) {
                $dt = sprintf('%04d-%02d-%02d', $yr, $p1, $p2);
                $reasons[] = "ABD tarih formatı ({$clean}) ISO'ya çevrildi.";
            } elseif (checkdate($p2, $p1, $yr)) {
                $dt = sprintf('%04d-%02d-%02d', $yr, $p2, $p1);
            }
        } elseif (is_numeric($clean) && (float)$clean > 30000) {
            // Excel serial date
            $unix = ((int)$clean - 25569) * 86400;
            $dt = gmdate('Y-m-d', $unix);
        }

        if ($dt === null) {
            $reasons[] = "Geçersiz takvim tarihi ('{$clean}') boş bırakıldı.";
            return null;
        }
        if ($dt > '2026-12-31') {
            $reasons[] = "Gelecek/hatalı tarih ({$dt}) temizlendi.";
            return null;
        }
        return $dt;
    }

    private function parseVatRate(string $raw, array &$reasons): float
    {
        $clean = str_replace(['%', ' '], '', trim($raw));
        $clean = str_replace(',', '.', $clean);
        $val = (float)$clean;
        if ($val > 0 && $val < 1) {
            $val = round($val * 100, 2);
        }
        if ($val === 18.0) {
            $reasons[] = 'Eski %18 KDV oranı tespit edildi (mevcut mevzuat kontrolü önerilir).';
        }
        return $val > 0 ? $val : 20.0;
    }

    private function parseProductPrice(string $raw, float $vatRate, array &$reasons, string $label): ?float
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '-' || mb_strtolower($clean, 'UTF-8') === 'sorulacak') {
            $reasons[] = "{$label} eksik veya '{$raw}' olarak girilmiş (boş bırakıldı).";
            return null;
        }

        $isVatIncluded = str_contains(mb_strtolower($clean, 'UTF-8'), 'kdv dahil');
        $clean = preg_replace('/\(?\s*kdv\s*(dahil|hariç)\s*\)?/iu', '', $clean);
        $clean = preg_replace('/\+\s*kdv/iu', '', $clean);
        $parsed = $this->parseMoney((string)$clean);

        if ($parsed['error'] !== null) {
            $reasons[] = "{$label} okunamadı ('{$raw}').";
            return null;
        }

        $amount = $parsed['amount'];
        if ($isVatIncluded) {
            $net = round($amount / (1.0 + ($vatRate / 100.0)), 4);
            $reasons[] = "{$label} KDV dahil ({$amount}) girilmişti; KDV hariç nete ({$net}) çevrildi.";
            return $net;
        }

        return $amount;
    }

    private function parseStockQuantity(string $raw, string $unit, string $whName, array &$reasons): float
    {
        $lower = mb_strtolower(trim($raw), 'UTF-8');
        if ($lower === '' || $lower === 'yok' || $lower === 'bitti') {
            if ($lower !== '') {
                $reasons[] = "{$whName} stoku '{$raw}' -> 0 olarak aktarıldı.";
            }
            return 0.0;
        }
        if ($lower === 'sayılacak' || $lower === 'sayilacak') {
            $reasons[] = "{$whName} stoku 'sayılacak' işaretli -> 0 olarak aktarıldı (sayım bekliyor).";
            return 0.0;
        }

        $parsed = $this->parseMoney($raw);
        if ($parsed['error'] !== null) {
            $reasons[] = "{$whName} stoku okunamadı ('{$raw}') -> 0 olarak aktarıldı.";
            return 0.0;
        }

        $qty = $parsed['amount'];
        if ($qty < 0) {
            $reasons[] = "{$whName} negatif stok ({$qty}) tespit edildi -> 0 olarak düzeltildi (sayım farkı kontrol edilmeli).";
            return 0.0;
        }

        if (in_array($unit, ['ADET', 'KOVA', 'KUTU', 'PAKET'], true) && floor($qty) !== $qty) {
            $reasons[] = "{$whName} adetli üründe küsuratlı stok ({$qty} {$unit}) uyarısı.";
        }

        return $qty;
    }

    private function cleanBarcode(string $raw, array &$seenBarcodes, string $stokKodu, array &$reasons): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        if (stripos($clean, 'E+') !== false) {
            $reasons[] = "Bozuk bilimsel barkod ({$clean}) temizlendi.";
            return null;
        }
        if (isset($seenBarcodes[$clean])) {
            $reasons[] = "Mükerrer barkod ({$clean}, mevcut ürün: {$seenBarcodes[$clean]}) temizlendi.";
            return null;
        }
        $seenBarcodes[$clean] = $stokKodu;
        return $clean;
    }

    private function cleanEmail(string $raw, array &$reasons): ?string
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '-') {
            return null;
        }
        if (!filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            $reasons[] = "Geçersiz e-posta adresi ('{$clean}') temizlendi.";
            return null;
        }
        return $clean;
    }

    private function cleanPhone(string $raw, array &$reasons): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $clean);
        if (strlen($digits) < 10) {
            $reasons[] = "Eksik/kısa telefon numarası ('{$clean}') uyarı olarak işaretlendi.";
        }
        return $clean;
    }

    private function normalizeCariType(string $raw): string
    {
        $l = mb_strtolower($raw, 'UTF-8');
        if ($l === 't' || str_contains($l, 'tedarik')) {
            return 'tedarikci';
        }
        return 'musteri';
    }

    private function normalizeCurrency(string $raw): string
    {
        $l = mb_strtolower(trim($raw), 'UTF-8');
        if ($l === '€' || $l === 'eur' || $l === 'euro') {
            return 'EUR';
        }
        return 'TRY';
    }

    private function normalizeBa(string $raw): ?string
    {
        $l = mb_strtolower(trim($raw), 'UTF-8');
        if ($l === '' || $l === '-') {
            return null;
        }
        if ($l === 'b' || str_starts_with($l, 'borç') || str_starts_with($l, 'borc')) {
            return 'B';
        }
        if ($l === 'a' || str_starts_with($l, 'alacak')) {
            return 'A';
        }
        return null;
    }

    private function normalizeCity(string $city): string
    {
        if ($city === '') {
            return '';
        }
        $fixed = str_replace(['Sıvas', 'SIVAS', 'sivas', 'KAYSERI', 'MALATYA', 'YOZGAT', 'ERZINCAN'], ['Sivas', 'Sivas', 'Sivas', 'Kayseri', 'Malatya', 'Yozgat', 'Erzincan'], $city);
        return $this->normalizeTitleCase($fixed);
    }

    private function normalizeTitleCase(string $text): string
    {
        return mb_convert_case(mb_strtolower($text, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    private function loadSalesRepMap(): array
    {
        $users = $this->db->fetchAll("SELECT id, username, full_name FROM users WHERE role = 'satisci'");
        $map = [];
        foreach ($users as $u) {
            $map[mb_strtolower($u['username'], 'UTF-8')] = (int)$u['id'];
            $map[mb_strtolower($u['full_name'], 'UTF-8')] = (int)$u['id'];
        }
        return $map;
    }

    private function resolveSalesRep(string $raw, array $map, array &$reasons): ?int
    {
        $clean = mb_strtolower(trim($raw), 'UTF-8');
        if ($clean === '') {
            return null;
        }
        if (str_contains($clean, 'emre') || str_contains($clean, 'e. doğan') || str_contains($clean, 'e. dogan')) {
            return $map['satisci'] ?? null;
        }
        if (str_contains($clean, 'mehmet')) {
            return $map['mehmet'] ?? null;
        }
        if (str_contains($clean, 'ahmet')) {
            return $map['ahmet'] ?? null;
        }
        if (str_contains($clean, 'serkan')) {
            return $map['serkan'] ?? null;
        }
        if (str_contains($clean, 'hakan')) {
            $reasons[] = "İşten ayrılmış satışçı ('{$raw}') pasif kullanıcıya bağlandı; devir önerilir.";
            return $map['hakan'] ?? null;
        }
        return null;
    }

    private function loadWarehouseMap(): array
    {
        $rows = $this->db->fetchAll('SELECT id, code FROM warehouses');
        $map = [];
        foreach ($rows as $r) {
            $map[$r['code']] = (int)$r['id'];
        }
        return $map;
    }

    private function matchSupplierId(string $rawSupplier): ?int
    {
        $clean = trim($rawSupplier);
        if ($clean === '') {
            return null;
        }
        $exact = $this->db->fetchOne(
            "SELECT id FROM cariler WHERE tipi IN ('tedarikci', 'her_ikisi') AND LOWER(unvan) = LOWER(:u) LIMIT 1",
            [':u' => $clean]
        );
        if ($exact) {
            return (int)$exact['id'];
        }
        $like = $this->db->fetchOne(
            "SELECT id FROM cariler WHERE tipi IN ('tedarikci', 'her_ikisi') AND LOWER(unvan) LIKE LOWER(:u) LIMIT 1",
            [':u' => '%' . $clean . '%']
        );
        return $like ? (int)$like['id'] : null;
    }
}
