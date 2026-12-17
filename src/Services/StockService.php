<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLogger;
use App\Core\Database;
use InvalidArgumentException;

final class StockService
{
    public function __construct(private Database $db, private AuditLogger $audit)
    {
    }

    public function getWarehouses(): array
    {
        return $this->db->fetchAll('SELECT * FROM warehouses WHERE is_active = 1 ORDER BY id');
    }

    public function getCurrentStock(int $urunId, ?int $warehouseId = null): float
    {
        if ($warehouseId !== null) {
            $val = $this->db->fetchValue(
                'SELECT COALESCE(SUM(miktar_degisimi), 0) FROM stok_hareketleri WHERE urun_id = :uid AND warehouse_id = :wid',
                [':uid' => $urunId, ':wid' => $warehouseId]
            );
            return round((float)$val, 4);
        }
        $val = $this->db->fetchValue(
            'SELECT COALESCE(SUM(miktar_degisimi), 0) FROM stok_hareketleri WHERE urun_id = :uid',
            [':uid' => $urunId]
        );
        return round((float)$val, 4);
    }

    public function getStockAtDate(int $urunId, int $warehouseId, string $dateTime): float
    {
        $dt = strlen($dateTime) === 10 ? $dateTime . ' 23:59:59' : $dateTime;
        $val = $this->db->fetchValue(
            'SELECT COALESCE(SUM(miktar_degisimi), 0) FROM stok_hareketleri
             WHERE urun_id = :uid AND warehouse_id = :wid AND created_at <= :dt',
            [':uid' => $urunId, ':wid' => $warehouseId, ':dt' => $dt]
        );
        return round((float)$val, 4);
    }

    public function listProductsWithStock(?string $search = null, ?string $asOfDate = null): array
    {
        $warehouses = $this->getWarehouses();
        $merkezId = null;
        $osbId = null;
        foreach ($warehouses as $w) {
            if ($w['code'] === 'MERKEZ') {
                $merkezId = (int)$w['id'];
            } elseif ($w['code'] === 'OSB') {
                $osbId = (int)$w['id'];
            }
        }

        $dateFilter = '';
        $params = [];
        if ($asOfDate !== null && $asOfDate !== '') {
            $dateFilter = ' AND sh.created_at <= :as_of';
            $params[':as_of'] = strlen($asOfDate) === 10 ? $asOfDate . ' 23:59:59' : $asOfDate;
        }

        $whereSearch = '';
        if ($search !== null && trim($search) !== '') {
            $whereSearch = 'WHERE (u.stok_kodu LIKE :q OR u.urun_adi LIKE :q OR u.kategori LIKE :q OR u.barkod LIKE :q)';
            $params[':q'] = '%' . trim($search) . '%';
        }

        $sql = "SELECT u.*,
                COALESCE(SUM(CASE WHEN sh.warehouse_id = :merkez_id {$dateFilter} THEN sh.miktar_degisimi ELSE 0 END), 0) AS merkez_stok,
                COALESCE(SUM(CASE WHEN sh.warehouse_id = :osb_id {$dateFilter} THEN sh.miktar_degisimi ELSE 0 END), 0) AS osb_stok,
                COALESCE(SUM(CASE WHEN 1=1 {$dateFilter} THEN sh.miktar_degisimi ELSE 0 END), 0) AS toplam_stok
                FROM urunler u
                LEFT JOIN stok_hareketleri sh ON sh.urun_id = u.id
                {$whereSearch}
                GROUP BY u.id
                ORDER BY u.stok_kodu ASC";

        $params[':merkez_id'] = $merkezId ?? 1;
        $params[':osb_id'] = $osbId ?? 2;

        return $this->db->fetchAll($sql, $params);
    }

    public function getCriticalAlerts(): array
    {
        $rows = $this->listProductsWithStock();
        return array_values(array_filter(
            $rows,
            static fn(array $r): bool => (int)$r['aktif'] === 1 && (float)$r['kritik_stok'] > 0 && (float)$r['toplam_stok'] <= (float)$r['kritik_stok']
        ));
    }

