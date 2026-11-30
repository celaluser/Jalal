<?php
declare(strict_types=1);

namespace TgWatch;

/**
 * Admin API v2'nin servis işlemleri (Kasım 2026'da eklendi):
 *   GET /services                    servis listesi: kategori, sağlayıcı, sağlayıcı servis ID'si, fiyatlar, durum
 *   GET /services/names-descriptions servis adları ve açıklamaları (dillere göre)
 *   POST /services/change-status     servis aç/kapat (PanelBot, AutoPublish)
 *   POST /services/edit-names-descriptions  ad ve açıklama yazma, dillere göre (AutoPublish; en çok 100 kayıt/istek,
 *                                    tek hatalı kayıt bütün paketi reddeder: 422 "Nothing is saved")
 *
 * Bununla eşleştirme tahmin olmaktan çıkar: panel her servisin hangi sağlayıcının hangi servisi olduğunu söyler.
 *   - Ad çifti:       sağlayıcı servisinin adı (remote_services) → senin panelindeki ad      (tm kind=service, origin=panel)
 *   - Kategori çifti: sağlayıcı kategorisi → senin kategorin (en çok oy alan)                 (tm kind=category, origin=panel)
 *   - Açıklama çifti: sağlayıcının açıklaması (API veriyorsa) → senin Azerice açıklaman,
 *                     ve panelindeki başka dil sürümü (en/tr/ru) → Azerice sürüm                (tm kind=desc, origin=panel)
 * Panelde bu işlemlere API anahtarının ayarlarından izin verilmeli; sağlayıcı bilgisi gizlenirse (anahtar ayarı) kesin eşleşme yapılamaz.
 * DENENMEDİ: gerçek panele istek bu ortamdan yapılamadı; alan adları Perfect Panel'in yayımladığı OpenAPI belgesinden.
 */
final class PanelServices
{
    public const LANGS = 'az,en,tr,ru';
    private const REPORT = 'panel_exact_report';
    /** @var array<string,int>|null sağlayıcı adı → kaynak no (sourceIdFor önbelleği) */
    private ?array $provIdx = null;

    public function __construct(private Db $db, private array $config)
    {
    }

    public function configured(): bool
    {
        return $this->url() !== '' && $this->key() !== '';
    }

    private function url(): string
    {
        return rtrim(trim((string)($this->config['panel_api_url'] ?? '')), '/');
    }

    private function key(): string
    {
        return trim((string)($this->config['panel_api_key'] ?? ''));
    }

    /** GET isteği; PanelAdmin::$fake testlerde ağın yerine geçer. @return array<mixed> */
    private function get(string $path, array $query): array
    {
        return $this->call('GET', $path . '?' . http_build_query($query), null);
    }

