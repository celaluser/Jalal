# tgwatch — Telegram servis duyurusu → Azerice çeviri → bot onayı → yayın

Herkese açık Telegram kanallarındaki yeni servis duyurularını algılar, kurallarınla Azericeye çevirir,
botun üzerinden **✅ Onayla / ✏️ Düzenle / 🔄 Yeniden oluştur / ❌ Reddet** butonlarıyla onayına sunar.
Onaydan sonra yayın yapar. Her şeyi web panelden izleyebilirsin.

> **Yayın şu an "manual":** Perfect Panel Admin API v2'de servis/kategori/sağlayıcı metotları henüz yok.
> Onaydan sonra iş "Onaylandı (yayın bekliyor)" olur; ekleme paketi web panelde durur, bota ayrıca mesaj gitmez.
> Metotlar yayınlanınca `src/Publisher/AdminApiPublisher.php` doldurulacak.

## Denenmiş / denenmemiş

| Parça | Durum |
|---|---|
| Çeviri, ayrıştırma, bot akışı, cron mantığı, web panel | Otomatik testler (`php tests/run.php`) + yerel PHP sunucusunda denendi |
| `public_html/system/tgwatch` düzeni, `.htaccess` koruması, web kurulum ekranı, webhook ucu (gizli anahtar) | Apache 2.4 + mod_php ile denendi. LiteSpeed'de **denenmedi** |
| Gerçek `t.me/s` sayfası | **Denenmedi** (geliştirme ortamından Telegram kapalıydı). Test sayfası Telegram'ın bilinen yapısına göre yazıldı |
| Telegram Bot API'ye gerçek istek | **Denenmedi** |
| Claude API çevirisi | Anthropic API'ye erişim var (sahte anahtar 401 döndü); gerçek anahtarla **denenmedi** |
| Çeviri bankası, eşleştirme, motor, kontrol | Otomatik testler + yerel panel |
| Sağlayıcı/panel API'sinden gerçek senkron | **Denenmedi** (bu ortamdan erişim yok) |
| Ayarlar sayfası, şifre değiştirme, oturumlar, tema/vurgu, temizlik, CSV, kanal filtresi | Otomatik testler + tarayıcıda denendi (Chromium) |
| Ekleme paketi, servis değişikliği duyuruları, uyarılar, Telegram ile giriş, yedek | Otomatik testler + sahte Telegram ile yerel panel. Gerçek Telegram'la **denenmedi** |
| Otomatik yayın (Admin API ile ad/açıklama yazma, kapatma/açma, onay kartı, geri alma) | Otomatik testler (sahte panel + sahte DeepSeek) + tarayıcıda web sayfası. Gerçek panele yazma **denenmedi** |

## Dosyalar

```
tgwatch/                 → zip'i İSTEDİĞİN klasöre aç (public_html içi ya da dışı)
  public/                → web panel (index.php) ve Telegram webhook (bot.php)
  config.php             → sunucuya özel gizli değerler (şifre, bot token); varsayılanlar src/defaults.php'de
  cron.php               → komut satırı cron'u (SSH varsa)
  public/webcron.php     → web cron ucu (cron-job.org)
  src/ tools/ tests/     → kod ve araçlar (web'den erişilemez)
  data/                  → veritabanı (otomatik oluşur, adı rastgele, web'den erişilemez)
```

Yol ayarı gerekmez: `public/app_path.php` tgwatch klasörünü kendisi bulur.
Örnek: zip `public_html/system/tgwatch` altına açıldıysa
panel `https://ALANADIN/system/tgwatch/public/`, webhook `https://ALANADIN/system/tgwatch/public/bot.php` olur.

**public_html içine açarsan:** Yalnızca `public/` web'den açılır. `config.php`, `cron.php`, `src/`, `tools/`, `tests/`, `data/`
`.htaccess` ile kapalıdır (Apache/LiteSpeed). Ayrıca veritabanı dosyasının adı rastgeledir, `.htaccess` çalışmasa bile tahmin edilemez.
Zip'i açarken gizli dosyaların (`.htaccess`) da çıktığından emin ol. **Sağlık** sayfasındaki "Web koruması" satırı bunu kontrol eder.
İstersen tgwatch'ı public_html dışına koyup sadece `public/` içeriğini web'e kopyalayabilirsin (o zaman `app_path.php` içindeki yolu düzelt).

## API sekmesi (tgwatch 1.5.0, eklenti 1.21.0)
Kenar menüde ayrı bir **API** bölümü: Chrome eklentisinin bağlandığı API'nin her şeyi tek sayfada.
- **Bağlantı:** API adresi ve anahtar (kopyala), bağlantı durumu ("Bağlı · son istek 2 dk önce"), bağlanan eklentinin sürümü ile sunucudaki sürüm, **Yeni anahtar üret** (eski anahtar hemen geçersiz olur), eklentiyi indir.
- **İstatistikler** (7/14/30/90 gün): bugünkü istek, toplam, hata oranı, ortalama süre; günlük başarılı/hatalı grafiği; işlem başına istek, hata, ortalama süre, son istek zamanı.
- **Son istekler:** son 40 istek (zaman, işlem, HTTP kodu, süre, IP, eklenti sürümü, hata metni). Yanlış anahtarla gelen istekler de (403) görünür. **İstatistikleri sıfırla**.
- **API işlemleri:** her işlemin ne yaptığı ve örnek gövdesi; `curl` ile deneme komutu.
- Kayıt: `api_stats` (günlük sayaç, 400 gün) ve `api_calls` (son ~300 istek). İstatistik yazılamazsa API cevabı etkilenmez. Eklenti sürümünü `X-Tgwatch-Ext` başlığıyla gönderir (1.21.0+).

## Sağlayıcı bakiyeleri: her dakika (tgwatch 1.4.0, eklenti 1.20.0)
- **Sunucu (cron):** her cron turunda "Sağlayıcı bakiyeleri kaç dakikada bir sorgulansın" (Ayarlar → Özellikler, varsayılan **1 dk**) dolduysa bütün sağlayıcılara `action=balance` sorulur ve sonuç kaydedilir. Gerçek sıklık cron'un sıklığından fazla olamaz: cron-job.org'da her dakika çalıştır.
- **Eklenti:** mini panel açık olmasa da arka planda **her dakika** tgwatch'taki son kaydı çeker ve saklar (sağlayıcılara yeni istek atmaz). Bakiye sekmesini açınca güncel değer hemen görünür; açıkken de kendiliğinden yenilenir. **Yenile** sağlayıcılara anında sorar. Sunucudaki kayıt 3 dakikadan eskiyse eklentinin isteği de anında sorgu yapar (cron durmuşsa bile güncel kalır).
- **Düşük bakiye uyarısı:** Ayarlar → Özellikler → "Düşük bakiye eşiği", ör. `USD=5, TRY=200` (`*=10` hepsi için). Bakiye eşiğin altına inince bota **bir kez** uyarı (6 saatte bir hatırlatma), üstüne çıkınca "düzeldi". Sağlayıcı bakiye sorusuna cevap vermezse de uyarı gelir. Uyarılar sayfasında "Sağlayıcı bakiyesi" ile kapatılır.
- `/balans` komutu da anında sorgular ve kaydı günceller.

## Kategori logosu (eklenti 1.16.0)

Kategori adını çevirirken eklenti logoyu da seçer: logo kutusuna tıklar → **Uploaded** sekmesi → uygun resim → (sonra) **Save**.
Uploaded'daki resimlerin adı yok (dosya adları rastgele), bu yüzden logo **mevcut kategorilerinden öğrenilir**: adında "TikTok" geçen
kategorilerde en çok hangi resim kullanılıyorsa yeni TikTok kategorisine o seçilir (Instagram, YouTube, Facebook, Telegram… 35+ platform;
kalın/italik Unicode adlar da tanınır). Öğrenme: liste kaydırılırken kendiliğinden, ya da mini panel → Ayarlar → **Logoları şimdi öğren**
(Services sayfasında listeyi baştan sona gezer). Ayarlar: **Kategoriye logo seç** (açık), **Mevcut logoyu değiştir** (kapalı: yalnız logosu
olmayan kategoriye seçer). **En güvenilir yol:** bir platform için logoyu bir kez kendin seçip Save'e basarsan eklenti "bu platform = bu resim" diye seçicinin kendi adresini öğrenir ve sonra hep onu kullanır. Adres tutmazsa resimler içeriğe göre karşılaştırılır (resim sunucusu izin verirse). Adı zaten Azerice olan kategoride ad değişmez, yalnız logo seçilip kaydedilir. Platform anlaşılmazsa ya da o platform için öğrenilmiş logo yoksa logo seçilmez, ad yine kaydedilir.
**Logo tablosu (eklenti 1.18.0) — kesin seçim:** mini panel → Ayarlar → **Logo tablosu** ayrı bir sayfa açar: her platformun yanında seçilecek logo görünür.
Durumlar: **Sabit** (sen sabitledin, hep bu), **Otomatik · N kategoride** (listede tek logo kullanılmış), **N farklı logo kullanılmış — birini seç** (küçük resimlerden birine tıkla, sabitlenir),
**Logo yok**. "Uploaded'da görülmedi" uyarısı: resim listede bir kategoride var ama Uploaded sekmesinde yok; eklenti onu seçemez, Uploaded'daki bir resmi seç.
**Otomatik N platformu sabitle** tek logolu olanların hepsini sabitler. **Özel kurallar:** "adında şu kelime geçerse → bu logo" (listede olmayan ağ, ya da "Reels", "Premium" gibi özel kategoriler);
özel kural her şeyden önce gelir. Seçim sırası: özel kural → sabit logo → listede o platformda en çok kullanılan logo. Seçim ızgarası Uploaded sekmesinde görülen resimleri gösterir
(eklenti seçiciyi her açtığında oradaki resimleri kaydeder; hiç görülmediyse herhangi bir kategoride Edit → logo → Uploaded'ı bir kez aç) ya da resim adresi yapıştırılır.
"Logoları şimdi öğren" listeyi baştan sona gezince kayıt yalnız şimdi var olan kategorilerden kurulur (adı değişen/silinen kategoriler yanlış oy vermez).
Elle seçilen logo yalnız kaydedilen pencereye aitse ve platform tabloda sabit değilse öğrenilir (eskiden vazgeçilen bir tıklama, sonra kaydedilen başka kategorinin platformuna yazılabiliyordu).
Tanınan ağ sayısı ~80 (Bigo, Clubhouse, WeChat, Viber, Bluesky, Yandex/Dzen, Rutube, Trustpilot, Website Traffic… eklendi).
**Denenmedi:** gerçek paneldeki logo kutusu ve seçici (logo yokken "Add icon" bağlantısı, varken ad kutusunun solundaki logo; "Icons / Emoji / Uploaded"
sekmeleri, "Upload file" düğmesi varsayıldı).

## Eklenti arka planda (1.15.0)

Başka sekmeye geçsen de başlattığın iş sürer (import çevirisi, açıklamalar, kategori akışı, import sonrası otomatik kategori):
beklemeler eklentinin service worker'ında yapılır (Chrome arka plandaki sekmenin zamanlayıcılarını kısar, service worker'ınkini kısmaz),
kaydırmalar arka plandayken anında yapılıp kaydırma olayı elle tetiklenir, iş sürerken sekme Bellek Tasarrufu ile kapatılmaz.
Panel sekmesi açık kalmalı. **Denenmedi:** kategoriyi en üste **sürükleme** panelin kendi sürükle-bırak kütüphanesine bağlı; arka plandaki
sekmede çizim durduğu için çalışmayabilir. Olmazsa eklenti "sürükleme çalışmadı" der, kategori kaydedilmiş kalır; elle taşıyabilirsin.

## Açıklama çevirisi (eklenti 1.14.0, tgwatch 1.3.0)

Eklenti servis **açıklamalarını** da çevirir: import ekranında her satırda (adı zaten Azerice olan satırlarda da, ada dokunmadan) ve
Services sayfasındaki **Edit description** penceresinde ("tgwatch: açıklamayı çevir" düğmesi; kaydetmek sana kalır).

**Karma mod** (önerilen): 1) **tgwatch bankası**: aynı açıklama daha önce çevrildiyse bankadaki karşılık → 2) **Google Translate**
satır satır taslak → 3) **DeepSeek** taslağı sözlük terimlerinle (Sözlük → terimler; markalar çevrilmez) düzeltir. DeepSeek'in cevabı
denetlenir (satır sayısı, sayılar, bağlantılar); geçmezse ya da hata verirse Google taslağı kullanılır. Doldurulan açıklama bankaya öğretilir.
Ad kurallarındaki kelime kelime çeviri açıklamalara uygulanmaz: makine çevirisi yoksa açıklama olduğu gibi kalır.

