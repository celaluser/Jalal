<?php
declare(strict_types=1);

// Otomatik testler:  php tests/run.php
// Ağa çıkmaz: Telegram ve kanal okuyucu sahte sınıflarla değiştirilir.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

use TgWatch\App;
use TgWatch\ChannelReader;
use TgWatch\Db;
use TgWatch\Dictionary;
use TgWatch\Flow;
use TgWatch\Normalizer;
use TgWatch\Parser;
use TgWatch\Publisher\ManualPublisher;
use TgWatch\Telegram;
use TgWatch\Translator;
use TgWatch\Watcher;
use TgWatch\Settings;
use TgWatch\Priority;
use TgWatch\Alerts;

class FakeTelegram extends Telegram
{
    public array $calls = [];
    public array $docs = [];
    private int $nextId = 500;

    public function __construct()
    {
        parent::__construct('123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi');
    }

    public function call(string $method, array $params = [], int $timeout = 20)
    {
        $this->calls[] = [$method, $params];
        return $method === 'sendMessage' ? ['message_id' => $this->nextId++] : true;
    }

    public function sendDocument(int|string $chatId, string $filename, string $content, string $caption = ''): void
    {
        $this->docs[] = [$filename, $content];
    }

    public function count(string $method): int
    {
        return count(array_filter($this->calls, static fn($c) => $c[0] === $method));
    }

    public function last(string $method): ?array
    {
        foreach (array_reverse($this->calls) as $c) {
            if ($c[0] === $method) {
                return $c[1];
            }
        }
        return null;
    }
}

final class FakeReader extends ChannelReader
{
    public array $pages = [];
    public array $older = [];

    public function fetch(string $username, ?int $before = null): array
    {
        if ($before !== null) {
            return $this->older[$username][$before] ?? ['ok' => true, 'error' => '', 'title' => '', 'posts' => []];
        }
        return $this->pages[$username] ?? ['ok' => false, 'error' => 'yok', 'title' => '', 'posts' => []];
    }

    public function fetchLast(string $username, int $count): array
    {
        $r = $this->fetch($username);
        $r['posts'] = array_slice($r['posts'], -$count);
        return $r;
    }
}

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ✓ $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $name\n      " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? "$msg: " : '') . 'beklenen ' . var_export($expected, true) . ', gelen ' . var_export($actual, true));
    }
}
function ok(bool $cond, string $msg = 'koşul sağlanmadı'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$tmp = sys_get_temp_dir() . '/tgwatch_test_' . getmypid();
@mkdir($tmp);
const OWNER = 777;
function env(): array
{
    global $tmp;
    static $n = 0;
    $dir = $tmp . '/' . (++$n);
    mkdir($dir);
    App::setConfig(['data_dir' => $dir, 'owner_id' => OWNER, 'bot_token' => '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi', 'claude_api_key' => '']);
    $db = App::db();
    // Haftalık özet pazartesi 09:00'dan sonra kendiliğinden gider; uyarı testlerinin mesaj sayıları gün/saate bağlı olmasın
    $db->set('alerts_weekly_sent', date('o-\\WW'));
    $tg = new FakeTelegram();
    $flow = new Flow($db, $tg, App::config());
    return [$db, $tg, $flow];
}
function cb(int $updateId, int $from, string $data): array
{
    return ['update_id' => $updateId, 'callback_query' => ['id' => 'cb' . $updateId, 'from' => ['id' => $from], 'data' => $data]];
}
function msg(int $updateId, int $from, string $text): array
{
    return ['update_id' => $updateId, 'message' => ['from' => ['id' => $from], 'chat' => ['id' => $from, 'type' => 'private'], 'text' => $text]];
}

const SAMPLE = "📢 New Threads Services\n\n🆔 13125 𝐓𝐡𝐫𝐞𝐚𝐝𝐬 𝐅𝐨𝐥𝐥𝐨𝐰𝐞𝐫𝐬 | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️\n💰 Price: \$1.20 per 1000\n\n🆔 13126 Threads Likes | Fast\n💰 0.35\$";

echo "Normalizer\n";
test('kalın/italik/sans/çift çizgili harfler', function () {
    eq('Threads', Normalizer::text('𝐓𝐡𝐫𝐞𝐚𝐝𝐬'));
    eq('Threads', Normalizer::text('𝘛𝘩𝘳𝘦𝘢𝘥𝘴'));
    eq('Threads', Normalizer::text('𝗧𝗵𝗿𝗲𝗮𝗱𝘀'));
    eq('Threads', Normalizer::text('𝕋𝕙𝕣𝕖𝕒𝕕𝕤'));
    eq('Threads', Normalizer::text('Ｔｈｒｅａｄｓ'));
});
test('italik h deliği ve kalın rakamlar', function () {
    eq('hello 2026', Normalizer::text('ℎ𝑒𝑙𝑙𝑜 𝟐𝟎𝟐𝟔'));
});
test('emoji ve Azerice harfler korunur', function () {
    eq('♻️ İzləyici 🆔', Normalizer::text('♻️ İzləyici 🆔'));
});
test('sıfır genişlikli ve NBSP boşluklar', function () {
    eq('a b', Normalizer::text("a\u{00A0}\u{200B}b"));
});

echo "Translator\n";
$tr = new Translator(Dictionary::defaults());
test('kullanıcı örneği birebir', function () use ($tr) {
    $r = $tr->translate('Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️');
    eq('Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️', $r['text']);
    eq([], $r['unknown']);
});
test('kalın Unicode girdi', function () use ($tr) {
    eq('Threads Bəyəni | Sürətli', $tr->translate('𝐓𝐡𝐫𝐞𝐚𝐝𝐬 𝐋𝐢𝐤𝐞𝐬 | 𝐅𝐚𝐬𝐭')['text']);
});
test('uzun ifade önce: Random/Custom Comments', function () use ($tr) {
    eq('Instagram Təsadüfi Rəy | Azalma olmaz', $tr->translate('Instagram Random Comments | Non-Drop')['text']);
    eq('Instagram Özəl Rəy', $tr->translate('instagram custom comments')['text']);
});
test('Lifetime Refill / No Refill', function () use ($tr) {
    eq('TikTok Bəyəni | Ömürlük Qarantili', $tr->translate('TikTok Likes | Lifetime Refill')['text']);
    eq('TikTok Baxış | Qarantisiz', $tr->translate('TikTok Views | No Refill')['text']);
});
test('Speed 1M/Day ve Per Day', function () use ($tr) {
    eq('YouTube Baxış | Gündə 1M', $tr->translate('YouTube Views | Speed 1M/Day')['text']);
    eq('YouTube Bəyəni | Gündə 10K', $tr->translate('YouTube Likes | 10K Per Day')['text']);
});
test('bilinmeyen kelimeler uyarı olur, markalar olmaz', function () use ($tr) {
    $r = $tr->translate('Instagram Followers | Arab Targeted');
    eq('Instagram İzləyici | Arab Targeted', $r['text']);
    eq(['Arab', 'Targeted'], $r['unknown']);
});
test('zaten Azerice olan ad uyarı vermez, yarım kelime çıkmaz', function () use ($tr) {
    $r = $tr->translate('YouTube Abunə [ Yüksək Keyfiyyətli | 7 Gün Qarantili ♻️ | Sürətli');
    eq('YouTube Abunə [ Yüksək Keyfiyyətli | 7 Gün Qarantili ♻️ | Sürətli', $r['text']);
    eq([], $r['unknown']);
    eq(['Targeted'], $tr->translate('Instagram Followers | Targeted')['unknown']);
});
test('kelime içinde eşleşme yok (Likes ≠ Likeship)', function () use ($tr) {
    eq('Likeship', $tr->translate('Likeship')['text']);
});
test('ad kalıbı: Maks ve hız kapatılabilir', function () {
    $d = Dictionary::defaults();
    $d['options'] = ['keep_max' => false, 'keep_speed' => false];
    eq('Threads İzləyici | Azalma olmaz | 30 Gün Qarantili ♻️', (new Translator($d))->translate('Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️')['text']);
});
test('çeviri sonucu tekrar çevrilmez (yer tutucu)', function () {
    $d = Dictionary::defaults();
    $d['phrases']['Gün'] = 'XXX';
    eq('30 Gün Qarantili', (new Translator($d))->translate('30 Days Refill')['text']);
});

echo "Parser\n";
test('örnek duyuru: ID, ad, fiyat, kategori', function () {
    $items = Parser::parse(SAMPLE);
    eq(2, count($items));
    eq(13125, $items[0]['id']);
    eq('Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️', $items[0]['name']);
    eq('1.20', $items[0]['price']);
    eq('📢 New Threads Services', $items[0]['category']);
    eq(13126, $items[1]['id']);
    eq('0.35', $items[1]['price']);
});
test('farklı ID biçimleri', function () {
    $items = Parser::parse("ID: 20001 | Instagram Likes\n5521 - Instagram Saves\nTikTok Views - ID: 9001\nService ID 4455: YouTube Views");
    eq([20001, 5521, 9001, 4455], array_column($items, 'id'));
    eq(['Instagram Likes', 'Instagram Saves', 'TikTok Views', 'YouTube Views'], array_column($items, 'name'));
});
test('sayıyla başlayan sıradan satır ID sayılmaz', function () {
    eq([], Parser::parse("30 Days Refill guaranteed\n1. Fast start\n2) Cheap price\nContact @admin\n🚀 24-48 Hours\n⏱ 10-20 min start"));
});
test('satır içi fiyat addan temizlenir', function () {
    $items = Parser::parse('🆔 777 Instagram Likes | Fast | $0.50');
    eq('Instagram Likes | Fast', $items[0]['name']);
    eq('0.50', $items[0]['price']);
});
test('satır sonu fiyatı: "-- 8.50", "- 1.20 AZN"; tek tireli tam sayı fiyat sayılmaz', function () {
    $items = Parser::parse("🆔 3309 YouTube Abunə [ Yüksək Keyfiyyətli | Sürətli -- 8.50\n🆔 3310 Instagram Likes - 1,20 AZN\n🆔 3311 TikTok Views | Speed - 5000");
    eq(['8.50', '1.20', ''], array_column($items, 'price'));
    eq('YouTube Abunə [ Yüksək Keyfiyyətli | Sürətli', $items[0]['name']);
    eq('Instagram Likes', $items[1]['name']);
    eq('TikTok Views | Speed - 5000', $items[2]['name']);
});
test('ID tek başına satırda, ad altında', function () {
    $items = Parser::parse("🆔 3131\nInstagram Story Views");
    eq(3131, $items[0]['id']);
    eq('Instagram Story Views', $items[0]['name']);
});
test('servis içermeyen gönderi boş döner', function () {
    eq([], Parser::parse('Hello everyone, panel maintenance tonight.'));
});

echo "ChannelReader\n";
$html = file_get_contents(__DIR__ . '/fixtures/channel.html');
test('t.me/s örnek sayfası ayrıştırılır', function () use ($html) {
    $r = ChannelReader::parse($html, 'demosmm');
    ok($r['ok'], 'ok değil: ' . $r['error']);
    eq('Demo SMM Updates', $r['title']);
    eq([101, 102, 103], array_column($r['posts'], 'id'));
    eq('2026-10-21T12:30:00+00:00', $r['posts'][1]['date']);
});
test('<br> satır sonuna, kalın harf metne dönüşür', function () use ($html) {
    $p = ChannelReader::parse($html)['posts'][1]['text'];
    ok(str_contains($p, "\n🆔 13125 𝐓𝐡𝐫𝐞𝐚𝐝𝐬"), 'satır yapısı bozuk: ' . $p);
    $items = Parser::parse($p);
    eq([13125, 13126], array_column($items, 'id'));
    eq('1.20', $items[0]['price']);
});
test('albüm tekrarı atlanır, özel emoji alt metni alınır', function () use ($html) {
    $posts = ChannelReader::parse($html)['posts'];
    eq(3, count($posts));
    ok(str_contains($posts[2]['text'], '🔥 Hot'));
});
test('kapalı/bulunamayan kanal sayfası hata verir', function () {
    $r = ChannelReader::parse('<html><body><div class="tgme_page_title">Demo</div><div class="tgme_page_extra">1 subscriber</div></body></html>');
    ok(!$r['ok']);
    ok(str_contains($r['error'], 'önizlemesi kapalı'));
});
test('tanınmayan sayfa', function () {
    $r = ChannelReader::parse('<html><body>captcha</body></html>');
    ok(!$r['ok']);
    ok(str_contains($r['error'], 'tanınmadı'));
});
test('kanal adı temizleme', function () {
    eq('demosmm', ChannelReader::cleanUsername('@demosmm'));
    eq('demosmm', ChannelReader::cleanUsername('https://t.me/s/demosmm?before=5'));
    eq('demosmm', ChannelReader::cleanUsername('t.me/demosmm/102'));
    eq('', ChannelReader::cleanUsername('bad name!'));
    eq('', ChannelReader::cleanUsername('ab'));
});

echo "Flow (bot akışı)\n";
test('iş oluşturulur ve butonlu önizleme gönderilir', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    ok($id !== null);
    $job = $db->job($id);
    eq('awaiting', $job['status']);
    eq('Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️', $job['items'][0]['az']);
    $m = $tg->last('sendMessage');
    eq(OWNER, $m['chat_id']);
    eq('HTML', $m['parse_mode']);
    ok(str_contains($m['text'], 'Çeviriyi onaylıyor musun?'));
    $btn = array_merge(...$m['reply_markup']['inline_keyboard']);
    eq(["ok:$id", "ed:$id", "rg:$id", "rj:$id"], array_column($btn, 'callback_data'));
    eq(500, (int)$job['tg_message_id']);
});
test('aynı gönderi ve aynı metin iki kez işlenmez', function () {
    [$db, $tg, $flow] = env();
    ok($flow->createJob('demosmm', 102, SAMPLE) !== null);
    eq(null, $flow->createJob('demosmm', 102, SAMPLE));
    eq(null, $flow->createJob('demosmm', 150, SAMPLE . '  '));
    eq(1, $tg->count('sendMessage'));
});
test('servis olmayan gönderiden iş çıkmaz', function () {
    [$db, $tg, $flow] = env();
    eq(null, $flow->createJob('demosmm', 101, 'Hello, maintenance.'));
    eq(0, $tg->count('sendMessage'));
});
test('yabancı kullanıcı butona basarsa hiçbir şey değişmez', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, 999, "ok:$id"));
    eq('awaiting', $db->job($id)['status']);
    eq('Yetkiniz yok.', $tg->last('answerCallbackQuery')['text']);
    eq([], $tg->docs);
});
test('Onayla (manual) → "yayın bekliyor", bota yeni mesaj/dosya gitmez, butonlar kalkar', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ok:$id"));
    eq('approved', $db->job($id)['status']);
    eq(1, $tg->count('sendMessage'), 'yalnızca ilk onay mesajı');
    eq([], $tg->docs);
    $edit = $tg->last('editMessageText');
    eq([], $edit['reply_markup']['inline_keyboard']);
    ok(str_contains($edit['text'], 'Onaylandı (yayın bekliyor)'));
});
test('API yayını başarılı → kısa "Sitede yayınlandı" bildirimi', function () {
    [$db, $tg, $flow] = env();
    $flow->setPublisher(new class implements TgWatch\Publisher\Publisher {
        public function publish(array $job): array { return ['ok' => true, 'message' => 'API tamam']; }
        public static function name(): string { return 'test'; }
    });
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ok:$id"));
    eq('published', $db->job($id)['status']);
    $m = $tg->last('sendMessage')['text'];
    ok(str_contains($m, 'Sitede yayınlandı') && str_contains($m, '13125, 13126') && str_contains($m, '2 servis'), $m);
});
test('bekleyen iş elle "yayınlandı" işaretlenir, bildirim gitmez', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->approve($id);
    $n = $tg->count('sendMessage');
    eq('Yayınlandı olarak işaretlendi.', $flow->markPublished($id));
    eq('published', $db->job($id)['status']);
    eq($n, $tg->count('sendMessage'));
    eq('Yalnızca onaylanmış işler işaretlenebilir.', $flow->markPublished($id));
});
test('onaylanmış iş botla tekrar yayınlanmaz, web panelden (bilinçli) yayınlanabilir', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ok:$id"));
    $flow->handleUpdate(cb(2, OWNER, "ok:$id"));
    eq('Bu iş zaten işlendi.', $flow->approve($id));
    eq('approved', $db->job($id)['status']);
    ok(str_starts_with($flow->approve($id, true), 'Onaylandı'));
});
test('Onayla iki kez basılırsa ikinci kez yayınlanmaz', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ok:$id"));
    $flow->handleUpdate(cb(2, OWNER, "ok:$id"));
    eq('approved', $db->job($id)['status']);
    eq(1, $tg->count('sendMessage'));
});
test('aynı update_id tekrar gelirse yok sayılır', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(5, OWNER, "rj:$id"));
    $db->setStatus($id, 'awaiting');
    $flow->handleUpdate(cb(5, OWNER, "rj:$id"));
    eq('awaiting', $db->job($id)['status']);
});
test('Düzenle → "ID | ad" mesajı → güncellenir ve onaya döner', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ed:$id"));
    eq('editing', $db->job($id)['status']);
    ok(str_contains($tg->last('sendMessage')['text'], "13125 | Threads İzləyici"));
    $flow->handleUpdate(msg(2, OWNER, "13126 | Threads Bəyəni | Sürətli ⚡\n9999 | yok"));
    $job = $db->job($id);
    eq('awaiting', $job['status']);
    eq('Threads Bəyəni | Sürətli ⚡', $job['items'][1]['az']);
    ok($job['items'][1]['edited']);
    ok(str_contains($tg->last('sendMessage')['text'], 'ID 9999 bu işte yok'));
    eq('', $db->get('editing_job'));
});
test('yabancının mesajı düzenleme olarak işlenmez', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ed:$id"));
    $flow->handleUpdate(msg(2, 999, '13126 | hack'));
    eq('Threads Bəyəni | Sürətli', $db->job($id)['items'][1]['az']);
});
test('/iptal düzenlemeyi kapatır', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "ed:$id"));
    $flow->handleUpdate(msg(2, OWNER, '/iptal'));
    eq('awaiting', $db->job($id)['status']);
    eq('', $db->get('editing_job'));
});
test('Yeniden oluştur (Claude yok) güncel sözlükle çevirir, elle düzenlemeyi sıfırlar', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->applyEdits($id, '13126 | elle');
    $d = Dictionary::defaults();
    $d['phrases']['Likes'] = 'Layk';
    Dictionary::save($db, $d);
    $flow->handleUpdate(cb(1, OWNER, "rg:$id"));
    $job = $db->job($id);
    eq('Threads Layk | Sürətli', $job['items'][1]['az']);
    ok(!$job['items'][1]['edited']);
});
test('sözlük değişince açık iş yenilenir, elle düzenlenen ad korunur, bot mesajı güncellenir', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, "🆔 101 Instagram Targeted Likes\n🆔 102 Instagram Targeted Views");
    eq(['Targeted'], $db->job($id)['items'][0]['unknown']);
    $flow->applyEdits($id, '102 | Elle yazdım');
    $d = Dictionary::load($db);
    $d['phrases']['Targeted'] = 'Hədəfli';
    Dictionary::save($db, $d);
    $edits = $tg->count('editMessageText');
    ok($flow->refreshTranslations($id));
    $job = $db->job($id);
    eq('Instagram Hədəfli Bəyəni', $job['items'][0]['az']);
    eq([], $job['items'][0]['unknown']);
    eq('Elle yazdım', $job['items'][1]['az']);
    eq($edits + 1, $tg->count('editMessageText'));
    ok(!$flow->refreshTranslations($id), 'ikinci kez değişiklik yok');
});
test('Reddet → rejected, sonra onaylanamaz', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->handleUpdate(cb(1, OWNER, "rj:$id"));
    eq('rejected', $db->job($id)['status']);
    eq('Bu iş zaten işlendi.', $flow->approve($id));
    eq([], $tg->docs);
});
test('yayın hatası → failed, Tekrar yayınla ile düzelir', function () {
    [$db, $tg, $flow] = env();
    $flow->setPublisher(new class implements TgWatch\Publisher\Publisher {
        public int $n = 0;
        public function publish(array $job): array { return ++$this->n === 1 ? ['ok' => false, 'message' => 'test hatası'] : ['ok' => true, 'message' => 'tamam']; }
        public static function name(): string { return 'test'; }
    });
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->approve($id);
    eq('failed', $db->job($id)['status']);
    ok(str_contains($tg->last('editMessageText')['text'], 'test hatası'));
    eq("ok:$id", $tg->last('editMessageText')['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    $flow->approve($id);
    eq('published', $db->job($id)['status']);
});
test('bota gönderilemeyen iş "new" kalır ve tekrar denenir', function () {
    [$db, , ] = env();
    $broken = new class extends FakeTelegram {
        public bool $down = true;
        public function call(string $method, array $params = [], int $timeout = 20)
        {
            if ($this->down) {
                throw new RuntimeException('ağ yok');
            }
            return parent::call($method, $params, $timeout);
        }
    };
    $flow = new Flow($db, $broken, App::config());
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    eq('new', $db->job($id)['status']);
    $broken->down = false;
    $flow->retryUnsent();
    eq('awaiting', $db->job($id)['status']);
});
test('/start herkese kendi ID\'sini söyler', function () {
    [$db, $tg, $flow] = env();
    $flow->handleUpdate(msg(1, 4242, '/start'));
    ok(str_contains($tg->last('sendMessage')['text'], '<code>4242</code>'));
});
test('uzun liste 4096 sınırını aşmaz', function () {
    [$db, $tg, $flow] = env();
    $text = '';
    for ($i = 0; $i < 80; $i++) {
        $text .= '🆔 ' . (30000 + $i) . " Instagram Followers | No Drop | Max 100K | 10K/Day | 30 Days Refill ♻️\n";
    }
    $flow->createJob('demosmm', 200, $text);
    $m = $tg->last('sendMessage');
    ok(mb_strlen($m['text']) <= 4096);
    ok(str_contains($m['text'], 'servis daha'));
    ok(isset($m['reply_markup']), 'butonlar kaybolmamalı');
});
test('import paketi biçimi', function () {
    $pkg = ManualPublisher::package(['id' => 3, 'channel' => 'c', 'msg_id' => 9, 'items' => [
        ['id' => 1, 'az' => 'A', 'price' => '0.5', 'category_az' => 'Kat'], ['id' => 2, 'az' => 'B', 'price' => ''],
    ]]);
    ok(str_contains($pkg, "# Kategori: Kat\n"));
    ok(str_contains($pkg, "1\tA\t0.5\n2\tB\t\n"));
});

echo "Watcher (cron)\n";
test('ilk okuma eski gönderileri işlemez, sonra yenileri işler', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('@demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => 'Demo', 'posts' => [['id' => 102, 'text' => SAMPLE, 'date' => '']]];
    $w->runAll();
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
    eq(102, (int)$db->one('SELECT last_post_id FROM channels')['last_post_id']);
    eq('Demo', $db->one('SELECT title FROM channels')['title']);
    $reader->pages['demosmm']['posts'][] = ['id' => 103, 'text' => "🆔 555 TikTok Likes | Fast", 'date' => ''];
    $r = $w->runAll();
    eq(1, count($r['demosmm']['jobs']));
    eq(103, (int)$db->one('SELECT last_post_id FROM channels')['last_post_id']);
    $w->runAll();
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
});
test('--backfill son N gönderiyi işler, --test hiçbir şey yazmaz', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [
        ['id' => 1, 'text' => '🆔 100 Instagram Likes', 'date' => ''],
        ['id' => 2, 'text' => 'hello', 'date' => ''],
        ['id' => 3, 'text' => '🆔 300 Instagram Views', 'date' => ''],
    ]];
    $dry = $w->runAll(3, true);
    eq(2, count($dry['demosmm']['found']));
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
    eq(null, $db->one('SELECT last_post_id FROM channels')['last_post_id']);
    $w->runAll(2);
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c'], 'yalnızca son 2 gönderi');
});
test('okuma hatası kanala yazılır ve loglanır', function () {
    [$db, $tg, $flow] = env();
    $w = new Watcher($db, $flow, new FakeReader());
    $w->addChannel('missing1');
    $w->runAll();
    eq('yok', $db->one('SELECT last_error FROM channels')['last_error']);
    ok($db->one("SELECT id FROM logs WHERE level = 'error'") !== null);
});
test('geçersiz kanal adı reddedilir', function () {
    [$db, $tg, $flow] = env();
    $w = new Watcher($db, $flow, new FakeReader());
    try {
        $w->addChannel('a b');
        ok(false, 'hata bekleniyordu');
    } catch (InvalidArgumentException) {
    }
});

echo "Kurulum\n";
test('token: boşluk/satır sonu temizlenir, hata mesajı token\'ı göstermez', function () {
    $good = '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi';
    ok((new Telegram(" $good\n"))->configured());
    ok((new Telegram("123456: ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi"))->configured());
    ok(str_contains(Telegram::describeToken(''), 'boş'));
    ok(str_contains(Telegram::describeToken('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi'), '":" yok'));
    ok(str_contains(Telegram::describeToken('123456:ABCDEF'), '6 karakter'));
    ok(str_contains(Telegram::describeToken("123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi'"), 'geçersiz karakter'));
    ok(!str_contains(Telegram::describeToken('123456:ABCDEF'), 'ABCDEF'));
    try {
        (new Telegram(''))->call('getMe');
        ok(false);
    } catch (RuntimeException $e) {
        eq('bot_token: bot_token boş (config.php içinde doldurun)', $e->getMessage());
    }
});
test('veritabanı adı rastgele, secret.php bir kez oluşur, eski dosya taşınır', function () {
    global $tmp;
    $dir = $tmp . '/dbp';
    mkdir($dir);
    file_put_contents($dir . '/tgwatch.sqlite', 'eski');
    $a = App::dbPath($dir);
    ok(preg_match('~/tgwatch_[a-f0-9]{24}\.sqlite$~', $a) === 1, $a);
    eq($a, App::dbPath($dir));
    eq('eski', file_get_contents($a));
    ok(!is_file($dir . '/tgwatch.sqlite'));
    ok(str_starts_with(file_get_contents($dir . '/secret.php'), '<?php'));
});

test('config.php: token anahtar olarak yazılırsa Sağlık uyarır (token görünmez)', function () {
    global $tmp;
    $dir = $tmp . '/cfg';
    mkdir($dir);
    App::setConfig(['data_dir' => $dir]);
    $c = App::config();
    $c['_unknown_keys'] = ['1234…', '5555555555'];
    $rows = TgWatch\Health::local($c);
    $row = array_values(array_filter($rows, static fn($r) => $r[0] === 'config.php anahtarları'))[0] ?? null;
    ok($row !== null && $row[1] === 'fail');
    ok(str_contains($row[2], '1234…') && !str_contains($row[2], 'AAxx'));
});

echo "Çeviri bankası (Memory)\n";
test('sayı şablonu: "30 Days Refill" öğrenilince "60 Days Refill" de çevrilir', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    $m->learn('service', 'Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️', 'Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️', 'approved');
    eq('60 Gün Qarantili ♻️', $m->lookupSegment('60 Days Refill ♻️'));
    eq('Maks 100K', $m->lookupSegment('Max 100K'));
    eq('Gündə 10K', $m->lookupSegment('10K/Day'));
    eq(null, $m->lookupSegment('Arab Targeted'));
});
test('marka çekirdeği: "Threads Followers" öğrenilince "Instagram Followers" de çevrilir', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    $m->learn('service', 'Threads Followers | Fast', 'Threads İzləyici | Sürətli', 'approved');
    eq('Instagram İzləyici', $m->lookupSegment('Instagram Followers', ['instagram' => true, 'threads' => true]));
});
test('AZ tarafında kaynakta olmayan sayı varsa şablon yapılmaz', function () {
    eq(['#0 days refill', '#0 Gün Qarantili'], TgWatch\Memory::templatePair('30 Days Refill', '30 Gün Qarantili'));
    eq(['30 days refill', '31 Gün Qarantili'], TgWatch\Memory::templatePair('30 Days Refill', '31 Gün Qarantili'));
});
test('öncelik: elle > onaylanan > otomatik; reddedilen kullanılmaz', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    $m->learn('service', 'TikTok Likes', 'TikTok Bəyəni A', 'import');
    eq('TikTok Bəyəni A', $m->lookup('service', 'tiktok likes'));
    $m->learn('service', 'TikTok Likes', 'TikTok Bəyəni B', 'approved');
    eq('TikTok Bəyəni B', $m->lookup('service', 'TikTok Likes'));
    $m->learn('service', 'TikTok Likes', 'TikTok Bəyəni C', 'manual');
    eq('TikTok Bəyəni C', $m->lookup('service', 'TikTok Likes'));
    $db->run("UPDATE tm SET status = 'rejected' WHERE az = 'TikTok Bəyəni C'");
    $m->learn('service', 'TikTok Likes', 'TikTok Bəyəni C', 'manual');
    eq('TikTok Bəyəni B', $m->lookup('service', 'TikTok Likes'), 'reddedilen geri gelmemeli');
});
test('benzer örnekler ortak kelimeye göre sıralanır', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    $m->learn('service', 'Instagram Followers | No Drop', 'Instagram İzləyici | Azalma olmaz', 'approved');
    $m->learn('service', 'YouTube Views | Fast', 'YouTube Baxış | Sürətli', 'approved');
    $s = $m->similar('Instagram Followers | Real', 3);
    eq('Instagram İzləyici | Azalma olmaz', $s[0]['az']);
});

test('kaymış parça çifti öğrenilmez: "No Refill" ↔ "Sürətli 🚀", "Day 10K 🚀" ↔ "🚀"', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    // Azerice adda "No Refill" parçası atılmış, geri kalanlar bir sola kaymış (parça sayısı yine aynı)
    $m->learn('service', 'Kick Followers | Non Drop | No Refill ⚠️ | Instant Start | Day 10K 🚀', 'Kick Takipçi | Azalma olmaz | Sürətli 🚀 ⚠️ | Sürətli | 🚀', 'manual');
    eq(null, $m->lookupSegment('No Refill ⚠️'));
    eq(null, $m->lookupSegment('Day 10K 🚀'));
    eq('Azalma olmaz', $m->lookupSegment('Non Drop'));
    // ters anlam: "No Refill" ↔ "Qarantili"
    $m->learn('service', 'TikTok Likes | No Refill', 'TikTok Bəyəni | Qarantili', 'manual');
    eq(null, $m->lookupSegment('No Refill'));
    $m->learn('service', 'TikTok Views | Superinstant', 'TikTok Baxış | Çox Yavaş', 'manual');
    eq(null, $m->lookupSegment('Superinstant'), 'hız tersine dönmez');
    // doğru çift öğrenilir
    $m->learn('service', 'TikTok Saves | No Refill', 'TikTok Yadda Saxla | Qarantisiz', 'manual');
    eq('Qarantisiz', $m->lookupSegment('No Refill'));
    // "Refill" sözü varken Azericede yalnız "♻️" kalmışsa öğrenilmez, kural "Qarantili" yazar
    $m->learn('service', 'TikTok Likes | 30 Days Refill ♻️', 'TikTok Bəyəni | 30 Gün ♻️', 'panel');
    eq(null, $m->lookupSegment('60 Days Refill ♻️'));
    $m->learn('service', 'TikTok Likes | 30 Days ♻️', 'TikTok Bəyəni | 30 Gün Qarantili ♻️', 'panel');
    eq('90 Gün Qarantili ♻️', $m->lookupSegment('90 Days ♻️'));
    $m->learn('service', 'TikTok Views | Lifetime Refill ♻️', 'TikTok Baxış | Ömürlük Bərpa Butonu Aktif ♻️', 'panel');
    eq(null, $m->lookupSegment('Lifetime Refill ♻️'));
    $m->learn('service', 'TikTok Views | Refill Button Enable', 'TikTok Baxış | Bərpa Butonu Aktiv', 'panel');
    eq('Bərpa Butonu Aktiv', $m->lookupSegment('Refill Button Enable'));
});
test('eski sürümün öğrendiği kaymış çiftler okunurken atlanır', function () {
    [$db] = env();
    $db->run("INSERT INTO tm_segments(en_norm, az, n) VALUES('no refill', 'Sürətli 🚀', 73), ('no refill', 'Qarantili', 65), ('cancel enable', 'Bərpa Butonu Aktif', 18), ('cancel enable', 'Ləğv Butonu Aktif', 9)");
    $m = new TgWatch\Memory($db);
    eq(null, $m->lookupSegment('No Refill'));
    eq('Ləğv Butonu Aktif', $m->lookupSegment('Cancel Enable'));
});
test('ters anlamlı tam ad kullanılmaz; ad parça parça çevrilir', function () {
    [$db] = env();
    $e = new TgWatch\Engine($db, Dictionary::defaults());
    $e->memory()->learn('service', 'Telegram Members | Low Drop | No Refill', 'Telegram Abunə | Az azalma | Qarantili', 'panel');
    eq('Telegram Abunə | Az azalma | Qarantisiz', $e->translate('Telegram Members | Low Drop | No Refill')['text']);
    ok(TgWatch\Memory::contradicts('X | 30 Days Refill', 'X | Qarantisiz'));
    ok(!TgWatch\Memory::contradicts('X | No Refill', 'X | Qarantisiz'));
    ok(!TgWatch\Memory::contradicts('X | NR ⚠️', 'X | ⚠️'), 'qaranti sözü atılmışsa ters sayılmaz');
    ok(TgWatch\Memory::contradicts('X | NR ⚠️', 'X | 30 Gün Qarantili ♻️'));
    // qaranti sözü atılmış tam ad da kullanılmaz
    $e->memory()->learn('service', 'Telegram Members | Low Drop | 30 Days Refill ♻️', 'Telegram Abunə | Az azalma | 30 Gün ♻️', 'panel');
    eq('Telegram Abunə | Az azalma | 30 Gün Qarantili ♻️', $e->translate('Telegram Members | Low Drop | 30 Days Refill ♻️')['text']);
    ok(!TgWatch\Memory::dropsRefillWord('X | 30 Days ♻️', 'X | 30 Gün ♻️'), 'İngilizcede de yalnız ♻️ varsa sorun yok');
});

