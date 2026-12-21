-- Demirtaş Yapı Market — MySQL 8.0 Production Schema

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(60) NOT NULL UNIQUE,
    full_name VARCHAR(120) NOT NULL,
    role ENUM('patron', 'muhasebe', 'depo', 'satisci') NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    username VARCHAR(60) NULL,
    user_role VARCHAR(30) NULL,
    action VARCHAR(60) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id VARCHAR(60) NULL,
    old_values JSON NULL,
    new_values JSON NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS warehouses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    address VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exchange_rates (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    currency VARCHAR(10) NOT NULL,
    rate_date DATE NOT NULL,
    forex_buying DECIMAL(12,4) NOT NULL,
    forex_selling DECIMAL(12,4) NOT NULL,
    source VARCHAR(40) NOT NULL DEFAULT 'TCMB',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_currency_date (currency, rate_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cariler (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cari_kodu VARCHAR(40) NOT NULL UNIQUE,
    unvan VARCHAR(200) NOT NULL,
    tipi ENUM('musteri', 'tedarikci', 'her_ikisi') NOT NULL DEFAULT 'musteri',
    vkn_tckn VARCHAR(20) NULL,
    vergi_dairesi VARCHAR(100) NULL,
    telefon VARCHAR(40) NULL,
    eposta VARCHAR(120) NULL,
    il VARCHAR(60) NULL,
    ilce VARCHAR(60) NULL,
    risk_limiti DECIMAL(14,2) NULL,
    doviz VARCHAR(10) NOT NULL DEFAULT 'TRY',
    durum ENUM('aktif', 'kapali', 'konkordato') NOT NULL DEFAULT 'aktif',
    odeme_kisiti ENUM('serbest', 'pesin', 'cek') NOT NULL DEFAULT 'serbest',
    satisci_id INT UNSIGNED NULL,
    son_islem_tarihi DATE NULL,
    notlar TEXT NULL,
    import_key VARCHAR(120) NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cari_vkn (vkn_tckn),
    INDEX idx_cari_durum (durum)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cari_hareketler (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cari_id INT UNSIGNED NOT NULL,
    islem_tarihi DATE NOT NULL,
    vade_tarihi DATE NULL,
    belge_turu VARCHAR(40) NOT NULL,
    belge_id BIGINT UNSIGNED NULL,
    belge_no VARCHAR(60) NULL,
    aciklama VARCHAR(255) NOT NULL,
    doviz VARCHAR(10) NOT NULL DEFAULT 'TRY',
    kur DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
    borc_doviz DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    alacak_doviz DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    borc_try DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    alacak_try DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    import_key VARCHAR(120) NULL UNIQUE,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ch_cari (cari_id, islem_tarihi),
    INDEX idx_ch_vade (vade_tarihi),
    FOREIGN KEY (cari_id) REFERENCES cariler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS urunler (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    stok_kodu VARCHAR(40) NOT NULL UNIQUE,
    urun_adi VARCHAR(200) NOT NULL,
    kategori VARCHAR(80) NOT NULL DEFAULT 'Genel',
    birim VARCHAR(20) NOT NULL DEFAULT 'ADET',
    alt_birim VARCHAR(20) NULL,
    cevrim_katsayisi DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
    alis_fiyati DECIMAL(14,4) NULL,
    satis_fiyati DECIMAL(14,4) NULL,
    kdv_orani DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    kritik_stok DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    barkod VARCHAR(40) NULL,
    tedarikci_id INT UNSIGNED NULL,
    tedarikci_adi_ham VARCHAR(200) NULL,
    aktif TINYINT(1) NOT NULL DEFAULT 1,
    import_key VARCHAR(120) NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_urun_barkod (barkod),
    INDEX idx_urun_kat (kategori)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stok_hareketleri (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    urun_id INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    hareket_turu ENUM('acilis', 'alis', 'satis', 'sevk', 'transfer_cikis', 'transfer_giris', 'sayim_duzeltme', 'iade') NOT NULL,
    miktar_degisimi DECIMAL(14,4) NOT NULL,
    birim_maliyet DECIMAL(14,4) NULL,
    referans_turu VARCHAR(40) NULL,
    referans_id BIGINT UNSIGNED NULL,
    aciklama VARCHAR(255) NULL,
    import_key VARCHAR(120) NULL UNIQUE,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sh_urun_depo_tarih (urun_id, warehouse_id, created_at),
    FOREIGN KEY (urun_id) REFERENCES urunler(id),
    FOREIGN KEY (warehouse_id) REFERENCES warehouses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS siparisler (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    siparis_no VARCHAR(40) NOT NULL UNIQUE,
    client_uuid VARCHAR(64) NULL UNIQUE,
    cari_id INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    satisci_id INT UNSIGNED NULL,
    siparis_tarihi DATE NOT NULL,
    teslim_tarihi DATE NULL,
    durum ENUM('patron_onayi_bekliyor', 'onayli', 'kismi_sevk', 'tamamlandi', 'reddedildi', 'iptal') NOT NULL DEFAULT 'onayli',
    genel_iskonto_orani DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    ara_toplam DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    iskonto_toplam DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    kdv_toplam DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    genel_toplam DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    risk_uyari_notu VARCHAR(255) NULL,
    onaylayan_id INT UNSIGNED NULL,
    onay_tarihi DATETIME NULL,
    kaynak ENUM('web', 'mobil') NOT NULL DEFAULT 'web',
    notlar TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cari_id) REFERENCES cariler(id),
    FOREIGN KEY (warehouse_id) REFERENCES warehouses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS siparis_satirlari (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    siparis_id BIGINT UNSIGNED NOT NULL,
    urun_id INT UNSIGNED NOT NULL,
    miktar DECIMAL(14,4) NOT NULL,
    birim VARCHAR(20) NOT NULL,
    baz_miktar DECIMAL(14,4) NOT NULL,
    sevk_edilen_baz_miktar DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    birim_fiyat DECIMAL(14,4) NOT NULL,
    satir_iskonto_orani DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    kdv_orani DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    net_tutar DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    kdv_tutar DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    satir_toplam DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    FOREIGN KEY (siparis_id) REFERENCES siparisler(id) ON DELETE CASCADE,
    FOREIGN KEY (urun_id) REFERENCES urunler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS irsaliyeler (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    irsaliye_no VARCHAR(40) NOT NULL UNIQUE,
    siparis_id BIGINT UNSIGNED NOT NULL,
    cari_id INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    sevk_tarihi DATE NOT NULL,
    faturalandi TINYINT(1) NOT NULL DEFAULT 0,
    notlar VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (siparis_id) REFERENCES siparisler(id),
    FOREIGN KEY (cari_id) REFERENCES cariler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS irsaliye_satirlari (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    irsaliye_id BIGINT UNSIGNED NOT NULL,
    siparis_satir_id BIGINT UNSIGNED NOT NULL,
    urun_id INT UNSIGNED NOT NULL,
    baz_miktar DECIMAL(14,4) NOT NULL,
    FOREIGN KEY (irsaliye_id) REFERENCES irsaliyeler(id) ON DELETE CASCADE,
    FOREIGN KEY (siparis_satir_id) REFERENCES siparis_satirlari(id),
    FOREIGN KEY (urun_id) REFERENCES urunler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faturalar (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fatura_no VARCHAR(40) NOT NULL UNIQUE,
    fatura_tipi ENUM('satis', 'alis') NOT NULL DEFAULT 'satis',
    cari_id INT UNSIGNED NOT NULL,
    warehouse_id INT UNSIGNED NOT NULL,
    siparis_id BIGINT UNSIGNED NULL,
    irsaliye_id BIGINT UNSIGNED NULL,
    fatura_tarihi DATE NOT NULL,
    vade_tarihi DATE NOT NULL,
    doviz VARCHAR(10) NOT NULL DEFAULT 'TRY',
    kur DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
    genel_iskonto_orani DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    ara_toplam DECIMAL(14,2) NOT NULL,
    iskonto_toplam DECIMAL(14,2) NOT NULL,
    kdv_matrahi DECIMAL(14,2) NOT NULL,
    kdv_toplam DECIMAL(14,2) NOT NULL,
    genel_toplam DECIMAL(14,2) NOT NULL,
    stok_dusuldu TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cari_id) REFERENCES cariler(id),
    FOREIGN KEY (warehouse_id) REFERENCES warehouses(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fatura_satirlari (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fatura_id BIGINT UNSIGNED NOT NULL,
    urun_id INT UNSIGNED NOT NULL,
    miktar DECIMAL(14,4) NOT NULL,
    birim VARCHAR(20) NOT NULL,
    baz_miktar DECIMAL(14,4) NOT NULL,
    birim_fiyat DECIMAL(14,4) NOT NULL,
    satir_iskonto_orani DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    genel_iskonto_payi DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    kdv_orani DECIMAL(5,2) NOT NULL,
    matrah DECIMAL(14,2) NOT NULL,
    kdv_tutari DECIMAL(14,2) NOT NULL,
    toplam DECIMAL(14,2) NOT NULL,
    alis_birim_maliyeti DECIMAL(14,4) NULL,
    FOREIGN KEY (fatura_id) REFERENCES faturalar(id) ON DELETE CASCADE,
    FOREIGN KEY (urun_id) REFERENCES urunler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tahsilatlar (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    makbuz_no VARCHAR(40) NOT NULL UNIQUE,
    cari_id INT UNSIGNED NOT NULL,
    islem_yonu ENUM('tahsilat', 'odeme') NOT NULL DEFAULT 'tahsilat',
    yontem ENUM('nakit', 'havale_eft', 'kredi_karti', 'cek') NOT NULL,
    islem_tarihi DATE NOT NULL,
    doviz VARCHAR(10) NOT NULL DEFAULT 'TRY',
    kur DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
    tutar_doviz DECIMAL(14,2) NOT NULL,
    tutar_try DECIMAL(14,2) NOT NULL,
    aciklama VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cari_id) REFERENCES cariler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cekler (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tahsilat_id BIGINT UNSIGNED NULL,
    cari_id INT UNSIGNED NOT NULL,
    cek_no VARCHAR(60) NOT NULL,
    banka VARCHAR(100) NOT NULL,
    keside_tarihi DATE NULL,
    vade_tarihi DATE NOT NULL,
    tutar DECIMAL(14,2) NOT NULL,
    durum ENUM('portfoyde', 'tahsil_edildi', 'karsiliksiz', 'ciro_edildi') NOT NULL DEFAULT 'portfoyde',
    notlar VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cek_vade (vade_tarihi, durum),
    FOREIGN KEY (cari_id) REFERENCES cariler(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS import_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    filename VARCHAR(255) NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME NULL,
    summary_json JSON NOT NULL,
    report_json LONGTEXT NOT NULL,
    created_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS demo_talepleri (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    firma VARCHAR(200) NOT NULL,
    yetkili VARCHAR(150) NOT NULL,
    telefon VARCHAR(50) NOT NULL,
    eposta VARCHAR(150) NOT NULL,
    il VARCHAR(80) NOT NULL,
    durum ENUM('yeni', 'arandi', 'tamamlandi') NOT NULL DEFAULT 'yeni',
    kaynak VARCHAR(120) NULL,
    ip_address VARCHAR(45) NULL,
    email_sent TINYINT(1) NOT NULL DEFAULT 0,
    email_status VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_demo_durum (durum, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
