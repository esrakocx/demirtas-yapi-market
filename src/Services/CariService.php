<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLogger;
use App\Core\Database;
use App\Domain\AgingCalculator;
use InvalidArgumentException;

final class CariService
{
    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private TcmbService $tcmb
    ) {
    }

    public function listCariler(?string $search = null, ?string $tipi = null): array
    {
        $where = [];
        $params = [];
        if ($search !== null && trim($search) !== '') {
            $where[] = '(c.cari_kodu LIKE :q OR c.unvan LIKE :q OR c.vkn_tckn LIKE :q)';
            $params[':q'] = '%' . trim($search) . '%';
        }
        if ($tipi !== null && $tipi !== '') {
            $where[] = 'c.tipi = :tipi';
            $params[':tipi'] = $tipi;
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        return $this->db->fetchAll(
            "SELECT c.*,
                COALESCE((SELECT SUM(borc_try - alacak_try) FROM cari_hareketler ch WHERE ch.cari_id = c.id), 0) AS bakiye_try,
                COALESCE((SELECT SUM(borc_doviz - alacak_doviz) FROM cari_hareketler ch WHERE ch.cari_id = c.id), 0) AS bakiye_doviz,
                COALESCE((SELECT SUM(tutar) FROM cekler ck WHERE ck.cari_id = c.id AND ck.durum = 'portfoyde'), 0) AS portfoy_cek_toplam,
                COALESCE((SELECT SUM(genel_toplam) FROM siparisler s WHERE s.cari_id = c.id AND s.durum IN ('onayli', 'kismi_sevk')), 0) AS acik_siparis_toplam
             FROM cariler c
             {$whereSql}
             ORDER BY c.cari_kodu ASC",
            $params
        );
    }

    public function getCari(int $cariId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM cariler WHERE id = :id', [':id' => $cariId]);
    }

    public function getRiskSummary(int $cariId): array
    {
        $cari = $this->getCari($cariId);
        if (!$cari) {
            throw new InvalidArgumentException('Cari hesap bulunamadı.');
        }

        $bakiyeTry = (float)$this->db->fetchValue(
            'SELECT COALESCE(SUM(borc_try - alacak_try), 0) FROM cari_hareketler WHERE cari_id = :id',
            [':id' => $cariId]
        );
        $bakiyeDoviz = (float)$this->db->fetchValue(
            'SELECT COALESCE(SUM(borc_doviz - alacak_doviz), 0) FROM cari_hareketler WHERE cari_id = :id',
            [':id' => $cariId]
        );
        $portfoyCek = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(tutar), 0) FROM cekler WHERE cari_id = :id AND durum = 'portfoyde'",
            [':id' => $cariId]
        );
        $acikSiparis = (float)$this->db->fetchValue(
            "SELECT COALESCE(SUM(genel_toplam), 0) FROM siparisler WHERE cari_id = :id AND durum IN ('onayli', 'kismi_sevk')",
            [':id' => $cariId]
        );

        $riskLimiti = $cari['risk_limiti'] !== null ? (float)$cari['risk_limiti'] : null;
        $kullanilanRisk = round(max(0.0, $bakiyeTry) + $portfoyCek + $acikSiparis, 2);

        return [
            'cari' => $cari,
            'bakiye_try' => round($bakiyeTry, 2),
            'bakiye_doviz' => round($bakiyeDoviz, 2),
            'portfoy_cek_toplam' => round($portfoyCek, 2),
            'acik_siparis_toplam' => round($acikSiparis, 2),
            'kullanilan_risk' => $kullanilanRisk,
            'risk_limiti' => $riskLimiti,
            'kalan_limit' => $riskLimiti !== null ? round($riskLimiti - $kullanilanRisk, 2) : null,
            'limit_asildi' => $riskLimiti !== null && $kullanilanRisk > $riskLimiti,
        ];
    }

    public function getStatement(int $cariId, ?string $fromDate = null, ?string $toDate = null): array
    {
        $cari = $this->getCari($cariId);
        if (!$cari) {
            throw new InvalidArgumentException('Cari hesap bulunamadı.');
        }

        $openingBalance = 0.0;
        $params = [':id' => $cariId];
        $whereDate = '';

        if ($fromDate !== null && $fromDate !== '') {
            $openingBalance = (float)$this->db->fetchValue(
                'SELECT COALESCE(SUM(borc_try - alacak_try), 0) FROM cari_hareketler WHERE cari_id = :id AND islem_tarihi < :from',
                [':id' => $cariId, ':from' => $fromDate]
            );
            $whereDate .= ' AND islem_tarihi >= :from';
            $params[':from'] = $fromDate;
        }
        if ($toDate !== null && $toDate !== '') {
            $whereDate .= ' AND islem_tarihi <= :to';
            $params[':to'] = $toDate;
        }

        $movements = $this->db->fetchAll(
            "SELECT * FROM cari_hareketler WHERE cari_id = :id {$whereDate} ORDER BY islem_tarihi ASC, id ASC",
            $params
        );

        $running = round($openingBalance, 2);
        foreach ($movements as &$m) {
            $running = round($running + (float)$m['borc_try'] - (float)$m['alacak_try'], 2);
            $m['yuruyen_bakiye'] = $running;
        }
        unset($m);

        $aging = AgingCalculator::calculate(
            $this->db->fetchAll('SELECT islem_tarihi, vade_tarihi, borc_try, alacak_try FROM cari_hareketler WHERE cari_id = :id', [':id' => $cariId])
        );

        return [
            'cari' => $cari,
            'opening_balance' => round($openingBalance, 2),
            'closing_balance' => $running,
            'movements' => $movements,
            'aging' => $aging,
        ];
    }

    public function getAgingReport(?string $asOfDate = null): array
    {
        $customers = $this->db->fetchAll(
            "SELECT * FROM cariler WHERE tipi IN ('musteri', 'her_ikisi') ORDER BY unvan ASC"
        );
        $allMovements = $this->db->fetchAll(
            'SELECT cari_id, islem_tarihi, vade_tarihi, borc_try, alacak_try FROM cari_hareketler ORDER BY islem_tarihi ASC'
        );

        $grouped = [];
        foreach ($allMovements as $m) {
            $grouped[(int)$m['cari_id']][] = $m;
        }

        $rows = [];
        $totals = ['0_30' => 0.0, '31_60' => 0.0, '61_90' => 0.0, '90_plus' => 0.0, 'vadesi_gelmemis' => 0.0, 'toplam_acik_alacak' => 0.0];
        foreach ($customers as $c) {
            $movs = $grouped[(int)$c['id']] ?? [];
            if (empty($movs)) {
                continue;
            }
            $aging = AgingCalculator::calculate($movs, $asOfDate);
            if ($aging['toplam_acik_alacak'] <= 0) {
                continue;
            }
            $rows[] = [
                'cari_id' => (int)$c['id'],
                'cari_kodu' => $c['cari_kodu'],
                'unvan' => $c['unvan'],
                'durum' => $c['durum'],
                'aging' => $aging,
            ];
            foreach ($totals as $k => $v) {
                $totals[$k] = round($v + $aging[$k], 2);
            }
        }

        usort($rows, static fn($a, $b) => $b['aging']['toplam_acik_alacak'] <=> $a['aging']['toplam_acik_alacak']);
        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Revalues EUR cari accounts against today's TCMB rate and posts exchange difference (kur farkı).
     */
    public function revalueEurAccount(int $cariId, array $user): array
    {
        $cari = $this->getCari($cariId);
        if (!$cari || strtoupper((string)$cari['doviz']) !== 'EUR') {
            throw new InvalidArgumentException('Kur farkı değerlemesi yalnızca EUR cariler için yapılır.');
        }

        $rate = $this->tcmb->getLatestEurRate();
        $currentRate = (float)$rate['forex_selling'];

        $sums = $this->db->fetchOne(
            'SELECT COALESCE(SUM(borc_doviz - alacak_doviz), 0) AS net_eur,
                    COALESCE(SUM(borc_try - alacak_try), 0) AS net_try
             FROM cari_hareketler WHERE cari_id = :id',
            [':id' => $cariId]
        );

        $netEur = round((float)$sums['net_eur'], 2);
        $currentBookTry = round((float)$sums['net_try'], 2);
        $revaluedTry = round($netEur * $currentRate, 2);
        $diffTry = round($revaluedTry - $currentBookTry, 2);

        if (abs($diffTry) < 0.01) {
            return ['diff_try' => 0.0, 'rate' => $currentRate, 'posted' => false];
        }

        $borcTry = $diffTry > 0 ? $diffTry : 0.0;
        $alacakTry = $diffTry < 0 ? abs($diffTry) : 0.0;

        $this->db->insert(
            'INSERT INTO cari_hareketler (cari_id, islem_tarihi, vade_tarihi, belge_turu, belge_no, aciklama, doviz, kur, borc_doviz, alacak_doviz, borc_try, alacak_try, created_by)
             VALUES (:cid, :dt, :dt, :bt, :bno, :ac, :dv, :kur, 0, 0, :bt_try, :al_try, :cb)',
            [
                ':cid' => $cariId,
                ':dt' => date('Y-m-d'),
                ':bt' => 'kur_farki',
                ':bno' => 'KF-' . date('Ymd'),
                ':ac' => sprintf('TCMB EUR kur farkı değerlemesi (Kur: %.4f)', $currentRate),
                ':dv' => 'EUR',
                ':kur' => $currentRate,
                ':bt_try' => $borcTry,
                ':al_try' => $alacakTry,
                ':cb' => (int)$user['id'],
            ]
        );

        $this->audit->log($user, 'revalue_fx', 'cariler', $cariId, null, [
            'rate' => $currentRate,
            'diff_try' => $diffTry,
        ]);

        return ['diff_try' => $diffTry, 'rate' => $currentRate, 'posted' => true];
    }

    public function createCari(array $data, array $user): int
    {
        $kodu = trim((string)($data['cari_kodu'] ?? ''));
        $unvan = trim((string)($data['unvan'] ?? ''));
        if ($kodu === '' || $unvan === '') {
            throw new InvalidArgumentException('Cari kodu ve ünvan zorunludur.');
        }

        $id = $this->db->insert(
            'INSERT INTO cariler (cari_kodu, unvan, tipi, vkn_tckn, vergi_dairesi, telefon, eposta, il, ilce, risk_limiti, doviz, durum, odeme_kisiti, notlar)
             VALUES (:ck, :unv, :tp, :vkn, :vd, :tel, :ep, :il, :ilce, :rl, :dv, :dr, :ok, :nt)',
            [
                ':ck' => $kodu,
                ':unv' => $unvan,
                ':tp' => $data['tipi'] ?? 'musteri',
                ':vkn' => $data['vkn_tckn'] ?: null,
                ':vd' => $data['vergi_dairesi'] ?: null,
                ':tel' => $data['telefon'] ?: null,
                ':ep' => $data['eposta'] ?: null,
                ':il' => $data['il'] ?: null,
                ':ilce' => $data['ilce'] ?: null,
                ':rl' => ($data['risk_limiti'] !== '' && $data['risk_limiti'] !== null) ? (float)$data['risk_limiti'] : null,
                ':dv' => $data['doviz'] ?? 'TRY',
                ':dr' => $data['durum'] ?? 'aktif',
                ':ok' => $data['odeme_kisiti'] ?? 'serbest',
                ':nt' => $data['notlar'] ?: null,
            ]
        );

        $this->audit->log($user, 'create', 'cariler', $id, null, $data);
        return $id;
    }
}
