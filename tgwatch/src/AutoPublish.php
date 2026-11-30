<?php
declare(strict_types=1);

namespace TgWatch;

/**
 * Otomatik yayın: yeni servisler panelde Azerice ad ve açıklamayla, onaylı olarak hazır olur.
 *
 * 1) Hazırlık (import ÖNCESİ): kanal duyurusundan ya da sağlayıcı listesinden (ApiWatch) iş açılınca her servis için
 *    açıklama üretilir (DescGen::fromImport), ad + açıklama kontrol edilir (ServiceCheck: kurallar + DeepSeek hakemi).
 *    Sonuç ap_prep tablosunda; işin Telegram mesajında görünür. İş onaylanınca hazırlık da onaylı olur.
 * 2) Sen panelde servisleri normal import edersin (İngilizce adla; telefondan da olur).
 * 3) Cron paneldeki servis listesini tarar (GET /services), yeni servisi sağlayıcı + sağlayıcı servis ID'si ile hazırlığa bağlar:
 *    - onaylı hazırlık varsa → ad + açıklama API ile yazılır, geri okunup doğrulanır;
 *    - hazırlık yoksa / onaylanmamışsa → servis KAPATILIR (müşteri yarım servis görmez), hazırlanır, Telegram'a toplu onay kartı gider;
 *      onaylayınca yazılır, doğrulanır ve servis AÇILIR.
 * Güvenlik: her yazmadan önce paneldeki eski ad/açıklama saklanır (geri al), deneme modu (panele dokunmaz), ayardan tamamen kapatılabilir,
 * bekleyen onay için hatırlatma, gün sonu özeti. Onaylar ve düzeltmeler çeviri bankasına öğrenilir.
 * DENENMEDİ: gerçek panele yazma bu ortamdan yapılamadı; istek/cevap biçimi Perfect Panel'in OpenAPI belgesinden.
 */
final class AutoPublish
{
    public const MODES = ['off' => 'Kapalı', 'dry' => 'Deneme: ne yapacağını bota yazar, panele dokunmaz', 'on' => 'Açık'];
    public const STATES = [
        'waiting' => 'Onay bekliyor', 'pending_job' => 'İş onayı bekliyor', 'ready' => 'Yazılacak', 'done' => 'Yazıldı',
        'failed' => 'Hata', 'skipped' => 'Kapalı bırakıldı', 'undone' => 'Geri alındı',
    ];
    private const REMIND_AFTER = 3 * 3600;
    private const AI_WAIT = 600; // AI bu sürede bitmezse kart AI puanı olmadan gider

    public function __construct(private Db $db, private ?Telegram $tg, private array $config)
    {
    }

    // ------------------------------------------------------------------ ayarlar

    public function mode(): string
    {
        $m = (string)($this->config['auto_publish'] ?? 'off');
        return isset(self::MODES[$m]) ? $m : 'off';
    }

    public function enabled(): bool
    {
        return $this->mode() !== 'off';
    }

    private function hold(): bool
    {
        return ($this->config['auto_publish_hold'] ?? 'on') !== 'off';
    }

    private function trustClean(): bool
    {
        return ($this->config['auto_publish_trust'] ?? 'ask') === 'clean';
    }

    private function withDesc(): bool
    {
        return ($this->config['auto_publish_desc'] ?? 'on') !== 'off';
    }

    private function withAi(): bool
    {
        return ($this->config['auto_publish_ai'] ?? 'on') !== 'off' && (new DescTranslator($this->db, $this->config))->deepseekKey() !== '';
    }

    /** Yazılacak dil: boş = panelin varsayılan dili. */
    private function lang(): ?string
    {
        $l = strtolower(trim((string)($this->config['auto_publish_lang'] ?? '')));
        return preg_match('/^[a-z]{2}$/', $l) ? $l : null;
    }

    private function minutes(): int
    {
        return max(1, min(60, (int)($this->config['auto_publish_minutes'] ?? 3)));
    }

    private function api(): PanelServices
    {
        return new PanelServices($this->db, $this->config);
    }

    private function owner(): int
    {
        return (int)($this->config['owner_id'] ?? 0);
    }

    private function say(string $html, ?array $kb = null): ?int
    {
        if (!$this->tg || !$this->owner()) {
            return null;
        }
        try {
            return (int)($this->tg->sendMessage($this->owner(), $html, $kb)['message_id'] ?? 0) ?: null;
        } catch (\Throwable $e) {
            $this->db->log('error', 'bot', 'Otomatik yayın mesajı: ' . $e->getMessage());
            return null;
        }
    }

    // ------------------------------------------------------------------ 1) hazırlık