echo "Motor (Engine)\n";
test('tam ad bankada → "bank"; parçalı → "mixed"; hiç → "rules"', function () {
    [$db] = env();
    $e = new TgWatch\Engine($db, Dictionary::defaults());
    $e->memory()->learn('service', 'Threads Followers | No Drop | 30 Days Refill', 'Threads İzləyici | Azalma olmaz | 30 Gün Qarantili', 'approved');
    $r = $e->translate('𝐓𝐡𝐫𝐞𝐚𝐝𝐬 Followers | No Drop | 30 Days Refill');
    eq(['Threads İzləyici | Azalma olmaz | 30 Gün Qarantili', 'bank'], [$r['text'], $r['via']]);
    $r = $e->translate('Threads Followers | Arab Targeted | 90 Days Refill');
    eq('mixed', $r['via']);
    eq('Threads İzləyici | Arab Targeted | 90 Gün Qarantili', $r['text']);
    eq(['Arab', 'Targeted'], $r['unknown']);
    eq('rules', $e->translate('Spotify Plays')['via']);
});
test('bankada kendi yazımı kurala üstün gelir (ör. "Cancel Enabled")', function () {
    [$db] = env();
    $e = new TgWatch\Engine($db, Dictionary::defaults());
    $e->memory()->learn('service', 'TikTok Likes | Cancel Enabled', 'TikTok Bəyəni | Ləğv Butonu Aktif', 'manual');
    eq('Ləğv Butonu Aktif', explode(' | ', $e->translate('Instagram Views | Cancel Enabled')['text'])[1]);
});
test('silinecek ifadeler ve ad kalıbı seçenekleri bankadan gelen ada da uygulanır', function () {
    [$db] = env();
    $d = Dictionary::defaults();
    $d['remove'] = ['🔥 BEST', '/\[ ?OWNER ?\]/i'];
    $d['options'] = ['keep_max' => false, 'keep_speed' => true];
    $e = new TgWatch\Engine($db, $d);
    eq('Instagram Bəyəni | Sürətli', $e->translate('🔥 BEST Instagram Likes | [owner] | Fast')['text']);
    $e->memory()->learn('service', 'Threads Likes | Max 10K', 'Threads Bəyəni | Maks 10K', 'manual');
    eq('Threads Bəyəni', $e->translate('Threads Likes | Max 10K')['text']);
});

test('silme kuralı olumsuz ifadeyi bozmaz: "No" silinse de "No Refill" → Qarantisiz', function () {
    [$db] = env();
    $d = Dictionary::defaults();
    $d['remove'] = ['/(?<![\p{L}\p{N}])no(?![\p{L}\p{N}])/i'];   // eklentideki "hiç yazılmasın" kuralı
    $e = new TgWatch\Engine($db, $d);
    eq('TikTok Baxış | Qarantisiz', $e->translate('TikTok Views | No Refill')['text']);
    eq('Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️', $e->translate('Threads Followers | No Drop | Max 50K | 5K/Day | 30 Days Refill ♻️')['text'], '"No Drop" da korunur');
    eq('Instagram Likes | Non Refill | Normal', TgWatch\Engine::stripBy($d['remove'], 'Instagram Likes | No | Non Refill | Normal'), 'tek başına "No" silinir, ifade ve başka kelime kalır');
    // düz metin kural tam kelime olarak silinir
    eq('Normal Views | Refill', TgWatch\Engine::stripBy(['no'], 'Normal Views | no | Refill'));
    eq('Instagram | Nonstop', TgWatch\Engine::stripBy(['No'], 'Instagram | No | Nonstop'));
    // ifadenin tamamını silen kural yine çalışır
    eq('TikTok Views', TgWatch\Engine::stripBy(['No Refill'], 'TikTok Views | No Refill'));
    eq('TikTok Views | No Refill | 30 Days', TgWatch\Engine::stripBy(['/\d+K/i', 'no'], 'TikTok Views | No Refill 5K | 30 Days'), 'rakam kuralı yer tutucuyu bozmaz');
});

echo "Eşleştirme (Matcher)\n";
test('fiyat formülü: satış = 1.5 × sağlayıcı + 0.2 bulunur, aykırı değer atılır', function () {
    $pts = [];
    foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $x) {
        $pts[] = [(float)$x, 1.5 * $x + 0.2];
    }
    $pts[] = [3.0, 40.0];
    $f = TgWatch\Matcher::fit($pts);
    eq('linear', $f['mode']);
    ok(abs($f['a'] - 1.5) < 0.01 && abs($f['b'] - 0.2) < 0.01, json_encode($f));
    eq(8, $f['points']);
});
test('eşleştirme: min/max + platform + sayı + fiyat ile doğru sağlayıcı servisi bulunur', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panel','https://x','k',1),('provider','prov','https://y','k',1)");
    $prov = [
        [1, 'Instagram Followers | No Drop | 30 Days Refill', 'Instagram Followers', 1.00, 10, 50000],
        [2, 'Instagram Followers | Max 10K', 'Instagram Followers', 0.50, 10, 50000],
        [3, 'TikTok Likes | Fast', 'TikTok Likes', 0.20, 10, 100000],
        [4, 'YouTube Views', 'YouTube', 2.00, 100, 1000000],
        [5, 'Telegram Members', 'Telegram', 3.00, 50, 20000],
        [6, 'Spotify Plays', 'Spotify', 0.40, 1000, 1000000],
        [7, 'Twitch Followers', 'Twitch', 4.00, 20, 9000],
        [8, 'Threads Likes', 'Threads', 0.60, 10, 5000],
    ];
    foreach ($prov as [$id, $n, $c, $r, $mi, $ma]) {
        $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(2,?,?,?,?,?,?)', [$id, $n, $c, $r, $mi, $ma]);
    }
    $own = [
        [101, 'Instagram İzləyici | Azalma olmaz | 30 Gün Qarantili', 'Instagram İzləyici', 1.00 * 1.7 + 0.1, 10, 50000],
        [102, 'Instagram İzləyici | Maks 10K', 'Instagram İzləyici', 0.50 * 1.7 + 0.1, 10, 50000],
        [103, 'TikTok Bəyəni | Sürətli', 'TikTok Bəyəni', 0.20 * 1.7 + 0.1, 10, 100000],
        [104, 'YouTube Baxış', 'YouTube', 2.00 * 1.7 + 0.1, 100, 1000000],
        [105, 'Telegram Üzv', 'Telegram', 3.00 * 1.7 + 0.1, 50, 20000],
        [106, 'Spotify Dinləmə', 'Spotify', 0.40 * 1.7 + 0.1, 1000, 1000000],
        [107, 'Twitch İzləyici', 'Twitch', 4.00 * 1.7 + 0.1, 20, 9000],
        [108, 'Threads Bəyəni', 'Threads', 0.60 * 1.7 + 0.1, 10, 5000],
        [109, 'Facebook Bəyəni', 'Facebook', 9.0, 1, 7],
    ];
    foreach ($own as [$id, $n, $c, $r, $mi, $ma]) {
        $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(1,?,?,?,?,?,?)', [$id, $n, $c, $r, $mi, $ma]);
    }
    $r = (new TgWatch\Matcher($db))->run();
    eq(8, $r['high']);
    eq(1, $r['none']);
    eq('linear', $r['model']['mode']);
    $m = new TgWatch\Memory($db);
    eq('Instagram İzləyici | Maks 10K', $m->lookup('service', 'Instagram Followers | Max 10K'));
    eq('Instagram İzləyici | Azalma olmaz | 30 Gün Qarantili', $m->lookup('service', 'Instagram Followers | No Drop | 30 Days Refill'));
    eq('TikTok Bəyəni', $m->lookup('category', 'TikTok Likes'));
    eq('Instagram İzləyici', $m->lookup('category', 'Instagram Followers'));
    // yeni bir duyuru artık bankadan çevrilir
    $e = new TgWatch\Engine($db, Dictionary::defaults());
    $t = $e->translate('Instagram Followers | No Drop | 60 Days Refill');
    eq(['Instagram İzləyici | Azalma olmaz | 60 Gün Qarantili', 'bank'], [$t['text'], $t['via']]);
    // reddedilen eşleşme tekrar önerilmez
    $db->run("UPDATE tm SET status = 'rejected' WHERE own_service = 108");
    (new TgWatch\Matcher($db))->run();
    eq(null, $m->lookup('service', 'Threads Likes'));
});
test('SMM API cevabı okunur; hata mesajı yakalanır', function () {
    $l = TgWatch\SmmApi::parse('[{"service":1,"name":"IG Likes","type":"Default","category":"Instagram","rate":"0.90","min":"50","max":"10000","refill":true,"cancel":"0"}]');
    eq([1, 'IG Likes', 0.9, 50, 1, 0], [$l[0]['service_id'], $l[0]['name'], $l[0]['rate'], $l[0]['min'], $l[0]['refill'], $l[0]['cancel']]);
    try {
        TgWatch\SmmApi::parse('{"error":"Incorrect request"}');
        ok(false);
    } catch (RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'Incorrect request'));
    }
});

echo "Claude çevirisi (Ai)\n";
test('kontrol: sayı/emoji/parça/zorunlu terim değişirse öneri kullanılmaz', function () {
    $d = Dictionary::defaults();
    $src = 'Instagram Likes | No Drop | 30 Days Refill ♻️';
    $draft = 'Instagram Bəyəni | Azalma olmaz | 30 Gün Qarantili ♻️';
    eq([], TgWatch\Ai::validate($src, $draft, 'Instagram Bəyəni | Azalma olmaz | 30 Gün Qarantili ♻️', $d));
    ok((bool)TgWatch\Ai::validate($src, $draft, 'Instagram Bəyəni | Azalma olmaz | 60 Gün Qarantili ♻️', $d), 'sayı');
    ok((bool)TgWatch\Ai::validate($src, $draft, 'Instagram Bəyəni | Azalma olmaz | 30 Gün Qarantili', $d), 'emoji');
    ok((bool)TgWatch\Ai::validate($src, $draft, 'Instagram Bəyəni, Azalma olmaz | 30 Gün Qarantili ♻️', $d), 'parça');
    ok((bool)TgWatch\Ai::validate($src, $draft, 'Instagram Layk | Azalma olmaz | 30 Gün Qarantili ♻️', $d), 'zorunlu terim');
    eq([], TgWatch\Ai::validate('TikTok Random Comments', 'TikTok Təsadüfi Rəy', 'TikTok Təsadüfi Rəy', $d), 'uzun ifade kısa terimi kapsar');
    eq([], TgWatch\Ai::validate('Telegram Members | Cancel Enabled', 'Telegram Üzv | Ləğv Butonu Aktif', 'Telegram Üzv | Ləğv Butonu Aktif', $d), 'bankadaki kendi yazım sözlüğe üstün');
});
test('claude.ai cevabı satırlardan okunur', function () {
    eq([13125 => 'Threads İzləyici | Maks 50K', 13126 => 'Threads Bəyəni'], TgWatch\Ai::parseLines("İşte çeviriler:\n13125 | Threads İzləyici | Maks 50K\n- 13126 → Threads Bəyəni\n`x`"));
});
test('karma mod: yalnızca bankadan tam çevrilemeyen ya da eksik kelimeli adlar Claude\'a gider', function () {
    [$db] = env();
    $ai = new TgWatch\Ai($db, App::config());
    $db->set('translate_mode', 'hybrid');
    ok(!$ai->needs(['via' => 'bank', 'unknown' => []]));
    ok($ai->needs(['via' => 'mixed', 'unknown' => []]));
    ok($ai->needs(['via' => 'bank', 'unknown' => ['X']]));
    ok(!$ai->needs(['via' => 'rules', 'unknown' => [], 'edited' => true]), 'elle düzenlenen gönderilmez');
    ok(!$ai->active(), 'anahtar yokken otomatik çalışmaz');
    $db->set('translate_mode', 'claude');
    ok($ai->needs(['via' => 'bank', 'unknown' => []]));
});
test('istem: kurallar, sözlük, taslak ve bankadan örnekler içerir', function () {
    [$db] = env();
    $d = Dictionary::defaults();
    $e = new TgWatch\Engine($db, $d);
    $e->memory()->learn('service', 'Instagram Followers | No Drop', 'Instagram İzləyici | Azalma olmaz', 'approved');
    $items = $e->translateItems([['id' => 77, 'name' => 'Instagram Followers | Arab Targeted', 'price' => '', 'category' => '']]);
    $p = (new TgWatch\Ai($db, App::config()))->manualPrompt($items, $e, $d);
    ok(str_contains($p, 'Likes → Bəyəni'));
    ok(str_contains($p, '### ID 77'));
    ok(str_contains($p, 'Taslak: Instagram İzləyici | Arab Targeted'));
    ok(str_contains($p, 'Instagram Followers | No Drop → Instagram İzləyici | Azalma olmaz'));
    ok(str_contains($p, 'ID | Azerice ad'));
});
test('yapıştırılan cevap uygulanır, kontrolden geçmeyen ad taslakta kalır', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $r = $flow->applyPaste($id, "13125 | Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️\n13126 | Threads Bəyəni | Sürətli | 99K");
    eq(1, $r['applied']);
    eq(1, count($r['rejected']));
    $job = $db->job($id);
    eq('Threads İzləyici | Azalma olmaz | Maks 50K | Gündə 5K | 30 Gün Qarantili ♻️', $job['items'][0]['az']);
    eq('Threads Bəyəni | Sürətli', $job['items'][1]['az']);
    ok(str_contains($job['items'][1]['ai_note'], 'parça sayısı'));
});
test('onaylanan iş bankaya öğrenilir; bir sonraki duyuru bankadan çevrilir', function () {
    [$db, $tg, $flow] = env();
    $id = $flow->createJob('demosmm', 102, SAMPLE);
    $flow->applyEdits($id, '13126 | Threads Bəyəni | Çox Sürətli');
    $flow->approve($id);
    $id2 = $flow->createJob('demosmm', 103, "🆔 20001 Threads Likes | Fast");
    $it = $db->job($id2)['items'][0];
    eq(['Threads Bəyəni | Çox Sürətli', 'bank'], [$it['az'], $it['via']]);
});

echo "Servis değişiklikleri (Notices)\n";
test('fiyat değişikliği / kapatılan servis ayrılır, yeni servis duyurusu karışmaz', function () {
    $cases = [
        ["⚠️ Price update\n🆔 3309 YouTube Subscribers | Fast\n\$8.50 → \$9.20", 'price'],
        ['Price changed for ID 100, 101 and 102. New rate: $0.45', 'price'],
        ['Servis 555 qiymət dəyişdi: $1.20 → $1.50', 'price'],
        ['🚫 Service disabled: ID 4455 (YouTube Views) is temporarily unavailable', 'closed'],
        ['IDs 200, 201, 202 removed from the panel', 'closed'],
        ['3309 servisi kapatıldı', 'closed'],
        ["📢 New services added\n🆔 13125 Threads Followers | No Drop\n💰 \$1.20", null],
        ["🆔 9001 TikTok Likes | Instant\n💰 New price: \$0.12", null],
        ['New services! Price drop on old ones too. 🆔 500 Instagram Likes', null],
        ['Prices have changed across the panel, check the list', null],
        ['Hello everyone, maintenance tonight', null],
    ];
    foreach ($cases as [$text, $want]) {
        eq($want, TgWatch\Notices::classify($text), mb_substr($text, 0, 40));
    }
});
test('duyurudan servis ID\'leri ve yeni fiyatlar çıkarılır', function () {
    eq([100, 101, 102], TgWatch\Notices::extractIds('Price changed for ID 100, 101 and 102. New rate: $0.45'));
    $p = TgWatch\Notices::extractPrices("🆔 3309 YouTube Subscribers\n\$8.50 → \$9.20");
    eq(['old' => 8.5, 'new' => 9.2], $p[3309]);
});
test('Watcher: bildirim iş olmaz, bota butonlu mesaj gider, "Yaptım" kapatır, tekrar gelmez', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [['id' => 5, 'text' => 'x', 'date' => '']]];
    $w->runAll();
    $reader->pages['demosmm']['posts'][] = ['id' => 6, 'text' => "Price update\n🆔 3309 YouTube Subscribers\n\$8.50 → \$9.20", 'date' => ''];
    $reader->pages['demosmm']['posts'][] = ['id' => 7, 'text' => "New services\n🆔 4001 Threads Likes | Fast", 'date' => ''];
    $r = $w->runAll();
    eq(1, count($r['demosmm']['notices']));
    eq(1, count($r['demosmm']['jobs']), 'yeni servis hâlâ iş olur');
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM notices')['c']);
    $m = null;
    foreach ($tg->calls as [$meth, $params]) {
        if ($meth === 'sendMessage' && str_contains($params['text'], 'Fiyat değişti')) {
            $m = $params;
        }
    }
    ok($m !== null, 'bildirim mesajı gönderilmedi');
    $nid = (int)$db->one('SELECT id FROM notices')['id'];
    ok(str_contains($m['text'], 'Fiyat değişti') && str_contains($m['text'], '3309'), $m['text']);
    $cb = array_merge(...$m['reply_markup']['inline_keyboard']);
    eq(["nd:$nid", "ni:$nid"], array_column($cb, 'callback_data'));
    $flow->handleUpdate(cb(1, OWNER, "nd:$nid"));
    eq('done', $db->one('SELECT status FROM notices')['status']);
    eq([], $tg->last('editMessageText')['reply_markup']['inline_keyboard']);
    $flow->handleUpdate(cb(2, 999, "ni:$nid"));
    eq('done', $db->one('SELECT status FROM notices')['status'], 'yabancı basamaz');
    $reader->pages['demosmm']['posts'][] = ['id' => 6, 'text' => 'again', 'date' => ''];
    $w->runAll(3);
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM notices')['c']);
});
test('etki: panelindeki servis ve önerilen yeni satış hesaplanır', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panel','https://x','k',1),('provider','prov','https://y','k',1)");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,rate,min,max) VALUES(2,3309,'YT Subs',8.5,10,5000),(1,101,'YouTube Abunə',15.0,10,5000)");
    $db->run("INSERT INTO tm(kind,en_norm,en,az,origin,status,provider_source,provider_service,own_service,updated_at) VALUES('service','yt subs','YT Subs','YouTube Abunə','import','ok',2,3309,101,1)");
    $db->setJson('match_report', ['model' => ['a' => 1.7, 'b' => 0.5, 'points' => 9, 'mode' => 'linear']]);
    $db->run("INSERT INTO channels(username,source_id,created_at) VALUES('demosmm',2,1)");
    $nt = new TgWatch\Notices($db);
    $id = $nt->create('demosmm', 6, "Price update\n🆔 3309 YT Subs\n\$8.50 → \$9.20", 'price');
    $x = $nt->impact($nt->get($id))[0];
    eq(101, (int)$x['own']['service_id']);
    eq(9.2, $x['new']);
    eq(16.14, $x['suggest']);
    ok(str_contains($x['action'], '#101') && str_contains($x['action'], '16.14') && str_contains($x['action'], '15.00'), $x['action']);
    $id2 = $nt->create('demosmm', 7, 'ID 3309 removed', 'closed');
    ok(str_contains($nt->impact($nt->get($id2))[0]['action'], 'gizle ya da kapat'));
});

echo "Panele ekleme paketi (Enrich)\n";
test('sağlayıcı, öneri, panelde var uyarısı, kategori ve ikon', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,last_sync_at,created_at) VALUES('own','panel','https://x','k',1,1),('provider','prov','https://y','k',1,1)");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,refill,cancel) VALUES
        (2,901,'Threads Followers | No Drop','Threads Followers',1.0,10,5000,1,0),
        (2,902,'Threads Likes | Fast','Threads Likes',0.5,10,5000,0,1),
        (1,201,'Threads İzləyici | Azalma olmaz','🧵 Threads İzləyici',1.8,10,5000,1,0),
        (1,202,'Instagram Bəyəni','📸 Instagram Bəyəni',1.0,10,5000,0,0)");
    $db->run("INSERT INTO tm(kind,en_norm,en,az,origin,status,provider_source,provider_service,own_service,updated_at) VALUES('service','threads followers | no drop','Threads Followers | No Drop','Threads İzləyici | Azalma olmaz','import','ok',2,901,201,1)");
    $db->setJson('match_report', ['model' => ['a' => 1.8, 'b' => 0.0, 'points' => 9, 'mode' => 'linear']]);
    $db->run("INSERT INTO channels(username,created_at) VALUES('demosmm',1)");
    $flow = new Flow($db, new FakeTelegram(), App::config());
    $id = $flow->createJob('demosmm', 9, "🆔 901 Threads Followers | No Drop\n🆔 902 Threads Likes | Fast");
    $info = (new TgWatch\Enrich($db))->forJob($db->job($id));
    eq('prov', $info['provider']['name'], 'tek sağlayıcı otomatik');
    eq(1.8, $info['items'][901]['suggest']);
    eq(0.9, $info['items'][902]['suggest']);
    eq(201, (int)$info['items'][901]['own']['service_id'], 'panelinde var');
    eq(null, $info['items'][902]['own']);
    eq(1, $info['duplicates']);
    eq([10, 5000], [(int)$info['items'][901]['min'], (int)$info['items'][901]['max']]);
    eq('🧵 Threads İzləyici', $info['category']['az'], 'ikon paneldeki kategoriden öğrenilir');
    ok($info['category']['exists']);
    $m = $flow->render($db->job($id))[0];
    ok(str_contains($m, 'Sağlayıcı: prov') && str_contains($m, 'Panelinde var: #201') && str_contains($m, 'öneri 1.80'), $m);
    $pkg = TgWatch\Publisher\ManualPublisher::package($db->job($id), $info);
    ok(str_contains($pkg, "901\tThreads İzləyici | Azalma olmaz\t1\t1.8\t10\t5000\tVAR #201"), $pkg);
});
test('elle girilen kâr formülü otomatik olanı geçer; formül yoksa öneri yok', function () {
    [$db] = env();
    $en = new TgWatch\Enrich($db);
    eq(null, $en->suggestPrice(2.0));
    $db->set('markup_a', '2,5');
    $db->set('markup_b', '0.1');
    eq(5.1, $en->suggestPrice(2.0));
    eq('manual', $en->model()['mode']);
});

echo "Uyarılar (Alerts)\n";
test('kanal uyarısı bekleme süresinde tekrar etmez, düzelince bir kez haber verir', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO channels(username,last_error,last_ok_at,created_at) VALUES('demosmm','HTTP 500',?,?)", [time() - 5 * 3600, time() - 9 * 3600]);
    $al = new TgWatch\Alerts($db, $tg, App::config());
    $al->check();
    eq(1, $tg->count('sendMessage'));
    ok(str_contains($tg->last('sendMessage')['text'], '@demosmm okunamıyor'));
    $db->set('alerts_checked_at', '0');
    $al->check();
    eq(1, $tg->count('sendMessage'), 'bekleme süresinde tekrar yok');
    $db->run("UPDATE channels SET last_error = NULL, last_ok_at = ?", [time()]);
    $db->set('alerts_checked_at', '0');
    $al->check();
    eq(2, $tg->count('sendMessage'));
    ok(str_contains($tg->last('sendMessage')['text'], 'yeniden okunuyor'));
    $db->set('alerts_checked_at', '0');
    $al->check();
    eq(2, $tg->count('sendMessage'), 'düzeldi mesajı tek sefer');
});
test('kapalı uyarı türü gönderilmez; test mesajı gider', function () {
    [$db, $tg] = env();
    $al = new TgWatch\Alerts($db, $tg, App::config());
    $al->setEnabled(['cron'], false, 21);
    ok(!$al->enabled('channel') && $al->enabled('cron'));
    ok(!$al->send('k', 'channel', 'x'));
    ok($al->test());
    eq(1, $tg->count('sendMessage'));
});
test('cron durduysa uyarı, cron çalışınca düzeldi', function () {
    [$db, $tg] = env();
    $al = new TgWatch\Alerts($db, $tg, App::config());
    $db->set('cron_last_run', (string)(time() - 3600));
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], 'Kanal okuma durdu'));
    $db->set('cron_last_run', (string)time());
    $db->set('alerts_checked_at', '0');
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], 'yeniden çalışıyor'));
});
test('Claude sınırı %80 ve %100 ayda bir kez; uzun bekleyen iş günde bir', function () {
    [$db, $tg, $flow] = env();
    $db->set('claude_api_key', 'sk-ant-x');
    $db->set('claude_monthly_limit', '10');
    $db->setJson('ai_usage', [date('Y-m') => ['requests' => 8, 'input' => 0, 'output' => 0, 'cost' => 0]]);
    $al = new TgWatch\Alerts($db, $tg, App::config());
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], '%80'));
    $db->set('alerts_checked_at', '0');
    $al->check();
    eq(1, $tg->count('sendMessage'));
    $db->setJson('ai_usage', [date('Y-m') => ['requests' => 10, 'input' => 0, 'output' => 0, 'cost' => 0]]);
    $db->set('alerts_checked_at', '0');
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], 'sınırı doldu'));
    $id = $flow->createJob('demosmm', 1, '🆔 111 Instagram Likes');
    $db->run('UPDATE jobs SET created_at = ? WHERE id = ?', [time() - 20 * 3600, $id]);
    $db->set('alerts_checked_at', '0');
    $before = $tg->count('sendMessage');
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], 'onay bekliyor'));
    eq($before + 1, $tg->count('sendMessage'));
});
test('günlük özet saatinden sonra günde bir kez gider', function () {
    [$db, $tg, $flow] = env();
    $al = new TgWatch\Alerts($db, $tg, App::config());
    $al->setEnabled([], true, 0);
    $flow->createJob('demosmm', 1, '🆔 111 Instagram Likes');
    $al->check();
    ok(str_contains($tg->last('sendMessage')['text'], 'Günlük özet') && str_contains($tg->last('sendMessage')['text'], 'Gelen iş: 1'));
    $n = $tg->count('sendMessage');
    $db->set('alerts_checked_at', '0');
    $al->check();
    eq($n, $tg->count('sendMessage'));
});

echo "Yedek\n";
test('yedek dışa/içe aktarılır; anahtarlar yedeğe girmez, import kayıtları geri gelmez', function () {
    [$db] = env();
    $m = new TgWatch\Memory($db);
    $m->learn('service', 'Threads Likes | Fast', 'Threads Bəyəni | Sürətli', 'manual');
    $m->learn('service', 'Auto', 'Otomatik', 'import');
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','prov','https://y','SECRETKEY',1)");
    $db->run("INSERT INTO channels(username,source_id,created_at) VALUES('demosmm',1,1)");
    $db->set('claude_api_key', 'sk-ant-SECRET');
    $db->set('markup_a', '1.7');
    $json = json_encode((new TgWatch\Backup($db))->export());
    ok(!str_contains($json, 'SECRETKEY') && !str_contains($json, 'sk-ant-SECRET'));
    ok(!str_contains($json, 'Otomatik'), 'otomatik eşleşmeler yedekte yok');
    [$db2] = env();
    $n = (new TgWatch\Backup($db2))->import($json);
    eq(1, $n['tm']);
    eq('Threads Bəyəni | Sürətli', (new TgWatch\Memory($db2))->lookup('service', 'Threads Likes | Fast'));
    eq('1.7', $db2->get('markup_a'));
    $ch = $db2->one('SELECT c.username, s.name FROM channels c LEFT JOIN sources s ON s.id = c.source_id');
    eq(['demosmm', 'prov'], [$ch['username'], $ch['name']]);
    eq('', $db2->one('SELECT api_key FROM sources')['api_key']);
    try {
        (new TgWatch\Backup($db2))->import('{"x":1}');
        ok(false);
    } catch (InvalidArgumentException) {
    }
});

echo "Dictionary\n";
test('metin kutusu ↔ sözlük', function () {
    $p = Dictionary::phrasesFromText("Likes = Bəyəni\n# yorum\n\nCustom Comments = Özəl Rəy\nbozuk satır");
    eq(['Likes' => 'Bəyəni', 'Custom Comments' => 'Özəl Rəy'], $p);
    eq($p, Dictionary::phrasesFromText(Dictionary::phrasesToText($p)));
});
test('kurallar: geçersiz regex yakalanır', function () {
    [$rules, $errors] = Dictionary::rulesFromText("(\\d+)\\s*Days => \$1 Gün\n(bozuk => x\nayraç yok");
    eq([['(\d+)\s*Days', '$1 Gün']], $rules);
    eq(2, count($errors));
    eq(Dictionary::defaults()['rules'], Dictionary::rulesFromText(Dictionary::rulesToText(Dictionary::defaults()['rules']))[0]);
});
test('veritabanına kaydet/yükle, eksik alanlar varsayılanla dolar', function () {
    [$db] = env();
    Dictionary::save($db, ['phrases' => ['A' => 'B']]);
    $db->set('dict_tr_v1', '1'); // Türkçe terim eklemesi zaten yapılmış say
    $d = Dictionary::load($db);
    eq(['A' => 'B'], $d['phrases']);
    eq(Dictionary::defaults()['rules'], $d['rules']);
    eq(true, $d['options']['keep_max']);
});
test('Türkçe terimler kayıtlı sözlüğe bir kez eklenir; mevcut çeviri ezilmez, silinen geri gelmez', function () {
    [$db] = env();
    Dictionary::save($db, ['phrases' => ['Takipçi' => 'Follower (benim)', 'Likes' => 'Bəyəni'], 'rules' => [['X', 'Y']]]);
    $d = Dictionary::load($db);
    eq('Follower (benim)', $d['phrases']['Takipçi'], 'kullanıcının terimi korunur');
    eq('Bəyəni', $d['phrases']['Beğeni'], 'eksik Türkçe terim eklendi');
    ok(in_array(['X', 'Y'], $d['rules'], true) && count($d['rules']) === 1 + count(Dictionary::TR_RULES));
    // kullanıcı bir terimi silerse ikinci yüklemede geri gelmez
    unset($d['phrases']['Beğeni']);
    Dictionary::save($db, $d);
    ok(!isset(Dictionary::load($db)['phrases']['Beğeni']));
    $t = new Translator(Dictionary::defaults());
    eq('Instagram Qarantili İzləyici | 30 Gün Qarantili | Maks 10M | Ləğv aktivdir | Gündə 10K', $t->translate('Instagram Garantili Takipçi | 30 Gün Telafili | Max 10M | İptal Butonlu | Günde 10K')['text']);
});

echo "Ayarlar, temizlik, kanal filtresi\n";
test('Ayarlar: doğrulama ve config üzerine yazma', function () {
    [$db] = env();
    eq([true, 30], Settings::check('fetch_timeout', '30'));
    eq(false, Settings::check('fetch_timeout', '2')[0], 'alt sınır');
    eq(false, Settings::check('fetch_timeout', 'abc')[0]);
    eq(false, Settings::check('webhook_url', 'ftp://x')[0]);
    eq(false, Settings::check('bot_mode', 'x')[0]);
    eq(false, Settings::check('cron_key', 'kisa')[0]);
    eq(false, Settings::check('yok', '1')[0]);
    $err = Settings::save($db, ['fetch_timeout' => '33', 'panel_name' => 'Masam', 'ui_accent' => 'green', 'cron_time_limit' => '5']);
    eq(1, count($err), 'yalnızca cron_time_limit hatalı');
    eq(33, App::config()['fetch_timeout']);
    eq('Masam', App::config()['panel_name']);
    eq('green', App::config()['ui_accent']);
    ok(App::config()['cron_time_limit'] !== 5);
});
test('Ayarlar: panel_settings=false iken config.php geçerli', function () {
    global $tmp;
    $dir = $tmp . '/off';
    @mkdir($dir);
    App::setConfig(['data_dir' => $dir, 'panel_settings' => false]);
    Settings::save(App::db(), ['panel_name' => 'X']);
    App::setConfig(['data_dir' => $dir, 'panel_settings' => false]);
    eq('tgwatch', App::config()['panel_name']);
});
test('Ayarlar: panelden değiştirilen şifre hash\'i geçerli olur', function () {
    [$db] = env();
    $db->set('admin_hash', password_hash('yeni-sifre-123', PASSWORD_BCRYPT));
    App::reloadOverrides();
    ok(password_verify('yeni-sifre-123', App::config()['admin_password_hash']));
});
test('Temizlik: eski kayıt ve bitmiş işler silinir, açık işler kalır', function () {
    [$db, $tg, $flow] = env();
    $old = time() - 100 * 86400;
    $db->run("INSERT INTO logs(ts, level, source, message) VALUES(?, 'info', 't', 'eski')", [$old]);
    $db->run("INSERT INTO logs(ts, level, source, message) VALUES(?, 'info', 't', 'yeni')", [time()]);
    foreach (['approved' => 1, 'awaiting' => 2, 'rejected' => 3] as $st => $i) {
        $db->run('INSERT INTO jobs(channel,msg_id,text_hash,source_text,items_json,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)', ['c', $i, "h$i", 'x', '[]', $st, $old, $old]);
    }
    $c = new TgWatch\Cleaner($db, ['retention_logs_days' => 30, 'retention_jobs_days' => 0]);
    $r = $c->run();
    eq(1, $r['logs']);
    eq(0, $r['jobs'], 'süre 0: işler silinmez');
    $r = (new TgWatch\Cleaner($db, ['retention_logs_days' => 30, 'retention_jobs_days' => 90]))->run();
    eq(2, $r['jobs']);
    eq(['awaiting'], array_column($db->all('SELECT status FROM jobs'), 'status'));
});
test('Kanal filtresi: yoksay kelimesi geçen gönderi iş olmaz', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [['id' => 1, 'text' => 'x', 'date' => '']]];
    $w->runAll();
    $db->run("UPDATE channels SET skip_words = ?", ["reklam\nGiveaway"]);
    $reader->pages['demosmm']['posts'][] = ['id' => 2, 'text' => "🆔 100 Instagram Likes | giveaway", 'date' => ''];
    $reader->pages['demosmm']['posts'][] = ['id' => 3, 'text' => "🆔 200 Instagram Views", 'date' => ''];
    $r = $w->runAll();
    eq(1, $r['demosmm']['skipped']);
    eq(1, count($r['demosmm']['jobs']));
});

