<?php
// IGFP-BUILD:16
define('IGFP_ADMIN', true);
/**
 * =============================================================
 *  POPUP ADMIN PANELİ  —  ŞEMA v3
 *  Adres: https://uplow.us/popup/admin/
 * =============================================================
 */

require __DIR__ . '/auth.php';
require __DIR__ . '/stats-lib.php';
require __DIR__ . '/view-pstats.php';

$paths = popup_paths();
$cleanUrl = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/popup/admin/index.php'))), '/') . '/';
$msg = ''; $msgType = 'ok';

/* ---------------- ÇIKIŞ ---------------- */
if (isset($_GET['logout'])) { adm_logout(); header('Location: ' . $cleanUrl); exit; }

/* ---------------- İLK KURULUM ---------------- */
$hash = adm_hash();
if ($hash === '') {
    $new = '';
    if (($_POST['action'] ?? '') === 'makehash' && ($_POST['pass'] ?? '') !== '') {
        if (strlen($_POST['pass']) < 8) { $msg = 'Şifre en az 8 karakter olmalı.'; $msgType = 'err'; }
        else { $new = password_hash($_POST['pass'], PASSWORD_DEFAULT); }
    }
    $secret = popup_secret_file();
    include __DIR__ . '/view-setup.php';
    exit;
}

/* ---------------- GİRİŞ ---------------- */
if (!adm_logged_in()) {
    $wait = adm_blocked_for();
    if (($_POST['action'] ?? '') === 'login') {
        if ($wait > 0) {
            $msg = 'Çok fazla hatalı deneme. ' . ceil($wait / 60) . ' dakika sonra tekrar deneyin.';
            $msgType = 'err';
        } elseif (adm_login((string) ($_POST['pass'] ?? ''))) {
            header('Location: ' . $cleanUrl, true, 303); exit;
        } else {
            $wait = adm_blocked_for();
            $msg = 'Şifre yanlış.'; $msgType = 'err';
        }
    }
    include __DIR__ . '/view-login.php';
    exit;
}

