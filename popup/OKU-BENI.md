# Kurulum — extract et, çalışsın

Bu zip **public_html içine açılacak** şekilde hazırlandı.
İçindeki `popup/` klasörü doğrudan yerine oturur, hiçbir dosyayı yeniden
adlandırman ya da taşıman gerekmez.

```
public_html/
└── popup/          ← zip'ten çıkan klasör tam buraya
```

`.htaccess` dosyaları da hazır ve doğru isimle içinde.

---

## A) Mevcut kurulumu güncelliyorsan  (senin durumun)

1. Zip'i `public_html/` içine yükle ve **extract** et → mevcut dosyaların üzerine yazılır
2. Panele gir → sağ üstteki **"Şimdi güncelle"** butonuna bas

Bitti.

### Neden ayarların kaybolmaz

Bu pakette **kasıtlı olarak bulunmayan** dosyalar:

`settings.json` · `stats.json` · `versions.json` · `popup-cron.log` ·
`.admin-throttle.json` · `embed.js` · `services.json` · `popup-config.php` ·
`kill.json` · `audit.json` · `settings-history.json` · `auto-last.json` · `coupons.json` ·
`stats-YYYY-AA.json` (aylık istatistik) · `.services-cache.json`

Bunlar senin verilerin. Pakette olmadıkları için extract sırasında
**üzerlerine yazılamaz.** Ayarların, istatistiklerin ve API anahtarın olduğu gibi kalır.

`embed.js` de pakette yok — bu yüzden yükleme sırasında sitendeki popup
kesintiye girmez; "Şimdi güncelle" dediğinde yeni sürümüyle yeniden üretilir.

Eski ayar dosyan (v2) otomatik olarak yeni şemaya (v3) taşınır:
mevcut otomatik popup'ın `autos[]` listesine geçer, manuel popupların korunur.
Hiçbir şey kaybolmaz.

---

## B) Sıfırdan kurulum

1. Zip'i `public_html/` içine aç
2. `popup/popup-config.example.php` dosyasını **`public_html`'in bir üstüne** kopyala
   ve adını `popup-config.php` yap. (Güvenlik için webroot dışında olmalı.)
   İçini doldur:
   - `api_url` ve `api_key` → panel API bilgilerin
   - `cron_token` → uzun rastgele bir anahtar
     (üretmek için: `php -r "echo bin2hex(random_bytes(24));"`)
3. `siten.com/popup/admin/` adresine gir → şifreni belirle →
   sana verilen `'admin_pass' => '...'` satırını `popup-config.php` içine yapıştır
4. Cron kur (15 dakikada bir):
   ```
   php /home/KULLANICI/domains/SITEN/public_html/popup/popup-cron.php
   ```
   CLI cron çalışmazsa HTTP ile:
   ```
   wget -q -O /dev/null "https://siten.com/popup/cron-run.php?key=CRON_TOKENIN"
   ```
5. Sitenin şablonuna tek satır ekle:
   ```html
   <script src="https://siten.com/popup/embed.js" async></script>
   ```

`settings.json` şart değil — yoksa sistem varsayılan bir otomatik popup ile çalışır
ve panelden ilk kaydettiğinde dosya kendiliğinden oluşur. Hazır bir başlangıç
dosyası istersen `settings.ornek.json`'un adını `settings.json` yap.

---

## İzinler

Extract sonrası izinler bozulduysa:

- Klasörler: **755**
- Dosyalar: **644**

`popup/` klasörü **yazılabilir** olmalı — sistem `settings.json`, `stats.json`,
`embed.js` gibi dosyaları buraya yazar.

---

## .htaccess görünmüyorsa

Bazı dosya yöneticileri nokta ile başlayan dosyaları gizler ya da açmaz.
Kontrol et: `popup/.htaccess` ve `popup/admin/.htaccess` yerinde mi?

