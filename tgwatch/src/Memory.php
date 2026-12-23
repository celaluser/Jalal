<?php
declare(strict_types=1);

namespace TgWatch;

/**
 * Çeviri bankası (translation memory).
 *
 * - tm: tam ad çiftleri (kind = service | category). status ok = kullanılır, review = onay bekler, rejected = yok sayılır.
 * - tm_segments: " | " ile bölünmüş parça çiftleri. Sayılar şablona çevrilir:
 *   "30 Days Refill" ↔ "30 Gün Qarantili" öğrenilince "#0 days refill" → "#0 Gün Qarantili" olur,
 *   böylece "60 Days Refill" de bankadan çevrilir.
 * Kaynak önceliği: manual (elle) > approved (onaylanan iş) > confirmed (onaylanan eşleşme) > import (otomatik eşleşme).
 */
final class Memory
{
    public const ORIGIN_RANK = ['manual' => 4, 'approved' => 3, 'panel' => 3, 'confirmed' => 2, 'import' => 1];
    private const NUM = '/(?<![\p{L}\p{N}#])\d+(?:[.,]\d+)?\s?[KkMm]?(?![\p{L}\p{N}])/u';

    /** @var array<string,string>|null en_norm => az (en iyi oy) */
    private ?array $segments = null;

    public function __construct(private Db $db)
    {
    }

    /*
     * Anlam denetimi. Parça eşleşmesi " | " sırasıyla öğrenilir; Azerice adda bir parça silinmiş ya da yer değiştirmişse
     * "No Refill" ↔ "Sürətli 🚀", "Day 10K 🚀" ↔ "🚀" gibi kaymış çiftler oluşur. Bunlar öğrenilmez ve kullanılmaz.
     */
    private const REFILL_NEG_EN = '/(?<![\p{L}])(?:no|non|without|zero)[\s\-]*(?:refill|refil|guarantee[d]?|garanti)(?![\p{L}])|refill\s*:\s*(?:no|none)(?![\p{L}])|(?<![\p{L}])nr(?![\p{L}])|garantisiz|telafisiz/iu';
    private const REFILL_EN = '/refill|refil|guarantee|garanti|telafi|♻|(?<![\p{L}\p{N}])r\d+(?![\p{L}\p{N}])/iu';
    private const REFILL_NEG_AZ = '/qarantisiz|zəmanətsiz|garantisiz/iu';
    private const REFILL_AZ = '/qaranti|zəmanət|garanti|♻|bərpa/iu';
    private const REFILL_WORD_EN = '/refill|refil|guarantee|garanti|telafi|(?<![\p{L}\p{N}])r\d+(?![\p{L}\p{N}])/iu';
    private const REFILL_WORD_AZ = '/qaranti|zəmanət|garanti/iu';
    private const DROP_EN = '/drop|düş/iu';
    private const DROP_AZ = '/azal|düş/iu';
    private const CANCEL_EN = '/cancel|iptal/iu';
    private const CANCEL_AZ = '/ləğv|iptal/iu';
    private const SLOW_EN = '/slow|yavaş/iu';
    private const SLOW_AZ = '/yavaş/iu';

    /** Qaranti durumu: 'neg' (qarantisiz), 'pos' (qarantili), '' (söz yok). */
    private static function refillState(string $s, string $neg, string $pos): string
    {
        $rest = preg_replace($neg, ' ', $s) ?? $s;
        $isNeg = $rest !== $s;
        $isPos = (bool)preg_match($pos, $rest);
        if ($isNeg && !$isPos) {
            return 'neg';
        }
        if ($isPos && !$isNeg) {
            return 'pos';
        }
        return $isNeg ? 'mix' : '';
    }

    /** Tam ad için: Azerice ad İngilizcenin tersini söylüyor mu ("No Refill" → "Qarantili" ya da tersi). */
    public static function contradicts(string $en, string $az): bool
    {
        $e = self::refillState($en, self::REFILL_NEG_EN, self::REFILL_EN);
        $a = self::refillState($az, self::REFILL_NEG_AZ, self::REFILL_AZ);
        return ($e === 'neg' && $a === 'pos') || ($e === 'pos' && $a === 'neg');
    }

