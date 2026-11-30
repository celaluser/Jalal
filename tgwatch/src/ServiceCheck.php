<?php
declare(strict_types=1);

namespace TgWatch;

/**
 * Panele yazılmadan önce ad ve açıklama kontrolü (AutoPublish kullanır).
 *
 * 1) Kurallar (AI'sız, kesin):
 *    - Adda kaynakta olmayan sayı (uydurma) var mı; garanti günü korunmuş mu
 *    - Garanti anlamı: kaynak "No/Non/Not Refill, Refill: No, Refill ❌" iken çeviri "Qarantili" demiş mi (anlam tersine döner)
 *    - Servisin gerçek ayarı: adda "Qarantili" ama refill kapalı / "Qarantisiz" ama refill açık / gün sayısı ayardan farklı
 *    - Türkçe ya da çevrilmeden kalmış İngilizce kelime, boş ya da çok uzun ad
 *    - Açıklama: boş, 3000 karakteri aşıyor, Min/Maks satırı yok, adla çelişen bilgi (DescLearn::check)
 * 2) AI hakemi (DeepSeek, isteğe bağlı): aslı ile çeviriyi karşılaştırıp 1–5 puan ve kısa not.
 * Kural sorunu ya da düşük puan → "şüpheli": otomatik yazılmaz, sahibe sorulur.
 */
final class ServiceCheck
{
    /** Kaynakta garantinin OLMADIĞINI söyleyen yazılışlar. */
    private const NO_REFILL = '/(?<![\p{L}])(?:no|non|not)[\s\-]*(?:refill|guarantee)|without[\s\-]+(?:refill|guarantee)|refill\s*[:=]?\s*(?:no|none|false|off|❌|✖|✗)(?![\p{L}])|refill\s+not\s+available|(?:refill|guarantee)\s*[:=]?\s*0\s*days?/iu';
    /** Çeviride kalmaması gereken Türkçe kelimeler (Azerice karşılıkları var). */
    private const TURKISH = '/(?<![\p{L}])(takipçi|beğeni|izlenme|yorum|garantili|garantisiz|telafi\w*|hızlı|kaliteli|abone|görüntülenme)(?![\p{L}])/iu';
    public const MIN_SCORE = 4;

    /** Addaki garanti: ['kind' => days|lifetime|none|yes|null, 'days' => ?int]. */
    public static function guaranteeOf(string $text): array
    {
        $t = mb_strtolower($text);
        if (preg_match(self::NO_REFILL, $t) || preg_match('/qarantisiz|zəmanətsiz|garantisiz|telafisiz/u', $t)) {
            return ['kind' => 'none', 'days' => null];
        }
        if (preg_match('/ömürlük|lifetime|life\s*time|ömür\s*boyu/u', $t)) {
            return ['kind' => 'lifetime', 'days' => null];
        }
        if (preg_match('/(\d+)\s*(?:gün|gun|days?|d)\b[^|]{0,12}?(?:qarant|zəmanət|refill|guarantee|garanti|telafi)/u', $t, $m)
            || preg_match('/(?:qarant\w*|zəmanət\w*|refill|guarantee[d]?|garanti\w*)\D{0,12}?(\d+)\s*(?:gün|gun|days?|d)\b/u', $t, $m)
            || preg_match('/(?<![\p{L}])a?r(\d{1,3})(?![\p{L}\d])/u', $t, $m)) { // R30 / AR30 kısaltması
            return ['kind' => 'days', 'days' => (int)$m[1]];
        }
        if (preg_match('/qarantili|refill|guarantee/u', $t)) {
            return ['kind' => 'yes', 'days' => null];
        }
        return ['kind' => null, 'days' => null];
    }

    /** Sayılar (5K = 5000; 1.5M = 1500000). @return list<int|float> */
    private static function numbers(string $s): array
    {
        preg_match_all('/(?<![\p{L}\d])(\d+(?:[.,]\d+)?)\s?([KkMm])?(?![\p{L}])/u', $s, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $v = (float)str_replace(',', '.', $x[1]);
            $v *= ['k' => 1000, 'm' => 1000000][strtolower($x[2] ?? '')] ?? 1;
            $out[] = $v;
        }
        return $out;
    }

