<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class TcmbService
{
    public function __construct(private Database $db, private array $config)
    {
    }

    public function getLatestEurRate(bool $forceRefresh = false): array
    {
        $today = date('Y-m-d');
        if (!$forceRefresh) {
            $cached = $this->db->fetchOne(
                "SELECT * FROM exchange_rates WHERE currency = 'EUR' AND rate_date = :d",
                [':d' => $today]
            );
            // A fresh installation is seeded with a safe placeholder so that
            // offline operation remains possible. Do not let that placeholder
            // prevent the first real TCMB request when internet is available.
            if ($cached && !in_array((string)($cached['source'] ?? ''), ['SEED_FALLBACK', 'FALLBACK'], true)) {
                return $cached;
            }
        }

        $fetched = $this->fetchFromTcmb();
        if ($fetched !== null) {
            $existing = $this->db->fetchOne(
                "SELECT id FROM exchange_rates WHERE currency = 'EUR' AND rate_date = :d",
                [':d' => $fetched['rate_date']]
            );
            if ($existing) {
                $this->db->execute(
                    'UPDATE exchange_rates SET forex_buying = :b, forex_selling = :s, source = :src WHERE id = :id',
                    [
                        ':b' => $fetched['forex_buying'],
                        ':s' => $fetched['forex_selling'],
                        ':src' => 'TCMB',
                        ':id' => $existing['id'],
                    ]
                );
            } else {
                $this->db->insert(
                    "INSERT INTO exchange_rates (currency, rate_date, forex_buying, forex_selling, source)
                     VALUES ('EUR', :d, :b, :s, 'TCMB')",
                    [
                        ':d' => $fetched['rate_date'],
                        ':b' => $fetched['forex_buying'],
                        ':s' => $fetched['forex_selling'],
                    ]
                );
            }
            return $this->db->fetchOne(
                "SELECT * FROM exchange_rates WHERE currency = 'EUR' AND rate_date = :d",
                [':d' => $fetched['rate_date']]
            );
        }

        // Offline / network-restricted fallback: latest stored rate or config fallback
        $latest = $this->db->fetchOne("SELECT * FROM exchange_rates WHERE currency = 'EUR' ORDER BY rate_date DESC LIMIT 1");
        if ($latest) {
            return $latest;
        }

        $fallback = (float)($this->config['tcmb']['fallback_eur_rate'] ?? 38.5);
        return [
            'currency' => 'EUR',
            'rate_date' => $today,
            'forex_buying' => round($fallback - 0.15, 4),
            'forex_selling' => $fallback,
            'source' => 'FALLBACK',
        ];
    }

    private function fetchFromTcmb(): ?array
    {
        $url = $this->config['tcmb']['url'] ?? 'https://www.tcmb.gov.tr/kurlar/today.xml';
        if (!function_exists('curl_init')) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            // TCMB endpoint occasionally takes a few seconds during business-hour load.
            // Keep bounded timeouts while avoiding an unnecessary fallback rate.
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'DemirtasYapiERP/1.0',
        ]);
        $xmlContent = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (!is_string($xmlContent) || $httpCode !== 200 || trim($xmlContent) === '') {
            return null;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlContent);
        libxml_clear_errors();
        if ($xml === false) {
            return null;
        }

        $dateAttr = (string)($xml['Date'] ?? '');
        $rateDate = date('Y-m-d');
        if ($dateAttr !== '' && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $dateAttr, $m)) {
            $rateDate = "{$m[3]}-{$m[1]}-{$m[2]}";
        }

        foreach ($xml->Currency as $cur) {
            if ((string)$cur['Kod'] === 'EUR') {
                $buying = (float)str_replace(',', '.', (string)$cur->ForexBuying);
                $selling = (float)str_replace(',', '.', (string)$cur->ForexSelling);
                if ($selling > 0) {
                    return [
                        'rate_date' => $rateDate,
                        'forex_buying' => $buying > 0 ? $buying : $selling,
                        'forex_selling' => $selling,
                    ];
                }
            }
        }
        return null;
    }
}
