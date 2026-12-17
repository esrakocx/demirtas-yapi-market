<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Pure-PHP valid PDF 1.4 generator for Cari Ekstre (Customer Statement).
 */
final class PdfGenerator
{
    public static function generateCariStatement(array $statement, array $company): string
    {
        $cari = $statement['cari'];
        $lines = [];
        $lines[] = '================================================================================';
        $lines[] = self::ascii($company['title']);
        $lines[] = self::ascii('VKN: ' . $company['vkn'] . ' | ' . $company['tax_office'] . ' | ' . $company['city']);
        $lines[] = '================================================================================';
        $lines[] = self::ascii('CARI HESAP EKSTRESI - Tarih: ' . date('d.m.Y H:i'));
        $lines[] = self::ascii('Cari Kodu : ' . $cari['cari_kodu'] . '   Tipi: ' . strtoupper((string)$cari['tipi']));
        $lines[] = self::ascii('Unvan     : ' . $cari['unvan']);
        $lines[] = self::ascii('VKN/TCKN  : ' . ($cari['vkn_tckn'] ?: '-') . '   Doviz: ' . $cari['doviz']);
        $lines[] = self::ascii('Risk Lim. : ' . ($cari['risk_limiti'] !== null ? number_format((float)$cari['risk_limiti'], 2, ',', '.') . ' TL' : 'Limitsiz'));
        $lines[] = '--------------------------------------------------------------------------------';
        $lines[] = sprintf('%-12s %-14s %-30s %11s %11s %11s', 'Tarih', 'Belge No', 'Aciklama', 'Borc', 'Alacak', 'Bakiye');
        $lines[] = '--------------------------------------------------------------------------------';
        $lines[] = sprintf(
            '%-12s %-14s %-30s %11s %11s %11s',
            '-',
            'DEVIR',
            'Donem Basi Bakiye',
            '',
            '',
            number_format((float)$statement['opening_balance'], 2, ',', '.')
        );

        foreach ($statement['movements'] as $m) {
            $lines[] = sprintf(
                '%-12s %-14s %-30s %11s %11s %11s',
                substr((string)$m['islem_tarihi'], 0, 10),
                self::cut(self::ascii((string)($m['belge_no'] ?? '-')), 14),
                self::cut(self::ascii((string)$m['aciklama']), 30),
                number_format((float)$m['borc_try'], 2, ',', '.'),
                number_format((float)$m['alacak_try'], 2, ',', '.'),
                number_format((float)$m['yuruyen_bakiye'], 2, ',', '.')
            );
        }

        $lines[] = '--------------------------------------------------------------------------------';
        $lines[] = self::ascii('Kapanis Bakiyesi (TRY): ' . number_format((float)$statement['closing_balance'], 2, ',', '.') . ' TL');
        $ag = $statement['aging'];
        $lines[] = self::ascii(sprintf(
            'Yaslandirma -> 0-30g: %.2f | 31-60g: %.2f | 61-90g: %.2f | 90+g: %.2f',
            $ag['0_30'],
            $ag['31_60'],
            $ag['61_90'],
            $ag['90_plus']
        ));
        $lines[] = '================================================================================';

        return self::renderMonospacePdf($lines);
    }

    private static function renderMonospacePdf(array $lines): string
    {
        $linesPerPage = 54;
        $chunks = array_chunk($lines, $linesPerPage);
        if (empty($chunks)) {
            $chunks = [['Bos ekstre']];
        }

        $objects = [];
        // 1: Catalog, 2: Pages, 3: Font (Courier)
        $pageObjectIds = [];
        $nextId = 4;

        foreach ($chunks as $pageLines) {
            $contentStream = "BT\n/F1 8.5 Tf\n36 800 Td\n13 TL\n";
            foreach ($pageLines as $idx => $line) {
                $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
                if ($idx === 0) {
                    $contentStream .= "({$escaped}) Tj\n";
                } else {
                    $contentStream .= "T* ({$escaped}) Tj\n";
                }
            }
            $contentStream .= "ET";

            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageObjectIds[] = $pageId;

            $objects[$contentId] = "<< /Length " . strlen($contentStream) . " >>\nstream\n{$contentStream}\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
        }

        $kids = implode(' ', array_map(static fn(int $id): string => "{$id} 0 R", $pageObjectIds));
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count " . count($pageObjectIds) . " >>";
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>";

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $total = count($objects) + 1;
        $pdf .= "xref\n0 {$total}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $total; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    private static function ascii(string $text): string
    {
        return strtr($text, [
            'ğ' => 'g', 'Ğ' => 'G',
            'ü' => 'u', 'Ü' => 'U',
            'ş' => 's', 'Ş' => 'S',
            'ı' => 'i', 'İ' => 'I',
            'ö' => 'o', 'Ö' => 'O',
            'ç' => 'c', 'Ç' => 'C',
            '₺' => 'TL', '€' => 'EUR',
        ]);
    }

    private static function cut(string $text, int $len): string
    {
        return strlen($text) > $len ? substr($text, 0, $len - 2) . '..' : $text;
    }
}