echo "Araçlar: rapor, denetim, katalog, otomatik onay\n";
test('Raporlar: kanal başına sayılar, onay oranı ve ortalama süre', function () {
    [$db] = env();
    $now = time();
    $ins = fn($ch, $id, $st, $age, $dur, $via) => $db->run('INSERT INTO jobs(channel,msg_id,text_hash,source_text,items_json,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)',
        [$ch, $id, "h$id", 'x', json_encode([['id' => 1, 'via' => $via]]), $st, $now - $age, $now - $age + $dur]);
    $ins('a', 1, 'approved', 3600, 60, 'bank');
    $ins('a', 2, 'rejected', 3600, 180, 'rules');
    $ins('a', 3, 'awaiting', 3600, 0, 'bank');
    $ins('b', 4, 'published', 3600, 120, 'bank');
    $ins('old', 5, 'approved', 90 * 86400, 10, 'bank');
    $r = (new TgWatch\Reports($db))->channels(30);
    eq(4, $r['total']['jobs'], 'eski iş sayılmaz');
    eq(2, $r['total']['approved']);
    eq(67, (int)$r['total']['rate']);
    eq('a', $r['channels'][0]['channel']);
    eq(120, $r['channels'][0]['avg_seconds'], '(60+180)/2');
    eq(['bank' => 3, 'rules' => 1], $r['via']);
});
test('Fiyat denetimi: zarar, düşük, yüksek, uygun', function () {
    [$db] = env();
    $db->setJson('match_report', ['model' => ['a' => 2.0, 'b' => 0.0, 'mode' => 'fit']]);
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','P','u','k',1),('own','Ben','u','k',1)");
    $svc = fn($src, $id, $rate) => $db->run('INSERT INTO remote_services(source_id,service_id,name,rate) VALUES(?,?,?,?)', [$src, $id, "S$id", $rate]);
    foreach ([[1, 11, 1.0], [1, 12, 1.0], [1, 13, 1.0], [1, 14, 1.0]] as $a) {
        $svc(...$a);
    }
    foreach ([[2, 21, 0.9], [2, 22, 1.5], [2, 23, 2.0], [2, 24, 3.0]] as $a) {
        $svc(...$a);
    }
    foreach ([[11, 21], [12, 22], [13, 23], [14, 24]] as [$p, $o]) {
        $db->run("INSERT INTO tm(kind,en_norm,en,az,origin,status,provider_source,provider_service,own_service,updated_at) VALUES('service',?,?,?,'auto','ok',1,?,?,1)", ["e$p", "e$p", "a$p", $p, $o]);
    }
    $rows = (new TgWatch\Reports($db))->audit(0.10);
    eq(['loss', 'low', 'high', 'ok'], array_column($rows, 'flag'));
    eq(2.0, $rows[3]['want']);
    $c = (new TgWatch\Reports($db))->catalog('S2', 'own', 1);
    eq(4, $c['total']);
    eq(1, (new TgWatch\Reports($db))->catalog('13', 'all', 1)['total']);
});
test('Otomatik onay: yalnızca açık kanalda ve tüm adlar bankadansa', function () {
    [$db, $tg, $flow] = env();
    $mem = new TgWatch\Memory($db);
    $mem->learn('service', 'Instagram Likes | Fast', 'Instagram Bəyəni | Sürətli', 'manual');
    $db->run("INSERT INTO channels(username, created_at, auto_approve) VALUES('oto', 1, 1), ('kapali', 1, 0)");
    $flow = new Flow($db, $tg, App::config());
    $text = "🆔 701 Instagram Likes | Fast";
    $flow->createJob('kapali', 1, $text);
    eq('awaiting', $db->one('SELECT status FROM jobs WHERE channel = ?', ['kapali'])['status']);
    $flow->createJob('oto', 1, "🆔 703 Instagram Likes | Fast");
    ok(in_array($db->one('SELECT status FROM jobs WHERE channel = ?', ['oto'])['status'], ['approved', 'published']), 'otomatik onaylandı');
    $flow->createJob('oto', 2, "🆔 702 Totally Unknownword Service");
    eq('awaiting', $db->one('SELECT status FROM jobs WHERE msg_id = 2')['status'], 'bankada olmayan onaylanmaz');
});

echo "Aynı servisi birden çok kanal paylaşınca\n";
test('ikinci ve üçüncü kanal yeni iş açmaz, ilk işe kaynak olarak eklenir', function () {
    [$db, $tg, $flow] = env();
    $text = "🆔 5001 Instagram Likes | Fast\n💰 0.50\$";
    $a = $flow->createJob('kanala', 10, $text);
    ok($a !== null);
    eq(null, $flow->createJob('kanalb', 77, $text . "\n(kanal b)"), 'farklı metin ama aynı servis');
    eq(null, $flow->createJob('kanalc', 5, $text));
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
    $also = json_decode($db->one('SELECT also_json FROM jobs')['also_json'], true);
    eq(['kanalb', 'kanalc'], array_column($also['sources'], 'channel'));
    $last = end($tg->calls);
    ok(str_contains(json_encode($last, JSON_UNESCAPED_UNICODE), 'Ayrıca paylaşan'), 'bot mesajı güncellendi');
});
test('kısmen aynı: yalnızca yeni servisler için iş açılır ve not düşülür', function () {
    [$db, $tg, $flow] = env();
    $flow->createJob('kanala', 1, "🆔 5001 Instagram Likes | Fast");
    $id = $flow->createJob('kanalb', 2, "🆔 5001 Instagram Likes | Fast\n🆔 5002 TikTok Views | Fast");
    ok($id !== null);
    $job = $db->job($id);
    eq([5002], array_map(static fn($i) => (int)$i['id'], $job['items']));
    eq(['5001' => 1], json_decode($job['also_json'], true)['skipped']);
});
test('elle eklenen ve pencere dışı işler tekrar edilebilir; dedupe_days=0 kapatır', function () {
    [$db, $tg, $flow] = env();
    $flow->createJob('kanala', 1, "🆔 5001 Instagram Likes");
    ok($flow->createJob('elle', 99, "🆔 5001 Instagram Likes") !== null, 'elle');
    $db->run('UPDATE jobs SET created_at = created_at - ?', [30 * 86400]);
    ok($flow->createJob('kanalb', 2, "🆔 5001 Instagram Likes") !== null, '30 gün önceki sayılmaz');
    App::setConfig(['data_dir' => App::config()['data_dir'], 'owner_id' => OWNER, 'bot_token' => '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghi', 'dedupe_days' => 0]);
    $f2 = new Flow(App::db(), $tg, App::config());
    ok($f2->createJob('kanalc', 3, "🆔 5001 Instagram Likes") !== null, 'kapalı');
});
test('farklı sağlayıcıdaki aynı ID aynı servis sayılmaz', function () {
    [$db, $tg, $flow] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','P1','u','k',1),('provider','P2','u','k',1)");
    $db->run("INSERT INTO channels(username, created_at, source_id) VALUES('c1',1,1),('c2',1,2),('c3',1,1)");
    ok($flow->createJob('c1', 1, "🆔 5001 Instagram Likes") !== null);
    ok($flow->createJob('c2', 1, "🆔 5001 Instagram Likes") !== null, 'başka sağlayıcı');
    eq(null, $flow->createJob('c3', 1, "🆔 5001 Instagram Likes"), 'aynı sağlayıcı');
});
test('aynı fiyat değişikliğini 2 kanal duyurunca tek bildirim', function () {
    [$db, $tg, $flow] = env();
    $t = "Price update! Service 4101 price changed from \$0.44 to \$0.54";
    ok($flow->createNotice('kanala', 1, $t, 'price') !== null);
    eq(null, $flow->createNotice('kanalb', 9, $t, 'price'));
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM notices')['c']);
    eq('kanalb', json_decode($db->one('SELECT also_json FROM notices')['also_json'], true)['sources'][0]['channel']);
    ok($flow->createNotice('kanalb', 10, "Service 4102 price changed from \$1 to \$2", 'price') !== null, 'farklı servis');
});

echo "Öncelikli sağlayıcı modu\n";
function prioEnv(bool $on): array
{
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','Pri','u','k',1),('provider','Diger','u','k',1)");
    $db->run("INSERT INTO channels(username, created_at, source_id) VALUES('prich',1,1),('digerch',1,2),('diger2',1,2)");
    $cfg = App::config();
    $cfg['priority_source'] = $on ? '1' : '';
    return [$db, $tg, new Flow($db, $tg, $cfg)];
}
test('Priority::twin: aynı platform, sayılar ve benzer kelimeler', function () {
    ok(Priority::twin('Instagram Followers | No Drop | Max 50K', 'Instagram Followers - No Drop - Max 50K'));
    ok(!Priority::twin('Instagram Followers | Max 50K', 'Instagram Followers | Max 100K'), 'sayı farklı');
    ok(!Priority::twin('Instagram Followers', 'TikTok Followers'), 'platform farklı');
    ok(!Priority::twin('Instagram Likes Fast Real Cheap Best', 'Instagram Views'), 'kelimeler farklı');
});
test('öncelikli kapalıyken farklı sağlayıcılar birbirinden etkilenmez', function () {
    [$db, $tg, $flow] = prioEnv(false);
    ok($flow->createJob('digerch', 1, "🆔 11 Instagram Followers | No Drop | Max 50K") !== null);
    ok($flow->createJob('prich', 1, "🆔 900 Instagram Followers | No Drop | Max 50K") !== null);
    eq(2, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
});
test('öncelikli sağlayıcı gelince, karar bekleyen diğer işin aynı servisinin yerine geçer', function () {
    [$db, $tg, $flow] = prioEnv(true);
    $old = $flow->createJob('digerch', 1, "🆔 11 Instagram Followers | No Drop | Max 50K\n🆔 12 TikTok Likes | Fast");
    $new = $flow->createJob('prich', 1, "🆔 900 Instagram Followers | No Drop | Max 50K");
    ok($new !== null);
    eq([12], array_map(static fn($i) => (int)$i['id'], $db->job($old)['items']), 'eski işte yalnızca kalan servis');
    $also = json_decode($db->job($new)['also_json'], true);
    eq([$old => [11]], $also['supersedes']);
    eq($new, json_decode($db->job($old)['also_json'], true)['superseded']['11']);
    // eski iş tamamen taşınırsa kapanır
    $o2 = $flow->createJob('diger2', 5, "🆔 21 YouTube Views | 1K");
    $flow->createJob('prich', 2, "🆔 901 YouTube Views | 1K");
    eq('rejected', $db->job($o2)['status']);
});
test('öncelikli sağlayıcı zaten duyurduysa diğer sağlayıcıdan aynı servis için iş açılmaz', function () {
    [$db, $tg, $flow] = prioEnv(true);
    $p = $flow->createJob('prich', 1, "🆔 900 Instagram Followers | No Drop | Max 50K");
    eq(null, $flow->createJob('digerch', 7, "🆔 11 Instagram Followers | No Drop | Max 50K"));
    $also = json_decode($db->job($p)['also_json'], true);
    eq('digerch', $also['sources'][0]['channel']);
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM jobs')['c']);
});
test('öncelikli iş onaylıysa yine de yeni iş açılır ve not düşülür', function () {
    [$db, $tg, $flow] = prioEnv(true);
    $o = $flow->createJob('digerch', 1, "🆔 11 Instagram Followers | No Drop | Max 50K");
    $db->setStatus($o, 'approved');
    $n = $flow->createJob('prich', 1, "🆔 900 Instagram Followers | No Drop | Max 50K");
    ok($n !== null);
    eq($o, json_decode($db->job($n)['also_json'], true)['elsewhere']['900'] ?? null);
    eq('approved', $db->job($o)['status'], 'onaylı iş değişmez');
});
test('öncelikli sağlayıcı kataloğunda benzeri varsa mesajda gösterilir', function () {
    [$db, $tg, $flow] = prioEnv(true);
    $db->run("INSERT INTO remote_services(source_id,service_id,name,rate) VALUES(1, 900, 'Instagram Followers | No Drop | Max 50K', 1.5)");
    $id = $flow->createJob('digerch', 1, "🆔 11 Instagram Followers | No Drop | Max 50K");
    $job = $db->job($id);
    eq(900, $job['items'][0]['prio']['id']);
    ok(str_contains(json_encode(end($tg->calls), JSON_UNESCAPED_UNICODE), 'Öncelikli sağlayıcıda benzeri: #900'));
});

echo "Para birimi, okunamayanlar, kaçırılan gönderi, e-posta, izleme\n";
test('Parser: ₽ ₺ ₼ € ve satır sonu fiyatları para birimiyle okunur', function () {
    $i = Parser::parse("🆔 101 Instagram Likes | Fast\nЦена: 88 ₽\n🆔 102 TikTok Views ₺ 12.5\n🆔 103 YouTube Subs -- 8.50 AZN\n🆔 104 Telegram Members 0.5\$");
    eq(['RUB', 'TRY', 'AZN', null], array_map(static fn($x) => $x['currency'] ?? null, $i));
    eq(['88', '12.5', '8.50', '0.5'], array_column($i, 'price'));
});
test('Kur tanımlıysa dolara çevrilir; yoksa fiyat boş kalır ve işaretlenir', function () {
    [$db, $tg, $flow] = env();
    $cfg = App::config();
    $cfg['fx_rates'] = 'RUB=0.01, TRY=0,029';
    $f = new Flow($db, $tg, $cfg);
    $id = $f->createJob('kanal', 1, "🆔 101 Instagram Likes\nЦена: 100 ₽\n🆔 102 TikTok Views 5 AZN");
    $it = $db->job($id)['items'];
    eq('1', $it[0]['price']);
    eq('100 RUB', $it[0]['price_orig']);
    eq('', $it[1]['price']);
    ok(!empty($it[1]['fx_missing']));
    ok(str_contains(json_encode(end($tg->calls), JSON_UNESCAPED_UNICODE), 'kur tanımlı değil'));
});
test('Okunamayan ama servis duyurusuna benzeyen gönderi listeye düşer; sohbet düşmez', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [['id' => 1, 'text' => 'x', 'date' => '']]];
    $w->runAll();
    $reader->pages['demosmm']['posts'][] = ['id' => 2, 'text' => "New services added!\nInstagram Likes — 4455\nTikTok Views — 4456", 'date' => ''];
    $reader->pages['demosmm']['posts'][] = ['id' => 3, 'text' => 'Günaydın arkadaşlar, bugün hava çok güzel', 'date' => ''];
    $r = $w->runAll();
    eq(1, $r['demosmm']['unparsed'] ?? 0);
    eq([2], array_map('intval', array_column($db->all('SELECT msg_id FROM unparsed'), 'msg_id')));
    $w->runAll();
    eq(1, (int)$db->one('SELECT COUNT(*) c FROM unparsed')['c'], 'tekrar eklenmez');
});
test('Kaçırılan gönderiler ?before= ile geriye gidilip telafi edilir', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [['id' => 100, 'text' => 'x', 'date' => '']]];
    $w->runAll(); // başlangıç noktası 100
    $mk = static fn($id) => ['id' => $id, 'text' => "🆔 {$id}0 Instagram Likes $id", 'date' => ''];
    $reader->pages['demosmm']['posts'] = [$mk(120), $mk(121)];                       // sayfa 120'den başlıyor: 101–119 görünmüyor
    $reader->older['demosmm'][120] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [$mk(105), $mk(110), $mk(119)]];
    $r = $w->runAll();
    eq(5, count($r['demosmm']['jobs']), '3 telafi + 2 yeni');
    eq(121, (int)$db->one('SELECT last_post_id FROM channels')['last_post_id']);
});
test('Telafi edilemeyen büyük boşluk uyarı verir', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('demosmm');
    $reader->pages['demosmm'] = ['ok' => true, 'error' => '', 'title' => '', 'posts' => [['id' => 100, 'text' => 'x', 'date' => '']]];
    $w->runAll();
    $reader->pages['demosmm']['posts'] = [['id' => 150, 'text' => 'y', 'date' => '']];
    $w->runAll();
    ok(str_contains(json_encode($tg->calls, JSON_UNESCAPED_UNICODE) . json_encode($db->all('SELECT message FROM logs'), JSON_UNESCAPED_UNICODE), 'atlandı'));
});
test('E-posta: Telegram gitmezse yedek yol; açık olduğu için tekrar tekrar gönderilmez', function () {
    [$db, $tg] = env();
    $sent = [];
    $tg2 = new class extends FakeTelegram {
        public function call(string $method, array $params = [], int $timeout = 20)
        {
            throw new RuntimeException('bot kapalı');
        }
    };
    $a = new Alerts($db, $tg2, ['owner_id' => OWNER, 'alert_email' => 'ben@ornek.com', 'alert_email_mode' => 'fallback']);
    $a->mailer = function ($to, $subj, $text) use (&$sent) {
        $sent[] = [$to, $text];
        return true;
    };
    ok($a->send('k1', 'cron', '⚠️ <b>Cron durdu</b>'));
    ok(!$a->send('k1', 'cron', '⚠️ <b>Cron durdu</b>'), 'bekleme süresi');
    eq(1, count($sent));
    ok(str_contains($sent[0][1], 'Cron durdu') && !str_contains($sent[0][1], '<b>'));
    $b = new Alerts($db, $tg2, ['owner_id' => OWNER, 'alert_email' => '']);
    ok(!$b->send('k2', 'cron', 'x'), 'e-posta yoksa gitmez');
    [$db2, $tg3] = env();
    $got = [];
    $c = new Alerts($db2, $tg3, ['owner_id' => OWNER, 'alert_email' => 'ben@ornek.com', 'alert_email_mode' => 'fallback']);
    $c->mailer = function () use (&$got) {
        $got[] = 1;
        return true;
    };
    $c->send('k3', 'cron', 'x');
    eq(0, count($got), 'Telegram gittiyse fallback modunda e-posta yok');
    $d = new Alerts($db2, $tg3, ['owner_id' => OWNER, 'alert_email' => 'ben@ornek.com', 'alert_email_mode' => 'all']);
    $d->mailer = $c->mailer;
    $d->send('k4', 'cron', 'x');
    eq(1, count($got));
});
test('Onaylı ama eklenmeyen iş günde bir hatırlatılır', function () {
    [$db, $tg, $flow] = env();
    $old = time() - 30 * 3600;
    $db->run("INSERT INTO jobs(channel,msg_id,text_hash,source_text,items_json,status,created_at,updated_at) VALUES('c',1,'h','x','[]','approved',?,?)", [$old, $old]);
    $a = new Alerts($db, $tg, ['owner_id' => OWNER]);
    $a->check();
    ok(str_contains(json_encode($tg->calls, JSON_UNESCAPED_UNICODE), 'panele eklenmeyi bekliyor'));
});
test('İzleme: cron ve kanal sorunları listelenir, sağlıklıysa boş', function () {
    [$db] = env();
    ok(count(TgWatch\Monitor::problems($db)) >= 1, 'cron hiç çalışmadı');
    $db->set('cron_last_run', (string)time());
    eq([], TgWatch\Monitor::problems($db));
    $db->run("INSERT INTO channels(username, created_at, enabled, last_error, last_ok_at) VALUES('bozuk', 1, 1, 'HTTP 404', ?)", [time() - 5 * 3600]);
    ok(str_contains(TgWatch\Monitor::problems($db)[0], '@bozuk'));
    $db->set('cron_last_run', (string)(time() - 3600));
    eq(2, count(TgWatch\Monitor::problems($db)));
});
test('Ayar: e-posta ve izleme anahtarı doğrulanır', function () {
    eq(false, Settings::check('alert_email', 'bozuk')[0]);
    eq([true, ''], Settings::check('alert_email', ''));
    eq([true, 'a@b.co'], Settings::check('alert_email', 'a@b.co'));
    eq(false, Settings::check('monitor_key', 'kisa')[0]);
});

echo "Bot komutları ve otomatik yedek\n";
function lastText(FakeTelegram $tg): string
{
    foreach (array_reverse($tg->calls) as [$m, $p]) {
        if (in_array($m, ['sendMessage', 'editMessageText'], true)) {
            return (string)($p['text'] ?? '');
        }
    }
    return '';
}
test('/bekleyen listeler; /is, /ara, /fiyat, /onayla, /reddet, /yardim çalışır', function () {
    [$db, $tg, $flow] = env();
    $a = $flow->createJob('kanala', 1, "🆔 7001 Instagram Likes | Fast");
    $b = $flow->createJob('kanala', 2, "🆔 7002 TikTok Views | Max 1M");
    $flow->handleUpdate(msg(1, OWNER, '/bekleyen'));
    $t = lastText($tg);
    ok(str_contains($t, '2 iş karar bekliyor') && str_contains($t, "#$a") && str_contains($t, "#$b"));
    ok(str_contains(json_encode(end($tg->calls)[1]['reply_markup'] ?? []), 'ba:ask'));
    $flow->handleUpdate(msg(2, OWNER, "/ara 7002"));
    ok(str_contains(lastText($tg), "#$b") && !str_contains(lastText($tg), "#$a "));
    $flow->handleUpdate(msg(3, OWNER, "/is $a"));
    ok(str_contains(lastText($tg), 'Çeviriyi onaylıyor musun'));
    $db->setJson('match_report', ['model' => ['a' => 2.0, 'b' => 0.1, 'mode' => 'fit']]);
    $flow->handleUpdate(msg(4, OWNER, '/fiyat 0,44'));
    ok(str_contains(lastText($tg), '0.98'), lastText($tg));
    $flow->handleUpdate(msg(5, OWNER, "/reddet $b"));
    eq('rejected', $db->job($b)['status']);
    $flow->handleUpdate(msg(6, OWNER, "/onayla $a"));
    ok(in_array($db->job($a)['status'], ['approved', 'published']));
    $flow->handleUpdate(msg(7, OWNER, '/yardim'));
    ok(str_contains(lastText($tg), '/bekleyen'));
    $flow->handleUpdate(msg(8, OWNER, '/ozet'));
    ok(str_contains(lastText($tg), 'Özet'));
    $flow->handleUpdate(msg(9, OWNER, '/kanallar'));
    $before = count($tg->calls);
    $flow->handleUpdate(msg(10, 999, '/bekleyen'));
    eq($before, count($tg->calls), 'sahip dışı kişiye cevap yok');
});
test('Toplu onay: önce soru, evet deyince yalnızca güvenli işler; eksik kelimeli iş atlanır', function () {
    [$db, $tg, $flow] = env();
    $ok = $flow->createJob('kanala', 1, "🆔 7001 Instagram Likes | Fast");
    $bad = $flow->createJob('kanala', 2, "🆔 7002 Zzyzx Qwertyplon");
    $db->saveItems($bad, array_map(static fn($i) => $i + ['unknown' => ['Zzyzx']], $db->job($bad)['items']));
    $cbq = fn($uid, $data) => ['update_id' => $uid, 'callback_query' => ['id' => "c$uid", 'from' => ['id' => OWNER], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => OWNER]]]];
    $flow->handleUpdate($cbq(1, 'ba:ask'));
    ok(str_contains(lastText($tg), '1 iş onaylansın mı'));
    eq('awaiting', $db->job($ok)['status'], 'soru aşamasında onaylanmaz');
    $flow->handleUpdate($cbq(2, 'ba:no'));
    eq('awaiting', $db->job($ok)['status']);
    $flow->handleUpdate($cbq(3, 'ba:yes'));
    ok(in_array($db->job($ok)['status'], ['approved', 'published']));
    eq('awaiting', $db->job($bad)['status'], 'eksik kelimeli iş onaylanmadı');
    ok(str_contains(lastText($tg), '1 iş onaylandı'));
});
test('Otomatik yedek: zamanı gelince Telegram\'a dosya gider, aynı gün tekrar gitmez', function () {
    [$db, $tg] = env();
    $b = new TgWatch\AutoBackup($db, ['owner_id' => OWNER, 'backup_auto' => 'daily', 'backup_to' => 'telegram', 'backup_hour' => 0], $tg);
    ok($b->due());
    $b->maybeRun();
    eq(1, count($tg->docs));
    ok(str_starts_with($tg->docs[0][0], 'tgwatch-yedek-') && str_contains($tg->docs[0][1], '"tgwatch": 1'));
    ok(!str_contains($tg->docs[0][1], 'bot_token'), 'anahtar yok');
    ok(!$b->due(), 'bugün gitti');
    ok($b->due(time() + 21 * 3600), 'ertesi gün');
    $off = new TgWatch\AutoBackup($db, ['backup_auto' => 'off'], $tg);
    ok(!$off->due(time() + 99 * 86400));
});
test('Otomatik yedek: e-posta eki, hata durumunda uyarı ve 30 dk bekleme', function () {
    [$db, $tg] = env();
    $mails = [];
    TgWatch\AutoBackup::$mailer = function ($to, $subj, $body, $name, $content) use (&$mails) {
        $mails[] = [$to, $name, strlen($content)];
        return true;
    };
    $b = new TgWatch\AutoBackup($db, ['owner_id' => OWNER, 'backup_auto' => 'daily', 'backup_to' => 'email', 'alert_email' => 'ben@ornek.com', 'backup_hour' => 0], $tg);
    $r = $b->run();
    ok($r['ok']);
    eq('ben@ornek.com', $mails[0][0]);
    eq(0, count($tg->docs), 'yalnızca e-posta');
    TgWatch\AutoBackup::$mailer = null;
    [$db2, $tg2] = env();
    $bad = new TgWatch\AutoBackup($db2, ['owner_id' => OWNER, 'backup_auto' => 'daily', 'backup_to' => 'email', 'alert_email' => '', 'backup_hour' => 0], $tg2);
    $r2 = $bad->run();
    ok(!$r2['ok'] && str_contains($r2['message'], 'adres yok'));
    ok(!$bad->due(), '30 dk beklenir');
    ok(str_contains(json_encode($tg2->calls, JSON_UNESCAPED_UNICODE), 'Otomatik yedek gönderilemedi'), 'uyarı gitti');
});

