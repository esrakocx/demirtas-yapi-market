<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Core\Rbac;
use App\Domain\TaxAndDiscountCalculator;
use App\Domain\UnitConverter;
use InvalidArgumentException;
use RuntimeException;

final class OrderWorkflowService
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private StockService $stock,
        private CariService $cari
    ) {
    }

    /**
     * Creates a sales order (web or mobile).
     * Idempotent via client_uuid so offline mobile sync never duplicates orders.
     */
    public function createOrder(array $data, array $user, string $source = 'web'): array
    {
        $clientUuid = !empty($data['client_uuid']) ? trim((string)$data['client_uuid']) : null;
        if ($clientUuid !== null) {
            $existing = $this->db->fetchOne('SELECT * FROM siparisler WHERE client_uuid = :uuid', [':uuid' => $clientUuid]);
            if ($existing) {
                return ['order' => $existing, 'duplicate_skipped' => true];
            }
        }

        $cariId = (int)($data['cari_id'] ?? 0);
        $warehouseId = (int)($data['warehouse_id'] ?? 1);
        $generalDiscountPct = (float)($data['genel_iskonto_orani'] ?? 0.0);
        $rawLines = $data['lines'] ?? [];

        if ($cariId <= 0 || empty($rawLines)) {
            throw new InvalidArgumentException('Müşteri ve en az bir sipariş satırı zorunludur.');
        }

        $risk = $this->cari->getRiskSummary($cariId);
        $cariRow = $risk['cari'];

        if (in_array($cariRow['durum'], ['konkordato', 'kapali'], true)) {
            throw new InvalidArgumentException(
                sprintf('Bu cari hesap "%s" durumunda olduğu için yeni sipariş açılamaz.', $cariRow['durum'])
            );
        }

        // Resolve products, unit conversions, and calculate exact VAT + discounts
        $calcInputLines = [];
        $resolvedMeta = [];

        foreach ($rawLines as $rl) {
            $urunId = (int)($rl['urun_id'] ?? 0);
            $product = $this->db->fetchOne('SELECT * FROM urunler WHERE id = :id', [':id' => $urunId]);
            if (!$product) {
                throw new InvalidArgumentException("Ürün bulunamadı (ID: {$urunId}).");
            }
            if ((int)$product['aktif'] !== 1) {
                throw new InvalidArgumentException("Satıştan kalkmış ürün sipariş edilemez: {$product['urun_adi']}");
            }

            $qty = (float)($rl['miktar'] ?? 0);
            $entryUnit = !empty($rl['birim']) ? UnitConverter::normalizeUnit((string)$rl['birim']) : $product['birim'];
            $baseQty = UnitConverter::toBaseQuantity(
                $qty,
                $entryUnit,
                $product['birim'],
                $product['alt_birim'],
                (float)$product['cevrim_katsayisi']
            );

            // Unit price is stored in product base unit; convert price if entered in alt unit
            $baseUnitPrice = isset($rl['birim_fiyat']) && $rl['birim_fiyat'] !== ''
                ? (float)$rl['birim_fiyat']
                : (float)($product['satis_fiyati'] ?? 0);

            if ($baseUnitPrice <= 0 && !isset($rl['birim_fiyat'])) {
                throw new InvalidArgumentException("Ürünün satış fiyatı tanımlı değil: {$product['urun_adi']}");
            }

            $lineDiscPct = (float)($rl['satir_iskonto_orani'] ?? 0.0);
            $vatRate = (float)$product['kdv_orani'];

            // TaxAndDiscountCalculator runs on baseQty * baseUnitPrice (consistent pricing in base unit)
            $calcInputLines[] = [
                'quantity' => $baseQty,
                'unit_price' => $baseUnitPrice,
                'line_discount_pct' => $lineDiscPct,
                'vat_rate' => $vatRate,
            ];
            $resolvedMeta[] = [
                'urun_id' => $urunId,
                'entry_qty' => $qty,
                'entry_unit' => $entryUnit,
                'base_qty' => $baseQty,
                'base_unit_price' => $baseUnitPrice,
                'line_disc_pct' => $lineDiscPct,
                'vat_rate' => $vatRate,
            ];
        }

        $calc = TaxAndDiscountCalculator::calculate($calcInputLines, $generalDiscountPct);

        // Risk limit check: current balance + portfolio cheques + open orders + this order
        $projectedExposure = round($risk['kullanilan_risk'] + $calc['genel_toplam'], 2);
        $riskLimit = $risk['risk_limiti'];
        $needsPatronApproval = $riskLimit !== null && $projectedExposure > $riskLimit;
        $status = $needsPatronApproval ? 'patron_onayi_bekliyor' : 'onayli';
        $riskNote = $needsPatronApproval
            ? sprintf('Risk limiti aşıldı (Limit: %.2f TL, Öngörülen Risk: %.2f TL)', $riskLimit, $projectedExposure)
            : null;

        $orderId = $this->db->transaction(function () use ($data, $user, $source, $clientUuid, $cariId, $warehouseId, $generalDiscountPct, $calc, $resolvedMeta, $status, $riskNote): int {
            $orderNo = 'SIP-' . date('Ymd') . '-' . str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT);
            $oid = $this->db->insert(
                'INSERT INTO siparisler (siparis_no, client_uuid, cari_id, warehouse_id, satisci_id, siparis_tarihi, durum, genel_iskonto_orani, ara_toplam, iskonto_toplam, kdv_toplam, genel_toplam, risk_uyari_notu, kaynak, notlar)
                 VALUES (:sno, :uuid, :cid, :wid, :sid, :dt, :st, :gio, :ara, :isk, :kdv, :gen, :rn, :src, :nt)',
                [
                    ':sno' => $orderNo,
                    ':uuid' => $clientUuid,
                    ':cid' => $cariId,
                    ':wid' => $warehouseId,
                    ':sid' => (int)$user['id'],
                    ':dt' => $data['siparis_tarihi'] ?? date('Y-m-d'),
                    ':st' => $status,
                    ':gio' => $generalDiscountPct,
                    ':ara' => $calc['ara_toplam'],
                    ':isk' => $calc['iskonto_toplam'],
                    ':kdv' => $calc['kdv_toplam'],
                    ':gen' => $calc['genel_toplam'],
                    ':rn' => $riskNote,
                    ':src' => $source,
                    ':nt' => $data['notlar'] ?? null,
                ]
            );

            foreach ($calc['lines'] as $idx => $cLine) {
                $meta = $resolvedMeta[$idx];
                $this->db->insert(
                    'INSERT INTO siparis_satirlari (siparis_id, urun_id, miktar, birim, baz_miktar, birim_fiyat, satir_iskonto_orani, kdv_orani, net_tutar, kdv_tutar, satir_toplam)
                     VALUES (:oid, :uid, :mik, :bir, :bmik, :bf, :sio, :kdv, :net, :kdvt, :tot)',
                    [
                        ':oid' => $oid,
                        ':uid' => $meta['urun_id'],
                        ':mik' => $meta['entry_qty'],
                        ':bir' => $meta['entry_unit'],
                        ':bmik' => $meta['base_qty'],
                        ':bf' => $meta['base_unit_price'],
                        ':sio' => $meta['line_disc_pct'],
                        ':kdv' => $meta['vat_rate'],
                        ':net' => $cLine['tax_base'],
                        ':kdvt' => $cLine['vat_amount'],
                        ':tot' => $cLine['line_total'],
                    ]
                );
            }

            $this->audit->log($user, 'create', 'siparisler', $oid, null, [
                'siparis_no' => $orderNo,
                'cari_id' => $cariId,
                'durum' => $status,
                'genel_toplam' => $calc['genel_toplam'],
                'source' => $source,
            ]);

            return $oid;
        });

        return [
            'order' => $this->db->fetchOne('SELECT * FROM siparisler WHERE id = :id', [':id' => $orderId]),
            'duplicate_skipped' => false,
        ];
    }

    public function decideRiskApproval(int $orderId, bool $approve, array $user): void
    {
        Rbac::requirePermission($user, 'siparis.approve_risk');
        $order = $this->db->fetchOne('SELECT * FROM siparisler WHERE id = :id', [':id' => $orderId]);
        if (!$order || $order['durum'] !== 'patron_onayi_bekliyor') {
            throw new InvalidArgumentException('Onay bekleyen sipariş bulunamadı.');
        }

        $newStatus = $approve ? 'onayli' : 'reddedildi';
        $this->db->execute(
            'UPDATE siparisler SET durum = :st, onaylayan_id = :uid, onay_tarihi = :dt WHERE id = :id',
            [':st' => $newStatus, ':uid' => (int)$user['id'], ':dt' => date('Y-m-d H:i:s'), ':id' => $orderId]
        );

        $this->audit->log($user, $approve ? 'approve_risk' : 'reject_risk', 'siparisler', $orderId, ['durum' => $order['durum']], ['durum' => $newStatus]);
    }

    /**
     * Partial or full dispatch (İrsaliye) from an approved order.
     * Deducts stock at dispatch time and tracks shipped quantities per line.
     */
    public function createDispatch(int $orderId, array $lineQuantities, array $user, ?string $dispatchDate = null, ?string $note = null): int
    {
        $order = $this->db->fetchOne('SELECT * FROM siparisler WHERE id = :id', [':id' => $orderId]);
        if (!$order) {
            throw new InvalidArgumentException('Sipariş bulunamadı.');
        }
        if (!in_array($order['durum'], ['onayli', 'kismi_sevk'], true)) {
            throw new InvalidArgumentException('Yalnızca onaylı veya kısmi sevk durumundaki siparişler sevk edilebilir.');
        }

        $orderLines = $this->db->fetchAll('SELECT * FROM siparis_satirlari WHERE siparis_id = :oid', [':oid' => $orderId]);
        $linesById = [];
        foreach ($orderLines as $ol) {
            $linesById[(int)$ol['id']] = $ol;
        }

        $toShip = [];
        foreach ($lineQuantities as $lineId => $qtyToShip) {
            $qtyToShip = round((float)$qtyToShip, 4);
            if ($qtyToShip <= 0) {
                continue;
            }
            if (!isset($linesById[(int)$lineId])) {
                throw new InvalidArgumentException("Geçersiz sipariş satırı: {$lineId}");
            }
            $ol = $linesById[(int)$lineId];
            $remaining = round((float)$ol['baz_miktar'] - (float)$ol['sevk_edilen_baz_miktar'], 4);
            if ($qtyToShip > $remaining + 0.0001) {
                throw new InvalidArgumentException("Sevk miktarı kalan sipariş miktarını ({$remaining}) aşamaz.");
            }
            $toShip[] = ['order_line' => $ol, 'qty' => $qtyToShip];
        }

        if (empty($toShip)) {
            throw new InvalidArgumentException('Sevk edilecek en az bir kalem miktarı girilmelidir.');
        }

        return $this->db->transaction(function () use ($order, $orderLines, $toShip, $user, $dispatchDate, $note): int {
            $irsNo = 'IRS-' . date('Ymd') . '-' . str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT);
            $sevkDate = $dispatchDate ?: date('Y-m-d');

            $irsId = $this->db->insert(
                'INSERT INTO irsaliyeler (irsaliye_no, siparis_id, cari_id, warehouse_id, sevk_tarihi, notlar, created_by)
                 VALUES (:ino, :oid, :cid, :wid, :dt, :nt, :cb)',
                [
                    ':ino' => $irsNo,
                    ':oid' => (int)$order['id'],
                    ':cid' => (int)$order['cari_id'],
                    ':wid' => (int)$order['warehouse_id'],
                    ':dt' => $sevkDate,
                    ':nt' => $note,
                    ':cb' => (int)$user['id'],
                ]
            );

            foreach ($toShip as $item) {
                $ol = $item['order_line'];
                $qty = $item['qty'];
                $urunId = (int)$ol['urun_id'];

                $available = $this->stock->getCurrentStock($urunId, (int)$order['warehouse_id']);
                if ($available < $qty) {
                    throw new InvalidArgumentException("Depoda yeterli stok yok (Ürün ID: {$urunId}, Mevcut: {$available}, Sevk: {$qty}).");
                }

                $this->db->insert(
                    'INSERT INTO irsaliye_satirlari (irsaliye_id, siparis_satir_id, urun_id, baz_miktar) VALUES (:iid, :olid, :uid, :qty)',
                    [':iid' => $irsId, ':olid' => (int)$ol['id'], ':uid' => $urunId, ':qty' => $qty]
                );

                $newShipped = round((float)$ol['sevk_edilen_baz_miktar'] + $qty, 4);
                $this->db->execute(
                    'UPDATE siparis_satirlari SET sevk_edilen_baz_miktar = :s WHERE id = :id',
                    [':s' => $newShipped, ':id' => (int)$ol['id']]
                );

                $this->stock->recordMovement(
                    $urunId,
                    (int)$order['warehouse_id'],
                    'sevk',
                    -$qty,
                    null,
                    'irsaliye',
                    $irsId,
                    "İrsaliye sevki ({$irsNo})",
                    (int)$user['id']
                );
            }

            // Recompute order status
            $updatedLines = $this->db->fetchAll('SELECT baz_miktar, sevk_edilen_baz_miktar FROM siparis_satirlari WHERE siparis_id = :oid', [':oid' => (int)$order['id']]);
            $allDone = true;
            foreach ($updatedLines as $ul) {
                if ((float)$ul['sevk_edilen_baz_miktar'] + 0.0001 < (float)$ul['baz_miktar']) {
                    $allDone = false;
                    break;
                }
            }
            $newOrderStatus = $allDone ? 'tamamlandi' : 'kismi_sevk';
            $this->db->execute('UPDATE siparisler SET durum = :st WHERE id = :id', [':st' => $newOrderStatus, ':id' => (int)$order['id']]);

            $this->audit->log($user, 'create', 'irsaliyeler', $irsId, null, [
                'irsaliye_no' => $irsNo,
                'siparis_id' => (int)$order['id'],
                'new_order_status' => $newOrderStatus,
            ]);

            return $irsId;
        });
    }

    /**
     * Issues a sales invoice either from an unbilled dispatch (no duplicate stock deduction)
     * or directly from an order / ad-hoc lines (deducts stock and debits cari ledger).
     */
    public function createInvoiceFromDispatch(int $dispatchId, array $user, ?string $invoiceDate = null, ?string $dueDate = null): int
    {
        $irs = $this->db->fetchOne('SELECT * FROM irsaliyeler WHERE id = :id', [':id' => $dispatchId]);
        if (!$irs) {
            throw new InvalidArgumentException('İrsaliye bulunamadı.');
        }
        if ((int)$irs['faturalandi'] === 1) {
            throw new InvalidArgumentException('Bu irsaliye zaten faturalandırılmış.');
        }

        $order = $this->db->fetchOne('SELECT * FROM siparisler WHERE id = :id', [':id' => (int)$irs['siparis_id']]);
        $irsLines = $this->db->fetchAll(
            'SELECT il.*, ol.birim_fiyat, ol.satir_iskonto_orani, ol.kdv_orani, u.birim, u.alis_fiyati
             FROM irsaliye_satirlari il
             JOIN siparis_satirlari ol ON ol.id = il.siparis_satir_id
             JOIN urunler u ON u.id = il.urun_id
             WHERE il.irsaliye_id = :iid',
            [':iid' => $dispatchId]
        );

        $lines = [];
        foreach ($irsLines as $il) {
            $lines[] = [
                'urun_id' => (int)$il['urun_id'],
                'quantity' => (float)$il['baz_miktar'],
                'birim' => $il['birim'],
                'unit_price' => (float)$il['birim_fiyat'],
                'line_discount_pct' => (float)$il['satir_iskonto_orani'],
                'vat_rate' => (float)$il['kdv_orani'],
                'alis_fiyati' => $il['alis_fiyati'] !== null ? (float)$il['alis_fiyati'] : null,
            ];
        }

        return $this->db->transaction(function () use ($irs, $order, $lines, $user, $invoiceDate, $dueDate, $dispatchId): int {
            $faturaId = $this->persistInvoice(
                cariId: (int)$irs['cari_id'],
                warehouseId: (int)$irs['warehouse_id'],
                siparisId: (int)$irs['siparis_id'],
                irsaliyeId: $dispatchId,
                lines: $lines,
                generalDiscountPct: (float)$order['genel_iskonto_orani'],
                deductStock: false, // Stock was already deducted at dispatch!
                invoiceDate: $invoiceDate ?: date('Y-m-d'),
                dueDate: $dueDate ?: date('Y-m-d', strtotime('+30 days')),
                user: $user
            );

            $this->db->execute('UPDATE irsaliyeler SET faturalandi = 1 WHERE id = :id', [':id' => $dispatchId]);
            return $faturaId;
        });
    }

    public function createDirectInvoice(array $data, array $user): int
    {
        $cariId = (int)($data['cari_id'] ?? 0);
        $warehouseId = (int)($data['warehouse_id'] ?? 1);
        $generalDiscountPct = (float)($data['genel_iskonto_orani'] ?? 0.0);
        $invoiceDate = $data['fatura_tarihi'] ?? date('Y-m-d');
        $dueDate = $data['vade_tarihi'] ?? date('Y-m-d', strtotime($invoiceDate . ' +30 days'));
        $rawLines = $data['lines'] ?? [];

        if ($cariId <= 0 || empty($rawLines)) {
            throw new InvalidArgumentException('Cari ve en az bir fatura satırı zorunludur.');
        }

        $cariRow = $this->cari->getCari($cariId);
        if (!$cariRow || in_array($cariRow['durum'], ['konkordato', 'kapali'], true)) {
            throw new InvalidArgumentException('Bu cari hesaba fatura kesilemez (kapalı/konkordato).');
        }

        $lines = [];
        foreach ($rawLines as $rl) {
            $urunId = (int)($rl['urun_id'] ?? 0);
            $product = $this->db->fetchOne('SELECT * FROM urunler WHERE id = :id', [':id' => $urunId]);
            if (!$product) {
                throw new InvalidArgumentException("Ürün bulunamadı (ID: {$urunId}).");
            }
            $qty = (float)($rl['miktar'] ?? 0);
            $entryUnit = !empty($rl['birim']) ? UnitConverter::normalizeUnit((string)$rl['birim']) : $product['birim'];
            $baseQty = UnitConverter::toBaseQuantity($qty, $entryUnit, $product['birim'], $product['alt_birim'], (float)$product['cevrim_katsayisi']);
            $unitPrice = isset($rl['birim_fiyat']) && $rl['birim_fiyat'] !== '' ? (float)$rl['birim_fiyat'] : (float)($product['satis_fiyati'] ?? 0);

            $lines[] = [
                'urun_id' => $urunId,
                'quantity' => $baseQty,
                'entry_qty' => $qty,
                'birim' => $entryUnit,
                'unit_price' => $unitPrice,
                'line_discount_pct' => (float)($rl['satir_iskonto_orani'] ?? 0.0),
                'vat_rate' => isset($rl['kdv_orani']) ? (float)$rl['kdv_orani'] : (float)$product['kdv_orani'],
                'alis_fiyati' => $product['alis_fiyati'] !== null ? (float)$product['alis_fiyati'] : null,
            ];
        }

        return $this->db->transaction(fn() => $this->persistInvoice(
            cariId: $cariId,
            warehouseId: $warehouseId,
            siparisId: !empty($data['siparis_id']) ? (int)$data['siparis_id'] : null,
            irsaliyeId: null,
            lines: $lines,
            generalDiscountPct: $generalDiscountPct,
            deductStock: true,
            invoiceDate: $invoiceDate,
            dueDate: $dueDate,
            user: $user
        ));
    }

    private function persistInvoice(
        int $cariId,
        int $warehouseId,
        ?int $siparisId,
        ?int $irsaliyeId,
        array $lines,
        float $generalDiscountPct,
        bool $deductStock,
        string $invoiceDate,
        string $dueDate,
        array $user
    ): int {
        $calc = TaxAndDiscountCalculator::calculate($lines, $generalDiscountPct);
        $faturaNo = 'DMR' . date('Y') . str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

        $faturaId = $this->db->insert(
            'INSERT INTO faturalar (fatura_no, fatura_tipi, cari_id, warehouse_id, siparis_id, irsaliye_id, fatura_tarihi, vade_tarihi, doviz, kur, genel_iskonto_orani, ara_toplam, iskonto_toplam, kdv_matrahi, kdv_toplam, genel_toplam, stok_dusuldu, created_by)
             VALUES (:fno, :ft, :cid, :wid, :sid, :iid, :fdt, :vdt, :dv, :kur, :gio, :ara, :isk, :mat, :kdv, :gen, :sd, :cb)',
            [
                ':fno' => $faturaNo,
                ':ft' => 'satis',
                ':cid' => $cariId,
                ':wid' => $warehouseId,
                ':sid' => $siparisId,
                ':iid' => $irsaliyeId,
                ':fdt' => $invoiceDate,
                ':vdt' => $dueDate,
                ':dv' => 'TRY',
                ':kur' => 1.0,
                ':gio' => $generalDiscountPct,
                ':ara' => $calc['ara_toplam'],
                ':isk' => $calc['iskonto_toplam'],
                ':mat' => $calc['kdv_matrahi'],
                ':kdv' => $calc['kdv_toplam'],
                ':gen' => $calc['genel_toplam'],
                ':sd' => $deductStock ? 1 : 0,
                ':cb' => (int)$user['id'],
            ]
        );

        foreach ($calc['lines'] as $cLine) {
            $in = $cLine['input'];
            $urunId = (int)$in['urun_id'];
            $baseQty = (float)$in['quantity'];

            if ($deductStock) {
                $avail = $this->stock->getCurrentStock($urunId, $warehouseId);
                if ($avail < $baseQty) {
                    throw new InvalidArgumentException("Depoda yetersiz stok (Ürün ID: {$urunId}, Mevcut: {$avail}, İstenen: {$baseQty}).");
                }
                $this->stock->recordMovement($urunId, $warehouseId, 'satis', -$baseQty, $in['alis_fiyati'], 'fatura', $faturaId, "Satış Faturası ({$faturaNo})", (int)$user['id']);
            }

            $this->db->insert(
                'INSERT INTO fatura_satirlari (fatura_id, urun_id, miktar, birim, baz_miktar, birim_fiyat, satir_iskonto_orani, genel_iskonto_payi, kdv_orani, matrah, kdv_tutari, toplam, alis_birim_maliyeti)
                 VALUES (:fid, :uid, :mik, :bir, :bmik, :bf, :sio, :gip, :kdv, :mat, :kdvt, :tot, :abm)',
                [
                    ':fid' => $faturaId,
                    ':uid' => $urunId,
                    ':mik' => $in['entry_qty'] ?? $baseQty,
                    ':bir' => $in['birim'],
                    ':bmik' => $baseQty,
                    ':bf' => $cLine['unit_price'],
                    ':sio' => $cLine['line_discount_pct'],
                    ':gip' => $cLine['general_discount_share'],
                    ':kdv' => $cLine['vat_rate'],
                    ':mat' => $cLine['tax_base'],
                    ':kdvt' => $cLine['vat_amount'],
                    ':tot' => $cLine['line_total'],
                    ':abm' => $in['alis_fiyati'],
                ]
            );
        }

        // Debit customer ledger
        $this->db->insert(
            'INSERT INTO cari_hareketler (cari_id, islem_tarihi, vade_tarihi, belge_turu, belge_id, belge_no, aciklama, doviz, kur, borc_doviz, alacak_doviz, borc_try, alacak_try, created_by)
             VALUES (:cid, :idt, :vdt, :bt, :bid, :bno, :ac, :dv, :kur, :bd, 0, :btry, 0, :cb)',
            [
                ':cid' => $cariId,
                ':idt' => $invoiceDate,
                ':vdt' => $dueDate,
                ':bt' => 'fatura',
                ':bid' => $faturaId,
                ':bno' => $faturaNo,
                ':ac' => "Satış Faturası ({$faturaNo})",
                ':dv' => 'TRY',
                ':kur' => 1.0,
                ':bd' => $calc['genel_toplam'],
                ':btry' => $calc['genel_toplam'],
                ':cb' => (int)$user['id'],
            ]
        );

        $this->db->execute('UPDATE cariler SET son_islem_tarihi = :dt WHERE id = :id', [':dt' => $invoiceDate, ':id' => $cariId]);
        $this->audit->log($user, 'create', 'faturalar', $faturaId, null, [
            'fatura_no' => $faturaNo,
            'cari_id' => $cariId,
            'genel_toplam' => $calc['genel_toplam'],
            'stok_dusuldu' => $deductStock,
        ]);

        return $faturaId;
    }

    public function recordCollection(array $data, array $user): int
    {
        $cariId = (int)($data['cari_id'] ?? 0);
        $yontem = (string)($data['yontem'] ?? 'nakit');
        $yon = (string)($data['islem_yonu'] ?? 'tahsilat');
        $tutarDoviz = round((float)($data['tutar'] ?? 0), 2);
        $doviz = strtoupper((string)($data['doviz'] ?? 'TRY'));
        $kur = (float)($data['kur'] ?? 1.0);
        $tutarTry = round($tutarDoviz * $kur, 2);
        $islemTarihi = $data['islem_tarihi'] ?? date('Y-m-d');

        if ($cariId <= 0 || $tutarDoviz <= 0) {
            throw new InvalidArgumentException('Geçerli cari hesap ve sıfırdan büyük tutar zorunludur.');
        }

        if ($yontem === 'cek' && (empty($data['cek_no']) || empty($data['banka']) || empty($data['vade_tarihi']))) {
            throw new InvalidArgumentException('Çek tahsilatında çek no, banka ve vade tarihi zorunludur.');
        }

        return $this->db->transaction(function () use ($data, $user, $cariId, $yontem, $yon, $tutarDoviz, $tutarTry, $doviz, $kur, $islemTarihi): int {
            $makbuzNo = 'THS-' . date('Ymd') . '-' . str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT);
            $tid = $this->db->insert(
                'INSERT INTO tahsilatlar (makbuz_no, cari_id, islem_yonu, yontem, islem_tarihi, doviz, kur, tutar_doviz, tutar_try, aciklama, created_by)
                 VALUES (:mno, :cid, :yon, :ynt, :dt, :dv, :kur, :td, :tt, :ac, :cb)',
                [
                    ':mno' => $makbuzNo,
                    ':cid' => $cariId,
                    ':yon' => $yon,
                    ':ynt' => $yontem,
                    ':dt' => $islemTarihi,
                    ':dv' => $doviz,
                    ':kur' => $kur,
                    ':td' => $tutarDoviz,
                    ':tt' => $tutarTry,
                    ':ac' => $data['aciklama'] ?? null,
                    ':cb' => (int)$user['id'],
                ]
            );

            // Credit cari if 'tahsilat' (customer paid us), debit if 'odeme' (we paid supplier)
            $borcDoviz = $yon === 'odeme' ? $tutarDoviz : 0.0;
            $alacakDoviz = $yon === 'tahsilat' ? $tutarDoviz : 0.0;
            $borcTry = $yon === 'odeme' ? $tutarTry : 0.0;
            $alacakTry = $yon === 'tahsilat' ? $tutarTry : 0.0;

            $this->db->insert(
                'INSERT INTO cari_hareketler (cari_id, islem_tarihi, vade_tarihi, belge_turu, belge_id, belge_no, aciklama, doviz, kur, borc_doviz, alacak_doviz, borc_try, alacak_try, created_by)
                 VALUES (:cid, :dt, :vdt, :bt, :bid, :bno, :ac, :dv, :kur, :bd, :ad, :btry, :atry, :cb)',
                [
                    ':cid' => $cariId,
                    ':dt' => $islemTarihi,
                    ':vdt' => $data['vade_tarihi'] ?? $islemTarihi,
                    ':bt' => $yon === 'tahsilat' ? 'tahsilat_' . $yontem : 'odeme_' . $yontem,
                    ':bid' => $tid,
                    ':bno' => $makbuzNo,
                    ':ac' => ($yon === 'tahsilat' ? 'Tahsilat' : 'Ödeme') . " ({$yontem}) - " . ($data['aciklama'] ?? $makbuzNo),
                    ':dv' => $doviz,
                    ':kur' => $kur,
                    ':bd' => $borcDoviz,
                    ':ad' => $alacakDoviz,
                    ':btry' => $borcTry,
                    ':atry' => $alacakTry,
                    ':cb' => (int)$user['id'],
                ]
            );

            if ($yontem === 'cek') {
                $this->db->insert(
                    'INSERT INTO cekler (tahsilat_id, cari_id, cek_no, banka, keside_tarihi, vade_tarihi, tutar, durum, notlar)
                     VALUES (:tid, :cid, :cno, :bnk, :kdt, :vdt, :tut, :dur, :nt)',
                    [
                        ':tid' => $tid,
                        ':cid' => $cariId,
                        ':cno' => $data['cek_no'],
                        ':bnk' => $data['banka'],
                        ':kdt' => $islemTarihi,
                        ':vdt' => $data['vade_tarihi'],
                        ':tut' => $tutarTry,
                        ':dur' => 'portfoyde',
                        ':nt' => $data['aciklama'] ?? null,
                    ]
                );
            }

            $this->audit->log($user, 'create', 'tahsilatlar', $tid, null, [
                'makbuz_no' => $makbuzNo,
                'yontem' => $yontem,
                'tutar_try' => $tutarTry,
            ]);

            return $tid;
        });
    }

    public function updateChequeStatus(int $cekId, string $newStatus, array $user): void
    {
        $cek = $this->db->fetchOne('SELECT * FROM cekler WHERE id = :id', [':id' => $cekId]);
        if (!$cek) {
            throw new InvalidArgumentException('Çek bulunamadı.');
        }
        $allowed = ['portfoyde', 'tahsil_edildi', 'karsiliksiz', 'ciro_edildi'];
        if (!in_array($newStatus, $allowed, true)) {
            throw new InvalidArgumentException('Geçersiz çek durumu.');
        }

        $this->db->transaction(function () use ($cek, $newStatus, $user, $cekId): void {
            $this->db->execute('UPDATE cekler SET durum = :st WHERE id = :id', [':st' => $newStatus, ':id' => $cekId]);

            // If bounced ('karsiliksiz') from non-bounced, debit customer back
            if ($newStatus === 'karsiliksiz' && $cek['durum'] !== 'karsiliksiz') {
                $this->db->insert(
                    'INSERT INTO cari_hareketler (cari_id, islem_tarihi, vade_tarihi, belge_turu, belge_id, belge_no, aciklama, doviz, kur, borc_doviz, alacak_doviz, borc_try, alacak_try, created_by)
                     VALUES (:cid, :dt, :dt, :bt, :bid, :bno, :ac, :dv, 1.0, :t, 0, :t, 0, :cb)',
                    [
                        ':cid' => (int)$cek['cari_id'],
                        ':dt' => date('Y-m-d'),
                        ':bt' => 'karsiliksiz_cek',
                        ':bid' => $cekId,
                        ':bno' => $cek['cek_no'],
                        ':ac' => "Karşılıksız Çek İadesi ({$cek['cek_no']} - {$cek['banka']})",
                        ':dv' => 'TRY',
                        ':t' => (float)$cek['tutar'],
                        ':cb' => (int)$user['id'],
                    ]
                );
            }

            $this->audit->log($user, 'update_status', 'cekler', $cekId, ['durum' => $cek['durum']], ['durum' => $newStatus]);
        });
    }
}
