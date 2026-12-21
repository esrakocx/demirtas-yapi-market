<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use InvalidArgumentException;

/**
 * Strictly read-only Natural Language AI Assistant for Patron.
 * Uses free-tier LLM API if configured, with a deterministic Turkish NL-to-SQL engine fallback.
 */
final class AiAssistantService
{
    public function __construct(private Database $db, private array $config)
    {
    }

    public function ask(string $question): array
    {
        $q = trim($question);
        if ($q === '') {
            throw new InvalidArgumentException('Lütfen bir soru yazın.');
        }

        $sql = null;
        $answerTitle = 'Sorgu Sonucu';
        $usedLlm = false;

        if (!empty($this->config['llm']['api_key'])) {
            $generated = $this->tryGenerateSqlWithLlm($q);
            if ($generated !== null) {
                $sql = $generated;
                $usedLlm = true;
            }
        }

        if ($sql === null) {
            [$sql, $answerTitle] = $this->deterministicNlToSql($q);
        }

        self::assertReadOnlySql($sql);

        $roPdo = $this->db->readOnlyPdo();
        $stmt = $roPdo->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $summary = $this->buildTurkishSummary($answerTitle, $rows);

        return [
            'question' => $q,
            'title' => $answerTitle,
            'summary' => $summary,
            'sql' => $sql,
            'used_llm' => $usedLlm,
            'rows' => $rows,
        ];
    }

