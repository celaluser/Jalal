<?php
// IGFP-BUILD:16
define('IGFP_BUILD', 16);
/**
 * =============================================================
 *  POPUP ÇEKİRDEĞİ  —  ŞEMA v3
 *
 *  - Birden çok OTOMATİK popup (autos[]) : her biri kendi kategorisi,
 *    fiyat biçimi ve metinleriyle. API tek sefer çağrılır, hepsi paylaşır.
 *  - Birden çok MANUEL popup (popups[])  : serbest içerik + buton.
 *  - Segmentasyon, tetikleyici, hedefleme, zamanlama : popup başına.
 *  - Acil durdurma (kill), ayar yedekleme, denetim günlüğü.
 *  - API çökerse son başarılı otomatik veri kullanılır (stale-while-error).
 *
 *  Ayarlar admin panelden yapılır ve settings.json'a yazılır.
 * =============================================================
 */

if (!defined('POPUP_DIR')) { define('POPUP_DIR', __DIR__); }

const POPUP_SCHEMA = 3;

/* ================= VARSAYILAN ŞABLONLAR ================= */

/** Zamanlama */
function popup_schedule_default(): array {
    return ['hours' => ['from' => '', 'to' => ''], 'days' => [], 'dateFrom' => '', 'dateTo' => ''];
}

/** Tetikleyici */
function popup_trigger_default(): array {
    return ['type' => 'load', 'scrollPercent' => 50];   // 'load' | 'exit' | 'scroll'
}

/** Cihaz / kaynak hedeflemesi */
function popup_targeting_default(): array {
    return ['devices' => [], 'sources' => []];
}

/** Müşteri segmenti (panel verisine göre) */
function popup_segment_default(): array {
    return [
        'login'      => '',   // '' | 'in' (giriş yapmış) | 'out' (yapmamış)
        'balanceMin' => '',   // '' = sınırsız
        'balanceMax' => '',
        'ordersMin'  => '',
        'ordersMax'  => '',
        'visitor'    => '',   // '' | 'new' | 'returning'
        'visitMin'   => 0,    // en az kaçıncı ziyaret
        'countries'  => [],   // ['AZ','TR'] — boş = hepsi
    ];
}

/** Bir OTOMATİK popup şablonu (servis seçimi ayarları dahil) */
function popup_auto_default(): array {
    return [
        'id'                => '',
        'name'              => '',
        'enabled'           => true,
        'priority'          => 10,
        'theme'             => '',
        'winter'            => '',     // '' = global qış ayarını izle | 'on' | 'off'
        'labels'            => null,   // etiketler (YENİ / ƏN SƏRFƏLİ, lent, nişan, düymə)
        'schedule'          => popup_schedule_default(),
        'trigger'           => popup_trigger_default(),
        'targeting'         => popup_targeting_default(),
        'segment'           => popup_segment_default(),
        'rules'             => null,
        'pages'             => null,
        // --- servis seçimi ---
        'count'             => 3,
        'sort'              => 'cheapest',      // 'default' | 'cheapest'
        'skip_zero'         => true,
        'category_mode'     => 'first',         // 'first' | 'newest' | 'manual'
        'category_manual'   => '',
        'skip_categories'   => [],
        // --- fiyat ---
        'currency'          => '₼',
        'currency_before'   => false,
        'decimals'          => 'auto',
        'price_multiplier'  => 1,
        // --- metinler ---
        'order_url'         => 'https://panelbaku.com/?service={id}',
        'subtitle'          => 'Sifarişləriniz üçün ən uyğun {category} servisini seçin.',
        'badge_template'    => '{category}',
        'strip_emoji'       => false,   // true: kategori adındaki emojiler rozet/başlıktan silinir
    ];
}

/** Görünüm şablonları (popup-skins.php) */
function popup_skins(): array {
    static $s = null;
    if ($s === null) { $f = __DIR__ . '/popup-skins.php'; $s = is_file($f) ? (array) include $f : []; }
    return $s;
}
function popup_skin_valid(string $k): string { return isset(popup_skins()[$k]) ? $k : ''; }
/** Yerleşim (popup biçimi) türleri */
function popup_layouts(): array {
    return [
        'sheet'     => 'Alt panel',
        'drawer'    => 'Yan panel',
        'topbar'    => 'Üst elan şeridi',
        'stickybar' => 'Alt yapışkan çubuk',
        'full'      => 'Tam ekran',
        'split'     => 'İki bölmeli',
        'fab'       => 'Yüzen düğme + kart',
        'wheel'     => 'Fırlanan çark',
        'steps'     => 'Adım adım',
        'scratch'   => 'Qaşınan kart',
    ];
}
function popup_layout_valid(string $k): string { return isset(popup_layouts()[$k]) ? $k : ''; }

/** Her yerleşim için hazır başlangıç içeriği (panel "Kullan" butonu bunu doldurur) */
function popup_layout_tpls(): array {
    return [
        'sheet' => ['skin' => 'sk01', 'icon' => '🎁', 'badge' => 'Kampaniya', 'title' => 'İlk sifarişə 20% endirim',
            'subtitle' => 'Mobil istifadəçilərə xüsusi. Kodu daxil et.', 'btn_text' => 'Endirimi al', 'coupon' => 'ILK20'],
        'drawer' => ['skin' => 'sk23', 'icon' => '', 'badge' => 'Kampaniya', 'title' => 'Bu həftə ən çox alınanlar',
            'subtitle' => 'Seçilmiş xidmətlər, aşağı qiymətlə.', 'btn_text' => 'Hamısına bax',
            'items' => "Followers | 0.95₼\nLikes | 0.40₼\nViews | 0.12₼"],
        'topbar' => ['skin' => 'sk03', 'icon' => '🔥', 'badge' => '', 'title' => 'Bu gün -20% endirim!',
            'subtitle' => 'Kodu istifadə et:', 'btn_text' => 'Al', 'coupon' => 'GUN20'],
        'stickybar' => ['skin' => 'sk23', 'icon' => '💬', 'badge' => '', 'title' => 'Telegram kanalımıza qoşul',
            'subtitle' => 'Gündəlik endirimlər', 'btn_text' => 'Qoşul'],
        'full' => ['skin' => 'sk28', 'icon' => '🚀', 'badge' => 'Böyüt', 'title' => 'Hesabını böyütməyin vaxtıdır',
            'subtitle' => 'Min-minlərlə müştəri bizi seçir. İndi qoşul, ilk sifarişə 20% endirim al.', 'btn_text' => 'Başla'],
        'split' => ['skin' => 'sk03', 'icon' => '📸', 'badge' => 'Instagram', 'title' => 'Followerlər 0.95₼-dən',
            'subtitle' => 'Real, təhlükəsiz, sürətli. 30 gün zəmanət.', 'btn_text' => 'Sifariş ver'],
        'fab' => ['skin' => 'sk06', 'icon' => '💬', 'badge' => 'Onlayn', 'title' => 'Salam! Kömək lazımdır?',
            'subtitle' => 'Operator onlayndır, 2 dəqiqəyə cavab verir.', 'btn_text' => 'WhatsApp-da yaz'],
        'wheel' => ['skin' => 'sk18', 'icon' => '', 'badge' => 'Şansını sına', 'title' => 'Çarxı fırlat, endirim qazan!',
            'subtitle' => '', 'btn_text' => 'Sifariş ver',
            'prizes' => "5% | CARX5\n10% | CARX10\n15% | CARX15\n20% | CARX20\n3₼ | BONUS3\nHeç nə | \n7% | CARX7\n25% | CARX25"],
        'steps' => ['skin' => 'sk01', 'icon' => '', 'badge' => 'Sürətli seçim', 'title' => 'Sənə uyğun təklif hazır!',
            'subtitle' => 'Seçimlərinə görə ən yaxşı xidmətləri göstəririk.', 'btn_text' => 'Təklifə bax', 'coupon' => 'SEC10',
            'steps' => "Hansı platforma lazımdır? :: Instagram, TikTok, YouTube, Telegram\nNə lazımdır? :: İzləyici, Bəyənmə, Baxış"],
        'scratch' => ['skin' => 'sk01', 'icon' => '', 'badge' => 'Hədiyyə', 'title' => 'Qaşı, kuponunu aç!',
            'subtitle' => '', 'btn_text' => 'Sifariş ver', 'coupon' => 'SUPER15'],
    ];
}

/** Panel formundan (POST) manuel popup içerik + görünüm alanlarını topla */
function popup_manual_fields_from(array $in): array {
    $g = function ($k) use ($in) { return trim((string) ($in[$k] ?? '')); };
    $stOn = isset($in['st_on']) && $in['st_on'] !== '0';
    $st = [];
    foreach (['bg', 'fg', 'btn', 'btnf', 'bb', 'bf', 'bc', 'r', 'w', 'pad', 'tsz', 'ssz', 'bsz', 'br', 'bw', 'ov', 'sh', 'al', 'anim', 'css'] as $k) {
        $st[$k] = (string) ($in['st_' . $k] ?? '');
    }
    return [
        'badge'        => $g('badge'),
        'skin'         => popup_skin_valid($g('skin')),
        'layout'       => popup_layout_valid($g('layout')),
        'prizes'       => $g('prizes'),
        'steps'        => $g('steps'),
        'style'        => $stOn ? popup_norm_style($st) : null,
        'icon'         => $g('icon'),
        'items'        => $g('items'),
        'title'        => $g('title'),
        'subtitle'     => $g('subtitle'),
        'image'        => $g('image'),
        'btn_text'     => $g('btn_text'),
        'btn_url'      => $g('btn_url'),
        'countdown'    => $g('countdown'),
        'coupon'       => $g('coupon'),
        'coupon_label' => $g('coupon_label'),
        'limit_on'     => isset($in['limit_on']) && $in['limit_on'] !== '0',
        'coupon_total' => max(0, (int) ($in['coupon_total'] ?? 0)),
        'coupon_once'  => isset($in['coupon_once']) && $in['coupon_once'] !== '0',
    ];
}