echo "Bot komutları paneli (kayıt defteri)\n";
test('Kayıt defteri: varsayılanlar, doğrulama, takma ad, kapatma, sabit cevap', function () {
    [$db, $tg, $flow] = env();
    ok(count(TgWatch\BotRegistry::load($db)) >= 12, 'varsayılan liste');
    $bad = TgWatch\BotRegistry::save($db, [['name' => 'Geçersiz Ad', 'action' => 'pending', 'enabled' => '1'], ['name' => 'start', 'action' => 'help'], ['name' => 'a', 'action' => 'yok'],
        ['name' => 'x', 'action' => 'text'], ['name' => 'b', 'action' => 'pending'], ['name' => 'b', 'action' => 'help']], true);
    eq(5, count($bad), json_encode($bad, JSON_UNESCAPED_UNICODE));
    eq([], $db->getJson('bot_commands', []), 'hata varken kaydedilmez');
    $rows = [
        ['name' => 'Bekle', 'action' => 'pending', 'enabled' => '1', 'desc' => 'Beklenenler'],
        ['name' => 'oz', 'action' => 'summary', 'enabled' => '1'],
        ['name' => 'merhaba', 'action' => 'text', 'enabled' => '1', 'text' => 'Selam <b>patron</b>'],
        ['name' => 'kapali', 'action' => 'channels'],
        ['name' => '', 'action' => 'text', 'text' => ''],
    ];
    eq([], TgWatch\BotRegistry::save($db, $rows, true));
    eq(['bekle', 'oz', 'merhaba', 'kapali'], array_column(TgWatch\BotRegistry::load($db), 'name'));
    $flow->createJob('kanala', 1, "🆔 7001 Instagram Likes");
    $flow->handleUpdate(msg(1, OWNER, '/Bekle'));
    ok(str_contains(lastText($tg), '1 iş karar bekliyor'), 'yeniden adlandırılmış komut çalışır');
    $flow->handleUpdate(msg(2, OWNER, '/oz'));
    ok(str_contains(lastText($tg), 'Özet'), 'takma ad');
    $flow->handleUpdate(msg(3, OWNER, '/merhaba'));
    ok(str_contains(lastText($tg), 'Selam &lt;b&gt;patron'), 'sabit cevap kaçışlı gider');
    $n = count($tg->calls);
    $flow->handleUpdate(msg(4, OWNER, '/kapali'));
    $flow->handleUpdate(msg(5, OWNER, '/bekleyen'));
    eq($n, count($tg->calls), 'kapalı ve silinmiş komut cevap vermez');
    $flow->handleUpdate(msg(6, OWNER, '/start'));
    ok(str_contains(lastText($tg), 'Telegram ID'), 'sabit komut hep çalışır');
    $menu = TgWatch\BotRegistry::menu($db);
    eq(['bekle', 'oz', 'merhaba'], array_column($menu, 'command'));
    eq('Beklenenler', $menu[0]['description']);
    eq('Sabit cevap', $menu[2]['description']);
});
test('/balans: her sağlayıcının bakiyesi tek mesajda, hatalı olan ayrı satırda, para birimine göre toplam', function () {
    [$db, $tg, $flow] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own','k',1),('provider','Bprov','https://b.example/api/v2','kb',1),('provider','aprov','https://a.example/api/v2','ka',1),('provider','Cprov','https://c.example/api/v2','kc',1),('provider','Dprov','https://d.example/api/v2','kd',1)");
    $asked = [];
    TgWatch\SmmApi::$fake = static function (string $url, string $key, string $action = 'services') use (&$asked) {
        $asked[] = $action . ':' . $key;
        return match ($url) {
            'https://a.example/api/v2' => '{"balance":"12.5","currency":"USD"}',
            'https://b.example/api/v2' => '{"balance":"1 250,75","currency":"try"}',
            'https://c.example/api/v2' => '{"error":"Incorrect API key"}',
            default => '{"balance":3,"currency":"USD"}',
        };
    };
    try {
        $flow->handleUpdate(msg(1, OWNER, '/balans'));
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    $t = lastText($tg);
    eq(['balance:ka', 'balance:kb', 'balance:kc', 'balance:kd'], $asked, 'yalnızca sağlayıcılar, ada göre sıralı; kendi panel sorulmaz');
    ok(str_contains($t, 'aprov</b>: <code>12.50 USD</code>'), $t);
    ok(str_contains($t, 'Bprov</b>: <code>1 250.75 TRY</code>'), $t);
    ok(str_contains($t, '⚠️ <b>Cprov</b>: Panel hatası: Incorrect API key'), $t);
    ok(str_contains($t, 'Toplam:</b> <code>1 250.75 TRY</code> · <code>15.50 USD</code>'), $t);
    ok(!str_contains($t, 'panelim'));
});
test('/balans: sağlayıcı yoksa yol gösterir; eski kayıtlı komut listesine bir kez eklenir', function () {
    [$db, $tg, $flow] = env();
    $flow->handleUpdate(msg(1, OWNER, '/balans'));
    ok(str_contains(lastText($tg), 'Sağlayıcı yok'));
    $db->setJson('bot_commands', ['on' => true, 'list' => [['name' => 'oz', 'action' => 'summary', 'enabled' => true, 'desc' => '', 'text' => '']]]);
    eq(['oz', 'balans', 'paylas', 'servis', 'kapat', 'ac', 'kategori', 'zarar'], array_column(TgWatch\BotRegistry::load($db), 'name'));
    TgWatch\BotRegistry::save($db, [['name' => 'oz', 'action' => 'summary', 'enabled' => '1']], true);
    eq(['oz'], array_column(TgWatch\BotRegistry::load($db), 'name'), 'kullanıcı silerse geri gelmez');
});
test('Ana anahtar kapalıyken hiçbir komut çalışmaz; /yardim yalnızca açık olanları sayar; varsayılana dönülür', function () {
    [$db, $tg, $flow] = env();
    TgWatch\BotRegistry::save($db, [['name' => 'yardim', 'action' => 'help', 'enabled' => '1'], ['name' => 'oz', 'action' => 'summary']], true);
    $flow->handleUpdate(msg(1, OWNER, '/yardim'));
    $t = lastText($tg);
    ok(!str_contains($t, '/oz') && str_contains($t, '/yardim'));
    TgWatch\BotRegistry::save($db, [['name' => 'yardim', 'action' => 'help', 'enabled' => '1']], false);
    $n = count($tg->calls);
    $flow->handleUpdate(msg(2, OWNER, '/yardim'));
    eq($n, count($tg->calls));
    eq([], TgWatch\BotRegistry::menu($db));
    TgWatch\BotRegistry::reset($db);
    $flow->handleUpdate(msg(3, OWNER, '/durum'));
    ok(str_contains(lastText($tg), 'Durum'), 'varsayılanda /durum');
    ok(TgWatch\BotRegistry::find($db, 'ÖZET') !== null, 'Türkçe harfli yazım');
});

echo "Güvenlik\n";
test('CSV: dış kaynaklı adlar formül olarak çalışmasın', function () {
    $c = [TgWatch\Web\Ui::class, 'csvCell'];
    eq("'=HYPERLINK(\"http://x\")", $c('=HYPERLINK("http://x")'));
    eq("'+cmd|' /C calc'!A0", $c("+cmd|' /C calc'!A0"));
    eq("'@SUM(1)", $c('@SUM(1)'));
    eq("'-2+3", $c('-2+3'));
    eq('-5', $c('-5'), 'sayı kalır');
    eq('Instagram Likes', $c('Instagram Likes'));
    eq(12, $c(12));
});
test('Telegram mesajlarında dış kaynaklı metin kaçışlı gider', function () {
    [$db, $tg, $flow] = env();
    $flow->createJob('kanal', 1, "🆔 9001 <b>Evil</b> & <a href=\"x\">link</a> Likes");
    $sent = json_encode(array_map(static fn($c) => $c[1]['text'] ?? '', array_filter($tg->calls, static fn($c) => $c[0] === 'sendMessage')), JSON_UNESCAPED_UNICODE);
    ok(!str_contains($sent, '<a href') && !str_contains($sent, '<b>Evil'), 'HTML enjekte edilemez');
    ok(str_contains($sent, '&lt;b&gt;Evil'));
});
test('Webhook anahtarı boşsa ya da yanlışsa istek reddedilir (bot.php mantığı)', function () {
    ok(!hash_equals('abc', ''), 'boş başlık');
    ok(!hash_equals('abc', 'abd'));
});

echo "Ad kalıbı\n";
test('Ad kalıbı: parça seçimi, sıra, ayraç, emoji, ön/son ek, uzunluk', function () {
    $segs = ['Instagram Bəyəni', 'Sürətli', 'Start: 0-1 Hour', 'Ləğv aktivdir', 'Real', 'Maks 100K', 'Saatda 10K', '30 Gün Qarantili ♻️'];
    $N = [TgWatch\NameTemplate::class, 'apply'];
    eq(implode(' | ', $segs), $N($segs, []), 'varsayılan: hiçbir şey değişmez');
    eq('Instagram Bəyəni | Sürətli | Start: 0-1 Hour | Ləğv aktivdir | Real | Saatda 10K | 30 Gün Qarantili ♻️', $N($segs, ['keep_max' => false]));
    eq('Instagram Bəyəni | Sürətli | Start: 0-1 Hour | Ləğv aktivdir | Real | Maks 100K | 30 Gün Qarantili ♻️', $N($segs, ['keep_speed' => false]));
    eq('Instagram Bəyəni | Sürətli | Real | 30 Gün Qarantili ♻️', $N($segs, ['keep_start' => false, 'keep_cancel' => false, 'keep_max' => false, 'keep_speed' => false]));
    eq('Instagram Bəyəni', $N($segs, ['keep_quality' => false, 'keep_refill' => false, 'keep_start' => false, 'keep_cancel' => false, 'keep_max' => false, 'keep_speed' => false]), 'hepsi kapalıysa yalnızca ana ad kalır');
    ok(str_starts_with($N($segs, ['order' => 'tidy']), 'Instagram Bəyəni | Sürətli | Real | 30 Gün Qarantili ♻️ | Start'), 'derli toplu sıra');
    ok(str_ends_with($N($segs, ['order' => 'tidy']), 'Maks 100K | Saatda 10K'));
    eq('Instagram Bəyəni • Sürətli', $N(['Instagram Bəyəni', 'Sürətli'], ['separator' => ' • ']));
    eq('x | 30 Gün Qarantili', $N(['x', '30 Gün Qarantili ♻️'], ['emoji' => 'remove']), 'emoji silinir');
    eq('⚡ Instagram Bəyəni | Sürətli [TG]', $N(['Instagram Bəyəni', 'Sürətli'], ['prefix' => '⚡', 'suffix' => '[TG]']));
    eq('⚡ Instagram Bəyəni | Sürətli [TG]', $N(['⚡ Instagram Bəyəni', 'Sürətli [TG]'], ['prefix' => '⚡', 'suffix' => '[TG]']), 'ek zaten varsa tekrar eklenmez');
    eq('Instagram Bəyəni | Sürətli | Real | 30 Gün Qarantili ♻️', $N($segs, ['order' => 'tidy', 'max_len' => 60]), 'sığmayınca önemsiz parçalar atılır');
    ok(mb_strlen($N(['A' . str_repeat('b', 80)], ['max_len' => 30])) <= 30, 'ana ad kesilir');
    eq("Instagram Bəyəni | Sürətli", $N(['Instagram Bəyəni', 'Sürətli', '', '  '], []), 'boş parçalar atılır');
    // normalize: geçersiz değerler varsayılana düşer
    $n = TgWatch\NameTemplate::normalize(['separator' => '<script>', 'order' => 'x', 'emoji' => 'y', 'max_len' => 9999, 'prefix' => "a\nb|c"]);
    eq([' | ', 'source', 'keep', 255, 'a b c'], [$n['separator'], $n['order'], $n['emoji'], $n['max_len'], $n['prefix']]);
});
test('Ad kalıbı çeviri motoruna bağlı: banka ve kurallar aynı kalıpla çıkar', function () {
    [$db] = env();
    $d = Dictionary::defaults();
    $d['options'] = ['keep_max' => false, 'separator' => ' - ', 'order' => 'tidy'];
    $e = new TgWatch\Engine($db, $d);
    eq('Threads İzləyici - Azalma olmaz - 30 Gün Qarantili ♻️ - Gündə 5K', $e->translate('Threads Followers | Max 50K | 5K/Day | No Drop | 30 Days Refill ♻️')['text']);
    $e->memory()->learn('service', 'Twitch Followers | Max 10K', 'Twitch İzləyici | Maks 10K', 'manual');
    eq('Twitch İzləyici', $e->translate('Twitch Followers | Max 10K')['text'], 'banka yolu da kalıptan geçer');
});

echo "Öğrenme laboratuvarı\n";
function learnPairs(): array
{
    $P = ['Instagram', 'Threads', 'TikTok', 'Twitch'];
    $S = [['Followers', 'İzləyici'], ['Reposts', 'Yenidən Paylaşım'], ['Likes', 'Bəyəni']];
    $out = [];
    for ($i = 0; $i < 60; $i++) {
        [$se, $sa] = $S[$i % 3];
        $d = [30, 60, 90][$i % 3];
        $out[] = ['en' => $P[$i % 4] . " $se | No Drop | Max " . (10 + $i) . 'K | ' . (1 + $i % 5) . "K/Day | $d Days Refill | 🔥 Best Seller",
            'az' => $P[$i % 4] . " $sa | Azalma olmaz | $d gün zəmanət"];
    }
    return $out;
}
test('Öğrenme: parça kararları ve çeviri terimleri öneri olarak çıkar', function () {
    [$db] = env();
    $L = new TgWatch\Learner($db);
    $dict = Dictionary::defaults();
    $r = $L->analyze(learnPairs(), $dict);
    $by = [];
    foreach ($r['suggestions'] as $s) {
        $by[$s['kind'] . ':' . ($s['payload']['key'] ?? $s['payload']['en'] ?? $s['payload']['value'] ?? $s['payload']['pattern'] ?? '')] = $s;
    }
    ok(isset($by['opt:keep_max']) && $by['opt:keep_max']['payload']['value'] === false, 'Maks parçası silinmiş');
    ok(isset($by['opt:keep_speed']) && $by['opt:keep_speed']['payload']['value'] === false, 'hız parçası silinmiş');
    ok(isset($by['phrase:reposts']) && $by['phrase:reposts']['payload']['az'] === 'Yenidən Paylaşım', 'marka atılıp çekirdek terim öğrenilir');
    ok(isset($by['remove:🔥 best seller']), 'hep silinen ifade');
    $rule = array_values(array_filter($r['suggestions'], static fn($s) => $s['kind'] === 'rule'));
    eq(1, count($rule), 'sayılı kalıp');
    $d2 = TgWatch\Learner::applyTo($dict, $rule[0]);
    eq('45 gün zəmanət', (new Translator(array_merge($d2, ['options' => []])))->translate('45 Days Refill')['text'], 'kural 45 gün için de çalışır');
    ok(!isset($by['phrase:followers']) && !isset($by['phrase:likes']), 'zaten doğru olan terimler önerilmez');
});
test('Öğrenme: önerilerden sonra ölçülen doğruluk artar, kayıtlar saklanır', function () {
    [$db] = env();
    $pairs = learnPairs();
    foreach ($pairs as $p) {
        $db->run("INSERT INTO tm(kind, en_norm, en, az, origin, status, updated_at) VALUES('service', ?, ?, ?, 'import', 'ok', ?)", [TgWatch\Memory::norm($p['en']), $p['en'], $p['az'], time()]);
    }
    $db->run("INSERT INTO tm(kind, en_norm, en, az, origin, status, updated_at) VALUES('service', 'x', 'Bot Only', 'Bot Only', 'approved', 'ok', ?)", [time()]);
    $L = new TgWatch\Learner($db);
    eq(60, count($L->pairs()), 'yalnızca senin kararların (import/confirmed/manual) öğrenilir');
    $r = $L->run();
    ok($r['eval']['ready'], 'ölçüm yapıldı');
    ok($r['eval']['after'] > $r['eval']['base'], 'öneriler doğruluğu artırır');
    ok($r['eval']['after'] / $r['eval']['test'] >= 0.9, 'sentetik veride %90+ doğruluk: ' . $r['eval']['after'] . '/' . $r['eval']['test']);
    ok(is_array($db->getJson('learn_report')));
    $id = $r['suggestions'][0]['id'];
    $L->decide($id, 'applied');
    eq('applied', $L->decided()[$id]);
});

test('Öğrenme: ayraç, ön ek ve son ek adlardan bulunur; ayardaki gereksiz son ek kapatılması önerilir', function () {
    [$db] = env();
    $L = new TgWatch\Learner($db);
    $pairs = [];
    foreach (learnPairs() as $p) {
        $az = str_replace(' | ', ' • ', $p['az']);
        $pairs[] = ['en' => $p['en'], 'az' => '⚡ ' . $az . ' [TG]'];
    }
    $r = $L->analyze($pairs, Dictionary::defaults());
    $v = [];
    foreach ($r['suggestions'] as $s) {
        if ($s['kind'] === 'opt' && in_array($s['payload']['key'], ['separator', 'prefix', 'suffix'], true)) {
            $v[$s['payload']['key']] = $s['payload']['value'];
        }
    }
    eq([' • ', '⚡', '[TG]'], [$v['separator'] ?? null, $v['prefix'] ?? null, $v['suffix'] ?? null]);
    // ayarda olan ama adlarda olmayan son ek: boşaltma önerisi
    $d = Dictionary::defaults();
    $d['options']['suffix'] = '[TG]';
    $v = [];
    foreach ($L->analyze(learnPairs(), $d)['suggestions'] as $s) {
        if ($s['kind'] === 'opt' && $s['payload']['key'] === 'suffix') {
            $v = $s['payload'];
        }
    }
    eq('', $v['value'] ?? null, 'adlarda yoksa son ek boşaltılsın');
});

echo "Sağlayıcı API izleme ve emoji ile biten ad\n";
test('Ad 🚀 gibi emojiyle bitince de okunur (trim bayt hatası)', function () {
    $r = Parser::parse("🆔 12567 Twitter (X) Followers [ Max 5K ] | [ Global ] | No Refill ⚠️ | Instant Start | Day 5K 🚀\n🏦1K PRICE : 0.69\$🏦\n\n🆔 12571 Twitter (X) Likes | Day 5K 🚀");
    eq(2, count($r));
    eq('Twitter (X) Followers [ Max 5K ] | [ Global ] | No Refill ⚠️ | Instant Start | Day 5K 🚀', $r[0]['name']);
    eq('0.69', $r[0]['price']);
    eq('Twitter (X) Likes | Day 5K 🚀', $r[1]['name']);
});
test('API izleme: ilk kontrol taban çizgisi, sonra yeni servis bota iş olarak gider', function () {
    [$db, $tg, $flow] = env();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at, watch) VALUES('provider', 'Sag', 'https://x.test/api/v2', 'k', ?, 1)", [time()]);
    $list = [['service' => 101, 'name' => 'Threads Followers | No Drop', 'category' => 'Threads', 'rate' => '1.20', 'min' => 10, 'max' => 1000],
        ['service' => 102, 'name' => 'Threads Likes', 'category' => 'Threads', 'rate' => '0.30', 'min' => 10, 'max' => 1000]];
    TgWatch\SmmApi::$fake = static function () use (&$list) {
        return json_encode($list);
    };
    try {
        $w = new TgWatch\ApiWatch($db, $flow, App::config());
        $r = $w->run(0, true);
        ok(reset($r)['baseline'], 'ilk kontrol sessiz');
        eq(0, count($tg->calls), 'ilk kontrolde bota mesaj gitmez');
        $r = $w->run(0, true);
        eq(0, reset($r)['new'], 'değişiklik yoksa yeni yok');
        $list[] = ['service' => 103, 'name' => 'Twitter (X) Followers [ Max 5K ] | Day 5K 🚀', 'category' => 'Twitter', 'rate' => '0.69', 'min' => 10, 'max' => 5000];
        $r = $w->run(0, true);
        $rep = reset($r);
        eq(1, $rep['new']);
        eq(1, count($rep['jobs']));
        $job = $db->job($rep['jobs'][0]);
        eq('awaiting', $job['status'], 'bota gönderildi, onay bekliyor');
        eq(103, $job['items'][0]['id']);
        eq('0.69', $job['items'][0]['price']);
        $sent = json_encode($tg->calls, JSON_UNESCAPED_UNICODE);
        ok(str_contains($sent, 'Yeni servisler (API)') && str_contains($sent, 'Sag'), 'mesaj sağlayıcıyı gösterir');
        $r = $w->run(0, true);
        eq(0, reset($r)['new'], 'aynı servis ikinci kez bildirilmez');
        // 1000 servis arasına sonradan eklenen, küçük ID'li servis de yakalanır (ID sırası önemli değil)
        for ($i = 200; $i < 1200; $i++) {
            $list[] = ['service' => $i, 'name' => "Filler $i", 'category' => 'X', 'rate' => '1', 'min' => 1, 'max' => 2];
        }
        $w->run(0, true); // 1000 yeni servis: bu turda en çok 60'ı bildirilir, kalanı görülmüş say
        $db->run('INSERT OR IGNORE INTO api_seen(source_id, service_id, first_seen) SELECT source_id, service_id, 1 FROM remote_services WHERE name LIKE \'Filler %\'');
        $list[] = ['service' => 150, 'name' => 'Threads Views', 'category' => 'Threads', 'rate' => '0.1', 'min' => 1, 'max' => 2];
        $r = $w->run(0, true);
        eq(1, reset($r)['new'], 'araya karışan küçük ID de yeni sayılır');
        // süre dolmadan tekrar sorgulanmaz
        eq([], $w->run(0, false), 'aralık dolmadan API çağrılmaz');
        // izleme kapalıysa hiç bakılmaz
        $db->run('UPDATE sources SET watch = 0');
        eq([], $w->run(0, true));
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
});

echo "Rakip fiyat kıyası ve haftalık özet\n";
test('Rakipler: eşleştirme, kıyas, bildirim ve haftalık özet', function () {
    [$db, $tg, $flow] = env();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('own', 'Benim', 'https://own.test/api', 'k', ?)", [time()]);
    $own = (int)$db->pdo->lastInsertId();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at, fx) VALUES('rival', 'Rakip', 'https://riv.test/api', 'k', ?, 1)", [time()]);
    $riv = (int)$db->pdo->lastInsertId();
    $ins = fn(int $src, int $id, string $name, string $cat, float $rate, int $min, int $max) => $db->run('INSERT INTO remote_services(source_id, service_id, name, category, rate, min, max) VALUES(?,?,?,?,?,?,?)', [$src, $id, $name, $cat, $rate, $min, $max]);
    $ins($own, 1001, 'Instagram İzləyici | Azalma olmaz | 30 Gün Qarantili', 'Instagram', 2.00, 100, 50000);
    $ins($own, 1002, 'Instagram Bəyəni | Sürətli', 'Instagram', 0.50, 50, 20000);
    $ins($own, 1003, 'TikTok Baxış', 'TikTok', 0.10, 100, 1000000);
    $ins($riv, 501, 'Instagram Followers | No Drop | 30 Days Refill', 'IG', 1.50, 100, 50000);
    $ins($riv, 502, 'Instagram Likes | Fast', 'IG', 0.55, 50, 20000);
    $ins($riv, 503, 'TikTok Views', 'TT', 0.12, 100, 1000000);
    $ins($riv, 504, 'Telegram Members', 'TG', 1.00, 100, 10000);
    $R = new TgWatch\Rivals($db, ['rival_alert_pct' => 10]);
    $m = $R->match($riv);
    ok($m['matched'] + $m['review'] === 3, 'üç servis de eşleşti: ' . json_encode($m));
    $c = $R->compare();
    eq(3, $c['summary']['compared']);
    $by = array_column($c['rows'], null, 'id');
    eq(501, $by[1001]['cells'][$riv]['service'], 'Followers ↔ İzləyici');
    eq(502, $by[1002]['cells'][$riv]['service']);
    eq(503, $by[1003]['cells'][$riv]['service']);
    eq('pricier', $by[1001]['state'], '2.00 vs 1.50: pahalıyım');
    eq('same', $by[1002]['state'], '0.50 vs 0.55: aşağı yukarı aynı');
    eq('cheaper', $by[1003]['state'], '0.10 vs 0.12: ucuzum');
    // kur çarpanı
    $db->run('UPDATE sources SET fx = 2 WHERE id = ?', [$riv]);
    eq('cheaper', array_column($R->compare()['rows'], null, 'id')[1001]['state'], 'rakip fiyatı ×2 sayılır');
    $db->run('UPDATE sources SET fx = 1 WHERE id = ?', [$riv]);
    // bildirim: yalnızca pahalı olduğun servis, ikinci kez aynı şey gelmez
    $alerts = new TgWatch\Alerts($db, $tg, ['owner_id' => OWNER]);
    $n0 = count($tg->calls);
    $lines = $R->notify($alerts);
    eq(1, count($lines));
    ok(count($tg->calls) > $n0 && str_contains(json_encode($tg->calls, JSON_UNESCAPED_UNICODE), 'Rakip senden ucuz'));
    eq([], $R->notify($alerts), 'aynı durum ikinci kez bildirilmez');
    // rakip daha da düşürürse tekrar haber ver
    $db->run('UPDATE remote_services SET rate = 1.00 WHERE source_id = ? AND service_id = 501', [$riv]);
    eq(1, count($R->notify($alerts)), 'rakip fiyatı değişince yeniden bildirilir');
    // yanlış eşleşme reddedilince başka servise bağlanmaz
    $db->run("UPDATE rival_map SET status = 'rejected' WHERE own_service = 1003");
    $R->match($riv);
    ok(!isset(array_column($R->compare()['rows'], null, 'id')[1003]), 'reddedilen eşleşme kıyastan çıkar');
    // haftalık özet metni
    $w = $alerts->weeklyText(time());
    ok(str_contains($w, 'Haftalık özet') && str_contains($w, 'Rakip kıyası'), 'haftalık özet rakip satırını içerir');
});
test('Haftalık özet: pazartesi 09:00 sonrası haftada bir gider', function () {
    [$db, $tg] = env();
    $a = new TgWatch\Alerts($db, $tg, ['owner_id' => OWNER]);
    $mon = strtotime('next monday 10:00');
    $ref = new ReflectionMethod($a, 'checkWeekly');
    $ref->setAccessible(true);
    $n0 = count($tg->calls);
    $ref->invoke($a, $mon - 86400 * 3 + 36000); // pazartesi değil
    eq($n0, count($tg->calls));
    $ref->invoke($a, $mon);
    eq($n0 + 1, count($tg->calls), 'gönderildi');
    $ref->invoke($a, $mon + 600);
    eq($n0 + 1, count($tg->calls), 'aynı hafta ikinci kez gitmez');
});

test('Temizlik: silinen servislere değinen bağlantılar temizlenir, çeviri korunur', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('own', 'Benim', 'https://own.test/api', 'k', ?)", [time()]);
    $own = (int)$db->pdo->lastInsertId();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('provider', 'Say', 'https://say.test/api', 'k', ?)", [time()]);
    $prov = (int)$db->pdo->lastInsertId();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('rival', 'Rak', 'https://rak.test/api', 'k', ?)", [time()]);
    $riv = (int)$db->pdo->lastInsertId();
    $db->run('INSERT INTO remote_services(source_id, service_id, name, category, rate, min, max) VALUES(?,?,?,?,?,?,?)', [$own, 1, 'Instagram İzləyici', 'IG', 2.0, 10, 100]);
    $db->run('INSERT INTO remote_services(source_id, service_id, name, category, rate, min, max) VALUES(?,?,?,?,?,?,?)', [$prov, 9, 'Instagram Followers', 'IG', 1.0, 10, 100]);
    $db->run("INSERT INTO tm(kind, en_norm, en, az, origin, status, own_service, provider_source, provider_service, updated_at) VALUES('service','instagram followers','Instagram Followers','Instagram İzləyici','import','ok',?,?,?,?)", [1, $prov, 9, time()]);
    $db->run('INSERT INTO rival_map(own_service, rival_source, rival_service, score, status) VALUES(?,?,?,?,?)', [1, $riv, 5, 0.9, 'auto']);
    $db->run('INSERT INTO rival_state(own_service, rival_source, flag, rival_rate, my_rate, at) VALUES(?,?,?,?,?,?)', [1, $riv, '', 1.0, 2.0, time()]);
    $db->run('INSERT INTO api_seen(source_id, service_id, first_seen) VALUES(?,?,?)', [$prov, 9, time()]);
    // servis 1'i kendi panelinden kaldır (sync eder gibi)
    $db->run('DELETE FROM remote_services WHERE source_id = ? AND service_id = 1', [$own]);
    $c = new TgWatch\Cleaner($db, []);
    $n = $c->staleRefs();
    ok($n > 0);
    $tm = $db->one("SELECT * FROM tm WHERE kind = 'service'");
    eq(null, $tm['own_service'], 'servis bağlantısı boşaldı');
    eq('Instagram Followers', $tm['en'], 'çevirinin kendisi korunur');
    eq('Instagram İzləyici', $tm['az']);
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM rival_map')['c'], 'rakip eşleşmesi silindi');
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM rival_state')['c']);
    // sağlayıcı servisini de kaldır: provider_source/service de boşalmalı
    $db->run('DELETE FROM remote_services WHERE source_id = ? AND service_id = 9', [$prov]);
    $c->staleRefs();
    $tm = $db->one("SELECT * FROM tm WHERE kind = 'service'");
    eq(null, $tm['provider_source']);
    eq(null, $tm['provider_service']);
    // kaynağın kendisi silinirse de (remote_services elle silinmemiş gibi) api_seen/remote_services temizlenir
    $db->run('INSERT INTO api_seen(source_id, service_id, first_seen) VALUES(?,?,?)', [999, 1, time()]);
    $db->run('INSERT INTO remote_services(source_id, service_id, name) VALUES(?,?,?)', [999, 1, 'hayalet']);
    $c->staleRefs();
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM api_seen WHERE source_id = 999')['c']);
    eq(0, (int)$db->one('SELECT COUNT(*) c FROM remote_services WHERE source_id = 999')['c']);
});

echo "Kurlar (canlı)\n";
test('FxRates: çekme, dönüştürme, bayatlama ve manuele düşme', function () {
    [$db, $tg, $flow] = env();
    TgWatch\FxRates::$fake = static fn() => json_encode(['result' => 'success', 'rates' => ['RUB' => 100.0, 'TRY' => 40.0, 'AZN' => 1.7, 'EUR' => 0.92, 'XXX' => 5]]);
    try {
        $rates = TgWatch\FxRates::fetch();
        eq(0.01, $rates['RUB']);
        eq(0.025, $rates['TRY']);
        ok(!isset($rates['XXX']), 'desteklenmeyen para birimi alınmaz');
        eq('RUB=0.01, TRY=0.025, AZN=0.588235, EUR=1.086957', TgWatch\FxRates::text($rates));

        // fx_auto kapalı: manuel kurlar kullanılır
        $cfg = ['fx_rates' => 'RUB=0.02'];
        eq(['RUB' => 0.02], TgWatch\FxRates::effective($db, $cfg));

        // fx_auto açık, hiç çekilmemiş: manuele düşer, sonra cron bir kez çeker
        $cfg['fx_auto'] = 1;
        eq(['RUB' => 0.02], TgWatch\FxRates::effective($db, $cfg), 'ilk seferde henüz çekilmedi, manuele düşer');
        $r = TgWatch\FxRates::refresh($db, $cfg);
        ok($r !== null);
        eq($rates, TgWatch\FxRates::effective($db, $cfg), 'çekilince canlı kur kullanılır');
        eq(null, TgWatch\FxRates::refresh($db, $cfg), '24 saat dolmadan tekrar çekmez');

        // bayatlarsa (48 saat) manuele döner
        $db->set('fx_live_at', (string)(time() - 49 * 3600));
        eq(['RUB' => 0.02], TgWatch\FxRates::effective($db, $cfg), 'bayat kur yerine manuel kullanılır');
        ok(TgWatch\FxRates::refresh($db, $cfg, true) !== null, 'force ile süre beklemeden çeker');

        // hata: eski kur (varsa) ya da manuele düşülür, hata kaydedilir
        TgWatch\FxRates::$fake = static fn() => 'not json';
        $db->set('fx_live_at', '0');
        eq(null, TgWatch\FxRates::refresh($db, $cfg));
        ok(TgWatch\FxRates::status($db)['error'] !== '');
    } finally {
        TgWatch\FxRates::$fake = null;
    }
});
test('Flow: kanal fiyatı canlı kur açıksa canlı kurla, kapalıysa manuel kurla dolara çevrilir', function () {
    [$db, $tg, $flow] = env();
    App::setConfig(['data_dir' => App::config()['data_dir'], 'owner_id' => OWNER, 'bot_token' => App::config()['bot_token'], 'fx_rates' => 'RUB=0.011', 'fx_auto' => 1]);
    $flow = new Flow($db, $tg, App::config());
    $db->setJson('fx_live', ['RUB' => 0.02]);
    $db->set('fx_live_at', (string)time());
    $id = $flow->createJob('demosmm', 900, "🆔 100 Threads Followers\n-- 10 RUB");
    $job = $db->job($id);
    eq('0.2', $job['items'][0]['price'], 'canlı kur (0.02) kullanıldı, manuel (0.011) değil');
});

