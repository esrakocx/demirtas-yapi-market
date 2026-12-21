<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLogger;
use App\Core\Database;
use InvalidArgumentException;

final class DemoRequestService
{
    private const SETTING_NOTIFY_EMAIL = 'demo_notify_email';

    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private array $config
    ) {
    }

    public function ensureTables(): void
    {
        if ($this->db->driver() === 'mysql') {
            $this->db->execute(
                'CREATE TABLE IF NOT EXISTS app_settings (
                    setting_key VARCHAR(80) PRIMARY KEY,
                    setting_value TEXT NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $this->db->execute(
                'CREATE TABLE IF NOT EXISTS demo_talepleri (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    firma VARCHAR(200) NOT NULL,
                    yetkili VARCHAR(150) NOT NULL,
                    telefon VARCHAR(50) NOT NULL,
                    eposta VARCHAR(150) NOT NULL,
                    il VARCHAR(80) NOT NULL,
                    durum ENUM(\'yeni\', \'arandi\', \'tamamlandi\') NOT NULL DEFAULT \'yeni\',
                    kaynak VARCHAR(120) NULL,
                    ip_address VARCHAR(45) NULL,
                    email_sent TINYINT(1) NOT NULL DEFAULT 0,
                    email_status VARCHAR(255) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_demo_durum (durum, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            return;
        }

        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS app_settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
            )'
        );
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS demo_talepleri (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                firma TEXT NOT NULL,
                yetkili TEXT NOT NULL,
                telefon TEXT NOT NULL,
                eposta TEXT NOT NULL,
                il TEXT NOT NULL,
                durum TEXT NOT NULL DEFAULT \'yeni\' CHECK(durum IN (\'yeni\', \'arandi\', \'tamamlandi\')),
                kaynak TEXT NULL,
                ip_address TEXT NULL,
                email_sent INTEGER NOT NULL DEFAULT 0,
                email_status TEXT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
            )'
        );
        $this->db->execute('CREATE INDEX IF NOT EXISTS idx_demo_durum ON demo_talepleri(durum, created_at)');
    }

    public function create(array $input, ?string $ipAddress = null, ?string $source = null): array
    {
        $this->ensureTables();

        $firma = trim((string)($input['firma'] ?? ''));
        $yetkili = trim((string)($input['yetkili'] ?? ''));
        $telefon = trim((string)($input['telefon'] ?? ''));
        $eposta = trim((string)($input['eposta'] ?? ''));
        $il = trim((string)($input['il'] ?? 'Sivas'));

        if ($firma === '' || $yetkili === '' || $telefon === '' || $eposta === '') {
            throw new InvalidArgumentException('Firma, yetkili, telefon ve e-posta alanları zorunludur.');
        }
        if (!filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Lütfen geçerli bir e-posta adresi girin.');
        }
        if (mb_strlen($firma) > 200 || mb_strlen($yetkili) > 150 || mb_strlen($telefon) > 50 || mb_strlen($eposta) > 150) {
            throw new InvalidArgumentException('Girilen bilgiler çok uzun.');
        }

        $id = $this->db->insert(
            'INSERT INTO demo_talepleri (firma, yetkili, telefon, eposta, il, durum, kaynak, ip_address)
             VALUES (:firma, :yetkili, :telefon, :eposta, :il, \'yeni\', :kaynak, :ip)',
            [
                ':firma' => $firma,
                ':yetkili' => $yetkili,
                ':telefon' => $telefon,
                ':eposta' => $eposta,
                ':il' => $il !== '' ? $il : 'Diğer',
                ':kaynak' => $source ?: 'marketing-site',
                ':ip' => $ipAddress ?: 'unknown',
            ]
        );

        $notifyResult = $this->sendOptionalNotification([
            'id' => $id,
            'firma' => $firma,
            'yetkili' => $yetkili,
            'telefon' => $telefon,
            'eposta' => $eposta,
            'il' => $il !== '' ? $il : 'Diğer',
        ]);

        $this->db->execute(
            'UPDATE demo_talepleri SET email_sent = :sent, email_status = :status WHERE id = :id',
            [
                ':sent' => $notifyResult['sent'] ? 1 : 0,
                ':status' => $notifyResult['status'],
                ':id' => $id,
            ]
        );

        $this->audit->log(null, 'demo_request_created', 'demo_talepleri', $id, null, [
            'firma' => $firma,
            'yetkili' => $yetkili,
            'eposta' => $eposta,
            'il' => $il,
            'email_sent' => $notifyResult['sent'],
        ], $ipAddress);

        return $this->db->fetchOne('SELECT * FROM demo_talepleri WHERE id = :id', [':id' => $id]) ?? ['id' => $id];
    }

    public function listAll(): array
    {
        $this->ensureTables();
        return $this->db->fetchAll('SELECT * FROM demo_talepleri ORDER BY id DESC LIMIT 200');
    }

    public function updateStatus(int $id, string $durum, array $user): void
    {
        $this->ensureTables();
        $allowed = ['yeni', 'arandi', 'tamamlandi'];
        if (!in_array($durum, $allowed, true)) {
            throw new InvalidArgumentException('Geçersiz durum değeri.');
        }
        $existing = $this->db->fetchOne('SELECT durum FROM demo_talepleri WHERE id = :id', [':id' => $id]);
        if (!$existing) {
            throw new InvalidArgumentException('Demo talebi bulunamadı.');
        }
        $this->db->execute('UPDATE demo_talepleri SET durum = :d WHERE id = :id', [':d' => $durum, ':id' => $id]);
        $this->audit->log($user, 'demo_request_status', 'demo_talepleri', $id, ['durum' => $existing['durum']], ['durum' => $durum]);
    }

    public function getNotifyEmail(): string
    {
        $this->ensureTables();
        $row = $this->db->fetchOne(
            'SELECT setting_value FROM app_settings WHERE setting_key = :k',
            [':k' => self::SETTING_NOTIFY_EMAIL]
        );
        if ($row !== null && $row['setting_value'] !== null && trim((string)$row['setting_value']) !== '') {
            return trim((string)$row['setting_value']);
        }
        return trim((string)($this->config['demo_notify']['email'] ?? ''));
    }

    public function saveNotifyEmail(string $email, array $user): void
    {
        $this->ensureTables();
        $clean = trim($email);
        if ($clean !== '' && !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Lütfen geçerli bir bildirim e-posta adresi girin (veya kapatmak için boş bırakın).');
        }

        $exists = $this->db->fetchOne(
            'SELECT setting_key FROM app_settings WHERE setting_key = :k',
            [':k' => self::SETTING_NOTIFY_EMAIL]
        );
        if ($exists) {
            $this->db->execute(
                'UPDATE app_settings SET setting_value = :v WHERE setting_key = :k',
                [':v' => $clean, ':k' => self::SETTING_NOTIFY_EMAIL]
            );
        } else {
            $this->db->insert(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)',
                [':k' => self::SETTING_NOTIFY_EMAIL, ':v' => $clean]
            );
        }

        $this->audit->log($user, 'update_demo_notify_email', 'app_settings', self::SETTING_NOTIFY_EMAIL, null, [
            'enabled' => $clean !== '',
            'email' => $clean,
        ]);
    }

    private function sendOptionalNotification(array $lead): array
    {
        $to = $this->getNotifyEmail();
        if ($to === '') {
            return ['sent' => false, 'status' => 'devre_disi (bildirim e-postası tanımlı değil)'];
        }

        $subject = 'Yeni Demo Talebi: ' . $lead['firma'] . ' (' . $lead['il'] . ')';
        $body = "Yeni bir ücretsiz demo talebi alındı.\n\n"
            . "Talep No: #{$lead['id']}\n"
            . "Firma: {$lead['firma']}\n"
            . "Yetkili: {$lead['yetkili']}\n"
            . "Telefon: {$lead['telefon']}\n"
            . "E-posta: {$lead['eposta']}\n"
            . "İl: {$lead['il']}\n\n"
            . "Detaylar için Patron Paneli > Demo Talepleri ekranını açabilirsiniz.\n";

        $from = (string)($this->config['demo_notify']['from_email'] ?? 'bildirim@santiyeakis.com.tr');
        $resendKey = trim((string)($this->config['demo_notify']['resend_api_key'] ?? ''));

        if ($resendKey !== '' && function_exists('curl_init')) {
            $ch = curl_init('https://api.resend.com/emails');
            $payload = json_encode([
                'from' => $from,
                'to' => [$to],
                'reply_to' => $lead['eposta'],
                'subject' => $subject,
                'text' => $body,
            ], JSON_UNESCAPED_UNICODE);

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $resendKey,
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_TIMEOUT => 6,
            ]);
            curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode >= 200 && $httpCode < 300) {
                return ['sent' => true, 'status' => 'gonderildi (Resend)'];
            }
            return ['sent' => false, 'status' => 'hata: Resend HTTP ' . $httpCode];
        }

        if (function_exists('mail')) {
            $headers = "From: {$from}\r\n"
                . "Reply-To: {$lead['eposta']}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n";
            $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
            if ($ok) {
                return ['sent' => true, 'status' => 'gonderildi (mail)'];
            }
            return ['sent' => false, 'status' => 'hata: mail() gönderilemedi (sunucuda SMTP/RESEND_API_KEY gerekli)'];
        }

        return ['sent' => false, 'status' => 'hata: e-posta gönderici tanımlı değil'];
    }
}