/* ---------------- POST YARDIMCILARI ---------------- */
function pv($k, $d = '') { return $_POST[$k] ?? $d; }
function pbool($k) { return isset($_POST[$k]) && $_POST[$k] !== '0'; }
function pint($k, $d = 0) { return (int) ($_POST[$k] ?? $d); }
function pfloat($k, $d = 0) { return (float) str_replace(',', '.', (string) ($_POST[$k] ?? $d)); }
function plines($k) {
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) ($_POST[$k] ?? '')) as $l) {
        $l = trim($l); if ($l !== '') $out[] = $l;
    }
    return $out;
}
/** Zamanlama şu an (işletme saatine göre) açık mı? popup-template.js'teki scheduleActive ile aynı mantık. */
function sched_live_now(array $sc, int $tzOffMin): bool {
    $t = time() + $tzOffMin * 60;
    $ymd = gmdate('Y-m-d', $t);
    if (!empty($sc['dateFrom']) && $ymd < $sc['dateFrom']) return false;
    if (!empty($sc['dateTo'])   && $ymd > $sc['dateTo'])   return false;
    $days = (array) ($sc['days'] ?? []);
    if ($days && !in_array((int) gmdate('w', $t), array_map('intval', $days), true)) return false;
    $f = (string) ($sc['hours']['from'] ?? ''); $to = (string) ($sc['hours']['to'] ?? '');
    if ($f !== '' && $to !== '' && preg_match('/^(\d{1,2}):(\d{2})$/', $f, $a) && preg_match('/^(\d{1,2}):(\d{2})$/', $to, $b)) {
        $fm = $a[1] * 60 + $a[2]; $tm = $b[1] * 60 + $b[2];
        $cur = (int) gmdate('G', $t) * 60 + (int) gmdate('i', $t);
        if ($fm <= $tm) { if ($cur < $fm || $cur > $tm) return false; }
        else            { if ($cur < $fm && $cur > $tm) return false; }
    }
    return true;
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/** Zamanlama (alan öneki: sc_ / auto_) */
function pschedule(string $pre = 'sc'): array {
    $days = [];
    foreach ((array) ($_POST[$pre . '_days'] ?? []) as $d) {
        $d = (int) $d; if ($d >= 0 && $d <= 6) $days[] = $d;
    }
    return [
        'hours'    => ['from' => trim((string) pv($pre . '_hfrom')), 'to' => trim((string) pv($pre . '_hto'))],
        'days'     => $days,
        'dateFrom' => trim((string) pv($pre . '_dfrom')),
        'dateTo'   => trim((string) pv($pre . '_dto')),
    ];
}
/** Tetikleyici */
function ptrigger(string $pre = 'sc'): array {
    $type = (string) pv($pre . '_trigtype');
    return [
        'type'          => in_array($type, ['load','exit','scroll'], true) ? $type : 'load',
        'scrollPercent' => max(1, min(100, pint($pre . '_scrollpct', 50))),
    ];
}
/** Cihaz + kaynak hedefleme */
function ptargeting(string $pre = 'sc'): array {
    $dev = [];
    foreach ((array) ($_POST[$pre . '_dev'] ?? []) as $d) {
        if (($d === 'mobile' || $d === 'desktop') && !in_array($d, $dev, true)) $dev[] = $d;
    }
    return ['devices' => $dev, 'sources' => plines($pre . '_sources')];
}
/** Müşteri segmenti — boşsa null döner */
function psegment() {
    return popup_norm_segment([
        'login'      => (string) pv('seg_login'),
        'balanceMin' => trim((string) pv('seg_balmin')),
        'balanceMax' => trim((string) pv('seg_balmax')),
        'ordersMin'  => trim((string) pv('seg_ordmin')),
        'ordersMax'  => trim((string) pv('seg_ordmax')),
        'visitor'    => (string) pv('seg_visitor'),
        'visitMin'   => pint('seg_visitmin', 0),
        'countries'  => preg_split('/[\s,]+/', (string) pv('seg_countries'), -1, PREG_SPLIT_NO_EMPTY) ?: [],
    ]);
}
/** Kural / sayfa istisnaları */
function poverrides(): array {
    return [
        'rules' => pbool('rules_on') ? [
            'perDay'            => max(0, pint('r_perDay', 0)),
            'perSession'        => max(0, pint('r_perSession', 0)),
            'minGapMinutes'     => max(0, pint('r_minGapMinutes', 0)),
            'maxTotal'          => max(0, pint('r_maxTotal', 0)),
            'clickCooldownDays' => max(0, pint('r_clickCooldownDays', 0)),
        ] : null,
        'pages' => pbool('pages_on') ? [
            'mode'     => pv('pp_mode') === 'include' ? 'include' : 'exclude',
            'patterns' => plines('pp_patterns'),
        ] : null,
    ];
}
/** Bir popup'ın ortak (tema/zamanlama/tetik/hedef/segment/istisna) alanlarını POST'tan topla */
function pcommon(int $defPriority): array {
    $ov = poverrides();
    return [
        'name'      => trim((string) pv('name')),
        'enabled'   => pbool('enabled'),
        'priority'  => max(0, min(999, pint('priority', $defPriority))),
        'winter'    => in_array(pv('lab_winter'), ['on', 'off'], true) ? pv('lab_winter') : '',
        'labels'    => popup_labels_from_input($_POST),
        'theme'     => in_array(pv('theme'), ['','instagram','tiktok','whatsapp','telegram','youtube','default'], true) ? pv('theme') : '',
        'schedule'  => pschedule(),
        'trigger'   => ptrigger(),
        'targeting' => ptargeting(),
        'segment'   => psegment(),
        'rules'     => $ov['rules'],
        'pages'     => $ov['pages'],
    ];
}

/* ---------------- ÖZETLER (liste satırları için) ---------------- */
function sched_summary(array $s): string {
    $out = [];
    $h = $s['hours'] ?? [];
    if (!empty($h['from']) && !empty($h['to'])) $out[] = $h['from'] . '–' . $h['to'];
    $dn = ['Paz','Pzt','Sal','Çar','Per','Cum','Cmt'];
    if (!empty($s['days'])) { $out[] = implode(',', array_map(function ($n) use ($dn) { return $dn[$n] ?? '?'; }, $s['days'])); }
    if (!empty($s['dateFrom']) || !empty($s['dateTo'])) $out[] = ($s['dateFrom'] ?: '…') . ' → ' . ($s['dateTo'] ?: '…');
    return $out ? implode(' · ', $out) : 'her zaman';
}
function trig_summary(array $t): string {
    $type = $t['type'] ?? 'load';
    if ($type === 'exit')   return 'çıkışta';
    if ($type === 'scroll') return 'kaydırma %' . (int) ($t['scrollPercent'] ?? 50);
    return 'açılışta';
}
function seg_summary($s): string {
    if (!is_array($s)) return '';
    $o = [];
    if (($s['login'] ?? '') === 'in')  $o[] = 'girişli';
    if (($s['login'] ?? '') === 'out') $o[] = 'girişsiz';
    if (($s['balanceMin'] ?? '') !== '' || ($s['balanceMax'] ?? '') !== '') {
        $o[] = 'bakiye ' . (($s['balanceMin'] ?? '') !== '' ? $s['balanceMin'] : '0') . '–' . (($s['balanceMax'] ?? '') !== '' ? $s['balanceMax'] : '∞');
    }
    if (($s['ordersMin'] ?? '') !== '' || ($s['ordersMax'] ?? '') !== '') {
        $o[] = 'sipariş ' . (($s['ordersMin'] ?? '') !== '' ? $s['ordersMin'] : '0') . '–' . (($s['ordersMax'] ?? '') !== '' ? $s['ordersMax'] : '∞');
    }
    if (($s['visitor'] ?? '') === 'new')       $o[] = 'yeni ziyaretçi';
    if (($s['visitor'] ?? '') === 'returning') $o[] = 'geri dönen';
    if (!empty($s['visitMin'])) $o[] = $s['visitMin'] . '+ ziyaret';
    if (!empty($s['countries'])) $o[] = implode('/', $s['countries']);
    return $o ? implode(' · ', $o) : '';
}

/** Popup verisini modal formunun alan adlarına düz haritaya çevir */
function form_data(array $p, bool $isAuto): array {
    $sc  = $p['schedule']  ?? [];
    $tr  = $p['trigger']   ?? [];
    $tg  = $p['targeting'] ?? [];
    $sg  = is_array($p['segment'] ?? null) ? $p['segment'] : [];
    $ru  = is_array($p['rules'] ?? null) ? $p['rules'] : null;
    $pgs = is_array($p['pages'] ?? null) ? $p['pages'] : null;

    $d = [
        'pid'            => (string) ($p['id'] ?? ''),
        'name'           => (string) ($p['name'] ?? ''),
        'enabled'        => !empty($p['enabled']) ? 1 : 0,
        'priority'       => (int) ($p['priority'] ?? ($isAuto ? 10 : 20)),
        'theme'          => (string) ($p['theme'] ?? ''),
        'lab_winter'     => in_array((string) ($p['winter'] ?? ''), ['on', 'off'], true) ? (string) $p['winter'] : '',
        'lab_tag_mode'   => (string) ($p['labels']['tag']['mode'] ?? 'inherit'),
        'lab_tag_text'   => (string) ($p['labels']['tag']['text'] ?? ''),
        'lab_tag_color'  => (string) ($p['labels']['tag']['color'] ?? ''),
        'lab_tag_ids'    => implode("\n", array_map(function ($id, $tx) { return $id . ' | ' . $tx; }, array_keys((array) ($p['labels']['tag']['ids'] ?? [])), (array) ($p['labels']['tag']['ids'] ?? []))),
        'lab_rib_text'   => (string) ($p['labels']['ribbon']['text'] ?? ''),
        'lab_rib_color'  => (string) ($p['labels']['ribbon']['color'] ?? ''),
        'lab_chip_mode'  => (string) ($p['labels']['chip']['mode'] ?? 'inherit'),
        'lab_chip_text'  => (string) ($p['labels']['chip']['text'] ?? ''),
        'lab_cta_mode'   => (string) ($p['labels']['cta']['mode'] ?? 'inherit'),
        'lab_cta_text'   => (string) ($p['labels']['cta']['text'] ?? ''),
        'lab_effect'     => (string) ($p['labels']['effect'] ?? ''),
        'sc_hfrom'       => (string) ($sc['hours']['from'] ?? ''),
        'sc_hto'         => (string) ($sc['hours']['to'] ?? ''),
        'sc_days'        => array_map('strval', (array) ($sc['days'] ?? [])),
        'sc_dfrom'       => (string) ($sc['dateFrom'] ?? ''),
        'sc_dto'         => (string) ($sc['dateTo'] ?? ''),
        'sc_trigtype'    => (string) ($tr['type'] ?? 'load'),
        'sc_scrollpct'   => (int) ($tr['scrollPercent'] ?? 50),
        'sc_dev'         => array_map('strval', (array) ($tg['devices'] ?? [])),
        'sc_sources'     => implode("\n", (array) ($tg['sources'] ?? [])),
        'seg_login'      => (string) ($sg['login'] ?? ''),
        'seg_balmin'     => (string) ($sg['balanceMin'] ?? ''),
        'seg_balmax'     => (string) ($sg['balanceMax'] ?? ''),
        'seg_ordmin'     => (string) ($sg['ordersMin'] ?? ''),
        'seg_ordmax'     => (string) ($sg['ordersMax'] ?? ''),
        'seg_visitor'    => (string) ($sg['visitor'] ?? ''),
        'seg_visitmin'   => (int) ($sg['visitMin'] ?? 0),
        'seg_countries'  => implode(', ', (array) ($sg['countries'] ?? [])),
        'rules_on'          => $ru ? 1 : 0,
        'r_perDay'          => (int) ($ru['perDay'] ?? 0),
        'r_perSession'      => (int) ($ru['perSession'] ?? 0),
        'r_minGapMinutes'   => (int) ($ru['minGapMinutes'] ?? 0),
        'r_maxTotal'        => (int) ($ru['maxTotal'] ?? 0),
        'r_clickCooldownDays' => (int) ($ru['clickCooldownDays'] ?? 0),
        'pages_on'       => $pgs ? 1 : 0,
        'pp_mode'        => (string) ($pgs['mode'] ?? 'exclude'),
        'pp_patterns'    => implode("\n", (array) ($pgs['patterns'] ?? [])),
    ];

    if ($isAuto) {
        $d += [
            'count'             => (int) ($p['count'] ?? 3),
            'sort'              => (string) ($p['sort'] ?? 'cheapest'),
            'skip_zero'         => !empty($p['skip_zero']) ? 1 : 0,
            'category_mode'     => (string) ($p['category_mode'] ?? 'first'),
            'category_manual'   => (string) ($p['category_manual'] ?? ''),
            'skip_categories'   => implode("\n", (array) ($p['skip_categories'] ?? [])),
            'currency'          => (string) ($p['currency'] ?? '₼'),
            'currency_before'   => !empty($p['currency_before']) ? 1 : 0,
            'decimals'          => (string) ($p['decimals'] ?? 'auto'),
            'price_multiplier'  => (string) ($p['price_multiplier'] ?? 1),
            'order_url'         => (string) ($p['order_url'] ?? ''),
            'subtitle'          => (string) ($p['subtitle'] ?? ''),
            'badge_template'    => (string) ($p['badge_template'] ?? '{category}'),
            'strip_emoji'       => !empty($p['strip_emoji']) ? 1 : 0,
        ];
    } else {
        $d += [
            'badge'        => (string) ($p['badge'] ?? ''),
            'skin'         => (string) ($p['skin'] ?? ''),
            'layout'       => (string) ($p['layout'] ?? ''),
            'prizes'       => (string) ($p['prizes'] ?? ''),
            'steps'        => (string) ($p['steps'] ?? ''),
            'st_on'        => is_array($p['style'] ?? null) ? 1 : 0,
            'st_bg'        => (string) ($p['style']['bg'] ?? ''),
            'st_fg'        => (string) ($p['style']['fg'] ?? ''),
            'st_btn'       => (string) ($p['style']['btn'] ?? ''),
            'st_btnf'      => (string) ($p['style']['btnf'] ?? ''),
            'st_bb'        => (string) ($p['style']['bb'] ?? ''),
            'st_bf'        => (string) ($p['style']['bf'] ?? ''),
            'st_r'         => (string) ((int) ($p['style']['r'] ?? 0) ?: ''),
            'st_bc'        => (string) ($p['style']['bc'] ?? ''),
            'st_w'         => (string) ($p['style']['w'] ?? ''),
            'st_pad'       => (string) ($p['style']['pad'] ?? ''),
            'st_tsz'       => (string) ($p['style']['tsz'] ?? ''),
            'st_ssz'       => (string) ($p['style']['ssz'] ?? ''),
            'st_bsz'       => (string) ($p['style']['bsz'] ?? ''),
            'st_br'        => (string) ($p['style']['br'] ?? ''),
            'st_bw'        => (string) ($p['style']['bw'] ?? ''),
            'st_ov'        => (string) ($p['style']['ov'] ?? ''),
            'st_sh'        => (string) ($p['style']['sh'] ?? ''),
            'st_al'        => (string) ($p['style']['al'] ?? ''),
            'st_anim'      => (string) ($p['style']['anim'] ?? ''),
            'st_css'       => (string) ($p['style']['css'] ?? ''),
            'icon'         => (string) ($p['icon'] ?? ''),
            'items'        => (string) ($p['items'] ?? ''),
            'title'        => (string) ($p['title'] ?? ''),
            'subtitle'     => (string) ($p['subtitle'] ?? ''),
            'image'        => (string) ($p['image'] ?? ''),
            'btn_text'     => (string) ($p['btn_text'] ?? ''),
            'btn_url'      => (string) ($p['btn_url'] ?? ''),
            'countdown'    => (string) ($p['countdown'] ?? ''),
            'coupon'       => (string) ($p['coupon'] ?? ''),
            'coupon_label' => (string) ($p['coupon_label'] ?? ''),
            'limit_on'     => !empty($p['limit_on']) ? 1 : 0,
            'coupon_total' => (int) ($p['coupon_total'] ?? 0),
            'coupon_once'  => (!isset($p['coupon_once']) || !empty($p['coupon_once'])) ? 1 : 0,
        ];
    }
    return $d;
}

$cfg = popup_config();
$tab = '';   // işlem sonrası açılacak sekme (boşsa tarayıcının hatırladığı sekme kalır)

/* ---------------- ADRES TEMİZLİĞİ: ?tab=&range=&popup= → oturuma al, sade adrese yönlendir ---------------- */
adm_start();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (isset($_GET['tab']) || isset($_GET['range']) || isset($_GET['popup']))) {
    $v = (array) ($_SESSION['igfp_view'] ?? []);
    if (isset($_GET['range'])) $v['range'] = preg_replace('/[^0-9a-z]/', '', (string) $_GET['range']);
    if (isset($_GET['popup']) || isset($_GET['tab'])) $v['popup'] = preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($_GET['popup'] ?? ''));
    $_SESSION['igfp_view'] = $v;
    if (isset($_GET['tab'])) $_SESSION['igfp_tabforce'] = preg_replace('/[^a-z]/', '', (string) $_GET['tab']);
    header('Location: ' . $cleanUrl, true, 303);
    exit;
}