    /**
     * Bir servis için ad + açıklama hazırlığı ve kural kontrolü. AI puanı sonra (cron) eklenir.
     * @param array{refill?:?bool,refill_days?:?int} $flags servisin bilinen ayarı
     */
    public function prepare(int $sourceId, string $psid, string $nameSrc, string $nameAz, array $unknown = [], ?int $jobId = null, string $via = '', array $flags = []): array
    {
        $remote = ctype_digit($psid) && $sourceId > 0 ? $this->db->one('SELECT * FROM remote_services WHERE source_id = ? AND service_id = ?', [$sourceId, (int)$psid]) : null;
        if ($remote && !array_key_exists('refill', $flags) && $remote['refill'] !== null) {
            $flags['refill'] = (bool)$remote['refill'];
        }
        $desc = '';
        if ($this->withDesc()) {
            try {
                $desc = trim((string)((new DescGen($this->db, $this->config))->fromImport([
                    'id' => ctype_digit($psid) ? (int)$psid : 0, 'name' => $nameSrc, 'az' => $nameAz, 'text' => (string)($remote['description'] ?? ''),
                    'min' => isset($flags['min']) ? $flags['min'] : ($remote && $remote['min'] !== null ? (int)$remote['min'] : null),
                    'max' => isset($flags['max']) ? $flags['max'] : ($remote && $remote['max'] !== null ? (int)$remote['max'] : null),
                    'category' => (string)($remote['category'] ?? ''),
                ])['text'] ?? ''));
            } catch (\Throwable $e) {
                $this->db->log('warn', 'bot', "Açıklama hazırlanamadı ($nameSrc): " . $e->getMessage());
            }
        }
        $issues = ServiceCheck::name($nameSrc, $nameAz, $flags + ['unknown' => $unknown]);
        if ($this->withDesc()) {
            $issues = array_merge($issues, ServiceCheck::description($desc, $nameAz));
        }
        $old = $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$sourceId, $psid]);
        $same = $old && $old['name_az'] === $nameAz && $old['desc_az'] === $desc;
        $this->db->run('INSERT INTO ap_prep(source_id, psid, job_id, name_src, name_az, desc_az, issues, via, ai_score, ai_note, ai_state, status, updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(source_id, psid) DO UPDATE SET job_id = COALESCE(excluded.job_id, ap_prep.job_id), name_src = excluded.name_src, name_az = excluded.name_az,
              desc_az = excluded.desc_az, issues = excluded.issues, via = excluded.via, ai_score = excluded.ai_score, ai_note = excluded.ai_note,
              ai_state = excluded.ai_state, status = excluded.status, updated_at = excluded.updated_at',
            [$sourceId, $psid, $jobId, $nameSrc, $nameAz, $desc, json_encode($issues, JSON_UNESCAPED_UNICODE), $via,
                $same ? $old['ai_score'] : null, $same ? (string)$old['ai_note'] : '', $same ? (string)$old['ai_state'] : ($this->withAi() ? 'pending' : 'off'),
                $old && $same ? (string)$old['status'] : 'pending', time()]);
        return (array)$this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$sourceId, $psid]);
    }

    private function jobSource(array $job): int
    {
        return (int)((new Enrich($this->db))->sourceFor((string)$job['channel'])['id'] ?? 0);
    }

    /** İş açılınca (Flow::createJob): servislerin açıklaması hazırlanır ve kontrol edilir. */
    public function prepareJob(int $jobId): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $job = $this->db->job($jobId);
        if (!$job) {
            return 0;
        }
        $src = $this->jobSource($job);
        $n = 0;
        foreach ($job['items'] as $it) {
            $this->prepare($src, (string)(int)$it['id'], (string)$it['name'], (string)$it['az'], (array)($it['unknown'] ?? []), $jobId, (string)($it['via'] ?? ''));
            $n++;
        }
        return $n;
    }

    /** İş onaylandı (Flow::approve): hazırlık onaylı olur; panele çoktan import edilmiş olanlar yazılmaya hazırlanır. */
    public function approveJob(array $job): void
    {
        if (!$this->enabled()) {
            return;
        }
        $src = $this->jobSource($job);
        foreach ($job['items'] as $it) {
            $psid = (string)(int)$it['id'];
            $p = $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$src, $psid]);
            if (!$p || $p['name_az'] !== (string)$it['az']) { // ad düzenlendiyse açıklama da yeniden
                $p = $this->prepare($src, $psid, (string)$it['name'], (string)$it['az'], (array)($it['unknown'] ?? []), (int)$job['id'], (string)($it['via'] ?? ''));
            }
            $this->db->run("UPDATE ap_prep SET status = 'approved', updated_at = ? WHERE source_id = ? AND psid = ?", [time(), $src, $psid]);
            foreach ($this->db->all("SELECT sid FROM ap_items WHERE state = 'pending_job' AND source_id = ? AND psid = ?", [$src, $psid]) as $row) {
                $this->db->run("UPDATE ap_items SET state = 'ready', name_new = ?, desc_new = ?, updated_at = ? WHERE sid = ?", [$p['name_az'], $p['desc_az'], time(), (int)$row['sid']]);
            }
        }
    }

    /** İş reddedildi: hazırlık reddedilir; panele import edilmiş olanlar ayrıca sorulur. */
    public function rejectJob(array $job): void
    {
        if (!$this->enabled()) {
            return;
        }
        $src = $this->jobSource($job);
        foreach ($job['items'] as $it) {
            $psid = (string)(int)$it['id'];
            $this->db->run("UPDATE ap_prep SET status = 'rejected', updated_at = ? WHERE source_id = ? AND psid = ?", [time(), $src, $psid]);
            $this->db->run("UPDATE ap_items SET state = 'waiting', batch = NULL, updated_at = ? WHERE state = 'pending_job' AND source_id = ? AND psid = ?", [time(), $src, $psid]);
        }
    }

    /** İşin Telegram mesajı için servis başına kısa satır: açıklama hazır mı, sorun, AI puanı. @return array<int,string> */
    public function jobLines(array $job): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $src = $this->jobSource($job);
        $out = [];
        foreach ($job['items'] as $it) {
            $p = $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$src, (string)(int)$it['id']]);
            if (!$p) {
                continue;
            }
            $issues = json_decode((string)$p['issues'], true) ?: [];
            $line = $p['desc_az'] !== '' ? '📄 Açıklama hazır' : ($this->withDesc() ? '📄 Açıklama yok' : '');
            if ($p['ai_score'] !== null) {
                $line .= ($line !== '' ? ' · ' : '') . '🤖 ' . (int)$p['ai_score'] . '/5' . ((int)$p['ai_score'] < ServiceCheck::MIN_SCORE && $p['ai_note'] !== '' ? ' ' . $p['ai_note'] : '');
            } elseif ($p['ai_state'] === 'pending') {
                $line .= ($line !== '' ? ' · ' : '') . '🤖 kontrol ediliyor…';
            }
            if ($issues) {
                $line .= "\n⚠️ " . implode("\n⚠️ ", array_slice($issues, 0, 3));
            }
            if ($line !== '') {
                $out[(int)$it['id']] = $line;
            }
        }
        return $out;
    }

    /** "📄 Açıklamalar" düğmesi: işin servislerinin hazırlanan açıklamaları. */
    public function sendJobDescriptions(int $jobId): string
    {
        $job = $this->db->job($jobId);
        if (!$job) {
            return 'İş bulunamadı';
        }
        $src = $this->jobSource($job);
        $blocks = [];
        foreach ($job['items'] as $it) {
            $p = $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$src, (string)(int)$it['id']]);
            if (!$p || $p['desc_az'] === '') {
                continue;
            }
            $blocks[] = ['<b>' . (int)$it['id'] . '</b> · ' . Telegram::esc((string)$p['name_az']) . "\n<blockquote>" . Telegram::esc(mb_strimwidth((string)$p['desc_az'], 0, 900, '…')) . "</blockquote>\n",
                '✏️ ' . (int)$it['id'], 'apj:' . $jobId . ':' . (int)$it['id']];
        }
        $this->sayBlocks("📄 <b>İş #$jobId açıklamaları</b>\n\n", $blocks);
        return $blocks ? count($blocks) . ' açıklama gönderildi' : 'Bu işte hazır açıklama yok';
    }

    /**
     * Açıklama blokları: 3800 karakterlik mesajlara bölünür; her mesajın altında o mesajdaki servisler için "✏️ düzelt" düğmeleri.
     * @param list<array{0:string,1:string,2:string}> $blocks [metin, düğme yazısı, callback]
     */
    private function sayBlocks(string $head, array $blocks): void
    {
        $msg = $head;
        $kb = [];
        $flush = function () use (&$msg, &$kb, $head): void {
            if ($msg !== $head) {
                $this->say($msg . ($kb ? 'Düzeltmek için düğmeye bas.' : ''), $kb ? array_chunk($kb, 3) : null);
            }
            $msg = $head;
            $kb = [];
        };
        foreach ($blocks as [$text, $label, $cb]) {
            if (mb_strlen($msg . $text) > 3700 || count($kb) >= 24) {
                $flush();
            }
            $msg .= $text;
            if ($cb !== '') {
                $kb[] = ['text' => $label, 'callback_data' => $cb];
            }
        }
        $flush();
    }

    /**
     * Açıklamayı Telegram'dan düzelt: mevcut metin kopyalanabilir biçimde gönderilir, sıradaki mesaj yeni açıklama olur.
     * @param array{k:string,sid?:int,job?:int,psid?:string} $t item = panele import edilmiş servis, prep = henüz import edilmemiş (iş)
     */
    public function startDescEdit(array $t): string
    {
        if ($t['k'] === 'item') {
            $r = $this->db->one('SELECT * FROM ap_items WHERE sid = ?', [(int)$t['sid']]);
            if (!$r || !in_array($r['state'], ['waiting', 'skipped', 'failed', 'ready', 'pending_job'], true)) {
                return 'Bu servis artık düzeltilemez (yazıldıysa web panelden geri al)';
            }
            [$title, $cur] = ['#' . (int)$r['sid'] . ' · ' . $r['name_new'], (string)$r['desc_new']];
        } else {
            $job = $this->db->job((int)$t['job']);
            $p = $job ? $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$this->jobSource($job), (string)$t['psid']]) : null;
            if (!$p) {
                return 'Hazırlık bulunamadı';
            }
            [$title, $cur] = [(string)$t['psid'] . ' · ' . $p['name_az'], (string)$p['desc_az']];
        }
        $this->db->setJson('editing_ap_desc', $t + ['at' => time()]);
        $this->say("✏️ <b>Açıklama düzeltme</b> — " . Telegram::esc($title) . "\nAşağıdaki metne dokun (kopyalanır), düzelt ve <b>tamamını</b> tek mesaj olarak gönder. Vazgeçmek için /iptal\n\n<pre>" . Telegram::esc($cur) . '</pre>');
        return 'Yeni açıklamayı gönder';
    }

    /** Düzeltme modundaysa mesajı yeni açıklama olarak uygular. @return string|null cevap (düzeltme modunda değilse null) */
    public function applyDescEdit(string $text): ?string
    {
        $t = $this->db->getJson('editing_ap_desc');
        if (!is_array($t) || empty($t['k'])) {
            return null;
        }
        $this->db->set('editing_ap_desc', '');
        if (time() - (int)($t['at'] ?? 0) > 3600) {
            return 'Düzeltme süresi doldu (1 saat); düğmeye yeniden bas.';
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '' || mb_strlen($text) > 3000) {
            return 'Açıklama boş ya da 3000 karakterden uzun; kaydedilmedi.';
        }
        if ($t['k'] === 'item') {
            $sid = (int)$t['sid'];
            $this->editItem($sid, null, $text);
            $r = $this->db->one('SELECT * FROM ap_items WHERE sid = ?', [$sid]);
            if ($r && $r['batch']) {
                $this->sendCard((int)$r['batch']);
            }
            $issues = json_decode((string)($r['issues'] ?? '[]'), true) ?: [];
            return "✅ #$sid açıklaması kaydedildi." . ($issues ? "\n⚠️ " . implode("\n⚠️ ", $issues) : ' Kontrol temiz.');
        }
        $job = $this->db->job((int)$t['job']);
        if (!$job) {
            return 'İş bulunamadı';
        }
        $src = $this->jobSource($job);
        $p = $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$src, (string)$t['psid']]);
        if (!$p) {
            return 'Hazırlık bulunamadı';
        }
        $issues = array_merge(ServiceCheck::name((string)$p['name_src'], (string)$p['name_az']), ServiceCheck::description($text, (string)$p['name_az']));
        $this->db->run("UPDATE ap_prep SET desc_az = ?, issues = ?, ai_score = NULL, ai_note = '', ai_state = 'off', updated_at = ? WHERE source_id = ? AND psid = ?",
            [$text, json_encode(array_values(array_unique($issues)), JSON_UNESCAPED_UNICODE), time(), $src, (string)$t['psid']]);
        $this->db->run("UPDATE ap_items SET desc_new = ?, updated_at = ? WHERE source_id = ? AND psid = ? AND state IN ('pending_job','waiting','ready')", [$text, time(), $src, (string)$t['psid']]);
        if (in_array($job['status'], ['awaiting', 'editing'], true)) {
            try {
                App::flow()->sendPreview((int)$job['id']);
            } catch (\Throwable) {
            }
        }
        return '✅ ' . $t['psid'] . ' açıklaması kaydedildi (iş onaylanınca bu metin yazılır).' . ($issues ? "\n⚠️ " . implode("\n⚠️ ", $issues) : '');
    }

    // ------------------------------------------------------------------ cron

    /** @return array<string,mixed>|null rapor (kapalıysa null) */
    public static function cron(Db $db, ?Telegram $tg, array $config, int $deadline = 0, bool $force = false): ?array
    {
        $ap = new self($db, $tg, $config);
        return $ap->enabled() ? $ap->run($deadline, $force) : null;
    }

    /** @return array<string,mixed> */
    public function run(int $deadline = 0, bool $force = false): array
    {
        $rep = ['scanned' => false, 'new' => 0, 'held' => 0, 'cards' => 0, 'written' => 0, 'failed' => 0, 'ai' => 0, 'error' => ''];
        if (!$this->api()->configured()) {
            $rep['error'] = 'Panel API adresi/anahtarı yok';
            return $rep;
        }
        try {
            $rep['ai'] = $this->aiPending($deadline);
            if ($force || time() - (int)$this->db->get('ap_scan_at', '0') >= $this->minutes() * 60 - 10) {
                $this->db->set('ap_scan_at', (string)time());
                // Hızlı tarama: yalnız bilinen en büyük ID'den sonrakiler (1 istek). Tam liste saatte bir (ID boşlukları, eski numaralar).
                $full = $force || time() - (int)$this->db->get('ap_full_at', '0') >= 3600;
                $s = $this->scan($full);
                $rep['scanned'] = true;
                $rep['new'] = $s['new'];
                $rep['held'] = $s['held'];
            }
            $rep['cards'] = $this->cards();
            $w = $this->write();
            $rep['written'] = $w['written'];
            $rep['failed'] = $w['failed'];
            $this->remind();
            $this->digest();
        } catch (\Throwable $e) {
            $rep['error'] = $e->getMessage();
            $this->db->log('error', 'bot', 'Otomatik yayın: ' . $e->getMessage());
        }
        return $rep;
    }

    /** Bekleyen AI kontrolleri (20'şerli, süre sınırıyla). */
    private function aiPending(int $deadline): int
    {
        if (!$this->withAi()) {
            $this->db->run("UPDATE ap_prep SET ai_state = 'off' WHERE ai_state = 'pending'");
            return 0;
        }
        $n = 0;
        $jobs = [];
        while (!$deadline || time() < $deadline - 15) {
            $rows = $this->db->all("SELECT rowid AS rid, * FROM ap_prep WHERE ai_state = 'pending' ORDER BY updated_at LIMIT 20");
            if (!$rows) {
                break;
            }
            $res = ServiceCheck::aiReview($this->db, $this->config, array_map(static fn($r) => ['id' => (int)$r['rid'], 'src' => $r['name_src'], 'az' => $r['name_az'], 'desc' => $r['desc_az']], $rows));
            foreach ($rows as $r) {
                $x = $res[(int)$r['rid']] ?? null;
                $this->db->run('UPDATE ap_prep SET ai_score = ?, ai_note = ?, ai_state = ? WHERE rowid = ?', [$x['score'] ?? null, $x['note'] ?? '', $x ? 'done' : 'failed', (int)$r['rid']]);
                $this->db->run("UPDATE ap_items SET ai_score = ?, ai_note = ? WHERE source_id = ? AND psid = ? AND state IN ('waiting','pending_job','ready')", [$x['score'] ?? null, $x['note'] ?? '', (int)$r['source_id'], (string)$r['psid']]);
                if ($r['job_id']) {
                    $jobs[(int)$r['job_id']] = true;
                }
                $n++;
            }
            if (!$res) {
                break; // AI cevap vermedi: bu tur bu kadar
            }
        }
        foreach (array_keys($jobs) as $jid) { // işin Telegram mesajı puanlarla yenilenir
            $job = $this->db->job($jid);
            if ($job && in_array($job['status'], ['awaiting', 'editing'], true)) {
                try {
                    App::flow()->sendPreview($jid);
                } catch (\Throwable) {
                }
            }
        }
        return $n;
    }

    /**
     * Paneldeki servis listesi: daha önce görülmemiş servisler hazırlığa bağlanır.
     * İlk çalışmada mevcut servisler sessizce "görüldü" sayılır.
     * $full=false: Perfect Panel servis numaraları sırayla artar; yeni import edilenler bilinen en büyük numaradan sonra gelir:
     * yalnızca o aralık (200'erli, en çok 1000) tek istekle sorulur. Tam liste (8000 servis = 8 istek) saatte bir.
     * @return array{new:int,held:int,baseline:bool}
     */
    public function scan(bool $full = true): array
    {
        $api = $this->api();
        $maxSeen = (int)($this->db->one('SELECT MAX(id) m FROM ap_seen')['m'] ?? 0);
        if (!$full && $maxSeen > 0) {
            $list = [];
            for ($from = $maxSeen + 1, $round = 0; $round < 5; $round++, $from += 200) {
                $got = $api->byIds(range($from, $from + 199));
                array_push($list, ...array_values($got));
                if (!$got || max(array_keys($got)) < $from + 150) {
                    break; // aralığın sonuna yaklaşmadıysa daha fazlası yok
                }
            }
        } else {
            $list = $api->services();
            $this->db->set('ap_full_at', (string)time());
        }
        $seen = $full || !$maxSeen ? array_flip(array_map('intval', array_column($this->db->all('SELECT id FROM ap_seen'), 'id'))) : [];
        $now = time();
        $mark = function (array $ids) use ($now): void {
            $this->db->tx(function () use ($ids, $now): void {
                $st = $this->db->pdo->prepare('INSERT OR IGNORE INTO ap_seen(id, first_seen) VALUES(?,?)');
                foreach ($ids as $id) {
                    $st->execute([(int)$id, $now]);
                }
            });
        };
        if ($maxSeen === 0) { // ilk çalışma: mevcutlar kaydedilir; adı İngilizce kalmış olanlar (bankada onaylı karşılığı var) sorulur
            $mark(array_column($list, 'id'));
            $c = $this->catchUp($list);
            $this->db->log('info', 'bot', 'Otomatik yayın başladı: paneldeki ' . count($list) . ' servis kaydedildi; bundan sonra eklenenler işlenir'
                . ($c ? "; adı çevrilmemiş $c servis onaya sunuldu" : ''));
            return ['new' => $c, 'held' => 0, 'baseline' => true];
        }
        $new = array_values(array_filter($list, static fn($s) => $full ? !isset($seen[(int)$s['id']]) : (int)$s['id'] > $maxSeen));
        $new = array_slice($new, 0, 300);
        $engine = new Engine($this->db, Dictionary::load($this->db));
        $hold = [];
        foreach ($new as $s) {
            $sid = (int)$s['id'];
            $src = $s['provider'] !== '' ? (int)($api->sourceIdFor($s['provider']) ?? 0) : 0;
            $raw = trim((string)$s['provider_service_id']);
            $psid = $raw === '' ? '' : (ctype_digit($raw) ? (string)(int)$raw : $raw); // "00071" → "71"; harfli ID olduğu gibi
            $flags = ['refill' => $s['refill'], 'refill_days' => $s['refill_days'] ?? null, 'min' => $s['min'], 'max' => $s['max']];
            $p = $psid !== '' ? $this->db->one('SELECT * FROM ap_prep WHERE source_id = ? AND psid = ?', [$src, $psid]) : null;
            if (!$p && $psid !== '') { // sağlayıcı bir tarafta tanınmıyorsa (kanalın sağlayıcısı seçilmemiş / panelde takma ad): aynı servis ID + aynı ad
                foreach ($this->db->all('SELECT * FROM ap_prep WHERE psid = ? AND (source_id = 0 OR ? = 0)', [$psid, $src]) as $c) {
                    if (Learner::same((string)$c['name_src'], $s['name'])) {
                        $p = $c;
                        break;
                    }
                }
            }
            $key = $psid !== '' ? $psid : 'sid:' . $sid;
            $jobOpen = $p && $p['status'] === 'pending' && $p['job_id']
                && in_array((string)($this->db->one('SELECT status FROM jobs WHERE id = ?', [(int)$p['job_id']])['status'] ?? ''), ['new', 'awaiting', 'editing'], true);
            if ($p && ($p['status'] === 'approved' || $jobOpen)) {
                // panelin gerçek ayarıyla yeniden kontrol (ör. refill kapalı ama adda Qarantili)
                $issues = ServiceCheck::name((string)$p['name_src'], (string)$p['name_az'], $flags);
                if ($this->withDesc()) {
                    $issues = array_merge($issues, ServiceCheck::description((string)$p['desc_az'], (string)$p['name_az']));
                }
                $issues = array_values(array_unique($issues));
                $state = $p['status'] === 'approved' ? ($issues ? 'waiting' : 'ready') : 'pending_job';
                $row = [(string)$p['name_az'], (string)$p['desc_az'], $issues, $p['ai_score'] !== null ? (int)$p['ai_score'] : null, (string)$p['ai_note'], (int)$p['source_id']];
            } else {
                $isAz = (bool)preg_match('/[əƏ]/u', $s['name']); // eklentide "Çevir"e basılarak import edilmiş: ad zaten Azerice
                $tr = $isAz ? ['text' => $s['name'], 'unknown' => [], 'via' => 'already'] : $engine->translate($s['name']);
                $p = $this->prepare($src, $key, $s['name'], $tr['text'], $tr['unknown'], null, $tr['via'], $flags);
                $issues = json_decode((string)$p['issues'], true) ?: [];
                // botta senin onayladığın ad (bankada "onaylı/elle" kaydı) ve kontrol temiz → sorulmadan yazılır
                $approved = !$isAz && $tr['via'] === 'bank' && !$issues && $this->userApproved($engine->strip($s['name']), (string)$tr['text']);
                $state = $approved ? 'ready' : 'waiting'; // diğerleri kartta ("temiz olanları onaysız yaz" ayarı orada uygulanır)
                $row = [(string)$p['name_az'], (string)$p['desc_az'], $issues, null, '', $src];
                if ($approved) {
                    $this->db->run("UPDATE ap_prep SET status = 'approved' WHERE source_id = ? AND psid = ?", [$src, $key]);
                }
            }
            $held = in_array($state, ['waiting', 'pending_job'], true) && $this->hold() && $s['status'] === 'enabled';
            $this->db->run('INSERT OR REPLACE INTO ap_items(sid, source_id, psid, category, batch, wbatch, name_src, name_new, desc_new, name_old, desc_old, issues, ai_score, ai_note, state, held, dry_noted, note, created_at, updated_at)
                VALUES(?,?,?,?,NULL,NULL,?,?,?,NULL,NULL,?,?,?,?,?,0,?,?,?)',
                [$sid, $row[5], $key, (string)$s['category_name'], $s['name'], $row[0], $row[1], json_encode($row[2], JSON_UNESCAPED_UNICODE), $row[3], $row[4], $state, $held ? 1 : 0, '', $now, $now]);
            if ($held) {
                $hold[] = $sid;
            }
        }
        $heldN = 0;
        if ($hold && $this->mode() === 'on') {
            try {
                $r = $api->changeStatus($hold, 'disabled');
                $heldN = count($r['ids']);
                if ($r['skipped']) {
                    $this->db->run('UPDATE ap_items SET held = 0 WHERE sid IN (' . implode(',', array_map('intval', $r['skipped'])) . ')');
                }
            } catch (\Throwable $e) {
                $this->db->run('UPDATE ap_items SET held = 0 WHERE sid IN (' . implode(',', $hold) . ')');
                $this->say('⚠️ <b>Yeni servisler kapatılamadı</b>: ' . Telegram::esc($e->getMessage()) . "\nServisler açık kaldı; onay bekliyor.");
            }
        } elseif ($hold) {
            $this->db->run('UPDATE ap_items SET held = 0 WHERE sid IN (' . implode(',', $hold) . ')'); // deneme modu: kapatılmaz
        }
        $mark(array_column($list, 'id'));
        if ($new) {
            $this->db->log('info', 'bot', 'Otomatik yayın: panelde ' . count($new) . ' yeni servis' . ($heldN ? ", $heldN tanesi onaya kadar kapatıldı" : ''));
        }
        return ['new' => count($new), 'held' => $heldN, 'baseline' => false];
    }

    /** Bu ad çifti botta (ya da elle) onaylanmış mı: bankada "approved"/"manual" kaynaklı tam kayıt. */
    private function userApproved(string $en, string $az): bool
    {
        return (bool)$this->db->one("SELECT 1 x FROM tm WHERE kind = 'service' AND en_norm = ? AND az = ? AND status = 'ok' AND origin IN ('approved','manual')", [Memory::norm($en), $az]);
    }

    /**
     * Panelde adı hâlâ kaynak dilde (İngilizce) kalmış, ama çeviri bankasında onaylı Azerice karşılığı olan servisler
     * (ör. botta onaylandı, sonra eklentide "Çevir"e basmadan import edildi). Onay kartına eklenir; açık servis KAPATILMAZ.
     * $list verilmezse paneldeki bütün liste okunur. @return int eklenen servis sayısı
     */
    public function catchUp(?array $list = null): int
    {
        $api = $this->api();
        $list ??= $api->services();
        $engine = new Engine($this->db, Dictionary::load($this->db));
        $mem = $engine->memory();
        $now = time();
        $n = 0;
        foreach ($list as $s) {
            $sid = (int)$s['id'];
            if ($n >= 300 || preg_match('/[əƏ]/u', $s['name']) || $this->db->one('SELECT 1 x FROM ap_items WHERE sid = ?', [$sid])) {
                continue; // en çok 300; Azerice harf varsa zaten çevrilmiş; listede olan tekrar eklenmez
            }
            $az = $mem->lookup('service', $engine->strip($s['name']));
            if ($az === null || Learner::same($az, $s['name'])) {
                continue;
            }
            $src = $s['provider'] !== '' ? (int)($api->sourceIdFor($s['provider']) ?? 0) : 0;
            $raw = trim((string)$s['provider_service_id']);
            $key = $raw === '' ? 'sid:' . $sid : (ctype_digit($raw) ? (string)(int)$raw : $raw);
            $p = $this->prepare($src, $key, $s['name'], $az, [], null, 'bank',
                ['refill' => $s['refill'], 'refill_days' => $s['refill_days'] ?? null, 'min' => $s['min'], 'max' => $s['max']]);
            $this->db->run('INSERT OR REPLACE INTO ap_items(sid, source_id, psid, category, batch, wbatch, name_src, name_new, desc_new, name_old, desc_old, issues, ai_score, ai_note, state, held, dry_noted, note, created_at, updated_at)
                VALUES(?,?,?,?,NULL,NULL,?,?,?,NULL,NULL,?,NULL,?,?,0,0,?,?,?)',
                [$sid, $src, $key, (string)$s['category_name'], $s['name'], (string)$p['name_az'], (string)$p['desc_az'], (string)$p['issues'], '', 'waiting', 'adı çevrilmemiş kalmıştı', $now, $now]);
            $n++;
        }
        if ($n) {
            $this->db->log('info', 'bot', "Otomatik yayın: adı çevrilmemiş $n servis bulundu, onaya sunuldu");
        }
        return $n;
    }

    // ------------------------------------------------------------------ 5) Telegram onayı

    /** Onay bekleyen ve henüz karta konmamış servisler için toplu kart. */
    private function cards(): int
    {
        $rows = $this->db->all("SELECT a.*, p.ai_state, p.via FROM ap_items a LEFT JOIN ap_prep p ON p.source_id = a.source_id AND p.psid = a.psid
            WHERE a.state = 'waiting' AND a.batch IS NULL ORDER BY a.sid LIMIT 100");
        $rows = array_values(array_filter($rows, static fn($r) => ($r['ai_state'] ?? '') !== 'pending' || time() - (int)$r['created_at'] > self::AI_WAIT));
        if ($this->trustClean()) { // "temiz olanları onaysız yaz": sorun yok, ad bankadan, AI puanı iyi (ya da AI kapalı)
            $auto = array_values(array_filter($rows, fn($r) => !$this->suspicious($r) && ($r['via'] ?? '') === 'bank'
                && ($r['ai_score'] !== null || !$this->withAi())));
            if ($auto) {
                $this->db->run("UPDATE ap_items SET state = 'ready', note = 'temiz: onaysız', updated_at = ? WHERE sid IN (" . implode(',', array_map(static fn($r) => (int)$r['sid'], $auto)) . ')', [time()]);
                $ids = array_flip(array_map(static fn($r) => (int)$r['sid'], $auto));
                $rows = array_values(array_filter($rows, static fn($r) => !isset($ids[(int)$r['sid']])));
            }
        }
        if (!$rows) {
            return 0;
        }
        $this->db->run('INSERT INTO ap_batches(created_at, kind) VALUES(?, ?)', [time(), 'approve']);
        $b = (int)$this->db->pdo->lastInsertId();
        $this->db->run('UPDATE ap_items SET batch = ? WHERE sid IN (' . implode(',', array_map(static fn($r) => (int)$r['sid'], $rows)) . ')', [$b]);
        $this->sendCard($b);
        return 1;
    }

    private function suspicious(array $r): bool
    {
        return (json_decode((string)$r['issues'], true) ?: []) !== [] || ($r['ai_score'] !== null && (int)$r['ai_score'] < ServiceCheck::MIN_SCORE);
    }

    /** @return array{0:string,1:array} kart metni ve düğmeleri */
    public function renderCard(int $b): array
    {
        $rows = $this->db->all('SELECT * FROM ap_items WHERE batch = ? ORDER BY sid', [$b]);
        $wait = array_values(array_filter($rows, static fn($r) => $r['state'] === 'waiting'));
        $sus = array_values(array_filter($wait, fn($r) => $this->suspicious($r)));
        $cats = [];
        foreach ($rows as $r) {
            if ((string)$r['category'] !== '') {
                $cats[(string)$r['category']] = true;
            }
        }
        $h = '🆕 <b>Panele ' . count($rows) . ' yeni servis eklendi</b>' . ($cats ? ' · ' . Telegram::esc(implode(', ', array_slice(array_keys($cats), 0, 3))) : '') . "\n";
        if ($wait) {
            $h .= '✅ ' . (count($wait) - count($sus)) . ' temiz' . ($sus ? ' · ⚠️ ' . count($sus) . ' şüpheli' : '')
                . ($this->mode() === 'on' && array_filter($wait, static fn($r) => (int)$r['held']) ? ' · 🔒 onaya kadar kapalı' : '') . "\n\n";
        }
        $shown = 0;
        foreach ($rows as $r) {
            $icon = ['waiting' => $this->suspicious($r) ? '⚠️' : '•', 'ready' => '⏳', 'done' => '✅', 'failed' => '⛔', 'skipped' => '🔒', 'undone' => '↶', 'pending_job' => '⏳'][$r['state']] ?? '•';
            $issues = json_decode((string)$r['issues'], true) ?: [];
            $line = $icon . ' <b>' . (int)$r['sid'] . '</b> ' . Telegram::esc((string)$r['name_new'])
                . ($r['ai_score'] !== null ? ' · 🤖' . (int)$r['ai_score'] : '')
                . ($issues ? "\n   ⚠️ " . Telegram::esc($issues[0]) : '') . "\n";
            if (mb_strlen($h . $line) > 3300) {
                $h .= '… +' . (count($rows) - $shown) . " servis (tam liste web panelde: Otomatik yayın)\n";
                break;
            }
            $h .= $line;
            $shown++;
        }
        $kb = [];
        if ($wait) {
            $h .= "\n❓ <b>Ad ve açıklama panele yazılsın mı?</b>";
            $kb[] = [['text' => '✅ Hepsini yaz' . ($this->mode() === 'on' ? ' ve aç' : ''), 'callback_data' => "ap:ok:$b"]];
            $row2 = [];
            if ($sus) {
                $row2[] = ['text' => '⚠️ Şüphelileri göster', 'callback_data' => "ap:sus:$b"];
            }
            $row2[] = ['text' => '📄 Açıklamalar', 'callback_data' => "ap:desc:$b"];
            $kb[] = $row2;
            $kb[] = [['text' => '✏️ Ad düzelt', 'callback_data' => "ap:ed:$b"], ['text' => '🔒 Kapalı bırak', 'callback_data' => "ap:no:$b"]];
        } elseif (array_filter($rows, static fn($r) => $r['state'] === 'done')) {
            $kb[] = [['text' => '↶ Geri al', 'callback_data' => "ap:undo:$b"]];
        }
        return [$h, $kb];
    }

    private function sendCard(int $b): void
    {
        [$h, $kb] = $this->renderCard($b);
        $batch = $this->db->one('SELECT * FROM ap_batches WHERE id = ?', [$b]);
        if ($batch && $batch['msg_id'] && $this->tg && $this->owner()) {
            try {
                $this->tg->editMessage($this->owner(), (int)$batch['msg_id'], $h, $kb);
                return;
            } catch (\Throwable) {
                // düzenlenemedi (çok eski): yenisi gönderilir
            }
        }
        $mid = $this->say($h, $kb);
        if ($mid) {
            $this->db->run('UPDATE ap_batches SET msg_id = ? WHERE id = ?', [$mid, $b]);
        }
    }

    /** Telegram düğmeleri: ap:ok|sus|desc|ed|no|undo:<toplu> · ap:ok1|sk1:<servis>. */
    public function callback(string $data): string
    {
        if (!preg_match('/^ap:(ok|sus|desc|ed|no|undo|ok1|sk1|dd):(\d+)$/', $data, $m)) {
            return '';
        }
        $id = (int)$m[2];
        switch ($m[1]) {
            case 'ok':
                $n = $this->db->run("UPDATE ap_items SET state = 'ready', updated_at = ? WHERE batch = ? AND state = 'waiting'", [time(), $id]);
                $w = $n ? $this->write() : ['written' => 0, 'failed' => 0];
                $this->sendCard($id);
                return $n ? ($this->mode() === 'dry' ? "Deneme modu: $n servis yazılacaktı" : "{$w['written']} servis yazıldı" . ($w['failed'] ? ", {$w['failed']} hata" : '')) : 'Bekleyen servis yok';
            case 'sus':
                $rows = array_values(array_filter($this->db->all("SELECT * FROM ap_items WHERE batch = ? AND state = 'waiting' ORDER BY sid", [$id]), fn($r) => $this->suspicious($r)));
                foreach (array_slice($rows, 0, 15) as $r) {
                    $issues = json_decode((string)$r['issues'], true) ?: [];
                    $this->say('⚠️ <b>' . (int)$r['sid'] . "</b>\n📝 " . Telegram::esc((string)$r['name_src']) . "\n🇦🇿 <b>" . Telegram::esc((string)$r['name_new']) . "</b>\n"
                        . ($issues ? '⚠️ ' . Telegram::esc(implode("\n⚠️ ", $issues)) . "\n" : '')
                        . ($r['ai_score'] !== null ? '🤖 ' . (int)$r['ai_score'] . '/5 ' . Telegram::esc((string)$r['ai_note']) . "\n" : '')
                        . ($r['desc_new'] !== '' ? '<blockquote>' . Telegram::esc(mb_strimwidth((string)$r['desc_new'], 0, 700, '…')) . '</blockquote>' : ''),
                        [[['text' => '✅ Yaz', 'callback_data' => 'ap:ok1:' . (int)$r['sid']], ['text' => '✏️ Açıklama', 'callback_data' => 'ap:dd:' . (int)$r['sid']], ['text' => '🔒 Kapalı bırak', 'callback_data' => 'ap:sk1:' . (int)$r['sid']]]]);
                }
                return count($rows) . ' şüpheli servis gönderildi';
            case 'desc':
                $blocks = [];
                foreach ($this->db->all("SELECT * FROM ap_items WHERE batch = ? AND desc_new != '' ORDER BY sid", [$id]) as $r) {
                    $editable = in_array($r['state'], ['waiting', 'skipped', 'failed'], true);
                    $blocks[] = ['<b>' . (int)$r['sid'] . '</b> · ' . Telegram::esc((string)$r['name_new']) . "\n<blockquote>" . Telegram::esc(mb_strimwidth((string)$r['desc_new'], 0, 900, '…')) . "</blockquote>\n",
                        '✏️ ' . (int)$r['sid'], $editable ? 'ap:dd:' . (int)$r['sid'] : ''];
                }
                $this->sayBlocks('📄 <b>Açıklamalar</b>' . "\n\n", $blocks);
                return $blocks ? 'Açıklamalar gönderildi' : 'Açıklama yok';
            case 'dd':
                return $this->startDescEdit(['k' => 'item', 'sid' => $id]);
            case 'ed':
                $this->db->set('editing_ap', (string)$id);
                $this->say("✏️ <b>Ad düzeltme</b>\nHer satıra bir servis: <code>servis ID | yeni ad</code>\nÖrnek: <code>9001 | Instagram İzləyici | 30 Gün Qarantili</code>\nAçıklama için kartta “📄 Açıklamalar” → ✏️ düğmesi. Vazgeçmek için /iptal");
                return 'Düzeltmeleri yaz';
            case 'no':
                $n = $this->db->run("UPDATE ap_items SET state = 'skipped', updated_at = ? WHERE batch = ? AND state = 'waiting'", [time(), $id]);
                $this->sendCard($id);
                return "$n servis kapalı bırakıldı (web panelden sonra yazabilirsin)";
            case 'undo':
                return $this->undoBatch($id);
            case 'ok1':
            case 'sk1':
                $ok = $m[1] === 'ok1';
                $n = $this->db->run("UPDATE ap_items SET state = ?, updated_at = ? WHERE sid = ? AND state = 'waiting'", [$ok ? 'ready' : 'skipped', time(), $id]);
                $w = $n && $ok ? $this->write() : null;
                $b = (int)($this->db->one('SELECT batch FROM ap_items WHERE sid = ?', [$id])['batch'] ?? 0);
                if ($b) {
                    $this->sendCard($b);
                }
                return !$n ? 'Bu servis artık beklemiyor' : ($ok ? ($w && $w['written'] ? 'Yazıldı' : ($this->mode() === 'dry' ? 'Deneme modu: yazılacaktı' : 'Yazılamadı, Kayıtlar\'a bak')) : 'Kapalı bırakıldı');
        }
        return '';
    }

    /** Telegram'dan "ID | yeni ad" satırları. @return array{changed:int,errors:list<string>} */
    public function applyEdits(int $batch, string $text): array
    {
        $changed = 0;
        $errors = [];
        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*#?(\d+)\s*\|\s*(.+)$/u', $line, $m)) {
                $errors[] = 'Anlaşılmadı: ' . mb_strimwidth($line, 0, 60, '…');
                continue;
            }
            $r = $this->db->one("SELECT * FROM ap_items WHERE sid = ? AND state IN ('waiting','skipped','failed')", [(int)$m[1]]);
            if (!$r || ($batch && (int)$r['batch'] !== $batch)) {
                $errors[] = "#{$m[1]} bu listede bekleyen servis değil";
                continue;
            }
            $this->editItem((int)$m[1], trim($m[2]), null);
            $changed++;
        }
        if ($batch) {
            $this->sendCard($batch);
        }
        return ['changed' => $changed, 'errors' => $errors];
    }

    /** Ad ve/veya açıklama elle düzeltildi: kontrol yeniden yapılır, düzeltme bankaya öğrenilir. */
    public function editItem(int $sid, ?string $name, ?string $desc): void
    {
        $r = $this->db->one('SELECT * FROM ap_items WHERE sid = ?', [$sid]);
        if (!$r) {
            throw new \InvalidArgumentException("Servis #$sid listede yok");
        }
        $name = $name !== null && trim($name) !== '' ? trim($name) : (string)$r['name_new'];
        $desc = $desc !== null ? trim(str_replace(["\r\n", "\r"], "\n", $desc)) : (string)$r['desc_new'];
        $issues = ServiceCheck::name((string)$r['name_src'], $name);
        if ($this->withDesc()) {
            $issues = array_merge($issues, ServiceCheck::description($desc, $name));
        }
        $this->db->run('UPDATE ap_items SET name_new = ?, desc_new = ?, issues = ?, ai_score = NULL, ai_note = ?, note = ?, updated_at = ? WHERE sid = ?',
            [$name, $desc, json_encode(array_values(array_unique($issues)), JSON_UNESCAPED_UNICODE), '', 'elle düzeltildi', time(), $sid]);
    }

    // ------------------------------------------------------------------ 6) yazma, doğrulama, açma

    /** Yazılmaya hazır servisler: yedek → yaz → geri oku → (kapattıysak) aç. @return array{written:int,failed:int} */
    public function write(int $limit = 300): array
    {
        $rows = $this->db->all("SELECT * FROM ap_items WHERE state = 'ready' ORDER BY sid LIMIT " . max(1, $limit));
        if (!$rows) {
            return ['written' => 0, 'failed' => 0];
        }
        if ($this->mode() === 'dry') {
            $todo = array_values(array_filter($rows, static fn($r) => !(int)$r['dry_noted']));
            if ($todo) {
                $lines = array_map(static fn($r) => '• <b>' . (int)$r['sid'] . '</b> ' . Telegram::esc((string)$r['name_src']) . "\n   → " . Telegram::esc((string)$r['name_new']) . ($r['desc_new'] !== '' ? ' (+ açıklama)' : ''), array_slice($todo, 0, 25));
                $this->say("🧪 <b>Deneme modu</b> — açık olsaydı panele yazılacaktı (" . count($todo) . " servis):\n\n" . implode("\n", $lines) . (count($todo) > 25 ? "\n…" : '') . "\n\nAyarlar → Yayın → Otomatik yayın: “Açık” yapınca yazılır.");
                $this->db->run('UPDATE ap_items SET dry_noted = 1 WHERE sid IN (' . implode(',', array_map(static fn($r) => (int)$r['sid'], $todo)) . ')');
            }
            return ['written' => 0, 'failed' => 0];
        }
        $api = $this->api();
        $lang = $this->lang();
        $ids = array_map(static fn($r) => (int)$r['sid'], $rows);
        $byId = array_column($rows, null, 'sid');
        // yedek: paneldeki şimdiki ad/açıklama
        $cur = [];
        try {
            foreach ($api->namesDescriptions($ids, $lang ?? '') as $sid => $langs) {
                $cur[(int)$sid] = $lang !== null ? ($langs[$lang] ?? ['name' => '', 'description' => '']) : (reset($langs) ?: ['name' => '', 'description' => '']);
            }
        } catch (\Throwable $e) {
            $this->db->log('error', 'bot', 'Otomatik yayın: yedek okunamadı, yazılmadı: ' . $e->getMessage());
            $this->say('⛔ <b>Otomatik yayın</b>: paneldeki mevcut ad/açıklama okunamadı (yedek alınamadığı için yazılmadı): ' . Telegram::esc($e->getMessage()));
            return ['written' => 0, 'failed' => 0];
        }
        $edits = [];
        foreach ($rows as $r) {
            $sid = (int)$r['sid'];
            $this->db->run('UPDATE ap_items SET name_old = ?, desc_old = ? WHERE sid = ? AND name_old IS NULL', [$cur[$sid]['name'] ?? '', $cur[$sid]['description'] ?? '', $sid]);
            $e = ['id' => $sid, 'lang_code' => $lang, 'name' => (string)$r['name_new']];
            if ($this->withDesc() && trim((string)$r['desc_new']) !== '') {
                $e['description'] = (string)$r['desc_new'];
            }
            $edits[] = $e;
        }
        try {
            $res = $api->editNamesDescriptions($edits);
        } catch (\Throwable $e) {
            $this->db->run("UPDATE ap_items SET state = 'failed', note = ?, updated_at = ? WHERE sid IN (" . implode(',', $ids) . ')', [mb_substr($e->getMessage(), 0, 300), time()]);
            $this->say('⛔ <b>Otomatik yayın: panele yazılamadı</b>' . "\n" . Telegram::esc($e->getMessage()));
            return ['written' => 0, 'failed' => count($ids)];
        }
        // doğrulama: geri oku
        $back = [];
        try {
            foreach ($api->namesDescriptions(array_keys($res['applied']), $lang ?? '') as $sid => $langs) {
                $back[(int)$sid] = $lang !== null ? ($langs[$lang] ?? null) : (reset($langs) ?: null);
            }
        } catch (\Throwable $e) {
            $this->db->log('warn', 'bot', 'Otomatik yayın: doğrulama okunamadı: ' . $e->getMessage());
        }
        $norm = static fn(?string $s): string => trim(preg_replace('/\s+/u', ' ', (string)$s) ?? '');
        $done = [];
        $failed = 0;
        $enable = [];
        $mem = new Memory($this->db);
        foreach ($ids as $sid) {
            $r = $byId[$sid];
            if (isset($res['errors'][$sid]) || !isset($res['applied'][$sid])) {
                $failed++;
                $this->db->run("UPDATE ap_items SET state = 'failed', note = ?, updated_at = ? WHERE sid = ?", [mb_substr($res['errors'][$sid] ?? 'Panel bu servisi işlemedi', 0, 300), time(), $sid]);
                continue;
            }
            $b = $back[$sid] ?? null;
            $verified = $b !== null && $norm($b['name']) === $norm((string)$r['name_new'])
                && (!$this->withDesc() || trim((string)$r['desc_new']) === '' || $norm($b['description']) === $norm((string)$r['desc_new']));
            $this->db->run("UPDATE ap_items SET state = 'done', note = ?, updated_at = ? WHERE sid = ?", [$verified ? 'yazıldı, doğrulandı' : ($b === null ? 'yazıldı (doğrulanamadı)' : 'yazıldı, ama geri okunan metin farklı'), time(), $sid]);
            $done[] = $sid;
            if ((int)$r['held']) {
                $enable[] = $sid;
            }
            // bankaya öğren ve açıklama bölümünü güncelle (eklenti aynı servise ikinci kez açıklama önermesin)
            if (!Learner::same((string)$r['name_src'], (string)$r['name_new'])) $mem->learn('service', (string)$r['name_src'], (string)$r['name_new'], $r['note'] === 'elle düzeltildi' ? 'manual' : 'approved', ['own_service' => $sid, 'provider_source' => (int)$r['source_id'] ?: null, 'provider_service' => ctype_digit((string)$r['psid']) ? (int)$r['psid'] : null]);
            if ($this->withDesc() && trim((string)$r['desc_new']) !== '') {
                $this->db->run('UPDATE panel_desc SET description = ?, name = ?, at = ? WHERE id = ?', [(string)$r['desc_new'], (string)$r['name_new'], time(), $sid]);
                $this->db->run("UPDATE desc_props SET text = ?, status = 'verified', updated_at = ? WHERE sid = ? AND status != 'verified'", [(string)$r['desc_new'], time(), $sid]);
            }
        }
        if ($enable) {
            try {
                $en = $api->changeStatus($enable, 'enabled');
                $this->db->run('UPDATE ap_items SET held = 0 WHERE sid IN (' . implode(',', array_map('intval', $en['ids'])) . ')');
            } catch (\Throwable $e) {
                $this->say('⚠️ Servisler yazıldı ama açılamadı: ' . Telegram::esc($e->getMessage()) . "\nPanelden aç: " . implode(', ', $enable));
            }
        }
        if ($done) {
            $this->db->run('INSERT INTO ap_batches(created_at, kind) VALUES(?, ?)', [time(), 'written']);
            $wb = (int)$this->db->pdo->lastInsertId();
            $this->db->run('UPDATE ap_items SET wbatch = ? WHERE sid IN (' . implode(',', $done) . ')', [$wb]);
            $names = array_map(static fn($sid) => '• <b>' . $sid . '</b> ' . Telegram::esc((string)$byId[$sid]['name_new']), array_slice($done, 0, 20));
            $mid = $this->say('✅ <b>' . count($done) . ' servis panele yazıldı' . ($enable ? ' ve açıldı' : '') . "</b>\n" . implode("\n", $names) . (count($done) > 20 ? "\n…" : '')
                . ($failed ? "\n⛔ $failed servis yazılamadı (web panel → Otomatik yayın)" : ''),
                [[['text' => '↶ Geri al', 'callback_data' => "ap:undo:$wb"]]]);
            if ($mid) {
                $this->db->run('UPDATE ap_batches SET msg_id = ? WHERE id = ?', [$mid, $wb]);
            }
        } elseif ($failed) {
            $this->say("⛔ <b>Otomatik yayın</b>: $failed servis yazılamadı. Ayrıntı: web panel → Otomatik yayın.");
        }
        $this->db->log('info', 'bot', 'Otomatik yayın: ' . count($done) . " servis yazıldı, $failed hata");
        return ['written' => count($done), 'failed' => $failed];
    }

    /** Yazılan bir grubu geri al: yedekteki eski ad/açıklama yazılır (servis durumu değiştirilmez). */
    public function undoBatch(int $wb): string
    {
        $rows = $this->db->all("SELECT * FROM ap_items WHERE (wbatch = ? OR batch = ?) AND state = 'done'", [$wb, $wb]);
        return $this->undo($rows);
    }

    /** @param list<array> $rows */
    public function undo(array $rows): string
    {
        if (!$rows) {
            return 'Geri alınacak yazılmış servis yok';
        }
        if ($this->mode() !== 'on') {
            return 'Otomatik yayın açık değil';
        }
        $edits = [];
        foreach ($rows as $r) {
            if ($r['name_old'] === null || trim((string)$r['name_old']) === '') {
                continue; // yedek yok: varsayılan dilin adı boş yazılamaz
            }
            $e = ['id' => (int)$r['sid'], 'lang_code' => $this->lang(), 'name' => (string)$r['name_old']];
            if ($this->withDesc() && trim((string)$r['desc_new']) !== '') {
                $e['description'] = trim((string)$r['desc_old']) !== '' ? (string)$r['desc_old'] : null; // eskisi boşsa açıklama silinir
            }
            $edits[] = $e;
        }
        if (!$edits) {
            return 'Yedek yok, geri alınamadı';
        }
        $res = $this->api()->editNamesDescriptions($edits);
        $ok = array_keys($res['applied']);
        if ($ok) {
            $this->db->run("UPDATE ap_items SET state = 'undone', note = 'geri alındı', updated_at = ? WHERE sid IN (" . implode(',', array_map('intval', $ok)) . ')', [time()]);
            foreach ($rows as $r) {
                if (in_array((int)$r['sid'], $ok, true)) {
                    $this->db->run('UPDATE panel_desc SET description = ?, name = ? WHERE id = ?', [(string)$r['desc_old'], (string)$r['name_old'], (int)$r['sid']]);
                }
            }
        }
        $this->db->log('info', 'bot', 'Otomatik yayın geri alındı: ' . count($ok) . ' servis' . ($res['errors'] ? ', ' . count($res['errors']) . ' hata' : ''));
        return count($ok) . ' servis eski hâline döndü' . ($res['errors'] ? ', ' . count($res['errors']) . ' hata' : '');
    }

    // ------------------------------------------------------------------ hatırlatma, özet

    private function remind(): void
    {
        foreach ($this->db->all("SELECT b.id FROM ap_batches b WHERE b.kind = 'approve' AND b.reminded = 0 AND b.created_at < ?
            AND EXISTS (SELECT 1 FROM ap_items a WHERE a.batch = b.id AND a.state = 'waiting')", [time() - self::REMIND_AFTER]) as $b) {
            $n = (int)($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE batch = ? AND state = 'waiting' AND held = 1", [(int)$b['id']])['c'] ?? 0);
            $this->say('⏰ <b>Onay bekleyen yeni servisler</b> (3 saattir)' . ($n ? " — $n servis kapalı, satış yok" : '') . '. Yukarıdaki karttan onayla.');
            $this->db->run('UPDATE ap_batches SET reminded = 1 WHERE id = ?', [(int)$b['id']]);
        }
    }

    /** Gün sonu (gece 23:00'ten sonra ilk turda) özet; o gün hiçbir şey olmadıysa gönderilmez. */
    private function digest(): void
    {
        $tz = new \DateTimeZone((string)($this->config['timezone'] ?? 'Asia/Baku'));
        $now = new \DateTimeImmutable('now', $tz);
        $day = $now->format('Y-m-d');
        if ((int)$now->format('G') < 23 || $this->db->get('ap_digest_day') === $day) {
            return;
        }
        $this->db->set('ap_digest_day', $day);
        $from = (new \DateTimeImmutable($day . ' 00:00:00', $tz))->getTimestamp();
        $c = static fn(array $r): int => (int)($r['c'] ?? 0);
        $added = $c($this->db->one('SELECT COUNT(*) c FROM ap_items WHERE created_at >= ?', [$from]) ?? []);
        if (!$added) {
            return;
        }
        $done = $c($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE created_at >= ? AND state = 'done'", [$from]) ?? []);
        $auto = $c($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE created_at >= ? AND state = 'done' AND batch IS NULL", [$from]) ?? []);
        $wait = $c($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE state IN ('waiting','pending_job')", []) ?? []);
        $fail = $c($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE created_at >= ? AND state = 'failed'", [$from]) ?? []);
        $this->say("📊 <b>Bugün otomatik yayın</b>\n• $added yeni servis panele eklendi\n• $done tanesi yazıldı" . ($auto ? " ($auto tanesi önceden onaylıydı)" : '')
            . ($wait ? "\n• ⏳ $wait servis onay bekliyor" : '') . ($fail ? "\n• ⛔ $fail hata" : ''));
    }

    /** Web panel: özet sayılar. @return array<string,int> */
    public function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATES), 0);
        foreach ($this->db->all('SELECT state, COUNT(*) c FROM ap_items GROUP BY state') as $r) {
            $out[$r['state']] = (int)$r['c'];
        }
        return $out;
    }
}
