# Müşteriye Gönderilecek Netleştirici Sorular (E-posta Taslağı)

**Konu:** Demirtaş Yapı Market Yazılım Projesi — İş Kuralları & Eski Excel Verileri Hakkında Teyit Soruları

Merhaba,

Geliştirmeye başlamadan önce hem `demirtas_eski_kayitlar.xlsx` dosyasında tespit ettiğimiz birkaç veri tutarsızlığını hem de muhasebe hesaplarını etkileyecek iş kurallarını teyit etmek isteriz:

1. **Satır ve Genel İskonto Sırası (Karışık KDV'li Faturalarda):**  
   Aynı faturada %20, %10 ve %1 KDV'li kalemler olduğunda; önce satır iskontosunu düşüp ardından fatura altı genel iskontoyu tüm satırlara oransal dağıtarak KDV'yi iki iskonto sonrası matrah üzerinden hesaplıyoruz. Bu yöntem sizin mevzuat ve fatura pratiğinizle uyumlu mu?
2. **Kısmi Sevk & Stok Düşümü:**  
   100 torbalık siparişin 60'ı irsaliye ile sevk edildiğinde, stok irsaliye anında mı düşsün yoksa fatura kesilene kadar yalnızca rezerve mi görünsün? (Fatura irsaliyeden oluşturulduğunda çift stok düşümünü otomatik engelliyoruz.)
3. **Excel'deki Euro Tedarikçiler:**  
   Brifte "tedarikçilerimizden biriyle Euro çalışıyoruz" denmiş ancak `Cariler` sayfasında 3 ayrı tedarikçinin (`320.01.003`, `320.01.023`, `320.01.013`) bakiyesi Euro görünüyor. Üçü de dövizli mi takip edilecek?
4. **Açılış Bakiyelerinin Yaşlandırmaya Etkisi:**  
   31.12.2025 tarihli Excel açılış bakiyelerinde fatura vade tarihleri yer almıyor. Yaşlandırma raporunda (0-30, 31-60, 61-90, 90+ gün) açılış bakiyeleri için `Son İşlem Tarihi`ni mi baz alalım yoksa standart +30 gün vade mi ekleyelim?
5. **Risk Limiti Kapsamı & Konkordato/Kapalı Hesaplar:**  
   - Risk limiti kontrolüne açık bakiye dışında onaylı açık siparişler ve portföydeki henüz tahsil edilmemiş müşteri çekleri de dahil edilsin mi?  
   - Excel'in `Not` sütununda **"Konkordato ilan etti, mal verme!"** ve **"KAPANDI - kullanma"** yazan carilere saha satışçılarının sipariş girmesini tamamen engelleyelim mi, yoksa Patron Onayına mı düşürelim?
6. **Excel'deki Belirsiz/Sorunlu Satırlar:**  
   - Açılış bakiyesi `?` veya `yaklaşık 15 bin` yazan cariler, satış fiyatı `sorulacak` veya alış fiyatından düşük görünen ürünler (örn. `DMR-0007`, `SRM-0001`), negatif stoklar (`-73`, `-91` vb.) ve bozuk barkodlar (`8,60E+12`) için aktarım raporunda karantina/uyarı listesi üretiyoruz; bu kalemlerin kesin değerlerini muhasebeden ne zaman alabiliriz?
7. **e-Fatura UBL-TR 1.2 İçin Firma Künyesi:**  
   Demirtaş Yapı Market'in kendi VKN, Vergi Dairesi ve tam adres bilgilerini iletebilir misiniz? VKN/TCKN'si eksik cariler için UBL-TR XML üretiminde nasıl ilerleyelim?

Dönüşünüzle birlikte ilgili kuralları kesinleştirip canlıya alacağız.

Saygılarımla,