/**
 * Düşük bakiye uyarısı için hazır tasarımlar (panel "Düşük bakiye" sekmesi).
 * Anahtarlar panel form alanlarıyla aynıdır; st_* = özel tasarım (renk/ölçü).
 * Metinlerde {ad}, {bakiye}, {ad|Dostum} kullanılabilir.
 */
function popup_lowbal_tpls(): array {
    $mk = function ($name, $layout, $icon, $badge, $title, $sub, $btn, $st, $extra = []) {
        return array_merge([
            'name' => $name, 'layout' => $layout, 'skin' => 'sk01', 'icon' => $icon, 'badge' => $badge, 'title' => $title,
            'subtitle' => $sub, 'btn_text' => $btn, 'items' => '', 'st_on' => 1,
            'st_bg' => $st[0], 'st_fg' => $st[1], 'st_btn' => $st[2], 'st_btnf' => $st[3], 'st_bb' => $st[4], 'st_bf' => $st[5], 'st_r' => $st[6] ?? '',
        ], $extra);
    };
    return [
        'serit_kirmizi' => $mk('Qırmızı üst şerit', 'topbar', '⚠️', '', 'Balansınız azdır', 'Sifarişlərin dayanmaması üçün balansı artırın.', 'Balans artır',
            ['#b3001b', '#ffffff', '#ffffff', '#b3001b', '#ffffff33', '#ffffff']),
        'serit_sari' => $mk('Sarı xəbərdarlıq şeridi', 'topbar', '💡', '', 'Balansınız {bakiye} ₼', 'Davam etmək üçün balansı artırın.', 'Balans artır',
            ['#fff3c4', '#5a3d00', '#f59e0b', '#ffffff', '#fde7a1', '#8a5a00']),
        'serit_mavi' => $mk('Mavi bildiriş şeridi', 'topbar', '💳', '', 'Balansınız bitmək üzrədir', '5 AZN yükləyin və dərhal sifariş verin.', 'Yüklə',
            ['#1d4ed8', '#ffffff', '#ffffff', '#1d4ed8', '#ffffff33', '#ffffff']),
        'alt_cubuk' => $mk('Alt yapışqan çubuq', 'stickybar', '💳', '', 'Balansınız {bakiye} ₼', 'Sifarişlər üçün balansı artırın.', 'Balans artır',
            ['#111827', '#ffffff', '#22c55e', '#052e14', '#ffffff22', '#ffffff']),
        'orta_kart' => $mk('Mərkəzdə xəbərdarlıq kartı', '', '⚠️', 'Xatırlatma', 'Balansınız azdır', 'Sifarişlərin dayanmaması üçün balansı artırın.', 'Balans artır',
            ['#fff8f0', '#5a2d00', '#f59e0b', '#ffffff', '#fde7c7', '#a55b00', '18']),
        'dostane' => $mk('Dostane alt panel', 'sheet', '👋', '', '{ad|Dostum}, balansınız bitmək üzrədir', 'Bir neçə saniyəyə balans artırıb sifarişə davam edə bilərsiniz.', 'Balans artır',
            ['#ffffff', '#14161c', '#4f46e5', '#ffffff', '#eef2ff', '#4f46e5', '24']),
        'bonus' => $mk('Bonus təklifli', '', '🎁', 'Bonus', 'Yüklə, bonus qazan', '20 AZN və yuxarı yükləmələrdə 5% bonus balansınıza əlavə olunur.', 'Bonusla yüklə',
            ['#0f7a4c', '#ffffff', '#b9ffd9', '#06382a', '#b9ffd9', '#06382a', '20']),
        'yuzen_kart' => $mk('Yüzən kiçik kart', 'fab', '💬', 'Balans', 'Balansınız azdır', 'Bir kliklə artırın.', 'Artır',
            ['#ffffff', '#14161c', '#25d366', '#ffffff', '#dcf8e6', '#128c4a', '18']),
        'odenis_yan' => $mk('Ödəniş üsulları (yan panel)', 'drawer', '💳', 'Balans artır', 'Balansınız azdır', 'Rahat üsulla yükləyin:', 'Balans artır',
            ['#0f172a', '#ffffff', '#38bdf8', '#04283c', '#1e293b', '#38bdf8', '0'],
            ['items' => "Kart2Kart | 0% komissiya\nBirbank | Dərhal\nM10 | Dərhal"]),
        'tam_ekran' => $mk('Tam ekran xəbərdarlıq', 'full', '🪫', 'Diqqət', 'Balansınız bitdi', 'Sifariş verə bilmək üçün balansı artırın.', 'Balans artır',
            ['#1e1b4b', '#ffffff', '#fbbf24', '#3b2400', '#ffffff22', '#ffffff', '0']),
        'neon' => $mk('Neon tünd kart', '', '⚡', 'Balans', 'Enerjiniz bitir!', 'Balansı artırın, sifarişlərə fasiləsiz davam edin.', 'İndi yüklə',
            ['#0a0420', '#e8d9ff', '#b026ff', '#ffffff', '#b026ff33', '#e08bff', '12']),
    ];
}

/* ---------------- ETİKETLER + QIŞ MODU ---------------- */
function popup_label_colors(): array { return ['', 'red', 'gold', 'green', 'blue', 'purple', 'dark']; }
function popup_label_text($v, int $max = 24): string {
    $v = trim(strip_tags((string) $v));
    return mb_substr($v, 0, $max);
}
/**
 * Popup etiketleri. Hiçbiri ayarlı değilse null.
 *  tag:    kart etiketi  mode inherit|none|cheapest|first|all|ids
 *  ribbon: köşe lenti (text boşsa yok)
 *  chip:   başlıktaki kampanya nişanı  mode inherit|off|custom
 *  cta:    kartlardaki "Sifariş et →" düyməsi  mode inherit|off|on
 */
