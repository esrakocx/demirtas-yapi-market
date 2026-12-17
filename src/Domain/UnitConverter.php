<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

final class UnitConverter
{
    private const UNIT_ALIASES = [
        'torba' => 'TORBA',
        'trb' => 'TORBA',
        'kg' => 'KG',
        'kilo' => 'KG',
        'kilogram' => 'KG',
        'ton' => 'TON',
        'adet' => 'ADET',
        'adt' => 'ADET',
        'ad' => 'ADET',
        'ad.' => 'ADET',
        'm2' => 'M2',
        'm²' => 'M2',
        'metrekare' => 'M2',
        'm' => 'M',
        'mt' => 'M',
        'metre' => 'M',
        'kutu' => 'KUTU',
        'kt' => 'KUTU',
        'paket' => 'PAKET',
        'pk' => 'PAKET',
        'kova' => 'KOVA',
        'rulo' => 'RULO',
        'makara' => 'MAKARA',
        'boy' => 'BOY',
    ];

    public static function normalizeUnit(string $raw): string
    {
        $clean = mb_strtolower(trim($raw), 'UTF-8');
        $clean = rtrim($clean, '.');
        return self::UNIT_ALIASES[$clean] ?? mb_strtoupper(trim($raw), 'UTF-8');
    }

    /**
     * Parses Excel "Birim Çevrim" strings like:
     * "1 torba = 50 kg", "1 ton = 1000 kg", "1 kutu = 1,44 m²", "1 boy = 4 m", "1 paket = 6 adet"
     * Returns ['alt_birim' => ?string, 'factor' => float] where 1 [unit or alt] relates cleanly.
     *
     * Note on direction:
     * - For products stored in TORBA with "1 torba = 50 kg": alt_birim = 'KG', factor = 50.0 (1 TORBA = 50 KG)
     * - For products stored in KG with "1 ton = 1000 kg": alt_birim = 'TON', factor = 1000.0 (1 TON = 1000 KG)
     * - For products stored in M2 with "1 kutu = 1,44 m²": alt_birim = 'KUTU', factor = 1.44 (1 KUTU = 1.44 M2)
     * - For products stored in M with "1 boy = 4 m" or "1 makara = 100 m": alt_birim = 'BOY'/'MAKARA', factor = 4.0 / 100.0
     */
    public static function parseConversionRule(string $baseUnit, ?string $conversionText, ?string $productName = null): array
    {
        $base = self::normalizeUnit($baseUnit);
        $text = trim((string)$conversionText);

        if ($text !== '' && preg_match('/1\s*([^\d=\s]+)\s*=\s*([0-9.,]+)\s*([^\d=\s]+)/u', $text, $m)) {
            $leftUnit = self::normalizeUnit($m[1]);
            $num = (float)str_replace(',', '.', str_replace('.', '', str_contains($m[2], ',') ? $m[2] : str_replace('.', ',', $m[2])));
            // Safer decimal parse for "1,44" or "1000" or "50"
            $rawNum = trim($m[2]);
            if (str_contains($rawNum, ',')) {
                $num = (float)str_replace(',', '.', str_replace('.', '', $rawNum));
            } else {
                $num = (float)$rawNum;
            }
            $rightUnit = self::normalizeUnit($m[3]);

            if ($num > 0) {
                if ($leftUnit === $base) {
                    // e.g. Base=TORBA, "1 torba = 50 kg" -> 1 base = 50 alt_birim
                    return ['alt_birim' => $rightUnit, 'factor' => $num, 'mode' => 'base_equals_factor_alt'];
                }
                if ($rightUnit === $base) {
                    // e.g. Base=KG, "1 ton = 1000 kg" -> 1 alt_birim = 1000 base
                    return ['alt_birim' => $leftUnit, 'factor' => $num, 'mode' => 'alt_equals_factor_base'];
                }
            }
        }

        // Smart inference from product name for missing Excel conversions (e.g. "Çimento ... 25 kg")
        if ($base === 'TORBA' && $productName && preg_match('/(\d+(?:[.,]\d+)?)\s*kg\b/iu', $productName, $pm)) {
            $kg = (float)str_replace(',', '.', $pm[1]);
            if ($kg > 0) {
                return ['alt_birim' => 'KG', 'factor' => $kg, 'mode' => 'base_equals_factor_alt', 'inferred' => true];
            }
        }
        if ($base === 'KG' && $productName && str_contains(mb_strtolower($productName, 'UTF-8'), 'demir')) {
            return ['alt_birim' => 'TON', 'factor' => 1000.0, 'mode' => 'alt_equals_factor_base', 'inferred' => true];
        }

        return ['alt_birim' => null, 'factor' => 1.0, 'mode' => 'none'];
    }

