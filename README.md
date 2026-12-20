# Demirtaş Yapı Market — Ön Muhasebe, Stok ve Saha Satış Sistemi (+ ŞantiyeAkış Lansman Paketi)

Yapı market ve hırdavat toptancıları için geliştirilmiş; **PHP 8 + MySQL/SQLite** tabanlı web ön muhasebe/stok/fatura sistemi, **Expo (React Native)** offline-first saha satış mobil uygulaması ve **ŞantiyeAkış** B2B pazarlama lansman paketi.

---

## 1. Hızlı Kurulum ve Çalıştırma

### Seçenek A: Yerel PHP + SQLite (Sıfır Konfigürasyon, Hemen Çalışır)
```bash
# 1. Veritabanı şemasını ve test kullanıcılarını oluştur
php migrations/migrate.php

# 2. (Opsiyonel) Excel dosyasını CLI üzerinden aktar
php scripts/import_excel.php /path/to/demirtas_eski_kayitlar.xlsx

# 3. Otomatik test paketini çalıştır
php tests/run.php

# 4. Web uygulamasını başlat (http://127.0.0.1:8080)
php -S 127.0.0.1:8080 -t public
```

### Seçenek B: Docker (PHP 8.3 + MySQL 8 + Caddy HTTPS)
```bash
docker compose up -d --build
```
- Web Uygulaması: `http://localhost:8080` (veya `Caddyfile` üzerinden HTTPS domain)
- MySQL şeması `migrations/001_schema_mysql.sql` üzerinden otomatik kurulur.

### Seçenek C: Fly.io (Canlı HTTPS + Kalıcı SQLite)

Fly.io hesabında kart doğrulaması gerekir, ancak küçük bir değerlendirme uygulaması aylık ücretsiz kullanım kredisiyle çalışabilir. Uygulama için SQLite kalıcı diske bağlanır; ücretsiz Render/Koyeb servisleri yeniden başlatıldığında yerel SQLite dosyasını kaybedeceği için bu proje için uygun değildir.

```bash
# Fly CLI ile giriş yaptıktan sonra, proje kökünde:
fly launch --no-deploy --copy-config
fly volumes create demirtas_data --region fra --size 1
fly secrets set APP_SECRET="guclu-ve-rastgele-bir-anahtar"
fly deploy
```

İlk açılışta uygulama SQLite şemasını ve deneme kullanıcılarını otomatik oluşturur. Ardından `/import` sayfasından Excel dosyasını aktarın. Fly, `https://demirtas-yapi-market.fly.dev` benzeri HTTPS adresini otomatik sağlar.

### Deneme Kullanıcıları (Her Rol İçin)
| Rol | Kullanıcı Adı | Parola | Yetki Özeti |
|---|---|---|---|
| **Patron** | `patron` | `Patron123!` | Patron paneli, 30g nakit akışı, risk limit onayı, Yapay Zekâ Asistanı, Audit Log, tüm modüller |
| **Muhasebe** | `muhasebe` | `Muhasebe123!` | Cariler, PDF ekstre, yaşlandırma, TCMB EUR kur farkı, Fatura/UBL-TR, Tahsilat/Çek, Excel aktarım |
| **Depo** | `depo` | `Depo123!` | Merkez & OSB depoları, transfer, sayım, kritik stok, siparişten kısmi irsaliye sevki |
| **Satışçı** | `satisci` | `Satis123!` | Cari bakiye/risk görüntüleme, Web ve Mobil APK üzerinden sipariş girişi |

---

## 2. Mimari Kararlar

1. **Dış Bağımlılıksız PHP 8 + MySQL/SQLite Çekirdeği (`src/`):**
   - `PDO` üzerinden hem üretimde **MySQL 8** (`migrations/001_schema_mysql.sql`) hem yerel geliştirme/testte **SQLite** (`migrations/002_schema_sqlite.sql`) destekler.
   - XLSX okuma (`ZipArchive` + `SimpleXML` tabanlı `XlsxReader`), PDF üretimi (`PdfGenerator`), GİB UBL-TR 1.2 XML (`UblTrGenerator`) ve otomatik testler (`tests/run.php`) harici paket gerektirmeden çalışır.
2. **Güvenlik ve RBAC:**
   - Her web rotası ve `/api/v1/*` uç noktası sunucu tarafında `Rbac::requirePermission()` ile korunur.
   - Parolalar `password_hash()`, tüm SQL sorguları parametreli `PDO` prepared statements, çıktılar `e()` (XSS kaçışı), web formları session bazlı CSRF token, mobil API ise HMAC-SHA256 imzalı Bearer token ile korunur.
   - Her kritik oluşturma/değişiklik `audit_logs` tablosuna kaydedilir.
3. **Hesaplama Motoru (`src/Domain/`):**
   - `TaxAndDiscountCalculator`: Önce satır iskontosu düşülür, ardından fatura altı genel iskonto satırlara oransal dağıtılır (kuruş yuvarlama farkı en büyük satırda dengelenir); KDV (%20, %10, %1) her satırın kendi net matrahından hesaplanır.
   - `UnitConverter`: `torba ↔ kg`, `ton ↔ kg`, `kutu ↔ m2`, `boy ↔ m`, `makara ↔ m` dönüşümlerini destekler.
   - `AgingCalculator`: Tahsilatları en eski borçlara FIFO sırasıyla mahsup ederek açık alacakları `vadesi_gelmemis`, `0-30`, `31-60`, `61-90`, `90+` gün dilimlerine ayırır.