function popup_norm_labels($v): ?array {
    if (!is_array($v)) return null;
    $o = [];
    $tm = (string) ($v['tag']['mode'] ?? 'inherit');
    if (in_array($tm, ['none', 'cheapest', 'first', 'all', 'ids'], true)) {
        $t = ['mode' => $tm, 'text' => popup_label_text($v['tag']['text'] ?? ''), 'color' => in_array((string) ($v['tag']['color'] ?? ''), popup_label_colors(), true) ? (string) $v['tag']['color'] : ''];
        if ($t['text'] === '' && $tm !== 'none' && $tm !== 'ids') $t['text'] = $tm === 'cheapest' ? 'ƏN SƏRFƏLİ' : 'YENİ';
        if ($tm === 'ids') {
            $ids = [];
            foreach ((array) ($v['tag']['ids'] ?? []) as $id => $tx) {
                $id = preg_replace('/[^0-9A-Za-z_-]/', '', (string) $id); $tx = popup_label_text($tx);
                if ($id !== '' && $tx !== '' && count($ids) < 30) $ids[$id] = $tx;
            }
            $t['ids'] = $ids;
        }
        $o['tag'] = $t;
    }
    $rt = popup_label_text($v['ribbon']['text'] ?? '', 16);
    if ($rt !== '') $o['ribbon'] = ['text' => $rt, 'color' => in_array((string) ($v['ribbon']['color'] ?? ''), popup_label_colors(), true) ? (string) $v['ribbon']['color'] : ''];
    $cm = (string) ($v['chip']['mode'] ?? 'inherit');
    if ($cm === 'off') $o['chip'] = ['mode' => 'off', 'text' => ''];
    elseif ($cm === 'custom' && popup_label_text($v['chip']['text'] ?? '', 30) !== '') $o['chip'] = ['mode' => 'custom', 'text' => popup_label_text($v['chip']['text'], 30)];
    $fx = (string) ($v['effect'] ?? '');
    if (in_array($fx, ['shine', 'pulse'], true)) $o['effect'] = $fx;
    $am = (string) ($v['cta']['mode'] ?? 'inherit');
    if ($am === 'off') $o['cta'] = ['mode' => 'off', 'text' => ''];
    elseif ($am === 'on') $o['cta'] = ['mode' => 'on', 'text' => popup_label_text($v['cta']['text'] ?? '', 22) ?: 'Sifariş et →'];
    return $o ?: null;
}
/** Panel formundan (lab_* alanları) etiketler */
function popup_labels_from_input(array $in): ?array {
    $g = function ($k) use ($in) { return (string) ($in[$k] ?? ''); };
    $ids = [];
    foreach (preg_split('/\R/', $g('lab_tag_ids')) as $ln) {
        $p = array_map('trim', explode('|', $ln, 2));
        if (($p[0] ?? '') !== '' && ($p[1] ?? '') !== '') $ids[$p[0]] = $p[1];
    }
    return popup_norm_labels([
        'tag'    => ['mode' => $g('lab_tag_mode'), 'text' => $g('lab_tag_text'), 'color' => $g('lab_tag_color'), 'ids' => $ids],
        'ribbon' => ['text' => $g('lab_rib_text'), 'color' => $g('lab_rib_color')],
        'chip'   => ['mode' => $g('lab_chip_mode'), 'text' => $g('lab_chip_text')],
        'cta'    => ['mode' => $g('lab_cta_mode'), 'text' => $g('lab_cta_text')],
        'effect' => $g('lab_effect'),
    ]);
}
function popup_winter_designs(): array { return ['gold' => 'Qış Satışı', 'night' => 'Gecə Qışı', 'gift' => 'Hədiyyə']; }
function popup_winter_default(): array {
    return [
        'enabled' => false, 'design' => 'gold', 'scope' => 'all', 'ids' => [], 'from' => '', 'to' => '',
        'snow' => true, 'density' => 'mid', 'speed' => 'mid', 'mobile' => 'less',
        'chipOn' => true, 'chipText' => '❄ QIŞ KAMPANİYASI', 'ctaOn' => true, 'ctaText' => 'Sifariş et →', 'tagOn' => true, 'tagText' => 'ƏN SƏRFƏLİ',
    ];
}
function popup_norm_date($v): string { $v = trim((string) $v); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; }
function popup_winter_norm($v): array {
    $d = popup_winter_default(); $v = is_array($v) ? $v : [];
    $o = $d;
    $o['enabled'] = !empty($v['enabled']);
    $o['design']  = isset(popup_winter_designs()[(string) ($v['design'] ?? '')]) ? (string) $v['design'] : $d['design'];
    $o['scope']   = (($v['scope'] ?? '') === 'selected') ? 'selected' : 'all';
    $o['ids']     = array_values(array_unique(array_filter(array_map(function ($x) { return preg_replace('/[^0-9A-Za-z_-]/', '', (string) $x); }, (array) ($v['ids'] ?? [])), 'strlen')));
    $o['from']    = popup_norm_date($v['from'] ?? ''); $o['to'] = popup_norm_date($v['to'] ?? '');
    $o['snow']    = !array_key_exists('snow', $v) ? $d['snow'] : !empty($v['snow']);
    $o['density'] = in_array((string) ($v['density'] ?? ''), ['low', 'mid', 'high'], true) ? (string) $v['density'] : $d['density'];
    $o['speed']   = in_array((string) ($v['speed'] ?? ''), ['slow', 'mid', 'fast'], true) ? (string) $v['speed'] : $d['speed'];
    $o['mobile']  = in_array((string) ($v['mobile'] ?? ''), ['same', 'less', 'off'], true) ? (string) $v['mobile'] : $d['mobile'];
    foreach (['chipOn', 'ctaOn', 'tagOn'] as $k) $o[$k] = !array_key_exists($k, $v) ? $d[$k] : !empty($v[$k]);
    $o['chipText'] = popup_label_text($v['chipText'] ?? $d['chipText'], 30) ?: $d['chipText'];
    $o['ctaText']  = popup_label_text($v['ctaText']  ?? $d['ctaText'], 22) ?: $d['ctaText'];
    $o['tagText']  = popup_label_text($v['tagText']  ?? $d['tagText'], 24) ?: $d['tagText'];
    return $o;
}
/** Panel önizlemesi için örnek servis popup'ı (TikTok) */
function popup_sample_services_popup(): array {
    $a = popup_auto_default(); $a['id'] = 'sample'; $a['category_mode'] = 'manual'; $a['category_manual'] = 'TikTok Canlı Yayım Bəyəni'; $a['theme'] = 'tiktok';
    $list = [
        ['service' => '4522', 'category' => 'TikTok Canlı Yayım Bəyəni | PK Xal', 'name' => 'TikTok Canlı Yayım Bəyəni | Keyfiyyətli | Leğv Butonu Aktiv | Qarantisiz ⚠️ | Sürətli 🚀', 'rate' => '0.05'],
        ['service' => '4523', 'category' => 'TikTok Canlı Yayım Bəyəni | PK Xal', 'name' => 'TikTok Canlı Yayım Bəyəni | Keyfiyyətli | Leğv Butonu Aktiv | 30 Gün Qarantili ♻️| Sürətli 🚀', 'rate' => '0.06'],
        ['service' => '4524', 'category' => 'TikTok Canlı Yayım Bəyəni | PK Xal', 'name' => 'TikTok Canlı Yayım PK Xal | Keyfiyyətli | Qarantisiz ⚠️ | Sürətli 🚀', 'rate' => '0.34'],
    ];
    $r = popup_build_auto($list, $a, popup_defaults());
    $p = $r['payload'] ?? []; $p['theme'] = 'tiktok';
    return $p;
}