    /**
     * Ad kontrolü.
     * @param array{refill?:?bool,refill_days?:?int,unknown?:list<string>} $svc servisin gerçek ayarı (panel/sağlayıcı) ve çeviride bilinmeyen kelimeler
     * @return list<string> sorunlar (boşsa temiz)
     */
    public static function name(string $src, string $az, array $svc = []): array
    {
        $out = [];
        $az = trim($az);
        if ($az === '') {
            return ['Ad boş'];
        }
        if (mb_strlen($az) > 1000) {
            $out[] = 'Ad 1000 karakterden uzun';
        }
        $srcNums = self::numbers($src);
        foreach (self::numbers($az) as $n) {
            if (!in_array($n, $srcNums, false)) {
                $out[] = 'Adda kaynakta olmayan sayı: ' . (floor($n) == $n ? (string)(int)$n : (string)$n);
                break;
            }
        }
        $gs = self::guaranteeOf($src);
        $ga = self::guaranteeOf($az);
        if ($gs['kind'] === 'none' && in_array($ga['kind'], ['days', 'lifetime', 'yes'], true)) {
            $out[] = 'Anlam tersine dönmüş: kaynak garantisiz diyor, çeviri "Qarantili"';
        } elseif (in_array($gs['kind'], ['days', 'lifetime', 'yes'], true) && $ga['kind'] === 'none') {
            $out[] = 'Anlam tersine dönmüş: kaynak garantili diyor, çeviri "Qarantisiz"';
        } elseif ($gs['kind'] === 'days' && $ga['kind'] === 'days' && $gs['days'] !== $ga['days']) {
            $out[] = "Garanti günü değişmiş: kaynak {$gs['days']}, çeviri {$ga['days']}";
        }
        if (array_key_exists('refill', $svc) && $svc['refill'] !== null) {
            if (!$svc['refill'] && in_array($ga['kind'], ['days', 'lifetime', 'yes'], true)) {
                $out[] = 'Adda qarantiya var, ama servisin ayarında refill kapalı';
            } elseif ($svc['refill'] && $ga['kind'] === 'none') {
                $out[] = 'Adda "Qarantisiz" yazıyor, ama servisin ayarında refill açık';
            }
        }
        if (!empty($svc['refill_days']) && $ga['kind'] === 'days' && (int)$svc['refill_days'] !== $ga['days']) {
            $out[] = "Adda {$ga['days']} gün qarantiya, ama servisin ayarında {$svc['refill_days']} gün";
        }
        if (preg_match(self::TURKISH, $az, $m)) {
            $out[] = 'Türkçe kelime kalmış: ' . $m[1];
        }
        if (!empty($svc['unknown'])) {
            $out[] = 'Çevrilmeden kalan: ' . implode(', ', array_slice($svc['unknown'], 0, 5));
        }
        return array_values(array_unique($out));
    }

    /** Açıklama kontrolü. @return list<string> */
    public static function description(string $desc, string $nameAz, array $svc = []): array
    {
        $desc = trim($desc);
        if ($desc === '') {
            return ['Açıklama boş'];
        }
        $out = [];
        if (mb_strlen($desc) > 3000) {
            $out[] = 'Açıklama 3000 karakterden uzun';
        }
        if (!DescGen::hasMinMax($desc)) {
            $out[] = 'Açıklamada Min/Maks satırı yok';
        }
        $lines = preg_split('/\R/u', $desc) ?: [];
        foreach (DescLearn::check(DescLearn::facts(DescLearn::lower($nameAz), $svc), $lines, $nameAz) as $c) {
            if (($c['kind'] ?? '') === 'conflict') {
                $out[] = 'Açıklama adla çelişiyor: ' . $c['msg'];
            }
        }
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------ AI hakemi

    /**
     * DeepSeek ile puanlama. Anahtar yoksa ya da hata olursa boş döner (kurallar yine geçerli).
     * @param list<array{id:int,src:string,az:string,desc:string}> $items
     * @return array<int,array{score:int,note:string}>
     */
    public static function aiReview(Db $db, array $config, array $items): array
    {
        $dt = new DescTranslator($db, $config);
        $key = $dt->deepseekKey();
        if ($key === '' || !$items) {
            return [];
        }
        $system = "Sən SMM panelində xidmət adlarının Azərbaycan dilinə tərcüməsini yoxlayan redaktorsan.\n"
            . "Hər element üçün: \"src\" — provayderin ingiliscə adı, \"az\" — tərcümə, \"desc\" — Azərbaycanca açıqlama.\n"
            . "Yoxla: məna eynidirmi (qarantiya/refill, azalma/drop, sürət, başlama, maks, keyfiyyət, platforma), heç nə əlavə edilməyib/atılmayıb, rəqəmlər eynidir, "
            . "\"No/Non Refill\" → \"Qarantisiz\" olmalıdır (\"Qarantili\" yox), Türk dili sözləri yoxdur, dil təbiidir; açıqlama adla ziddiyyət təşkil etmir.\n"
            . "Bal: 5 = qüsursuz, 4 = yaxşı (kiçik üslub), 3 = şübhəli, 2 = səhv məna, 1 = tamamilə səhv.\n"
            . "Yalnız JSON qaytar: {\"items\":[{\"id\":1,\"score\":5,\"note\":\"qısa səbəb (türk dilində, 12 sözə qədər)\"}]}";
        $out = [];
        foreach (array_chunk($items, 20) as $chunk) {
            $payload = array_map(static fn($i) => ['id' => (int)$i['id'], 'src' => mb_substr((string)$i['src'], 0, 300), 'az' => mb_substr((string)$i['az'], 0, 300), 'desc' => mb_substr((string)$i['desc'], 0, 1200)], $chunk);
            $body = ['model' => $dt->deepseekModel(), 'temperature' => 0, 'response_format' => ['type' => 'json_object'], 'stream' => false,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => json_encode(['items' => $payload], JSON_UNESCAPED_UNICODE)]]];
            try {
                $r = Http::postJson('https://api.deepseek.com/chat/completions', $body, ['Authorization: Bearer ' . $key], 60);
                if ($r['error'] !== '' || (int)$r['status'] !== 200) {
                    throw new \RuntimeException($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']);
                }
                $d = json_decode($r['body'], true);
                $text = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim((string)($d['choices'][0]['message']['content'] ?? ''))) ?? '';
                $j = json_decode($text, true);
                foreach ((array)($j['items'] ?? []) as $x) {
                    if (is_array($x) && isset($x['id'], $x['score'])) {
                        $out[(int)$x['id']] = ['score' => max(1, min(5, (int)$x['score'])), 'note' => mb_substr(trim((string)($x['note'] ?? '')), 0, 160)];
                    }
                }
            } catch (\Throwable $e) {
                $db->log('warn', 'bot', 'AI kontrolü yapılamadı: ' . $e->getMessage());
            }
        }
        return $out;
    }
}