    /**
     * Converts a quantity entered in `$fromUnit` into the product's `$baseUnit`.
     *
     * Supports:
     * - Base=TORBA, alt=KG, factor=50: 100 KG -> 2 TORBA; 2 TORBA -> 2 TORBA
     * - Base=KG, alt=TON, factor=1000: 1.5 TON -> 1500 KG; 500 KG -> 500 KG
     * - Base=M2, alt=KUTU, factor=1.44: 10 KUTU -> 14.4 M2
     * - Base=M, alt=BOY/MAKARA/RULO, factor=4/100: 5 MAKARA -> 500 M
     */
    public static function toBaseQuantity(
        float $quantity,
        string $fromUnit,
        string $baseUnit,
        ?string $altUnit,
        float $factor
    ): float {
        $from = self::normalizeUnit($fromUnit);
        $base = self::normalizeUnit($baseUnit);
        $alt = $altUnit !== null ? self::normalizeUnit($altUnit) : null;

        if ($from === $base) {
            return round($quantity, 4);
        }

        if ($factor <= 0) {
            throw new InvalidArgumentException('Geçersiz birim çevrim katsayısı.');
        }

        // Direct KG <-> TON universal conversion even if alt is different
        if ($base === 'KG' && $from === 'TON') {
            return round($quantity * 1000.0, 4);
        }
        if ($base === 'TON' && $from === 'KG') {
            return round($quantity / 1000.0, 4);
        }

        // TORBA <-> TON when alt=KG (e.g. 1 torba = 50 kg, 1 ton = 1000 kg -> 1 ton = 20 torba)
        if ($base === 'TORBA' && $alt === 'KG' && $from === 'TON') {
            return round(($quantity * 1000.0) / $factor, 4);
        }

        if ($alt !== null && $from === $alt) {
            // If base is TORBA and alt is KG (1 torba = 50 kg), factor=50 means 1 base = 50 alt -> quantity / 50
            // If base is KG and alt is TON (1 ton = 1000 kg), factor=1000 means 1 alt = 1000 base -> quantity * 1000
            if ($base === 'TORBA' && $alt === 'KG') {
                return round($quantity / $factor, 4);
            }
            if ($base === 'KUTU' && $alt === 'ADET') {
                return round($quantity / $factor, 4);
            }
            if ($base === 'PAKET' && $alt === 'ADET') {
                return round($quantity / $factor, 4);
            }
            return round($quantity * $factor, 4);
        }

        throw new InvalidArgumentException("Desteklenmeyen birim dönüşümü: {$from} -> {$base}");
    }

    /**
     * Converts a quantity from `$baseUnit` to `$targetUnit` (e.g., TORBA -> KG or KG -> TON).
     */
    public static function fromBaseQuantity(
        float $baseQuantity,
        string $targetUnit,
        string $baseUnit,
        ?string $altUnit,
        float $factor
    ): float {
        $target = self::normalizeUnit($targetUnit);
        $base = self::normalizeUnit($baseUnit);
        $alt = $altUnit !== null ? self::normalizeUnit($altUnit) : null;

        if ($target === $base) {
            return round($baseQuantity, 4);
        }
        if ($base === 'KG' && $target === 'TON') {
            return round($baseQuantity / 1000.0, 4);
        }
        if ($base === 'TON' && $target === 'KG') {
            return round($baseQuantity * 1000.0, 4);
        }
        if ($base === 'TORBA' && $alt === 'KG' && $target === 'TON') {
            return round(($baseQuantity * $factor) / 1000.0, 4);
        }
        if ($alt !== null && $target === $alt) {
            if (($base === 'TORBA' && $alt === 'KG') || ($base === 'KUTU' && $alt === 'ADET') || ($base === 'PAKET' && $alt === 'ADET')) {
                return round($baseQuantity * $factor, 4);
            }
            return round($baseQuantity / $factor, 4);
        }

        throw new InvalidArgumentException("Desteklenmeyen birim dönüşümü: {$base} -> {$target}");
    }
}