    /** @return array<mixed> */
    private function call(string $method, string $pathQuery, ?array $json): array
    {
        [$status, $d, $body] = $this->raw($method, $pathQuery, $json);
        $msg = is_array($d) ? trim((string)($d['error_message'] ?? '')) : '';
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException('Yetki yok (HTTP ' . $status . ')' . ($msg !== '' ? ': ' . $msg : '') . '. Panelde Admin API anahtarının ayarlarından bu işleme izin ver.');
        }
        if ($status === 429) {
            throw new \RuntimeException('Panel istek sınırı (saniyede 5) aşıldı; biraz sonra tekrar dene.');
        }
        if (!is_array($d)) {
            throw new \RuntimeException('Beklenmeyen cevap (HTTP ' . $status . '): ' . mb_substr(trim(strip_tags($body)), 0, 160));
        }
        if ($status !== 200 || (int)($d['error_code'] ?? 0) !== 0) {
            throw new \RuntimeException('Panel hatası' . ($msg !== '' ? ': ' . $msg : ' (HTTP ' . $status . ')'));
        }
        return $d;
    }

    /**
     * Ham istek. PanelAdmin::$fake testlerde ağın yerine geçer: gövde (HTTP 200) ya da [durum, gövde] döndürebilir.
     * @return array{0:int,1:mixed,2:string} [HTTP durumu, çözülmüş JSON, ham gövde]
     */
    private function raw(string $method, string $pathQuery, ?array $json): array
    {
        if (!preg_match('~^https://~i', $this->url())) {
            throw new \InvalidArgumentException('Panel API adresi https:// ile başlamalı (Ayarlar → Yayın ve panel API).');
        }
        $full = $this->url() . $pathQuery;
        $payload = $json === null ? null : (string)json_encode($json, JSON_UNESCAPED_UNICODE);
        if (PanelAdmin::$fake !== null) {
            $res = (PanelAdmin::$fake)($full, $method, $payload);
            [$status, $body] = is_array($res) ? [(int)$res[0], (string)$res[1]] : [200, (string)$res];
        } else {
            $h = ['X-Api-Key: ' . $this->key(), 'Accept: application/json'];
            if ($payload !== null) {
                $h[] = 'Content-Type: application/json';
            }
            $r = Http::request($method, $full, $h, $payload, 30);
            if ($r['error'] !== '') {
                throw new \RuntimeException('Bağlantı hatası: ' . $r['error']);
            }
            $body = $r['body'];
            $status = (int)$r['status'];
        }
        return [$status, json_decode($body, true), $body];
    }

    private static function money($v): ?float
    {
        if (is_array($v)) {
            $v = $v['value'] ?? null;
        }
        return is_numeric($v) ? (float)$v : null;
    }

    private static function intOrNull($v): ?int
    {
        return is_numeric($v) ? (int)$v : null;
    }

    /** Bir sayfa servis (isteğe bağlı süzgeçlerle: ids, category_id, category_name, status, provider…). @return array{list:list<array>,raw:int} */
    public function servicesPage(int $offset, int $limit = 1000, array $filter = []): array
    {
        $d = $this->get('/services', $filter + ['offset' => $offset, 'limit' => $limit, 'include' => 'refill_parameters']);
        $list = $d['data']['list'] ?? ($d['data'] ?? []);
        $out = [];
        foreach (is_array($list) ? $list : [] as $s) {
            if (!is_array($s) || !isset($s['id'])) {
                continue;
            }
            $psid = $s['provider_service_id'] ?? null;
            $out[] = [
                'id' => (int)$s['id'],
                'name' => trim((string)($s['name'] ?? '')),
                'category_id' => self::intOrNull($s['category_id'] ?? null),
                'category_name' => trim((string)($s['category_name'] ?? '')),
                'category_status' => (string)($s['category_status'] ?? ''),
                'provider' => trim((string)($s['provider'] ?? '')),
                'provider_service_id' => $psid === null || $psid === '' ? '' : trim((string)$psid),
                'rate' => self::money($s['rate'] ?? null),
                'provider_rate' => self::money($s['provider_rate'] ?? null),
                'currency' => (string)(is_array($s['rate'] ?? null) ? ($s['rate']['currency_code'] ?? '') : ''),
                'min' => self::intOrNull($s['min'] ?? null),
                'max' => self::intOrNull($s['max'] ?? null),
                'status' => (string)($s['status'] ?? ''),
                'hidden' => !empty($s['is_hidden']),
                'refill' => !empty($s['refill']),
                'cancel' => !empty($s['cancel']),
                'refill_days' => self::intOrNull($s['refill_parameters']['refill_days'] ?? null),
            ];
        }
        return ['list' => $out, 'raw' => is_array($list) ? count($list) : 0];
    }


    /**
     * Bütün servisler (1000'erli sayfalar, saniyede 5 istek sınırına uyarak). Her zaman taze çekilir ve saklanır;
     * $cached=true: aynı süreçte son 60 sn içinde çekilmiş liste varsa o kullanılır (ör. aynı cron turunda otomatik yayından sonra açıklama motoru).
     * @return list<array>
     */
    public function services(int $max = 20000, array $filter = [], bool $cached = false): array
    {
        $mk = 'panel_services|' . $this->url() . '|' . json_encode($filter) . '|' . $max;
        $m = $this->db->memo[$mk] ?? null; // bu veritabanı bağlantısı (süreç) boyunca
        if ($cached && $m && $m['at'] > time() - 60) {
            return $m['list'];
        }
        $all = $this->fetchAll($max, $filter);
        $this->db->memo = [$mk => ['at' => time(), 'list' => $all]]; // yalnız son liste tutulur (bellek)
        return $all;
    }

    /** @return list<array> */
    private function fetchAll(int $max, array $filter): array
    {
        $all = [];
        for ($offset = 0; $offset < $max; $offset += 1000) {
            if ($offset > 0) {
                usleep(250000);
            }
            $p = $this->servicesPage($offset, 1000, $filter);
            array_push($all, ...$p['list']);
            if ($p['raw'] < 1000) {
                break;
            }
        }
        return $all;
    }

    /** ID'lere göre servisler (en çok 1000). @param list<int> $ids @return array<int,array> id => servis */
    public function byIds(array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 1000);
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($this->servicesPage(0, 1000, ['ids' => implode(',', $ids)])['list'] as $s) {
            $out[$s['id']] = $s;
        }
        return $out;
    }

    /**
     * Servisleri aç/kapat (POST /services/change-status). Anlık görüntüdeki durum da güncellenir.
     * @param list<int> $ids
     * @return array{ids:list<int>,skipped:list<int>}
     */
    public function changeStatus(array $ids, string $status): array
    {
        if (!in_array($status, ['enabled', 'disabled'], true)) {
            throw new \InvalidArgumentException('Durum enabled ya da disabled olmalı');
        }
        $done = [];
        $skipped = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_map('intval', $ids)))), 100) as $i => $chunk) {
            if ($i > 0) {
                usleep(250000);
            }
            $d = $this->call('POST', '/services/change-status', ['ids' => implode(',', $chunk), 'status' => $status]);
            $ok = array_map('intval', (array)($d['data']['ids'] ?? []));
            $sk = array_map('intval', (array)($d['data']['skipped_ids'] ?? []));
            if (!$ok && !$sk) {
                $ok = $chunk; // sarmalayıcı farklıysa: hata dönmediyse işlendi say
            }
            array_push($done, ...$ok);
            array_push($skipped, ...$sk);
        }
        if ($done) {
            $in = implode(',', array_fill(0, count($done), '?'));
            $this->db->run("UPDATE panel_services SET status = ? WHERE id IN ($in)", array_merge([$status], $done));
            $this->db->memo = []; // durum değişti: önbellekteki liste eskidi
        }
        $this->db->log('info', 'bot', 'Panelde ' . count($done) . ' servis ' . ($status === 'enabled' ? 'açıldı' : 'kapatıldı') . ($skipped ? ', ' . count($skipped) . ' atlandı' : '') . ': ' . implode(',', array_slice($done, 0, 30)));
        return ['ids' => $done, 'skipped' => $skipped];
    }

    /**
     * Ad ve açıklamalar, dillere göre.
     * @param list<int> $ids
     * @return array<int,array<string,array{name:string,description:string}>> id => lang => …
     */
    public function namesDescriptions(array $ids, string $langs = self::LANGS): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 100) as $i => $chunk) {
            if ($i > 0) {
                usleep(250000);
            }
            $q = ['ids' => implode(',', $chunk), 'limit' => 100];
            if ($langs !== '') {
                $q['lang_codes'] = $langs; // boş: panelin varsayılan dili
            }
            $d = $this->get('/services/names-descriptions', $q);
            foreach ((array)($d['data']['list'] ?? []) as $row) {
                if (!is_array($row) || !isset($row['id'])) {
                    continue;
                }
                foreach ((array)($row['content'] ?? []) as $c) {
                    if (!is_array($c) || empty($c['lang_code'])) {
                        continue;
                    }
                    $out[(int)$row['id']][strtolower((string)$c['lang_code'])] = [
                        'name' => trim((string)($c['name'] ?? '')),
                        'description' => trim(str_replace(["\r\n", "\r"], "\n", (string)($c['description'] ?? ''))),
                    ];
                }
            }
        }
        return $out;
    }

    /**
     * Ad / açıklama yazma (POST /services/edit-names-descriptions). En çok 100 kayıt/istek; paketlere bölünür.
     * Panel tek hatalı kayıtta paketin tamamını reddeder (422, "Nothing is saved"): hatalı kayıtlar ayıklanır, kalanı yeniden gönderilir.
     * Kayıt: ['id' => 9001, 'lang_code' => null|'az', 'name' => ?string, 'description' => ?string] — anahtar yoksa o alan değişmez,
     * null o dildeki çeviriyi siler (varsayılan dilin adı silinemez). Boş metin gönderilmez (panel kabul etmiyor).
     * @param list<array{id:int,lang_code?:?string,name?:?string,description?:?string}> $items
     * @return array{applied:array<int,array{name?:?string,description?:?string,lang_code:string}>,errors:array<int,string>}
     */
    public function editNamesDescriptions(array $items): array
    {
        $applied = [];
        $errors = [];
        $clean = [];
        foreach ($items as $it) {
            $row = ['id' => (int)($it['id'] ?? 0)];
            if ($row['id'] <= 0) {
                continue;
            }
            if (array_key_exists('lang_code', $it) && $it['lang_code'] !== null && $it['lang_code'] !== '') {
                $row['lang_code'] = strtolower((string)$it['lang_code']);
            }
            foreach (['name' => 1000, 'description' => 3000] as $f => $max) {
                if (!array_key_exists($f, $it)) {
                    continue;
                }
                $v = $it[$f] === null ? null : trim(str_replace(["\r\n", "\r"], "\n", (string)$it[$f]));
                if ($v === '') {
                    continue; // boş metin reddedilir; silmek için null gönderilmeli
                }
                if ($v !== null && mb_strlen($v) > $max) {
                    $errors[$row['id']] = ($f === 'name' ? 'Ad' : 'Açıklama') . " $max karakterden uzun";
                    continue 2;
                }
                $row[$f] = $v;
            }
            if (count($row) > 1 + (isset($row['lang_code']) ? 1 : 0)) {
                $clean[] = $row;
            }
        }
        $sent = 0;
        foreach (array_chunk($clean, 100) as $chunk) {
            for ($try = 0; $try < 3 && $chunk; $try++) {
                if ($sent++ > 0) {
                    usleep(250000); // saniyede 5 istek sınırı
                }
                [$status, $d, $body] = $this->raw('POST', '/services/edit-names-descriptions', ['services' => array_values($chunk)]);
                if ($status === 200 && is_array($d) && (int)($d['error_code'] ?? 0) === 0) {
                    foreach ((array)($d['data']['services'] ?? []) as $a) {
                        if (is_array($a) && isset($a['id'])) {
                            $applied[(int)$a['id']] = array_intersect_key($a, ['name' => 1, 'description' => 1]) + ['lang_code' => (string)($a['lang_code'] ?? '')];
                        }
                    }
                    if (!($d['data']['services'] ?? null)) { // cevap biçimi farklıysa: hata yoksa gönderilenler uygulandı say
                        foreach ($chunk as $c) {
                            $applied[$c['id']] = array_intersect_key($c, ['name' => 1, 'description' => 1]) + ['lang_code' => (string)($c['lang_code'] ?? '')];
                        }
                    }
                    continue 2;
                }
                $msg = is_array($d) ? trim((string)($d['error_message'] ?? '')) : '';
                if ($status === 401 || $status === 403) {
                    throw new \RuntimeException('Yetki yok: panelde Admin API anahtarına "Edit names and descriptions" iznini ver' . ($msg !== '' ? " ($msg)" : '') . '.');
                }
                if ($status === 429) {
                    sleep(1);
                    continue;
                }
                $bad = [];
                foreach (is_array($d) ? (array)($d['data']['services'] ?? []) : [] as $e) { // 422: hatalı kayıtlar sırayla
                    if (is_array($e) && isset($e['index'])) {
                        $bad[(int)$e['index']] = trim((string)($e['error_message'] ?? 'geçersiz'));
                    }
                }
                if (!$bad) { // istek düzeyinde hata: bu paketteki hepsi hatalı
                    foreach ($chunk as $c) {
                        $errors[$c['id']] = $msg !== '' ? $msg : 'Panel hatası (HTTP ' . $status . ')' . ($body !== '' && !is_array($d) ? ': ' . mb_substr(strip_tags($body), 0, 80) : '');
                    }
                    continue 2;
                }
                foreach ($bad as $i => $m) {
                    if (isset($chunk[$i])) {
                        $errors[$chunk[$i]['id']] = $m;
                        unset($chunk[$i]);
                    }
                }
                $chunk = array_values($chunk); // kalanlar yeniden gönderilir
            }
        }
        $this->db->log($errors ? 'warn' : 'info', 'bot', 'Panelde ' . count($applied) . ' servisin adı/açıklaması yazıldı' . ($errors ? ', ' . count($errors) . ' hata: ' . implode('; ', array_slice(array_map(static fn($k, $v) => "#$k $v", array_keys($errors), $errors), 0, 5)) : ''));
        return ['applied' => $applied, 'errors' => $errors];
    }

    /**
     * Panelde açık diller (LANGS içinden). Kapalı bir dil istenirse panel isteğin tamamını reddeder
     * ("Language is not active in the panel"), bu yüzden her dil tek tek denenir.
     * @return list<string>
     */
    public function activeLangs(int $sampleId): array
    {
        $ok = [];
        foreach (explode(',', self::LANGS) as $i => $l) {
            if ($i > 0) {
                usleep(250000);
            }
            try {
                $this->get('/services/names-descriptions', ['ids' => (string)$sampleId, 'lang_codes' => $l, 'limit' => 1]);
                $ok[] = $l;
            } catch (\RuntimeException $e) {
                if (!preg_match('/language|not active|lang/i', $e->getMessage())) {
                    throw $e; // dil dışı hata (izin, bağlantı): gizleme
                }
            }
        }
        return $ok;
    }

    /** Sağlayıcı adı/takma adı ya da alan adı → tgwatch'taki sağlayıcı kaynağı. @return array<string,int> */
    private function providerIndex(): array
    {
        $idx = [];
        $norm = static fn(string $s): string => preg_replace('/[^a-z0-9]+/', '', strtolower($s)) ?? '';
        foreach ($this->db->all("SELECT id, name, api_url FROM sources WHERE kind = 'provider'") as $s) {
            $host = strtolower((string)parse_url((string)$s['api_url'], PHP_URL_HOST));
            $host = preg_replace('/^www\./', '', $host) ?? $host;
            foreach (array_filter([$norm($host), $norm((string)preg_replace('/\.[a-z]{2,}$/', '', $host)), $norm((string)$s['name'])]) as $k) {
                $idx[$k] ??= (int)$s['id'];
            }
        }
        return $idx;
    }

    /** Panelin verdiği sağlayıcı adı/alan adı → tgwatch'taki sağlayıcı kaynak no (yoksa null). */
    public function sourceIdFor(string $provider): ?int
    {
        $this->provIdx ??= $this->providerIndex();
        return $this->sourceFor($provider, $this->provIdx);
    }

    private function sourceFor(string $provider, array $idx): ?int
    {
        if ($provider === '') {
            return null;
        }
        $p = strtolower(trim($provider));
        $p = (string)(parse_url(str_contains($p, '://') ? $p : 'https://' . $p, PHP_URL_HOST) ?: $p);
        $p = preg_replace('/^www\./', '', $p) ?? $p;
        $n = preg_replace('/[^a-z0-9]+/', '', $p) ?? '';
        $bare = preg_replace('/[^a-z0-9]+/', '', (string)preg_replace('/\.[a-z]{2,}$/', '', $p)) ?? '';
        return $idx[$n] ?? $idx[$bare] ?? null;
    }

    /**
     * Panelden kesin eşleştir ve öğren. $withDesc: ad/açıklama işlemini de kullan (açıklama ve diğer dillerden öğrenme).
     * @return array<string,mixed> rapor
     */
    public function run(bool $withDesc = true): array
    {
        @set_time_limit(180);
        if (!$this->configured()) {
            throw new \InvalidArgumentException('Önce Ayarlar → Yayın ve panel API\'de panel API adresi ve anahtarını gir.');
        }
        $t0 = microtime(true);
        $list = $this->services();
        $idx = $this->providerIndex();
        $mem = new Memory($this->db);
        $rep = ['at' => time(), 'services' => count($list), 'with_provider' => 0, 'exact' => 0, 'names' => 0, 'same' => 0, 'categories' => 0,
            'desc' => 0, 'desc_lang' => 0, 'names_lang' => 0, 'langs' => [], 'unknown_providers' => [], 'not_synced' => 0, 'provider_hidden' => false, 'desc_error' => ''];
        $rows = [];
        $catVotes = [];
        $remoteDesc = [];
        $hasDesc = in_array('description', array_column($this->db->all('PRAGMA table_info(remote_services)'), 'name'), true);
        foreach ($list as $s) {
            $src = null;
            $remote = null;
            if ($s['provider'] !== '' || $s['provider_service_id'] !== '') {
                $rep['with_provider']++;
            }
            if ($s['provider'] !== '' && $s['provider_service_id'] !== '') {
                $src = $this->sourceFor($s['provider'], $idx);
                if ($src === null) {
                    $rep['unknown_providers'][$s['provider']] = ($rep['unknown_providers'][$s['provider']] ?? 0) + 1;
                } else {
                    $remote = $this->db->one('SELECT * FROM remote_services WHERE source_id = ? AND service_id = ?', [$src, (int)$s['provider_service_id']]);
                    if (!$remote) {
                        $rep['not_synced']++;
                    }
                }
            }
            $rows[] = [$s, $src, $remote ? (int)$remote['service_id'] : null];
            if (!$remote) {
                continue;
            }
            $rep['exact']++;
            if ($s['name'] !== '' && !Learner::same((string)$remote['name'], $s['name'])) {
                $mem->learn('service', (string)$remote['name'], $s['name'], 'panel', ['provider_source' => $src, 'provider_service' => (int)$remote['service_id'], 'own_service' => $s['id']]);
                $rep['names']++;
            } else {
                $rep['same']++;
            }
            if ((string)$remote['category'] !== '' && $s['category_name'] !== '' && !Learner::same((string)$remote['category'], $s['category_name'])) {
                $catVotes[(string)$remote['category']][$s['category_name']] = ($catVotes[(string)$remote['category']][$s['category_name']] ?? 0) + 1;
            }
            if ($hasDesc && trim((string)($remote['description'] ?? '')) !== '') {
                $remoteDesc[$s['id']] = (string)$remote['description'];
            }
        }
        $rep['provider_hidden'] = $list !== [] && $rep['with_provider'] === 0;
        foreach ($catVotes as $pc => $votes) {
            arsort($votes);
            $mem->learn('category', $pc, (string)array_key_first($votes), 'panel');
            $rep['categories']++;
        }
        $this->saveSnapshot($rows);
        if ($withDesc && $list) {
            try {
                $this->learnDescriptions(array_column($list, 'id'), $remoteDesc, $rep);
            } catch (\Throwable $e) {
                $rep['desc_error'] = $e->getMessage();
            }
        }
        if ($rep['names'] || $rep['names_lang']) {
            $mem->rebuildSegments();
        }
        $rep['unknown_providers'] = array_slice($rep['unknown_providers'], 0, 20, true);
        $rep['ms'] = (int)((microtime(true) - $t0) * 1000);
        $this->db->setJson(self::REPORT, $rep);
        $this->db->log('info', 'bank', "Panelden kesin eşleşme: {$rep['exact']} / {$rep['services']} servis, {$rep['names']} ad, {$rep['categories']} kategori, " . ($rep['desc'] + $rep['desc_lang']) . ' açıklama öğrenildi');
        return $rep;
    }

    /** Açıklamalar: sağlayıcının açıklaması → Azerice açıklaman; panelindeki başka dil (en/tr/ru) → Azerice. */
    private function learnDescriptions(array $ids, array $remoteDesc, array &$rep): void
    {
        $active = $ids ? $this->activeLangs((int)$ids[0]) : [];
        $rep['active_langs'] = $active;
        // Hiçbiri açık görünmüyorsa panelin varsayılan dili istenir (cevaptaki dil kodu neyse o).
        $nd = $this->namesDescriptions($ids, implode(',', $active));
        $desc = new DescTranslator($this->db, $this->config);
        $mem = new Memory($this->db);
        $langs = [];
        foreach ($nd as $id => $byLang) {
            foreach ($byLang as $lang => $c) {
                if ($c['name'] !== '' || $c['description'] !== '') {
                    $langs[$lang] = ($langs[$lang] ?? 0) + 1;
                }
            }
            $az = $byLang['az'] ?? null;
            if (!$az) {
                continue;
            }
            if ($az['description'] !== '' && isset($remoteDesc[$id]) && $desc->learn($remoteDesc[$id], $az['description'], 'panel')) {
                $rep['desc']++;
            }
            foreach (['en', 'tr', 'ru'] as $l) {
                $o = $byLang[$l] ?? null;
                if (!$o) {
                    continue;
                }
                if ($o['description'] !== '' && $az['description'] !== '' && $desc->learn($o['description'], $az['description'], 'panel')) {
                    $rep['desc_lang']++;
                }
                if ($o['name'] !== '' && $az['name'] !== '' && !Learner::same($o['name'], $az['name'])) {
                    $mem->learn('service', $o['name'], $az['name'], 'panel', ['own_service' => (int)$id]);
                    $rep['names_lang']++;
                }
            }
        }
        arsort($langs);
        $rep['langs'] = $langs;
    }

    /** Son servis listesi (kâr, kapatma, kanal paylaşımı gibi sonraki işler için). */
    private function saveSnapshot(array $rows): void
    {
        $this->db->tx(function () use ($rows): void {
            $this->db->run('DELETE FROM panel_services');
            $st = $this->db->pdo->prepare('INSERT OR REPLACE INTO panel_services(id, name, category_id, category_name, category_status, provider, provider_service_id, source_id, remote_service, rate, provider_rate, currency, min, max, status, hidden, at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $now = time();
            foreach ($rows as [$s, $src, $remote]) {
                $st->execute([$s['id'], $s['name'], $s['category_id'], $s['category_name'], $s['category_status'], $s['provider'], $s['provider_service_id'], $src, $remote,
                    $s['rate'], $s['provider_rate'], $s['currency'], $s['min'], $s['max'], $s['status'], $s['hidden'] ? 1 : 0, $now]);
            }
        });
    }

    /** @return list<int> kesin eşleşmesi olan kendi servis ID'leri (eşleştirme bunları tahmin etmez) */
    public static function exactOwn(Db $db): array
    {
        return array_map('intval', array_column($db->all("SELECT DISTINCT own_service FROM tm WHERE origin = 'panel' AND kind = 'service' AND own_service IS NOT NULL AND provider_source IS NOT NULL"), 'own_service'));
    }

    public function report(): ?array
    {
        $r = $this->db->getJson(self::REPORT);
        return is_array($r) ? $r : null;
    }

    /**
     * Bağlantı testi: üç işlemden ikisini (okuma) dener, hangi alanların geldiğini söyler.
     * @return list<array{0:string,1:string,2:string}> [ad, ok|warn|bad, açıklama]
     */
    public function test(): array
    {
        $r = [];
        try {
            $p = $this->servicesPage(0, 5);
            $s = $p['list'][0] ?? null;
            $r[] = ['Get service list', 'ok', $p['raw'] ? 'çalışıyor (' . $p['raw'] . ' örnek servis)' : 'çalışıyor ama panelde servis yok'];
            if ($s) {
                $hidden = $s['provider'] === '' && $s['provider_service_id'] === '';
                $r[] = ['Sağlayıcı bilgisi', $hidden ? 'bad' : 'ok', $hidden
                    ? 'gelmiyor: anahtar ayarlarında sağlayıcı bilgisi gizlenmiş ya da "View provider service data" izni yok. Kesin eşleşme bunsuz yapılamaz.'
                    : 'geliyor (örnek: ' . $s['provider'] . ' · ' . $s['provider_service_id'] . ')'];
                $r[] = ['Sağlayıcı fiyatı', $s['provider_rate'] === null ? 'warn' : 'ok', $s['provider_rate'] === null ? 'gelmiyor (kâr hesabı için gerekli)' : 'geliyor'];
                if ($s['provider'] !== '') {
                    $src = $this->sourceFor($s['provider'], $this->providerIndex());
                    $r[] = ['Sağlayıcı tgwatch\'ta', $src ? 'ok' : 'warn', $src ? 'bulundu' : '"' . $s['provider'] . '" Ayarlar → Kaynaklar\'da yok ya da adı/alan adı farklı'];
                }
                try {
                    $active = $this->activeLangs($s['id']);
                    $r[] = ['Paneldeki açık diller', $active ? 'ok' : 'warn', $active ? implode(', ', $active) : 'az/en/tr/ru\'dan hiçbiri açık değil; varsayılan dil kullanılır'];
                    $nd = $this->namesDescriptions([$s['id']], implode(',', $active));
                    $langs = array_keys(array_filter($nd[$s['id']] ?? [], static fn($c) => $c['name'] !== '' || $c['description'] !== ''));
                    $r[] = ['Get service names and descriptions', 'ok', 'çalışıyor' . ($langs ? ' (diller: ' . implode(', ', $langs) . ')' : ' (içerik boş)')];
                    if ($langs && !in_array('az', $langs, true)) {
                        $r[] = ['Azerice içerik', 'warn', 'bu serviste "az" dilinde ad/açıklama yok; açıklamalardan öğrenme Azerice sürüm ister'];
                    }
                } catch (\Throwable $e) {
                    $r[] = ['Get service names and descriptions', 'bad', $e->getMessage()];
                }
            }
        } catch (\Throwable $e) {
            $r[] = ['Get service list', 'bad', $e->getMessage()];
        }
        return $r;
    }
}