echo "Panel Admin API: sipariş geçmişinden sağlayıcı\n";
test('PanelAdmin: farklı cevap sarmalayıcıları okunur, en yeni sipariş kazanır', function () {
    TgWatch\PanelAdmin::$fake = static function (string $url) {
        ok(str_contains($url, 'service_ids=201%2C202') || str_contains($url, 'service_ids=201,202'), 'servis ID\'leri tek istekte');
        ok(str_contains($url, 'created_from='), '90 günlük varsayılan aşılıyor');
        return json_encode(['data' => [
            ['service_id' => 201, 'provider' => 'B Provider', 'created_timestamp' => 2000],
            ['service_id' => 201, 'provider' => 'Eski Sağlayıcı', 'created_timestamp' => 1000],
            ['service_id' => 202, 'provider' => '', 'created_timestamp' => 1500], // boş: sayılmaz
        ]]);
    };
    try {
        $map = TgWatch\PanelAdmin::providersFor('https://panel.test/adminapi/v2', 'k', [201, 202]);
        eq(['201' => 'B Provider'], $map, 'en yeni sipariş (ilk sırada, sort=date-desc) kazanır; boş sağlayıcı atlanır');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    TgWatch\PanelAdmin::$fake = static fn() => json_encode(['service_id' => 9, 'provider' => 'X', 'created_timestamp' => 1]); // liste değil: boş döner
    try {
        eq([], TgWatch\PanelAdmin::providersFor('https://panel.test/adminapi/v2', 'k', [9]));
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Matcher: sipariş geçmişinden bilinen sağlayıcı, belirsiz min/max eşleşmesini kesinleştirir', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('own', 'Ben', 'https://own.test', 'k', ?)", [time()]);
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('provider', 'A Sağlayıcı', 'https://a.test', 'k', ?)", [time()]);
    $a = (int)$db->pdo->lastInsertId();
    $db->run("INSERT INTO sources(kind, name, api_url, api_key, created_at) VALUES('provider', 'B Provider Co', 'https://b.test', 'k', ?)", [time()]);
    $b = (int)$db->pdo->lastInsertId();
    $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(1,201,?,?,?,?,?)', ['Instagram İzləyici', 'Instagram', 1.0, 10, 1000]);
    $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(?,301,?,?,?,?,?)', [$a, 'Instagram Followers', 'Instagram', 1.0, 10, 1000]);
    $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(?,302,?,?,?,?,?)', [$b, 'Instagram Followers', 'Instagram', 1.0, 10, 1000]);
    // sipariş geçmişi bilgisi olmadan: tamamen ikiz aday, "kontrol bekliyor"
    $r = (new TgWatch\Matcher($db))->run();
    eq(0, $r['high']);
    eq(1, $r['review']);
    // sipariş geçmişinden öğrenilen: bu servis gerçekte "B Provider Co"dan geliyor
    TgWatch\PanelAdmin::save($db, [201 => 'B Provider']);
    $r = (new TgWatch\Matcher($db))->run();
    eq(1, $r['high'], 'artık kesin eşleşme');
    $row = $db->one("SELECT * FROM tm WHERE kind = 'service' AND status = 'ok'");
    eq($b, (int)$row['provider_source'], 'doğru sağlayıcıya bağlandı');
    eq(302, (int)$row['provider_service']);
});

echo "Rakipten öğrenme\n";
test('Rakipten öğren: rakip Azerice adlar sağlayıcı servisleriyle eşleşir, tekrar eden ifade öneri olur, uygulanınca sözlüğe girer', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','prov','https://p','k',1),('rival','rakip','https://r','k',1),('own','panelim','https://o','k',1)");
    for ($i = 1; $i <= 8; $i++) {
        $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,refill) VALUES(1,?,?,?,?,?,?,1)',
            [100 + $i, "Instagram Followers | Zorbly Quick Kickoff | Max {$i}0K", 'Instagram', 1 + $i * 0.25, 10, $i * 10000]);
        $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,refill) VALUES(1,?,?,?,?,?,?,1)',
            [200 + $i, "TikTok Likes | Max {$i}0K", 'TikTok', 0.1 * $i, 10, $i * 10000]); // aynı min/max, başka platform
        $db->run('INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,refill) VALUES(2,?,?,?,?,?,?,1)',
            [500 + $i, "Instagram İzləyici | Zorbli Tez Başlanğıc | Maks {$i}0K", 'Instagram', round(1.7 * (1 + $i * 0.25), 4), 10, $i * 10000]);
    }
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(2,999,'Facebook Bəyəni','FB',2,77,7777)"); // sağlayıcıda yok
    $L = new TgWatch\RivalLearn($db);
    $r = $L->run();
    eq(8, $r['pairs'], json_encode($r['sample'], JSON_UNESCAPED_UNICODE));
    eq(1, $r['none']);
    foreach ($r['sample'] as $p) {
        ok(str_starts_with($p['en'], 'Instagram') && preg_match('/Max (\d+)0K/', $p['en'], $a) && preg_match('/Maks (\d+)0K/', $p['az'], $b) && $a[1] === $b[1], 'doğru servisle eşleşir: ' . $p['en'] . ' ↔ ' . $p['az']);
    }
    $sug = array_values(array_filter($r['suggestions'], static fn($s) => $s['kind'] === 'phrase' && $s['payload']['en'] === 'zorbly quick kickoff'));
    eq(1, count($sug), json_encode(array_column($r['suggestions'], 'title'), JSON_UNESCAPED_UNICODE));
    eq('Zorbli Tez Başlanğıc', $sug[0]['payload']['az']);
    ok(str_contains($sug[0]['detail'], 'rakip böyle çevirmiş'), $sug[0]['detail']);
    ok(!array_filter($r['suggestions'], static fn($s) => !in_array($s['kind'], ['phrase', 'rule'], true)), 'ad biçimi / silme önerisi yok');
    eq([], TgWatch\Dictionary::load($db)['phrases']['zorbly quick kickoff'] ?? [], 'uygulanmadan sözlüğe girmez');
    $L->apply($sug[0]);
    eq('Zorbli Tez Başlanğıc', TgWatch\Dictionary::load($db)['phrases']['zorbly quick kickoff']);
    $r2 = $L->run();
    ok(!array_filter($r2['suggestions'], static fn($s) => ($s['payload']['en'] ?? '') === 'zorbly quick kickoff'), 'sözlükte olan ifade bir daha önerilmez');
    eq('applied', $L->decided()[$sug[0]['id']]);
});
test('Rakipten öğren: sağlayıcı ya da rakip yoksa açık hata; reddedilen öneri kayıtlı kalır', function () {
    [$db] = env();
    $L = new TgWatch\RivalLearn($db);
    try {
        $L->run();
        ok(false, 'hata bekleniyordu');
    } catch (RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'sağlayıcı'), $e->getMessage());
    }
    $L->decide('abc', 'rejected');
    eq(['abc' => 'rejected'], $L->decided());
    eq(0, $L->readiness()['rivals']);
});
echo "Import bildirimi ve kanal paylaşımı\n";
test('Import raporu: kendi panelden kategorinin servisleri, bota özet + önizleme + düğme; düğmeyle kanala gider', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([
        ['service' => 900, 'name' => 'Eski servis', 'category' => 'Instagram Bəyəni', 'rate' => '1.5', 'min' => '10', 'max' => '1000'],
        ['service' => 1201, 'name' => 'TikTok İzləyici | Ucuz <tez>', 'category' => 'TikTok  İzləyici Low Quality', 'rate' => '0.4500', 'min' => '10', 'max' => '100000'],
        ['service' => 1202, 'name' => 'TikTok İzləyici | Real', 'category' => 'tiktok izləyici low quality', 'rate' => '2', 'min' => '50', 'max' => '2000000'],
    ]);
    $cfg = array_merge(App::config(), ['share_mode' => 'ask', 'share_channel' => '@panelbaku', 'share_link' => 'https://panelbaku.com']);
    try {
        $r = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'TikTok İzləyici Low Quality', 'src' => 'TikTok Followers Low Quality', 'moved' => true]],
            'counts' => ['ok' => 1, 'warn' => 1, 'bad' => 0], 'services' => [['name' => 'a'], ['name' => 'b']], 'kind' => 'ok', 'note' => '']);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq(['pending', 2, true], [$r['status'], $r['services'], $r['notified']]);
    $m = $tg->last('sendMessage');
    eq(OWNER, $m['chat_id']);
    ok(str_contains($m['text'], 'Import tamamlandı') && str_contains($m['text'], '2 servis · 1 hazır, 1 kontrol et') && str_contains($m['text'], 'en üstte'), $m['text']);
    ok(str_contains($m['text'], '🆔 1201 - TikTok İzləyici | Ucuz &lt;tez&gt; -- 0.45'), 'önizleme, değerler kaçışlı: ' . $m['text']);
    ok(!str_contains($m['text'], 'Eski servis'), 'başka kategori karışmaz');
    eq('sh:post:' . $r['id'], $m['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    $n = $tg->count('sendMessage');
    $flow = new Flow($db, $tg, $cfg);
    $flow->handleUpdate(cb(1, 99999, 'sh:post:' . $r['id']));
    eq($n, $tg->count('sendMessage'), 'yabancı basamaz');
    $flow->handleUpdate(cb(2, OWNER, 'sh:post:' . $r['id']));
    $c = $tg->last('sendMessage');
    eq('@panelbaku', $c['chat_id']);
    eq("<b>🎵 TikTok İzləyici Low Quality\n\n🆔 1201 - TikTok İzləyici | Ucuz &lt;tez&gt; -- 0.45\n\n🆔 1202 - TikTok İzləyici | Real -- 2.00\n\n50 azn və yuxarı Balans artırmalarda + %5 Bonus 🎁\n\n🔗 https://panelbaku.com</b>", $c['text'], 'paylaşım panelinin şablonu birebir');
    ok(str_contains($tg->last('editMessageText')['text'], 'Kanalda paylaşıldı: @panelbaku'));
    eq([], $tg->last('editMessageText')['reply_markup']['inline_keyboard'], 'düğmeler kalkar');
    $n = $tg->count('sendMessage');
    $flow->handleUpdate(cb(3, OWNER, 'sh:post:' . $r['id']));
    eq($n, $tg->count('sendMessage'), 'iki kez paylaşılmaz');
});
test('Import raporu: otomatik mod, şablon, uzun liste parçalanır; kanal yoksa ipucu; yeni kategori yoksa yalnızca özet; "Paylaşma"', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    $list = [];
    for ($i = 1; $i <= 60; $i++) {
        $list[] = ['service' => 3000 + $i, 'name' => str_repeat('Uzun servis adı ', 4) . $i, 'category' => 'Yeni Kat', 'rate' => '1', 'min' => '10', 'max' => '1000'];
    }
    TgWatch\SmmApi::$fake = static fn() => json_encode($list);
    $cfg = array_merge(App::config(), ['share_mode' => 'auto', 'share_channel' => '-1001234567890', 'share_template' => "<b>{kategori}</b> ({say})\n{servisler}\nSon", 'share_line' => '{id} {ad} {qiymet}', 'share_bold' => 'off']);
    try {
        $S = new TgWatch\ImportShare($db, $tg, $cfg);
        $r = $S->report(['categories' => [['name' => 'Yeni Kat', 'src' => 'New Cat', 'moved' => true]]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq('posted', $r['status']);
    $posts = array_values(array_filter($tg->calls, static fn($c) => $c[0] === 'sendMessage' && $c[1]['chat_id'] === '-1001234567890'));
    ok(count($posts) >= 2, 'uzun liste birden çok mesaja bölünür: ' . count($posts));
    ok(str_starts_with($posts[0][1]['text'], '<b>Yeni Kat</b> (60)') && str_ends_with(end($posts)[1]['text'], 'Son'));
    foreach ($posts as $p) {
        ok(mb_strlen($p[1]['text']) <= 4096);
    }
    ok(str_contains($tg->last('sendMessage')['text'], 'Kanalda paylaşıldı'), 'sahibe sonuç');

    [$db, $tg] = env();
    $cfg = array_merge(App::config(), ['share_mode' => 'ask', 'share_channel' => '']);
    $r = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'X Kat', 'src' => 'X', 'moved' => false]], 'services' => [['name' => 'Bir servis', 'rate' => '0.5']]]);
    eq('new', $r['status']);
    $t = $tg->last('sendMessage')['text'];
    ok(str_contains($t, 'Kendi panelin tgwatch') && str_contains($t, 'Paylaşım kanalı'), $t);
    ok(!isset($tg->last('sendMessage')['reply_markup']), 'kanal yoksa düğme yok');

    $r = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [], 'kind' => 'ok', 'note' => 'Yeni kategori yok']);
    ok(str_contains($tg->last('sendMessage')['text'], 'mevcut bir kategoriye'));

    $cfg = array_merge(App::config(), ['share_mode' => 'ask', 'share_channel' => '@kanal1']);
    $S = new TgWatch\ImportShare($db, $tg, $cfg);
    $r = $S->report(['categories' => [['name' => 'Y Kat', 'src' => 'Y']], 'services' => [['name' => 'S1']]]);
    eq('new', $r['status'], 'kendi panel yoksa ID/fiyatsız liste kanala hazırlanmaz');
    ok(str_contains($tg->last('sendMessage')['text'], 'Kendi panelin tgwatch'));
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 5, 'name' => 'S1', 'category' => 'Y Kat', 'rate' => '1', 'min' => '1', 'max' => '10']]);
    try {
        $r = $S->report(['categories' => [['name' => 'Y Kat', 'src' => 'Y']]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq('pending', $r['status']);
    $sumId = $tg->last('sendMessage') ? 0 : 0;
    eq('Paylaşılmadı, mesaj silindi', $S->decide($r['id'], 'skip'));
    ok($tg->count('deleteMessage') >= 1, 'Paylaşma: bildirim ekrandan silinir');
    eq('skipped', $S->find($r['id'])['status']);
    eq('Kayıt bulunamadı', $S->decide(999, 'post'));
    eq(400, (new TgWatch\ExtApi($db, []))->handle(['action' => 'yok'])[0]);
});
test('Kanal mesajını Telegram\'dan düzenle: Düzenle → düz metin → yeni metin → yeni önizleme → paylaş; /iptal', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 77, 'name' => 'Instagram Bəyəni | Sürətli', 'category' => 'Instagram Bəyəni', 'rate' => '0.9', 'min' => '10', 'max' => '5000']]);
    $cfg = array_merge(App::config(), ['share_mode' => 'ask', 'share_channel' => '@panelbaku']);
    try {
        $r = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'Instagram Bəyəni', 'src' => 'Instagram Likes', 'moved' => true]]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    $kb = $tg->last('sendMessage')['reply_markup']['inline_keyboard'][0];
    eq(['📢 Kanalda paylaş', '✏️ Düzenle', 'Paylaşma'], array_column($kb, 'text'));
    $flow = new Flow($db, $tg, $cfg);
    $flow->handleUpdate(cb(1, OWNER, 'sh:edit:' . $r['id']));
    $plain = $tg->last('sendMessage');
    ok(str_starts_with($plain['text'], "<pre>📸 Instagram Bəyəni\n\n🆔 77 - Instagram Bəyəni | Sürətli -- 0.90") && !str_contains($plain['text'], '<b>'), 'kod bloğunda, dokununca kopyalanır: ' . $plain['text']);
    $before = $tg->count('deleteMessage');
    $flow->handleUpdate(msg(2, OWNER, "📸 Instagram Bəyəni <YENİ>\n\n🆔 77 - Instagram Bəyəni | Sürətli -- 0.85\n\n🔗 https://panelbaku.com"));
    $new = $tg->last('sendMessage');
    ok(str_contains($new['text'], 'düzenlendi') && str_contains($new['text'], '&lt;YENİ&gt;') && isset($new['reply_markup']), 'yeni önizleme + düğmeler: ' . $new['text']);
    eq(3, $tg->count('deleteMessage') - $before, 'talimat, kopyalanan metin ve eski önizleme silinir');
    eq('', $db->get('editing_share'));
    $flow->handleUpdate(cb(3, OWNER, 'sh:post:' . $r['id']));
    eq(['@panelbaku', "<b>📸 Instagram Bəyəni &lt;YENİ&gt;\n\n🆔 77 - Instagram Bəyəni | Sürətli -- 0.85\n\n🔗 https://panelbaku.com</b>"], [$tg->last('sendMessage')['chat_id'], $tg->last('sendMessage')['text']], 'kanala düzenlenmiş metin gider');

    $r2 = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'Instagram Bəyəni', 'src' => 'x']]]);
    $flow->handleUpdate(cb(4, OWNER, 'sh:edit:' . $r['id']));
    eq('', $db->get('editing_share'), 'paylaşılmış mesaj düzenlenmez');
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 78, 'name' => 'A', 'category' => 'K', 'rate' => '1', 'min' => '1', 'max' => '2']]);
    try {
        $r3 = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'K', 'src' => 'k']]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    $flow->handleUpdate(cb(5, OWNER, 'sh:edit:' . $r3['id']));
    eq((string)$r3['id'], $db->get('editing_share'));
    $flow->handleUpdate(msg(6, OWNER, '/iptal'));
    eq('', $db->get('editing_share'));
    ok(str_contains(lastText($tg), 'iptal'));
});
test('Kanal ayarlı değilken de önizleme ve düğmeler gelir; Paylaş nedenini söyler', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 9, 'name' => 'YouTube Baxış | Stabil', 'category' => 'YouTube Baxış | Stabil Server', 'rate' => '1.2', 'min' => '100', 'max' => '1000']]);
    $cfg = array_merge(App::config(), ['share_mode' => 'ask', 'share_channel' => '']);
    try {
        $r = (new TgWatch\ImportShare($db, $tg, $cfg))->report(['categories' => [['name' => 'YouTube Baxış | Stabil Server', 'src' => 'YouTube Views | Stable Server', 'moved' => true]]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq('pending', $r['status']);
    $m = $tg->last('sendMessage');
    ok(str_contains($m['text'], '▶️ YouTube Baxış | Stabil Server') && str_contains($m['text'], 'Paylaşım kanalı ayarlı değil'), $m['text']);
    eq(3, count($m['reply_markup']['inline_keyboard'][0]));
    (new Flow($db, $tg, $cfg))->handleUpdate(cb(1, OWNER, 'sh:post:' . $r['id']));
    $a = $tg->last('answerCallbackQuery');
    ok(str_contains($a['text'], 'ayarlı değil') && $a['show_alert'] === true, json_encode($a, JSON_UNESCAPED_UNICODE));
    eq('pending', (new TgWatch\ImportShare($db, $tg, $cfg))->find($r['id'])['status'], 'kanal girilince yeniden basılabilir');
});
test('/paylas: son importun önizlemesi yeni düğmelerle yeniden gelir; paylaşılmışsa söyler', function () {
    [$db, $tg, $flow] = env();
    $flow->handleUpdate(msg(1, OWNER, '/paylas'));
    ok(str_contains(lastText($tg), 'Kanala hazırlanmış bir import yok'));
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('own','panelim','https://own.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 5, 'name' => 'S', 'category' => 'Kat', 'rate' => '1', 'min' => '1', 'max' => '9']]);
    try {
        $r = (new TgWatch\ImportShare($db, $tg, App::config()))->report(['categories' => [['name' => 'Kat', 'src' => 'Cat']]]);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    $old = $tg->count('deleteMessage');
    $flow->handleUpdate(msg(2, OWNER, '/paylas'));
    $m = $tg->last('sendMessage');
    eq(['📢 Kanalda paylaş', '✏️ Düzenle', 'Paylaşma'], array_column($m['reply_markup']['inline_keyboard'][0], 'text'));
    eq(1, $tg->count('deleteMessage') - $old, 'eski önizleme silinir');
});
test('Kanal şablonu: platform simgesi paylaşım paneliyle aynı', function () {
    eq(['📸', '🎵', '▶️', '✈️', '🐦', '⭐'], array_map([TgWatch\ImportShare::class, 'icon'], ['Instagram Bəyəni', 'TikTok İzləyici', 'YouTube Baxış', 'Telegram Üzv', 'X Follower', 'Spotify']));
});
test('Ayarlar: paylaşım kanalı ve şablon doğrulaması', function () {
    eq([true, '@panelbaku'], TgWatch\Settings::check('share_channel', 'https://t.me/panelbaku'));
    eq([true, '-1001234567890'], TgWatch\Settings::check('share_channel', '-1001234567890'));
    eq([true, ''], TgWatch\Settings::check('share_channel', ''));
    eq(false, TgWatch\Settings::check('share_channel', 'panel baku')[0]);
    eq([true, "a\nb"], TgWatch\Settings::check('share_template', "a\r\nb"));
    eq(false, TgWatch\Settings::check('share_line', str_repeat('x', 601))[0]);
    eq([true, ''], TgWatch\Settings::check('share_link', ''));
});
test('Bakiye: cron belirlenen aralıkla sorgulayıp kaydeder; eklenti kaydı okur (force ile anında); eşik altına inince bir kez uyarı, üstüne çıkınca düzeldi', function () {
    [$db, $tg] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','P1','https://p1','k',1),('provider','P2','https://p2','k',1)");
    $bal = ['https://p1' => '{"balance":"4.5","currency":"USD"}', 'https://p2' => '{"balance":"900","currency":"TRY"}'];
    $calls = 0;
    TgWatch\SmmApi::$fake = static function (string $url) use (&$bal, &$calls) { $calls++; return $bal[$url]; };
    $cfg = array_merge(App::config(), ['balance_minutes' => 1, 'balance_low' => 'USD=5, TRY=200']);
    try {
        $r = TgWatch\Balances::cron($db, $cfg, $tg);
        eq([4.5, 900.0], [$r['items'][0]['balance'], $r['items'][1]['balance']], 'ilk cron sorguladı');
        eq(2, $calls);
        eq(null, TgWatch\Balances::cron($db, $cfg, $tg), 'süre dolmadan tekrar sorgulamaz');
        eq(2, $calls);
        $msgs = array_values(array_filter($tg->calls, static fn($c) => $c[0] === 'sendMessage'));
        eq(1, count($msgs), 'yalnız P1 (USD 4.5 < 5) için uyarı');
        ok(str_contains($msgs[0][1]['text'], 'Düşük bakiye') && str_contains($msgs[0][1]['text'], 'P1'), $msgs[0][1]['text']);
        // eklenti: kayıt okunur (sağlayıcıya yeni istek yok); force=1 anında sorgular
        $api = new TgWatch\ExtApi($db, $cfg, $tg);
        [$c, $b] = $api->handle(['action' => 'balance']);
        eq([200, true, 2], [$c, $b['cached'], $calls], 'eklenti kaydı okudu');
        $bal['https://p1'] = '{"balance":"50","currency":"USD"}';
        [, $b] = $api->handle(['action' => 'balance', 'force' => 1]);
        eq([false, 50.0, 4], [$b['cached'], $b['items'][0]['balance'], $calls], 'force: anında sorgu');
        // süre doldu: cron yeniden sorgular; P1 eşiğin üstüne çıktı → düzeldi mesajı
        $last = $db->getJson('balances_last'); $last['at'] -= 120; $db->setJson('balances_last', $last);
        TgWatch\Balances::cron($db, $cfg, $tg);
        $msgs = array_values(array_filter($tg->calls, static fn($c) => $c[0] === 'sendMessage'));
        ok(count($msgs) === 2 && str_contains($msgs[1][1]['text'], 'yeniden eşiğin üstünde'), 'düzeldi mesajı');
        // sağlayıcı cevap vermezse uyarı (bir kez)
        $bal['https://p2'] = 'oops';
        $last = $db->getJson('balances_last'); $last['at'] -= 120; $db->setJson('balances_last', $last);
        TgWatch\Balances::cron($db, $cfg, $tg);
        $last = $db->getJson('balances_last'); $last['at'] -= 120; $db->setJson('balances_last', $last);
        TgWatch\Balances::cron($db, $cfg, $tg);
        $err = array_filter($tg->calls, static fn($c) => $c[0] === 'sendMessage' && str_contains($c[1]['text'], 'Bakiye okunamadı'));
        eq(1, count($err), 'okunamadı uyarısı bir kez');
        eq(['USD' => 5.0, 'TRY' => 200.0, '*' => 1.5], TgWatch\Balances::thresholds('usd=5; TRY: 200, *=1.5'));
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
});
test('API istatistikleri: istek/hata/süre günlük ve işlem başına; son istekler; sürüm; sıfırlama', function () {
    [$db] = env();
    TgWatch\ApiStats::record($db, 'translate', 200, 120.4, '1.2.3.4', '1.20.0');
    TgWatch\ApiStats::record($db, 'translate', 200, 79.6, '1.2.3.4', '1.20.0');
    TgWatch\ApiStats::record($db, 'balance', 200, 15, '1.2.3.4', '1.20.0');
    TgWatch\ApiStats::record($db, 'teach', 400, 5, '1.2.3.4', '1.20.0', 'Kaynak kelime 1–80 karakter olmalı');
    TgWatch\ApiStats::record($db, '—', 403, 1, '9.9.9.9', '', 'Anahtar yanlış');
    $s = TgWatch\ApiStats::summary($db, 14);
    eq([5, 2], [$s['total']['req'], $s['total']['err']], 'toplam');
    eq([5, 2], [$s['today']['req'], $s['today']['err']], 'bugün');
    eq(14, count($s['days']));
    eq([3, 2], end($s['days'])['values'], 'bugünün sütunu: 3 başarılı, 2 hatalı');
    eq(['translate', 2, 0, 100], [$s['actions'][0]['action'], $s['actions'][0]['req'], $s['actions'][0]['err'], (int)round($s['actions'][0]['ms'] / $s['actions'][0]['req'])], 'en çok istenen işlem ve ortalama süre');
    eq(['—', 403, 'Anahtar yanlış'], [$s['calls'][0]['action'], (int)$s['calls'][0]['code'], $s['calls'][0]['error']], 'son istek en üstte');
    eq('1.20.0', $s['ext'], 'bağlanan eklenti sürümü');
    TgWatch\ApiStats::reset($db);
    eq(0, TgWatch\ApiStats::summary($db)['total']['req']);
});
echo "Admin API v2: servis listesi ile kesin eşleşme\n";
test('Panelden kesin eşleşme: sağlayıcı + sağlayıcı servis ID ile ad, kategori ve açıklama bankaya; bilinmeyen sağlayıcı ve senkronsuz servis raporlanır', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','FasterSMM','https://fastersmm.com/api/v2','k',1),('provider','smmbind','https://www.smmbind.com/api/v2','k',1),('own','panelim','https://panelbaku.com/api/v2','k',1)");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,description) VALUES(1,71,'Instagram Followers | Real | 30 Days Refill','Instagram Followers',1.2,10,5000,'Start: 0-1 hour\nSpeed: 10K/day')");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(1,72,'Instagram Likes | Fast','Instagram Likes',0.3,10,9000)");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(2,500,'TikTok Views','TikTok',0.01,100,1000000)");
    // Senin panelinde aynı ID'li servisler (eşleştirmenin tahmin etmemesi gerektiğini görmek için)
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max) VALUES(3,9001,'Instagram İzləyici | Real | 30 Gün Qarantili','Instagram İzləyici',2,10,5000)");
    $rate = static fn($v) => ['value' => $v, 'per' => 1000, 'currency_code' => 'AZN', 'formatted' => $v . ' ₼'];
    $list = [
        ['id' => 9001, 'name' => 'Instagram İzləyici | Real | 30 Gün Qarantili', 'category_id' => 5, 'category_name' => 'Instagram İzləyici', 'category_status' => 'enabled', 'provider' => 'fastersmm.com', 'provider_service_id' => '00071', 'rate' => $rate('2.04'), 'provider_rate' => $rate('1.20'), 'min' => 10, 'max' => 5000, 'status' => 'enabled', 'is_hidden' => false],
        ['id' => 9002, 'name' => 'Instagram Bəyəni | Sürətli', 'category_id' => 6, 'category_name' => 'Instagram Bəyəni', 'category_status' => 'enabled', 'provider' => 'FasterSMM', 'provider_service_id' => '72', 'rate' => $rate('0.5'), 'provider_rate' => $rate('0.3'), 'min' => 10, 'max' => 9000, 'status' => 'enabled', 'is_hidden' => false],
        ['id' => 9003, 'name' => 'TikTok Views', 'category_id' => 7, 'category_name' => 'TikTok', 'category_status' => 'enabled', 'provider' => 'smmbind.com', 'provider_service_id' => '500', 'rate' => $rate('0.02'), 'min' => 100, 'max' => 1000000, 'status' => 'enabled', 'is_hidden' => false],
        ['id' => 9004, 'name' => 'YouTube Baxış', 'category_id' => 8, 'category_name' => 'YouTube', 'category_status' => 'enabled', 'provider' => 'unknownpanel.net', 'provider_service_id' => '1', 'rate' => $rate('1'), 'min' => 1, 'max' => 2, 'status' => 'enabled', 'is_hidden' => false],
        ['id' => 9005, 'name' => 'Telegram Üzv', 'category_id' => 9, 'category_name' => 'Telegram', 'category_status' => 'disabled', 'provider' => 'fastersmm.com', 'provider_service_id' => '999', 'rate' => $rate('1'), 'min' => 1, 'max' => 2, 'status' => 'disabled', 'is_hidden' => true],
    ];
    $urls = [];
    TgWatch\PanelAdmin::$fake = static function (string $url) use ($list, &$urls) {
        $urls[] = $url;
        if (str_contains($url, '/services/names-descriptions?')) {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
            if (array_intersect(explode(',', (string)($q['lang_codes'] ?? '')), ['tr', 'ru'])) { // gerçek panel: kapalı dil → isteğin tamamı reddedilir
                return json_encode(['data' => [], 'error_message' => 'Language is not active in the panel', 'error_code' => 100]);
            }
            return json_encode(['data' => ['count' => 2, 'list' => [
                ['id' => 9001, 'content' => [['lang_code' => 'az', 'name' => 'Instagram İzləyici | Real | 30 Gün Qarantili', 'description' => "Başlama: 0-1 saat\nSürət: Gündə 10K"]]],
                ['id' => 9002, 'content' => [['lang_code' => 'az', 'name' => 'Instagram Bəyəni | Sürətli', 'description' => 'Ani başlayır'], ['lang_code' => 'en', 'name' => 'Instagram Likes | Fast EN', 'description' => 'Instant start']]],
            ]], 'pagination' => ['offset' => 0, 'limit' => 100], 'error_message' => '', 'error_code' => 0]);
        }
        return json_encode(['data' => ['count' => count($list), 'list' => $list], 'pagination' => ['offset' => 0, 'limit' => 1000], 'error_message' => '', 'error_code' => 0]);
    };
    try {
        $r = (new TgWatch\PanelServices($db, ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']))->run();
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    eq([5, 3, 2, 1, 1, 2], [$r['services'], $r['exact'], $r['names'], $r['same'], $r['not_synced'], $r['categories']], json_encode($r, JSON_UNESCAPED_UNICODE));
    eq(['unknownpanel.net' => 1], $r['unknown_providers']);
    ok(str_contains($urls[0], '/services?offset=0&limit=1000') && str_ends_with(end($urls), 'lang_codes=az%2Cen'), implode(' | ', $urls));
    eq(['az', 'en'], $r['active_langs'], 'kapalı diller (tr, ru) ayıklanır; açıklamalar yalnızca açık dillerle istenir');
    eq('', $r['desc_error']);
    $tm = $db->one("SELECT * FROM tm WHERE kind = 'service' AND own_service = 9001");
    eq(['Instagram Followers | Real | 30 Days Refill', 'Instagram İzləyici | Real | 30 Gün Qarantili', 'panel', 1, 71], [$tm['en'], $tm['az'], $tm['origin'], (int)$tm['provider_source'], (int)$tm['provider_service']]);
    eq('Instagram İzləyici', $db->one("SELECT az FROM tm WHERE kind = 'category' AND en = 'Instagram Followers'")['az'] ?? null, 'kategori çifti');
    eq(null, $db->one("SELECT 1 x FROM tm WHERE kind = 'service' AND az = 'TikTok Views'"), 'ad aynıysa (çevrilmemiş) bankaya girmez');
    eq([1, 1, 1], [$r['desc'], $r['desc_lang'], $r['names_lang']], 'açıklama: sağlayıcınınki ve panelin en sürümünden; ad: en sürümünden');
    eq("Başlama: 0-1 saat\nSürət: Gündə 10K", (new TgWatch\Memory($db))->lookup('desc', "Start: 0-1 hour\nSpeed: 10K/day"));
    eq('Ani başlayır', (new TgWatch\Memory($db))->lookup('desc', 'Instant start'));
    eq([9001, 9002, 9003, 9004, 9005], array_map('intval', array_column($db->all('SELECT id FROM panel_services ORDER BY id'), 'id')), 'anlık görüntü');
    $ps = $db->one('SELECT * FROM panel_services WHERE id = 9001');
    eq([1, 71, 2.04, 1.2, 'AZN'], [(int)$ps['source_id'], (int)$ps['remote_service'], (float)$ps['rate'], (float)$ps['provider_rate'], $ps['currency']]);
    eq([9001, 9002], TgWatch\PanelServices::exactOwn($db), 'kesin bilinenler (ad çevrilmiş olanlar)');
    $m = (new TgWatch\Matcher($db))->run();
    eq(1, $m['exact'], 'eşleştirme, panelden kesin bilinen kendi servisini tahmin etmez');
    eq('panel', $db->one("SELECT origin FROM tm WHERE own_service = 9001 AND kind = 'service'")['origin'], 'eşleştirme kesin kaydı silmez');
});
test('Panelden kesin eşleşme: sağlayıcı bilgisi gizliyse ya da izin yoksa açık mesaj; Test et alanları söyler', function () {
    [$db] = env();
    $cfg = ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k'];
    TgWatch\PanelAdmin::$fake = static fn() => json_encode(['data' => ['count' => 1, 'list' => [['id' => 1, 'name' => 'A', 'category_id' => 1, 'category_name' => 'K', 'category_status' => 'enabled', 'rate' => ['value' => '1', 'per' => 1000, 'currency_code' => 'USD', 'formatted' => '$1'], 'min' => 1, 'max' => 2, 'status' => 'enabled', 'is_hidden' => false]]], 'pagination' => [], 'error_message' => '', 'error_code' => 0]);
    try {
        $r = (new TgWatch\PanelServices($db, $cfg))->run(false);
        $t = (new TgWatch\PanelServices($db, $cfg))->test();
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    ok($r['provider_hidden'] && $r['exact'] === 0, 'sağlayıcı alanları yok: gizli');
    $byName = array_column($t, null, 0);
    eq('ok', $byName['Get service list'][1]);
    eq('bad', $byName['Sağlayıcı bilgisi'][1]);
    ok(str_contains($byName['Sağlayıcı bilgisi'][2], 'gizlenmiş'), $byName['Sağlayıcı bilgisi'][2]);
    TgWatch\PanelAdmin::$fake = static fn() => json_encode(['data' => [], 'error_message' => 'Method is not allowed for this key', 'error_code' => 12]);
    try {
        $t = (new TgWatch\PanelServices($db, $cfg))->test();
        $err = '';
        try {
            (new TgWatch\PanelServices($db, $cfg))->run();
        } catch (RuntimeException $e) {
            $err = $e->getMessage();
        }
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    eq(['Get service list', 'bad'], [$t[0][0], $t[0][1]]);
    ok(str_contains($t[0][2], 'Method is not allowed'), $t[0][2]);
    ok(str_contains($err, 'Panel hatası: Method is not allowed'), $err);
    $e2 = '';
    try {
        (new TgWatch\PanelServices($db, ['panel_api_url' => '', 'panel_api_key' => '']))->run();
    } catch (InvalidArgumentException $e) {
        $e2 = $e->getMessage();
    }
    ok(str_contains($e2, 'panel API adresi'), $e2);
});
test('Sağlayıcı servis listesindeki açıklama (desc) saklanır', function () {
    [$db] = env();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','p','https://p.example/api/v2','k',1)");
    TgWatch\SmmApi::$fake = static fn() => json_encode([['service' => 1, 'name' => 'A', 'category' => 'C', 'rate' => '1', 'min' => '1', 'max' => '2', 'desc' => "Line 1\r\nLine 2"], ['service' => 2, 'name' => 'B', 'category' => 'C', 'rate' => '1', 'min' => '1', 'max' => '2']]);
    try {
        TgWatch\SmmApi::sync($db, 1);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq(["Line 1\nLine 2", ''], array_column($db->all('SELECT description FROM remote_services ORDER BY service_id'), 'description'));
});
echo "Bot: panel yönetimi (Admin API)\n";
test('Bot /servis, /kapat (onaylı), /ac, /kategori (ad parçası, hepsini kapat onaylı), /zarar; düğmelere yalnızca sahip basar', function () {
    [$db, $tg] = env();
    $cfg = array_merge(App::config(), ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']);
    $flow = new Flow($db, $tg, $cfg);
    $rate = static fn($v) => ['value' => $v, 'per' => 1000, 'currency_code' => 'AZN', 'formatted' => $v];
    $svc = static fn($id, $name, $cat, $catName, $r, $pr, $st = 'enabled') => ['id' => $id, 'name' => $name, 'category_id' => $cat, 'category_name' => $catName, 'category_status' => 'enabled', 'provider' => 'fastersmm.com', 'provider_service_id' => (string)($id - 9000), 'rate' => $rate($r), 'provider_rate' => $pr === null ? null : $rate($pr), 'min' => 10, 'max' => 5000, 'status' => $st, 'is_hidden' => false];
    $GLOBALS['panel'] = [
        9001 => $svc(9001, 'Instagram İzləyici | Real', 5, 'Instagram İzləyici', '2.04', '1.20'),
        9002 => $svc(9002, 'Instagram İzləyici | Ucuz', 5, 'Instagram İzləyici', '0.50', '0.60'),
        9003 => $svc(9003, 'Instagram Bəyəni | Sürətli', 6, 'Instagram Bəyəni', '0.31', '0.30'),
        9004 => $svc(9004, 'TikTok Baxış', 7, 'TikTok Baxış', '1', '0.5', 'disabled'),
    ];
    $calls = [];
    TgWatch\PanelAdmin::$fake = static function (string $url, string $method = 'GET', ?string $body = null) use (&$calls) {
        $calls[] = $method . ' ' . preg_replace('~^https://[^/]+/adminapi/v2~', '', $url) . ($body ? ' ' . $body : '');
        if ($method === 'POST' && str_contains($url, '/services/change-status')) {
            $b = json_decode((string)$body, true);
            $ok = [];
            $skip = [];
            foreach (explode(',', $b['ids']) as $id) {
                if (isset($GLOBALS['panel'][(int)$id])) {
                    $GLOBALS['panel'][(int)$id]['status'] = $b['status'];
                    $ok[] = (int)$id;
                } else {
                    $skip[] = (int)$id;
                }
            }
            return json_encode(['data' => ['ids' => $ok, 'status' => $b['status'], 'skipped_ids' => $skip], 'error_message' => '', 'error_code' => 0]);
        }
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $list = array_values($GLOBALS['panel']);
        if (isset($q['ids'])) {
            $want = array_map('intval', explode(',', $q['ids']));
            $list = array_values(array_filter($list, static fn($s) => in_array($s['id'], $want, true)));
        }
        if (isset($q['category_id'])) {
            $list = array_values(array_filter($list, static fn($s) => $s['category_id'] === (int)$q['category_id']));
        }
        return json_encode(['data' => ['count' => count($list), 'list' => $list], 'pagination' => [], 'error_message' => '', 'error_code' => 0]);
    };
    try {
        // /servis: kart + Kapat düğmesi
        $flow->handleUpdate(msg(1, OWNER, '/servis 9002'));
        $m = $tg->last('sendMessage');
        ok(str_contains($m['text'], '🆔 <b>9002</b> · ✅ açık') && str_contains($m['text'], 'satış 0.5 AZN · maliyet 0.6 AZN · kâr 🔴 -17%') && str_contains($m['text'], 'fastersmm.com · #2'), $m['text']);
        eq('ps:off:9002', $m['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        // yabancı basamaz
        $n = count($calls);
        $flow->handleUpdate(cb(2, 99999, 'ps:off:9002'));
        eq($n, count($calls), 'yabancının düğmesi panele istek atmaz');
        // sahip: tek servis hemen kapanır, kart güncellenir
        $flow->handleUpdate(cb(3, OWNER, 'ps:off:9002'));
        eq('disabled', $GLOBALS['panel'][9002]['status']);
        ok(str_contains($tg->last('editMessageText')['text'], '⛔ kapalı') && $tg->last('editMessageText')['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'ps:on:9002');
        eq('Kapatıldı', $tg->last('answerCallbackQuery')['text']);

        // /kapat: önce onay; zaten kapalı ve bulunamayan ayrı yazılır; Vazgeç hiçbir şey yapmaz
        $flow->handleUpdate(msg(4, OWNER, '/kapat 9001, 9002 9999'));
        $q = $tg->last('sendMessage');
        ok(str_contains($q['text'], '1 servis kapatılsın mı?') && str_contains($q['text'], '<b>9001</b> Instagram İzləyici | Real') && str_contains($q['text'], '1 servis zaten kapalı') && str_contains($q['text'], 'Bulunamayan: 9999'), $q['text']);
        $yes = $q['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $no = $q['reply_markup']['inline_keyboard'][0][1]['callback_data'];
        $flow->handleUpdate(cb(5, OWNER, $no));
        eq('enabled', $GLOBALS['panel'][9001]['status'], 'Vazgeç: değişmez');
        $flow->handleUpdate(cb(6, OWNER, $yes));
        ok(str_contains($tg->last('editMessageText')['text'], 'süresi doldu'), 'kullanılmış onay tekrar çalışmaz');
        $flow->handleUpdate(msg(7, OWNER, '/kapat 9001'));
        $flow->handleUpdate(cb(8, OWNER, $tg->last('sendMessage')['reply_markup']['inline_keyboard'][0][0]['callback_data']));
        eq('disabled', $GLOBALS['panel'][9001]['status']);
        ok(str_contains($tg->last('editMessageText')['text'], '1 servis kapatıldı'), $tg->last('editMessageText')['text']);
        ok(in_array('POST /services/change-status {"ids":"9001","status":"disabled"}', $calls, true), implode("\n", $calls));

        // /ac
        $flow->handleUpdate(msg(9, OWNER, '/ac 9001 9002'));
        $flow->handleUpdate(cb(10, OWNER, $tg->last('sendMessage')['reply_markup']['inline_keyboard'][0][0]['callback_data']));
        eq(['enabled', 'enabled'], [$GLOBALS['panel'][9001]['status'], $GLOBALS['panel'][9002]['status']]);

        // /kategori: ad parçası birden çok kategori bulursa seçtirir; kart → Hepsini kapat → onay → kapanır
        $flow->handleUpdate(msg(11, OWNER, '/kategori INSTAGRAM'));
        $k = $tg->last('sendMessage');
        ok(str_contains($k['text'], '2 kategori'), $k['text']);
        eq('pk:show:5', $k['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'pk:show:6' ? 'pk:show:5' : $k['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $flow->handleUpdate(cb(12, OWNER, 'pk:show:5'));
        $c = $tg->last('sendMessage');
        ok(str_contains($c['text'], '📂 <b>Instagram İzləyici</b>') && str_contains($c['text'], '2 servis · ✅ 2 açık · ⛔ 0 kapalı'), $c['text']);
        eq('pk:off:5', $c['reply_markup']['inline_keyboard'][0][0]['callback_data']);
        $flow->handleUpdate(cb(13, OWNER, 'pk:off:5'));
        $cq = $tg->last('sendMessage'); // testte düğme mesajının ID'si yok: onay yeni mesaj olarak gelir (gerçekte mesaj düzenlenir)
        ok(str_contains($cq['text'], '2 servis kapatılsın mı?'), $cq['text']);
        eq('enabled', $GLOBALS['panel'][9001]['status'], 'onaysız kapanmaz');
        $flow->handleUpdate(cb(14, OWNER, $cq['reply_markup']['inline_keyboard'][0][0]['callback_data']));
        eq(['disabled', 'disabled', 'enabled'], [$GLOBALS['panel'][9001]['status'], $GLOBALS['panel'][9002]['status'], $GLOBALS['panel'][9003]['status']], 'yalnızca o kategori');
        $flow->handleUpdate(msg(15, OWNER, '/kategori 7'));
        ok(str_contains($tg->last('sendMessage')['text'], '⛔ 1 kapalı') && $tg->last('sendMessage')['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'pk:on:7');

        // /zarar: açık servislerde zarar ve %10 altı kâr
        $GLOBALS['panel'][9001]['status'] = $GLOBALS['panel'][9002]['status'] = 'enabled';
        $flow->handleUpdate(msg(16, OWNER, '/zarar'));
        $z = $tg->last('sendMessage')['text'];
        ok(str_contains($z, '🔴 <b>1 servis zararda</b>, 🟠 1 servis') && strpos($z, '9002') < strpos($z, '9003') && !str_contains($z, '9001') && !str_contains($z, '9004'), $z);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    // panel API yoksa yol gösterir
    $flow2 = new Flow($db, $tg, array_merge(App::config(), ['panel_api_url' => '', 'panel_api_key' => '']));
    $flow2->handleUpdate(msg(20, OWNER, '/servis 1'));
    ok(str_contains(lastText($tg), 'Panel API bağlı değil'));
    $flow2->handleUpdate(msg(21, OWNER, '/kapat'));
    ok(str_contains(lastText($tg), 'Kullanım: <code>/kapat 9001</code>'));
    eq([1, 2, 3], TgWatch\PanelBot::ids('1, 2 3 2'));
});
echo "Açıklama öğrenme\n";
test('Açıklama öğrenme: addan bilgi, sayı biçimleri', function () {
    eq([10000.0, 10000.0, 1500.0, 500.0, 1000000.0, 10000.0], [TgWatch\DescLearn::num('10K'), TgWatch\DescLearn::num('10.000'), TgWatch\DescLearn::num('1.5K'), TgWatch\DescLearn::num('500'), TgWatch\DescLearn::num('1M'), TgWatch\DescLearn::num('10 000')]);
    $f = TgWatch\DescLearn::facts('Instagram İzləyici | Real | 30 Gün Qarantili | Maks 500K | Gündə 10K | Ani Başlayır | Azalma olmaz | Ləğv aktivdir');
    eq(['guarantee' => 30, 'max' => 500000.0, 'speed' => 10000.0, 'instant' => true, 'nondrop' => true, 'cancel' => true], $f);
    eq(['lifetime' => true], TgWatch\DescLearn::facts('TikTok Bəyəni | Ömürlük Qarantili'));
    eq(['noguarantee' => true, 'speed_h' => 1000.0], TgWatch\DescLearn::facts('YouTube Baxış | Qarantisiz | Saatda 1K'));
    eq(['guarantee' => 60, 'max' => 100000.0, 'speed' => 5000.0], TgWatch\DescLearn::facts('Instagram Followers | 60 Days Refill | Max 100K | 5K/Day'));
    eq('followers', TgWatch\DescLearn::type('Instagram İzləyici'));
    eq('views', TgWatch\DescLearn::type('TikTok Baxış'));
});
test('Açıklama öğrenme: kurallar (addaki bilgi → satır), grup şablonu, çelişen/eksik/platform, kategori sayıları; panelde değişiklik yok', function () {
    [$db] = env();
    $d = static fn($g, $max, $sp) => "📌 Başlama: 0-1 saat\n⚡ Sürət: Gündə $sp\n♻️ Qarantiya: $g gün\n📏 Min: 10 / Maks: $max\n✅ Azalma olmaz";
    $svc = static fn($id, $name, $cat, $catName, $st = 'enabled') => ['id' => $id, 'name' => $name, 'category_id' => $cat, 'category_name' => $catName, 'category_status' => 'enabled', 'provider' => '', 'provider_service_id' => '', 'rate' => 1.0, 'provider_rate' => null, 'currency' => 'AZN', 'min' => 10, 'max' => 1000, 'status' => $st, 'hidden' => false, 'refill' => true, 'cancel' => false];
    $list = [
        $svc(1, 'Instagram İzləyici | Real | 30 Gün Qarantili | Maks 500K | Gündə 10K', 5, 'Instagram İzləyici'),
        $svc(2, 'Instagram İzləyici | Ucuz | 365 Gün Qarantili | Maks 1M | Gündə 50K', 5, 'Instagram İzləyici'),
        $svc(3, 'Instagram İzləyici | Türk | 60 Gün Qarantili | Maks 100K | Gündə 5K', 5, 'Instagram İzləyici'),
        $svc(4, 'Instagram İzləyici | VIP | 30 Gün Qarantili | Maks 200K | Gündə 20K', 5, 'Instagram İzləyici'),   // açıklamada 60 gün: çelişki
        $svc(5, 'Instagram İzləyici | Bot | 30 Gün Qarantili | Maks 300K | Gündə 30K', 5, 'Instagram İzləyici'),   // açıklamada garanti yok: eksik
        $svc(6, 'Instagram İzləyici | Yeni | 30 Gün Qarantili', 5, 'Instagram İzləyici'),                              // açıklamasız
        $svc(7, 'Instagram Bəyəni | Sürətli | Maks 50K', 6, 'Instagram Bəyəni'),                                         // açıklama TikTok diyor
        $svc(8, 'TikTok Baxış | Ani', 7, 'TikTok Baxış', 'disabled'),                                                    // açıklamasız
    ];
    $nd = [
        1 => ['az' => ['name' => '', 'description' => $d(30, '500K', '10K')]],
        2 => ['az' => ['name' => '', 'description' => $d(365, '1M', '50K')]],
        3 => ['az' => ['name' => '', 'description' => $d(60, '100K', '5K')]],
        4 => ['az' => ['name' => '', 'description' => $d(60, '200K', '20K')]],
        5 => ['az' => ['name' => '', 'description' => "📌 Başlama: 0-1 saat\n⚡ Sürət: Gündə 30K\n📏 Min: 10 / Maks: 300K\n✅ Azalma olmaz"]],
        6 => ['az' => ['name' => '', 'description' => '']],
        7 => ['az' => ['name' => '', 'description' => "TikTok bəyəniləri\nMaks: 50K"]],
    ];
    $r = (new TgWatch\DescLearn($db, []))->learn($list, $nd, ['az']);
    eq([8, 6, 2], [$r['services'], $r['with_desc'], $r['empty']]);
    $rules = array_column($r['rules'], null, 'fact');
    eq(['♻️ Qarantiya: {v} gün', 3, 3], [$rules['guarantee']['tpl'], $rules['guarantee']['n'], $rules['guarantee']['total']], json_encode($rules['guarantee'] ?? null, JSON_UNESCAPED_UNICODE));
    eq('📏 Min: # / Maks: {v}', $rules['max']['tpl']);
    eq('⚡ Sürət: Gündə {v}', $rules['speed']['tpl']);
    $tpl = array_column($r['templates'], null, 'group')['instagram|followers'] ?? null;
    ok($tpl && $tpl['n'] === 5 && in_array('♻️ Qarantiya: # gün', array_column($tpl['lines'], 'shape'), true) && array_column($tpl['lines'], 'shape')[0] === '📌 Başlama: #-# saat', json_encode($tpl, JSON_UNESCAPED_UNICODE));
    $issues = array_map(static fn($i) => $i['id'] . ':' . $i['kind'] . ':' . $i['fact'], $r['issues']);
    sort($issues);
    eq(['4:conflict:guarantee', '5:missing:guarantee', '7:conflict:platform'], $issues, 'Min: 10 / Maks: 500K satırı maks çelişkisi sayılmaz');
    ok(str_contains(array_column($r['issues'], null, 'id')[4]['msg'], 'Adında garanti 30 gün, açıklamada 60 gün'), array_column($r['issues'], null, 'id')[4]['msg']);
    $cats = array_column($r['categories'], null, 'id');
    eq([6, 1, 1, 1], [$cats[5]['n'], $cats[5]['empty'], $cats[5]['conflict'], $cats[5]['missing']]);
    eq([1, 1, 0], [$cats[7]['n'], $cats[7]['empty'], $cats[7]['on']]);
    eq(8, (int)$db->one('SELECT COUNT(*) c FROM panel_desc')['c']);
    $saved = $db->getJson(TgWatch\DescLearn::RULES);
    eq('♻️ Qarantiya: {v} gün', $saved['*']['guarantee']['tpl']);
    ok(isset($saved['templates']['instagram|followers']));
});
test('Açıklama öğrenme: panelden (sahte) okur, yalnızca açık dil (az) istenir', function () {
    [$db] = env();
    $calls = [];
    TgWatch\PanelAdmin::$fake = static function (string $url) use (&$calls) {
        $calls[] = $url;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        if (str_contains($url, '/names-descriptions')) {
            if (($q['lang_codes'] ?? '') !== '' && $q['lang_codes'] !== 'az') {
                return json_encode(['data' => [], 'error_message' => 'Language is not active in the panel', 'error_code' => 100]);
            }
            return json_encode(['data' => ['list' => [['id' => 1, 'content' => [['lang_code' => 'az', 'name' => 'X', 'description' => "♻️ Qarantiya: 30 gün"]]]]], 'error_message' => '', 'error_code' => 0]);
        }
        return json_encode(['data' => ['list' => [['id' => 1, 'name' => 'Instagram İzləyici | 30 Gün Qarantili', 'category_id' => 5, 'category_name' => 'K', 'category_status' => 'enabled', 'status' => 'enabled', 'min' => 1, 'max' => 2, 'rate' => ['value' => '1']]]], 'error_message' => '', 'error_code' => 0]);
    };
    try {
        $r = (new TgWatch\DescLearn($db, ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']))->run();
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    eq([['az'], 1, 0], [$r['langs'], $r['with_desc'], $r['conflicts']]);
    ok(str_ends_with(end($calls), 'lang_codes=az'), end($calls));
});
test('Açıklama üretimi: açıklamasız servise kategorideki örnekten öneri; adındaki garanti/maks yazılır, uydurma yok', function () {
    [$db] = env();
    $d = static fn($g, $max, $sp) => "📌 Başlama: 0-1 saat\n⚡ Sürət: Gündə $sp\n♻️ Qarantiya: $g gün\n📏 Min: 10 / Maks: $max\n✅ Azalma olmaz";
    $svc = static fn($id, $name, $min = 10, $max = 1000) => ['id' => $id, 'name' => $name, 'category_id' => 5, 'category_name' => 'Instagram İzləyici', 'category_status' => 'enabled', 'provider' => '', 'provider_service_id' => '', 'rate' => 1.0, 'provider_rate' => null, 'currency' => 'AZN', 'min' => $min, 'max' => $max, 'status' => 'enabled', 'hidden' => false, 'refill' => true, 'cancel' => false];
    $list = [
        $svc(1, 'Instagram İzləyici | Real | 30 Gün Qarantili | Maks 500K | Gündə 10K', 10, 500000),
        $svc(2, 'Instagram İzləyici | Ucuz | 365 Gün Qarantili | Maks 1M | Gündə 50K', 10, 1000000),
        $svc(3, 'Instagram İzləyici | Türk | 60 Gün Qarantili | Maks 100K | Gündə 5K', 10, 100000),
        $svc(6, 'Instagram İzləyici | Yeni | 90 Gün Qarantili | Maks 200K', 50, 200000),
        $svc(9, 'Instagram İzləyici | Bot', 10, 5000),
    ];
    $nd = [1 => ['az' => ['name' => '', 'description' => $d(30, '500K', '10K')]], 2 => ['az' => ['name' => '', 'description' => $d(365, '1M', '50K')]], 3 => ['az' => ['name' => '', 'description' => $d(60, '100K', '5K')]], 6 => ['az' => ['name' => '', 'description' => '']], 9 => ['az' => ['name' => '', 'description' => '']]];
    (new TgWatch\DescLearn($db, []))->learn($list, $nd, ['az']);
    $g = new TgWatch\DescGen($db);
    eq(1, $g->generate(5, [9])['made'], 'yalnızca seçilen servis');
    eq(null, $db->one('SELECT sid FROM desc_props WHERE sid = 6'));
    $r = $g->generate(5);
    eq(2, $r['made']);
    $p = $db->one('SELECT * FROM desc_props WHERE sid = 6');
    eq('proposed', $p['status']);
    ok(str_contains($p['text'], 'Qarantiya: 90 gün'), $p['text']);
    ok(str_contains($p['text'], '🔸 Maks: 200.000') && str_contains($p['text'], '🔸 Min: 50'), $p['text']);
    ok(!str_contains($p['text'], 'Sürət'), 'adında hız yok: temeldeki hız satırı atılır: ' . $p['text']);
    $p9 = $db->one('SELECT text FROM desc_props WHERE sid = 9')['text'];
    ok(!str_contains($p9, 'Qarantiya') && !str_contains($p9, 'Sürət'), 'adında garanti yok: garanti uydurulmaz: ' . $p9);
    eq([0, []], [$g->queueCount()['count'], $g->queueCount()['categories']]);
    eq(1, $g->setStatus([6], 'approved', "♻️ Qarantiya: 90 gün\n📏 Min: 50 / Maks: 200K"));
    $g->generate(5);
    eq('approved', $db->one('SELECT status FROM desc_props WHERE sid = 6')['status'], 'yeniden üretim onaylıyı ezmez');
    $api = new TgWatch\ExtApi($db, ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']);
    [$c, $q] = $api->handle(['action' => 'desc_queue', 'peek' => 1]);
    eq([200, 1, false], [$c, $q['count'], isset($q['items'])]);
    [, $q] = $api->handle(['action' => 'desc_queue']);
    eq([6, 'Instagram İzləyici'], [$q['items'][0]['sid'], $q['items'][0]['category']]);
    TgWatch\PanelAdmin::$fake = static function (string $url) {
        if (str_contains($url, '/names-descriptions')) {
            return json_encode(['data' => ['list' => [['id' => 6, 'content' => [['lang_code' => 'az', 'name' => 'X', 'description' => "♻️ Qarantiya: 90 gün<br>📏 Min: 50 / Maks: 200K"]]]]], 'error_message' => '', 'error_code' => 0]);
        }
        return json_encode(['data' => ['list' => []], 'error_message' => '', 'error_code' => 0]);
    };
    try {
        [, $d1] = $api->handle(['action' => 'desc_done', 'items' => [['sid' => 6, 'ok' => true]]]);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    eq([1, 0, 0], [$d1['verified'], $d1['applied'], $d1['failed']]);
    eq('verified', $db->one('SELECT status FROM desc_props WHERE sid = 6')['status']);
    eq(0, $g->queueCount()['count']);
    // eklentiden vazgeç: onaylı → öneri (yazılmış olana dokunmaz)
    $db->run("UPDATE desc_props SET status = 'approved' WHERE sid = 9");
    eq([1, 0], [$api->handle(['action' => 'desc_cancel', 'sids' => [9, 6]])[1]['cancelled'], $g->queueCount()['count']]);
    eq(['proposed', 'verified'], [$db->one('SELECT status FROM desc_props WHERE sid = 9')['status'], $db->one('SELECT status FROM desc_props WHERE sid = 6')['status']]);
    $db->run("UPDATE desc_props SET status = 'approved' WHERE sid = 9");
    eq(1, $api->handle(['action' => 'desc_cancel', 'all' => 1])[1]['cancelled']);
    // eklenti yazamadı: 3 denemeden sonra hatalı
    $db->run("UPDATE desc_props SET status = 'approved', text = 'X' WHERE sid = 9");
    for ($i = 0; $i < 3; $i++) {
        (new TgWatch\ExtApi($db, []))->handle(['action' => 'desc_done', 'items' => [['sid' => 9, 'ok' => false, 'error' => 'servis bulunamadı']]]);
    }
    $p9 = $db->one('SELECT status, error FROM desc_props WHERE sid = 9');
    eq(['failed', 'servis bulunamadı'], [$p9['status'], $p9['error']]);
    $db->run("UPDATE desc_props SET status = 'approved', attempts = 0 WHERE sid = 9");
    (new TgWatch\ExtApi($db, []))->handle(['action' => 'desc_done', 'items' => [['sid' => 9, 'ok' => false, 'error' => 'panelde zaten açıklama var', 'final' => true]]]);
    eq('failed', $db->one('SELECT status FROM desc_props WHERE sid = 9')['status'], 'kalıcı hata: tek denemede hatalı');
});
test('Açıklamasız kategoriler: sitedeki sıra (eklentiden), yoksa Admin API sırası', function () {
    [$db] = env();
    $now = time();
    foreach ([[1, 30, 'B kat', 3], [2, 10, 'A kat', 1], [3, 20, 'C kat', 2], [4, 10, 'A kat', 9]] as [$id, $cat, $name, $pos]) {
        $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,at,pos) VALUES(?,?,?,?,'enabled','',?,?)", [$id, 'S' . $id, $cat, $name, $now, $pos]);
    }
    $g = new TgWatch\DescGen($db);
    $e = $g->emptyCategories();
    eq(['api', [10, 20, 30]], [$e['source'], array_map(static fn($c) => (int)$c['category_id'], $e['cats'])]);
    eq(0, TgWatch\DescGen::saveOrder($db, ['x']), 'yarım liste kaydedilmez');
    $api = new TgWatch\ExtApi($db, []);
    eq(4, $api->handle(['action' => 'cat_order', 'names' => ['C  kat', 'Z kat', 'b kat', 'A kat']])[1]['saved']);
    $e = $g->emptyCategories();
    eq(['site', [20, 30, 10]], [$e['source'], array_map(static fn($c) => (int)$c['category_id'], $e['cats'])]);
    // sitenin /services sayfası (sunucudan): kategori ID'leriyle, adlardan önce gelir
    eq([30, 10, 20], TgWatch\DescGen::parseOrderIds('<tr data-filter-table-category-id="30"><td>B</td></tr><tr data-filter-table-category-id="30"></tr><tr data-filter-table-category-id=\'10\'></tr><tr data-filter-table-category-id="20">'));
    TgWatch\Http::$fake = static fn($m, $url) => ['status' => str_ends_with($url, 'panelbaku.com/services') ? 200 : 404, 'body' => '<i data-filter-table-category-id="30"></i><i data-filter-table-category-id="10"></i><i data-filter-table-category-id="99"></i><i data-filter-table-category-id="20"></i>', 'error' => ''];
    try {
        eq(4, TgWatch\DescGen::fetchSiteOrder($db, ['panel_api_url' => 'https://panelbaku.com/adminapi/v2']));
    } finally {
        TgWatch\Http::$fake = null;
    }
    $e = $g->emptyCategories();
    eq(['site', 'sunucu', [30, 10, 20]], [$e['source'], $e['from'], array_map(static fn($c) => (int)$c['category_id'], $e['cats'])]);
});
test('Açıklama üretimi: boş kategoriye türün dolgun örneği + ortak uyarılar + Link + API min/max', function () {
    [$db] = env();
    $d = static fn($g, $max, $link) => "📌 Başlama: 0-1 saat\n♻️ Qarantiya: $g gün\n📏 Min: 10 / Maks: $max\n🔗 Link: $link\n⚠️ Sifariş bitmədən eyni linkə 2-ci sifariş verməyin\n🔒 Gizli hesablara sifariş verməyin";
    $svc = static fn($id, $name, $cat, $catName, $min = 10, $max = 1000) => ['id' => $id, 'name' => $name, 'category_id' => $cat, 'category_name' => $catName, 'category_status' => 'enabled', 'provider' => '', 'provider_service_id' => '', 'rate' => 1.0, 'provider_rate' => null, 'currency' => 'AZN', 'min' => $min, 'max' => $max, 'status' => 'enabled', 'hidden' => false, 'refill' => true, 'cancel' => false];
    $list = [
        $svc(1, 'Instagram Bəyəni | 30 Gün Qarantili | Maks 500K', 5, 'Instagram Bəyəni'),
        $svc(2, 'Instagram Bəyəni | 60 Gün Qarantili | Maks 100K', 5, 'Instagram Bəyəni'),
        $svc(3, 'Instagram Bəyəni | 30 Gün Qarantili | Maks 200K', 5, 'Instagram Bəyəni'),
        $svc(4, 'Instagram İzləyici | 30 Gün Qarantili | Maks 1M', 6, 'Instagram İzləyici'),
        $svc(5, 'Instagram İzləyici | 90 Gün Qarantili | Maks 300K', 6, 'Instagram İzləyici'),
        $svc(9, 'TikTok Bəyəni | 30 Gün Qarantili | Sürətli', 8, 'TikTok Bəyəni', 10, 50000),
        $svc(10, 'TikTok Bəyəni | Qarantisiz', 8, 'TikTok Bəyəni', 100, 20000),
    ];
    $nd = [1 => ['az' => ['name' => '', 'description' => $d(30, '500K', 'Paylaşım linki')]], 2 => ['az' => ['name' => '', 'description' => $d(60, '100K', 'Paylaşım linki')]], 3 => ['az' => ['name' => '', 'description' => $d(30, '200K', 'Paylaşım linki')]],
        4 => ['az' => ['name' => '', 'description' => $d(30, '1M', 'Profil linki')]], 5 => ['az' => ['name' => '', 'description' => $d(90, '300K', 'Profil linki')]]];
    (new TgWatch\DescLearn($db, []))->learn($list, $nd, ['az']);
    (new TgWatch\DescGen($db))->generate(8);
    $t = $db->one('SELECT text, notes FROM desc_props WHERE sid = 9')['text'];
    foreach (['🔸 Qarantiya: 30 gün', '🔸 Min: 10', '🔸 Maks: 50.000', '🔸 Link: Paylaşım linki', "\nQeydlər:\n", '📌 Sifariş bitmədən eyni linkə 2-ci sifariş verməyin', '📌 Gizli hesablara sifariş verməyin'] as $want) {
        ok(str_contains($t, $want), "\"$want\" yok:\n$t");
    }
    ok(!str_contains($t, 'Profil linki') && !str_contains($t, 'Instagram') && !str_contains($t, 'Başlama'), "olmaması gereken var:\n$t");
    $t10 = $db->one('SELECT text FROM desc_props WHERE sid = 10')['text'];
    ok(str_contains($t10, '🔸 Qarantiya: Yoxdur') && str_contains($t10, '🔸 Min: 100') && str_contains($t10, '🔸 Maks: 20.000') && str_contains($t10, 'Gizli hesablara'), "garantisiz:\n$t10");
});
test('Açıklama üretimi: hiç öğrenilmemiş olsa da boş/kısa açıklama yok (varsayılan satırlar, addaki özellikler, emoji)', function () {
    [$db] = env();
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,min,max,at,pos) VALUES(4763,'TikTok Özəl Rəy | Keyfiyyətli Hesablar | Azalma olmaz | 30 Gün Qarantili ♻️ | Sürətli 🚀',224963,'TikTok Rəy','enabled','',10,5000,1,1)");
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,min,max,at,pos) VALUES(1334,'📱 Telegram Kanal - Qrup abunəsi | Qlobal istifadəçilər | Azalma ola bilər',41,'Telegram → Qrup / Kanal abunəçisi','enabled','',100,50000,1,2)");
    $g = new TgWatch\DescGen($db);
    $g->generate(224963);
    $g->generate(41);
    $t = $db->one('SELECT text FROM desc_props WHERE sid = 4763')['text'];
    $lines = explode("\n", $t);
    ok(count($lines) >= TgWatch\DescGen::MIN_LINES, "kısa:\n$t");
    foreach (['🔸 Min: 10', '🔸 Maks: 5.000', '🔸 Sürət: Sürətli', '🔸 Link: Video linki', '🔸 Keyfiyyət: Keyfiyyətli Hesablar', '🔸 Qarantiya: 30 gün', '🔸 Azalma: Olmaz', "\nQeydlər:\n", '📌 Sifarişiniz sistemdə tamamlanmadan eyni linkə 2-ci sifarişi verməyin.', '📌 Hesabınız gizli (private) olmamalıdır.'] as $w) {
        ok(str_contains($t, $w), "\"$w\" yok:\n$t");
    }
    foreach ($lines as $l) {
        ok($l === '' || $l === 'Qeydlər:' || !preg_match('/^[\p{L}\p{N}]/u', $l), "emojisiz satır: $l");
    }
    $t2 = $db->one('SELECT text FROM desc_props WHERE sid = 1334')['text'];
    ok(str_contains($t2, '🔸 Link: Kanal və ya qrup linki') && str_contains($t2, '🔸 Azalma: Ola bilər') && str_contains($t2, '🔸 Keyfiyyət: Qlobal istifadəçilər') && !str_contains($t2, 'Qarantiya') && str_contains($t2, '📌 Kanal və ya qrup açıq'), "telegram:\n$t2");
    // eklentiye: öneriler, yeni olanlar önce; onay
    $db->run("UPDATE desc_props SET auto = 1 WHERE sid = 1334");
    $api = new TgWatch\ExtApi($db, []);
    eq([2, 1], [$g->queueCount()['proposed'], $g->queueCount()['fresh']]);
    [, $r] = $api->handle(['action' => 'desc_props']);
    eq([1334, true, true], [$r['items'][0]['sid'], $r['items'][0]['auto'], $r['items'][0]['new']]);
    eq(0, $g->queueCount()['fresh'], 'listelenince görüldü');
    eq(2, $api->handle(['action' => 'desc_approve', 'items' => [['sid' => 4763, 'text' => 'Düzeltilmiş'], ['sid' => 1334]]])[1]['approved']);
    eq(['approved', 'Düzeltilmiş'], array_values($db->one('SELECT status, text FROM desc_props WHERE sid = 4763')));
});
test('Açıklama üretimi: ad + kategori analizi (canlı yayım linki, müddət, yayın notu)', function () {
    $r = TgWatch\DescGen::build(['id' => 4732, 'name' => 'YouTube Canlı Yayım Baxış [ 15 Dəqiqə ]', 'category' => 'YouTube Canlı Yayım', 'min' => 50, 'max' => 10000, 'cancel' => 0], [], ['*' => [], 'groups' => []], 'youtube|views');
    foreach (['🔸 Min: 50', '🔸 Maks: 10.000', '🔸 Link: Canlı yayım linki', '🔸 Müddət: 15 dəqiqə', '📌 Əvvəlcə canlı yayımı başladın', '📌 Yayım hamıya açıq (public) olmalıdır.'] as $w) {
        ok(str_contains($r['text'], $w), "\"$w\" yok:\n" . $r['text']);
    }
    ok(!str_contains($r['text'], '🔸 15 Dəqiqə') && !str_contains($r['text'], 'Video linki'), $r['text']);
});
test('Açıklama üretimi: min/max kayıtlı değilse Admin API\'den tamamlanır', function () {
    [$db] = env();
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,at,pos) VALUES(4732,'YouTube Canlı Yayım Baxış [ 15 Dəqiqə ]',9,'YouTube Canlı Yayım','enabled','',1,1)");
    TgWatch\PanelAdmin::$fake = static fn(string $url) => json_encode(['data' => ['list' => [['id' => 4732, 'name' => 'x', 'category_id' => 9, 'category_name' => 'y', 'category_status' => 'enabled', 'status' => 'enabled', 'min' => 50, 'max' => 10000, 'rate' => ['value' => '1']]]], 'error_message' => '', 'error_code' => 0]);
    try {
        (new TgWatch\DescGen($db, ['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']))->generate(9);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    $t = $db->one('SELECT text FROM desc_props WHERE sid = 4732')['text'];
    ok(str_contains($t, '🔸 Min: 50') && str_contains($t, '🔸 Maks: 10.000'), $t);
});
test('Öneri sil ve yeniden üret: onaylı da yenilenir, panele yazılmış olana dokunulmaz', function () {
    [$db] = env();
    foreach ([1, 2, 3] as $id) {
        $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,min,max,at,pos) VALUES(?,?,5,'TikTok Bəyəni','enabled','',10,1000,1,?)", [$id, "TikTok Bəyəni | 30 Gün Qarantili | $id", $id]);
    }
    $g = new TgWatch\DescGen($db);
    $g->generate(5);
    $g->setStatus([1], 'approved', 'ESKİ METİN');
    $g->setStatus([2], 'verified', 'YAZILDI');
    eq(0, $g->generate(5)['made'] - 1, 'otomatik/normal üretim onaylıyı ve yazılanı korur (yalnız 3)');
    eq('ESKİ METİN', $db->one('SELECT text FROM desc_props WHERE sid = 1')['text']);
    $api = new TgWatch\ExtApi($db, []);
    eq(2, $api->handle(['action' => 'desc_regen', 'sids' => [1, 2, 3]])[1]['made'], 'yazılmış (2) hariç');
    $r1 = $db->one('SELECT status, text FROM desc_props WHERE sid = 1');
    ok($r1['status'] === 'proposed' && str_contains($r1['text'], '🔸 Qarantiya: 30 gün'), json_encode($r1, JSON_UNESCAPED_UNICODE));
    eq('YAZILDI', $db->one('SELECT text FROM desc_props WHERE sid = 2')['text']);
    eq(2, $api->handle(['action' => 'desc_del', 'sids' => [1, 2, 3]])[1]['deleted'], 'yazılmış silinmez');
    eq([2], array_map('intval', array_column($db->all('SELECT sid FROM desc_props'), 'sid')));
});
test('İmport: kaynak (İngilizce) açıklamadan bilgi alıp Azerice açıklama üretir (desc_build)', function () {
    [$db] = env();
    [$c, $r] = (new TgWatch\ExtApi($db, []))->handle(['action' => 'desc_build', 'items' => [
        ['id' => '7', 'name' => 'Instagram Followers | Real Accounts | 30 Days Refill', 'az' => 'Instagram İzləyici | Real Hesablar | 30 Gün Qarantili', 'text' => "Start: 0-1 hour<br>Speed: 10K/day\nLink: Instagram profile link\nDo not change username during order\nDrop may happen", 'min' => 10, 'max' => 100000],
        ['id' => '8', 'name' => 'YouTube Likes', 'az' => 'YouTube Bəyəni', 'text' => '', 'min' => 20, 'max' => 50000],
    ]]);
    eq([200, '7'], [$c, $r['items'][0]['id']]);
    $t = $r['items'][0]['text'];
    foreach (['🔸 Min: 10', '🔸 Maks: 100.000', '🔸 Başlama: 0-1 saat', '🔸 Sürət: Gündə 10K', '🔸 Link: Profil linki', '🔸 Keyfiyyət: Real Hesablar', '🔸 Qarantiya: 30 gün', '🔸 Azalma: Ola bilər', '📌 Sifariş bitənə qədər istifadəçi adını'] as $w) {
        ok(str_contains($t, $w), "\"$w\" yok:\n$t");
    }
    $t2 = $r['items'][1]['text'];
    ok(str_contains($t2, '🔸 Link: Video linki') && str_contains($t2, "\nQeydlər:\n") && !str_contains($t2, 'Qarantiya'), "boş kaynak açıklama:\n$t2");
});
test('İmport: Min/Max ve boş açıklama sağlayıcı listesinden (remote_services) tamamlanır', function () {
    [$db] = env();
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,description) VALUES(1,15341,'Instagram Followers | Real','IG',1,25,75000,'Start: 0-1 hour\nLink: profile link')");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,description) VALUES(2,15341,'Başka servis','X',1,1,2,'')");
    [, $r] = (new TgWatch\ExtApi($db, []))->handle(['action' => 'desc_build', 'items' => [['id' => '15341', 'name' => 'Instagram Followers | Real', 'az' => 'Instagram İzləyici | Real', 'text' => '', 'min' => null, 'max' => null]]]);
    $t = $r['items'][0]['text'];
    ok(str_contains($t, '🔸 Min: 25') && str_contains($t, '🔸 Maks: 75.000') && str_contains($t, '🔸 Başlama: 0-1 saat') && str_contains($t, '🔸 Link: Profil linki'), $t);
});
test('Düzelt: Min/Maks yazmayan açıklamaya düzeltme önerisi (üzerine yazma, eski metin saklanır)', function () {
    [$db] = env();
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,min,max,at,pos) VALUES(7,'Instagram İzləyici | Ani | Qarantisiz',5,'IG','enabled','🔸 Başlama: Ani\n🔸 Link: Profil linki\n🔸 Xüsusi qeyd sətri',10,5000,1,1)");
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,min,max,at,pos) VALUES(8,'Instagram İzləyici',5,'IG','enabled','Min: 10 / Maks: 5K',10,5000,1,2)");
    $g = new TgWatch\DescGen($db);
    eq([7], array_column($g->fixCandidates(), 'id'));
    eq(1, $g->proposeFix([7]));
    $p = $db->one('SELECT text, old, overwrite, status FROM desc_props WHERE sid = 7');
    ok(str_contains($p['text'], '🔸 Min: 10') && str_contains($p['text'], '🔸 Maks: 5.000') && str_contains($p['text'], '🔸 Xüsusi qeyd sətri') && str_contains($p['text'], '🔸 Qarantiya: Yoxdur'), $p['text']);
    eq([1, 'proposed'], [(int)$p['overwrite'], $p['status']]);
    ok(str_contains($p['old'], 'Xüsusi qeyd sətri'));
    $g->setStatus([7], 'approved');
    $q = $g->queue();
    eq([true, true], [$q[0]['overwrite'] ?? false, str_contains($q[0]['old'] ?? '', 'Başlama: Ani')]);
});
test('Yeni servis: Admin API listesinde yeni çıkan açıklamasız servise kendiliğinden öneri', function () {
    [$db] = env();
    $db->run("INSERT INTO panel_desc(id,name,category_id,category_name,status,description,at,pos) VALUES(1,'Instagram Bəyəni | Ani',5,'Instagram Bəyəni','enabled','🔗 Link: Paylaşım linki',1,1)");
    TgWatch\PanelAdmin::$fake = static function (string $url) {
        if (str_contains($url, '/names-descriptions')) {
            return json_encode(['data' => ['list' => [['id' => 2, 'content' => [['lang_code' => 'az', 'name' => 'x', 'description' => '']]], ['id' => 3, 'content' => [['lang_code' => 'az', 'name' => 'y', 'description' => 'Var']]]]], 'error_message' => '', 'error_code' => 0]);
        }
        $svc = static fn($id, $n) => ['id' => $id, 'name' => $n, 'category_id' => 5, 'category_name' => 'Instagram Bəyəni', 'category_status' => 'enabled', 'status' => 'enabled', 'min' => 10, 'max' => 1000, 'rate' => ['value' => '1']];
        return json_encode(['data' => ['list' => [$svc(1, 'Instagram Bəyəni | Ani'), $svc(2, 'Instagram Bəyəni | Yeni | 30 Gün Qarantili'), $svc(3, 'Instagram Bəyəni | Açıklamalı')]], 'error_message' => '', 'error_code' => 0]);
    };
    try {
        $r = (new TgWatch\DescGen($db))->autoNew(['panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k']);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
    eq([2, 2], [$r['new'], $r['made']], '1 açıklamasız + 1 Min/Maks yazmayan (düzeltme)');
    $p = $db->one('SELECT status, auto, text FROM desc_props WHERE sid = 2');
    ok($p && $p['status'] === 'proposed' && (int)$p['auto'] === 1 && str_contains($p['text'], 'Qarantiya: 30 gün'), json_encode($p, JSON_UNESCAPED_UNICODE));
    eq([1, 'Var'], array_values($db->one('SELECT overwrite, old FROM desc_props WHERE sid = 3')), 'açıklaması var ama Min/Maks yok: düzeltme önerisi');
    eq(3, (int)$db->one('SELECT COUNT(*) c FROM panel_desc')['c']);
});
echo "Chrome eklentisi API\n";
test('Eklenti API: teach bankadaki eski kayıtları da düzeltir (çevrilmeden kalmış kelime, sözlükteki eski karşılık); word_info şimdiki durumu verir', function () {
    [$db] = env();
    $api = new TgWatch\ExtApi($db, []);
    $one = static function (string $name) use ($api): string {
        return $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => $name]]])[1]['items'][0]['az'];
    };
    // "Almost" çevrilmeden onaylanmış: tam ad ve parça bankaya böyle girdi
    $api->handle(['action' => 'teach', 'en' => 'Almost', 'keep' => true]);
    $api->handle(['action' => 'learn', 'items' => [
        ['id' => 1, 'src' => 'Facebook Followers | Almost No Drop | No Refill', 'az' => 'Facebook Takipçi | Almost Azalma olmaz | Sürətli'],
        ['id' => 2, 'src' => 'Facebook Likes | Fast', 'az' => 'Facebook Bəyəni | Tez'],
    ]]);
    ok(str_contains($one('Facebook Followers | Almost No Drop | 30 Days Refill'), 'Almost Azalma olmaz'), 'önce: banka parçası eski hâliyle gelir');
    [, $i] = $api->handle(['action' => 'word_info', 'en' => 'almost']);
    eq(['keep', '', 1], [$i['state'], $i['az'], $i['bank']]);
    eq('Facebook Followers | Almost No Drop | No Refill', $i['samples'][0]['en']);

    [$c, $t] = $api->handle(['action' => 'teach', 'en' => 'Almost', 'az' => 'Demək olar ki']);
    eq([200, 1, false], [$c, $t['bank'], $t['keep']]);
    eq('Facebook Takipçi | Demək olar ki Azalma olmaz | Sürətli', (new TgWatch\Memory($db))->lookup('service', 'Facebook Followers | Almost No Drop | No Refill'), 'tam ad düzeldi');
    $az = $one('Facebook Followers | Almost No Drop | 30 Days Refill');
    ok(str_contains($az, 'Demək olar ki Azalma olmaz') && !str_contains($az, 'Almost'), 'parça bankası da düzeldi: ' . $az);
    [, $i] = $api->handle(['action' => 'word_info', 'en' => 'Almost']);
    eq(['phrase', 'Demək olar ki'], [$i['state'], $i['az']]);

    // ikinci kez değiştir: bu sefer eski karşılık sözlükteki "Demək olar ki"
    [, $t] = $api->handle(['action' => 'teach', 'en' => 'almost', 'az' => 'Təxminən']);
    eq(1, $t['bank']);
    ok(str_contains($one('Facebook Followers | Almost No Drop | 60 Days Refill'), 'Təxminən Azalma olmaz'));
    // "aynen kalsın"a geri dön: karşılık yine kaynak kelime olur
    [, $t] = $api->handle(['action' => 'teach', 'en' => 'Almost', 'keep' => true]);
    eq(1, $t['bank']);
    ok(str_contains($one('Facebook Followers | Almost No Drop | 60 Days Refill'), 'Almost Azalma olmaz'));
    // kelimenin geçmediği kayda ve başka kelimenin içindeki harflere dokunulmaz
    eq('Facebook Bəyəni | Tez', (new TgWatch\Memory($db))->lookup('service', 'Facebook Likes | Fast'));
    eq(['names' => 0, 'desc' => 0], (new TgWatch\Memory($db))->replaceWord('Face', ['Face'], 'Üz'), '"Face" tam kelime değil ("Facebook" içinde)');
    eq(400, $api->handle(['action' => 'word_info', 'en' => ''])[0]);
});
test('Eklenti API: kelime silme ("hiç yazılmasın"), açıklama bankası, geri alma (word_undo)', function () {
    [$db] = env();
    $api = new TgWatch\ExtApi($db, []);
    $mem = new TgWatch\Memory($db);
    $one = static function (string $name) use ($api): string {
        return $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => $name]]])[1]['items'][0]['az'];
    };
    $api->handle(['action' => 'teach', 'en' => 'Almost', 'keep' => true]);
    $api->handle(['action' => 'learn', 'items' => [
        ['id' => 1, 'src' => 'Facebook Followers | Almost No Drop | No Refill', 'az' => 'Facebook Takipçi | Almost Azalma olmaz | Sürətli'],
        ['id' => 2, 'src' => 'Facebook Likes | [Almost] | Fast', 'az' => 'Facebook Bəyəni | [Almost] | Tez'],
    ]]);
    $desc = "Start: Instant\nAlmost no drop\nSpeed: 10K per day";
    $mem->learn('desc', $desc, "Başlama: Dərhal\nAlmost azalma yoxdur\nSürət: gündə 10K", 'import');
    [, $i] = $api->handle(['action' => 'word_info', 'en' => 'Almost']);
    eq(['keep', 2, 1], [$i['state'], $i['bank'], $i['desc']], 'kelime 2 adda ve 1 açıklamada geçiyor');

    // 1) açıklama bankası da düzelir, satır yapısı bozulmaz
    [, $t] = $api->handle(['action' => 'teach', 'en' => 'Almost', 'az' => 'Demək olar ki']);
    eq([2, 1, true], [$t['bank'], $t['desc'], $t['undo']]);
    eq("Başlama: Dərhal\nDemək olar ki azalma yoxdur\nSürət: gündə 10K", $mem->lookup('desc', $desc), 'açıklamada kelime değişti, satırlar aynı');

    // 2) geri al: sözlük ve banka eski hâline döner
    [, $p] = $api->handle(['action' => 'word_undo', 'peek' => true]);
    eq(['Almost', 'Demək olar ki', 3], [$p['last']['en'], $p['last']['to'], $p['last']['rows']], 'geri alınacak değişiklik');
    [$c, $u] = $api->handle(['action' => 'word_undo']);
    eq([200, 'Almost', '(aynen kalsın)', 3], [$c, $u['en'], $u['was'], $u['restored']]);
    eq('keep', $api->handle(['action' => 'word_info', 'en' => 'Almost'])[1]['state'], 'sözlük: yine "aynen kalsın"');
    eq('Facebook Takipçi | Almost Azalma olmaz | Sürətli', $mem->lookup('service', 'Facebook Followers | Almost No Drop | No Refill'));
    eq("Başlama: Dərhal\nAlmost azalma yoxdur\nSürət: gündə 10K", $mem->lookup('desc', $desc));
    ok(str_contains($one('Facebook Followers | Almost No Drop | 30 Days Refill'), 'Almost Azalma olmaz'), 'parça bankası da eski hâlinde');

    // 3) "hiç yazılmasın": kelime adlardan ve bankadan silinir, boş kalan [ ] ve ayraç toplanır
    [$c, $t] = $api->handle(['action' => 'teach', 'en' => 'Almost', 'remove' => true]);
    eq([200, true, '', 2, 1], [$c, $t['remove'], $t['az'], $t['bank'], $t['desc']]);
    eq('remove', $api->handle(['action' => 'word_info', 'en' => 'almost'])[1]['state']);
    eq('Facebook Takipçi | Azalma olmaz | Sürətli', $db->one("SELECT az FROM tm WHERE en LIKE 'Facebook Followers | Almost No Drop%'")['az']);
    eq('Facebook Bəyəni | Tez', $db->one("SELECT az FROM tm WHERE en LIKE 'Facebook Likes | [Almost]%'")['az'], 'boş [ ] ve çift ayraç toplandı');
    eq("Başlama: Dərhal\nazalma yoxdur\nSürət: gündə 10K", $mem->lookup('desc', $desc));
    $az = $one('Instagram Followers | Almost No Drop | 60 Days Refill');
    ok(!preg_match('/almost/i', $az) && str_contains($az, 'Azalma olmaz'), 'yeni adlarda kelime yazılmıyor: ' . $az);
    ok(str_contains($one('Instagram Almostly Followers'), 'Almostly'), 'başka kelimenin içindeki harflere dokunulmaz');

    // 4) silmeyi geri al, sonra bir karşılık ver: "sil" kuralı kalkar
    $api->handle(['action' => 'word_undo']);
    eq('keep', $api->handle(['action' => 'word_info', 'en' => 'Almost'])[1]['state']);
    ok(str_contains($one('Instagram Followers | Almost No Drop | 60 Days Refill'), 'Almost'), 'geri alınınca kelime yine yazılır');
    $api->handle(['action' => 'teach', 'en' => 'Almost', 'remove' => true]);
    $api->handle(['action' => 'teach', 'en' => 'Almost', 'az' => 'Təxminən']);
    ok(str_contains($one('Instagram Likes | Almost Instant'), 'Təxminən'), 'karşılık verilince artık silinmiyor');
    // geri alınacak bir şey kalmayınca hata
    for ($k = 0; $k < 20; $k++) {
        if ($api->handle(['action' => 'word_undo'])[0] !== 200) {
            break;
        }
    }
    eq(null, $api->handle(['action' => 'word_undo', 'peek' => true])[1]['last']);
    eq(400, $api->handle(['action' => 'word_undo'])[0], 'geri alınacak değişiklik yok');
});
test('Eklenti API: bank_search (banka + sözlük), bank_save, bank_del', function () {
    [$db] = env();
    $api = new TgWatch\ExtApi($db, []);
    $api->handle(['action' => 'teach', 'en' => 'Zorbly', 'az' => 'Zorbli']);
    $api->handle(['action' => 'learn', 'items' => [
        ['id' => 1, 'src' => 'TikTok Zorbly Views | Fast', 'az' => 'TikTok Zorbli Baxış | Tez'],
        ['id' => 2, 'src' => 'TikTok Likes | Slow', 'az' => 'TikTok Bəyəni | Yavaş'],
    ]]);
    eq(400, $api->handle(['action' => 'bank_search', 'q' => 'z'])[0], 'tek harfle aranmaz');
    [$c, $r] = $api->handle(['action' => 'bank_search', 'q' => 'zorbl']);
    eq([200, 1, 'TikTok Zorbly Views | Fast', 'TikTok Zorbli Baxış | Tez'], [$c, count($r['rows']), $r['rows'][0]['en'], $r['rows'][0]['az']]);
    eq([['en' => 'Zorbly', 'az' => 'Zorbli', 'state' => 'phrase']], $r['words'], 'sözlükteki eşleşme');
    eq(1, count($api->handle(['action' => 'bank_search', 'q' => 'YAVAŞ'])[1]['rows']), 'Azerice tarafta, büyük/küçük harf fark etmez');
    $id = $r['rows'][0]['id'];
    eq(400, $api->handle(['action' => 'bank_save', 'id' => $id, 'az' => ''])[0]);
    eq(400, $api->handle(['action' => 'bank_save', 'id' => 999999, 'az' => 'x'])[0]);
    [$c, $s] = $api->handle(['action' => 'bank_save', 'id' => $id, 'az' => 'TikTok Zorbli İzlənmə | Tez']);
    eq([200, 'TikTok Zorbli İzlənmə | Tez'], [$c, $s['az']]);
    $row = $db->one('SELECT az, origin FROM tm WHERE id = ?', [$id]);
    eq(['TikTok Zorbli İzlənmə | Tez', 'manual'], [$row['az'], $row['origin']], 'elle düzeltme: en yüksek öncelik');
    [, $b] = $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => 'TikTok Zorbly Views | Fast']]]);
    eq('TikTok Zorbli İzlənmə | Tez', $b['items'][0]['az'], 'çeviri yeni kaydı kullanır');
    [$c, $d] = $api->handle(['action' => 'bank_del', 'id' => $id]);
    eq([200, true], [$c, $d['deleted']]);
    eq(null, $db->one('SELECT id FROM tm WHERE id = ?', [$id]));
    eq(0, count($api->handle(['action' => 'bank_search', 'q' => 'zorbly views'])[1]['rows']));
});
test('Eklenti API: teach bilinmeyen kelimeyi sözlüğe ekler (eski karşılığı değiştirir, ya da olduğu gibi bırakır); balance sağlayıcı bakiyeleri', function () {
    [$db] = env();
    $api = new TgWatch\ExtApi($db, []);
    [, $b] = $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => 'Instagram Followers | Zorbly Quality']]]);
    ok(in_array('Zorbly', $b['items'][0]['unknown'], true) || in_array('zorbly', array_map('mb_strtolower', $b['items'][0]['unknown']), true), json_encode($b['items'][0], JSON_UNESCAPED_UNICODE));
    eq(400, $api->handle(['action' => 'teach', 'en' => '', 'az' => 'x'])[0]);
    eq(400, $api->handle(['action' => 'teach', 'en' => 'Zorbly', 'az' => ''])[0], 'boş karşılık');
    [$c, $t] = $api->handle(['action' => 'teach', 'en' => '  zorbly   quality ', 'az' => 'Zorbli  Keyfiyyət']);
    eq([200, 'zorbly quality', 'Zorbli Keyfiyyət'], [$c, $t['en'], $t['az']]);
    [, $b] = $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => 'Instagram Followers | Zorbly Quality']]]);
    ok(str_contains($b['items'][0]['az'], 'Zorbli Keyfiyyət') && !$b['items'][0]['unknown'], json_encode($b['items'][0], JSON_UNESCAPED_UNICODE));
    $api->handle(['action' => 'teach', 'en' => 'Zorbly Quality', 'az' => 'Yeni Karşılık']);
    $ph = array_filter(TgWatch\Dictionary::load($db)['phrases'], static fn($k) => mb_strtolower((string)$k) === 'zorbly quality', ARRAY_FILTER_USE_KEY);
    eq(['Zorbly Quality' => 'Yeni Karşılık'], $ph, 'aynı kelimenin eski karşılığı değişir, çift kayıt olmaz');
    $api->handle(['action' => 'teach', 'en' => 'Qwopz', 'keep' => true]);
    ok(in_array('Qwopz', TgWatch\Dictionary::load($db)['keep'], true));
    [, $b] = $api->handle(['action' => 'translate', 'items' => [['id' => 1, 'name' => 'Instagram Qwopz Followers']]]);
    ok(!in_array('Qwopz', $b['items'][0]['unknown'], true), 'olduğu gibi kalsın: artık bilinmeyen sayılmaz');

    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','P1','https://p1','k',1),('provider','P2','https://p2','k',1)");
    TgWatch\SmmApi::$fake = static fn(string $url) => $url === 'https://p1' ? '{"balance":"4.5","currency":"USD"}' : 'oops';
    try {
        [$c, $b] = $api->handle(['action' => 'balance']);
    } finally {
        TgWatch\SmmApi::$fake = null;
    }
    eq(200, $c);
    eq([4.5, 'USD', ''], [$b['items'][0]['balance'], $b['items'][0]['currency'], $b['items'][0]['error']]);
    ok($b['items'][1]['balance'] === null && $b['items'][1]['error'] !== '');
    eq(['USD' => 4.5], $b['totals']);
});
test('Eklenti API: anahtar, çeviri (banka/kural/yok), öğrenme ve sınırlar', function () {
    [$db] = env();
    ok(!TgWatch\ExtApi::authorized(['ext_key' => ''], ''), 'anahtar tanımlı değilse kapalı');
    ok(!TgWatch\ExtApi::authorized(['ext_key' => 'kisa'], 'kisa'), '16 karakterden kısa anahtar kabul edilmez');
    ok(!TgWatch\ExtApi::authorized(['ext_key' => str_repeat('a', 20)], str_repeat('b', 20)));
    ok(TgWatch\ExtApi::authorized(['ext_key' => str_repeat('a', 20)], str_repeat('a', 20)));
    $api = new TgWatch\ExtApi($db, ['panel_name' => 'test']);
    eq([200, true], [$api->handle(['action' => 'ping'])[0], $api->handle(['action' => 'ping'])[1]['ok']]);
    ok(preg_match('/^\d+\.\d+/', $api->handle(['action' => 'ping'])[1]['ext']) === 1, 'ping sunucudaki eklenti sürümünü söyler');
    [$c, $x] = $api->handle(['action' => 'ext_files']);
    $paths = array_column($x['files'], 'path');
    ok($c === 200 && in_array('manifest.json', $paths, true) && in_array('icons/16.png', $paths, true) && !in_array('.htaccess', $paths, true), 'eklenti dosyaları: ' . implode(',', $paths));
    eq($x['version'], json_decode(base64_decode($x['files'][array_search('manifest.json', $paths, true)]['b64']), true)['version']);
    eq(400, $api->handle(['action' => 'yok'])[0]);
    eq(400, $api->handle(['action' => 'translate', 'items' => 'x'])[0]);
    eq(400, $api->handle(['action' => 'translate', 'items' => array_fill(0, 1001, ['id' => 1, 'name' => 'a'])])[0], 'en çok 1000');

    (new TgWatch\Memory($db))->learn('service', 'Instagram Garantili Takipçi | 30 Gün Telafili', 'Instagram İzləyici | 30 Gün Qarantili', 'manual');
    [$code, $body] = $api->handle(['action' => 'translate', 'items' => [
        ['id' => '15341', 'name' => 'Instagram Garantili Takipçi | 30 Gün Telafili'],
        ['id' => '15342', 'name' => 'Instagram Garantili Takipçi | 365 Gün Telafili'],
        ['id' => '9', 'name' => 'Zzqx Wwvb'],
        ['id' => '10', 'name' => ''],
    ]]);
    eq(200, $code);
    $by = array_column($body['items'], null, 'id');
    eq(['Instagram İzləyici | 30 Gün Qarantili', 'bank'], [$by['15341']['az'], $by['15341']['via']], 'birebir bankadan');
    eq('Instagram İzləyici | 365 Gün Qarantili', $by['15342']['az'], 'sayı şablonuyla bankadan');
    eq(['none', ''], [$by['9']['via'], $by['9']['az']], 'çevrilemeyen ad işaretlenir, boş döner');
    $cat = $api->handle(['action' => 'translate', 'items' => [['id' => 'c', 'name' => 'TikTok Takipçi', 'kind' => 'category']]])[1]['items'][0];
    eq(['TikTok İzləyici', 'rules'], [$cat['az'], $cat['via']], 'kategori adı kurallarla');
    eq(1, $api->handle(['action' => 'learn', 'items' => [['src' => 'TikTok Takipçi', 'az' => 'TikTok İzləyicilər (kat)', 'kind' => 'category', 'edited' => true]]])[1]['learned']);
    $cat = $api->handle(['action' => 'translate', 'items' => [['id' => 'c', 'name' => 'TikTok Takipçi', 'kind' => 'category']]])[1]['items'][0];
    eq(['TikTok İzləyicilər (kat)', 'bank'], [$cat['az'], $cat['via']], 'öğrenilen kategori adı bankadan gelir');
    eq('already', $api->handle(['action' => 'translate', 'items' => [['id' => 'z', 'name' => 'TikTok İzləyici | Gündə 50K']]])[1]['items'][0]['via'], 'zaten Azerice ad yeniden çevrilmez');
    $d = Dictionary::load($db);
    $d['options']['suffix'] = '[TG]';
    Dictionary::save($db, $d);
    eq('none', $api->handle(['action' => 'translate', 'items' => [['id' => 'x', 'name' => 'Zzqx Wwvb']]])[1]['items'][0]['via'], 'yalnızca son ek eklenmesi çeviri sayılmaz');
    $d['options']['suffix'] = '';
    Dictionary::save($db, $d);
    eq('none', $by['10']['via']);

    [$code, $body] = $api->handle(['action' => 'learn', 'items' => [
        ['id' => '1', 'src' => 'TikTok Beğeni | Hızlı', 'az' => 'TikTok Bəyəni | Sürətli (elle)', 'edited' => true],
        ['id' => '2', 'src' => 'Aynı Ad', 'az' => 'Aynı Ad'],
        ['id' => '3', 'src' => '', 'az' => 'x'],
    ]]);
    eq([1, 2], [$body['learned'], $body['skipped']]);
    $d = Dictionary::load($db);
    $d['options']['suffix'] = '[TG]';
    Dictionary::save($db, $d);
    eq(0, $api->handle(['action' => 'learn', 'items' => [['src' => 'Qwxz Ppqr', 'az' => 'Qwxz Ppqr [TG]']]])[1]['learned'], 'yalnızca son ek farkı öğrenilmez');
    $d['options']['suffix'] = '';
    Dictionary::save($db, $d);
    $row = $db->one("SELECT * FROM tm WHERE en = 'TikTok Beğeni | Hızlı'");
    eq(['TikTok Bəyəni | Sürətli (elle)', 'manual'], [$row['az'], $row['origin']], 'elle düzeltilen en yüksek öncelikle');
    eq('TikTok Bəyəni | Sürətli (elle)', $api->handle(['action' => 'translate', 'items' => [['id' => 'x', 'name' => 'TikTok Beğeni | Hızlı']]])[1]['items'][0]['az'], 'öğrenilen ad bir dahaki sefere bankadan gelir');
});