/** Etiketler için hazır seçimlər (bir kliklə hər şeyi dolduran paketlər). Açar = panel form sahələri (lab_*) */
function popup_label_presets(): array {
    $base = ['lab_tag_mode' => 'inherit', 'lab_tag_text' => '', 'lab_tag_color' => '', 'lab_tag_ids' => '', 'lab_rib_text' => '', 'lab_rib_color' => '',
             'lab_chip_mode' => 'inherit', 'lab_chip_text' => '', 'lab_cta_mode' => 'inherit', 'lab_cta_text' => '', 'lab_effect' => ''];
    $mk = function ($name, $desc, $f) use ($base) { return ['name' => $name, 'desc' => $desc, 'f' => array_merge($base, $f)]; };
    return [
        'endirim'  => $mk('Endirim günü', 'Lent + nişan + ən sərfəli etiketi + parıltılı düymə', ['lab_rib_text' => 'ENDİRİM', 'lab_rib_color' => 'red', 'lab_chip_mode' => 'custom', 'lab_chip_text' => '🔥 ENDİRİM', 'lab_tag_mode' => 'cheapest', 'lab_tag_text' => 'ƏN SƏRFƏLİ', 'lab_tag_color' => 'red', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →', 'lab_effect' => 'shine']),
        'serfeli'  => $mk('Ən sərfəli', 'Ən ucuz servisə qızıl etiket və düymə', ['lab_tag_mode' => 'cheapest', 'lab_tag_text' => 'ƏN SƏRFƏLİ', 'lab_tag_color' => 'gold', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →', 'lab_effect' => 'shine']),
        'yeni'     => $mk('Yeni servis', 'Yaşıl "YENİ" lenti və etiketi', ['lab_rib_text' => 'YENİ', 'lab_rib_color' => 'green', 'lab_tag_mode' => 'first', 'lab_tag_text' => 'YENİ', 'lab_tag_color' => 'green', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →']),
        'populyar' => $mk('Ən çox satılan', 'İlk servisə ⭐ POPULYAR, nəbz vuran düymə', ['lab_chip_mode' => 'custom', 'lab_chip_text' => '⭐ TOP SEÇİM', 'lab_tag_mode' => 'first', 'lab_tag_text' => '⭐ POPULYAR', 'lab_tag_color' => 'gold', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Seç →', 'lab_effect' => 'pulse']),
        'suretli'  => $mk('Sürətli başlayır', 'Mavi ⚡ nişanı və etiket', ['lab_chip_mode' => 'custom', 'lab_chip_text' => '⚡ SÜRƏTLİ BAŞLAYIR', 'lab_tag_mode' => 'first', 'lab_tag_text' => '⚡ SÜRƏTLİ', 'lab_tag_color' => 'blue', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →']),
        'son'      => $mk('Son fürsət', 'Qırmızı lent, ⏰ nişanı, nəbz vuran düymə', ['lab_rib_text' => 'SON FÜRSƏT', 'lab_rib_color' => 'red', 'lab_chip_mode' => 'custom', 'lab_chip_text' => '⏰ SON GÜNLƏR', 'lab_tag_mode' => 'cheapest', 'lab_tag_text' => 'SON FÜRSƏT', 'lab_tag_color' => 'red', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'İndi al →', 'lab_effect' => 'pulse']),
        'hediyye'  => $mk('Hədiyyə', 'Bənövşəyi 🎁 lent, nişan və etiket', ['lab_rib_text' => 'HƏDİYYƏ', 'lab_rib_color' => 'purple', 'lab_chip_mode' => 'custom', 'lab_chip_text' => '🎁 HƏDİYYƏ', 'lab_tag_mode' => 'cheapest', 'lab_tag_text' => '🎁 HƏDİYYƏ', 'lab_tag_color' => 'purple', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Götür →']),
        'premium'  => $mk('Premium', 'Qızıl 👑 etiket və 💎 nişan', ['lab_rib_text' => 'VIP', 'lab_rib_color' => 'gold', 'lab_chip_mode' => 'custom', 'lab_chip_text' => '💎 PREMİUM KEYFİYYƏT', 'lab_tag_mode' => 'first', 'lab_tag_text' => '👑 PREMİUM', 'lab_tag_color' => 'gold', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →', 'lab_effect' => 'shine']),
        'sade'     => $mk('Sadə: yalnız düymə', 'Etiket yoxdur, yalnız "Sifariş et" düymələri', ['lab_tag_mode' => 'none', 'lab_chip_mode' => 'off', 'lab_cta_mode' => 'on', 'lab_cta_text' => 'Sifariş et →']),
        'temiz'    => $mk('Heç nə (təmizlə)', 'Bütün etiketləri bağlayır', ['lab_tag_mode' => 'none', 'lab_chip_mode' => 'off', 'lab_cta_mode' => 'off']),
    ];
}

/** Güvenli CSS değeri (renk / gradyan). Geçersizse ''. */
function popup_css_val($v): string {
    $v = trim((string) $v);
    if ($v === '' || strlen($v) > 220) return '';
    if (!preg_match('/^[#a-zA-Z0-9(),.%\s\-]+$/', $v)) return '';
    if (preg_match('/url|expression|import|var\(/i', $v)) return '';
    return $v;
}
/** Popup başına özel renk/ölçü: bg fg btn btnf bb bf r. Hepsi boşsa null. */
function popup_norm_style($v): ?array {
    if (!is_array($v)) return null;
    $o = [];
    foreach (['bg', 'fg', 'btn', 'btnf', 'bb', 'bf', 'bc'] as $k) {
        $c = popup_css_val($v[$k] ?? ''); if ($c !== '') $o[$k] = $c;
    }
    if (isset($v['r']) && $v['r'] !== '' && is_numeric($v['r'])) $o['r'] = max(0, min(60, (int) $v['r'])) . 'px';
    // sayısal ölçüler: anahtar => [min, max]
    foreach (['w' => [200, 1000], 'pad' => [0, 80], 'tsz' => [10, 64], 'ssz' => [9, 32], 'bsz' => [10, 28],
              'br' => [0, 60], 'bw' => [0, 12], 'ov' => [0, 95]] as $k => $mm) {
        if (isset($v[$k]) && $v[$k] !== '' && is_numeric($v[$k])) $o[$k] = max($mm[0], min($mm[1], (int) $v[$k]));
    }
    foreach (['sh' => ['none', 'soft', 'strong'], 'al' => ['left', 'center', 'right'], 'anim' => ['fade', 'slide', 'zoom', 'bounce']] as $k => $ok) {
        if (isset($v[$k]) && in_array($v[$k], $ok, true)) $o[$k] = $v[$k];
    }
    $css = trim((string) ($v['css'] ?? ''));
    if ($css !== '') {   // sadece panel sahibi yazar; yine de HTML/içe aktarma kapalı
        $css = str_replace(['</', '<!--', '-->'], '', $css);
        $css = preg_replace('/@import[^;]*;?/i', '', $css);
        $css = preg_replace('/expression\s*\(|javascript:/i', '', $css);
        $css = trim(mb_substr($css, 0, 3000));
        if ($css !== '') $o['css'] = $css;
    }
    return $o ?: null;
}
/** Çark/kazıma: "Etiket | KOD" satırları */
function popup_parse_prizes(string $t): array {
    $o = [];
    foreach (preg_split('/\R/', $t) as $ln) {
        $ln = trim($ln); if ($ln === '') continue;
        $p = array_map('trim', explode('|', $ln, 3));
        $o[] = [mb_substr($p[0], 0, 18), mb_substr($p[1] ?? '', 0, 40), max(0, (int) ($p[2] ?? 0))];   // [etiket, kod, stok(0=sınırsız)]
        if (count($o) >= 8) break;
    }
    return $o;
}
/** Adımlar: "Soru :: Seçenek1, Seçenek2" satırları */
function popup_parse_steps(string $t): array {
    $o = [];
    foreach (preg_split('/\R/', $t) as $ln) {
        $ln = trim($ln); if ($ln === '' || strpos($ln, '::') === false) continue;
        list($q, $opts) = array_map('trim', explode('::', $ln, 2));
        $opts = array_values(array_filter(array_map('trim', explode(',', $opts)), 'strlen'));
        if ($q === '' || count($opts) < 2) continue;
        $o[] = ['q' => mb_substr($q, 0, 80), 'o' => array_map(function ($x) { return mb_substr($x, 0, 30); }, array_slice($opts, 0, 6))];
        if (count($o) >= 4) break;
    }
    return $o;
}

/** "Ad | Fiyat" satırlarını [[ad, fiyat], ...] yap */
function popup_parse_items(string $t): array {
    $o = [];
    foreach (preg_split('/\R/', $t) as $ln) {
        $ln = trim($ln); if ($ln === '') continue;
        $p = array_map('trim', explode('|', $ln, 2));
        $o[] = [$p[0], $p[1] ?? ''];
        if (count($o) >= 8) break;
    }
    return $o;
}

/** Bir MANUEL popup şablonu */
function popup_manual_default(): array {
    return [
        'id'           => '',
        'name'         => '',
        'enabled'      => true,
        'priority'     => 20,
        'theme'        => 'telegram',
        'winter'       => '',
        'labels'       => null,
        'schedule'     => popup_schedule_default(),
        'trigger'      => popup_trigger_default(),
        'targeting'    => popup_targeting_default(),
        'segment'      => popup_segment_default(),
        'rules'        => null,
        'pages'        => null,
        'badge'        => '',
        'skin'         => '',
        'layout'       => '',
        'style'        => null,
        'prizes'       => '',
        'steps'        => '',
        'icon'         => '',
        'items'        => '',
        'title'        => '',
        'subtitle'     => '',
        'image'        => '',
        'btn_text'     => '',
        'btn_url'      => '',
        'countdown'    => '',
        'coupon'       => '',
        'coupon_label' => '',
        'limit_on'     => false,   // kupon limiti sunucuda uygulansın mı
        'coupon_total' => 0,       // 0 = sınırsız
        'coupon_once'  => true,    // kişi başı 1 kez
    ];
}

/* ---------------- VARSAYILAN AYARLAR ---------------- */
function popup_defaults(): array {
    return [
        'schema_version' => POPUP_SCHEMA,
        'enabled'        => true,   // ana şalter

        // --- API (gizli, popup-config.php'den gelir) ---
        'api_url'   => '',
        'api_key'   => '',
        'timeout'   => 25,
        'run_token' => '',

        'autos'  => [],   // otomatik popuplar
        'popups' => [],   // manuel popuplar
        'mytpls' => [],   // kullanıcının kendi kaydettiği şablonlar
        'winter' => [],   // qış modu (popup_winter_norm ile tamamlanır)

        // --- tarayıcı tarafı (embed.js'e gömülür) ---
        'client' => [
            'delay'        => 1200,
            'footer'       => 'Bağlamaq üçün istənilən yerə klikləyin',
            'openInNewTab' => false,
            'maxAgeHours'  => 0,
            'forceTheme'   => '',
            'tzOffset'     => 240,   // dakika — Baku = UTC+4
            'maxPerLoad'   => 2,
            'queueGapMs'   => 700,
            'rules' => [
                'perDay'            => 3,
                'perSession'        => 1,
                'minGapMinutes'     => 60,
                'maxTotal'          => 0,
                'clickCooldownDays' => 7,
            ],
            'pages' => ['mode' => 'exclude', 'patterns' => []],
            'stats' => ['enabled' => true, 'url' => ''],
            // segmentasyon: panel kullanıcı verisini hangi JS değişkeninden okuyalım
            'segment' => ['varName' => 'PANEL_USER', 'balanceSelector' => '.default-dropdown__toggle'],
            // acil durdurma kontrolü (cache'i aşar)
            'killCheck' => ['enabled' => true, 'url' => ''],
            // bot / tarayıcı otomasyonu filtresi
            'botFilter' => true,
            // hız (PageSpeed): yükleme bitmeden başlama, harici yazı tipi ve sürekli animasyon yok
            'perfMode' => true,
            'webFont' => false,
            'animatedBorder' => false,
            // kupon limiti sunucusu (çark, kazıma, limitli kuponlar)
            'coupon' => ['url' => ''],
        ],
    ];
}

/* ---------------- DOSYA YOLLARI ---------------- */
function popup_paths(): array {
    return [
        'settings' => POPUP_DIR . '/settings.json',
        'output'   => POPUP_DIR . '/services.json',
        'template' => POPUP_DIR . '/popup-template.js',
        'embed'    => POPUP_DIR . '/embed.js',
        'log'      => POPUP_DIR . '/popup-cron.log',
        'stats'    => POPUP_DIR . '/stats.json',
        'versions' => POPUP_DIR . '/versions.json',
        'throttle' => POPUP_DIR . '/.admin-throttle.json',
        'kill'     => POPUP_DIR . '/kill.json',              // acil durdurma
        'history'  => POPUP_DIR . '/settings-history.json',  // ayar yedekleri
        'audit'    => POPUP_DIR . '/audit.json',             // değişiklik günlüğü
        'autolast' => POPUP_DIR . '/auto-last.json',         // son başarılı otomatik veri
        'coupons'  => POPUP_DIR . '/coupons.json',           // kupon kullanım sayaçları
    ];
}

/* ---------------- İSTATİSTİK DOSYALARI ----------------
 * Sayaçlar aylık dosyalara yazılır (stats-YYYY-MM.json). Böylece her gösterimde
 * sadece o ayın küçük dosyası açılıp yazılır; eski tek dosya (stats.json) varsa
 * sadece okunur ve aylık verilerle birleştirilir. */
function popup_stats_file(string $day): string {
    return POPUP_DIR . '/stats-' . substr($day, 0, 7) . '.json';
}

/** İki sayaç ağacını toplayarak birleştirir (aynı gün iki dosyada da varsa). */
function popup_stats_sum(array $a, array $b): array {
    foreach ($b as $k => $v) {
        if (!isset($a[$k])) { $a[$k] = $v; continue; }
        if (is_array($v) && is_array($a[$k])) $a[$k] = popup_stats_sum($a[$k], $v);
        elseif (is_numeric($v) && is_numeric($a[$k])) $a[$k] = $a[$k] + $v;
    }
    return $a;
}

/** Tüm istatistiği okur. $fromDay verilirse o tarihten önceki aylar hiç açılmaz. */
function popup_stats_load(string $fromDay = ''): array {
    $out = [];
    $legacy = popup_paths()['stats'];
    if (is_file($legacy)) {
        $d = json_decode((string) @file_get_contents($legacy), true);
        if (is_array($d)) $out = $d;
    }
    $fromM = $fromDay !== '' ? substr($fromDay, 0, 7) : '';
    foreach ((array) glob(POPUP_DIR . '/stats-[0-9][0-9][0-9][0-9]-[0-9][0-9].json') as $f) {
        $m = substr(basename($f), 6, 7);
        if ($fromM !== '' && strcmp($m, $fromM) < 0) continue;
        $d = json_decode((string) @file_get_contents($f), true);
        if (!is_array($d)) continue;
        foreach ($d as $day => $row) {
            if (!is_array($row)) continue;
            $out[$day] = isset($out[$day]) && is_array($out[$day]) ? popup_stats_sum($out[$day], $row) : $row;
        }
    }
    if ($fromDay !== '') { foreach ($out as $day => $_r) { if (strcmp((string) $day, $fromDay) < 0) unset($out[$day]); } }
    ksort($out);
    return $out;
}

/** 14 aydan eski aylık dosyaları siler (yeni ay dosyası açılırken bir kez çalışır). */
function popup_stats_prune(): void {
    $keep = date('Y-m', strtotime('first day of -13 months'));
    foreach ((array) glob(POPUP_DIR . '/stats-[0-9][0-9][0-9][0-9]-[0-9][0-9].json') as $f) {
        if (strcmp(substr(basename($f), 6, 7), $keep) < 0) @unlink($f);
    }
}

/* ---------------- YARDIMCILAR ---------------- */
function popup_is_list(array $a): bool {
    $i = 0;
    foreach ($a as $k => $_ignored) { if ($k !== $i++) return false; }
    return true;
}

function popup_merge(array $base, array $over): array {
    foreach ($over as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !popup_is_list($v)) {
            $base[$k] = popup_merge($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

function popup_log(string $msg): void {
    $p = popup_paths()['log'];
    if (@filesize($p) > 262144) { @rename($p, $p . '.old'); }
    @file_put_contents($p, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND | LOCK_EX);
}

function popup_write_atomic(string $path, string $data): bool {
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) return false;
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

function popup_read_json(string $path, $fallback = []) {
    if (!is_file($path)) return $fallback;
    $j = json_decode((string) @file_get_contents($path), true);
    return is_array($j) ? $j : $fallback;
}

/** Gizli ayar dosyasını (public_html dışında) bul */
function popup_secret_file(): string {
    $try = [
        POPUP_DIR . '/../../popup-config.php',
        POPUP_DIR . '/../../../popup-config.php',
        POPUP_DIR . '/../../../../popup-config.php',
        POPUP_DIR . '/../popup-config.php',
    ];
    foreach ($try as $f) { if (is_file($f)) return $f; }
    return '';
}

function popup_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host  = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https://' : 'http://') . $host . '/popup';
}

/* ================= #12  ŞEMA MİGRASYONU ================= */
/**
 * Eski (tek otomatik popup) yapısını yeni autos[] yapısına taşır.
 * Idempotent: birden çok kez çalıştırmak zararsızdır.
 */
function popup_migrate(array $cfg): array {
    if (!isset($cfg['autos']) || !is_array($cfg['autos'])) $cfg['autos'] = [];

    // autos boşsa ve eski alanlar varsa: eski tek otomatik popup'ı taşı
    if (!$cfg['autos']) {
        $a = popup_auto_default();
        $a['id']        = 'auto';
        $a['name']      = 'Otomatik servis popup';
        $a['enabled']   = array_key_exists('auto_enabled', $cfg)  ? (bool) $cfg['auto_enabled'] : true;
        $a['priority']  = (int) ($cfg['auto_priority'] ?? 10);
        $a['theme']     = (string) ($cfg['auto_theme'] ?? '');
        if (isset($cfg['auto_schedule']))  $a['schedule']  = $cfg['auto_schedule'];
        if (isset($cfg['auto_trigger']))   $a['trigger']   = $cfg['auto_trigger'];
        if (isset($cfg['auto_targeting'])) $a['targeting'] = $cfg['auto_targeting'];
        foreach (['count','sort','skip_zero','category_mode','category_manual','skip_categories',
                  'currency','currency_before','decimals','price_multiplier','order_url',
                  'subtitle','badge_template','strip_emoji'] as $k) {
            if (array_key_exists($k, $cfg)) $a[$k] = $cfg[$k];
        }
        $cfg['autos'] = [$a];
    }

    // her otomatik popup'ı şablonla tamamla
    foreach ($cfg['autos'] as $i => $a) {
        if (!is_array($a)) { unset($cfg['autos'][$i]); continue; }
        $cfg['autos'][$i] = popup_merge(popup_auto_default(), $a);
        if (($cfg['autos'][$i]['id'] ?? '') === '') $cfg['autos'][$i]['id'] = 'a' . substr(md5((string) $i . microtime()), 0, 7);
    }
    $cfg['autos'] = array_values($cfg['autos']);

    // her manuel popup'ı şablonla tamamla (segment gibi yeni alanlar için)
    if (!isset($cfg['popups']) || !is_array($cfg['popups'])) $cfg['popups'] = [];
    foreach ($cfg['popups'] as $i => $p) {
        if (!is_array($p)) { unset($cfg['popups'][$i]); continue; }
        $cfg['popups'][$i] = popup_merge(popup_manual_default(), $p);
    }
    $cfg['popups'] = array_values($cfg['popups']);

    $cfg['schema_version'] = POPUP_SCHEMA;
    return $cfg;
}

/** defaults + settings.json + popup-config.php + migrasyon */
function popup_config(): array {
    static $persisted = false;

    $cfg = popup_defaults();
    $sf  = popup_paths()['settings'];
    $raw = popup_read_json($sf, []);
    if ($raw) $cfg = popup_merge($cfg, $raw);

    $secret = popup_secret_file();
    if ($secret !== '') {
        $o = @require $secret;
        if (is_array($o)) $cfg = popup_merge($cfg, $o);
    }

    $needMigrate = ((int) ($raw['schema_version'] ?? 0)) < POPUP_SCHEMA || empty($raw['autos']);
    $cfg = popup_migrate($cfg);

    // varsayılan uç adresleri
    if (($cfg['client']['stats']['url'] ?? '') === '') {
        $cfg['client']['stats']['url'] = popup_base_url() . '/stat.php';
    }
    if (($cfg['client']['coupon']['url'] ?? '') === '') {
        $cfg['client']['coupon']['url'] = popup_base_url() . '/coupon.php';
    }
    if (($cfg['client']['killCheck']['url'] ?? '') === '') {
        $cfg['client']['killCheck']['url'] = popup_base_url() . '/data.php?state=1';
    }

    // migrasyonu bir kez kalıcı yaz (sadece dosya zaten varsa)
    if ($needMigrate && !$persisted && is_file($sf)) {
        $persisted = true;
        $keep = ['schema_version' => POPUP_SCHEMA, 'autos' => $cfg['autos'], 'popups' => $cfg['popups']];
        $new  = popup_merge($raw, $keep);
        // eski tek-auto alanlarını temizle
        foreach (['auto_enabled','auto_priority','auto_theme','auto_schedule','auto_trigger','auto_targeting',
                  'count','sort','skip_zero','category_mode','category_manual','skip_categories',
                  'currency','currency_before','decimals','price_multiplier','order_url',
                  'subtitle','badge_template','strip_emoji',
                  'manual_mode','manual_badge','manual_title','manual_subtitle','manual_services'] as $k) {
            unset($new[$k]);
        }
        if (popup_write_atomic($sf, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))) {
            popup_log('Sema v' . POPUP_SCHEMA . ' migrasyonu yapildi (' . count($cfg['autos']) . ' otomatik, ' . count($cfg['popups']) . ' manuel).');
        }
    }

    return $cfg;
}

/* ================= #9  DENETİM GÜNLÜĞÜ ================= */
function popup_audit(string $action, string $detail = ''): void {
    $f = popup_paths()['audit'];
    $all = popup_read_json($f, []);
    if (!popup_is_list($all)) $all = [];
    array_unshift($all, [
        'ts'     => time(),
        'ip'     => (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'),
        'action' => $action,
        'detail' => mb_substr($detail, 0, 300),
    ]);
    if (count($all) > 200) $all = array_slice($all, 0, 200);
    popup_write_atomic($f, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function popup_audit_list(int $n = 40): array {
    $all = popup_read_json(popup_paths()['audit'], []);
    return popup_is_list($all) ? array_slice($all, 0, $n) : [];
}

/* ================= #8  AYAR YEDEKLEME / GERİ ALMA ================= */
/** Mevcut settings.json'un anlık görüntüsünü al (kayıttan ÖNCE çağrılır) */
function popup_backup_snapshot(string $note = ''): void {
    $sf = popup_paths()['settings'];
    if (!is_file($sf)) return;
    $data = popup_read_json($sf, null);
    if (!is_array($data)) return;

    $f   = popup_paths()['history'];
    $all = popup_read_json($f, []);
    if (!popup_is_list($all)) $all = [];

    // aynı içerik peş peşe yedeklenmesin
    $hash = md5(json_encode($data));
    if (isset($all[0]['hash']) && $all[0]['hash'] === $hash) return;

    array_unshift($all, ['ts' => time(), 'note' => mb_substr($note, 0, 120), 'hash' => $hash, 'data' => $data]);
    if (count($all) > 20) $all = array_slice($all, 0, 20);
    popup_write_atomic($f, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Yedek listesi (içerik olmadan — panelde listelemek için) */
function popup_backup_list(): array {
    $all = popup_read_json(popup_paths()['history'], []);
    if (!popup_is_list($all)) return [];
    $out = [];
    foreach ($all as $b) {
        $d = $b['data'] ?? [];
        $out[] = [
            'ts'     => (int) ($b['ts'] ?? 0),
            'note'   => (string) ($b['note'] ?? ''),
            'autos'  => is_array($d['autos'] ?? null)  ? count($d['autos'])  : 0,
            'popups' => is_array($d['popups'] ?? null) ? count($d['popups']) : 0,
        ];
    }
    return $out;
}

/** Bir yedeği geri yükle */
function popup_backup_restore(int $ts): bool {
    $all = popup_read_json(popup_paths()['history'], []);
    if (!popup_is_list($all)) return false;
    foreach ($all as $b) {
        if ((int) ($b['ts'] ?? 0) === $ts && is_array($b['data'] ?? null)) {
            popup_backup_snapshot('geri alma öncesi');
            $ok = popup_write_atomic(popup_paths()['settings'],
                json_encode($b['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            if ($ok) popup_audit('restore', 'yedek: ' . date('Y-m-d H:i', $ts));
            return $ok;
        }
    }
    return false;
}

/* ================= #7  ACİL DURDURMA ================= */
function popup_kill_get(): array {
    $k = popup_read_json(popup_paths()['kill'], []);
    return ['off' => !empty($k['off']), 'ts' => (int) ($k['ts'] ?? 0), 'note' => (string) ($k['note'] ?? '')];
}

function popup_kill_set(bool $off, string $note = ''): bool {
    $ok = popup_write_atomic(popup_paths()['kill'],
        json_encode(['off' => $off, 'ts' => time(), 'note' => mb_substr($note, 0, 200)], JSON_UNESCAPED_UNICODE));
    if ($ok) popup_audit($off ? 'kill_on' : 'kill_off', $note);
    return $ok;
}

/* ---------------- METİN / FİYAT ---------------- */
function popup_strip_emoji(string $s): string {
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{1F1E6}-\x{1F1FF}\x{2190}-\x{21FF}\x{2300}-\x{27BF}'
                    . '\x{2B00}-\x{2BFF}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}\x{E0000}-\x{E007F}]/u', '', $s);
    return trim(preg_replace('/\s{2,}/u', ' ', $s));
}

function popup_clean_title(string $s, bool $stripEmoji = false): string {
    if ($stripEmoji) $s = popup_strip_emoji($s);
    $s = preg_split('/\s*[|\x{2013}\x{2014}\x{00BB}\x{203A}~>]+\s*/u', $s)[0] ?? $s;
    $s = preg_replace('/\[[^\]]*\]|\([^)]*\)|\{[^}]*\}/u', ' ', $s);
    $s = preg_replace('/^[\s\-\x{2013}\x{2014}:,.\x{00B7}]+|[\s\-\x{2013}\x{2014}:,.\x{00B7}]+$/u', '', $s);
    return trim(preg_replace('/\s{2,}/u', ' ', $s));
}

/** Fiyatı biçimlendir — $a: otomatik popup ayarları */
function popup_price(array $a, $rate): string {
    $v = (float) $rate * (float) $a['price_multiplier'];
    $d = $a['decimals'];
    if ($d === 'auto') { $d = ($v > 0 && $v < 0.01) ? 4 : 2; }
    $n = number_format($v, (int) $d, '.', '');
    return !empty($a['currency_before']) ? $a['currency'] . $n : $n . ' ' . $a['currency'];
}

/* ---------------- API ---------------- */
function popup_api(array $c, array $fields) {
    if (function_exists('curl_init')) {
        $ch = curl_init($c['api_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_TIMEOUT => (int) $c['timeout'], CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'popup-cron/4.0',
        ]);
        $body = curl_exec($ch); $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false) return ['err' => 'cURL: ' . $err];
        if ($code < 200 || $code >= 300) return ['err' => 'API HTTP ' . $code];
        return ['body' => (string) $body];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query($fields), 'timeout' => (int) $c['timeout'],
    ]]);
    $body = @file_get_contents($c['api_url'], false, $ctx);
    if ($body === false) return ['err' => 'API istegi basarisiz (file_get_contents).'];
    return ['body' => $body];
}

/**
 * Servis listesini TEK sefer çeker (tüm otomatik popuplar paylaşır).
 * @return array ['list'=>array] | ['err'=>string]
 */
function popup_fetch_services(array $c, int $cacheAge = 0): array {
    if (trim((string) $c['api_url']) === '' || trim((string) $c['api_key']) === ''
        || strpos((string) $c['api_key'], 'BURAYA') !== false) {
        return ['err' => 'api_url / api_key ayarlanmamis (popup-config.php).'];
    }
    $cf = POPUP_DIR . '/.services-cache.json';   // kök .htaccess dışarıdan erişimi engeller
    if ($cacheAge > 0 && is_file($cf) && (time() - (int) @filemtime($cf)) < $cacheAge) {
        $list = json_decode((string) @file_get_contents($cf), true);
        if (is_array($list) && isset($list[0])) return ['list' => $list, 'cached' => true];
    }
    $r = popup_api($c, ['key' => $c['api_key'], 'action' => 'services']);
    if (isset($r['err'])) return ['err' => $r['err']];

    $list = json_decode($r['body'], true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($list))      return ['err' => 'API JSON dondurmedi: ' . substr($r['body'], 0, 200)];
    if (isset($list['error'])) return ['err' => 'API hatasi: ' . (is_string($list['error']) ? $list['error'] : json_encode($list['error']))];
    if (!$list || !isset($list[0])) return ['err' => 'Servis listesi bos geldi.'];
    popup_write_atomic($cf, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return ['list' => $list];
}

/* ---------------- NORMALİZASYON ---------------- */
function popup_norm_schedule($s): array {
    $d = popup_schedule_default();
    if (!is_array($s)) return $d;
    $hf = (string) ($s['hours']['from'] ?? '');
    $ht = (string) ($s['hours']['to'] ?? '');
    $d['hours']['from'] = preg_match('/^\d{1,2}:\d{2}$/', $hf) ? $hf : '';
    $d['hours']['to']   = preg_match('/^\d{1,2}:\d{2}$/', $ht) ? $ht : '';
    $days = [];
    foreach ((array) ($s['days'] ?? []) as $n) {
        $n = (int) $n;
        if ($n >= 0 && $n <= 6 && !in_array($n, $days, true)) $days[] = $n;
    }
    sort($days);
    $d['days'] = $days;
    $df = (string) ($s['dateFrom'] ?? ''); $dt = (string) ($s['dateTo'] ?? '');
    $d['dateFrom'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $df) ? $df : '';
    $d['dateTo']   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt) ? $dt : '';
    return $d;
}

function popup_norm_trigger($t): array {
    $d = popup_trigger_default();
    if (!is_array($t)) return $d;
    $type = (string) ($t['type'] ?? 'load');
    $d['type'] = in_array($type, ['load', 'exit', 'scroll'], true) ? $type : 'load';
    $d['scrollPercent'] = max(1, min(100, (int) ($t['scrollPercent'] ?? 50)));
    return $d;
}

function popup_norm_targeting($t): array {
    $d = popup_targeting_default();
    if (!is_array($t)) return $d;
    $dev = [];
    foreach ((array) ($t['devices'] ?? []) as $x) {
        $x = (string) $x;
        if (($x === 'mobile' || $x === 'desktop') && !in_array($x, $dev, true)) $dev[] = $x;
    }
    $d['devices'] = $dev;
    $src = [];
    foreach ((array) ($t['sources'] ?? []) as $x) { $x = trim((string) $x); if ($x !== '') $src[] = $x; }
    $d['sources'] = $src;
    return $d;
}

/** Segmenti normalize et. Hiç kısıt yoksa null döner (istemcide hiç kontrol edilmez). */
function popup_norm_segment($s) {
    if (!is_array($s)) return null;
    $d = popup_segment_default();
    $login = (string) ($s['login'] ?? '');
    $d['login'] = in_array($login, ['in', 'out'], true) ? $login : '';
    foreach (['balanceMin','balanceMax','ordersMin','ordersMax'] as $k) {
        $v = $s[$k] ?? '';
        $d[$k] = ($v === '' || $v === null) ? '' : (float) $v;
    }
    $vis = (string) ($s['visitor'] ?? '');
    $d['visitor']  = in_array($vis, ['new', 'returning'], true) ? $vis : '';
    $d['visitMin'] = max(0, (int) ($s['visitMin'] ?? 0));
    $cs = [];
    foreach ((array) ($s['countries'] ?? []) as $x) {
        $x = strtoupper(trim((string) $x));
        if (preg_match('/^[A-Z]{2}$/', $x) && !in_array($x, $cs, true)) $cs[] = $x;
    }
    $d['countries'] = $cs;

    // hiçbir kısıt yoksa null
    $empty = $d['login'] === '' && $d['visitor'] === '' && $d['visitMin'] === 0 && !$d['countries']
          && $d['balanceMin'] === '' && $d['balanceMax'] === '' && $d['ordersMin'] === '' && $d['ordersMax'] === '';
    return $empty ? null : $d;
}

function popup_norm_rules($r) {
    if ($r === null || $r === '' || (is_array($r) && !$r) || !is_array($r)) return null;
    return [
        'perDay'            => max(0, (int) ($r['perDay']            ?? 0)),
        'perSession'        => max(0, (int) ($r['perSession']        ?? 0)),
        'minGapMinutes'     => max(0, (int) ($r['minGapMinutes']     ?? 0)),
        'maxTotal'          => max(0, (int) ($r['maxTotal']          ?? 0)),
        'clickCooldownDays' => max(0, (int) ($r['clickCooldownDays'] ?? 0)),
    ];
}

function popup_norm_pages($p) {
    if (!is_array($p)) return null;
    return [
        'mode'     => (($p['mode'] ?? 'exclude') === 'include') ? 'include' : 'exclude',
        'patterns' => array_values(array_filter(array_map('strval', (array) ($p['patterns'] ?? [])))),
    ];
}

function popup_norm_countdown($v): string {
    $v = trim((string) $v);
    return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? $v : '';
}

/** Her popup'ta ortak olan alanları paylaşılan biçime çevir */
function popup_common_fields(array $x, int $defPriority): array {
    return [
        'priority'  => (int) ($x['priority'] ?? $defPriority),
        'theme'     => (string) ($x['theme'] ?? ''),
        'winter'    => in_array((string) ($x['winter'] ?? ''), ['on', 'off'], true) ? (string) $x['winter'] : '',
        'labels'    => popup_norm_labels($x['labels'] ?? null),
        'schedule'  => popup_norm_schedule($x['schedule']  ?? null),
        'trigger'   => popup_norm_trigger($x['trigger']    ?? null),
        'targeting' => popup_norm_targeting($x['targeting'] ?? null),
        'segment'   => popup_norm_segment($x['segment']    ?? null),
        'rules'     => popup_norm_rules($x['rules']        ?? null),
        'pages'     => popup_norm_pages($x['pages']        ?? null),
    ];
}

/* ================= #10  OTOMATİK POPUP (paylaşılan listeden) ================= */
/**
 * Tek bir otomatik popup'ı hazır servis listesinden kurar.
 * @return array ['ok'=>bool,'msg'=>string,'payload'=>array|null,'categories'=>array]
 */
function popup_build_auto(array $list, array $a, array $c): array {
    $out = ['ok' => false, 'msg' => '', 'payload' => null, 'categories' => []];
    $a = popup_merge(popup_auto_default(), $a);

    $skip = array_map('mb_strtolower', (array) $a['skip_categories']);
    $items = [];
    foreach ($list as $s) {
        if (!is_array($s)) continue;
        $cat  = trim((string) ($s['category'] ?? ''));
        $name = trim((string) ($s['name'] ?? ''));
        $id   = (string) ($s['service'] ?? $s['id'] ?? '');
        $rate = $s['rate'] ?? null;
        if ($cat === '' || $name === '' || $id === '') continue;
        if (!empty($a['skip_zero']) && (float) $rate <= 0) continue;
        $lc = mb_strtolower($cat);
        foreach ($skip as $k) { if ($k !== '' && mb_strpos($lc, $k) !== false) { continue 2; } }
        $items[] = ['id' => $id, 'name' => $name, 'cat' => $cat, 'rate' => $rate];
    }
    if (!$items) { $out['msg'] = 'filtrelerden sonra servis kalmadi'; return $out; }

    $seen = [];
    foreach ($items as $it) { $seen[$it['cat']] = true; if (count($seen) >= 40) break; }
    $out['categories'] = array_keys($seen);

    switch ($a['category_mode']) {
        case 'manual':
            $target = trim((string) $a['category_manual']);
            if ($target === '') { $out['msg'] = "kategori modu 'elle' ama kategori adi bos"; return $out; }
            break;
        case 'newest':
            $best = null; $bestId = -1;
            foreach ($items as $it) {
                $n = (int) preg_replace('/\D/', '', $it['id']);
                if ($n > $bestId) { $bestId = $n; $best = $it['cat']; }
            }
            $target = $best;
            break;
        default:
            $target = $items[0]['cat'];
    }

    // 'manual' modda kısmi eşleşmeye de izin ver (tam ad yazmak zorunda kalmasın)
    $picked = [];
    foreach ($items as $it) { if ($it['cat'] === $target) $picked[] = $it; }
    if (!$picked && $a['category_mode'] === 'manual') {
        $lt = mb_strtolower($target);
        foreach ($items as $it) { if (mb_strpos(mb_strtolower($it['cat']), $lt) !== false) { $picked[] = $it; } }
        if ($picked) $target = $picked[0]['cat'];
    }
    if (!$picked) { $out['msg'] = 'kategori bulunamadi: ' . $target; return $out; }

    if ($a['sort'] === 'cheapest') {
        usort($picked, function ($x, $y) { return (float) $x['rate'] <=> (float) $y['rate']; });
    }
    $picked = array_slice($picked, 0, max(1, (int) $a['count']));

    $badge = !empty($a['strip_emoji']) ? popup_strip_emoji($target) : $target;
    $badge = str_replace('{category}', $badge, $a['badge_template'] !== '' ? $a['badge_template'] : '{category}');
    $title = popup_clean_title($target, !empty($a['strip_emoji']));
    if ($title === '') $title = $badge;

    $services = [];
    foreach ($picked as $it) {
        $services[] = [
            'id'    => $it['id'],
            'name'  => $it['name'],
            'price' => popup_price($a, $it['rate']),
            'r'     => (float) $it['rate'] * (float) ($a['price_multiplier'] ?? 1),
            'url'   => str_replace('{id}', rawurlencode($it['id']), $a['order_url']),
        ];
    }

    $out['payload'] = array_merge([
        'pid'      => (string) $a['id'],
        'kind'     => 'services',
        'updated'  => time(),
        'category' => $target,
        'badge'    => $badge,
        'title'    => $title,
        'subtitle' => str_replace('{category}', $title, $a['subtitle']),
        'services' => $services,
    ], popup_common_fields($a, 10));

    $out['ok']  = true;
    $out['msg'] = $a['id'] . ':' . $target . '(' . count($services) . ')';
    return $out;
}

/* ---------------- MANUEL POPUP ---------------- */
function popup_build_manual(array $m, array $c): ?array {
    $m = popup_merge(popup_manual_default(), $m);
    $title    = trim((string) $m['title']);
    $subtitle = trim((string) $m['subtitle']);
    $btnText  = trim((string) $m['btn_text']);
    $btnUrl   = trim((string) $m['btn_url']);
    if ($title === '' && $subtitle === '' && $btnText === '') return null;

    $srv  = !empty($m['limit_on']);
    $prizes = popup_parse_prizes((string) $m['prizes']);
    if ($srv) { foreach ($prizes as $i => $pr) { $prizes[$i] = [$pr[0], '', 0]; } }   // kodlar embed.js'e GİRMEZ
    $cpn = (trim((string) $m['coupon']) !== '')
        ? ['code' => $srv ? '' : trim((string) $m['coupon']), 'label' => trim((string) $m['coupon_label'])]
        : null;
    if ($cpn && $srv) $cpn['gated'] = true;

    return array_merge([
        'pid'       => (string) $m['id'],
        'kind'      => 'content',
        'srv'       => $srv ? 1 : 0,
        'updated'   => time(),
        'badge'     => trim((string) $m['badge']),
        'skin'      => popup_skin_valid((string) $m['skin']),
        'layout'    => popup_layout_valid((string) $m['layout']),
        'style'     => popup_norm_style($m['style']),
        'prizes'    => $prizes,
        'steps'     => popup_parse_steps((string) $m['steps']),
        'icon'      => trim((string) $m['icon']),
        'items'     => popup_parse_items((string) $m['items']),
        'title'     => $title,
        'subtitle'  => $subtitle,
        'image'     => trim((string) $m['image']),
        'button'    => ($btnText !== '' && $btnUrl !== '') ? ['text' => $btnText, 'url' => $btnUrl] : null,
        'countdown' => popup_norm_countdown($m['countdown']),
        'coupon'    => $cpn,
    ], popup_common_fields($m, 20));
}

/* ---------------- SON BAŞARILI OTOMATİK VERİ (stale-while-error) ---------------- */
function popup_autolast_read(): array { return popup_read_json(popup_paths()['autolast'], []); }

function popup_autolast_write(array $byPid): void {
    popup_write_atomic(popup_paths()['autolast'],
        json_encode($byPid, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/* ================= TÜM POPUPLARI TOPLA ================= */
/**
 * @return array ['ok'=>bool,'msg'=>string,'popups'=>array,'autos'=>array,'categories'=>array,'stale'=>bool]
 */
function popup_assemble(array $c, int $cacheAge = 0): array {
    $popups = []; $notes = []; $cats = []; $autoPayloads = []; $stale = false;

    $activeAutos = [];
    foreach ((array) $c['autos'] as $a) {
        if (is_array($a) && !empty($a['enabled']) && empty($a['archived']) && ($a['id'] ?? '') !== '') $activeAutos[] = $a;
    }

    if ($activeAutos) {
        $fetch = popup_fetch_services($c, $cacheAge);

        if (isset($fetch['list'])) {
            $built = [];
            foreach ($activeAutos as $a) {
                $r = popup_build_auto($fetch['list'], $a, $c);
                if (!$cats && $r['categories']) $cats = $r['categories'];
                if ($r['ok']) {
                    $popups[] = $r['payload'];
                    $autoPayloads[] = $r['payload'];
                    $built[$a['id']] = $r['payload'];
                    $notes[] = $r['msg'];
                } else {
                    $notes[] = 'oto ' . $a['id'] . ' HATA(' . $r['msg'] . ')';
                }
            }
            // son başarılı veriyi sakla
            if ($built) {
                $cache = popup_autolast_read();
                foreach ($built as $pid => $pl) $cache[$pid] = $pl;
                popup_autolast_write($cache);
            }
        } else {
            /* --- API erişilemedi: son başarılı veriyle devam et --- */
            $cache = popup_autolast_read();
            $used  = 0;
            foreach ($activeAutos as $a) {
                $pid = (string) $a['id'];
                if (isset($cache[$pid]) && is_array($cache[$pid])) {
                    $pl = $cache[$pid];
                    // güncel ayarlarla (zamanlama/segment/tetik) tazele, içerik eski kalsın
                    $pl = array_merge($pl, popup_common_fields(popup_merge(popup_auto_default(), $a), 10));
                    $pl['stale'] = true;
                    $popups[] = $pl;
                    $autoPayloads[] = $pl;
                    $used++;
                }
            }
            $stale = $used > 0;
            $notes[] = 'API HATASI (' . $fetch['err'] . ')' . ($used ? " — {$used} otomatik popup son iyi veriyle korundu" : ' — otomatik popup yok');
        }
    } else {
        $notes[] = 'aktif otomatik popup yok';
    }

    // --- manuel popuplar ---
    $mc = 0;
    foreach ((array) $c['popups'] as $m) {
        if (!is_array($m) || empty($m['enabled']) || !empty($m['archived'])) continue;
        $p = popup_build_manual($m, $c);
        if ($p === null || $p['pid'] === '') continue;
        $popups[] = $p; $mc++;
    }
    $notes[] = $mc . ' manuel';

    if (!$popups) {
        return ['ok' => false, 'msg' => 'Yayinlanacak aktif popup yok. (' . implode(' | ', $notes) . ')',
                'popups' => [], 'autos' => [], 'categories' => $cats, 'stale' => $stale];
    }

    usort($popups, function ($x, $y) { return ($x['priority'] ?? 0) <=> ($y['priority'] ?? 0); });

    return ['ok' => true, 'msg' => implode(' | ', $notes), 'popups' => $popups,
            'autos' => $autoPayloads, 'categories' => $cats, 'stale' => $stale];
}

/* ---------------- SÜRÜM TAKİBİ ---------------- */
function popup_version_id(array $p): string {
    $parts = [$p['pid'] ?? '', $p['category'] ?? ($p['title'] ?? '')];
    if (($p['kind'] ?? '') === 'services') {
        foreach ((array) ($p['services'] ?? []) as $s) { $parts[] = $s['id'] . ':' . $s['price']; }
    } else {
        $parts[] = ($p['title'] ?? '') . '|' . ($p['button']['url'] ?? '');
    }
    return substr(md5(implode('#', $parts)), 0, 10);
}

function popup_version_record(string $vid, array $p): void {
    $f = popup_paths()['versions'];
    $all = popup_read_json($f, []);
    $now = time();
    if (!isset($all[$vid])) {
        $all[$vid] = [
            'pid'      => $p['pid'] ?? '',
            'kind'     => $p['kind'] ?? '',
            'category' => $p['category'] ?? '',
            'title'    => $p['title'] ?? '',
            'badge'    => $p['badge'] ?? '',
            'services' => array_map(function ($s) {
                return ['id' => $s['id'], 'name' => $s['name'], 'price' => $s['price']];
            }, (array) ($p['services'] ?? [])),
            'first' => $now, 'last' => $now, 'runs' => 1,
        ];
    } else {
        $all[$vid]['last'] = $now;
        $all[$vid]['runs'] = ((int) ($all[$vid]['runs'] ?? 0)) + 1;
    }
    if (count($all) > 300) {
        uasort($all, function ($x, $y) { return ($y['last'] ?? 0) <=> ($x['last'] ?? 0); });
        $all = array_slice($all, 0, 300, true);
    }
    popup_write_atomic($f, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Şablon JS'ine popup/ayar/renk-şablonu verisini gömer (embed.js ve canlı önizleme ortak kullanır) */
function popup_embed_js(string $tpl, array $popups, array $client): string {
    $enc = function ($v) {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);   // emoji/ə/ş → \\uXXXX (karakter kodlaması sorun çıkarmaz)
        return str_replace(['</', '<!--'], ['<\\/', '<\\u0021--'], $s);
    };
    $js = str_replace('var POPUPS = null;',   'var POPUPS = '   . $enc(array_values($popups)) . ';', $tpl);
    $js = str_replace('var SETTINGS = null;', 'var SETTINGS = ' . $enc($client) . ';', $js);
    $skinCss = [];
    $need = [];   // embed.js'i hafif tut: sadece kullanilan sablonlar gomulur
    foreach ($popups as $pp) {
        if (!empty($pp['skin'])) $need[$pp['skin']] = 1;
        elseif (!empty($pp['layout']) || !empty($pp['style'])) $need['sk01'] = 1;
    }
    foreach (popup_skins() as $k => $v) { if (!isset($need[$k])) continue; unset($v['t'], $v['n']); $skinCss[$k] = $v; }
    $js = str_replace('var SKINS = null;', 'var SKINS = ' . $enc($skinCss) . ';', $js);
    return popup_js_ascii($js);
}

/* ---------------- YAYINLA ---------------- */
function popup_publish(array $c, array $popups, array $autos): array {
    $p = popup_paths();

    foreach ($popups as &$pp) {
        $pp['v'] = popup_version_id($pp);
        popup_version_record($pp['v'], $pp);
    }
    unset($pp);

    // services.json = ilk otomatik popup (geriye dönük uyum / data.php)
    $svcPayload = $autos ? $autos[0] : $popups[0];
    $json = json_encode($svcPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) return ['ok' => false, 'msg' => 'JSON olusturulamadi'];
    if (!popup_write_atomic($p['output'], $json)) return ['ok' => false, 'msg' => 'services.json yazilamadi (klasor izni 755 mi?)'];

    if (!is_file($p['template'])) return ['ok' => false, 'msg' => 'popup-template.js bulunamadi'];
    $tpl = (string) file_get_contents($p['template']);
    if (strpos($tpl, 'var POPUPS = null;') === false || strpos($tpl, 'var SETTINGS = null;') === false) {
        return ['ok' => false, 'msg' => 'popup-template.js eski surum (POPUPS/SETTINGS satiri yok)'];
    }

    $client = $c['client'];
    $client['enabled'] = !empty($c['enabled']);
    $client['winter'] = popup_winter_norm($c['winter'] ?? []);
    $js = popup_embed_js($tpl, $popups, $client);
    $js = "/* Otomatik uretildi: " . date('Y-m-d H:i:s') . "  - elle duzenlemeyin. */\n" . $js;

    if (!popup_write_atomic($p['embed'], $js)) return ['ok' => false, 'msg' => 'embed.js yazilamadi'];
    return ['ok' => true, 'msg' => count($popups) . ' popup yayinda'];
}

/** Tek adımda: ayarları al, popupları topla, dosyaları yaz */
/** Gösterilecek popup yokken embed.js'i BOŞALT (yoksa kapatılan popup sitede görünmeye devam eder) */
function popup_publish_empty(array $c, string $why): bool {
    $p = popup_paths();
    if (!is_file($p['template'])) return false;
    $client = $c['client']; $client['enabled'] = false;
    $js = popup_embed_js((string) file_get_contents($p['template']), [], $client);
    $js = "/* Otomatik uretildi: " . date('Y-m-d H:i:s') . "  - elle duzenlemeyin. */\n" . $js;
    $ok = popup_write_atomic($p['embed'], $js);
    popup_log(($ok ? 'OK — ' : 'HATA — ') . 'embed.js bosaltildi: ' . $why);
    return $ok;
}

/**
 * @param int $cacheAge >0 ise: servis listesi bu kadar saniyeden yeniyse API'ye tekrar gidilmez
 *                      (panelde kaydet/aç-kapat hızlı olsun). Cron ve "Şimdi güncelle" her zaman taze çeker.
 */
function popup_run(int $cacheAge = 0): array {
    $c = popup_config();

    if (empty($c['enabled'])) {
        popup_log('Ana salter kapali, guncelleme yapilmadi.');
        $ok = popup_publish_empty($c, 'ana salter kapali');
        return ['ok' => false, 'msg' => 'Popup ana salteri kapali' . ($ok ? ' (embed.js boşaltıldı, sitede popup görünmez).' : '.'), 'categories' => []];
    }

    $a = popup_assemble($c, $cacheAge);
    if (!$a['ok']) {
        popup_log('HATA: ' . $a['msg']);
        if (empty($a['popups']) && popup_publish_empty($c, $a['msg'])) {
            return ['ok' => true, 'msg' => 'Yayında aktif popup yok, embed.js boşaltıldı. (' . $a['msg'] . ')', 'categories' => $a['categories']];
        }
        return ['ok' => false, 'msg' => $a['msg'], 'categories' => $a['categories']];
    }
    $pub = popup_publish($c, $a['popups'], $a['autos']);
    if (!$pub['ok']) {
        popup_log('HATA: ' . $pub['msg']);
        return ['ok' => false, 'msg' => $pub['msg'], 'categories' => $a['categories']];
    }
    popup_log(($a['stale'] ? 'UYARI(eski veri) — ' : 'OK — ') . $a['msg'] . ' | ' . $pub['msg']);
    return ['ok' => true, 'msg' => $a['msg'] . ' | ' . $pub['msg'], 'stale' => $a['stale'],
            'popups' => $a['popups'], 'autos' => $a['autos'], 'categories' => $a['categories']];
}

/* ---------------- AYARLARI KAYDET ---------------- */
/** settings.json'a yazılabilecek alanlar (şifre/anahtar asla buraya girmez) */
function popup_settings_save(array $new, string $auditNote = ''): bool {
    $allow = ['schema_version', 'enabled', 'autos', 'popups', 'client', 'mytpls', 'winter'];
    $clean = [];
    foreach ($allow as $k) { if (array_key_exists($k, $new)) $clean[$k] = $new[$k]; }
    $clean['schema_version'] = POPUP_SCHEMA;

    // kayıttan önce yedek al (#8)
    popup_backup_snapshot($auditNote);

    $sf = popup_paths()['settings'];
    $existing = popup_read_json($sf, []);
    $merged   = popup_merge($existing, $clean);

    $ok = popup_write_atomic($sf,
        json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    if ($ok && $auditNote !== '') popup_audit('save', $auditNote);
    return $ok;
}


/* ---------------- BOT FİLTRESİ / KUPON YARDIMCILARI ---------------- */
function popup_is_bot_ua(string $ua): bool {
    if ($ua === '') return true;
    return (bool) preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headless|lighthouse|pagespeed|gtmetrix|phantom|selenium|puppeteer|playwright|python-requests|curl\/|wget|httpclient|monitor|uptime|archive|preview/i', $ua);
}
/** Yeni, benzersiz popup id */
function popup_new_id(): string { return 'p' . substr(md5(uniqid('', true)), 0, 7); }

/** JS içindeki ASCII dışı karakterleri \uXXXX yap: sunucu/sayfa karakter kodlaması ne olursa olsun emoji ve ə,ş,ı bozulmaz. */
function popup_js_ascii(string $js): string {
    return preg_replace_callback('/[^\x00-\x7F]/u', function ($m) {
        $cp = mb_ord($m[0], 'UTF-8');
        if ($cp > 0xFFFF) { $cp -= 0x10000; return sprintf('\\u%04x\\u%04x', 0xD800 + ($cp >> 10), 0xDC00 + ($cp & 0x3FF)); }
        return sprintf('\\u%04x', $cp);
    }, $js) ?? $js;
}