- **tgwatch → Çeviri ayarları → Açıklama çevirisi:** mod (Karma / Yalnız Google / Yalnız DeepSeek / Yalnız banka), Google API anahtarı
  (Cloud Translation API), DeepSeek API anahtarı ve modeli, aylık istek sınırı ve bu ayın kullanımı. Anahtarlar veritabanında saklanır,
  sayfada maskeli görünür. İstersen `config.php`'ye `google_api_key` / `deepseek_api_key` de yazabilirsin.
- **Eklenti mini paneli → Ayarlar:** "Açıklamaları da çevir" (aç/kapa) ve "Açıklama kaynağı" (tgwatch ayarı / Karma / Google / DeepSeek / Banka).
- **Geri al** adları ve açıklamaları birlikte orijinale döndürür.
- **Denenmedi:** gerçek Google / DeepSeek anahtarıyla istek; import ekranındaki açıklama alanının gerçek yapısı ("Description" yazısından
  sonraki textarea / zengin editör varsayıldı). Testler sahte HTTP (sunucu) ve taklit import ekranıyla (eklenti).

## Kurulum (DirectAdmin, SSH gerekmez)

### 0. Eski token
Daha önce bir sohbete token yapıştırdıysan: BotFather → `/mybots` → bot → **API Token → Revoke current token**.
Token'ı, Claude anahtarını ve şifre hash'ini **yalnızca hosting'deki config.php'ye** yaz. Sohbete yazma.

### 1. Bot
BotFather → `/newbot` → token'ı al.

### 2. Dosyalar ve PHP
1. File Manager → istediğin klasöre zip'i yükle ve **Extract** et.
2. DirectAdmin'de **Select PHP Version** / **PHP Selector** (adı hosting'e göre değişir): **8.1+** seç,
   `curl`, `mbstring`, `dom`, `pdo_sqlite` eklentilerini aç.

### 3. config.php ve panel şifresi
1. tgwatch klasöründe `config.php` adlı bir dosya oluştur, içine şunu yaz ve izinlerini **600** (ya da 640) yap:
   ```php
   <?php
   return [
       'bot_token' => 'BOTFATHER_TOKENI',
   ];
   ```
2. Paneli aç (`…/tgwatch/public/`). Şifre yoksa **Panel şifresi yok** ekranı gelir: şifreyi iki kez yaz, çıkan `admin_password_hash` satırını `config.php`'deki `return [` altına ekle. Bu ekran hiçbir dosyaya yazmaz.
3. Sayfayı yenile, giriş yap. Webhook, cron anahtarı, Telegram ID ve diğer her şey **Ayarlar**'dan yapılır.

Varsayılan değerler `src/defaults.php`'dedir (kodun parçası, silme). `config.php` yalnızca değiştirmek istediğin satırları içerir.

### 4. Webhook ve Telegram ID
1. Panel → **Sağlık** → **Webhook'u kur** → **Webhook bilgisi** ("Son hata: yok" görmelisin).
2. Bota `/start` yaz → bot "Telegram ID'niz: …" der. Bu sayıyı `config.php` → `owner_id` olarak yaz.
3. Tekrar `/start` → "✅ tgwatch hazır" gelmeli.

HTTPS sertifikan yoksa ya da webhook hata veriyorsa: `'bot_mode' => 'polling'` yap ve **Webhook'u kaldır**.
Butonlar o zaman cron her çalıştığında işlenir.

### 5. Kontrol
Panel → **Sağlık** → **Ağ testlerini çalıştır**. ✗ olan satırları düzelt. (SSH varsa aynısı: `php tools/check.php`.)

### 6. Kanal ve ilk deneme
1. Panel → **Kanallar** → kanal ekle → **Test** (kaydetmeden okur ve çeviriyi gösterir).
2. Aynı sayfada **"son 3 gönderiyi gerçekten işle"** → servis duyurusu varsa bota onay mesajı gelir.
   (SSH varsa: `php cron.php --test`, `php cron.php --backfill=3`.)

### 7. Cron (cron-job.org — SSH gerekmez)
1. Panel → **Sağlık → Kurulum bilgileri** → **cron-job.org adresi**ni kopyala:
   `https://ALANADIN/…/tgwatch/public/webcron.php?key=CRON_KEY` (`cron_key` config.php'de olmalı, Kurulum ekranı üretir).
2. cron-job.org → **Create cronjob** → URL'yi yapıştır → **Every minute** → kaydet.
   İstersen anahtarı URL yerine **Advanced → Headers** kısmında `X-Cron-Key: CRON_KEY` olarak gönder, URL'den `?key=` kısmını sil.
3. **Özet** sayfasında "Cron son çalışma" 1 dakika içinde güncellenmeli.

Uç her zaman HTTP 200 döner (cron-job.org art arda hata alınca işi kapatıyor). Gövdede `ok` ya da `errors: N` ve kanal özeti yazar,
ayrıntılar paneldeki **Loglar**'dadır. Bir tur en fazla `web_cron_time_limit` (20 sn) sürer, cron-job.org 30 sn bekler.
Anahtar yanlışsa 403 döner. Bu adres anahtar içerdiği için gizli tutulmalı.

Hosting'de cron varsa onun yerine: `* * * * * PHP_YOLU /TAM/YOL/tgwatch/cron.php >/dev/null 2>&1`
(PHP_YOLU: `/usr/local/bin/php`, `/usr/local/php81/bin/php`, `/opt/alt/php81/usr/bin/php`…).

Normal çalışmada kanal ilk kez okunduğunda **eski gönderiler işlenmez**, sadece sonrakiler işlenir.

## Web panel

Tasarım Apple'ın arayüz ilkelerini (HIG) izler. Sistem yazı tipi kullanılır (Apple cihazlarda SF Pro, Windows'ta Segoe UI), dış yazı tipi ya da kütüphane yüklenmez. Buzlu cam efekti yalnızca kenar menü, üst çubuk, mobil sekme çubuğu, komut paleti ve alttaki işlem çubuğunda kullanılır; içerik opaktır. Görünüm sistemin açık/koyu ayarını izler. Azaltılmış saydamlık, yüksek kontrast ve azaltılmış hareket tercihleri desteklenir.

- **Genel bakış:**
  - Kararını bekleyen iş sayısı ve dört kutucuk, her birinde 14 günlük eğilim çizgisi: bugün gelen servis, sitede yayın bekleyen, bankadan çevrilme oranı, Claude kullanımı.
  - Son 14 gün grafiği: üzerine gelince ya da klavyeyle odaklanınca ayrıntı gösterir, tablo görünümü vardır.
  - Kanal sağlığı, sıradaki işler ve hızlı onay.
  - Sistem durumu: kanal okuma, bot, banka, yayın.
  - Çevirinin kaynağı dağılımı ve son etkinlikler.
- **Onay kuyruğu:** Karar bekleyen tüm işler. Her serviste Azerice ad büyük, kaynak ad altında küçük yazılır, çevirinin nereden geldiği gösterilir.
- **İşler:** Arama (servis ID, iş numarası, kelime), durum ve kanal filtresi, sayfalama, toplu onaylama, reddetme ve "sitede yayınlandı say".
- **İş sayfası:** Her ad ayrı bir kutuda düzenlenir, "Kaydet ve onayla" tek adımdır. Eksik kelimeler oradan sözlüğe eklenir. Onaylanan işte ID'ler ve adlar kopyalanabilir ya da `.txt` olarak indirilebilir. "claude.ai için hazırla" butonu da buradadır.
- **Sözlük, Çeviri bankası, Çeviri ayarları, Kanallar, Kayıtlar, Sağlık:** Önceki bölümlerde anlatıldığı gibi.
- **Ekleme paketi (iş sayfası ve bot mesajı):** Kanalın sağlayıcısı Kanallar sayfasında seçilir (tek sağlayıcı varsa otomatik). Pakette sağlayıcıdaki servis ID'si, sağlayıcı fiyatı, önerilen satış fiyatı (Eşleştirme'den öğrenilen kâr formülü; Çeviri ayarları > Fiyat önerisi'nden elle de verilebilir), min/max, kategori (ikonu panelindeki kategorilerden öğrenilir, panelde var/yeni) ve "panelinde zaten var" uyarısı bulunur. Formülün çalışması için "Eşleştirmeyi çalıştır" bir kez çalıştırılmalı.
- **Servis değişiklikleri:** Kanalda "fiyat değişti" ya da "servis kapatıldı" duyurusu gelirse yeni servis sayılmaz. Panelindeki etkilenen servisler bulunur, ne yapman gerektiği yazılır, bota ✅ Yaptım / 🚫 Yoksay butonlu mesaj gider.
- **Uyarılar ve güvenlik:** Telegram uyarıları (kanal okunamıyor, cron durdu, webhook hatası, Claude limiti, uzun süre servis gelmedi, servis değişikliği, giriş) tür tür açılıp kapatılır; günlük özet saati seçilir. **Telegram ile iki adımlı giriş:** Şifreden sonra bota 6 haneli kod gelir (5 dk, 5 deneme). Açarken önce test kodu doğrulanır, kilitlenme olmaz. Yine de kilitlenirsen `config.php` içine `'login_2fa' => false,` yaz. Hosting Telegram'a doğrudan erişemiyorsa `'telegram_api_base'` ile ara sunucu adresi verilir.
- **Yedek:** Sağlık sayfasından indir/geri yükle (ayarlar, kanallar, çeviri bankası; API anahtarları yedeğe girmez).
- **Ayarlar:** `config.php`'deki her şey panelden değişir (Telegram, yayın, kanal okuma, güvenlik, görünüm, veri). Panelden kaydedilen değer `config.php`'nin üstüne yazılır; her satırda değerin nereden geldiği yazar. Token, anahtar gibi gizli değerler ekrana yazılmaz (boş bırakmak = değiştirme). Burada ayrıca:
  - **Telegram:** botu sına, test mesajı.
  - **Güvenlik:** şifre değiştirme (açık oturumlar kapanır), "tüm oturumları kapat", son girişler ve hatalı denemeler, oturum süresi ve kilit ayarı. Kilitlenirsen `config.php`'ye `'panel_settings' => false` yaz: yalnızca `config.php` geçerli olur.
  - **Görünüm:** açık/koyu/sistem teması, 5 vurgu rengi, rahat/sıkı yoğunluk.
  - **Veri ve bakım:** eski kayıtları ve (istenirse) bitmiş işleri otomatik silme, veritabanını sıkıştırma, tüm servisleri CSV indirme, yedek, sistem bilgisi.