/* ---------------- İŞLEMLER ---------------- */
$action = (string) ($_POST['action'] ?? '');
if ($action !== '' && !adm_csrf_ok()) {
    $msg = 'Oturum doğrulaması başarısız, sayfayı yenileyin.'; $msgType = 'err'; $action = '';
}

$runCats = [];
$newHash = '';

/* --- şifre hash --- */
if ($action === 'newpass') {
    $tab = 'sifre';
    $pw = (string) pv('pass');
    if (strlen($pw) < 8) { $msg = 'Şifre en az 8 karakter olmalı.'; $msgType = 'err'; }
    else { $newHash = password_hash($pw, PASSWORD_DEFAULT); $msg = 'Hash üretildi — aşağıdaki satırı popup-config.php içine yapıştırın.'; }
}

/* --- elle güncelle --- */
if ($action === 'run') {
    if (function_exists('opcache_reset')) { @opcache_reset(); }   // eski PHP kodu önbellekte kalmasın
    $res = popup_run();   // "Şimdi güncelle": her zaman API'den taze çek
    $runCats = $res['categories'] ?? [];
    $msg = ($res['ok'] ? 'Güncellendi — ' : 'Hata: ') . $res['msg'];
    $msgType = $res['ok'] ? 'ok' : 'err';
    popup_audit('run', $res['msg']);
    $cfg = popup_config();
}