Yoksa aynı içerik yedek olarak duruyor:
- `popup/htaccess-yedek.txt`        → `popup/.htaccess` olarak kopyala
- `popup/admin/htaccess-yedek.txt`  → `popup/admin/.htaccess` olarak kopyala

Bu dosyalar `settings.json`, log ve istatistik dosyalarının dışarıdan
okunmasını engeller — kurulu olduklarından emin ol.

---

## Kurulumdan sonra

- `cron-test.php` sadece cron çalışıyor mu testi içindir, silebilirsin.
- Güvenlik: `popup-config.php` içine kendi `cron_token`'ını yaz
  (`cron-run.php` içindeki varsayılan anahtar kaynak kodda yazılı olduğu için güvenli değil).
- PHP 8.x öneririm — 7.4 güvenlik yaması almıyor.

Panelin nasıl kullanılacağı ve tüm özellikler için: **KURULUM.md**

---

## Kendi popup tasarımını yapmak

Panel → **Şablonlar** → bir yerleşim ya da renk şablonu seç → **Kullan**.
Açılan formda:

- **İçerik** sekmesi: başlık, açıklama, buton, kupon, geri sayım, ikon, liste.
- **Stil** sekmesi: yerleşim (alt panel, yan panel, şerit, çark, kazıma kartı…), renk şablonu ve
  **Özel tasarım** anahtarı. Anahtarı açınca renkler, ölçüler, kenarlık, gölge, hizalama, karartma,
  animasyon ve istersen kendi CSS'ini yazabilirsin. Üstteki **canlı önizleme** kaydetmeden gösterir.
- Özel tasarım **kapalıysa** seçili şablonun hazır ayarları kullanılır.

Güncelleme sonrası panelde **"Şimdi güncelle"** butonuna bas.

---

## Yeni: kupon limiti, kişiye özel metin, kopyalama, şablonlarım, bot filtresi

- **Kupon limiti:** manuel popup → İçerik → "Kupon limiti (sunucuda)". Açıkken kod sayfa kaynağında görünmez,
  `coupon.php` hak kazanınca verir. Toplam kullanım ve "kişi başı 1 kez" ayarlanır. Çarkta stok her satıra yazılır:
  `Etiket | KOD | stok`. Popup listesinde "limit: 37/100 verildi" görünür, "sıfırla" ile sayaç sıfırlanır.
  `coupon.php` için `.htaccess` kuralı pakettedir; `.htaccess` dosyasını da üzerine yazmayı unutma.
- **Kişiye özel metin:** başlık, açıklama, rozet ve buton yazısında `{ad}`, `{bakiye}`, `{siparis}`.
  Veri yoksa yedek: `{ad|Dostum}`. Veri, sayfadaki `PANEL_USER` değişkeninden okunur.
- **Kopyala:** Popuplar sekmesinde her popup'ın yanında. Kopya kapalı gelir.
- **Şablonlarım:** Popuplar → bir manuel popup'ta "Şablon" butonu → Şablonlar sekmesinde "Şablonlarım".
- **Bot filtresi:** Gösterim kuralları'nda açık/kapalı. Botlara popup gösterilmez ve istatistiğe yazılmaz.

---

## Panel düzeni, Düşük bakiye sekmesi, popup'a özel istatistik

- **Düşük bakiye** artık ayrı sekme: aç/kapa anahtarı, bakiye eşiği, günlük/oturum/aralık sınırı, 11 hazır tasarım,
  metin ve tüm renk/ölçü ayarları ve üstte canlı önizleme. Bakiye seçicisi **Gösterim kuralları → Segment verisi**'nde.
- **İstatistik → Popup'a özel istatistik:** bir popup seç; gösterim, tıklama, günlük grafik, cihaz, kaynak, sayfa,
  kapanma süresi ve popup içi eylemler (çark, kazıma, kupon al) görünür. Cihaz/kaynak/sayfa ayrıntısı
  güncellemeden sonraki gösterimler için toplanır.
- **Popuplar** sekmesinde önce otomatik ve manuel liste, sonra katman sırası gelir.