    /**
     * Strict SQL guard: guarantees the AI assistant can NEVER mutate or delete any data.
     */
    public static function assertReadOnlySql(string $sql): void
    {
        $trimmed = ltrim($sql);
        // Strip SQL comments before checking
        $noComments = preg_replace('/--[^\n]*|\/\*.*?\*\//s', ' ', $trimmed);
        $upper = strtoupper(trim((string)$noComments));

        if (!str_starts_with($upper, 'SELECT') && !str_starts_with($upper, 'WITH')) {
            throw new InvalidArgumentException('Güvenlik engeli: Asistan yalnızca SELECT sorguları çalıştırabilir.');
        }

        // Disallow stacked statements
        $withoutTrailingSemi = rtrim($upper, "; \t\n\r");
        if (str_contains($withoutTrailingSemi, ';')) {
            throw new InvalidArgumentException('Güvenlik engeli: Çoklu SQL ifadesine izin verilmez.');
        }

        $forbidden = [
            'INSERT', 'UPDATE', 'DELETE', 'DROP', 'ALTER', 'CREATE', 'REPLACE',
            'TRUNCATE', 'ATTACH', 'DETACH', 'PRAGMA', 'GRANT', 'REVOKE', 'EXEC', 'INTO OUTFILE', 'LOAD_FILE',
        ];
        foreach ($forbidden as $kw) {
            if (preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $upper)) {
                throw new InvalidArgumentException("Güvenlik engeli: Salt-okunur asistan '{$kw}' komutunu kullanamaz.");
            }
        }
    }

    private function deterministicNlToSql(string $question): array
    {
        $l = mb_strtolower($question, 'UTF-8');

        // 1. Most indebted customers ("en çok borcu olan 5 müşteri" etc.)
        if (str_contains($l, 'borc') || str_contains($l, 'alacak')) {
            $limit = 5;
            if (preg_match('/\b(\d+)\b/', $l, $m)) {
                $limit = max(1, min(50, (int)$m[1]));
            }
            $sql = "SELECT c.cari_kodu, c.unvan, c.il, c.risk_limiti,
                           ROUND(COALESCE(SUM(ch.borc_try - ch.alacak_try), 0), 2) AS net_borc_try
                    FROM cariler c
                    LEFT JOIN cari_hareketler ch ON ch.cari_id = c.id
                    WHERE c.tipi IN ('musteri', 'her_ikisi')
                    GROUP BY c.id
                    HAVING net_borc_try > 0
                    ORDER BY net_borc_try DESC
                    LIMIT {$limit}";
            return [$sql, "En Yüksek Borcu Olan {$limit} Müşteri"];
        }

        // 2. Cement / category sales comparison ("çimento satışı ne durumda", "geçen haftaya göre")
        if (str_contains($l, 'çimento') || str_contains($l, 'cimento') || str_contains($l, 'satış') || str_contains($l, 'satis')) {
            $catFilter = str_contains($l, 'çimento') || str_contains($l, 'cimento') ? "AND LOWER(u.kategori) LIKE '%çimento%'" : '';
            $sql = "SELECT u.stok_kodu, u.urun_adi,
                           ROUND(COALESCE(SUM(CASE WHEN f.fatura_tarihi >= date('now', '-7 days') THEN fs.matrah ELSE 0 END), 0), 2) AS bu_hafta_ciro,
                           ROUND(COALESCE(SUM(CASE WHEN f.fatura_tarihi >= date('now', '-14 days') AND f.fatura_tarihi < date('now', '-7 days') THEN fs.matrah ELSE 0 END), 0), 2) AS gecen_hafta_ciro,
                           ROUND(COALESCE(SUM(fs.baz_miktar), 0), 2) AS toplam_miktar
                    FROM urunler u
                    LEFT JOIN fatura_satirlari fs ON fs.urun_id = u.id
                    LEFT JOIN faturalar f ON f.id = fs.fatura_id
                    WHERE 1=1 {$catFilter}
                    GROUP BY u.id
                    HAVING toplam_miktar > 0 OR bu_hafta_ciro > 0
                    ORDER BY bu_hafta_ciro DESC, toplam_miktar DESC
                    LIMIT 15";
            if ($this->db->driver() === 'mysql') {
                $sql = str_replace(
                    ["date('now', '-7 days')", "date('now', '-14 days')"],
                    ['DATE_SUB(CURDATE(), INTERVAL 7 DAY)', 'DATE_SUB(CURDATE(), INTERVAL 14 DAY)'],
                    $sql
                );
            }
            return [$sql, 'Haftalık Satış Performansı Karşılaştırması'];
        }

        // 3. Critical stock
        if (str_contains($l, 'kritik') || str_contains($l, 'stok') || str_contains($l, 'depo')) {
            $sql = "SELECT u.stok_kodu, u.urun_adi, u.birim, u.kritik_stok,
                           ROUND(COALESCE(SUM(sh.miktar_degisimi), 0), 2) AS mevcut_stok
                    FROM urunler u
                    LEFT JOIN stok_hareketleri sh ON sh.urun_id = u.id
                    WHERE u.aktif = 1
                    GROUP BY u.id
                    HAVING u.kritik_stok > 0 AND mevcut_stok <= u.kritik_stok
                    ORDER BY (u.kritik_stok - mevcut_stok) DESC
                    LIMIT 20";
            return [$sql, 'Kritik Stok Seviyesindeki Ürünler'];
        }

        // 4. Cheques
        if (str_contains($l, 'çek') || str_contains($l, 'cek') || str_contains($l, 'vade')) {
            $sql = "SELECT ck.cek_no, c.unvan, ck.banka, ck.vade_tarihi, ck.tutar, ck.durum
                    FROM cekler ck
                    JOIN cariler c ON c.id = ck.cari_id
                    WHERE ck.durum = 'portfoyde'
                    ORDER BY ck.vade_tarihi ASC
                    LIMIT 20";
            return [$sql, 'Portföydeki Vadesi Yaklaşan Çekler'];
        }

        // 5. Pending risk approvals
        if (str_contains($l, 'onay') || str_contains($l, 'risk')) {
            $sql = "SELECT s.siparis_no, c.unvan, s.siparis_tarihi, s.genel_toplam, s.risk_uyari_notu
                    FROM siparisler s
                    JOIN cariler c ON c.id = s.cari_id
                    WHERE s.durum = 'patron_onayi_bekliyor'
                    ORDER BY s.created_at DESC
                    LIMIT 20";
            return [$sql, 'Patron Onayı Bekleyen Siparişler'];
        }

        // Default summary: top receivables
        $sql = "SELECT c.cari_kodu, c.unvan, ROUND(COALESCE(SUM(ch.borc_try - ch.alacak_try), 0), 2) AS bakiye_try
                FROM cariler c
                LEFT JOIN cari_hareketler ch ON ch.cari_id = c.id
                GROUP BY c.id
                ORDER BY bakiye_try DESC
                LIMIT 10";
        return [$sql, 'Genel Cari Bakiye Özeti (İlk 10)'];
    }

    private function tryGenerateSqlWithLlm(string $question): ?string
    {
        $apiKey = (string)$this->config['llm']['api_key'];
        if ($apiKey === '' || !function_exists('curl_init')) {
            return null;
        }

        $dialect = $this->db->driver() === 'mysql' ? 'MySQL 8' : 'SQLite';
        $schemaHint = "Tablolar: cariler(id,cari_kodu,unvan,tipi,risk_limiti,doviz,durum), "
            . "cari_hareketler(id,cari_id,islem_tarihi,vade_tarihi,belge_turu,borc_try,alacak_try), "
            . "urunler(id,stok_kodu,urun_adi,kategori,birim,alis_fiyati,satis_fiyati,kdv_orani,kritik_stok,aktif), "
            . "stok_hareketleri(id,urun_id,warehouse_id,hareket_turu,miktar_degisimi,created_at), "
            . "siparisler(id,siparis_no,cari_id,siparis_tarihi,durum,genel_toplam), "
            . "faturalar(id,fatura_no,cari_id,fatura_tarihi,vade_tarihi,genel_toplam), "
            . "fatura_satirlari(id,fatura_id,urun_id,baz_miktar,matrah,kdv_tutari,toplam), "
            . "tahsilatlar(id,cari_id,yontem,islem_tarihi,tutar_try), "
            . "cekler(id,cari_id,cek_no,banka,vade_tarihi,tutar,durum).";

        $prompt = "Sen salt-okunur bir {$dialect} SQL üreticisisin. {$schemaHint} "
            . "Yalnızca tek bir SELECT sorgusu döndür (markdown/açıklama yazma). Soru: {$question}";

        $model = $this->config['llm']['model'] ?? 'gemini-2.0-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);
        $payload = json_encode(['contents' => [['parts' => [['text' => $prompt]]]]]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 8,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($code !== 200 || !is_string($res)) {
            return null;
        }
        $decoded = json_decode($res, true);
        $text = trim((string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? ''));
        $text = preg_replace('/^```sql\s*|\s*```$/i', '', $text);
        return $text !== '' ? trim((string)$text) : null;
    }

    private function buildTurkishSummary(string $title, array $rows): string
    {
        if (empty($rows)) {
            if ($title === 'Kritik Stok Seviyesindeki Ürünler') {
                $productCount = (int)$this->db->fetchValue('SELECT COUNT(*) FROM urunler WHERE aktif = 1');
                $movementCount = (int)$this->db->fetchValue('SELECT COUNT(*) FROM stok_hareketleri');

                if ($productCount === 0) {
                    return 'Kritik stok analizi için henüz ürün verisi yok. Veri Aktarımı bölümünden Excel dosyasını yükleyin.';
                }
                if ($movementCount === 0) {
                    return 'Ürünler kayıtlı; ancak stok hareketi olmadığı için kritik stok analizi henüz oluşturulamıyor.';
                }
                return 'Şu an kritik stok seviyesine inen ürün bulunmuyor.';
            }
            return "{$title}: Eşleşen kayıt bulunamadı.";
        }
        return sprintf('%s: Toplam %d kayıt listelendi.', $title, count($rows));
    }
}