/* --- #7 acil durdurma --- */
if ($action === 'kill_on' || $action === 'kill_off') {
    popup_kill_set($action === 'kill_on', (string) pv('note'));
    $msg = $action === 'kill_on'
        ? 'ACİL DURDURULDU — tüm popuplar sitede anında durdu.'
        : 'Popuplar yeniden yayında.';
    $msgType = $action === 'kill_on' ? 'err' : 'ok';
}

/* --- #8 yedekten geri al --- */
if ($action === 'restore') {
    $tab = 'bakim';
    $ts = (int) pv('ts');
    if (popup_backup_restore($ts)) {
        $res = popup_run(600);
        $msg = 'Yedek geri yüklendi (' . date('d.m.Y H:i', $ts) . '). ' . ($res['ok'] ? 'embed.js yenilendi.' : $res['msg']);
        $msgType = $res['ok'] ? 'ok' : 'err';
    } else {
        $msg = 'Yedek bulunamadı.'; $msgType = 'err';
    }
    $cfg = popup_config();
}

/* --- GLOBAL AYARLAR --- */
if ($action === 'save') {
    $s = [
        'enabled' => pbool('enabled_global'),
        'client' => [
            'delay'        => max(0, min(60000, pint('delay', 1200))),
            'footer'       => (string) pv('footer'),
            'openInNewTab' => pbool('openInNewTab'),
            'maxAgeHours'  => max(0, pint('maxAgeHours', 0)),
            'tzOffset'     => max(-720, min(840, pint('tzOffset', 240))),
            'maxPerLoad'   => max(1, min(6, pint('maxPerLoad', 2))),
            'queueGapMs'   => max(0, min(60000, pint('queueGapMs', 700))),
            'forceTheme'   => in_array(pv('forceTheme'), ['','instagram','tiktok','whatsapp','telegram','youtube','default'], true) ? pv('forceTheme') : '',
            'rules' => [
                'perDay'            => max(0, pint('perDay', 3)),
                'perSession'        => max(0, pint('perSession', 1)),
                'minGapMinutes'     => max(0, pint('minGapMinutes', 60)),
                'maxTotal'          => max(0, pint('maxTotal', 0)),
                'clickCooldownDays' => max(0, pint('clickCooldownDays', 7)),
            ],
            'pages' => [
                'mode'     => pv('pages_mode') === 'include' ? 'include' : 'exclude',
                'patterns' => plines('pages_patterns'),
            ],
            'stats' => [
                'enabled' => pbool('stats_enabled'),
                'url'     => trim((string) pv('stats_url')),
            ],
            'segment'   => ['varName' => trim((string) pv('seg_varname')) ?: 'PANEL_USER', 'balanceSelector' => trim((string) pv('seg_balsel'))],
            'killCheck' => ['enabled' => pbool('kill_check'), 'url' => trim((string) pv('kill_url'))],
            'botFilter' => pbool('bot_filter'),
            'perfMode' => pbool('perf_mode'),
            'webFont' => pbool('web_font'),
            'animatedBorder' => pbool('animated_border'),
        ],
    ];
    if (!popup_settings_save($s, 'global ayarlar')) {
        $msg = 'settings.json yazılamadı — popup klasörünün izni 755 mi?'; $msgType = 'err';
    } else {
        $res = popup_run(600);
        $runCats = $res['categories'] ?? [];
        $msg = 'Kaydedildi. ' . ($res['ok'] ? 'embed.js yenilendi — ' . $res['msg'] : 'AMA: ' . $res['msg']);
        $msgType = $res['ok'] ? 'ok' : 'err';
    }
    $cfg = popup_config();
}