4. **Hareket Bazlı Stok & Kısmi Sevk:**
   - Her stok değişikliği `stok_hareketleri` tablosuna eklenir; geçmiş bir tarihteki stok `SUM(miktar_degisimi) WHERE created_at <= tarih` ile geriye dönük hesaplanır.
   - İrsaliye kesildiğinde stok düşer; irsaliyeden fatura kesildiğinde `stok_dusuldu = 0` bayrağıyla çift stok düşümü engellenir.
5. **Salt-Okunur Yapay Zekâ Asistanı (`AiAssistantService`):**
   - Çift katmanlı koruma: hem SQL parser düzeyinde yalnızca `SELECT`/`WITH` izni verilir (`INSERT/UPDATE/DELETE/DROP/...` ve çoklu `;` engellenir) hem de veritabanı bağlantısı salt-okunur modda (`PRAGMA query_only = ON` / `SET SESSION TRANSACTION READ ONLY`) açılır.

---

## 3. Brifteki Belirsizlikler İçin Alınan Varsayımlar

1. **İskonto ve KDV Sırası:** Türkiye e-Fatura (UBL-TR) standardına uygun olarak satır iskontosu sonrası tutara genel iskonto oransal dağıtılmış ve KDV bu net matrah üzerinden hesaplanmıştır.
2. **Stok Düşüm Zamanlaması:** Kısmi sevk desteklendiği için fiili mal çıkışı **irsaliye anında** düşülür; fatura irsaliyeden üretilirse tekrar düşülmez, doğrudan fatura kesilirse fatura anında düşülür.
3. **Excel Açılış Bakiyeleri ve Yaşlandırma:** 31.12.2025 devir bakiyelerinde vade tarihi olmadığı için `Son İşlem Tarihi` (eksikse `2025-12-31`) yaşlandırma referansı kabul edilmiştir.
4. **Risk Limiti Hesabı:** `Kullanılan Risk = Güncel Borç Bakiyesi + Portföydeki Tahsil Edilmemiş Çekler + Açık Onaylı Siparişler`. Limit aşılırsa sipariş `patron_onayi_bekliyor` durumuna alınır. `Konkordato` ve `Kapalı` hesaplara yeni sipariş sunucu tarafında tamamen engellenir.
5. **Excel Kirli Veri Politikası:** `KDV dahil` yazan ürün fiyatları `fiyat / (1 + kdv)` formülüyle nete çevrilir; `?` / `yaklaşık 15 bin` gibi sayısal olmayan bakiyeler ve mükerrer VKN'li eski kayıtlar aktarılmayıp aktarım raporunda gerekçesiyle listelenir; `8,60E+12` bilimsel barkodlar temizlenir.

---

## 4. Mobil Uygulama (Expo / React Native) & Android APK

```bash
cd mobile
npm install
npx expo start          # Geliştirme / Expo Go testi
npx eas build -p android --profile preview   # Android APK üretimi
```
- `mobile/App.js`: Offline müşteri & ürün kataloğu önbelleği (`AsyncStorage`), şantiyede internet yokken sipariş kuyruğuna kayıt, `client_uuid` ile idempotent sunucu senkronizasyonu (`POST /api/v1/orders/sync-batch`).

---

## 5. Teslim Paketi & Eksik/Kalan Maddeler (Şeffaf Rapor)

### Hazır Teslim Edilenler
- Web Uygulaması (`src/`, `views/`, `public/`) ve REST API (`/api/v1/*`)
- Otomatik Hesaplama & İş Kuralı Testleri: `php tests/run.php` (**8/8 test grubu başarılı**)
- Expo Mobil Uygulama kaynak kodu & APK build ayarları (`mobile/`)
- Pazarlama Tanıtım Sitesi (`marketing-site/index.html` — SEO + JSON-LD + GA4 + Meta Pixel)
- Pazarlama Klasörü (`docs/pazarlama/` — Rakip analizi, Google Ads 15.000 TL planı, Meta/LinkedIn, 30 günlük takvim + video senaryosu, 5 sosyal medya görseli + 1 LinkedIn Carousel, tek sayfalık broşür + davet e-postası, 3 aylık CAC hedefleri)
- Süreç Dokümanları (`docs/MUSTERI_SORULARI.md`, `docs/36_SAAT_DURUM_RAPORU.md`, `docs/AI_BEYANI.md`)

### Aday Tarafından Tamamlanacak Harici Adımlar
1. **Canlı Hosting & HTTPS:** `docker-compose.yml` ile VPS'e deploy edip canlı HTTPS URL'in alınması (`Caddyfile` içine domain yazılması).
2. **Android `.apk` Derleme:** `mobile/` klasöründe `eas build -p android --profile preview` çalıştırılıp oluşan `.apk` linkinin eklenmesi (yerel ortamda `eas` CLI / Android SDK kurulu değildir).
3. **Ekran Kayıtları:** 5 dakikalık sistem demosu ve 30–60 saniyelik pazarlama ürün videosunun canlı sistem üzerinden kaydedilmesi.
4. **Gerçek Excel Dosyasının Yüklenmesi:** `demirtas_eski_kayitlar.xlsx` dosyasının `/import` ekranından veya `php scripts/import_excel.php` ile canlı veritabanına aktarılması.
