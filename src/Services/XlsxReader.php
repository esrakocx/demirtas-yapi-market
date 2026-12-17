<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Pure-PHP XLSX reader built on ZipArchive + SimpleXML (no external Composer dependencies).
 */
final class XlsxReader
{
    /**
     * Reads all sheets from an .xlsx file into ['SheetName' => [row1, row2, ...]].
     */
    public static function readSheets(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Excel dosyası bulunamadı: {$filePath}");
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("XLSX arşivi açılamadı: {$filePath}");
        }

        try {
            $sharedStrings = self::readSharedStrings($zip);
            $sheetTargets = self::readSheetTargets($zip);
            $result = [];

            foreach ($sheetTargets as $sheetName => $xmlPath) {
                $rawXml = $zip->getFromName($xmlPath);
                if ($rawXml === false) {
                    continue;
                }
                $result[$sheetName] = self::parseWorksheet($rawXml, $sharedStrings);
            }

            return $result;
        } finally {
            $zip->close();
        }
    }

    private static function readSharedStrings(ZipArchive $zip): array
    {
        $xmlContent = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlContent === false) {
            return [];
        }
        $xml = simplexml_load_string($xmlContent);
        if ($xml === false) {
            return [];
        }

        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string)$si->t;
            } else {
                $buf = '';
                foreach ($si->r as $r) {
                    $buf .= (string)$r->t;
                }
                $strings[] = $buf;
            }
        }
        return $strings;
    }

    private static function readSheetTargets(ZipArchive $zip): array
    {
        $wbContent = $zip->getFromName('xl/workbook.xml');
        $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbContent === false || $relsContent === false) {
            throw new RuntimeException('Geçersiz XLSX yapısı (workbook.xml eksik).');
        }

        $wb = new SimpleXMLElement($wbContent);
        $wb->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $rels = new SimpleXMLElement($relsContent);

        $relMap = [];
        foreach ($rels->Relationship as $rel) {
            $relMap[(string)$rel['Id']] = ltrim((string)$rel['Target'], '/');
        }

        $targets = [];
        foreach ($wb->sheets->sheet as $sheet) {
            $name = (string)$sheet['name'];
            $attrs = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rid = (string)($attrs['id'] ?? '');
            if ($rid !== '' && isset($relMap[$rid])) {
                $path = $relMap[$rid];
                if (!str_starts_with($path, 'xl/')) {
                    $path = 'xl/' . $path;
                }
                $targets[$name] = $path;
            }
        }
        return $targets;
    }

    private static function parseWorksheet(string $xmlContent, array $sharedStrings): array
    {
        $xml = simplexml_load_string($xmlContent);
        if ($xml === false || !isset($xml->sheetData)) {
            return [];
        }

        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            $rowIndex = (int)($row['r'] ?? (count($rows) + 1));
            $cells = [];
            $maxCol = 0;

            foreach ($row->c as $c) {
                $ref = (string)$c['r'];
                $colIdx = self::colIndexFromRef($ref);
                if ($colIdx > $maxCol) {
                    $maxCol = $colIdx;
                }

                $type = (string)$c['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)$c->v;
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = isset($c->is->t) ? (string)$c->is->t : '';
                } elseif ($type === 'b') {
                    $val = ((string)$c->v === '1') ? '1' : '0';
                } else {
                    $val = isset($c->v) ? (string)$c->v : '';
                }
                $cells[$colIdx] = $val;
            }

            $denseRow = [];
            for ($i = 0; $i <= $maxCol; $i++) {
                $denseRow[$i] = $cells[$i] ?? '';
            }
            $rows[$rowIndex] = $denseRow;
        }

        ksort($rows);
        return $rows;
    }

    private static function colIndexFromRef(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $idx = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return $idx - 1;
    }
}
