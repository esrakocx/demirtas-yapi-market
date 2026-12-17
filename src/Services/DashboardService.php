<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class DashboardService
{
    public function __construct(
        private Database $db,
        private CariService $cari,
        private StockService $stock
    ) {
    }

    public function getPatronDashboard(?string $today = null): array
    {
        $today = $today ?: date('Y-m-d');

        $dailySales = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(genel_toplam), 0) FROM faturalar WHERE fatura_tipi = 'satis' AND fatura_tarihi = :d",
            [':d' => $today]
        );
        $dailyCollections = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(tutar_try), 0) FROM tahsilatlar WHERE islem_yonu = 'tahsilat' AND islem_tarihi = :d",
            [':d' => $today]
        );

        $aging = $this->cari->getAgingReport($today);
        $criticalStocks = $this->stock->getCriticalAlerts();

        $pendingApprovals = $this->db->fetchAll(
            "SELECT s.*, c.unvan, c.cari_kodu, c.risk_limiti
             FROM siparisler s
             JOIN cariler c ON c.id = s.cari_id
             WHERE s.durum = 'patron_onayi_bekliyor'
             ORDER BY s.created_at DESC"
        );

        // Product-level profitability (invoiced sales vs cost + catalog margin alerts)
        $productProfitability = $this->db->fetchAll(
            "SELECT u.id, u.stok_kodu, u.urun_adi, u.alis_fiyati, u.satis_fiyati,
                    COALESCE(SUM(fs.baz_miktar), 0) AS satilan_miktar,
                    COALESCE(SUM(fs.matrah), 0) AS net_ciro,
                    COALESCE(SUM(fs.baz_miktar * COALESCE(fs.alis_birim_maliyeti, u.alis_fiyati, 0)), 0) AS toplam_maliyet
             FROM urunler u
             LEFT JOIN fatura_satirlari fs ON fs.urun_id = u.id
             GROUP BY u.id
             HAVING satilan_miktar > 0
             ORDER BY (net_ciro - toplam_maliyet) DESC
             LIMIT 15"
        );
        foreach ($productProfitability as &$pp) {
            $rev = (float)$pp['net_ciro'];
            $cost = (float)$pp['toplam_maliyet'];
            $pp['kar'] = round($rev - $cost, 2);
            $pp['kar_marji_pct'] = $rev > 0 ? round((($rev - $cost) / $rev) * 100, 2) : 0.0;
        }
        unset($pp);

        $belowCostCatalog = $this->db->fetchAll(
            'SELECT stok_kodu, urun_adi, alis_fiyati, satis_fiyati FROM urunler
             WHERE aktif = 1 AND alis_fiyati IS NOT NULL AND satis_fiyati IS NOT NULL AND satis_fiyati < alis_fiyati
             ORDER BY (alis_fiyati - satis_fiyati) DESC LIMIT 20'
        );

        $cashFlow30 = $this->get30DayCashFlowForecast($today);

        return [
            'today' => $today,
            'daily_sales' => round($dailySales, 2),
            'daily_collections' => round($dailyCollections, 2),
            'overdue_total' => $aging['totals']['vadesi_gecmis_toplam'] ?? 0.0,
            'aging_totals' => $aging['totals'],
            'top_overdue_customers' => array_slice($aging['rows'], 0, 10),
            'critical_stock_count' => count($criticalStocks),
            'critical_stocks' => array_slice($criticalStocks, 0, 10),
            'pending_approvals' => $pendingApprovals,
            'product_profitability' => $productProfitability,
            'below_cost_catalog' => $belowCostCatalog,
            'cash_flow_30' => $cashFlow30,
        ];
    }

    /**
     * 30-day cash flow forecast calculated from:
     * 1. Portfolio cheques maturing in [today, today + 30 days]
     * 2. Open invoices due in [today, today + 30 days] (capped by customer remaining open receivable)
     */
    public function get30DayCashFlowForecast(?string $today = null): array
    {
        $today = $today ?: date('Y-m-d');
        $endDate = date('Y-m-d', strtotime($today . ' +30 days'));

        $cheques = $this->db->fetchAll(
            "SELECT ck.*, c.unvan
             FROM cekler ck
             JOIN cariler c ON c.id = ck.cari_id
             WHERE ck.durum = 'portfoyde' AND ck.vade_tarihi BETWEEN :t AND :e
             ORDER BY ck.vade_tarihi ASC",
            [':t' => $today, ':e' => $endDate]
        );

        // Open receivables by customer so paid invoices aren't overstated
        $customerBalances = [];
        foreach ($this->db->fetchAll('SELECT cari_id, COALESCE(SUM(borc_try - alacak_try), 0) AS net FROM cari_hareketler GROUP BY cari_id') as $cb) {
            $customerBalances[(int)$cb['cari_id']] = max(0.0, round((float)$cb['net'], 2));
        }

        $invoices = $this->db->fetchAll(
            "SELECT f.*, c.unvan
             FROM faturalar f
             JOIN cariler c ON c.id = f.cari_id
             WHERE f.fatura_tipi = 'satis' AND f.vade_tarihi BETWEEN :t AND :e
             ORDER BY f.vade_tarihi ASC",
            [':t' => $today, ':e' => $endDate]
        );

        // Allocate remaining customer open balance across upcoming invoices
        $remainingByCustomer = $customerBalances;
        $openInvoices = [];
        foreach ($invoices as $inv) {
            $cid = (int)$inv['cari_id'];
            $rem = $remainingByCustomer[$cid] ?? 0.0;
            if ($rem <= 0) {
                continue;
            }
            $expected = min((float)$inv['genel_toplam'], $rem);
            $remainingByCustomer[$cid] = round($rem - $expected, 2);
            $inv['beklenen_tutar'] = round($expected, 2);
            $openInvoices[] = $inv;
        }

        $weekly = [
            '1_7' => ['label' => '1-7 Gün', 'cek' => 0.0, 'fatura' => 0.0, 'toplam' => 0.0],
            '8_15' => ['label' => '8-15 Gün', 'cek' => 0.0, 'fatura' => 0.0, 'toplam' => 0.0],
            '16_22' => ['label' => '16-22 Gün', 'cek' => 0.0, 'fatura' => 0.0, 'toplam' => 0.0],
            '23_30' => ['label' => '23-30 Gün', 'cek' => 0.0, 'fatura' => 0.0, 'toplam' => 0.0],
        ];

        $totalCheque = 0.0;
        $totalInvoice = 0.0;
        $todayTs = strtotime($today);

        foreach ($cheques as $ck) {
            $days = (int)floor((strtotime($ck['vade_tarihi']) - $todayTs) / 86400);
            $bucket = $days <= 7 ? '1_7' : ($days <= 15 ? '8_15' : ($days <= 22 ? '16_22' : '23_30'));
            $amt = round((float)$ck['tutar'], 2);
            $weekly[$bucket]['cek'] = round($weekly[$bucket]['cek'] + $amt, 2);
            $weekly[$bucket]['toplam'] = round($weekly[$bucket]['toplam'] + $amt, 2);
            $totalCheque = round($totalCheque + $amt, 2);
        }

        foreach ($openInvoices as $oi) {
            $days = (int)floor((strtotime($oi['vade_tarihi']) - $todayTs) / 86400);
            $bucket = $days <= 7 ? '1_7' : ($days <= 15 ? '8_15' : ($days <= 22 ? '16_22' : '23_30'));
            $amt = round((float)$oi['beklenen_tutar'], 2);
            $weekly[$bucket]['fatura'] = round($weekly[$bucket]['fatura'] + $amt, 2);
            $weekly[$bucket]['toplam'] = round($weekly[$bucket]['toplam'] + $amt, 2);
            $totalInvoice = round($totalInvoice + $amt, 2);
        }

        return [
            'start_date' => $today,
            'end_date' => $endDate,
            'total_cheque_inflow' => $totalCheque,
            'total_invoice_inflow' => $totalInvoice,
            'total_expected_inflow' => round($totalCheque + $totalInvoice, 2),
            'weekly_buckets' => array_values($weekly),
            'cheques' => $cheques,
            'open_invoices' => $openInvoices,
        ];
    }
}