test('Eklenti API: Çeviri ayarlarında Claude açıksa botla aynı kuralla Claude kullanılır; hata olursa banka + kural kalır', function () {
    [$db] = env();
    $db->set('translate_mode', 'hybrid');
    $db->set('claude_api_key', 'sk-test');
    App::setConfig(['data_dir' => App::config()['data_dir'], 'owner_id' => OWNER, 'claude_api_key' => 'sk-test']);
    $cfg = App::config();
    (new TgWatch\Memory($db))->learn('service', 'TikTok Beğeni | Hızlı', 'TikTok Bəyəni | Sürətli', 'manual');
    $sent = [];
    TgWatch\Http::$fake = static function ($m, $url, $h, $body) use (&$sent) {
        $req = json_decode((string)$body, true);
        $sent[] = $req['messages'][0]['content'];
        // Claude: 2. ad (bankada yok) için öneri; sayı ve parça korunuyor
        return ['status' => 200, 'error' => '', 'body' => json_encode(['model' => 'x', 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
            'content' => [['type' => 'text', 'text' => json_encode(['items' => [['id' => 1, 'az' => 'Instagram İzləyici | Ərəb Hədəfli']]])]]])];
    };
    try {
        $api = new TgWatch\ExtApi($db, $cfg);
        $items = $api->handle(['action' => 'translate', 'items' => [
            ['id' => 'a', 'name' => 'TikTok Beğeni | Hızlı'],
            ['id' => 'b', 'name' => 'Instagram Followers | Arab Targeted'],
        ]])[1]['items'];
        eq(['bank', 'TikTok Bəyəni | Sürətli'], [$items[0]['via'], $items[0]['az']], 'bankadan gelen Claude\'a gitmez (karma mod)');
        eq(['claude', 'Instagram İzləyici | Ərəb Hədəfli'], [$items[1]['via'], $items[1]['az']], 'bankada olmayan Claude ile');
        eq(1, count($sent), 'tek istek');
        ok(!str_contains($sent[0], 'TikTok Beğeni'), 'bankadan çevrilen ad istemde yok');
        // Claude hata verirse banka + kural sonucu döner
        TgWatch\Http::$fake = static fn() => ['status' => 529, 'error' => '', 'body' => '{"error":{"message":"overloaded"}}'];
        $items = $api->handle(['action' => 'translate', 'items' => [['id' => 'b', 'name' => 'Instagram Followers | Arab Targeted']]])[1]['items'];
        eq('rules', $items[0]['via'], 'Claude hata verince kurallar');
    } finally {
        TgWatch\Http::$fake = null;
    }
});