/* --- #10 OTOMATİK POPUP: kaydet / sil / aç-kapa --- */
if ($action === 'auto_save') {
    $tab = 'popuplar';
    $autos = $cfg['autos'];
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    if ($pid === '') $pid = 'a' . substr(md5(uniqid('', true)), 0, 7);

    $entry = array_merge(popup_auto_default(), pcommon(10), [
        'id'                => $pid,
        'count'             => max(1, min(6, pint('count', 3))),
        'sort'              => pv('sort') === 'default' ? 'default' : 'cheapest',
        'skip_zero'         => pbool('skip_zero'),
        'category_mode'     => in_array(pv('category_mode'), ['first','newest','manual'], true) ? pv('category_mode') : 'first',
        'category_manual'   => trim((string) pv('category_manual')),
        'skip_categories'   => plines('skip_categories'),
        'currency'          => trim((string) pv('currency', '₼')),
        'currency_before'   => pbool('currency_before'),
        'decimals'          => pv('decimals') === 'auto' ? 'auto' : (int) pv('decimals'),
        'price_multiplier'  => pfloat('price_multiplier', 1) ?: 1,
        'order_url'         => trim((string) pv('order_url')),
        'subtitle'          => trim((string) pv('subtitle')),
        'badge_template'    => trim((string) pv('badge_template')),
        'strip_emoji'       => pbool('strip_emoji'),
    ]);
    if ($entry['name'] === '') $entry['name'] = 'Otomatik ' . $pid;

    $found = false;
    foreach ($autos as $i => $a) { if (($a['id'] ?? '') === $pid) { $autos[$i] = $entry; $found = true; break; } }
    if (!$found) $autos[] = $entry;

    if (!popup_settings_save(['autos' => array_values($autos)], ($found ? 'otomatik güncelle: ' : 'otomatik ekle: ') . $entry['name'])) {
        $msg = 'Kaydedilemedi — settings.json izni?'; $msgType = 'err';
    } else {
        $res = popup_run(600);
        $runCats = $res['categories'] ?? [];
        $msg = ($found ? 'Otomatik popup güncellendi. ' : 'Otomatik popup eklendi. ') . ($res['ok'] ? 'embed.js yenilendi.' : 'AMA: ' . $res['msg']);
        $msgType = $res['ok'] ? 'ok' : 'err';
    }
    $cfg = popup_config();
}

if ($action === 'auto_del' || $action === 'auto_toggle') {
    $tab = 'popuplar';
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $autos = $cfg['autos'];
    if ($action === 'auto_del') {
        $autos = array_values(array_filter($autos, function ($a) use ($pid) { return ($a['id'] ?? '') !== $pid; }));
        $note = 'otomatik sil: ' . $pid;
    } else {
        foreach ($autos as $i => $a) { if (($a['id'] ?? '') === $pid) { $autos[$i]['enabled'] = !($a['enabled'] ?? false); break; } }
        $note = 'otomatik aç/kapa: ' . $pid;
    }
    popup_settings_save(['autos' => array_values($autos)], $note);
    $res = popup_run(600);
    $msg = ($action === 'auto_del' ? 'Otomatik popup silindi. ' : 'Durum değişti. ') . ($res['ok'] ? 'embed.js yenilendi.' : $res['msg']);
    $msgType = $res['ok'] ? 'ok' : 'err';
    $cfg = popup_config();
}

/* --- KATMAN SIRASI: popuplarin gosterim sirasini kaydet --- */
if ($action === 'order_save') {
    $tab = 'popuplar';
    $ids = array_values(array_filter(array_map(function ($x) {
        return preg_replace('/[^0-9A-Za-z_:-]/', '', (string) $x);
    }, explode(',', (string) pv('order')))));
    $pri = [];
    foreach ($ids as $i => $k) { $pri[$k] = ($i + 1) * 10; }   // 10, 20, 30...
    $autos = $cfg['autos']; $pops = $cfg['popups'];
    foreach ($autos as $i => $a) { if (isset($pri['a:' . ($a['id'] ?? '')])) $autos[$i]['priority'] = $pri['a:' . $a['id']]; }
    foreach ($pops as $i => $m) { if (isset($pri['m:' . ($m['id'] ?? '')])) $pops[$i]['priority'] = $pri['m:' . $m['id']]; }
    popup_settings_save(['autos' => array_values($autos), 'popups' => array_values($pops)], 'katman sırası');
    $res = popup_run(600);
    $msg = 'Katman sırası kaydedildi. ' . ($res['ok'] ? 'embed.js yenilendi.' : $res['msg']);
    $msgType = $res['ok'] ? 'ok' : 'err';
    $cfg = popup_config();
}

/* --- DÜŞÜK BAKİYE UYARISI: aç/kapa + tasarım + sıklık --- */
if ($action === 'lowbal_save') {
    $tab = 'dusukbakiye';
    $thr = max(0.01, (float) str_replace(',', '.', (string) pv('lb_thr', '1')));
    $pops = $cfg['popups']; $idx = null;
    foreach ($pops as $i => $x) { if (($x['id'] ?? '') === 'lowbal') { $idx = $i; break; } }
    $base = $idx !== null ? $pops[$idx] : array_merge(popup_manual_default(), [
        'id' => 'lowbal', 'name' => 'Düşük bakiye uyarısı', 'priority' => 5, 'theme' => 'telegram',
    ]);
    unset($base['archived'], $base['archived_at']);   // Düşük bakiye sekmesinden kaydedilince arşivden çıkar
    $fields = popup_manual_fields_from($_POST);
    $fields['countdown'] = ''; $fields['coupon'] = $fields['coupon'] ?? '';
    $entry = array_merge($base, $fields, [
        'enabled'  => pbool('lb_on'),
        'segment'  => array_merge(popup_segment_default(), ['login' => 'in', 'balanceMax' => (string) round($thr - 0.01, 2)]),
        'rules'    => [
            'perDay'            => max(0, min(100, pint('lb_perday', 5))),
            'perSession'        => max(0, min(50, pint('lb_persess', 2))),
            'minGapMinutes'     => max(0, min(10080, pint('lb_gap', 30))),
            'maxTotal'          => 0,
            'clickCooldownDays' => 0,
        ],
    ]);
    if ($entry['btn_text'] !== '' && $entry['btn_url'] === '') $entry['btn_url'] = '/addfunds';
    if ($entry['title'] === '' && $entry['subtitle'] === '' && $entry['btn_text'] === '') {
        $msg = 'Kaydedilmedi: başlık, açıklama ya da buton yazısından en az biri dolu olmalı.'; $msgType = 'err';
    } else {
        if ($idx === null) $pops[] = $entry; else $pops[$idx] = $entry;
        $ok = popup_settings_save(['popups' => array_values($pops)], 'düşük bakiye uyarısı ' . ($entry['enabled'] ? 'açık' : 'kapalı'));
        if (!$ok) { $msg = 'Kaydedilemedi — settings.json izni?'; $msgType = 'err'; }
        else {
            $res = popup_run(600);
            $msg = 'Düşük bakiye uyarısı ' . ($entry['enabled'] ? 'AÇIK' : 'KAPALI') . '. ' . ($res['ok'] ? 'embed.js yenilendi.' : 'AMA: ' . $res['msg']);
            $msgType = $res['ok'] ? 'ok' : 'err';
        }
        $cfg = popup_config();
    }
}