---

## F5 sorunu ve popup istatistik modalı

- Panelde bir işlem yaptıktan sonra sayfa yönlendiriliyor; F5'e basınca artık "formu yeniden gönder" sorusu çıkmaz,
  işlem tekrarlanmaz. Sonuç mesajı bir kez gösterilir.
- Popuplar listesinde her popup'ın yanındaki **İstatistik** butonu (ve Düşük bakiye sekmesindeki buton) o popup'ın
  istatistiğini pencerede açar. Pencerenin üstünden 7 gün / 30 gün / 3 ay / 6 ay / 1 yıl / tümü seçilir.

---

## Sabit adres

Panel adresi her zaman `.../popup/admin/` olarak kalır. İşlem sonrası ve istatistik filtrelerinde adreste
`?tab=...&range=...` gibi ayrıntılar görünmez; seçimler oturumda tutulur. Son açık sekme F5'te korunur.
Eski `?tab=` bağlantıları da çalışır, sade adrese yönlenir.

---

## Aktif popuplar sekmesi

Soldaki menüde **Aktif popuplar (N)**: sadece açık olan popuplar, sitede gösterim sırasıyla. Her satırda
"Yayında / Zaman dışı / Süresi doldu" durumu, son 7 günün gösterim-tıklama sayısı, İstatistik, Düzenle ve Durdur
butonları vardır. Durdurunca popup listeden çıkar. Ana şalter ya da acil durdurma açıksa üstte uyarı görünür.

---

## Arşiv

Popuplar sekmesinde her popup'ın yanındaki **Arşivle** butonu popup'ı yayından kaldırır ve **Arşiv** bölümüne taşır.
Arşivdeki popuplar Popuplar, Aktif popuplar ve Katman sırası listelerinde görünmez, sitede gösterilmez; istatistiği
yine açılabilir. Arşiv bölümünden **Geri al ve yayınla**, **Geri al (kapalı)** ya da kalıcı **Sil** yapılır.

---

## Otomatik popup: kategoriye göre istatistik

Otomatik popup sürekli açık kalıp servisler yenilendikçe kategori değiştiği için (Instagram → TikTok…), popup'ın
istatistik penceresindeki **"İçerik bazında"** bölümü her kategoriyi/başlığı **ayrı** gösterir: dönemi, gösterim,
tıklama, oran, açık kalma süresi ve tıklanan servisler. "Gün gün hangi içerik gösterildi" tablosu da vardır.
Bu güncellemeden sonraki kayıtlar doğrudan popup altında tutulur; eski kayıtlar `versions.json` eşlemesiyle
(son 300 sürüm) hesaplanır.

---

## Sürüm kontrolü

`/popup/admin/surum.php` (giriş gerekir) hangi dosyaların güncel, hangilerinin eski ya da eksik olduğunu gösterir ve
"PHP önbelleğini temizle" butonu içerir. Panelin sol altında da "Sürüm N · kontrol" bağlantısı vardır.
Panelde "Şimdi güncelle" PHP önbelleğini de temizler.

---

## Sayfa hızı (PageSpeed)

Gösterim kuralları → **Hız (PageSpeed)**:
- **Hız modu (açık):** popup kodu sayfa yüklenip tarayıcı boşa çıkana kadar bekler; ilk gösterim en az 2,5 sn sonra olur.
- **Poppins yazı tipi (kapalı):** açılırsa Google Fonts'tan 6 ek istek yapılır.
- **Dönen renkli çerçeve (kapalı):** sürekli animasyondur; kapalıyken çerçeve aynı renklerde ama sabittir.

`.htaccess` artık `embed.js`'i sıkıştırır (yaklaşık 66 KB → 16 KB) ve 10 dk önbellekler.
PageSpeed/Lighthouse botu popup'ı hiç göstermez (bot filtresi); popup'ın sayfa puanına etkisi bu yüzden sadece `embed.js` dosyasının indirilmesidir.