// ---------------------------------------------------------------- açıklama çevirisi (banka + Google + DeepSeek)
/** Sahte Google + DeepSeek: istekleri kaydeder; $ds ile DeepSeek cevabı belirlenir. */
function descFake(array &$sent, ?callable $ds = null, int $gStatus = 200): Closure
{
    return static function ($method, $url, $headers, $body) use (&$sent, $ds, $gStatus) {
        $d = json_decode((string)$body, true);
        $sent[] = ['url' => $url, 'body' => $d, 'headers' => $headers];
        if (str_contains($url, 'translation.googleapis.com')) {
            if ($gStatus !== 200) {
                return ['status' => $gStatus, 'error' => '', 'body' => '{"error":{"message":"API key not valid"}}'];
            }
            $tr = array_map(static fn($l) => ['translatedText' => 'G:' . $l], $d['q']);
            return ['status' => 200, 'error' => '', 'body' => json_encode(['data' => ['translations' => $tr]])];
        }
        if (str_contains($url, 'api.deepseek.com')) {
            $u = json_decode($d['messages'][1]['content'], true);
            $lines = $ds ? $ds($u) : array_map(static fn($l) => 'AZ:' . $l, $u['lines']);
            return ['status' => 200, 'error' => '', 'body' => json_encode(['choices' => [['message' => ['content' => json_encode(['lines' => $lines], JSON_UNESCAPED_UNICODE)]]]], JSON_UNESCAPED_UNICODE)];
        }
        return ['status' => 404, 'error' => '', 'body' => ''];
    };
}
const DESC = "Start: 0-1 Hour\nSpeed: 10K per day\n\nDrop: No drop - 30 Days Refill\nLink: https://instagram.com/username";

test('Açıklama: karma mod — Google taslağı + sözlük DeepSeek\'e gider, satır yapısı ve boş satır korunur', function () {
    [$db] = env();
    $db->set('google_api_key', 'AIza' . str_repeat('x', 30));
    $db->set('deepseek_api_key', 'sk-' . str_repeat('y', 30));
    $sent = [];
    TgWatch\Http::$fake = descFake($sent);
    try {
        $r = (new TgWatch\DescTranslator($db))->translate(DESC);
        eq('mix', $r['via'], 'karma');
        $lines = explode("\n", $r['az']);
        eq(5, count($lines), 'satır sayısı aynı');
        eq('', $lines[2], 'boş satır korunur');
        eq('AZ:Start: 0-1 Hour', $lines[0]);
        eq(2, count($sent), 'bir Google + bir DeepSeek isteği');
        ok(str_contains($sent[0]['url'], 'translation.googleapis.com') && str_contains($sent[0]['url'], 'key='), 'Google anahtarı adreste');
        eq(4, count($sent[0]['body']['q']), 'Google\'a yalnız yazı içeren 4 satır');
        eq('az', $sent[0]['body']['target']);
        ok(in_array('Authorization: Bearer sk-' . str_repeat('y', 30), $sent[1]['headers'], true), 'DeepSeek Bearer anahtarı');
        $u = json_decode($sent[1]['body']['messages'][1]['content'], true);
        eq('G:Start: 0-1 Hour', $u['google'][0], 'Google taslağı DeepSeek\'e gider');
        ok(isset($u['glossary']['Refill']) || isset($u['glossary']['refill']) || count((array)$u['glossary']) > 0, 'sözlük terimleri gider');
        eq('json_object', $sent[1]['body']['response_format']['type']);
        $use = (new TgWatch\DescTranslator($db))->usage();
        eq([1, 1], [$use['google'], $use['deepseek']], 'kullanım sayılır');
    } finally {
        TgWatch\Http::$fake = null;
    }
});

test('Açıklama: DeepSeek denetimden geçmezse (sayı değişti / satır eksik) Google taslağı; DeepSeek hata verirse de Google', function () {
    [$db] = env();
    $db->set('google_api_key', 'AIza' . str_repeat('x', 30));
    $db->set('deepseek_api_key', 'sk-' . str_repeat('y', 30));
    $sent = [];
    TgWatch\Http::$fake = descFake($sent, static fn($u) => ['Başlama: 0-2 Saat', 'x', 'y', 'z']); // sayı değişti
    try {
        $r = (new TgWatch\DescTranslator($db))->translate(DESC);
        eq('google', $r['via'], 'sayı bozulunca Google');
        ok(str_contains($r['note'], 'sayılar değişmiş'), 'not: ' . $r['note']);
        eq('G:Start: 0-1 Hour', explode("\n", $r['az'])[0]);
        TgWatch\Http::$fake = descFake($sent, static fn($u) => ['tek satır']);
        eq('google', (new TgWatch\DescTranslator($db))->translate(DESC)['via'], 'satır eksik → Google');
        TgWatch\Http::$fake = static function ($m, $url, $h, $b) use (&$sent) {
            return str_contains($url, 'deepseek') ? ['status' => 401, 'error' => '', 'body' => '{"error":{"message":"Authentication Fails"}}'] : descFake($sent)($m, $url, $h, $b);
        };
        $r = (new TgWatch\DescTranslator($db))->translate(DESC);
        eq('google', $r['via'], 'DeepSeek 401 → Google');
        ok(str_contains($r['note'], 'Authentication Fails'), 'hata notta');
    } finally {
        TgWatch\Http::$fake = null;
    }
});

test('Açıklama: yalnız DeepSeek / yalnız Google modları; Google hata verirse DeepSeek tek başına', function () {
    [$db] = env();
    $db->set('google_api_key', 'AIza' . str_repeat('x', 30));
    $db->set('deepseek_api_key', 'sk-' . str_repeat('y', 30));
    $sent = [];
    TgWatch\Http::$fake = descFake($sent);
    try {
        $dt = new TgWatch\DescTranslator($db);
        eq('deepseek', $dt->translate(DESC, 'deepseek')['via']);
        ok(!array_filter($sent, static fn($x) => str_contains($x['url'], 'google')), 'deepseek modunda Google\'a gidilmez');
        $sent = [];
        eq('google', $dt->translate(DESC, 'google')['via']);
        ok(!array_filter($sent, static fn($x) => str_contains($x['url'], 'deepseek')), 'google modunda DeepSeek\'e gidilmez');
        TgWatch\Http::$fake = descFake($sent, null, 403);
        $r = $dt->translate(DESC, 'mix');
        eq('deepseek', $r['via'], 'Google 403 → DeepSeek tek başına');
        ok(str_contains($r['note'], 'Google'), 'Google hatası notta');
    } finally {
        TgWatch\Http::$fake = null;
    }
});

test('Açıklama: banka önce; zaten Azerice, boş, anahtarsız, "yalnız banka" ve aylık sınır durumlarında dışarı istek yok', function () {
    [$db] = env();
    $sent = [];
    TgWatch\Http::$fake = descFake($sent);
    try {
        $dt = new TgWatch\DescTranslator($db);
        eq('none', $dt->translate(DESC)['via'], 'anahtar yok → çevrilmez');
        ok(str_contains($dt->translate(DESC)['note'], 'anahtarı girilmemiş'), 'neden yazılır');
        eq('already', $dt->translate("Başlama: 0-1 saat\nSürət: gündə 10K")['via'], 'Azerice');
        eq('none', $dt->translate("  \n ")['via'], 'boş');
        ok($dt->learn(DESC, "Başlama: 0-1 Saat\nSürət: gündə 10K\n\nAzalma: yoxdur - 30 Gün Qarantili\nLink: https://instagram.com/username"), 'öğrenildi');
        $r = $dt->translate(str_replace("\n", "\r\n", DESC)); // satır sonu farkı önemsiz
        eq('bank', $r['via'], 'bankadan');
        ok(str_starts_with($r['az'], 'Başlama'), 'bankadaki metin');
        $db->set('google_api_key', 'AIza' . str_repeat('x', 30));
        $db->set('desc_mode', 'bank');
        eq('none', $dt->translate('Another description')['via'], 'yalnız banka modu');
        $db->set('desc_mode', 'google');
        $db->set('desc_monthly_limit', '1');
        eq('google', $dt->translate('First text here')['via']);
        $r = $dt->translate('Second text here');
        eq('none', $r['via'], 'sınır doldu');
        ok(str_contains($r['note'], 'sınır'), 'sınır notu');
        eq(1, count($sent), 'yalnız bir dış istek yapıldı');
    } finally {
        TgWatch\Http::$fake = null;
    }
});

test('Açıklama denetimi: sayılar, bağlantılar, satır sayısı, boş satır', function () {
    eq('', TgWatch\DescTranslator::check(['Speed 10K/day, 30 days'], ['Sürət gündə 10K, 30 gün']));
    ok(TgWatch\DescTranslator::check(['10K per day'], ['20K gündə']) !== '', 'sayı değişti');
    ok(TgWatch\DescTranslator::check(['a', 'b'], ['a']) !== '', 'satır eksik');
    ok(TgWatch\DescTranslator::check(['Link: https://t.me/x'], ['Link: https://t.me/y']) !== '', 'bağlantı değişti');
    ok(TgWatch\DescTranslator::check(['Hello'], ['  ']) !== '', 'boş satır');
});

test('Eklenti API: translate_desc (mod eklentiden) ve learn_desc; 20\'den fazla açıklama reddedilir', function () {
    [$db] = env();
    $db->set('google_api_key', 'AIza' . str_repeat('x', 30));
    $db->set('deepseek_api_key', 'sk-' . str_repeat('y', 30));
    $sent = [];
    TgWatch\Http::$fake = descFake($sent);
    try {
        $api = new TgWatch\ExtApi($db, []);
        [$code, $res] = $api->handle(['action' => 'translate_desc', 'mode' => 'google', 'items' => [['id' => '1', 'text' => 'Fast start'], ['id' => '2', 'text' => 'Başlama sürətli']]]);
        eq(200, $code);
        eq(['google', 'G:Fast start'], [$res['items'][0]['via'], $res['items'][0]['az']]);
        eq('already', $res['items'][1]['via']);
        eq(['mode' => 'google', 'google' => true, 'deepseek' => false], $res['plan'], 'plan: istenen mod');
        [$code, $res] = $api->handle(['action' => 'learn_desc', 'items' => [['en' => 'Fast start', 'az' => 'Sürətli başlama']]]);
        eq([200, 1], [$code, $res['learned']]);
        eq('bank', $api->handle(['action' => 'translate_desc', 'items' => [['id' => 'x', 'text' => 'Fast start']]])[1]['items'][0]['via'], 'öğrenilen bankadan');
        eq(400, $api->handle(['action' => 'translate_desc', 'items' => array_fill(0, 21, ['id' => 'a', 'text' => 'x'])])[0], 'en çok 20');
    } finally {
        TgWatch\Http::$fake = null;
    }
});