- **Bot komutları (yalnızca sahip):** `/bekleyen` (karar bekleyen işler + **Hepsini onayla**: önce "N iş onaylansın mı?" sorar; eksik kelimesi olan ya da Claude sırasındaki işleri atlar), `/is 5` (işi butonlarıyla yeniden göster), `/onayla 5`, `/reddet 5`, `/ara 13125` (ID ya da kelime), `/fiyat 0.44` (önerilen satış fiyatı), `/servis`, `/kapat`, `/ac`, `/kategori`, `/zarar` (panel yönetimi, aşağıda), `/paylas` (son importun kanal önizlemesini Paylaş / Düzenle / Paylaşma düğmeleriyle yeniden gönderir; güncellemeden sonra yeni düğmeleri denemek için de), `/balans` (eklediğin tüm sağlayıcıların güncel bakiyesi tek mesajda: her sağlayıcının API'sine `action=balance` sorulur, hata veren ayrı satırda, para birimine göre toplam; daha önce komut listesini kaydettiysen bir kez kendiliğinden eklenir), `/ozet`, `/kanallar`, `/degisiklik`, `/yedek`, `/yardim`, `/durum`. Telegram'da "/" menüsünde görünmesi için Ayarlar → Telegram → "Bot komut menüsünü güncelle"ye bir kez bas.
- **Bot komutlarını panelden ayarlama (Sistem → Bot komutları):** Her komutun adını (`/bekleyen` → `/beklenen`), ne yapacağını (14 eylemden seçilir: bekleyen işler, işi göster/onayla/reddet, ara, fiyat, özet, durum, kanallar, değişiklik bildirimleri, yedek, kanalları şimdi oku, yardım, **sabit cevap**), Telegram menüsündeki açıklamasını ve açık/kapalı durumunu belirlersin. Aynı eyleme ikinci bir ad vererek takma ad, "Sabit cevap" ile kendi komutunu (örn. `/kampanya` → yazdığın metin) ekleyebilirsin; en alttaki boş satırlar yeni komut içindir. Kaydedince Telegram'daki "/" menüsü de güncellenir. Ad kuralı (Telegram): küçük harf a-z, rakam, `_`, en çok 32 karakter; Türkçe harfle yazılan komut ASCII karşılığına denk gelir (`/özet` → `ozet`). Hatalıysa hiçbiri kaydedilmez ve yazdıkların ekranda kalır. Ana anahtar kapalıyken hiçbir komut çalışmaz. `/start`, `/id`, `/iptal` sabittir.
- **Otomatik yedek:** Ayarlar → Veri ve bakım. Her gün ya da haftada bir (saat seçilir, varsayılan 04:00 sonrası ilk cron turu) yedek dosyası Telegram'dan sana, ve/veya e-posta ekiyle gönderilir. İçinde çeviri bankası, sözlük, kanal listesi ve ayarlar var; API anahtarı ve şifre yok. Gönderilemezse uyarı gelir ve 30 dk sonra tekrar denenir. "Şimdi yedekle ve gönder" düğmesi ve son sonuç aynı sayfada. Dosyayı geri yüklemek için Yedekten geri yükle.
- **Dikkat gerekenler (Genel bakış):** Okunamayan gönderiler, 24 saattir eklenmeyen onaylı işler, 12 saattir bekleyen işler, kaçırılmış gönderi, cron/kanal sorunları ve "ikinci uyarı yolu yok" uyarısı tek şeritte, tıklanınca ilgili sayfaya gider.
- **Okunamayanlar (Masa):** Servis duyurusuna benzeyen (ID benzeri sayı + servis/fiyat kelimeleri, ya da çok satırda sayı) ama ayrıştırılamayan gönderiler burada listelenir; "Düzeltip iş yap" metni Yeni iş ekranına taşır. Yalnızca metin içeren gönderiler izlenir; görselin içindeki liste okunamaz.
- **Kaçırılan gönderi:** Cron uzun süre durup dönerse kanalın ilk sayfası son ~20 gönderiyi verir; sistem `?before=` ile geriye giderek eksikleri tamamlar. Hâlâ boşluk varsa (5+ mesaj) Telegram uyarısı ve Kayıtlar'da satır oluşur.
- **Para birimi:** ₽, ₺, ₼/AZN, € ve "руб/TL/EUR" fiyatlar tanınır. Ayarlar → Kanal okuma → Kurlar'a `RUB=0.011, TRY=0.029` gibi yazarsan dolara çevrilir ve mesajda "💱 100 RUB ≈ $1" görünür. Kur yoksa fiyat boş bırakılır ve mesajda uyarı çıkar (yanlış fiyat önerilmez).
- **İkinci uyarı yolu:** (1) Ayarlar → Telegram → Uyarı e-postası: Telegram uyarısı gitmezse (ya da "her uyarı" modunda her zaman) e-posta gider; hosting `mail()` gerekir. (2) Ayarlar → Kanal okuma → İzleme anahtarı: `public/monitor.php?key=…` adresini UptimeRobot gibi bir servise ekle; cron durursa ya da kanal 3 saat okunamazsa 503 döner ve o servis sana e-posta atar.
- **Hatırlatma:** Onaylandı ama 24 saatten uzun süredir panele eklenmemiş işler için günde bir uyarı (Uyarılar sayfasından kapatılabilir).
- **Klavye:** `g` + `d/q/j/c/u/s/l/h/r` sayfaya gider, `n` yeni iş, `?` kısayol listesi. Onay bekleyen sayısı sekme başlığında görünür: `(3) Onay kuyruğu`.
- **Aynı servis birden çok kanalda:** Aynı sağlayıcıdaki aynı servis ID'si son 7 gün (Ayarlar → Kanal okuma → "Aynı servisi tekrar sayma") içinde ikinci kez gelirse yeni iş açılmaz; ilk işe "ayrıca paylaşan @kanal" olarak eklenir, onay mesajı güncellenir. Bir gönderide hem eski hem yeni servis varsa yalnızca yenileri için iş açılır ve "N servis #X işinde zaten var" notu düşülür. Aynı fiyat değişikliği/kapanma duyurusu da tek bildirimde birleşir. Kanallar farklı sağlayıcıya bağlıysa (Kanallar → Sağlayıcı) ID'ler karıştırılmaz. Elle eklenen işler (kanal "elle") bu kontrolden muaftır; 0 yazarsan özellik kapanır.
- **Öncelikli sağlayıcı modu (Ayarlar → Kanal okuma ya da Kanallar sayfasının üstü):** Bir sağlayıcıyı ⭐ öncelikli seçersin; aynı servisi farklı sağlayıcıların kanalları duyurunca sistem onu tercih eder. Öncelikli sağlayıcının kanalı gelirse, karar bekleyen diğer sağlayıcı işlerindeki aynı servisler oradan çıkar (iş boşalırsa kapanır) ve yeni iş onların yerine geçer. Başka sağlayıcıdan gelen servis öncelikli sağlayıcıda zaten varsa yeni iş açılmaz. Başka sağlayıcıdan gelen yeni servis için öncelikli sağlayıcının katalogunda benzeri varsa onay mesajında ⭐ ile gösterilir. "Aynı servis": aynı platform, aynı sayılar (50K, 30 gün…) ve ad kelimeleri en az %80 benzer. Kanalların sağlayıcısı Kanallar sayfasında seçilmiş olmalı; sağlayıcısı belli olmayan kanallar bu kuraldan muaftır. Boş bırakırsan ilk gelen kazanır.
- **Yeni iş (İşler → Yeni iş):** Telegram'dan okunamayan duyuruları elle yapıştır; kanaldan gelmiş gibi çevrilir ve bota gider.
- **Servisler (Araçlar):** Sağlayıcı ve kendi panelindeki servisleri ID/ad/kategori ile ara; önerilen satış fiyatını gör; fiyat hesaplayıcı.
- **Fiyat denetimi:** Eşleşen servis çiftlerinde senin fiyatın ile sağlayıcı fiyatı/formül karşılaştırılır: zarar, düşük, yüksek, uygun; tolerans ayarlı; CSV.
- **Raporlar:** 7/30/90/365 gün için kanal başına iş, onay oranı, ortalama karar süresi, çeviri kaynağı dağılımı, servis değişiklikleri; CSV.
- **İş silme ve not:** İş sayfasından ve İşler listesinde toplu silme; her işe not.
- **Otomatik onay:** Kanallar → Filtre ve not → "Bütün adlar bankadan gelirse otomatik onayla". Varsayılan kapalı; yalnızca eksik kelime olmayan, tamamı bankadan gelen işler onaylanır.
- **Cron geçmişi:** Sağlık sayfasında son çalışmalar (süre, yeni iş, hata).
- **Kanal filtresi ve not:** Kanallar sayfasında her kanal için "şu kelimeler geçen gönderileri yoksay" ve kısa not.
- **Kısayollar:**
  - **⌘K / Ctrl K:** Komut paleti; sayfaya git ya da iş ara, ok tuşları ve Enter ile.
  - **/:** Aramaya odaklanır.
  - Kenar menü üst çubuktaki düğmeyle gizlenebilir, tercih tarayıcıda hatırlanır.
- **Dinamik arayüz (JavaScript açıkken):** Sayfalar tam yenilenmeden değişir (yumuşak geçiş, geri tuşu çalışır); onay/ret gibi işlemler sayfayı yenilemeden yapılır ve köşede bildirim çıkar. Üstteki **Canlı** düğmesi açıkken 15 sn'de bir hafif bir sorgu yapılır: yeni duyuru gelince bildirim çıkar, rozetler güncellenir, Genel bakış/Kuyruk/Değişiklikler/İşler/Kayıtlar sayfaları yazı yazarken ya da seçim yaparken bozulmadan kendini yeniler. Sayılar sayarak açılır, grafikler büyür, kartlar sırayla belirir (azaltılmış hareket tercihinde kapalı). JavaScript kapalıyken her şey eskisi gibi çalışır.
- **Ad kalıbı (Çeviri → Sözlük):** Çevrilen adın biçimini panelden belirlersin: hangi parçalar adda kalsın (en çok, en az, hız, garanti, başlama süresi, iptal, kalite), parça sırası (kaynaktaki sıra ya da derli toplu: ana ad, kalite, garanti, … Min, Maks, hız), ayraç (`|`, `-`, `•`, `/`, `·`, `,`), emojileri silme, başa/sona eklenecek metin (örn. `⚡` ya da `[Premium]`) ve en çok uzunluk (sığmazsa önemsiz parçalar sırayla atılır, ana ad hiç atılmaz). **Önizle** kaydetmeden dört örnekte sonucu gösterir (son işlerden gerçek adlar dahil); **Kaydet** açık işlerdeki adları da yeniler (elle düzenlenenler ve Claude adları hariç). Çeviri bankası adları ve kurallarla çevrilenler aynı kalıptan geçer.
- **Profil ve çıkış:** Sağ üstteki yuvarlak avatar menüsü (adın baş harfleri) Profil, Ayarlar, Klavye kısayolları ve **Çıkış yap** içerir; telefonda da erişilir. **Ayarlar → Profil** sayfasında görünen adı değiştirir, bu oturumun IP/tarayıcı/giriş zamanı/kalan süresini, önceki girişi, şifrenin son değişimi, iki adımlı giriş ve IP sınırı durumunu, son girişleri görür, tüm oturumları kapatır ya da çıkış yaparsın. Giriş kapalıysa (`login_required => false`) çıkış düğmeleri yerine "Giriş kapalı" yazar.
- **Sade menü ve cam görünüm:** Kenar menü ve mobil alt çubuk yalnızca 6 bölüm gösterir: **Genel bakış, İşler, Kanallar, Çeviri, Analiz, Ayarlar**. Bölümün alt sayfaları sayfanın üstünde sekmeler olarak durur (İşler: Onay kuyruğu / Tüm işler / Değişiklikler / Okunamayanlar; Çeviri: Sözlük / Çeviri bankası / Çeviri ayarları; Analiz: Servisler / Fiyat denetimi / Raporlar; Ayarlar: Ayarlar / Uyarılar / Bot komutları / Sağlık / Kayıtlar). Bekleyen sayıları bölüm ve sekme rozetinde, onay bekleyen sayısı sekme başlığında görünür. Arka plan yumuşak renkli (iOS tarzı), kartlar ve menü yarı saydam buzlu cam; açık/koyu temada ve "saydamlığı azalt" ya da "yüksek karşıtlık" ayarında düz yüzeye döner. Komut paleti (⌘K) tüm sayfalara hâlâ ulaşır.
- **Hız:** Sayfa geçişleri tam yenilenmez; menü bağlantısının üzerine gelince (telefonda dokununca) sayfa arka planda önceden istenir, tıklayınca hazır gelir. Yükleme çubuğu ve soluklaşma yalnızca 150 ms'den uzun beklemede görünür; sayfa geçişlerinde giriş animasyonu ve sayaç animasyonu yok. Telegram'a ağ çağrısı yapabilen uyarı kontrolü artık tıklamayı bekletmez: sayfa gönderildikten sonra arkada çalışır (sunucu bunu destekliyorsa; cron ve bot zaten çalıştırır).
- **Bildirimler:** Köşedeki bildirimler en çok 3 tane, aynı metin tekrar etmez, 5 sn (hata 12 sn) sonra kaybolur ve başka sayfaya geçince temizlenir. "Dikkat gerekenler" şeridi yalnızca gerçekten bir şey yapılması gerekenleri (en çok 3, fazlası "ve N uyarı daha") gösterir; bilgi notları Sağlık sayfasındadır. "Giriş kapalı" uyarısı yalnızca Genel bakış, Ayarlar ve Sağlık'ta tek satır çıkar.
- **Mobil ve tablet uyumu:** 760 px altında tablolar kart olur (her hücrenin başlığı satırın solunda), toplu seçim kutusu kartın köşesine gelir; düğme, kutu ve menü satırları dokunmatik için en az 44 px, giriş kutuları 16 px yazı boyutundadır (iOS'ta yakınlaşma olmaz). Yatay taşma kalmadı; uzun adres/kodlar satır kırar. JavaScript kapalıysa tablolar eskisi gibi yatay kayar.
- **Mobil:** Altta sekme çubuğu (Genel, Kuyruk, İşler, Kanallar, Menü).
- **JavaScript'siz de çalışır:** Kopyalama, onay sorusu, komut paleti, ipucu ve menü gizleme JavaScript ile gelir. Formlar, arama ve gezinme JavaScript kapalıyken de çalışır.

## Çeviri bankası ve çeviri yöntemi

**Çeviri bankası** (panel → Çeviri bankası) önceki çevirilerini tutar. Yeni bir ad gelince şu sırayla çevrilir:

1. Ad bankada birebir varsa bankadaki karşılık kullanılır ("Bankadan").
2. Yoksa ad ` | ` ile parçalara bölünür. Her parça bankadaki parçalarda aranır. Sayılar şablona çevrildiği için "30 Days Refill" bir kez öğrenilince "60 Days Refill" de çevrilir. "Threads Followers" öğrenilince "Kick Followers" da çevrilir ("Kısmen bankadan").
3. Bankada olmayan parçalar kurallar ve sözlükle çevrilir ("Kurallarla").

**Anlam denetimi (1.17.0 / 1.13.1):** Parçalar ` | ` sırasıyla öğrenilir. Azerice adda bir parça atılmış ya da yer değiştirmişse eski sürümler kaymış çiftler öğreniyordu ("No Refill" ↔ "Sürətli 🚀" ya da "Qarantili", "Day 10K 🚀" ↔ "🚀"). Artık bir parça çifti yalnızca iki tarafta sayılar aynıysa ve qaranti (qarantili/qarantisiz), azalma, ləğv ve yavaş anlamı aynıysa öğrenilir ve kullanılır. Bankadaki eski kaymış çiftler silinmez, okunurken atlanır. İngilizcesi "No Refill" iken Azericesi "Qarantili" olan (ya da tersi) tam ad kaydı da kullanılmaz: ad parça parça çevrilir.

**Qaranti sözü (1.17.1 / 1.13.2):** İngilizcede "Refill" / "Guarantee" sözü varsa Azericede de "Qarantili" sözü olmalı. Eski panel adlarındaki "30 Days Refill ♻️" → "30 Gün ♻️" ve "Lifetime Refill" → "Ömürlük Bərpa Butonu Aktif" yazımları artık örnek alınmaz; kural "30 Gün Qarantili ♻️" / "Ömürlük Qarantili" yazar. "Bərpa Butonu" yalnızca İngilizcede "Button" geçiyorsa kabul edilir. İngilizcede yalnız "♻️" varsa ("30 Days ♻️") eski yazım kullanılabilir.

Bankayı doldurmak için:
- **Kaynaklar:** Kendi panelini (Azerice adlar) ve sağlayıcıları (İngilizce adlar) API adresi ve anahtarıyla ekle. Standart SMM API kullanılır (`action=services`, ör. `https://panel.com/api/v2`).
- **Eşleştirme:** Kendi servislerini sağlayıcı servisleriyle eşleştirir. Kullandığı sinyaller: aynı min/max, aynı platform, addaki sayılar, iade/iptal özellikleri ve fiyat. Fiyat formülünü (kâr yüzdesi, sabit kâr, kur) kesin eşleşmelerden kendisi bulur ve sayfada gösterir. Emin olamadığı eşleşmeleri "kontrol bekleyen" listesine koyar; Doğru/Yanlış ile karar verirsin, reddettiğin bir daha önerilmez.
- **Kendi kendine öğrenme:** Onayladığın her iş bankaya eklenir. Elle düzelttiğin adlar en yüksek öncelikle eklenir.
- Bankadaki her çifti arayabilir, düzeltebilir, silebilir ya da elle ekleyebilirsin.

**Çeviri yöntemi** (panel → Çeviri ayarları):

| Yöntem | Ne yapar | Maliyet |
|---|---|---|
| Kurallar + banka (varsayılan) | Yukarıdaki sıra | Ücretsiz |
| Karma | Bankadan tam çevrilemeyen ya da eksik kelimeli adlar Claude'a gider | Claude API, sadece gerektiğinde |
| Tüm adlar Claude ile | Hepsi Claude'a gider, bankadan örneklerle | Claude API |
| claude.ai için hazırla (her zaman) | İş sayfasında hazır metin oluşur. Bunu claude.ai'ye (Pro aboneliğin) yapıştırır, cevabı geri yapıştırırsın | Pro planın, ek ücret yok |

- **Claude API, Pro aboneliğinden ayrıdır:** console.anthropic.com'da hesap açılır, kredi yüklenir. Anahtar panelden girilir, sadece sunucudaki veritabanında saklanır.
- **Model seçimi:** Claude Opus 5.5 (varsayılan, en kaliteli), Sonnet 5.5 ya da Haiku 5.5 (en ucuz). Aylık istek sınırı ve tahmini harcama panelde görünür.
- **Claude'a her istekte giden:** senin kuralların (panelden düzenlenir), sözlük, kalıplar, her ad için bankadan benzer örnekler ve kural tabanlı taslak.
- **Kontrol:** Claude'un önerisi kullanılmadan önce denetlenir: sayılar, emojiler ve parça sayısı değişmemiş olmalı, onaylı sözlük terimleri korunmuş olmalı. Geçmeyen öneri kullanılmaz, nedeni iş sayfasında ve botta görünür.
- **Zamanlama:** Karma ya da Claude modunda yeni iş önce banka ve kurallarla anında bota gider. Claude iyileştirmesi bir sonraki kanal okumada yapılır ve bottaki mesaj güncellenir.
- **Silinecek ifadeler:** Reklam etiketleri gibi ifadeler çeviriden önce addan çıkarılır (Çeviri ayarları).
- **Denenmedi:** Gerçek bir anahtarla Claude çağrısı. Bu ortamdan Anthropic API'ye ulaşılabildi (sahte anahtar 401 döndü), ama başarılı bir çeviri isteği denenmedi. Ayarlar sayfasındaki **Kaydet ve Claude'u dene** butonu bunu iki örnek adla test eder.

## Kullanım

- **✅ Onayla** → bota yeni mesaj gitmez; onay mesajı "✅ Onaylandı (yayın bekliyor)" olur. Import paketi (ID listesi, ID → ad, `.txt`)
  web panelde işin sayfasındadır. Elle ekledikten sonra **Sitede yayınlandı olarak işaretle**.
  Perfect Panel API'si gelince yayın otomatik olur ve bota yalnızca kısa bir **"✅ Sitede yayınlandı"** bildirimi gelir.
  Botta iki kez basmak aynı işi iki kez yayınlamaz.
- **✏️ Düzenle** → bot listeyi `ID | ad` biçiminde gönderir. Sadece değiştirdiğin satırları geri yaz. `/iptal` ile vazgeçersin.
- **🔄 Yeniden oluştur** → güncel sözlükle tekrar çevirir. `claude_api_key` varsa Claude ile çevirir (elle düzenlemeler sıfırlanır).
- **❌ Reddet** → iş kapanır.
- Bot komutları: `/start` (ID'ni gösterir), `/durum`, `/iptal`.
- Butonları yalnızca `owner_id` kullanabilir. Başkası basarsa "Yetkiniz yok" görür, durum değişmez, log'a yazılır.

## Çeviri

Sırasıyla: süslü Unicode → normal harf, `|` ile parçalara bölme, **kurallar** (regex, sayılı kalıplar), **sözlük**
(en uzun ifade önce, tam kelime, büyük/küçük harf duyarsız). Sözlükte olmayan Latin kelimeler **⚠️ Sözlükte yok**
olarak gösterilir. Hepsi web panelden **Sözlük** sayfasında düzenlenir (önizleme dahil).

Örnek: `Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️`
→ `Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️`

Ad kalıbı seçenekleri: "Maks 50K" ve "Gündə 5K" parçaları ayrı ayrı açılıp kapatılabilir.

**Senin terimlerin:** Bəyəni, Rəy, Azalma olmaz, Qarantili, Sürətli.
**Tahminler (kontrol et):** İzləyici, Baxış, Yadda Saxla, Paylaşım, Təsadüfi Rəy, Özəl Rəy ve sözlükteki diğer ifadeler
(Abunəçi, Üzv, Hekayə, Ömürlük Qarantili, Qarantisiz, Dərhal Başlayır…).

## Duyuru biçimi

Tanınan servis satırları: `🆔 13125 Ad…`, `ID: 13125 | Ad`, `13125 - Ad`, `Ad - ID: 13125`, ya da tek başına ID
satırının altında ad. Fiyat aynı satırda ya da altındaki satırlarda (`$1.20`, `0.35$`, `Price: …`). Kategori olarak
ID satırlarından önceki kısa başlık satırı alınır. Gerçek kanallarda farklı biçim çıkarsa `src/Parser.php` güncellenir.

**Hepsi tek yerde:** Ayarlar → **Özellikler**. Yeni servis izlemeyi sağlayıcı bazında aç/kapat, "Şimdi kontrol et", kontrol aralığı, çeviri öğrenme analizi ve görünüm kısayolları orada.

## Kaynaklar (Ayarlar → Kaynaklar)

Kendi panelinin (ör. `https://panelbaku.com/api/v2`) ve sağlayıcıların API adresi + anahtarı. Eskiden Çeviri bankası sayfasının içindeydi; artık menüde **Ayarlar → Kaynaklar** (komut paletinde "kaynaklar"). Kendi panelim: banka eşleştirmesi, import sonrası kanal paylaşımı (servis ID ve fiyatları), rakip kıyası. Sağlayıcılar: `/balans`, eklentideki bakiyeler, yeni servis izleme, rakipten öğrenme.

## Rakipler (fiyat kıyası) ve haftalık özet

Menüde **Analiz** bölümü altında: **Rakip kıyası**, **Rakip listesi** ve **Rakipten öğren** sekmeleri.

- **Rakip ekle:** rakip panelin API adresi + anahtarı (standart `action=services`). Kur çarpanı: rakip fiyatı × bu sayı = senin para birimin (aynı para birimiyse 1).
- **Eşleştirme:** her servisin için her rakipte en benzer servis bulunur (platform, ad benzerliği, min/max, sayılar). Rakibin adı kurallarla Azericeye çevrilip senin adınla ve bankadaki İngilizce karşılığınla karşılaştırılır. Emin olunamayanlar **Kontrol bekleyen** olur: Doğru/Yanlış de, yanlış dediğin bir daha önerilmez.
- **Kıyas:** senin fiyatın ve her rakibin fiyatı yan yana, fark yüzdesiyle. Süzgeçler: rakipten pahalıyım / ucuzum / kontrol bekleyen / eşleşmeyen.
- **Otomatik:** cron her `rival_minutes` dakikada bir (varsayılan 360) rakip listesini çeker, yeniden eşleştirir. Bir rakip senden `rival_alert_pct`% (varsayılan 10) ucuzsa ya da fiyatı o kadar değişirse bota tek mesajla haber gelir (Uyarılar sayfasından kapatılır).
- **Haftalık özet:** pazartesi 09:00'dan sonraki ilk cron'da bota geçen haftanın özeti gider (gelen/onaylanan/reddedilen iş, bankadan oran, API'den yakalanan yeni servis, bekleyenler, öğrenme doğruluğu, rakip kıyası). Uyarılar sayfasından kapatılır.
- **Denenmedi:** gerçek rakip API'siyle. Test sahte listelerle yapıldı. Eşleştirme tahmindir; kontrol bekleyenlere göz at.

### Rakipten öğren (Analiz → Rakipten öğren)

Rakip panelin adları zaten Azerice; İngilizce karşılık şöyle bulunur: rakibin her servisi, eklediğin **sağlayıcıların** servisleriyle eşleştirilir. Çeviride değişmeyen izler kullanılır: aynı min/max (yoksa aynı max, daha düşük puanla), addaki sayılar, platform, refill/cancel, emoji ve fiyat oranı (rakip fiyatı ≈ a × sağlayıcı fiyatı + b; rakip başına ayrı hesaplanır). Sağlayıcının adı mevcut kurallarla Azericeye çevrilip rakibin adıyla da karşılaştırılır.

- Yalnızca **emin olunan** eşleşmeler kullanılır (skor ≥ %70 ve ikinci adaydan açık ara önde; iki sağlayıcı aynı adı satıyorsa belirsizlik sayılmaz).
- Eşleşen çiftlerden tekrar eden ifadeler çıkarılır (Öğrenme sayfasıyla aynı motor): **sözlük terimi** ("non drop" → "Düşmə yoxdur") ve **sayılı kalıp** ("#0 days refill" → "#0 gün bərpa"), kanıtıyla (kaç eşleşmede, yüzde kaç).
- Ad biçimi (ayraç, ön/son ek, sıra) ve silinen parçalar **önerilmez**: bunlar rakibin üslubu. Tam ad kopyalanmaz.
- Sözlüğünde karşılığı olan ifadeye öneri yapılmaz. Bankadaki çevirilerin her zaman kurallardan önce gelir.
- **Uygula** sözlüğe işler ve açık işlerin çevirisini yeniler; **Gerekmez** dediğin öneri bir daha gösterilmez (yeniden analizde de).
- Rakip, senin sağlayıcılarından almıyorsa eşleşme çıkmaz; sağlayıcı ekledikçe artar. Gereken: en az bir rakip (Rakip listesi) ve senkronize edilmiş en az bir sağlayıcı (Ayarlar → Kaynaklar).
- **Denenmedi:** gerçek rakip/sağlayıcı listeleriyle. Test sahte listelerle yapıldı; önerilerin örneklerine ve "Eşleşme örnekleri"ne göz at.

## Otomatik yayın (tgwatch 1.14.0, Admin API ile ad ve açıklama yazma)

Yeni servis panele import edilince Azerice ad ve açıklaması kendiliğinden yazılır; müşteri İngilizce ya da yanlış çevrilmiş servis görmez.

**Akış**
1. Sağlayıcı yeni servis ekler (kanalda duyursa da duyurmasa da: Sağlayıcı API izleme). tgwatch adı çevirir, **açıklamayı hazırlar**, kontrol eder; bota iş mesajı gelir (servis başına "📄 Açıklama hazır · 🤖 5/5" ya da ⚠️ sorun, **📄 Açıklamalar** düğmesi). ✅ Onayla.
2. Panelde servisleri **normal import edersin** (İngilizce adla; telefondan da olur, eklenti gerekmez).
3. Cron paneldeki servis listesini tarar (Ayarlar → Yayın → "Panel kaç dakikada bir taransın", varsayılan 3 dk), yeni servisi sağlayıcı + sağlayıcı servis ID'si ile hazırlığa bağlar ve onaylı ad + açıklamayı **Admin API ile yazar, geri okuyup doğrular**. Bota "✅ N servis panele yazıldı" + **↶ Geri al**.
4. Önceden onaylanmamış ya da duyurusu kaçan servis: **onaya kadar kapatılır**, hazırlanır, bota **toplu onay kartı** gelir: "✅ 41 temiz · ⚠️ 4 şüpheli" → **Hepsini yaz ve aç / Şüphelileri göster / Açıklamalar / Ad düzelt / Kapalı bırak**. Onaylayınca yazılır, doğrulanır, servis açılır. İş henüz onaylanmamışsa import edilen servis kapalı bekler; işi onaylayınca yazılıp açılır.

**Kontrol** (`src/ServiceCheck.php`): kurallar — anlam tersine dönmesi ("No/Non/Not Refill, Refill: No, Refill ❌" → "Qarantili"), servisin gerçek ayarıyla çelişki (adda qarantiya ama refill kapalı; gün sayısı ayardan farklı), uydurma sayı, Türkçe ya da çevrilmeden kalan kelime, açıklamada Min/Maks yok ya da adla çelişki. AI hakemi — DeepSeek aslı ile çeviriyi 1–5 puanlar (anahtar: Açıklama çevirisi ayarları). Sorun ya da 4'ün altında puan = şüpheli.

**Güvenlik**: her yazmadan önce paneldeki eski ad/açıklama saklanır (↶ Geri al); **Deneme** modu panele dokunmaz, ne yapılacağını bota yazar; ayardan tamamen kapatılır; 3 saat bekleyen onay için hatırlatma; gün sonu (23:00) özeti. Onaylar ve düzeltmeler çeviri bankasına öğrenilir. Yazılan açıklama Açıklamalar bölümünde "doğrulandı" olur, eklenti aynı servise ikinci kez öneri göstermez.

**Ayarlar → Yayın**: Otomatik yayın (Kapalı / Deneme / Açık), onaysızları kapat, onay ("hep sor" ya da "temiz olanları onaysız yaz"), açıklamayı da yaz, AI kontrolü, yazılacak dil (boş = panelin varsayılan dili), tarama aralığı. Web panel: **İşler → Otomatik yayın** (liste, düzelt, yaz, kapalı bırak, geri al, şimdi tara).

**Açıklamayı Telegram'dan düzeltme (1.15.0)**: onay kartında **📄 Açıklamalar** → servisin altındaki **✏️ ID** düğmesi (şüpheli listesinde **✏️ Açıklama**). Mevcut metin kopyalanabilir gelir; düzeltip tamamını tek mesaj gönder, yeniden kontrol edilir. Import öncesi iş mesajındaki **📄 Açıklamalar** listesinde de aynı düğme var; düzeltilen metin iş onaylanınca panele yazılır. Vazgeçmek için /iptal.

**Akış düzeltmeleri (1.16.0)**:
- Onaydan sonra bot mesajı ne yapacağını söyler (otomatik yayın açık / deneme / kapalı).
- Botta onaylanan ad, iş otomatik yayın açılmadan önce oluştuysa da kullanılır: import edilince sorulmadan yazılır.
- Otomatik yayın açılınca ilk tarama, adı İngilizce kalmış ama bankada onaylı karşılığı olan servisleri bulup sorar (satıştaki servis kapatılmaz). Web panelde "Adı çevrilmemiş servisleri bul" düğmesi.
- Eklentide "Çevir"e basılarak import edilen (ad zaten Azerice) servis yeniden çevrilmez; yalnız açıklaması yazılır.
- Panel sağlayıcıyı takma adla verirse eşleştirme servis ID + adla yapılır; sayfada uyarı çıkar.
- Cron'da otomatik yayın açıklama motorundan önce çalışır: eklentide aynı servise ikinci açıklama önerisi çıkmaz.

**Tarama (1.15.0)**: Perfect Panel servis numaraları sırayla artar; her 3 dakikada yalnızca bilinen en büyük numaradan sonraki aralık sorulur (1 istek). Bütün liste saatte bir okunur (8000 servis = 8 istek), arada kalan numaralar böyle yakalanır.

**Panel API anahtarında gereken izinler**: Get service list, **View provider service data** (sağlayıcı servis ID'si; eşleştirme bununla), **Edit names and descriptions**, **Change service status**. Kategori açma/kapatma API'de yok: yeni kategoriyi panelde açarsın.

## Hız (1.15.0)

- **Sakin kanallar seyrek okunur** (Ayarlar → Kanal okuma): kanallar arasında Telegram için 0,7 sn beklenir; çok kanalda dakikalık cron'un çoğu buna gidiyordu. 3 saattir yeni gönderi gelmeyen kanal 2 dakikada bir, 24 saattir gelmeyen 5 dakikada bir okunur; yeni gönderi gelen kanal yine her dakika. Hatalı kanal her turda denenir.
- **Otomatik yayın taraması** 3 dakikada 1 istek (önceden 8000 serviste 8–9 istek, ~2 sn); tam liste saatte bir. Aynı cron turunda açıklama motoru aynı listeyi yeniden çekmez.
- Ölçüm (40.000 kayıtlı banka, 48.000 sağlayıcı servisi, 3.000 iş, 150.000 log): web sayfaları 30–110 ms, eklentinin 30 adlık çevirisi ~3 ms, veritabanı açılışı ~0,4 ms.

## Sağlayıcı API izleme (yeni servis kanalda duyurulmasa da haber gelir)

Ayarlar → Kaynaklar'da bir sağlayıcının yanındaki **Kapalı: aç** düğmesi izlemeyi açar. Cron her çalıştığında (en sık Ayarlar → Okuma → "Sağlayıcı API kontrolü" dakikasında bir) sağlayıcının servis listesi çekilir ve daha önce görülmemiş servisler için normal iş açılır: çeviri + fiyat önerisi, bota ✅ Onayla / ✏️ Düzenle butonlu mesaj ("Yeni servisler (API)").

- Açtığın anda mevcut servisler **sessizce** kaydedilir. Yalnızca sonradan eklenenler bildirilir.
- Aynı servis kanalda da duyurulursa tekrar iş açılmaz (aynı sağlayıcı için tekrar sayma kuralı geçerli).
- Bir kontrolde en çok 60 yeni servis bildirilir, fazlası sıradaki kontrole kalır. Bir mesaja en çok 20 servis girer.
- API okunamazsa hata Kaynaklar'da ve Kayıtlar'da görünür.
- **Denenmedi:** gerçek sağlayıcı API'siyle. Test sahte cevapla yapıldı. Standart `action=services` biçimi kullanılır.

## Canlı kur (opsiyonel)

Ayarlar → Kanal okuma → **Kurlar** kartı. Açarsan RUB/TRY/AZN/EUR kurları günde bir kez açık bir servisten (open.er-api.com, anahtar gerekmez) otomatik çekilir. Kapalıysa ya da çekilen kur 48 saatten eskiyse, yine Kanal okuma sekmesindeki **manuel kurlar** kullanılır — yani otomatik her zaman bir yedeğe düşer, fiyat çevirisi sessizce durmaz. "Şimdi çek" ile cron'u beklemeden denenir. **Denenmedi:** bu ortamdan dış servise erişilemedi (bağlantı denemesi 403 ile reddedildi); gerçek sunucunda deneyip sonucu görmen gerekir.

## Chrome eklentisi: Perfect Panel import çevirisi

> **Eklentiyi online güncellemek için** sunucuda tgwatch klasörünün içindeki `chrome-extension/` klasörü de yeni olmalı: tgwatch zip'ini yüklerken bu klasörü de üzerine yaz. Güncelleme sayfası sunucudaki sürümü ve eksik olanı yazar.

Panelde **Services → Import services** ile servisleri sen seçersin. İnceleme ekranında sol altta **tgwatch → Hepsini çevir** çıkar. Basınca:
1. Seçtiğin satırların adları tek istekte tgwatch'a gider (`public/api.php`); botla aynı motor (banka → kurallar → ad kalıbı) çevirir.
2. Her satırda Edit → Name kutusuna Azerice ad → Save. Satır rengi: yeşil **bankadan**, sarı **kontrol et** (kurallarla/bilinmeyen kelime), kırmızı **çevrilmedi** (kutuya dokunulmaz).
3. Gözden geçirip **Import services**'e sen basarsın. O anda son adlar (elle düzelttiklerin "elle", olduğu gibi bıraktıkların "onaylanan" olarak) bankaya öğrenilir; bir dahaki sefere yeşil gelir.

**Kurallar:** eklenti botla aynı motoru kullanır: çeviri bankası, kurallar, sözlük, silinecek ifadeler, ad kalıbı ve Çeviri ayarlarında seçiliyse Claude (Karma / Tüm adlar; aynı istem, aynı denetim, aynı aylık sınır; Claude hata verirse banka + kurallar). Kategori adlarına botta olduğu gibi kategori bankası + kurallar + silinecek ifadeler uygulanır (ad kalıbı uygulanmaz).

**Gölge orijinal ad:** çevrilen her adın üstünde küçük gri yazıyla orijinal ad durur (tıkla: kopyalanır). **Sadece sorunlular** yeşil satırları gizler (import'u etkilemez). **Geri al** / satırdaki **↺**: orijinal ada döner. Zaten çevrilmiş ve adında **ə** olan satırlar atlanır. Kısayol: Alt+Shift+T.

**Import penceresinde** panelin **Import services** düğmesinin yanında **tgwatch ile çevir** düğmesi de var (eklenti simgesini açmaya gerek yok).

**Import bildirimi ve kanal paylaşımı:** otomatik kategori akışı bitince (çevir → Save → en üste) eklenti tgwatch'a haber verir (API `imported`):
- **Bota özet:** kategori (orijinal adıyla), en üste taşındı mı, kaç servis import edildi, kaçı hazır / kontrol et / çevrilmedi. Yeni kategori yoksa "servisler mevcut kategoriye eklendi", bir adım takıldıysa nedeni.
- **Kanal mesajı (PanelBaku paylaşım panelinin şablonu):** `{ikon} {kategori}` → her servis `🆔 ID - Ad -- fiyat` (2 ondalık, aralarında boş satır) → `50 azn və yuxarı Balans artırmalarda + %5 Bonus 🎁` → `🔗 https://panelbaku.com`, bütün mesaj kalın; simge platforma göre (📸 Instagram, 🎵 TikTok, ▶️ YouTube, ✈️ Telegram…, yoksa ⭐). Yeni kategorinin servisleri **kendi panelinin API'sinden** çekilir (Ayarlar → Kaynaklar → kendi panelim: ID, ad, 1000 adet fiyatı, min/max) ve şablonla hazırlanır. Uzun listeler 4096 karakter sınırına göre birden çok mesaja bölünür. Kendi panelin okunamazsa kanal mesajı hazırlanmaz (ID/fiyatsız liste paylaşılmaz), özette nedeni yazar.
- **Ayarlar → Telegram botu:** *Import bildirimi* (açık/kapalı), *Kanalda paylaşım* (bildirimde **📢 Kanalda paylaş / Paylaşma** düğmesi · otomatik · kapalı), *Paylaşım kanalı* (`@kanal`, `t.me/kanal` ya da `-100…`; bot kanalda yönetici olmalı), *Sipariş adresi* ({panel}), *Para birimi* ({valyuta}), *Kanal şablonu* ({ikon} {kategori} {servisler} {say} {tarix} {panel} {valyuta}), *Servis satırı* ({id} {ad} {qiymet} {min} {max} {valyuta}) ve *Mesaj kalın*.
- Düğmelere yalnızca sahip basabilir; aynı kayıt iki kez paylaşılmaz; paylaşım hata verirse (bot yönetici değil, şablonda bozuk HTML) özette nedeni yazar ve düğme yeniden denemek için kalır.
- Mini panelde **Telegram'a bildir** anahtarı; deneme modunda bildirim gitmez.

**Telegram'dan kanal mesajını düzenle:** kanal mesajı hazırlanabildiyse bildirimde her zaman **📢 Kanalda paylaş · ✏️ Düzenle · Paylaşma** gelir (paylaşım kanalı ayarlı değilse önizlemenin altında yazar, Paylaş'a basınca nedenini uyarı olarak söyler). **Düzenle:** metin kod bloğu içinde gelir; Telegram'da kutuya dokununca ya da sağ üstteki Kopyala ile panoya kopyalanır. Değiştirip geri gönderince talimat, kopyalanan metin, senin mesajın ve eski önizleme sohbetten silinir; "✏️ düzenlendi" işaretli yeni önizleme düğmelerle gelir. **Paylaş** düzenlenmiş hâli kanala gönderir (yardımcı mesajlar silinir, bildirim "Kanalda paylaşıldı" olur). **Paylaşma** bildirimi ekrandan siler. /iptal ile vazgeçilir; paylaşılmış mesaj düzenlenmez.

**Mini panel sekmeleri:** **Panel** (bu sekme, Çevir / Son kategoriyi çevir, sayaçlar) · **Bakiye** (sağlayıcı bakiyeleri, sekme açılınca yüklenir) · **Ayarlar** (açma/kapama anahtarları, bağlantı ayarları) · **Güncelleme** (sürümler, yeni sürüm varsa sekmede kırmızı nokta). Son açılan sekme hatırlanır.

**Eklenti güncelleme (eklentinin içinden):** Chrome, eklentinin kendi dosyalarını değiştirmesine izin vermez; ama sen eklenti klasörünü seçip yazma izni verirsen (Chrome'un dosya erişimi) yeni dosyalar oraya yazılabilir. Mini panel → **Güncelleme → Güncelle** → güncelleme sayfası: (1) **Klasörü seç**: Chrome'a "Paketlenmemiş öğe yükle" ile verdiğin klasör; bir kez seçilir, hatırlanır (sonraki güncellemelerde yalnızca izin onayı). Klasörde tgwatch'ın manifest.json'u yoksa reddedilir. (2) **tgwatch'tan al ve kur** (sunucudaki `chrome-extension`, API `ext_files`) ya da **Zip dosyası seç** (`tgwatch-eklenti.zip` ya da `tgwatch-guncelleme.zip`; içindeki eklenti klasörü bulunur, başka dosyalara dokunulmaz). Yalnızca eklenti dosya türleri (js, css, html, json, png, svg) yazılır; manifest, content, background ve popup olmayan paket kurulmaz; eski sürüme dönüşte onay sorulur. (3) Dosyalar yazılınca eklenti kendini yeniden yükler. Sunucuda yeni sürüm olunca simgede **YENİ** rozeti çıkar (açılışta, 6 saatte bir, mini panel açılınca kontrol). Chrome 103+.

**Bilinmeyen kelimeyi satırda düzelt:** sarı (kontrol et) ve kırmızı (çevrilmedi) satırlarda tgwatch'ın tanımadığı kelimeler kesik çizgili çip olarak çıkar (`✎ Low`). Çipe tıkla → küçük kutu: **Kaynak** (gerekirse ifadeyi uzat: "Low" → "Low Quality") ve **Azerice**. **Öğret ve düzelt**: terim tgwatch sözlüğüne girer (aynı kelimenin eski karşılığı değişir, tahmin işareti kalkar), o satır ve aynı bilinmeyen kelimeyi taşıyan diğer satırlar yeniden çevrilip kaydedilir. **Aynen kalsın**: marka/kod (SR, S106 gibi) "çevrilmeyen kelimeler" listesine girer, bir daha bilinmeyen sayılmaz. Kutu import penceresinin içinde açılır (panel penceresi dışarıdaki tıklama ve yazmayı engeller). Başarılı olunca kutuda ve çubukta "✓ tgwatch sözlüğüne eklendi" yazar; terim tgwatch → Çeviri → **Sözlük**'te görünür (çeviri bankası değil: banka tam adları Import'ta öğrenir). Deneme modunda Save'e basılmaz. Eklenti API'sinde `teach` işlemi.

**Banka sekmesi (eklenti 1.19.0, sunucu 1.3.2):** mini panelde ayrı bir **Banka** sekmesi var. *Kelimenin çevirisini değiştir* kutusu buraya taşındı ve üç düğmesi var: **Değiştir** (karşılık yaz), **Aynen kalsın** (çevrilmesin), **Hiç yazılmasın** (kelime adlardan silinir: sözlüğün "sil" listesine tam kelime kuralı girer, çeviriden önce atılır; bankadaki adlardan da çıkarılır, boş kalan `[ ]` ve çift `|` toplanır). Her değişiklik bankadaki **adları ve açıklamaları** birlikte düzeltir (açıklamalarda satır yapısı korunur) ve **↶ Geri al** ile geri alınır: sözlük ve değişen/silinen banka kayıtları eski hâline döner (son 15 değişiklik saklanır; `word_undo`, `peek` ile yalnız ne olduğunu söyler). Import ekranındaki kelime kutusunda da **Hiç yazılmasın** ve **↶ Geri al** var; geri alınca o kelimenin geçtiği satırlar yeniden çevrilir. **Bankada ara:** kelime ya da ad yaz (EN/AZ, en az 2 harf) → sözlük eşleşmeleri ("Değiştir" kelime kutusuna taşır) ve banka kayıtları (en çok 30; **Düzelt** Azericesini değiştirir ve "elle" önceliğine alır, **Sil** iki tıkla siler). İşlemler: `bank_search`, `bank_save`, `bank_del`. "Logoları şimdi öğren" artık Uploaded sekmesini de kendiliğinden tarar: ilk kategorinin Edit penceresini açar, logo/"Add icon" → Uploaded'daki resimleri (kaydırarak) kaydeder ve pencereyi **kaydetmeden** kapatır.

**Bilinen kelimenin çevirisini değiştir (eklenti 1.17.0, sunucu 1.3.1):** yanlış ya da çevrilmeden öğretilmiş bir kelimeyi (ör. "Almost" → "Almost Azalma olmaz") iki yerden değiştirirsin. (1) Import ekranında çevrilen adın üstündeki gri **orijinal** satırında kelimeye tıkla: kutu şimdiki durumu gösterir ("Şimdi: çevrilmiyor (aynen kalsın) · bankada 12 adda geçiyor"), yeni karşılığı yaz → **Değiştir ve düzelt**; orijinal adında o kelime geçen satırlar yeniden çevrilip kaydedilir (elle düzelttiğin satırlar hariç). Kelimelerin arasındaki boşluğa tıklamak eskisi gibi adı kopyalar. (2) Mini panel → Panel → **Kelimenin çevirisini değiştir**: import açık olmadan da çalışır. Her ikisi de `teach` işlemini kullanır; sunucu artık sözlükle birlikte **bankadaki eski kayıtları da düzeltir**: kaynağında o kelime geçen ve Azericesinde eski karşılık (sözlükteki eski değer ya da kelimenin çevrilmemiş hâli) tam kelime olarak geçen adlarda eski karşılık yenisiyle değişir, parça bankası baştan kurulur. Banka sözlükten önce geldiği için bu yapılmasa eski çeviri gelmeye devam ederdi. Eski karşılığın geçmediği kayıtlara (ör. elle başka türlü yazdıkların) dokunulmaz. Şimdiki durumu `word_info` işlemi verir. Sunucu eskiyse eklenti "tgwatch sunucusu eski: bankadaki eski kayıtlar düzeltilmedi" der.

**Sağlayıcı bakiyeleri (mini panel):** eklenti simgesine basınca tgwatch'a eklediğin sağlayıcıların bakiyesi listelenir (bot `/balans` ile aynı kaynak). 10 dakikadan eskiyse kendiliğinden yenilenir, **Yenile** ile hemen. Sıfır bakiye kırmızı, hata veren sağlayıcı ⚠ ile kendi satırında; para birimine göre toplam. Eklenti API'sinde `balance` işlemi.

**Kategori (otomatik):** import penceresinde **Import services**'e basınca eklenti o anki kategori listesini not eder. Import bitip Services listesi gelince kendiliğinden: liste kategori adlarına daraltılır, sonuna kadar kaydırılır, devre dışı (gri) olanlar atlanır, **import'tan önce listede olmayan** en sondaki aktif kategori seçilir → **Actions → Edit category** → **Category name** çevrilir (kategori bankası + kurallar; orijinal ad kutunun altında gölge) → **Save** → kategori tutamacından (`service-table__handle`) tutulup **listenin en üstüne** sürüklenir. Servisler mevcut bir kategoriye eklendiyse hiçbir kategoriye dokunulmaz. Önceki liste tam okunabildiyse birden çok yeni kategori (en çok 5) sıraları korunarak üste taşınır; okunamadıysa yalnızca en sondaki, kalanlar için durum çubuğu uyarır. Elle: sol alttaki **Son kategorinin adını çevir** aynı işi yapar (Azerice adlı son kategoriye dokunmaz); Edit category penceresi açıkken o kategori için çevir → Save → en üste. Logoyu sonra sen seçersin. Mini panelde **Import sonrası kategori** ve **Yeni kategori en üstte** anahtarları; deneme modunda yalnızca ad yazılır, Save'e basılmaz. Sürükleme **tek hamlede** yapılır: kategori tutamacından tutulur, basılı tutulurken liste en üste kaydırılır (imleç listenin üst kenarında, kütüphanenin kendi kaydırması da çalışır), ilk kategorinin üstüne aşağıdan yaklaşılıp bırakılır; kategori sayısı arttıkça yavaşlamaz (200 kategoride birkaç saniye). Tam en üste oturmazsa kalan birkaç sıra adım adım tamamlanır. Panel bıraktıktan sonra listeyi yeniden çizerse (servisler açılır, başa döner) kategori bekleyip yeniden daraltılarak, en üstte ve gerekirse sonda yeniden aranır. Fare/pointer, HTML5 sürükle-bırak ve klavye yolları denenir; ilk işe yarayan hatırlanır, hiçbiri olmazsa çubuk "elle taşı" der. Tutamaç yalnızca fare üstündeyken görünüyorsa sürükleme süresince görünür yapılır. Kategori adındaki "NEW" rozeti (başta ya da sonda) addan sayılmaz. Kapalı kategori tespiti yazı/arka plan kontrastına göre: adı en canlı kategoriye göre belirgin soluk olanlar kapalı sayılır (açık temada gri yazı, Perfect Panel'in koyu temasında soluk mavi-gri yazı; rozet ve tema rengi yanıltmaz). Listedeki çubuk küçük bir haptır; **–** ile yalnızca logoya küçülür (logoya tıklayınca açılır, tercih hatırlanır), sorun çıkınca kendiliğinden açılır.

**Teşhis:** kategori bulunamaz ya da sürükleme çalışmazsa çubukta **Teşhisi kopyala** çıkar (her zaman: Alt+Shift+D). Panoya son kategorilerin adı, rengi, sınıfı, tutamacın durumu, sayfadaki sürükleme kütüphanesi ipuçları, denenen sürükleme yolları ve son kategori satırının HTML'i kopyalanır (şifre/anahtar yok); sohbete yapıştırırsan gerçek panele göre düzeltilir.

**Mini panel:** eklenti simgesine tıklayınca bulunduğun ekrana göre (import / kategori / liste) düğme, deneme modu, istatistik.

**Kurulum:** Ayarlar → Özellikler → Eklenti anahtarı için "Yeni rastgele anahtar üret" → Kaydet. Aynı sayfadaki **Chrome eklentisi** kartından eklentiyi indir. `chrome://extensions` → Geliştirici modu → Paketlenmemiş öğe yükle. Eklenti simgesi → panel adresi, API adresi, anahtar → Kaydet ve dene → panel sekmesini yenile.

Türkçe kaynak adlar (Takipçi, Beğeni, Telafili, Günde…) için sözlüğe Türkçe terimler eklendi (tahmin; Sözlük'ten düzeltilir).

**Denenmedi:** gerçek Perfect Panel ekranında. Satırlar panel HTML'ine değil düğme/etiket yazılarına (Edit, Save, Name, Import services) göre bulunur; panel dili İngilizce değilse çalışmaz. Fotoğraflardaki ekranın taklidinde ve gerçek tgwatch API'siyle uçtan uca denendi.

## Panelden kesin eşleşme (Admin API v2 servis işlemleri)

Perfect Panel, Admin API v2'ye (Kasım 2026) üç servis işlemi ekledi: **Get service list**, **Change service status**, **Get service names and descriptions**. tgwatch ilk ve üçüncüsünü kullanır (Çeviri → Çeviri bankası → **Panelden kesin eşleşme**):

- **Ad:** panel her servisin sağlayıcısını (ad/alan adı) ve **sağlayıcıdaki servis ID'sini** veriyor. tgwatch bunu Ayarlar → Kaynaklar'daki sağlayıcıyla (alan adı ya da adla) ve onun senkronize servis listesiyle birleştirir: sağlayıcının adı ↔ senin Azerice adın bankaya **tahminsiz** girer (kaynak "Panel (kesin)", önceliği "onaylanan iş" ile aynı). Ad sağlayıcıyla aynıysa (çevrilmemiş) girmez.
- **Kategori:** sağlayıcı kategorisi ↔ senin kategorin (en çok oy alan).
- **Açıklama:** sağlayıcı servis listesinde açıklama veriyorsa (desc) ↔ panelindeki Azerice açıklama; panelinde aynı servisin başka dil sürümü varsa (en/tr/ru) ↔ Azerice sürüm (ad da). Açıklama bankası (kind=desc) bunlardan öğrenir.
- **Eşleştirme** (Otomatik eşleştirme) panelden kesin bilinen servisleri artık tahmin etmez, kesin kayıtları silmez.
- **Anlık görüntü:** son servis listesi (kategori, sağlayıcı, satış ve sağlayıcı fiyatı, durum) `panel_services` tablosunda saklanır; sonraki işler (kâr, toplu kapatma, kanal paylaşımı) bunu kullanacak.
- **Diller:** panelde kapalı bir dil istenirse panel isteğin tamamını reddeder ("Language is not active in the panel"); tgwatch önce az/en/tr/ru'yu tek tek dener, yalnızca açık olanları ister. Panelde tek dil (az) açıksa açıklamalar yalnızca sağlayıcının kendi açıklamasından öğrenilir (sağlayıcılar Kaynaklar'da yeniden senkronize edilince açıklamaları da saklanır).
- Kesin eşleşmeden sonra tahmine dayalı eşleştirme kendiliğinden yenilenir: kesin bilinenler "kontrol bekleyen"den düşer.
- **Test et:** iki okuma işlemini dener; izin yoksa, sağlayıcı bilgisi gizliyse, sağlayıcı tgwatch'ta yoksa ya da panelde Azerice içerik yoksa söyler.

Panelde yapılacaklar: Admin API v2 anahtarının ayarlarında **Get service list** ve **Get service names and descriptions** izinleri; "Get service list" için sağlayıcı bilgisini **gizleme**. tgwatch'ta: Ayarlar → Yayın ve panel API → adres (`https://panelbaku.com/adminapi/v2`) + anahtar; sağlayıcılar Ayarlar → Kaynaklar'da ekli ve senkronize. Panelin sınırı saniyede 5 istek; tgwatch istekleri arasında bekler.

**Denenmedi:** gerçek panelle (bu ortamdan erişilemedi). Alan adları Perfect Panel'in OpenAPI belgesinden; testler sahte cevaplarla.

## Açıklamalar (Çeviri → Açıklamalar)

Paneldeki Azerice açıklamaları Admin API'den (Get service list + Get service names and descriptions) okur ve **panelde hiçbir şeyi değiştirmez**. Panelde yalnızca Azerice açıksa İngilizce→Azerice çift öğrenilemez; bu bölüm senin üslubunu ve kurallarını öğrenir:

- **Kurallar (addaki bilgi → açıklama satırı):** servis adındaki bilgi (garanti günü, ömürlük/garantisiz, maks, günlük ve saatlik hız, başlama süresi, anında, Non Drop/azalma olmaz, iptal) açıklamada hangi satır kalıbıyla yazılmış: ör. adında "30 Gün Qarantili" olan servislerin açıklamasındaki `♻️ Qarantiya: {v} gün`. Değer ad ile açıklamada aynıysa sayılır (çelişenler öğrenmeye katılmaz). Sayılar 10K = 10.000 = 10 000 olarak karşılaştırılır.
- **Şablonlar:** platform × tür grubu (ör. Instagram takipçi) başına açıklamaların en az %35'inde geçen satırlar, ortalama sıralarıyla, ve bu yapıya en çok uyan gerçek açıklama.
- **Sık ifadeler:** birçok açıklamada aynen geçen satırlar.
- **Tutarsızlıklar:** *çelişen* (ad 30 gün garanti, açıklama 60 gün; ad maks 500K, açıklama 1M; ad garantisiz, açıklamada garanti süresi; ad ömürlük, açıklamada gün; ad Instagram, açıklama başka platform) ve *eksik* (adında garanti var, açıklamada yazmıyor). Maks ve hız sayısı anahtar kelimenin hemen yanından okunur ("Min: 10 / Maks: 500K" yanlış alarm vermez).
- **Kategoriler:** kategori başına servis, açıklamasız, çelişen ve eksik sayısı (en çok açıklamasızı olandan başlar, aranabilir). Açıklamasızı olan kategoride **Açıklama üret** düğmesi var.

Öğrenilen kurallar ve şablonlar `desc_rules` olarak, açıklamalar `panel_desc` tablosunda saklanır. Gerekenler: panel API bağlı, anahtarda iki okuma izni. **Denenmedi:** gerçek panelle (testler sahte verilerle).

### İmportta açıklama (ad çevrilirken aynı anda)

Import ekranında **tgwatch ile çevir**: her satırda ad çevrilir, hemen ardından açıklama kutusuna Azerice açıklama yazılır; aynı Save ile kaydedilir, Import'a basmadan önce satırı açıp bakabilirsin. Sağlayıcının (yabancı dildeki) açıklaması okunur ve içindeki bilgiler kullanılır: başlama süresi (0-1 hour → 0-1 saat), hız (10K/day), garanti / no refill / lifetime, drop may happen / non drop, cancel button, link türü (profile/username → Profil linki, video, channel, group, post, live stream, story, reels…), kalite (real/HQ/mixed/bot/global/turkish), "do not change username" uyarısı. Kalan her şey tgwatch kurallarıyla (adındaki bilgiler, Min/Maks satırdaki değerlerden, Qeydlər). Geri al, açıklamayı da sağlayıcınınkine döndürür. Ayar: eklenti → Ayarlar → Açıklama → **İmportta açıklama**: Üret (varsayılan) / Çevir / Dokunma.

### Düzelt (panelde yazılı ama eksik/çelişen açıklamalar)

**Açıklamalar → Düzelt** sekmesi: panelde açıklaması olup **Min/Maks yazmayan** ya da **adıyla çelişen** servisler. "Düzeltme öner" mevcut açıklamayı temel alır (servise özel satırlar korunur), düzeni ve Min/Maks'ı (Admin API'den) yeniden kurar. Öneriler'de eski ve yeni metin görünür; onaylanınca eklenti **üzerine yazar**, ama yalnız paneldeki metin tgwatch'ın bildiği eski metinle aynıysa (bu arada elle değiştirildiyse dokunmaz, raporda yazar). Yeni import edilen servislerde bu kontrol kendiliğinden yapılır: açıklaması Min/Maks'sız yazılmışsa düzeltme önerisi düşer. Sayfanın üstünde **Yeni servislere otomatik öneri: Açık/Kapalı** anahtarı var.

İmportta Min/Max satırdaki sayı kutularından (adı/etiketi min/max) ya da yazıdan okunur; bulunamazsa tgwatch sağlayıcı listesinden (aynı servis ID'si, ad eşleşmesi) tamamlar, satırdaki açıklama boşsa sağlayıcının oradaki açıklamasını kullanır.

### Açıklama üretme → onay → eklentiyle panele yazma

**Yeni servisler (kendiliğinden):** tgwatch saatte bir (ve eklenti import bildirince hemen) Admin API'deki servis listesine bakar; bilmediği yeni servisleri kaydeder, açıklaması boş olanlara öneri üretir. Eklenti Chrome bildirimi gösterir: "N yeni servis için açıklama üretildi — **Bak**". Öneriler sayfasında (eklenti → Ana sayfa → Açıklamalar → Bak) metni okur, düzeltir, onaylarsın; onaylamadan panele hiçbir şey yazılmaz. Kapatmak için ayar `desc_auto` = 0.

**Düzen (her öneri aynı yapıda):** önce 🔸 bilgi satırları sabit sırayla — Min, Maks (Admin API, 250.000.000 biçiminde), Başlama, Sürət, Link (platform ve türe göre ya da öğrenilmiş), Keyfiyyət (addaki "Keyfiyyətli Hesablar", "Qlobal istifadəçilər"…), Qarantiya (30 gün / Ömürlük / Yoxdur), Azalma (Olmaz / Ola bilər), Ləğv, servise özel satırlar — sonra boş satır, **Qeydlər:** ve 📌 genel qeydlər (xidmət sıx olduqda başlama sürəti; eyni linkə 2-ci sifariş; gizli hesab / Telegram'da açıq kanal). Bilgi satırları addan ve API'den kurulur; paneldeki kendi qeyd cümlelerin varsa onlar kullanılır. Adda olmayan bilgi eklenmez.

Üretim kaynakları (sırayla): aynı kategorideki tipik açıklama → aynı platform+türün örneği → **aynı türün (ör. beğeni, rəy) bütün paneldeki en dolgun açıklaması** (platform adı uyarlanır). Sonra dolgunlaştırılır: türün sık satırları (ör. beğenide "🔗 Link: Paylaşım linki"), bütün açıklamaların en az %20'sinde geçen ortak uyarılar (ör. "Gizli hesablara sifariş verməyin", "eyni linkə 2-ci sifariş verməyin"), ve Min/Maks satırı yoksa Admin API'deki min/max ile. Aynı başlıklı satır ("Link: …") iki kez eklenmez. Değişiklik sonrası **Panelden yeniden oku** gerekir (yeni öğrenilenler).

1. **Açıklamasızlar** sekmesi (sayfanın ilk sekmesi): açıklaması olmayan servisi bulunan kategoriler **sitedeki sırayla**: "Panelden oku" sırasında tgwatch panelin herkese açık `/services` sayfasını okur (kategori ID'leri sırayla); sunucudan okunamazsa eklenti panelde Services sayfası açılınca tarayıcıdan okur. Hiçbiri olmazsa Admin API listesindeki sıra. Kategorinin üstündeki çubuk: **Hepsini seç**, "N seçili", **Seçilenlere açıklama üret (N)**, **Bu kategorideki hepsine üret**. Kategoriye tıkla, servisleri açılır. Her servisin yanında **Açıklama üret** (yalnızca o servis) ya da işaretleyip **Seçilenlere açıklama üret**. Üretilen metin hemen orada kutuda çıkar: düzelt → **Yalnızca kaydet** ya da **Kaydet ve onayla**; **Reddet**, **Yeniden üret**; onaylıyı düzeltmek için **Onayı geri al**. Temel: aynı kategorideki en tipik açıklama (yoksa aynı platform × tür grubundaki örnek). Satır satır uyarlanır: adındaki garanti günü, maks, hız, başlama süresi temeldeki satıra yazılır (10K / 10.000 yazımı korunur), Min/Maks Admin API'deki min/max'tan gelir. Adında olmayan bilgi (ör. garanti) **uydurulmaz**: o satır çıkarılır. Adında olup temelde olmayan bilgi öğrenilmiş satır kalıbıyla eklenir. Sonuç yine adla denetlenir; çelişki varsa öneride ⚠ ile gösterilir. "Nasıl üretildi" altında her değişiklik yazar.
2. **Öneriler** sekmesi: metni kutuda düzeltip **Onayla** ya da **Reddet**; ya da **Listedekilerin hepsini onayla**. Yeniden üretmek onaylanmış öneriyi ezmez.
3. **Vazgeçmek:** eklenti simgesi → Panel → Açıklamalar listesinde her servisin yanında **Vazgeç**, altta **Hepsinden vazgeç** (ya da tgwatch'ta **Onayı geri al**). Silinmez: öneriye döner, panele yazılmaz, istersen düzeltip yeniden onaylarsın.
4. **Chrome eklentisi** 3 dakikada bir sorar; onaylı açıklama varsa Chrome bildirimi: "N açıklama panele eklenmeyi bekliyor — Panele ekle". (Simgede sayı rozeti, popup'ta "Açıklamaları panele ekle" düğmesi, Services sayfasında sağ altta çubuk da var.)
4. **Panele ekle:** eklenti Services sayfasını açar; her servis için sağ üstteki **arama kutusuna servis ID'sini yazıp arar** (kutu yoksa listeyi sonuna kadar yükler), satırı bulur → Actions → Edit description → metni yazar → Save → sonraki servis. Arama ya da Save sayfayı yenilese de iş kaldığı yerden sürer. İş kaydı eklentide de tutulur: **sekmeyi/tarayıcıyı kapatırsan** Services sayfası açılınca "Duraklatıldı (yarıda kaldı)" + **Devam et**; **internet giderse** duraklar, internet gelince aynı sekmede kendiliğinden sürer; **Durdur** = duraklat (sonra Devam et ya da **Bitir**). tgwatch'a gönderilemeyen sonuçlar sırada tutulup sonra gönderilir. Bitince bu arada tgwatch'ta yeni onaylananlar da alınır. Bitince çubukta **Raporu göster** (servis servis: eklendi / doğrulandı / eklenmedi + sebep), Chrome bildirimi ve eklenti simgesi → Panel → **Son açıklama raporu**. Açıklaması zaten dolu olan servisin **üzerine yazmaz** (Hatalı'ya düşer). 10 serviste bir tgwatch'a rapor verir; tgwatch Admin API ile panelden okuyup metni karşılaştırır: **✓ doğrulandı** ya da "panelde açıklama hâlâ boş / farklı metin var". Yazılamayan servis 3 kez denenir, sonra **Hatalı** sekmesine düşer (tekrar onaylanabilir). **Durdur** her an çalışır.

Admin API açıklama yazamadığı (yalnızca okuyor) için yazma işi eklentide. Durumlar `desc_props` tablosunda (proposed → approved → applied → verified / failed / rejected). **Denenmedi:** gerçek Perfect Panel'in Actions menüsü ve Edit description penceresi (sahte sayfada denendi); sorun olursa çubuktaki **Teşhisi kopyala**.

## Telefondan panel yönetimi (bot komutları, Admin API)

Admin API v2'nin servis işlemleriyle (Get service list, Change service status) bottan:

- `/servis 9001` (birden çok: `/servis 9001,9002`, en çok 10 kart): servisin adı, durumu (açık/kapalı/gizli), kategorisi (ID, kapalıysa belirtilir), sağlayıcısı ve sağlayıcıdaki servis ID'si, satış fiyatı, maliyeti (sağlayıcı fiyatı, panel para biriminde), kâr yüzdesi (🔴 zarar, 🟠 %10 altı), min/max. Altında **⛔ Kapat** ya da **✅ Aç** düğmesi: basınca hemen yapılır, kart güncellenir.
- `/kapat 9001,9002 9003` ve `/ac …` (en çok 100): önce etkilenecek servisleri listeler (zaten kapalı/açık olanlar ve panelde bulunamayanlar ayrıca yazılır), **Evet** deyince yapar. Onay 15 dakika geçerlidir, bir kez kullanılır.
- `/kategori instagram` (ad parçası, büyük/küçük harf fark etmez) ya da `/kategori 15` (kategori ID'si): birden çok kategori bulunursa düğmeyle seçtirir; kart açık/kapalı servis sayısını ve ilk servisleri gösterir, **Hepsini kapat / Hepsini aç** onaylıdır. Kategorinin kendisi API ile kapatılamaz/silinemez; düğmeler içindeki servisleri kapatır/açar. Boş kategoriler API'de görünmez.
- `/zarar`: açık servislerden zararına ya da %10'un altında kârla satılanlar (en kötüden başlayarak 25 tane).

Düğmelere yalnızca sahip basabilir. Gerekenler: Ayarlar → Yayın ve panel API'de adres + anahtar; panelde anahtara **Get service list** ve **Change service status** izinleri (maliyet ve kâr için sağlayıcı bilgisi gizlenmemeli). Komutlar eski kayıtlı komut listesine bir kez eklenir; "/" menüsünde görünmesi için Ayarlar → Telegram botu → Bot komut menüsünü güncelle. Her işlem Kayıtlar'a yazılır. **Denenmedi:** gerçek panelle.

## Sipariş geçmişinden gerçek sağlayıcıyı öğrenme (tahmin değil)

Perfect Panel'in Admin API v2'sindeki **Orders** uçları (`GET /orders`) zaten yayında ve her siparişte hangi sağlayıcıdan geldiğini (`provider` alanı: sağlayıcı adı/takma adı) veriyor — henüz yayınlanmamış "servis listesinde sağlayıcı ID'si" özelliğini beklemeden, bugün kullanılabilir.

**Nasıl çalışır:**
1. Ayarlar → Yayın'da Panel API adresini (`https://panelin.com/adminapi/v2`) ve anahtarını gir (bu, servisleri çeken API'den ayrı; panelin kendi yönetim API'si, `X-Api-Key` ile).
2. Çeviri bankası → Otomatik eşleştirme'de **"Sipariş geçmişinden sağlayıcıyı öğren"** de. Kendi servislerinin ID'leriyle tek istekte siparişler çekilir (saniyede 5 istek sınırına uyularak parçalar hâlinde), her servisin en son siparişindeki sağlayıcı adı kaydedilir.
3. Eşleştirme bu bilgiyi **güçlü bir kanıt** olarak kullanır: aday sağlayıcı adı siparişteki adla örtüşüyorsa skor belirgin yükselir (neredeyse kesinleşir), örtüşmüyorsa düşer. Min/maks aynı olduğu için daha önce "kontrol bekleyen" kalan belirsiz eşleşmeler böylece kesinleşebilir.

**Sınırlar:** Yalnızca en az bir siparişi olan servisler için çalışır (API varsayılanı son 90 gün; geniş bir tarih aralığı istenir ama panelin gerçekte ne kadar geriye izin verdiği bilinmiyor). Sağlayıcının yalnızca adı/takma adı gelir, sağlayıcı servis ID'si gelmez — o, Perfect Panel'in henüz yayınlamadığı ayrı özellik. **Denenmedi:** gerçek bir panelden hiç istek yapılamadı; cevabın sarmalayıcı anahtarı (`data`/`orders`/…) tahminle esnek bırakıldı, gerçek cevapla doğrulanması gerekir.

## Eski servis referansları otomatik temizlenir

Kendi panelinden, bir sağlayıcıdan ya da rakipten bir servisi kaldırırsan (sync sırasında listeden düşünce), ona değinen kayıtlar günlük temizlikte otomatik silinir: çeviri bankasındaki servis bağlantısı (çevirinin kendisi kalır), rakip kıyası eşleşmesi ve bildirim durumu, kaynağı silinmiş "görülen servis" kaydı. Ayarlar → Veri ve bakım → "Şimdi temizle" ile elle de çalıştırılır.

## Öğrenme laboratuvarı (Çeviri → Öğrenme)

Bankadaki ad çiftlerinden (sağlayıcı adı ↔ senin adın) çeviri mantığını çıkarır. Her çiftte parçalar (`|`) hizalanır; neyi çevirdiğin, neyi sildiğin, neyi eklediğin sayılır. Tutarlı kararlar (en az 5 çift, %80+; sözlük terimleri için en az 3 çift, %70+) **öneri** olur:

- parça türü silinsin/kalsın (Maks, Min, hız, garanti…), emoji, parça sırası
- ayraç, ön ek, son ek (adlarından bulunur; ayarda olup adlarında olmayan son ek boşaltılır)
- hep silinen ifadeler (Silinecek ifadeler listesine)
- sözlük terimleri ve sayılı kalıplar (`30 Days Refill → 30 gün zəmanət` gibi)

Öneriyi **Uygula** ya da **Gerekmez** dersin. Onaylamadan hiçbir şey değişmez. Öğrenmeye yalnızca senin kararların girer (otomatik eşleşme, onayladığın eşleşme, elle eklenenler). Botun kendi çıktısı olan onaylı işler girmez.

**Doğruluk ölçümü:** çiftlerin ~%20'si saklanır, öneriler kalanından üretilir, saklananlar kurallar ve sözlükle çevrilip senin adınla birebir karşılaştırılır. "Şu anki kurallarla %X → önerilerle %Y" görünür, tutmayan örnekler listelenir.

**Denenmedi:** gerçek verinle. Testler ve panel sahte çiftlerle denendi. Alanlar uyuşmuyorsa (ör. sağlayıcı adı başka biçimde) ölçüm düşük çıkar ve bu bilgi işe yarar. Parça sayıları çok farklı adlarda hizalama yanılabilir; öneri listesindeki örneklere bakarak onayla.

## Görünüm: "Buta" (varsayılan), "Cam" ve "İmpuls"

Üç tasarım kimliği var, hepsi aynı veriyi gösterir, sadece görünüm değişir:

- **Buta** (varsayılan): karavansaray defteri. Alov Qüllələri logosu, çivit mavisi/kehribar renkleri, Zilla Slab serif başlıklar, dokuma şerit.
- **Cam**: önceki iOS tarzı buzlu cam görünüm.
- **İmpuls** (yeni): koyu, ızgaralı bir komuta paneli. Rakamlar ve başlıklar mono (yazı tipi indirmeden, sistem mono fontuyla), vurgu rengi sintetik firuzə/pembe, köşeler keskin, çizgiler ince. Otomasyon ve veri ağırlıklı sayfalara (Rakipler, Öğrenme, Sağlayıcı izleme) en çok yakışan stil.

Hepsi açık ve koyu modu destekler. Değiştirmek için: **Ayarlar → Görünüm → Tasarım stili** (herkes için varsayılan) ya da sağ üstteki avatar menüsü (sadece o tarayıcı için, hızlı).



Panelin kimliği **Buta**: karavansaray defteri gibi sade bir görünüm. Logo, Bakü'nün Alov Qüllələri'ni (üç kule) çizen bir işaret; renkler çivit mavisi ray, kâğıt zemin ve halı dokusundan gelen bir şerit. Başlıklarda **Zilla Slab** (SIL OFL, `public/assets/fonts/` içinde, dışarıdan yüklenmez). Panoda sayı kutuları yerine tek cümlelik özet var.

Eski cam (iOS) görünümüne dönmek için: **Ayarlar → Görünüm → Tasarım stili → Cam** (`ui_style` = `buta` | `cam`). Vurgu rengi yalnızca Cam'da geçerlidir.

**Hızlı geçiş:** üst çubuktaki ☀/☾ düğmesi açık/koyu modu değiştirir; profil menüsünde (sağ üst avatar) Buta/Cam/İmpuls ve Açık/Koyu/Otomatik seçilir. Bu seçim sadece o tarayıcı için geçerlidir (çerez); herkes için varsayılan Ayarlar → Görünüm'dedir.

Gerçek telefon/Safari'de denenmedi; Chromium'da masaüstü ve mobil genişlikte bakıldı.

## Girişi kapatmak (önerilmez) ve IP sınırı

- `config.php`'ye `'login_required' => false,` yazarsan panel şifresiz açılır. Adresi bilen herkes işleri onaylayabilir, kanalları ve ayarları değiştirebilir; bu yüzden her sayfanın üstünde kırmızı uyarı çıkar, Sağlık'ta "Panel girişi" kırmızı görünür ve cron/izleme adresleri gizlenir. Giriş kapalıyken token, adres, anahtar ve e-posta gibi hassas ayarlar panelden değiştirilemez (config.php'den değişir). Geri açmak için `true` yaz ya da satırı sil.
- Daha güvenli yol: girişi açık bırakıp `'allowed_ips' => '1.2.3.4, 10.0.0.0/24',` ile paneli yalnızca kendi IP'lerine aç (giriş kapalıyken de çalışır). Bu IP'ler dışında panel 403 verir; bot, webhook ve cron etkilenmez.
- Hosting seviyesinde alternatif: DirectAdmin → Parola korumalı dizinler ile `public` klasörüne tarayıcı parolası koymak.

## Şifreyi unuttuysan

1. `config.php`'ye şu satırı ekle: `'panel_settings' => false,` (panelden kaydedilen şifre ve ayarlar geçici olarak yok sayılır).
2. `'admin_password_hash' => '',` satırını boş bırak. Panel adresini açınca **kurulum ekranı** gelir; yeni şifreyi yaz, verdiği hash'i `config.php`'deki aynı satıra yapıştır.
3. Yeni şifrenle bir kez giriş yap: panelden kaydedilmiş eski şifre otomatik silinir.
4. `'panel_settings' => false,` satırını sil (yoksa Ayarlar sayfasındaki değişiklikler geçerli olmaz).

Giriş ekranı geliyor ama `config.php`'de hash boşsa sebep budur: şifre veritabanındadır.

## Güvenlik

Son güvenlik incelemesinde (kod taraması + canlı panelde saldırı denemeleri) bakılanlar ve alınan önlemler:

- **Giriş:** bcrypt/argon2 hash, 5 hatada IP kilidi, isteğe bağlı Telegram kodu (2FA), oturum süresi ve "tüm oturumları kapat", oturum kimliği girişte yenilenir; çerez `HttpOnly`, `SameSite=Strict`, HTTPS'te `Secure` ve `__Host-` öneki; oturum dosyaları `data/sessions` altında (0700).
- **İstekler:** her POST'ta CSRF anahtarı (eksik ya da yanlışsa 400), durum değiştiren hiçbir GET yok, katı CSP (nonce'lu betik/stil, harici kaynak yok), `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP, HTTPS'te HSTS.
- **Hassas ayarlar:** bot token'ı, sahip ID'si, webhook ve cron/izleme anahtarları, panel API, Telegram API adresi ve uyarı e-postası değişirken mevcut panel şifresi sorulur (çalınmış bir oturum botu ya da uyarıları başka yere yönlendiremesin); yanlış şifre giriş kilidine sayılır.
- **Dış kaynaklı metinler** (kanal gönderileri, sağlayıcı adları): panelde ve Telegram mesajlarında HTML kaçışlı; CSV'de `=`, `+`, `-`, `@` ile başlayanlar Excel formülü olarak çalışmasın diye etkisizleştirilir.
- **Uç noktalar:** webhook gizli anahtar başlığı, web cron ve izleme anahtarı (`hash_equals`, en az 16 karakter); bota yalnızca `owner_id` komut verebilir.
- **Dosyalar:** `src/`, `tools/`, `tests/`, `data/` için `.htaccess` ile erişim kapalı; veritabanı adı rastgele; CLI betikleri web'den çalışmaz; web'de PHP hataları ekrana yazılmaz.
- **Ağ:** yalnızca HTTP/HTTPS, TLS doğrulaması açık; kanal okuma yalnızca `t.me`.

Yine de senin yapman gerekenler: bot token'ını BotFather'dan yenile (sohbette paylaşılmıştı), canlıda yeni şifre/webhook/cron anahtarı üret, iki adımlı girişi aç, `config.php` izinlerini 600/640 yap, hosting `.htaccess` dosyalarını okumuyorsa (nginx) `src/`, `data/`, `tools/` klasörlerini `public_html` dışına koy.