    public function recordMovement(
        int $urunId,
        int $warehouseId,
        string $hareketTuru,
        float $miktarDegisimi,
        ?float $birimMaliyet = null,
        ?string $referansTuru = null,
        ?int $referansId = null,
        ?string $aciklama = null,
        ?int $userId = null,
        ?string $createdAt = null
    ): int {
        if ($createdAt !== null) {
            return $this->db->insert(
                'INSERT INTO stok_hareketleri (urun_id, warehouse_id, hareket_turu, miktar_degisimi, birim_maliyet, referans_turu, referans_id, aciklama, created_by, created_at)
                 VALUES (:uid, :wid, :ht, :md, :bm, :rt, :rid, :ac, :cb, :ca)',
                [
                    ':uid' => $urunId,
                    ':wid' => $warehouseId,
                    ':ht' => $hareketTuru,
                    ':md' => $miktarDegisimi,
                    ':bm' => $birimMaliyet,
                    ':rt' => $referansTuru,
                    ':rid' => $referansId,
                    ':ac' => $aciklama,
                    ':cb' => $userId,
                    ':ca' => $createdAt,
                ]
            );
        }

        return $this->db->insert(
            'INSERT INTO stok_hareketleri (urun_id, warehouse_id, hareket_turu, miktar_degisimi, birim_maliyet, referans_turu, referans_id, aciklama, created_by)
             VALUES (:uid, :wid, :ht, :md, :bm, :rt, :rid, :ac, :cb)',
            [
                ':uid' => $urunId,
                ':wid' => $warehouseId,
                ':ht' => $hareketTuru,
                ':md' => $miktarDegisimi,
                ':bm' => $birimMaliyet,
                ':rt' => $referansTuru,
                ':rid' => $referansId,
                ':ac' => $aciklama,
                ':cb' => $userId,
            ]
        );
    }

    public function transferBetweenWarehouses(
        int $urunId,
        int $fromWarehouseId,
        int $toWarehouseId,
        float $quantity,
        ?string $note,
        array $user
    ): void {
        if ($fromWarehouseId === $toWarehouseId) {
            throw new InvalidArgumentException('Kaynak ve hedef depo aynı olamaz.');
        }
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Transfer miktarı sıfırdan büyük olmalıdır.');
        }

        $this->db->transaction(function () use ($urunId, $fromWarehouseId, $toWarehouseId, $quantity, $note, $user): void {
            $current = $this->getCurrentStock($urunId, $fromWarehouseId);
            if ($current < $quantity) {
                throw new InvalidArgumentException("Kaynak depoda yetersiz stok. Mevcut: {$current}, İstenen: {$quantity}");
            }

            $desc = $note ? "Depo transferi: {$note}" : 'Depolar arası transfer';
            $this->recordMovement($urunId, $fromWarehouseId, 'transfer_cikis', -$quantity, null, 'transfer', $toWarehouseId, $desc, (int)$user['id']);
            $this->recordMovement($urunId, $toWarehouseId, 'transfer_giris', $quantity, null, 'transfer', $fromWarehouseId, $desc, (int)$user['id']);

            $this->audit->log($user, 'transfer', 'urunler', $urunId, null, [
                'from_warehouse' => $fromWarehouseId,
                'to_warehouse' => $toWarehouseId,
                'quantity' => $quantity,
            ]);
        });
    }

    public function adjustStock(int $urunId, int $warehouseId, float $delta, string $reason, array $user): void
    {
        if ($delta === 0.0) {
            throw new InvalidArgumentException('Stok düzeltme miktarı 0 olamaz.');
        }
        $this->db->transaction(function () use ($urunId, $warehouseId, $delta, $reason, $user): void {
            $this->recordMovement($urunId, $warehouseId, 'sayim_duzeltme', $delta, null, 'sayim', null, $reason, (int)$user['id']);
            $this->audit->log($user, 'adjust_stock', 'urunler', $urunId, null, [
                'warehouse_id' => $warehouseId,
                'delta' => $delta,
                'reason' => $reason,
            ]);
        });
    }
}
