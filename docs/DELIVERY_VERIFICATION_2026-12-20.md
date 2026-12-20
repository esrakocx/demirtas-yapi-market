# Teslim doğrulama kaydı - 20 Aralık 2026

## Çalıştırılan kontroller

| Kontrol | Sonuç | Kanıt |
|---|---|---|
| Şema ve deneme kullanıcıları | Başarılı | `php migrations/migrate.php` |
| Otomatik test paketi | 8/8 başarılı | `php tests/run.php` |
| Gerçek Excel ilk aktarımı | Başarılı | 312 cari kaynak satırından 300 aktarım, 12 gerekçeli istisna; 498/498 ürün aktarımı |
| Excel ikinci aktarımı | Başarılı | Cari ve ürün sayıları sırasıyla 300 ve 498 olarak kaldı; yinelenen kayıt oluşmadı |
| TCMB EUR çağrısı | Başarılı | 18.12.2026 tarihli EUR satış kuru 55,0322, kaynak `TCMB` olarak saklandı |

## Kullanıcılar

| Rol | Kullanıcı adı | Parola |
|---|---|---|
| Patron | patron | Patron123! |
| Muhasebe | muhasebe | Muhasebe123! |
| Depo | depo | Depo123! |
| Satışçı | satisci | Satis123! |

## Sunumda gösterilecek akış

1. Patron ile giriş: kontrol paneli, nakit akışı, limit aşan sipariş ve işlem kaydı.
2. Satışçı ile giriş: müşteri riskini görerek sipariş oluşturma.
3. Patron ile sipariş onayı, depo ile kısmi sevk ve irsaliye.
4. Muhasebe ile fatura, UBL-TR XML çıktısı, PDF cari ekstre, tahsilat/çek ve yaşlandırma.
5. Muhasebe ile Excel aktarım raporu ve ikinci çalıştırmadaki idempotent sonucu.
6. Mobil uygulamada satışçı oturumu, çevrimdışı sipariş kuyruğu ve bağlantı gelince eşitleme.

## Dış erişim gerektiren son iki teslim adımı

- GitHub'a yayın: Yerel repo 8+ anlamlı commit içerir ancak henüz bir GitHub uzak deposu tanımlı değildir.
- Canlı HTTPS ve APK: VPS domaini / Expo hesabı gerektirir. Caddy ve EAS yapılandırmaları projede hazırdır; ilgili erişimler sağlandığında üretim adresi ve APK bağlantısı üretilebilir.