    /** Tam ad için: İngilizcede qaranti sözü var ama Azericede yalnız "♻️" kalmış ya da hiç yok ("30 Days Refill" → "30 Gün ♻️"). */
    public static function dropsRefillWord(string $en, string $az): bool
    {
        if (self::refillState($en, self::REFILL_NEG_EN, self::REFILL_EN) !== 'pos' || !preg_match(self::REFILL_WORD_EN, $en)) {
            return false;
        }
        return !preg_match(self::REFILL_WORD_AZ, $az) && !(preg_match('/bərpa/iu', $az) && preg_match('/button|btn/iu', $en));
    }

    /** Parça çifti aynı şeyi mi anlatıyor: sayılar aynı, qaranti/azalma/ləğv/yavaş anlamı iki tarafta da aynı. */
    public static function segmentFits(string $en, string $az): bool
    {
        $nums = static function (string $s): array {
            preg_match_all('/#\d+/u', $s, $ph);
            preg_match_all('/\d+/u', preg_replace('/#\d+/u', ' ', $s) ?? $s, $n);
            $a = $ph[0];
            sort($a);
            $b = $n[0];
            sort($b);
            return [$a, $b];
        };
        if ($nums($en) !== $nums($az)) {
            return false;
        }
        $re = self::refillState($en, self::REFILL_NEG_EN, self::REFILL_EN);
        $ra = self::refillState($az, self::REFILL_NEG_AZ, self::REFILL_AZ);
        if ($re !== $ra) {
            // Tek istisna: qaranti sözü Azericede bilerek atılmış ve parça başka ortak kelimeyle bağlı
            // ("Instagram Garantili Takipçi" ↔ "Instagram İzləyici"). "No Refill" ↔ "Sürətli 🚀" bağlı değil.
            $words = static fn(string $s): array => array_flip(preg_split('/[^\p{L}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if (!($re === 'pos' && $ra === '' && array_intersect_key($words($en), $words($az)))) {
                return false;
            }
        }
        // İngilizcede qaranti SÖZÜ varsa Azericede de söz olmalı; tek başına "♻️" yetmez ("30 Days Refill ♻️" ↔ "30 Gün ♻️").
        // "Bərpa Butonu" yalnızca İngilizcede "Button" varsa qaranti sözü sayılır ("Lifetime Refill" ↔ "Ömürlük Bərpa Butonu Aktif" değil).
        if ($re === 'pos' && $ra === 'pos' && preg_match(self::REFILL_WORD_EN, $en)) {
            $azWord = (bool)preg_match(self::REFILL_WORD_AZ, $az) || (preg_match('/bərpa/iu', $az) && preg_match('/button|btn/iu', $en));
            if (!$azWord) {
                return false;
            }
        }
        if ((bool)preg_match(self::DROP_EN, $en) !== (bool)preg_match(self::DROP_AZ, $az)) {
            return false;
        }
        if ((bool)preg_match(self::SLOW_EN, $en) !== (bool)preg_match(self::SLOW_AZ, $az)) {
            return false; // "Superinstant" ↔ "Çox Yavaş"
        }
        return (bool)preg_match(self::CANCEL_EN, $en) === (bool)preg_match(self::CANCEL_AZ, $az);
    }

    public static function norm(string $s): string
    {
        $s = Normalizer::text($s);
        $s = preg_replace('/\s*\|\s*/u', ' | ', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return mb_strtolower(trim($s, " \t|"));
    }

    public static function splitSegments(string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\s*\|\s*/u', Normalizer::text($s)) ?: []), static fn($x) => $x !== ''));
    }

    private static function numKey(string $n): string
    {
        return strtoupper(str_replace([' ', ','], ['', '.'], $n));
    }

    /**
     * Sayıları #0, #1… ile değiştirir.
     * @return array{0:string,1:list<string>} [şablon, sayılar]
     */
    public static function template(string $s): array
    {
        $nums = [];
        $t = preg_replace_callback(self::NUM, static function (array $m) use (&$nums): string {
            $nums[] = trim($m[0]);
            return '#' . (count($nums) - 1);
        }, $s) ?? $s;
        return [$t, $nums];
    }

    /**
     * Çiftin şablonlarını üretir. AZ tarafında EN'de olmayan bir sayı varsa şablon yapılmaz (düz kayıt).
     * @return array{0:string,1:string} [en_şablon_norm, az_şablon]
     */
    public static function templatePair(string $en, string $az): array
    {
        [$enT, $enNums] = self::template($en);
        $keys = array_map([self::class, 'numKey'], $enNums);
        $ok = true;
        $used = [];
        $azT = preg_replace_callback(self::NUM, static function (array $m) use ($keys, &$used, &$ok): string {
            $k = self::numKey(trim($m[0]));
            foreach ($keys as $i => $kk) {
                if ($kk === $k && !isset($used[$i])) {
                    $used[$i] = true;
                    return '#' . $i;
                }
            }
            $ok = false;
            return $m[0];
        }, $az) ?? $az;
        if (!$ok || count($used) !== count($keys)) {
            return [self::norm($en), trim($az)];
        }
        return [self::norm($enT), trim($azT)];
    }

    // ------------------------------------------------------------ öğrenme

    /** Tam ad çiftini ekler/günceller ve parçalarını öğrenir. */
    public function learn(string $kind, string $en, string $az, string $origin, array $meta = []): void
    {
        $en = trim(Normalizer::text($en));
        $az = trim($az);
        if ($en === '' || $az === '') {
            return;
        }
        $status = $meta['status'] ?? 'ok';
        $this->db->run(
            'INSERT INTO tm(kind, en_norm, en, az, origin, status, score, provider_source, provider_service, own_service, updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(kind, en_norm, az) DO UPDATE SET
               origin = CASE WHEN excluded.status = \'ok\' AND tm.status != \'ok\' THEN excluded.origin ELSE tm.origin END,
               status = CASE WHEN tm.status = \'rejected\' THEN tm.status WHEN excluded.status = \'ok\' THEN \'ok\' ELSE tm.status END,
               updated_at = excluded.updated_at',
            [$kind, self::norm($en), $en, $az, $origin, $status, (float)($meta['score'] ?? 1), $meta['provider_source'] ?? null, $meta['provider_service'] ?? null, $meta['own_service'] ?? null, time()]
        );
        // Daha yüksek öncelikli kaynak gelirse yükselt.
        $this->db->run('UPDATE tm SET origin = ? WHERE kind = ? AND en_norm = ? AND az = ? AND status = \'ok\' AND ? > (CASE origin WHEN \'manual\' THEN 4 WHEN \'approved\' THEN 3 WHEN \'panel\' THEN 3 WHEN \'confirmed\' THEN 2 ELSE 1 END)',
            [$origin, $kind, self::norm($en), $az, self::ORIGIN_RANK[$origin] ?? 1]);
        if ($kind === 'service' && $status === 'ok') {
            $this->learnSegments($en, $az, (float)(self::ORIGIN_RANK[$origin] ?? 1));
        }
    }

    /** Parça sayıları eşitse parçaları sırayla eşler; ortak baş/son kelimeleri (marka, emoji) ayırıp çekirdeği de öğrenir. */
    public function learnSegments(string $en, string $az, float $weight = 1.0): int
    {
        $es = self::splitSegments($en);
        $as = self::splitSegments($az);
        if (count($es) !== count($as) || !$es) {
            return 0;
        }
        $n = 0;
        foreach ($es as $i => $e) {
            foreach (self::variants($e, $as[$i]) as [$ve, $va]) {
                [$te, $ta] = self::templatePair($ve, $va);
                if ($te === '' || $ta === '' || $te === mb_strtolower($ta)) {
                    continue; // değişmeyen parça (ör. "♻️") öğrenmeye değmez
                }
                if (!self::segmentFits($te, $ta)) {
                    continue; // kaymış çift: "No Refill" ↔ "Sürətli 🚀"
                }
                $this->db->run('INSERT INTO tm_segments(en_norm, az, n) VALUES(?,?,?) ON CONFLICT(en_norm, az) DO UPDATE SET n = n + excluded.n', [$te, $ta, $weight]);
                $n++;
            }
        }
        $this->segments = null;
        return $n;
    }

    /** Parçanın kendisi + ortak baş/son kelimeleri atılmış çekirdeği. */
    private static function variants(string $en, string $az): array
    {
        $out = [[$en, $az]];
        $et = preg_split('/\s+/u', $en) ?: [];
        $at = preg_split('/\s+/u', $az) ?: [];
        $lead = 0;
        while ($lead < count($et) - 1 && $lead < count($at) - 1 && mb_strtolower($et[$lead]) === mb_strtolower($at[$lead])) {
            $lead++;
        }
        $trail = 0;
        while ($trail < count($et) - $lead - 1 && $trail < count($at) - $lead - 1
            && mb_strtolower($et[count($et) - 1 - $trail]) === mb_strtolower($at[count($at) - 1 - $trail])) {
            $trail++;
        }
        if ($lead + $trail > 0) {
            $ce = implode(' ', array_slice($et, $lead, count($et) - $lead - $trail));
            $ca = implode(' ', array_slice($at, $lead, count($at) - $lead - $trail));
            if ($ce !== '' && $ca !== '') {
                $out[] = [$ce, $ca];
            }
        }
        return $out;
    }

    /** Parça tablosunu bankadaki onaylı çiftlerden baştan kurar (silme/düzeltme sonrası). */
    public function rebuildSegments(): int
    {
        $this->db->run('DELETE FROM tm_segments');
        $n = 0;
        $this->db->tx(function () use (&$n): void {
            foreach ($this->db->all("SELECT en, az, origin FROM tm WHERE kind = 'service' AND status = 'ok'") as $r) {
                $n += $this->learnSegments($r['en'], $r['az'], (float)(self::ORIGIN_RANK[$r['origin']] ?? 1));
            }
        });
        $this->segments = null;
        return $n;
    }

    /** Tam kelime/ifade kalıbı (harf/rakam komşusu olmayan; ifadede boşluk sayısı önemsiz; büyük/küçük harf fark etmez). */
    public static function wordRegex(string $w): string
    {
        $parts = array_map(static fn(string $x): string => preg_quote($x, '/'), preg_split('/\s+/u', trim($w)) ?: []);
        return '/(?<![\p{L}\p{N}])' . implode('\s+', $parts) . '(?![\p{L}\p{N}])/iu';
    }

    /**
     * Bankada bir kelimenin karşılığını değiştirir: kaynağında $en geçen VE Azericesinde eski karşılıklardan ($olds) biri
     * geçen kayıtlarda eski karşılık $new olur ($new boşsa kelime silinir); sonra parçalar baştan kurulur.
     * Eski karşılık geçmeyen kayıtlara dokunulmaz. Adlar (service, category) ve açıklamalar (desc) birlikte düzeltilir.
     * @param list<string> $olds ör. sözlükteki eski karşılık ve kelimenin çevrilmemiş hâli
     * @param list<array>|null $undo verilirse değişen kayıtların eski hâli buraya eklenir (geri alma için)
     * @return array{names:int, desc:int} düzeltilen kayıt sayıları
     */
    public function replaceWord(string $en, array $olds, string $new, ?array &$undo = null): array
    {
        $en = trim($en);
        $new = trim($new);
        $olds = array_values(array_unique(array_filter(array_map('trim', $olds), static fn(string $o): bool => $o !== '' && mb_strtolower($o) !== mb_strtolower($new))));
        $n = ['names' => 0, 'desc' => 0];
        if ($en === '' || !$olds) {
            return $n;
        }
        usort($olds, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a)); // uzun ifade önce
        $enRe = self::wordRegex($en);
        $oldRes = array_map([self::class, 'wordRegex'], $olds);
        $this->db->tx(function () use ($enRe, $oldRes, $new, &$n, &$undo): void {
            foreach ($this->db->all("SELECT * FROM tm WHERE kind IN ('service', 'category', 'desc') AND status != 'rejected'") as $r) {
                if (!preg_match($enRe, $r['en']) && !preg_match($enRe, $r['en_norm'])) {
                    continue;
                }
                $az = $r['az'];
                foreach ($oldRes as $re) {
                    $az = preg_replace_callback($re, static fn(): string => $new, $az) ?? $az;
                }
                if ($az === $r['az']) {
                    continue;
                }
                if ($new === '') {
                    $az = self::tidyAfterRemoval($az);
                }
                if (trim($az) === '') {
                    continue; // ad yalnız bu kelimeden ibaretmiş: boş bırakılmaz
                }
                // Düzeltilmiş hâli zaten kayıtlıysa (aynı kaynak + aynı Azerice) eskisi silinir.
                $dupe = $this->db->one('SELECT id FROM tm WHERE kind = ? AND en_norm = ? AND az = ? AND id != ?', [$r['kind'], $r['en_norm'], $az, $r['id']]);
                if ($undo !== null) {
                    $undo[] = $dupe ? ['del' => $r] : ['id' => (int)$r['id'], 'az' => $r['az'], 'updated_at' => (int)$r['updated_at']];
                }
                if ($dupe) {
                    $this->db->run('DELETE FROM tm WHERE id = ?', [$r['id']]);
                } else {
                    $this->db->run('UPDATE tm SET az = ?, updated_at = ? WHERE id = ?', [$az, time(), $r['id']]);
                }
                $n[$r['kind'] === 'desc' ? 'desc' : 'names']++;
            }
        });
        if ($n['names']) {
            $this->rebuildSegments();
        }
        return $n;
    }

    /** Kelime silindikten sonra kalan boşluk/ayraç artıklarını topla (satır sonları korunur: açıklamalar çok satırlıdır). */
    private static function tidyAfterRemoval(string $s): string
    {
        $s = preg_replace('/[\[(]\s*[\])]/u', '', $s) ?? $s;           // boş kalan [ ] ve ( )
        $s = preg_replace('/[ \t]{2,}/u', ' ', $s) ?? $s;
        $s = preg_replace('/(?:[ \t]*\|[ \t]*){2,}/u', ' | ', $s) ?? $s; // "A |  | B" → "A | B"
        $s = preg_replace('/^[ \t|]+|[ \t|]+$/mu', '', $s) ?? $s;       // satır başı/sonu ayraç ve boşluk
        $s = preg_replace('/[ \t]+([,.;:!?])/u', '$1', $s) ?? $s;
        return $s;
    }

    /** replaceWord'ün $undo kaydını geri yükler. @return int geri alınan kayıt */
    public function restoreRows(array $undo): int
    {
        $n = 0;
        $this->db->tx(function () use ($undo, &$n): void {
            foreach ($undo as $u) {
                if (isset($u['del']) && is_array($u['del'])) {
                    $r = $u['del'];
                    $n += $this->db->run('INSERT OR IGNORE INTO tm(kind, en_norm, en, az, origin, status, score, provider_source, provider_service, own_service, updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                        [$r['kind'], $r['en_norm'], $r['en'], $r['az'], $r['origin'], $r['status'], $r['score'], $r['provider_source'], $r['provider_service'], $r['own_service'], $r['updated_at']]);
                } elseif (isset($u['id'])) {
                    $n += $this->db->run('UPDATE OR IGNORE tm SET az = ?, updated_at = ? WHERE id = ?', [(string)$u['az'], (int)($u['updated_at'] ?? time()), (int)$u['id']]);
                }
            }
        });
        $this->rebuildSegments();
        return $n;
    }

    /**
     * Bankada arama (eklentideki "Banka" sekmesi): kaynağında ya da Azericesinde $q geçen onaylı ad kayıtları, yeniden eskiye.
     * @return list<array{id:int,kind:string,en:string,az:string,origin:string}>
     */
    public function search(string $q, int $limit = 30): array
    {
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return [];
        }
        $out = [];
        foreach ($this->db->all("SELECT id, kind, en, az, origin FROM tm WHERE kind IN ('service', 'category') AND status = 'ok' ORDER BY updated_at DESC, id DESC") as $r) {
            if (!str_contains(mb_strtolower($r['en']), $q) && !str_contains(mb_strtolower($r['az']), $q)) {
                continue;
            }
            $out[] = ['id' => (int)$r['id'], 'kind' => $r['kind'], 'en' => $r['en'], 'az' => $r['az'], 'origin' => $r['origin']];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Kaynağında $en geçen banka kayıtları (eklentideki "kelimeyi değiştir" kutusu için).
     * @return array{count:int, desc:int, samples:list<array{en:string,az:string}>}
     */
    public function wordUses(string $en, int $limit = 3): array
    {
        $re = self::wordRegex($en);
        $count = 0;
        $desc = 0;
        $samples = [];
        foreach ($this->db->all("SELECT kind, en, az FROM tm WHERE kind IN ('service', 'category', 'desc') AND status = 'ok' ORDER BY updated_at DESC") as $r) {
            if (!preg_match($re, $r['en'])) {
                continue;
            }
            if ($r['kind'] === 'desc') {
                $desc++;
                continue;
            }
            $count++;
            if (count($samples) < $limit) {
                $samples[] = ['en' => $r['en'], 'az' => $r['az']];
            }
        }
        return ['count' => $count, 'desc' => $desc, 'samples' => $samples];
    }

    // ------------------------------------------------------------ arama

    /** Tam ad için bankadaki en güvenilir karşılık. */
    public function lookup(string $kind, string $en): ?string
    {
        $rows = $this->db->all("SELECT az FROM tm WHERE kind = ? AND en_norm = ? AND status = 'ok'
            ORDER BY CASE origin WHEN 'manual' THEN 4 WHEN 'approved' THEN 3 WHEN 'panel' THEN 3 WHEN 'confirmed' THEN 2 ELSE 1 END DESC, updated_at DESC LIMIT 10", [$kind, self::norm($en)]);
        foreach ($rows as $r) {
            // Ters anlamlı ("No Refill" → "Qarantili") ya da qaranti sözü atılmış ("30 Days Refill" → "30 Gün ♻️") kayıt
            // kullanılmaz; ad parça parça çevrilir.
            if ($kind === 'desc' || (!self::contradicts($en, (string)$r['az']) && !self::dropsRefillWord($en, (string)$r['az']))) {
                return $r['az'];
            }
        }
        return null;
    }

    private function segmentMap(): array
    {
        if ($this->segments === null) {
            $this->segments = [];
            $best = [];
            foreach ($this->db->all('SELECT en_norm, az, n FROM tm_segments') as $r) {
                if (!self::segmentFits((string)$r['en_norm'], (string)$r['az'])) {
                    continue; // eski sürümlerin öğrendiği kaymış çiftler
                }
                if (!isset($best[$r['en_norm']]) || $r['n'] > $best[$r['en_norm']]) {
                    $best[$r['en_norm']] = $r['n'];
                    $this->segments[$r['en_norm']] = $r['az'];
                }
            }
        }
        return $this->segments;
    }

    /**
     * Tek parçayı bankadan çevirir. Önce tam parça, sonra baştaki marka/sonraki emoji gibi kelimeler ayrılıp çekirdek denenir.
     * @param array<string,bool> $keep küçük harf marka kelimeleri
     */
    public function lookupSegment(string $seg, array $keep = []): ?string
    {
        $map = $this->segmentMap();
        if (!$map) {
            return null;
        }
        $try = function (string $s) use ($map): ?string {
            [$t, $nums] = self::template($s);
            $k = self::norm($t);
            if (!isset($map[$k])) {
                return null;
            }
            return preg_replace_callback('/#(\d+)/', static fn($m) => $nums[(int)$m[1]] ?? $m[0], $map[$k]);
        };
        $hit = $try($seg);
        if ($hit !== null) {
            return $hit;
        }
        // Baştaki marka kelimelerini ve sondaki emoji/simge kelimelerini ayır, çekirdeği dene.
        $tok = preg_split('/\s+/u', trim($seg)) ?: [];
        $lead = [];
        while (count($tok) > 1 && (isset($keep[mb_strtolower($tok[0])]) || !preg_match('/\p{L}/u', $tok[0]))) {
            $lead[] = array_shift($tok);
        }
        $trail = [];
        while (count($tok) > 1 && !preg_match('/[\p{L}\p{N}]/u', end($tok))) {
            array_unshift($trail, array_pop($tok));
        }
        if (!$lead && !$trail) {
            return null;
        }
        $core = $try(implode(' ', $tok));
        return $core === null ? null : trim(implode(' ', array_merge($lead, [$core], $trail)));
    }

    /**
     * Claude'a örnek olarak verilecek en benzer onaylı çiftler (ortak kelime skoruna göre).
     * @return list<array{en:string,az:string}>
     */
    public function similar(string $en, int $limit = 8): array
    {
        $words = self::words($en);
        if (!$words) {
            return [];
        }
        $scored = [];
        foreach ($this->db->all("SELECT en, az, origin FROM tm WHERE kind = 'service' AND status = 'ok' ORDER BY id DESC LIMIT 3000") as $r) {
            $w = self::words($r['en']);
            $common = count(array_intersect_key($words, $w));
            if ($common === 0 || self::contradicts($r['en'], $r['az'])) {
                continue;
            }
            $score = $common / (count($words) + count($w) - $common) + 0.02 * (self::ORIGIN_RANK[$r['origin']] ?? 1);
            $scored[] = [$score, $r['en'], $r['az']];
        }
        usort($scored, static fn($a, $b) => $b[0] <=> $a[0]);
        $out = [];
        $seen = [];
        foreach ($scored as [, $e, $a]) {
            if (isset($seen[$a])) {
                continue;
            }
            $seen[$a] = true;
            $out[] = ['en' => $e, 'az' => $a];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** Kendi panelindeki Azerice adlardan (eşleşmemiş olanlar dahil) aynı platformdan tarz örnekleri. */
    public function styleExamples(string $en, int $limit = 6): array
    {
        $own = $this->db->one("SELECT id FROM sources WHERE kind = 'own' ORDER BY id LIMIT 1");
        if ($own === null) {
            return [];
        }
        $first = mb_strtolower((string)(preg_split('/\s+/u', Normalizer::text(trim($en)))[0] ?? ''));
        if ($first === '' || mb_strlen($first) < 2) {
            return [];
        }
        $rows = $this->db->all('SELECT name FROM remote_services WHERE source_id = ? AND lower(name) LIKE ? ORDER BY service_id DESC LIMIT ?', [(int)$own['id'], $first . '%', $limit]);
        return array_column($rows, 'name');
    }

    private static function words(string $s): array
    {
        preg_match_all('/\p{L}{2,}/u', mb_strtolower(Normalizer::text($s)), $m);
        return array_fill_keys($m[0], true);
    }

    public function stats(): array
    {
        $r = [];
        foreach ($this->db->all('SELECT kind, status, COUNT(*) c FROM tm GROUP BY kind, status') as $x) {
            $r[$x['kind']][$x['status']] = (int)$x['c'];
        }
        $r['segments'] = (int)$this->db->one('SELECT COUNT(DISTINCT en_norm) c FROM tm_segments')['c'];
        return $r;
    }
}
