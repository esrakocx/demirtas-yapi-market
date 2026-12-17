<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;

final class TaxAndDiscountCalculator
{
    /**
     * Calculates line totals, pro-rated general discount across mixed VAT rates, and VAT breakdown.
     *
     * Each input line expects:
     * - quantity (float > 0)
     * - unit_price (float >= 0, KDV hariç)
     * - line_discount_pct (float 0..100, default 0)
     * - vat_rate (float 0..100, e.g. 20, 10, 1)
     */
    public static function calculate(array $lines, float $generalDiscountPct = 0.0): array
    {
        if (empty($lines)) {
            throw new InvalidArgumentException('En az bir satır gereklidir.');
        }
        if ($generalDiscountPct < 0 || $generalDiscountPct > 100) {
            throw new InvalidArgumentException('Genel iskonto oranı %0 ile %100 arasında olmalıdır.');
        }

        $computedLines = [];
        $grossSubtotal = 0.0;
        $lineDiscountTotal = 0.0;
        $afterLineSubtotal = 0.0;
        $largestLineIdx = 0;
        $largestAfterLine = -1.0;

        foreach ($lines as $idx => $line) {
            $qty = (float)($line['quantity'] ?? 0);
            $unitPrice = (float)($line['unit_price'] ?? 0);
            $lineDiscPct = (float)($line['line_discount_pct'] ?? 0);
            $vatRate = (float)($line['vat_rate'] ?? 20);

            if ($qty <= 0) {
                throw new InvalidArgumentException('Satır miktarı sıfırdan büyük olmalıdır.');
            }
            if ($unitPrice < 0) {
                throw new InvalidArgumentException('Birim fiyat negatif olamaz.');
            }
            if ($lineDiscPct < 0 || $lineDiscPct > 100) {
                throw new InvalidArgumentException('Satır iskonto oranı %0 ile %100 arasında olmalıdır.');
            }
            if ($vatRate < 0 || $vatRate > 100) {
                throw new InvalidArgumentException('KDV oranı geçersiz.');
            }

            $gross = round($qty * $unitPrice, 2);
            $lineDisc = round($gross * ($lineDiscPct / 100.0), 2);
            $afterLine = round($gross - $lineDisc, 2);

            $grossSubtotal = round($grossSubtotal + $gross, 2);
            $lineDiscountTotal = round($lineDiscountTotal + $lineDisc, 2);
            $afterLineSubtotal = round($afterLineSubtotal + $afterLine, 2);

            if ($afterLine > $largestAfterLine) {
                $largestAfterLine = $afterLine;
                $largestLineIdx = count($computedLines);
            }

            $computedLines[] = [
                'input' => $line,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'line_discount_pct' => $lineDiscPct,
                'vat_rate' => $vatRate,
                'gross_amount' => $gross,
                'line_discount_amount' => $lineDisc,
                'after_line_amount' => $afterLine,
                'general_discount_share' => 0.0,
                'tax_base' => $afterLine,
                'vat_amount' => 0.0,
                'line_total' => 0.0,
            ];
        }

        // Pro-rate general discount across lines so mixed-VAT invoices calculate exact tax bases
        $generalDiscountTotal = round($afterLineSubtotal * ($generalDiscountPct / 100.0), 2);
        if ($generalDiscountTotal > 0 && $afterLineSubtotal > 0) {
            $allocated = 0.0;
            foreach ($computedLines as $i => &$cLine) {
                $share = round(($cLine['after_line_amount'] / $afterLineSubtotal) * $generalDiscountTotal, 2);
                $cLine['general_discount_share'] = $share;
                $allocated = round($allocated + $share, 2);
            }
            unset($cLine);

            // Reconcile 0.01 rounding residual on largest net line
            $diff = round($generalDiscountTotal - $allocated, 2);
            if ($diff !== 0.0) {
                $computedLines[$largestLineIdx]['general_discount_share'] = round(
                    $computedLines[$largestLineIdx]['general_discount_share'] + $diff,
                    2
                );
            }
        }

        $taxBaseTotal = 0.0;
        $vatTotal = 0.0;
        $grandTotal = 0.0;
        $vatBreakdown = [];

        foreach ($computedLines as &$cLine) {
            $taxBase = round($cLine['after_line_amount'] - $cLine['general_discount_share'], 2);
            $vatAmount = round($taxBase * ($cLine['vat_rate'] / 100.0), 2);
            $lineTotal = round($taxBase + $vatAmount, 2);

            $cLine['tax_base'] = $taxBase;
            $cLine['vat_amount'] = $vatAmount;
            $cLine['line_total'] = $lineTotal;

            $taxBaseTotal = round($taxBaseTotal + $taxBase, 2);
            $vatTotal = round($vatTotal + $vatAmount, 2);
            $grandTotal = round($grandTotal + $lineTotal, 2);

            $rateKey = number_format($cLine['vat_rate'], 2, '.', '');
            if (!isset($vatBreakdown[$rateKey])) {
                $vatBreakdown[$rateKey] = [
                    'vat_rate' => $cLine['vat_rate'],
                    'tax_base' => 0.0,
                    'vat_amount' => 0.0,
                ];
            }
            $vatBreakdown[$rateKey]['tax_base'] = round($vatBreakdown[$rateKey]['tax_base'] + $taxBase, 2);
            $vatBreakdown[$rateKey]['vat_amount'] = round($vatBreakdown[$rateKey]['vat_amount'] + $vatAmount, 2);
        }
        unset($cLine);

        return [
            'lines' => $computedLines,
            'ara_toplam' => $grossSubtotal,
            'satir_iskonto_toplam' => $lineDiscountTotal,
            'genel_iskonto_orani' => $generalDiscountPct,
            'genel_iskonto_toplam' => $generalDiscountTotal,
            'iskonto_toplam' => round($lineDiscountTotal + $generalDiscountTotal, 2),
            'kdv_matrahi' => $taxBaseTotal,
            'kdv_toplam' => $vatTotal,
            'genel_toplam' => $grandTotal,
            'vat_breakdown' => array_values($vatBreakdown),
        ];
    }
}