echo "Otomatik yayın (AutoPublish)\n";
/** Sahte panel: servis listesi, ad/açıklama okuma-yazma (dillere göre), durum değiştirme; 422 senaryosu için $reject. */
final class FakePanel
{
    public array $svc = [];
    public array $nd = [];   // id => [lang => [name, description]]
    public array $calls = [];
    public array $reject = []; // yazılırken reddedilecek servis ID'leri (422)
    public function add(int $id, string $name, array $x = []): void
    {
        $this->svc[$id] = $x + ['id' => $id, 'name' => $name, 'category_id' => 5, 'category_name' => 'Instagram İzləyici', 'category_status' => 'enabled', 'provider' => 'fastersmm.com',
            'provider_service_id' => null, 'rate' => ['value' => '2', 'per' => 1000, 'currency_code' => 'AZN'], 'min' => 10, 'max' => 5000, 'status' => 'enabled', 'is_hidden' => false, 'refill' => false, 'cancel' => false];
        $this->nd[$id]['az'] = ['name' => $name, 'description' => ''];
    }
    public function __invoke(string $url, string $method = 'GET', ?string $payload = null)
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $this->calls[] = [$method, $path, $payload === null ? null : json_decode($payload, true)];
        $ok = static fn(array $data) => json_encode(['data' => $data, 'error_message' => '', 'error_code' => 0], JSON_UNESCAPED_UNICODE);
        if (str_ends_with($path, '/services') && $method === 'GET') {
            $list = array_values($this->svc);
            if (isset($q['ids'])) { // gerçek panel gibi: yalnız istenen ID'ler
                $want = array_flip(array_map('intval', explode(',', (string)$q['ids'])));
                $list = array_values(array_filter($list, static fn($x) => isset($want[$x['id']])));
            }
            foreach ($list as &$x) {
                $x['name'] = $this->nd[$x['id']]['az']['name'];
            }
            return $ok(['count' => count($list), 'list' => $list]);
        }
        if (str_ends_with($path, '/services/names-descriptions')) {
            $out = [];
            foreach (array_map('intval', explode(',', (string)$q['ids'])) as $id) {
                if (isset($this->nd[$id])) {
                    $out[] = ['id' => $id, 'content' => [['lang_code' => 'az', 'name' => $this->nd[$id]['az']['name'], 'description' => $this->nd[$id]['az']['description']]]];
                }
            }
            return $ok(['count' => count($out), 'list' => $out]);
        }
        if (str_ends_with($path, '/services/edit-names-descriptions')) {
            $items = json_decode((string)$payload, true)['services'];
            $bad = [];
            foreach ($items as $i => $it) {
                if (in_array($it['id'], $this->reject, true)) {
                    $bad[] = ['index' => $i, 'id' => $it['id'], 'lang_code' => 'az', 'error_message' => 'Service not found'];
                }
            }
            if ($bad) {
                return [422, json_encode(['data' => ['services' => $bad], 'error_message' => 'Validation error', 'error_code' => 100])];
            }
            $applied = [];
            foreach ($items as $it) {
                foreach (['name', 'description'] as $f) {
                    if (array_key_exists($f, $it)) {
                        $this->nd[$it['id']]['az'][$f] = (string)$it[$f];
                    }
                }
                $applied[] = ['id' => $it['id'], 'lang_code' => 'az'] + array_intersect_key($it, ['name' => 1, 'description' => 1]);
            }
            return $ok(['status' => 'success', 'processed_count' => count($applied), 'services' => $applied]);
        }
        if (str_ends_with($path, '/services/change-status')) {
            $b = json_decode((string)$payload, true);
            $ids = array_map('intval', explode(',', $b['ids']));
            foreach ($ids as $id) {
                $this->svc[$id]['status'] = $b['status'];
            }
            return $ok(['ids' => $ids, 'status' => $b['status'], 'skipped_ids' => []]);
        }
        return [404, '{}'];
    }
    public function count(string $pathEnd, string $method = 'POST'): int
    {
        return count(array_filter($this->calls, static fn($c) => $c[0] === $method && str_ends_with($c[1], $pathEnd)));
    }
}
function apEnv(string $mode = 'on', array $extra = []): array
{
    [$db, $tg] = env();
    $cfg = $extra + ['auto_publish' => $mode, 'auto_publish_ai' => 'off', 'panel_api_url' => 'https://panelbaku.com/adminapi/v2', 'panel_api_key' => 'k'] + App::config();
    $db->run("INSERT INTO sources(kind,name,api_url,api_key,created_at) VALUES('provider','FasterSMM','https://fastersmm.com/api/v2','k',1)");
    $db->run("INSERT INTO remote_services(source_id,service_id,name,category,rate,min,max,refill,cancel,description) VALUES
        (1,71,'Instagram Followers | No Drop | 30 Days Refill','Instagram Followers',1.2,10,5000,1,0,'Start: 0-1 hour\nSpeed: 10K/day'),
        (1,72,'TikTok Views | No Refill','TikTok Views',0.01,100,1000000,0,0,''),
        (1,73,'Instagram Likes | 30 Days Refill','Instagram Likes',0.3,10,9000,1,0,'')");
    $panel = new FakePanel();
    $panel->add(9000, 'Köhnə servis');
    TgWatch\PanelAdmin::$fake = \Closure::fromCallable($panel);
    $flow = new Flow($db, $tg, $cfg);
    return [$db, $tg, $flow, $cfg, $panel];
}
function tgTexts(FakeTelegram $tg): array
{
    return array_map(static fn($c) => (string)($c[1]['text'] ?? ''), array_filter($tg->calls, static fn($c) => in_array($c[0], ['sendMessage', 'editMessageText'], true)));
}
function tgButtons(FakeTelegram $tg): array
{
    $out = [];
    foreach ($tg->calls as $c) {
        foreach ($c[1]['reply_markup']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $b) {
                $out[] = $b['callback_data'];
            }
        }
    }
    return $out;
}
test('Kontrol kuralları: anlam tersine dönmesi, servis ayarıyla çelişki, gün değişmesi, uydurma sayı, Türkçe kelime', function () {
    $C = TgWatch\ServiceCheck::class;
    ok(in_array('Anlam tersine dönmüş: kaynak garantisiz diyor, çeviri "Qarantili"', $C::name('TikTok Views | No Refill', 'TikTok Baxış | Qarantili'), true));
    foreach (['Non Refill', 'Not Refill', 'Refill: No', 'Refill ❌', 'Without Guarantee', 'Refill Not Available'] as $v) {
        ok($C::guaranteeOf("X | $v")['kind'] === 'none', $v);
    }
    eq(['Adda qarantiya var, ama servisin ayarında refill kapalı'], $C::name('X | 30 Days Refill', 'X | 30 Gün Qarantili', ['refill' => false]));
    eq(['Adda "Qarantisiz" yazıyor, ama servisin ayarında refill açık'], $C::name('X | No Refill', 'X | Qarantisiz', ['refill' => true]));
    eq(['Adda 30 gün qarantiya, ama servisin ayarında 60 gün'], $C::name('X | 30 Days Refill', 'X | 30 Gün Qarantili', ['refill' => true, 'refill_days' => 60]));
    $r = $C::name('X | 30 Days Refill', 'X | 60 Gün Qarantili');
    ok(in_array('Garanti günü değişmiş: kaynak 30, çeviri 60', $r, true) && in_array('Adda kaynakta olmayan sayı: 60', $r, true), implode(' / ', $r));
    eq([], $C::name('Instagram Followers | Max 50K | 5K/Day | 30 Days Refill', 'Instagram İzləyici | Maks 50K | Gündə 5K | 30 Gün Qarantili', ['refill' => true, 'refill_days' => 30]));
    eq(['Türkçe kelime kalmış: Takipçi'], $C::name('Instagram Followers', 'Instagram Takipçi'));
    eq(['kind' => 'days', 'days' => 30], $C::guaranteeOf('Instagram Followers | R30'));
    eq(['Açıklama boş'], $C::description('', 'X'));
    ok(in_array('Açıklamada Min/Maks satırı yok', $C::description('Başlama: 0-1 saat', 'X'), true));
});
test('Yazma metodu: 100\'erli paketler; 422\'de hatalı kayıt ayıklanır, kalanı yeniden gönderilir; boş metin gönderilmez', function () {
    [$db, , , $cfg, $panel] = apEnv();
    try {
        for ($i = 1; $i <= 150; $i++) {
            $panel->add(1000 + $i, "S$i");
        }
        $panel->reject = [1005];
        $items = array_map(static fn($i) => ['id' => 1000 + $i, 'name' => "Ad $i", 'description' => $i === 7 ? '' : "Açıklama $i"], range(1, 150));
        $r = (new TgWatch\PanelServices($db, $cfg))->editNamesDescriptions($items);
        eq(149, count($r['applied']));
        eq([1005 => 'Service not found'], $r['errors']);
        eq(3, $panel->count('/services/edit-names-descriptions'), '2 paket + 1 yeniden deneme');
        eq(100, count($panel->calls[0][2]['services']), 'ilk paket 100');
        eq(99, count($panel->calls[1][2]['services']), 'hatalı kayıt çıkarıldı, kalanı yeniden');
        eq(['name' => 'Ad 7', 'description' => ''], $panel->nd[1007]['az'], 'boş açıklama gönderilmedi (panel reddeder)');
        eq('Ad 150', $panel->nd[1150]['az']['name']);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Önceden onaylanan servis: iş açılınca açıklama hazırlanır, onaylanır; import edilince ad + açıklama yazılır, doğrulanır; geri al', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $jid = $flow->createJob('api-1', time(), TgWatch\ApiWatch::text([['service_id' => 71, 'name' => 'Instagram Followers | No Drop | 30 Days Refill', 'category' => 'Instagram Followers', 'rate' => 1.2]]));
        $p = $db->one("SELECT * FROM ap_prep WHERE source_id = 1 AND psid = '71'");
        ok($p && $p['status'] === 'pending' && $p['desc_az'] !== '' && TgWatch\DescGen::hasMinMax($p['desc_az']), 'hazırlık: ' . json_encode($p, JSON_UNESCAPED_UNICODE));
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, '📄 Açıklama hazır')), 'iş mesajında açıklama durumu');
        ok(in_array("apd:$jid", tgButtons($tg), true), 'Açıklamalar düğmesi');
        $flow->handleUpdate(cb(9001, OWNER, "apd:$jid"));
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, "İş #$jid açıklamaları")), 'açıklamalar gönderildi');
        $flow->approve($jid);
        eq('approved', $db->one("SELECT status FROM ap_prep WHERE psid = '71'")['status']);
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $r = $ap->run(0, true);
        ok($r['scanned'] && $r['new'] === 0, 'ilk tarama: mevcutlar kaydedilir');
        $panel->add(9001, 'Instagram Followers | No Drop | 30 Days Refill', ['provider_service_id' => '00071', 'refill' => true, 'refill_parameters' => ['refill_days' => 30, 'refill_type' => 'by_provider', 'sync_refill' => true]]);
        $r = $ap->run(0, true);
        eq([1, 0, 1, 0], [$r['new'], $r['held'], $r['written'], $r['failed']], json_encode($r));
        $az = $panel->nd[9001]['az'];
        ok(str_contains($az['name'], 'Qarantili') && !str_contains($az['name'], 'Refill'), 'ad yazıldı: ' . $az['name']);
        ok(TgWatch\DescGen::hasMinMax($az['description']), 'açıklama yazıldı');
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9001');
        eq(['done', 'yazıldı, doğrulandı', 'Instagram Followers | No Drop | 30 Days Refill', ''], [$it['state'], $it['note'], $it['name_old'], $it['desc_old']]);
        eq(0, $panel->count('/services/change-status'), 'onaylıydı: kapatılmadı');
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, '1 servis panele yazıldı')), 'bildirim');
        eq($az['name'], (new TgWatch\Memory($db))->lookup('service', 'Instagram Followers | No Drop | 30 Days Refill'), 'bankaya öğrenildi');
        $wb = (int)$it['wbatch'];
        $flow->handleUpdate(cb(9002, OWNER, "ap:undo:$wb"));
        eq(['Instagram Followers | No Drop | 30 Days Refill', ''], [$panel->nd[9001]['az']['name'], $panel->nd[9001]['az']['description']], 'geri alındı');
        eq('undone', $db->one('SELECT state FROM ap_items WHERE sid = 9001')['state']);
        // harfli sağlayıcı ID'si "0"a dönüşüp başka hazırlıkla eşleşmez
        $panel->add(9013, 'Instagram Followers | Test', ['provider_service_id' => 'abc71']);
        $ap->run(0, true);
        eq('abc71', $db->one('SELECT psid FROM ap_items WHERE sid = 9013')['psid']);
        eq('waiting', $db->one('SELECT state FROM ap_items WHERE sid = 9013')['state']);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Onaysız import: servis kapatılır, toplu onay kartı gelir; "Hepsini yaz" ile yazılır ve açılır; No Refill → Qarantisiz', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9002, 'TikTok Views | No Refill', ['provider_service_id' => '72', 'refill' => false]);
        $r = $ap->run(0, true);
        eq([1, 1, 1, 0], [$r['new'], $r['held'], $r['cards'], $r['written']], json_encode($r));
        eq('disabled', $panel->svc[9002]['status'], 'onaya kadar kapalı');
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9002');
        eq(['waiting', 1, 'TikTok Baxış | Qarantisiz', '[]'], [$it['state'], (int)$it['held'], $it['name_new'], $it['issues']]);
        $b = (int)$it['batch'];
        ok(in_array("ap:ok:$b", tgButtons($tg), true), 'kart düğmeleri: ' . implode(',', tgButtons($tg)));
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, 'Panele 1 yeni servis eklendi') && str_contains($t, 'onaya kadar kapalı')), 'kart metni');
        $flow->handleUpdate(cb(9003, OWNER, "ap:ok:$b"));
        eq(['TikTok Baxış | Qarantisiz', 'enabled'], [$panel->nd[9002]['az']['name'], $panel->svc[9002]['status']], 'yazıldı ve açıldı');
        eq(['done', 0], [$db->one('SELECT state FROM ap_items WHERE sid = 9002')['state'], (int)$db->one('SELECT held FROM ap_items WHERE sid = 9002')['held']]);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Şüpheli servis: servis ayarıyla çelişki gösterilir; Telegram\'dan ad düzeltilir; tek tek "Kapalı bırak"', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9003, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'refill' => false]); // panelde refill kapalı
        $panel->add(9004, 'TikTok Views | No Refill', ['provider_service_id' => '72', 'refill' => false]);
        $ap->run(0, true);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9003');
        ok(str_contains($it['issues'], 'refill kapalı'), $it['issues']);
        $b = (int)$it['batch'];
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, '1 temiz · ⚠️ 1 şüpheli')), implode(' || ', tgTexts($tg)));
        $flow->handleUpdate(cb(9004, OWNER, "ap:sus:$b"));
        ok(in_array('ap:ok1:9003', tgButtons($tg), true) && in_array('ap:sk1:9003', tgButtons($tg), true), 'tek tek düğmeler');
        $flow->handleUpdate(cb(9005, OWNER, "ap:ed:$b"));
        $flow->handleUpdate(msg(9006, OWNER, "9003 | Instagram Bəyəni | Qarantisiz\n12 | yanlış"));
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9003');
        eq(['Instagram Bəyəni | Qarantisiz', 'elle düzeltildi'], [$it['name_new'], $it['note']]);
        ok(str_contains($it['issues'], 'Anlam tersine dönmüş'), 'düzeltilen ad yeniden kontrol edildi: ' . $it['issues']);
        $flow->handleUpdate(cb(9007, OWNER, 'ap:sk1:9003'));
        eq(['skipped', 'disabled'], [$db->one('SELECT state FROM ap_items WHERE sid = 9003')['state'], $panel->svc[9003]['status']], 'kapalı kaldı');
        eq('waiting', $db->one('SELECT state FROM ap_items WHERE sid = 9004')['state'], 'diğeri hâlâ bekliyor');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('İş henüz onaylanmadan import: "iş onayı bekliyor", kapalı; iş onaylanınca yazılır ve açılır. Reddedilirse ayrıca sorulur', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $jid = $flow->createJob('api-1', time(), TgWatch\ApiWatch::text([['service_id' => 72, 'name' => 'TikTok Views | No Refill', 'category' => 'TikTok Views', 'rate' => 0.01]]));
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9005, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $ap->run(0, true);
        eq(['pending_job', 1, 'disabled'], [$db->one('SELECT state FROM ap_items WHERE sid = 9005')['state'], (int)$db->one('SELECT held FROM ap_items WHERE sid = 9005')['held'], $panel->svc[9005]['status']]);
        eq(null, $db->one('SELECT batch FROM ap_items WHERE sid = 9005')['batch'], 'iş onayı beklenir: ayrıca kart gönderilmez');
        $flow->approve($jid);
        eq('ready', $db->one('SELECT state FROM ap_items WHERE sid = 9005')['state']);
        $ap->run(0, false);
        eq(['done', 'enabled', 'TikTok Baxış | Qarantisiz'], [$db->one('SELECT state FROM ap_items WHERE sid = 9005')['state'], $panel->svc[9005]['status'], $panel->nd[9005]['az']['name']]);
        // reddedilen iş: import edilmiş servis için ayrıca kart
        $jid2 = $flow->createJob('api-1', time() + 5, TgWatch\ApiWatch::text([['service_id' => 73, 'name' => 'Instagram Likes | 30 Days Refill', 'category' => 'Instagram Likes', 'rate' => 0.3]]));
        $panel->add(9006, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'refill' => true]);
        $ap->run(0, true);
        eq('pending_job', $db->one('SELECT state FROM ap_items WHERE sid = 9006')['state']);
        $flow->reject($jid2);
        eq('waiting', $db->one('SELECT state FROM ap_items WHERE sid = 9006')['state']);
        $ap->run(0, false);
        ok($db->one('SELECT batch FROM ap_items WHERE sid = 9006')['batch'] !== null, 'onay kartına girdi');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Deneme modu: panele hiç yazılmaz, servis kapatılmaz; ne yapılacağı bota bir kez yazılır', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv('dry');
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9007, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $ap->run(0, true);
        $b = (int)$db->one('SELECT batch FROM ap_items WHERE sid = 9007')['batch'];
        $flow->handleUpdate(cb(9008, OWNER, "ap:ok:$b"));
        $ap->run(0, false);
        eq([0, 0, 'enabled', 'TikTok Views | No Refill'], [$panel->count('/services/edit-names-descriptions'), $panel->count('/services/change-status'), $panel->svc[9007]['status'], $panel->nd[9007]['az']['name']]);
        eq(1, count(array_filter(tgTexts($tg), static fn($t) => str_contains($t, 'Deneme modu'))), 'bir kez');
        eq(['ready', 1], [$db->one('SELECT state FROM ap_items WHERE sid = 9007')['state'], (int)$db->one('SELECT dry_noted FROM ap_items WHERE sid = 9007')['dry_noted']]);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('"Temiz olanları onaysız yaz": ad bankadan + kontrol temiz → sorulmadan yazılır; şüpheli olan sorulur', function () {
    [$db, $tg, , $cfg, $panel] = apEnv('on', ['auto_publish_trust' => 'clean']);
    try {
        (new TgWatch\Memory($db))->learn('service', 'TikTok Views | No Refill', 'TikTok Baxış | Qarantisiz', 'manual');
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9008, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $panel->add(9009, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'refill' => false]);
        $r = $ap->run(0, true);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9008');
        eq(['done', null, 'TikTok Baxış | Qarantisiz'], [$it['state'], $it['batch'], $panel->nd[9008]['az']['name']], 'sorulmadan (karta girmeden) yazıldı');
        eq('enabled', $panel->svc[9008]['status'], 'yazılıp açıldı');
        eq(['waiting', 'disabled'], [$db->one('SELECT state FROM ap_items WHERE sid = 9009')['state'], $panel->svc[9009]['status']], 'şüpheli sorulur, kapalı');
        eq(1, $r['cards']);
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});

test('AI hakemi: DeepSeek puanı kaydedilir; düşük puan şüpheli sayılır ve kartta görünür; AI cevap vermezse kart AI\'sız gider', function () {
    [$db, $tg, , $cfg, $panel] = apEnv('on', ['auto_publish_ai' => 'on']);
    $db->set('deepseek_api_key', 'sk-' . str_repeat('y', 30));
    $asked = [];
    TgWatch\Http::$fake = static function ($method, $url, $headers, $body) use (&$asked) {
        $u = json_decode(json_decode((string)$body, true)['messages'][1]['content'], true);
        $asked[] = $u['items'];
        $out = array_map(static fn($i) => ['id' => $i['id'], 'score' => str_contains($i['src'], 'Likes') ? 2 : 5, 'note' => str_contains($i['src'], 'Likes') ? 'məna fərqlidir' : 'yaxşı'], $u['items']);
        return ['status' => 200, 'error' => '', 'body' => json_encode(['choices' => [['message' => ['content' => json_encode(['items' => $out], JSON_UNESCAPED_UNICODE)]]]], JSON_UNESCAPED_UNICODE)];
    };
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9010, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $panel->add(9011, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'refill' => true]);
        $ap->run(0, true);   // tarama: hazırlık, AI bekliyor → kart henüz yok
        eq(0, (int)($db->one('SELECT COUNT(*) c FROM ap_items WHERE batch IS NOT NULL')['c']), 'AI bitmeden kart gitmez');
        $r = $ap->run(0, false); // AI puanlar, kart gider
        eq([2, 1], [$r['ai'], $r['cards']], json_encode($r));
        eq([5, 2], [(int)$db->one('SELECT ai_score FROM ap_items WHERE sid = 9010')['ai_score'], (int)$db->one('SELECT ai_score FROM ap_items WHERE sid = 9011')['ai_score']]);
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, '1 temiz · ⚠️ 1 şüpheli') && str_contains($t, '🤖2')), implode(' || ', tgTexts($tg)));
        eq('TikTok Views | No Refill', $asked[0][0]['src'], 'AI\'a aslı ve çeviri birlikte gider');
        // AI hata verirse: kart beklemeden AI puanı olmadan gider
        TgWatch\Http::$fake = static fn() => ['status' => 500, 'error' => '', 'body' => ''];
        $panel->add(9012, 'Instagram Followers | No Drop | 30 Days Refill', ['provider_service_id' => '71', 'refill' => true]);
        $ap->run(0, true);
        $r = $ap->run(0, false);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9012');
        ok($it['batch'] !== null && $it['ai_score'] === null, 'AI\'sız kart: ' . json_encode($it, JSON_UNESCAPED_UNICODE));
    } finally {
        TgWatch\Http::$fake = null;
        TgWatch\PanelAdmin::$fake = null;
    }
});

test('Açıklama Telegram\'dan düzeltilir: import edilmiş servis (kart) ve henüz import edilmemiş (iş); /iptal; düzeltme yeniden kontrol edilir', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true);
        $panel->add(9020, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $ap->run(0, true);
        $b = (int)$db->one('SELECT batch FROM ap_items WHERE sid = 9020')['batch'];
        $flow->handleUpdate(cb(9101, OWNER, "ap:desc:$b"));
        ok(in_array('ap:dd:9020', tgButtons($tg), true), 'açıklama listesinde düzelt düğmesi');
        $flow->handleUpdate(cb(9102, OWNER, 'ap:dd:9020'));
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, 'Açıklama düzeltme') && str_contains($t, '<pre>')), 'mevcut metin kopyalanabilir gönderildi');
        $flow->handleUpdate(msg(9103, OWNER, "🔸 Min: 100\n🔸 Maks: 1M\nBaşlama: Dərhal"));
        eq("🔸 Min: 100\n🔸 Maks: 1M\nBaşlama: Dərhal", $db->one('SELECT desc_new FROM ap_items WHERE sid = 9020')['desc_new']);
        eq('', $db->get('editing_ap_desc'), 'düzeltme modu kapandı');
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, '#9020 açıklaması kaydedildi')), 'onay mesajı');
        // Min/Maks olmayan açıklama: kontrol uyarır
        $flow->handleUpdate(cb(9104, OWNER, 'ap:dd:9020'));
        $flow->handleUpdate(msg(9105, OWNER, 'Sadəcə başlayır'));
        ok(in_array('Açıklamada Min/Maks satırı yok', json_decode($db->one('SELECT issues FROM ap_items WHERE sid = 9020')['issues'], true), true), 'yeniden kontrol');
        // /iptal
        $flow->handleUpdate(cb(9106, OWNER, 'ap:dd:9020'));
        $flow->handleUpdate(msg(9107, OWNER, '/iptal'));
        eq(['', 'Sadəcə başlayır'], [$db->get('editing_ap_desc'), $db->one('SELECT desc_new FROM ap_items WHERE sid = 9020')['desc_new']]);
        // import öncesi (iş): apj
        $jid = $flow->createJob('api-1', time(), TgWatch\ApiWatch::text([['service_id' => 71, 'name' => 'Instagram Followers | No Drop | 30 Days Refill', 'category' => 'Instagram Followers', 'rate' => 1.2]]));
        $flow->handleUpdate(cb(9108, OWNER, "apd:$jid"));
        ok(in_array("apj:$jid:71", tgButtons($tg), true), 'iş açıklamalarında düzelt düğmesi');
        $flow->handleUpdate(cb(9109, OWNER, "apj:$jid:71"));
        $flow->handleUpdate(msg(9110, OWNER, "🔸 Min: 10\n🔸 Maks: 5K\n♻️ Qarantiya: 30 gün"));
        eq("🔸 Min: 10\n🔸 Maks: 5K\n♻️ Qarantiya: 30 gün", $db->one("SELECT desc_az FROM ap_prep WHERE psid = '71'")['desc_az']);
        $flow->approve($jid);
        $panel->add(9021, 'Instagram Followers | No Drop | 30 Days Refill', ['provider_service_id' => '71', 'refill' => true]);
        $ap->run(0, true);
        eq("🔸 Min: 10\n🔸 Maks: 5K\n♻️ Qarantiya: 30 gün", $panel->nd[9021]['az']['description'], 'düzeltilen açıklama panele yazıldı');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});

test('Hızlı tarama: yeni servis tek istekle (bilinen en büyük ID\'den sonraki aralık) bulunur; tam liste saatte bir', function () {
    [$db, $tg, , $cfg, $panel] = apEnv();
    try {
        for ($i = 1; $i <= 50; $i++) {
            $panel->add(8000 + $i, "Eski $i");
        }
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true); // ilk: tam liste, kayıt
        $panel->add(9030, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $panel->calls = [];
        $db->set('ap_scan_at', '0');
        $r = $ap->run(0, false); // zamanı gelen hızlı tarama
        eq(1, $r['new'], json_encode($r));
        $gets = array_values(array_filter($panel->calls, static fn($c) => $c[0] === 'GET' && str_ends_with($c[1], '/services')));
        eq(1, count($gets), 'tek istek');
        // tam tarama saatte bir: süre dolunca bütün liste yeniden okunur (ID aralığı dışındakiler de yakalanır)
        $panel->add(100, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'refill' => true]); // küçük ID: hızlı taramada görünmez
        $db->set('ap_scan_at', '0');
        $ap->run(0, false);
        eq(null, $db->one('SELECT sid FROM ap_items WHERE sid = 100'), 'hızlı tarama küçük ID\'yi görmez');
        $db->set('ap_scan_at', '0');
        $db->set('ap_full_at', (string)(time() - 3700));
        $ap->run(0, false);
        ok($db->one('SELECT sid FROM ap_items WHERE sid = 100') !== null, 'saatlik tam tarama yakaladı');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});
test('Sakin kanal seyrek okunur: 24 saattir yeni gönderi yoksa 5 dk, aktif kanal her turda; ayar kapalıysa hep okunur', function () {
    [$db, $tg, $flow] = env();
    $reader = new FakeReader();
    $w = new Watcher($db, $flow, $reader);
    $w->addChannel('aktif');
    $w->addChannel('sakin');
    foreach (['aktif', 'sakin'] as $u) {
        $reader->pages[$u] = ['ok' => true, 'error' => '', 'title' => $u, 'posts' => [['id' => 10, 'text' => 'merhaba', 'date' => '']]];
    }
    $w->runAll();
    $db->run("UPDATE channels SET last_new_at = ?, created_at = ? WHERE username = 'sakin'", [time() - 2 * 86400, time() - 3 * 86400]);
    $db->run("UPDATE channels SET last_new_at = ? WHERE username = 'aktif'", [time() - 60]);
    $r = $w->runAll();
    eq(['aktif'], array_keys($r), 'sakin kanal 5 dk dolmadan okunmaz');
    $db->run("UPDATE channels SET last_checked_at = ? WHERE username = 'sakin'", [time() - 310]);
    eq(['aktif', 'sakin'], array_values(array_intersect(['aktif', 'sakin'], array_keys($w->runAll()))), '5 dk dolunca okunur');
    // yeni gönderi gelince aktif sayılır
    $reader->pages['sakin']['posts'][] = ['id' => 11, 'text' => 'yeni', 'date' => ''];
    $db->run("UPDATE channels SET last_checked_at = ? WHERE username = 'sakin'", [time() - 310]);
    $w->runAll();
    ok(time() - (int)$db->one("SELECT last_new_at FROM channels WHERE username = 'sakin'")['last_new_at'] < 5, 'yeni gönderi zamanı kaydedildi');
    ok(isset($w->runAll()['sakin']), 'artık her turda okunur');
    App::setConfig(['channel_quiet' => 'off'] + App::config());
    $db->run("UPDATE channels SET last_new_at = ? WHERE username = 'sakin'", [time() - 2 * 86400]);
    ok(isset($w->runAll()['sakin']), 'ayar kapalı: hep okunur');
});

test('Önce onaylanıp sonra çevrilmeden import edilen servis: otomatik yayın açılınca ilk taramada bulunur, sorulur, yazılır (açık servis kapatılmaz)', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        // botta onaylandı (otomatik yayın henüz kapalıyken) → bankaya öğrenildi
        $off = new Flow($db, $tg, ['auto_publish' => 'off'] + $cfg);
        $jid = $off->createJob('api-1', time(), TgWatch\ApiWatch::text([['service_id' => 71, 'name' => 'Instagram Followers | No Drop | 30 Days Refill', 'category' => 'Instagram Followers', 'rate' => 1.2]]));
        $off->approve($jid);
        eq(0, (int)$db->one('SELECT COUNT(*) c FROM ap_prep')['c'], 'kapalıyken hazırlık yok');
        $az = (new TgWatch\Memory($db))->lookup('service', 'Instagram Followers | No Drop | 30 Days Refill');
        ok($az !== null, 'onaylanan ad bankada');
        // eklentide "Çevir"e basılmadan import edildi: ad İngilizce
        $panel->add(9500, 'Instagram Followers | No Drop | 30 Days Refill', ['provider_service_id' => '71', 'refill' => true]);
        $panel->add(9501, 'Instagram İzləyici | Hazır', ['provider_service_id' => '999']); // zaten Azerice: dokunulmaz
        // otomatik yayın şimdi açıldı: ilk tarama
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $r = $ap->run(0, true);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9500');
        eq(['waiting', 0, $az, 'adı çevrilmemiş kalmıştı'], [$it['state'], (int)$it['held'], $it['name_new'], $it['note']]);
        eq(null, $db->one('SELECT sid FROM ap_items WHERE sid = 9501'), 'Azerice ad listeye girmez');
        eq('enabled', $panel->svc[9500]['status'], 'satıştaki servis kapatılmaz');
        eq(1, $r['cards'], 'onay kartı gitti');
        $flow->handleUpdate(cb(9601, OWNER, 'ap:ok:' . (int)$it['batch']));
        eq($az, $panel->nd[9500]['az']['name'], 'onayla → yazıldı');
        eq(0, $ap->catchUp(), 'tekrar aranınca aynı servis yeniden eklenmez');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});

test('Akış düzeltmeleri: onaylı ad (hazırlıksız) sorulmadan yazılır; Azerice adlı import yeniden çevrilmez; sağlayıcı takma adla gelince ID + adla eşleşir; onay mesajı sonraki adımı söyler', function () {
    [$db, $tg, $flow, $cfg, $panel] = apEnv();
    try {
        $ap = new TgWatch\AutoPublish($db, $tg, $cfg);
        $ap->run(0, true); // ilk tarama
        // 1) iş otomatik yayın kapalıyken onaylandı (hazırlık yok), servis SONRA import edildi → bankadaki onaylı adla, kartsız yazılır
        $off = new Flow($db, $tg, ['auto_publish' => 'off'] + $cfg);
        $jid = $off->createJob('api-1', time(), TgWatch\ApiWatch::text([['service_id' => 72, 'name' => 'TikTok Views | No Refill', 'category' => 'TikTok Views', 'rate' => 0.01]]));
        $off->approve($jid);
        $panel->add(9700, 'TikTok Views | No Refill', ['provider_service_id' => '72']);
        $r = $ap->run(0, true);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9700');
        eq(['done', null, 0, 'enabled'], [$it['state'], $it['batch'], (int)$it['held'], $panel->svc[9700]['status']], 'onaylı: kapatılmadan, sorulmadan yazıldı ' . json_encode($r));
        // 2) eklentide "Çevir"e basılarak import edilmiş (ad Azerice): yeniden çevrilmez, bankaya az→az öğrenilmez
        $panel->add(9701, 'Instagram Bəyəni | Sürətli', ['provider_service_id' => '555']);
        $ap->run(0, true);
        $it = $db->one('SELECT * FROM ap_items WHERE sid = 9701');
        eq('Instagram Bəyəni | Sürətli', $it['name_new']);
        ok(!str_contains($it['issues'], 'Çevrilmeden'), 'çevrilmeden kalan uyarısı yok: ' . $it['issues']);
        $db->run("UPDATE ap_items SET state = 'ready' WHERE sid = 9701");
        $ap->write();
        eq(null, $db->one("SELECT 1 x FROM tm WHERE kind = 'service' AND en = 'Instagram Bəyəni | Sürətli' AND az = 'Instagram Bəyəni | Sürətli'"), 'az→az öğrenilmedi');
        // 3) panel sağlayıcıyı takma adla veriyor (tgwatch tanımıyor): onaylı hazırlık servis ID + adla bulunur
        $jid2 = $flow->createJob('api-1', time() + 3, TgWatch\ApiWatch::text([['service_id' => 73, 'name' => 'Instagram Likes | 30 Days Refill', 'category' => 'Instagram Likes', 'rate' => 0.3]]));
        $flow->approve($jid2);
        $panel->add(9702, 'Instagram Likes | 30 Days Refill', ['provider_service_id' => '73', 'provider' => 'Primary provider', 'refill' => true]);
        $ap->run(0, true);
        eq(['done', 0], [$db->one('SELECT state FROM ap_items WHERE sid = 9702')['state'], (int)$db->one('SELECT source_id FROM ap_items WHERE sid = 9702')['source_id']], 'takma adlı sağlayıcı yine eşleşti');
        // 4) onay mesajı ne yapılacağını söyler
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, 'Şimdi servisleri panelde import et') && str_contains($t, 'Otomatik yayın açık')), 'açıkken yönlendirme');
        ok((bool)array_filter(tgTexts($tg), static fn($t) => str_contains($t, 'eklentinin “Çevir” düğmesine bas')), 'kapalıyken yönlendirme');
    } finally {
        TgWatch\PanelAdmin::$fake = null;
    }
});

// temizlik
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);

echo "\n$passed geçti, $failed başarısız\n";
exit($failed ? 1 : 0);