/* --- QIŞ MODU: kaydet --- */
if ($action === 'winter_save') {
    $tab = 'kis';
    $w = popup_winter_norm([
        'enabled' => pbool('win_enabled'), 'design' => (string) pv('win_design'), 'scope' => (string) pv('win_scope'),
        'ids' => (array) ($_POST['win_ids'] ?? []), 'from' => pv('win_from'), 'to' => pv('win_to'),
        'snow' => pbool('win_snow'), 'density' => (string) pv('win_density'), 'speed' => (string) pv('win_speed'), 'mobile' => (string) pv('win_mobile'),
        'chipOn' => pbool('win_chip_on'), 'chipText' => pv('win_chip_text'), 'ctaOn' => pbool('win_cta_on'), 'ctaText' => pv('win_cta_text'),
        'tagOn' => pbool('win_tag_on'), 'tagText' => pv('win_tag_text'),
    ]);
    if (!popup_settings_save(['winter' => $w], 'qış modu ' . ($w['enabled'] ? 'açık (' . $w['design'] . ')' : 'kapalı'))) {
        $msg = 'Kaydedilemedi — settings.json izni?'; $msgType = 'err';
    } else {
        $res = popup_run(600);
        $msg = 'Qış modu ' . ($w['enabled'] ? 'AÇIQ' : 'BAĞLI') . '. ' . ($res['ok'] ? 'embed.js yenilendi.' : 'AMA: ' . $res['msg']);
        $msgType = $res['ok'] ? 'ok' : 'err';
        $cfg = popup_config();
    }
}

/* --- ARŞİVLE / ARŞİVDEN ÇIKAR --- */
if ($action === 'archive' || $action === 'unarchive') {
    $tab = 'popuplar';
    $pid  = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $key  = pv('kind') === 'auto' ? 'autos' : 'popups';
    $list = $cfg[$key]; $found = false; $pubNow = pbool('publish');
    foreach ($list as $i => $x) {
        if (($x['id'] ?? '') !== $pid) continue;
        $found = true;
        if ($action === 'archive') { $list[$i]['archived'] = true; $list[$i]['archived_at'] = time(); $list[$i]['enabled'] = false; }
        else { unset($list[$i]['archived'], $list[$i]['archived_at']); $list[$i]['enabled'] = $pubNow; }
        $nm = (string) ($x['name'] ?? $pid);
        break;
    }
    if (!$found) { $msg = 'Popup bulunamadı.'; $msgType = 'err'; }
    else {
        popup_settings_save([$key => array_values($list)], ($action === 'archive' ? 'arşivle: ' : 'arşivden çıkar: ') . $nm);
        $res = popup_run(600);
        $msg = '"' . $nm . '" ' . ($action === 'archive' ? 'arşive taşındı, yayından kalktı.' : ($pubNow ? 'arşivden çıkarıldı ve yayına alındı.' : 'arşivden çıkarıldı (kapalı).')) . ' ' . ($res['ok'] ? 'embed.js yenilendi.' : $res['msg']);
        $msgType = $res['ok'] ? 'ok' : 'err';
        $cfg = popup_config();
    }
}

/* --- KOPYALA / ŞABLONLARIM / KUPON SAYAÇ SIFIRLA --- */
if ($action === 'popup_dup' || $action === 'auto_dup') {
    $tab = 'popuplar';
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $key = $action === 'auto_dup' ? 'autos' : 'popups';
    $list = $cfg[$key]; $maxPri = 0; $src = null;
    foreach ($list as $x) {
        $maxPri = max($maxPri, (int) ($x['priority'] ?? 0));
        if (($x['id'] ?? '') === $pid) $src = $x;
    }
    if ($src === null) { $msg = 'Kopyalanacak popup bulunamadı.'; $msgType = 'err'; }
    else {
        $src['id'] = popup_new_id();
        $src['name'] = trim((string) ($src['name'] ?? $pid)) . ' (kopya)';
        unset($src['archived'], $src['archived_at']);
        $src['enabled'] = false;                      // kopya kapalı gelir, hazır olunca başlatılır
        $src['priority'] = min(999, $maxPri + 10);
        $list[] = $src;
        popup_settings_save([$key => array_values($list)], 'kopyala: ' . $pid);
        $msg = 'Kopya oluşturuldu (kapalı). Düzenleyip "Başlat" diyebilirsin.'; $msgType = 'ok';
        $cfg = popup_config();
    }
}

if ($action === 'mytpl_save') {
    $tab = 'sablonlar';
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $nm  = mb_substr(trim((string) pv('tpl_name')), 0, 40);
    $src = null;
    foreach ($cfg['popups'] as $x) { if (($x['id'] ?? '') === $pid) { $src = $x; break; } }
    if ($src === null || $nm === '') { $msg = 'Şablon kaydedilemedi: ad boş ya da popup bulunamadı.'; $msgType = 'err'; }
    else {
        $fd = form_data($src, false);
        $keep = ['skin','layout','theme','icon','badge','title','subtitle','image','btn_text','btn_url','coupon','coupon_label','items','prizes','steps',
                 'limit_on','coupon_total','coupon_once','st_on','st_bg','st_fg','st_btn','st_btnf','st_bb','st_bf','st_bc','st_r','st_w','st_pad',
                 'st_tsz','st_ssz','st_bsz','st_br','st_bw','st_ov','st_sh','st_al','st_anim','st_css'];
        $data = array_intersect_key($fd, array_flip($keep));
        $tpls = (array) ($cfg['mytpls'] ?? []);
        $tpls[] = ['id' => popup_new_id(), 'name' => $nm, 'data' => $data];
        popup_settings_save(['mytpls' => array_values(array_slice($tpls, -60))], 'şablon kaydet: ' . $nm);
        $msg = '"' . $nm . '" şablonlarına eklendi.'; $msgType = 'ok';
        $cfg = popup_config();
    }
}

if ($action === 'mytpl_del') {
    $tab = 'sablonlar';
    $tid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('tid'));
    $tpls = array_values(array_filter((array) ($cfg['mytpls'] ?? []), function ($t) use ($tid) { return ($t['id'] ?? '') !== $tid; }));
    popup_settings_save(['mytpls' => $tpls], 'şablon sil: ' . $tid);
    $msg = 'Şablon silindi.'; $msgType = 'ok';
    $cfg = popup_config();
}

