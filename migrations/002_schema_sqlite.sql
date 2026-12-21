-- Demirtaş Yapı Market — SQLite Schema (Local Dev & Test)

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    full_name TEXT NOT NULL,
    role TEXT NOT NULL CHECK(role IN ('patron', 'muhasebe', 'depo', 'satisci')),
    password_hash TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NULL,
    username TEXT NULL,
    user_role TEXT NULL,
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id TEXT NULL,
    old_values TEXT NULL,
    new_values TEXT NULL,
    ip_address TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS warehouses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    address TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS exchange_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    currency TEXT NOT NULL,
    rate_date TEXT NOT NULL,
    forex_buying REAL NOT NULL,
    forex_selling REAL NOT NULL,
    source TEXT NOT NULL DEFAULT 'TCMB',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE(currency, rate_date)
);

CREATE TABLE IF NOT EXISTS cariler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cari_kodu TEXT NOT NULL UNIQUE,
    unvan TEXT NOT NULL,
    tipi TEXT NOT NULL DEFAULT 'musteri' CHECK(tipi IN ('musteri', 'tedarikci', 'her_ikisi')),
    vkn_tckn TEXT NULL,
    vergi_dairesi TEXT NULL,
    telefon TEXT NULL,
    eposta TEXT NULL,
    il TEXT NULL,
    ilce TEXT NULL,
    risk_limiti REAL NULL,
    doviz TEXT NOT NULL DEFAULT 'TRY',
    durum TEXT NOT NULL DEFAULT 'aktif' CHECK(durum IN ('aktif', 'kapali', 'konkordato')),
    odeme_kisiti TEXT NOT NULL DEFAULT 'serbest' CHECK(odeme_kisiti IN ('serbest', 'pesin', 'cek')),
    satisci_id INTEGER NULL,
    son_islem_tarihi TEXT NULL,
    notlar TEXT NULL,
    import_key TEXT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS cari_hareketler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    islem_tarihi TEXT NOT NULL,
    vade_tarihi TEXT NULL,
    belge_turu TEXT NOT NULL,
    belge_id INTEGER NULL,
    belge_no TEXT NULL,
    aciklama TEXT NOT NULL,
    doviz TEXT NOT NULL DEFAULT 'TRY',
    kur REAL NOT NULL DEFAULT 1.0,
    borc_doviz REAL NOT NULL DEFAULT 0.0,
    alacak_doviz REAL NOT NULL DEFAULT 0.0,
    borc_try REAL NOT NULL DEFAULT 0.0,
    alacak_try REAL NOT NULL DEFAULT 0.0,
    import_key TEXT NULL UNIQUE,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS urunler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    stok_kodu TEXT NOT NULL UNIQUE,
    urun_adi TEXT NOT NULL,
    kategori TEXT NOT NULL DEFAULT 'Genel',
    birim TEXT NOT NULL DEFAULT 'ADET',
    alt_birim TEXT NULL,
    cevrim_katsayisi REAL NOT NULL DEFAULT 1.0,
    alis_fiyati REAL NULL,
    satis_fiyati REAL NULL,
    kdv_orani REAL NOT NULL DEFAULT 20.0,
    kritik_stok REAL NOT NULL DEFAULT 0.0,
    barkod TEXT NULL,
    tedarikci_id INTEGER NULL,
    tedarikci_adi_ham TEXT NULL,
    aktif INTEGER NOT NULL DEFAULT 1,
    import_key TEXT NULL UNIQUE,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS stok_hareketleri (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    urun_id INTEGER NOT NULL REFERENCES urunler(id),
    warehouse_id INTEGER NOT NULL REFERENCES warehouses(id),
    hareket_turu TEXT NOT NULL CHECK(hareket_turu IN ('acilis', 'alis', 'satis', 'sevk', 'transfer_cikis', 'transfer_giris', 'sayim_duzeltme', 'iade')),
    miktar_degisimi REAL NOT NULL,
    birim_maliyet REAL NULL,
    referans_turu TEXT NULL,
    referans_id INTEGER NULL,
    aciklama TEXT NULL,
    import_key TEXT NULL UNIQUE,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS siparisler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    siparis_no TEXT NOT NULL UNIQUE,
    client_uuid TEXT NULL UNIQUE,
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    warehouse_id INTEGER NOT NULL REFERENCES warehouses(id),
    satisci_id INTEGER NULL,
    siparis_tarihi TEXT NOT NULL,
    teslim_tarihi TEXT NULL,
    durum TEXT NOT NULL DEFAULT 'onayli' CHECK(durum IN ('patron_onayi_bekliyor', 'onayli', 'kismi_sevk', 'tamamlandi', 'reddedildi', 'iptal')),
    genel_iskonto_orani REAL NOT NULL DEFAULT 0.0,
    ara_toplam REAL NOT NULL DEFAULT 0.0,
    iskonto_toplam REAL NOT NULL DEFAULT 0.0,
    kdv_toplam REAL NOT NULL DEFAULT 0.0,
    genel_toplam REAL NOT NULL DEFAULT 0.0,
    risk_uyari_notu TEXT NULL,
    onaylayan_id INTEGER NULL,
    onay_tarihi TEXT NULL,
    kaynak TEXT NOT NULL DEFAULT 'web' CHECK(kaynak IN ('web', 'mobil')),
    notlar TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS siparis_satirlari (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    siparis_id INTEGER NOT NULL REFERENCES siparisler(id) ON DELETE CASCADE,
    urun_id INTEGER NOT NULL REFERENCES urunler(id),
    miktar REAL NOT NULL,
    birim TEXT NOT NULL,
    baz_miktar REAL NOT NULL,
    sevk_edilen_baz_miktar REAL NOT NULL DEFAULT 0.0,
    birim_fiyat REAL NOT NULL,
    satir_iskonto_orani REAL NOT NULL DEFAULT 0.0,
    kdv_orani REAL NOT NULL DEFAULT 20.0,
    net_tutar REAL NOT NULL DEFAULT 0.0,
    kdv_tutar REAL NOT NULL DEFAULT 0.0,
    satir_toplam REAL NOT NULL DEFAULT 0.0
);

CREATE TABLE IF NOT EXISTS irsaliyeler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    irsaliye_no TEXT NOT NULL UNIQUE,
    siparis_id INTEGER NOT NULL REFERENCES siparisler(id),
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    warehouse_id INTEGER NOT NULL REFERENCES warehouses(id),
    sevk_tarihi TEXT NOT NULL,
    faturalandi INTEGER NOT NULL DEFAULT 0,
    notlar TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS irsaliye_satirlari (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    irsaliye_id INTEGER NOT NULL REFERENCES irsaliyeler(id) ON DELETE CASCADE,
    siparis_satir_id INTEGER NOT NULL REFERENCES siparis_satirlari(id),
    urun_id INTEGER NOT NULL REFERENCES urunler(id),
    baz_miktar REAL NOT NULL
);

CREATE TABLE IF NOT EXISTS faturalar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fatura_no TEXT NOT NULL UNIQUE,
    fatura_tipi TEXT NOT NULL DEFAULT 'satis' CHECK(fatura_tipi IN ('satis', 'alis')),
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    warehouse_id INTEGER NOT NULL REFERENCES warehouses(id),
    siparis_id INTEGER NULL,
    irsaliye_id INTEGER NULL,
    fatura_tarihi TEXT NOT NULL,
    vade_tarihi TEXT NOT NULL,
    doviz TEXT NOT NULL DEFAULT 'TRY',
    kur REAL NOT NULL DEFAULT 1.0,
    genel_iskonto_orani REAL NOT NULL DEFAULT 0.0,
    ara_toplam REAL NOT NULL,
    iskonto_toplam REAL NOT NULL,
    kdv_matrahi REAL NOT NULL,
    kdv_toplam REAL NOT NULL,
    genel_toplam REAL NOT NULL,
    stok_dusuldu INTEGER NOT NULL DEFAULT 1,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS fatura_satirlari (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    fatura_id INTEGER NOT NULL REFERENCES faturalar(id) ON DELETE CASCADE,
    urun_id INTEGER NOT NULL REFERENCES urunler(id),
    miktar REAL NOT NULL,
    birim TEXT NOT NULL,
    baz_miktar REAL NOT NULL,
    birim_fiyat REAL NOT NULL,
    satir_iskonto_orani REAL NOT NULL DEFAULT 0.0,
    genel_iskonto_payi REAL NOT NULL DEFAULT 0.0,
    kdv_orani REAL NOT NULL,
    matrah REAL NOT NULL,
    kdv_tutari REAL NOT NULL,
    toplam REAL NOT NULL,
    alis_birim_maliyeti REAL NULL
);

CREATE TABLE IF NOT EXISTS tahsilatlar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    makbuz_no TEXT NOT NULL UNIQUE,
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    islem_yonu TEXT NOT NULL DEFAULT 'tahsilat' CHECK(islem_yonu IN ('tahsilat', 'odeme')),
    yontem TEXT NOT NULL CHECK(yontem IN ('nakit', 'havale_eft', 'kredi_karti', 'cek')),
    islem_tarihi TEXT NOT NULL,
    doviz TEXT NOT NULL DEFAULT 'TRY',
    kur REAL NOT NULL DEFAULT 1.0,
    tutar_doviz REAL NOT NULL,
    tutar_try REAL NOT NULL,
    aciklama TEXT NULL,
    created_by INTEGER NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS cekler (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tahsilat_id INTEGER NULL,
    cari_id INTEGER NOT NULL REFERENCES cariler(id),
    cek_no TEXT NOT NULL,
    banka TEXT NOT NULL,
    keside_tarihi TEXT NULL,
    vade_tarihi TEXT NOT NULL,
    tutar REAL NOT NULL,
    durum TEXT NOT NULL DEFAULT 'portfoyde' CHECK(durum IN ('portfoyde', 'tahsil_edildi', 'karsiliksiz', 'ciro_edildi')),
    notlar TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS import_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename TEXT NOT NULL,
    started_at TEXT NOT NULL DEFAULT (datetime('now')),
    finished_at TEXT NULL,
    summary_json TEXT NOT NULL,
    report_json TEXT NOT NULL,
    created_by INTEGER NULL
);

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS demo_talepleri (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    firma TEXT NOT NULL,
    yetkili TEXT NOT NULL,
    telefon TEXT NOT NULL,
    eposta TEXT NOT NULL,
    il TEXT NOT NULL,
    durum TEXT NOT NULL DEFAULT 'yeni' CHECK(durum IN ('yeni', 'arandi', 'tamamlandi')),
    kaynak TEXT NULL,
    ip_address TEXT NULL,
    email_sent INTEGER NOT NULL DEFAULT 0,
    email_status TEXT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_audit_entity ON audit_logs(entity_type, entity_id);
CREATE INDEX IF NOT EXISTS idx_cari_vkn ON cariler(vkn_tckn);
CREATE INDEX IF NOT EXISTS idx_ch_cari ON cari_hareketler(cari_id, islem_tarihi);
CREATE INDEX IF NOT EXISTS idx_ch_vade ON cari_hareketler(vade_tarihi);
CREATE INDEX IF NOT EXISTS idx_sh_urun_depo_tarih ON stok_hareketleri(urun_id, warehouse_id, created_at);
CREATE INDEX IF NOT EXISTS idx_cek_vade ON cekler(vade_tarihi, durum);
CREATE INDEX IF NOT EXISTS idx_demo_durum ON demo_talepleri(durum, created_at);
