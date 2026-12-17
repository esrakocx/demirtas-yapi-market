<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final class AgingCalculator
{
    /**
     * Computes FIFO open-receivables aging buckets:
     * - vadesi_gelmemis: due_date > asOfDate
     * - bucket_0_30: 0..30 days overdue (including due today)
     * - bucket_31_60: 31..60 days overdue
     * - bucket_61_90: 61..90 days overdue
     * - bucket_90_plus: >90 days overdue
     *
     * @param array<int, array{islem_tarihi: string, vade_tarihi?: ?string, borc_try: float, alacak_try: float}> $movements
     */
    public static function calculate(array $movements, ?string $asOfDate = null): array
    {
        $asOf = new DateTimeImmutable($asOfDate ?? date('Y-m-d'));

        $debits = [];
        $totalCredits = 0.0;

        // Sort chronologically by islem_tarihi for deterministic FIFO allocation
        usort($movements, static fn(array $a, array $b): int => strcmp($a['islem_tarihi'], $b['islem_tarihi']));

        foreach ($movements as $m) {
            $borc = round((float)($m['borc_try'] ?? 0), 2);
            $alacak = round((float)($m['alacak_try'] ?? 0), 2);

            if ($borc > 0) {
                $debits[] = [
                    'amount' => $borc,
                    'ref_date' => !empty($m['vade_tarihi']) ? $m['vade_tarihi'] : $m['islem_tarihi'],
                ];
            }
            if ($alacak > 0) {
                $totalCredits = round($totalCredits + $alacak, 2);
            }
        }

        // FIFO apply credits against oldest debits
        $remainingCredit = $totalCredits;
        foreach ($debits as &$d) {
            if ($remainingCredit <= 0) {
                break;
            }
            $applied = min($d['amount'], $remainingCredit);
            $d['amount'] = round($d['amount'] - $applied, 2);
            $remainingCredit = round($remainingCredit - $applied, 2);
        }
        unset($d);

        $buckets = [
            'vadesi_gelmemis' => 0.0,
            '0_30' => 0.0,
            '31_60' => 0.0,
            '61_90' => 0.0,
            '90_plus' => 0.0,
            'toplam_acik_alacak' => 0.0,
            'vadesi_gecmis_toplam' => 0.0,
            'fazla_odeme_alacak_bakiyesi' => $remainingCredit,
        ];

        foreach ($debits as $d) {
            if ($d['amount'] <= 0) {
                continue;
            }
            $ref = new DateTimeImmutable($d['ref_date']);
            $diffDays = (int)$ref->diff($asOf)->format('%r%a');

            if ($diffDays < 0) {
                $buckets['vadesi_gelmemis'] = round($buckets['vadesi_gelmemis'] + $d['amount'], 2);
            } elseif ($diffDays <= 30) {
                $buckets['0_30'] = round($buckets['0_30'] + $d['amount'], 2);
            } elseif ($diffDays <= 60) {
                $buckets['31_60'] = round($buckets['31_60'] + $d['amount'], 2);
            } elseif ($diffDays <= 90) {
                $buckets['61_90'] = round($buckets['61_90'] + $d['amount'], 2);
            } else {
                $buckets['90_plus'] = round($buckets['90_plus'] + $d['amount'], 2);
            }

            $buckets['toplam_acik_alacak'] = round($buckets['toplam_acik_alacak'] + $d['amount'], 2);
            if ($diffDays > 0) {
                $buckets['vadesi_gecmis_toplam'] = round($buckets['vadesi_gecmis_toplam'] + $d['amount'], 2);
            }
        }

        return $buckets;
    }
}