if ($action === 'coupon_reset') {
    $tab = 'popuplar';
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $cf = popup_paths()['coupons'];
    $db = popup_read_json($cf, []);
    if ($pid !== '' && isset($db[$pid])) { unset($db[$pid]); popup_write_atomic($cf, json_encode($db, JSON_UNESCAPED_UNICODE)); }
    popup_audit('save', 'kupon sayacı sıfırlandı: ' . $pid);
    $msg = 'Kupon sayaçları ve kullanıcı kayıtları sıfırlandı.'; $msgType = 'ok';
}

/* --- MANUEL POPUP: kaydet / sil / aç-kapa --- */
if ($action === 'popup_save') {
    $tab = 'popuplar';
    $pops = $cfg['popups'];
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    if ($pid === '') $pid = 'p' . substr(md5(uniqid('', true)), 0, 7);

    $entry = array_merge(popup_manual_default(), pcommon(20), ['id' => $pid], popup_manual_fields_from($_POST));
    if ($entry['theme'] === '') $entry['theme'] = 'telegram';
    if ($entry['name'] === '') $entry['name'] = 'Popup ' . $pid;

    if ($entry['title'] === '' && $entry['subtitle'] === '' && $entry['btn_text'] === '') {
        $msg = 'Popup kaydedilmedi: en az bir başlık, açıklama ya da buton gir.'; $msgType = 'err';
    } else {
        $found = false;
        foreach ($pops as $i => $p) { if (($p['id'] ?? '') === $pid) { $pops[$i] = $entry; $found = true; break; } }
        if (!$found) $pops[] = $entry;

        if (!popup_settings_save(['popups' => array_values($pops)], ($found ? 'manuel güncelle: ' : 'manuel ekle: ') . $entry['name'])) {
            $msg = 'Kaydedilemedi — settings.json izni?'; $msgType = 'err';
        } else {
            $res = popup_run(600);
            $msg = ($found ? 'Popup güncellendi. ' : 'Popup eklendi. ') . ($res['ok'] ? 'embed.js yenilendi.' : 'AMA: ' . $res['msg']);
            $msgType = $res['ok'] ? 'ok' : 'err';
        }
        $cfg = popup_config();
    }
}

if ($action === 'popup_del' || $action === 'popup_toggle') {
    $tab = 'popuplar';
    $pid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) pv('pid'));
    $pops = $cfg['popups'];
    if ($action === 'popup_del') {
        $pops = array_values(array_filter($pops, function ($p) use ($pid) { return ($p['id'] ?? '') !== $pid; }));
        $note = 'manuel sil: ' . $pid;
    } else {
        foreach ($pops as $i => $p) { if (($p['id'] ?? '') === $pid) { $pops[$i]['enabled'] = !($p['enabled'] ?? false); break; } }
        $note = 'manuel aç/kapa: ' . $pid;
    }
    popup_settings_save(['popups' => array_values($pops)], $note);
    $res = popup_run(600);
    $msg = ($action === 'popup_del' ? 'Popup silindi. ' : 'Durum değişti. ') . ($res['ok'] ? 'embed.js yenilendi.' : $res['msg']);
    $msgType = $res['ok'] ? 'ok' : 'err';
    $cfg = popup_config();
}

/* ---------------- POST → YÖNLENDİR (F5'te "formu yeniden gönder" sorunu olmasın) ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $_SESSION['igfp_flash'] = ['msg' => $msg, 'type' => $msgType, 'newHash' => $newHash, 'cats' => $runCats];
    $rt = preg_replace('/[^a-z]/', '', (string) pv('ret_tab'));
    if ($rt !== '') $tab = $rt;
    if ($tab !== '') $_SESSION['igfp_tabforce'] = $tab;
    header('Location: ' . $cleanUrl, true, 303);
    exit;
}
if (!empty($_SESSION['igfp_flash']) && is_array($_SESSION['igfp_flash'])) {
    $fl = $_SESSION['igfp_flash']; unset($_SESSION['igfp_flash']);
    $msg = (string) ($fl['msg'] ?? ''); $msgType = (string) ($fl['type'] ?? 'ok');
    $newHash = (string) ($fl['newHash'] ?? ''); $runCats = (array) ($fl['cats'] ?? []);
}

/* ---------------- DURUM BİLGİSİ ---------------- */
$kill     = popup_kill_get();
$payload  = is_file($paths['output']) ? json_decode((string) @file_get_contents($paths['output']), true) : null;
$embedAge = is_file($paths['embed']) ? time() - filemtime($paths['embed']) : null;
$logTail  = [];
if (is_file($paths['log'])) {
    $lines = preg_split('/\r\n|\n/', (string) @file_get_contents($paths['log']));
    $logTail = array_slice(array_filter($lines), -12);
}
$stats = popup_stats_load(date('Y-m-d', strtotime('-400 days')));
if (!is_array($stats)) $stats = [];
ksort($stats);

$vhist = is_file($paths['versions']) ? json_decode((string) @file_get_contents($paths['versions']), true) : [];
if (!is_array($vhist)) $vhist = [];

$backups = popup_backup_list();
$audit   = popup_audit_list(40);

/* --- istatistik aralığı --- */
$range = (string) (($_SESSION['igfp_view']['range'] ?? '') !== '' ? $_SESSION['igfp_view']['range'] : '30');
if (!array_key_exists($range, st_ranges())) $range = '30';
$stTo   = date('Y-m-d');
$stFrom = st_start_date($stats, $range);
$stDaily    = st_daily($stats, $stFrom, $stTo);
$stBuckets  = st_buckets($stDaily);
$stVersions = st_versions($stats, $stFrom, $stTo);
$stServices = st_services($stats, $stFrom, $stTo);
$stPopups   = st_popups($stats, $stFrom, $stTo);
$stDev      = st_breakdown($stats, $stFrom, $stTo, 'dev');
$stSrc      = st_breakdown($stats, $stFrom, $stTo, 'src');
$stPg       = st_breakdown($stats, $stFrom, $stTo, 'pg');
$stEng      = st_engagement($stats, $stFrom, $stTo);
$stSumV = 0; $stSumC = 0;
foreach ($stDaily as $d) { $stSumV += $d['view']; $stSumC += $d['click']; }
$stBest = 0;
foreach ($stBuckets as $b) { if ($b['view'] > $stBest) $stBest = $b['view']; }
$stBest = max(1, $stBest);
$stCurrent = $payload['v'] ?? '';
$stPid = preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($_SESSION['igfp_view']['popup'] ?? ''));
$stD = null; $stDBuckets = []; $stDBest = 1;
if ($stPid !== '') {
    $stD = st_popup_detail($stats, $stFrom, $stTo, $stPid);
    $stDBuckets = st_buckets($stD['daily']);
    foreach ($stDBuckets as $b) { if ($b['view'] > $stDBest) $stDBest = $b['view']; }
}