---

## Qış modu ve Etiketlər

**Qış modu** sekməsi: açıq/bağlı, tarix aralığı, hansı popup-lara (hamısı ya da seçilənlər), 3 dizayn
(Qış Satışı, Gecə Qışı, Hədiyyə), qar (sıxlıq, sürət, telefonda az/yox) və satış elementləri (kampaniya nişanı,
"Sifariş et →" düyməsi, ən ucuz servis etiketi). Üstdə canlı önizləmə var. Qar və bütün dekor **yalnız popup-un
içindədir**, saytın öz qarına toxunmur. Klassik pəncərə, alt panel, tam ekran və yan panel yerləşimlərində işləyir.

**Etiketlər** (hər popup-un redaktə pəncərəsində, yeni "Etiketlər" sekməsi; qış modundan müstəqil də işləyir):
- Servis kartı etiketi: ƏN SƏRFƏLİ, YENİ, POPULYAR, ENDİRİM… (ən ucuza / ilkinə / hamısına / seçdiyin servis ID-lərinə), rəngi seçilir.
- Künc lenti (sol yuxarıda diaqonal): YENİ, ENDİRİM…
- Başlıq nişanı və kartlarda "Sifariş et →" düyməsi.
- Popup-da "Qış modu": qlobal ayarı izlə / zorla aç / bağla.

**Etiketlər sekməsi (yenilənmiş):** üstdə nömrələnmiş şəkil izahı (1 künc lenti, 2 başlıq nişanı, 3 kart etiketi,
4 "Sifariş et" düyməsi), "Necə görünəcək" canlı önizləməsi (nümunə servislərlə) və bir kliklə seçilən düymələr,
hazır mətnlər və rəng dairələri var.

**Etiketlər (sadələşdirilmiş):** sekmə açılanda yalnız "Necə görünəcək" önizləməsi və 10 hazır seçim görünür
(Endirim günü, Ən sərfəli, Yeni servis, Ən çox satılan, Sürətli başlayır, Son fürsət, Hədiyyə, Premium, Sadə, Təmizlə).
Birinə klik edəndə hamısı doldurulur. Hər şeyi öz əlinlə ayarlamaq üçün "Hər şeyi özüm ayarlamaq istəyirəm" bölməsini aç.
Yeni: **Effekt** (Parıltı / Nəbz) — "Sifariş et" düyməsi və etiket üçün.

## v16 — hata taraması ve hızlandırma

- **İstatistik aylık dosyalara bölündü** (`stats-2026-12.json` gibi). Önceden her
  gösterimde tüm geçmiş (aylarca veri) tek dosyada okunup yeniden yazılıyordu; artık
  sadece o ayın küçük dosyası yazılır. Eski `stats.json` silinmez, okunur ve
  birleştirilir — eski istatistiklerin kaybolmaz. 14 aydan eski aylar kendiliğinden silinir.
- **Sahte istek koruması:** stat.php'ye rastgele popup/servis id'leri gönderilerek
  dosyanın şişirilmesi engellendi (günlük anahtar sınırı).
- **Panelde kaydet / aç-kapat hızlandı:** servis listesi 10 dakika önbellekte tutulur
  (`.services-cache.json`), her kayıtta API'ye tekrar gidilmez. Cron ve
  **"Şimdi güncelle"** her zaman taze veri çeker.
- **Düzeltme:** popup kapanınca sitenin kendi `body` kaydırma ayarı geri yüklenir
  (önceden boşaltılıyordu — sitenin menüsü kaydırmayı kilitlediyse bozulabilirdi).
- **Düzeltme:** köşe lenti (ribbon) üst şerit / alt şerit / yüzen buton
  düzenlerinde artık çıkmaz (dar alanda taşıyordu).
- Tüm panel sekmeleri, modallar ve işlemler PHP uyarısı (Warning/Notice/Deprecated)
  için tarandı: temiz. Panel ve site JS'i lint'ten geçti: hata yok.
