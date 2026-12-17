# Yapay Zekâ Araçları Kullanım Beyanı

Bu projede yazılım geliştirme hızını artırmak ve pazarlama/dokümantasyon taslaklarını üretmek amacıyla yapay zekâ araçlarından destek alınmıştır. Teslim kuralları gereği hangi aracın nerede kullanıldığı aşağıda şeffaf şekilde beyan edilmektedir:

| Alan / Modül | Kullanılan Yapay Zekâ Aracı | Kullanım Kapsamı & Geliştirici Kontrolü |
|---|---|---|
| **Mimari Planlama & Eksik/Belirsizlik Analizi** | Antigravity (Gemini 4 Hydrogen) | Brief ve `demirtas_eski_kayitlar.xlsx` üzerindeki kirli veri örüntülerinin analizi, iş kuralı varsayımlarının çıkarılması. |
| **Backend (PHP 8 + MySQL/SQLite), Hesaplama & Testler** | Antigravity (Gemini 4 Hydrogen) | MVC/Servis yapısı, `TaxAndDiscountCalculator`, `AgingCalculator`, `UnitConverter`, `ExcelImportService`, `UblTrGenerator`, `PdfGenerator`, `AiAssistantService` ve `tests/run.php` testlerinin yazımı. Tüm hesaplamalar otomatik birim testleriyle doğrulandı. |
| **Web Arayüzü & Mobil Uygulama (`mobile/`)** | Antigravity (Gemini 4 Hydrogen) | Sunucu taraflı PHP görünümleri ve Expo React Native offline-first kuyruk/senkronizasyon bileşenlerinin iskeleti. |
| **Pazarlama Sitesi & İçerik Taslakları** | Antigravity (Gemini 4 Hydrogen) | SEO meta/JSON-LD yapısı, GA4/Meta Pixel olay entegrasyonu, rakip fiyat araştırması ve kampanya metin taslakları. |
| **Çalışma Zamanı Yapay Zekâ Asistanı (Modül 09)** | Gemini API (`gemini-2.0-flash`) / Dahili Türkçe NL-SQL Motoru | Patron panelinde doğal dil sorularını salt-okunur `SELECT` sorgularına çevirir; API anahtarı girilmediğinde dahili kural tabanlı Türkçe motor devreye girer. |