/* popup id -> ad eşlemesi */
$popupNames = ['bilinmiyor' => 'Bilinmeyen'];
foreach ($cfg['autos']  as $a) { if (!empty($a['id'])) $popupNames[$a['id']] = ($a['name'] ?? $a['id']) . ' (oto)' . (!empty($a['archived']) ? ' (arşiv)' : ''); }
foreach ($cfg['popups'] as $p) { if (!empty($p['id'])) $popupNames[$p['id']] = ($p['name'] ?? $p['id']) . (!empty($p['archived']) ? ' (arşiv)' : ''); }

/* modal formları için veri */
$formAutos = [];
foreach ($cfg['autos'] as $a) { $formAutos[$a['id']] = form_data($a, true); }
$formPopups = [];
foreach ($cfg['popups'] as $p) { $formPopups[$p['id']] = form_data($p, false); }
$formDefAuto   = form_data(popup_auto_default(), true);
$formDefManual = form_data(array_merge(popup_manual_default(), ['theme' => 'telegram']), false);

/* düşük bakiye sekmesi: mevcut ayar ya da ilk şablon */
$lbPop = null; foreach ($cfg['popups'] as $x) { if (($x['id'] ?? '') === 'lowbal') { $lbPop = $x; break; } }
$lbTpls = popup_lowbal_tpls();
if ($lbPop) {
    $lbCur = form_data($lbPop, false);
    $lbMaxV = ($lbPop['segment']['balanceMax'] ?? '') !== '' ? (float) $lbPop['segment']['balanceMax'] : 0.99;
    $lbRu = (array) ($lbPop['rules'] ?? []);
    $lbCur['lb_on'] = !empty($lbPop['enabled']) ? 1 : 0;
} else {
    $first = reset($lbTpls);
    $lbCur = array_merge(form_data(array_merge(popup_manual_default(), ['theme' => 'telegram']), false), $first, ['btn_url' => '/addfunds', 'lb_on' => 0]);
    $lbMaxV = 0.99; $lbRu = [];
}
$lbCur['lb_thr']     = rtrim(rtrim(number_format($lbMaxV + 0.01, 2, '.', ''), '0'), '.');
$lbCur['lb_perday']  = (int) ($lbRu['perDay'] ?? 5);
$lbCur['lb_persess'] = (int) ($lbRu['perSession'] ?? 2);
$lbCur['lb_gap']     = (int) ($lbRu['minGapMinutes'] ?? 30);
$lbOn = !empty($lbCur['lb_on']);

/* QIŞ MODU sekmesi */
$winter = popup_winter_norm($cfg['winter'] ?? []);
$winPicks = [];
foreach ((array) $cfg['autos'] as $x)  { if (!empty($x['id']) && empty($x['archived'])) $winPicks[$x['id']] = ($x['name'] ?? $x['id']) . ' (oto)'; }
foreach ((array) $cfg['popups'] as $x) { if (!empty($x['id']) && empty($x['archived'])) $winPicks[$x['id']] = $x['name'] ?? $x['id']; }

/* kupon kullanım sayaçları (limitli popuplar için) */
$couponUse = [];
$cdb = popup_read_json(popup_paths()['coupons'], []);
foreach ((array) $cdb as $cpid => $cv) {
    if ($cpid === '_salt' || !is_array($cv)) continue;
    $couponUse[$cpid] = ['used' => array_sum(array_map('intval', (array) ($cv['n'] ?? []))), 'users' => count((array) ($cv['u'] ?? [])) / 2];
}
$myTpls = [];
foreach ((array) ($cfg['mytpls'] ?? []) as $t) { if (is_array($t) && !empty($t['id'])) $myTpls[$t['id']] = $t; }

/* AKTİF POPUPLAR sekmesi: sadece açık olanlar, gösterim sırasıyla */
$activeList = [];
$tzOff = (int) ($cfg['client']['tzOffset'] ?? 240);
$nowLocal = gmdate('Y-m-d\TH:i', time() + $tzOff * 60);
$st7 = st_popups($stats, date('Y-m-d', strtotime('-6 days')), date('Y-m-d'));
foreach (['auto' => $cfg['autos'], 'manual' => $cfg['popups']] as $kind => $lst) {
    foreach ((array) $lst as $x) {
        if (empty($x['enabled']) || empty($x['id'])) continue;
        $status = 'live';
        if (!sched_live_now((array) ($x['schedule'] ?? []), $tzOff)) $status = 'sched';
        if ($kind === 'manual' && !empty($x['countdown']) && $x['countdown'] <= $nowLocal) $status = 'expired';
        $activeList[] = ['kind' => $kind, 'p' => $x, 'status' => $status,
                         'v7' => (int) ($st7[$x['id']]['view'] ?? 0), 'c7' => (int) ($st7[$x['id']]['click'] ?? 0)];
    }
}
usort($activeList, function ($a, $b) { return ((int) ($a['p']['priority'] ?? 0)) <=> ((int) ($b['p']['priority'] ?? 0)); });
$activeCount = count($activeList);
$liveCount = 0; foreach ($activeList as $r) { if ($r['status'] === 'live') $liveCount++; }

/* JS'in açacağı sekme */
$forceTab = (string) ($_SESSION['igfp_tabforce'] ?? '');
unset($_SESSION['igfp_tabforce']);

/* ARŞİV: arşivdekiler listelerden çıkar (kayıt işlemleri bitti; bundan sonrası sadece görüntü) */
$archList = [];
foreach (['auto' => 'autos', 'manual' => 'popups'] as $kind => $key) {
    $keep = [];
    foreach ((array) $cfg[$key] as $x) {
        if (!empty($x['archived'])) $archList[] = ['kind' => $kind, 'p' => $x]; else $keep[] = $x;
    }
    $cfg[$key] = $keep;
}
usort($archList, function ($a, $b) { return ((int) ($b['p']['archived_at'] ?? 0)) <=> ((int) ($a['p']['archived_at'] ?? 0)); });

include __DIR__ . '/view-panel.php';
