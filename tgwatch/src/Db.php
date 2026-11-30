<?php
declare(strict_types=1);

namespace TgWatch;

use PDO;

final class Db
{
    /** Süreç içi geçici önbellek (ör. panel servis listesi); kalıcı değildir. */
    public array $memo = [];
    public PDO $pdo;

    public function __construct(string $path)
    {
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // Cron ve webhook aynı anda yazabilir: kilitlenmede 5 sn bekle, WAL ile okuyucular engellenmez.
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS channels (
    id INTEGER PRIMARY KEY,
    username TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL DEFAULT '',
    enabled INTEGER NOT NULL DEFAULT 1,
    last_post_id INTEGER,
    last_checked_at INTEGER,
    last_ok_at INTEGER,
    last_error TEXT,
    created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY,
    channel TEXT NOT NULL,
    msg_id INTEGER NOT NULL,
    text_hash TEXT NOT NULL,
    source_text TEXT NOT NULL,
    items_json TEXT NOT NULL,
    status TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    tg_message_id INTEGER,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    UNIQUE(channel, msg_id)
);
CREATE INDEX IF NOT EXISTS jobs_status ON jobs(status);
CREATE INDEX IF NOT EXISTS jobs_hash ON jobs(channel, text_hash);
CREATE TABLE IF NOT EXISTS settings (
    k TEXT PRIMARY KEY,
    v TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS logs (
    id INTEGER PRIMARY KEY,
    ts INTEGER NOT NULL,
    level TEXT NOT NULL,
    source TEXT NOT NULL,
    message TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS login_attempts (
    ip TEXT PRIMARY KEY,
    fails INTEGER NOT NULL,
    locked_until INTEGER NOT NULL DEFAULT 0,
    last_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS sources (
    id INTEGER PRIMARY KEY,
    kind TEXT NOT NULL,
    name TEXT NOT NULL,
    api_url TEXT NOT NULL,
    api_key TEXT NOT NULL,
    services INTEGER NOT NULL DEFAULT 0,
    last_sync_at INTEGER,
    last_error TEXT,
    created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS remote_services (
    source_id INTEGER NOT NULL,
    service_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    category TEXT NOT NULL DEFAULT '',
    rate REAL,
    min INTEGER,
    max INTEGER,
    refill INTEGER,
    cancel INTEGER,
    type TEXT NOT NULL DEFAULT '',
    PRIMARY KEY(source_id, service_id)
);
CREATE TABLE IF NOT EXISTS tm (
    id INTEGER PRIMARY KEY,
    kind TEXT NOT NULL,
    en_norm TEXT NOT NULL,
    en TEXT NOT NULL,
    az TEXT NOT NULL,
    origin TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'ok',
    score REAL NOT NULL DEFAULT 1,
    provider_source INTEGER,
    provider_service INTEGER,
    own_service INTEGER,
    updated_at INTEGER NOT NULL,
    UNIQUE(kind, en_norm, az)
);
CREATE INDEX IF NOT EXISTS tm_lookup ON tm(kind, en_norm, status);
CREATE TABLE IF NOT EXISTS notices (
    id INTEGER PRIMARY KEY,
    channel TEXT NOT NULL,
    msg_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    ids_json TEXT NOT NULL,
    details_json TEXT NOT NULL DEFAULT '{}',
    text TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open',
    tg_message_id INTEGER,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    UNIQUE(channel, msg_id)
);
CREATE TABLE IF NOT EXISTS tm_segments (
    en_norm TEXT NOT NULL,
    az TEXT NOT NULL,
    n REAL NOT NULL DEFAULT 0,
    PRIMARY KEY(en_norm, az)
);
SQL);
        // Sonradan eklenen sütunlar (eski veritabanları için).
        $cols = array_column($this->pdo->query('PRAGMA table_info(jobs)')->fetchAll(), 'name');
        $chCols = array_column($this->pdo->query('PRAGMA table_info(channels)')->fetchAll(), 'name');
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS unparsed (id INTEGER PRIMARY KEY, channel TEXT NOT NULL, msg_id INTEGER NOT NULL, text TEXT NOT NULL, reason TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created_at INTEGER NOT NULL, UNIQUE(channel, msg_id))");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS order_provider (own_service INTEGER PRIMARY KEY, provider TEXT NOT NULL, at INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS rival_map (own_service INTEGER NOT NULL, rival_source INTEGER NOT NULL, rival_service INTEGER NOT NULL, score REAL NOT NULL, status TEXT NOT NULL DEFAULT \'auto\', PRIMARY KEY(own_service, rival_source))');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS rival_state (own_service INTEGER NOT NULL, rival_source INTEGER NOT NULL, flag TEXT NOT NULL DEFAULT \'\', rival_rate REAL, my_rate REAL, at INTEGER NOT NULL, PRIMARY KEY(own_service, rival_source))');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS api_seen (source_id INTEGER NOT NULL, service_id INTEGER NOT NULL, first_seen INTEGER NOT NULL, PRIMARY KEY(source_id, service_id))');
        // Admin API v2 /services anlık görüntüsü (kesin sağlayıcı eşleşmesi, kâr, kapatma için)
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS panel_services (id INTEGER PRIMARY KEY, name TEXT NOT NULL, category_id INTEGER, category_name TEXT NOT NULL DEFAULT \'\', category_status TEXT NOT NULL DEFAULT \'\',
            provider TEXT NOT NULL DEFAULT \'\', provider_service_id TEXT NOT NULL DEFAULT \'\', source_id INTEGER, remote_service INTEGER, rate REAL, provider_rate REAL, currency TEXT NOT NULL DEFAULT \'\',
            min INTEGER, max INTEGER, status TEXT NOT NULL DEFAULT \'\', hidden INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL)');
        // Paneldeki Azerice açıklamalar (Açıklamalar bölümü okur; panelde değişiklik yapmaz)
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS panel_desc (id INTEGER PRIMARY KEY, name TEXT NOT NULL, category_id INTEGER, category_name TEXT NOT NULL DEFAULT \'\', status TEXT NOT NULL DEFAULT \'\', description TEXT NOT NULL DEFAULT \'\', at INTEGER NOT NULL)');
        $pdCols = array_column($this->pdo->query('PRAGMA table_info(panel_desc)')->fetchAll(), 'name');
        foreach (['min' => 'INTEGER', 'max' => 'INTEGER', 'refill' => 'INTEGER NOT NULL DEFAULT 0', 'cancel' => 'INTEGER NOT NULL DEFAULT 0', 'pos' => 'INTEGER NOT NULL DEFAULT 0'] as $col => $def) {
            if (!in_array($col, $pdCols, true)) {
                $this->pdo->exec("ALTER TABLE panel_desc ADD COLUMN $col $def");
            }
        }
        // Açıklama önerileri: proposed → approved → applied (eklenti yazdı) → verified (API ile okundu) | failed; rejected
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS desc_props (sid INTEGER PRIMARY KEY, category_id INTEGER, category_name TEXT NOT NULL DEFAULT \'\', name TEXT NOT NULL, text TEXT NOT NULL,
            base TEXT NOT NULL DEFAULT \'\', notes TEXT NOT NULL DEFAULT \'[]\', status TEXT NOT NULL DEFAULT \'proposed\', error TEXT NOT NULL DEFAULT \'\', attempts INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
        $dpCols = array_column($this->pdo->query('PRAGMA table_info(desc_props)')->fetchAll(), 'name');
        foreach (['auto' => 'INTEGER NOT NULL DEFAULT 0', 'seen' => 'INTEGER NOT NULL DEFAULT 0', 'overwrite' => 'INTEGER NOT NULL DEFAULT 0', 'old' => "TEXT NOT NULL DEFAULT ''"] as $col => $def) {
            if (!in_array($col, $dpCols, true)) {
                $this->pdo->exec("ALTER TABLE desc_props ADD COLUMN $col $def"); // auto: yeni servis için kendiliğinden üretildi; seen: eklentide görüldü
            }
        }
        if (!in_array('description', array_column($this->pdo->query('PRAGMA table_info(remote_services)')->fetchAll(), 'name'), true)) {
            $this->pdo->exec("ALTER TABLE remote_services ADD COLUMN description TEXT NOT NULL DEFAULT ''");
        }
        $srcCols = array_column($this->pdo->query('PRAGMA table_info(sources)')->fetchAll(), 'name');
        foreach (['watch' => 'INTEGER NOT NULL DEFAULT 0', 'watch_at' => 'INTEGER', 'watch_note' => "TEXT NOT NULL DEFAULT ''", 'fx' => 'REAL NOT NULL DEFAULT 1'] as $col => $def) {
            if (!in_array($col, $srcCols, true)) {
                $this->pdo->exec("ALTER TABLE sources ADD COLUMN $col $def");
            }
        }
        // Otomatik yayın (AutoPublish): import öncesi hazırlık, paneldeki yeni servisler, onay kartları
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS ap_prep (source_id INTEGER NOT NULL, psid TEXT NOT NULL, job_id INTEGER, name_src TEXT NOT NULL DEFAULT '', name_az TEXT NOT NULL DEFAULT '',
            desc_az TEXT NOT NULL DEFAULT '', issues TEXT NOT NULL DEFAULT '[]', via TEXT NOT NULL DEFAULT '', ai_score INTEGER, ai_note TEXT NOT NULL DEFAULT '', ai_state TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending', updated_at INTEGER NOT NULL, PRIMARY KEY(source_id, psid))");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS ap_items (sid INTEGER PRIMARY KEY, source_id INTEGER NOT NULL DEFAULT 0, psid TEXT NOT NULL DEFAULT '', category TEXT NOT NULL DEFAULT '',
            batch INTEGER, wbatch INTEGER, name_src TEXT NOT NULL DEFAULT '', name_new TEXT NOT NULL DEFAULT '', desc_new TEXT NOT NULL DEFAULT '', name_old TEXT, desc_old TEXT,
            issues TEXT NOT NULL DEFAULT '[]', ai_score INTEGER, ai_note TEXT NOT NULL DEFAULT '', state TEXT NOT NULL, held INTEGER NOT NULL DEFAULT 0, dry_noted INTEGER NOT NULL DEFAULT 0,
            note TEXT NOT NULL DEFAULT '', created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS ap_items_state ON ap_items(state, batch)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ap_seen (id INTEGER PRIMARY KEY, first_seen INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ap_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at INTEGER NOT NULL, kind TEXT NOT NULL, msg_id INTEGER, reminded INTEGER NOT NULL DEFAULT 0)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS cron_runs (id INTEGER PRIMARY KEY, at INTEGER NOT NULL, seconds REAL NOT NULL, errors INTEGER NOT NULL, jobs INTEGER NOT NULL DEFAULT 0, notices INTEGER NOT NULL DEFAULT 0)');
        foreach (['jobs', 'notices'] as $t) {
            if (!in_array('also_json', array_column($this->pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name'), true)) {
                $this->pdo->exec("ALTER TABLE $t ADD COLUMN also_json TEXT NOT NULL DEFAULT '{}'");
            }
        }
        foreach (['auto_approve' => 'INTEGER NOT NULL DEFAULT 0', 'skip_words' => "TEXT NOT NULL DEFAULT ''", 'note' => "TEXT NOT NULL DEFAULT ''"] as $col => $def) {
            if (!in_array($col, $chCols, true)) {
                $this->pdo->exec("ALTER TABLE channels ADD COLUMN $col $def");
            }
        }
        if (!in_array('source_id', $chCols, true)) {
            $this->pdo->exec('ALTER TABLE channels ADD COLUMN source_id INTEGER');
        }
        if (!in_array('last_new_at', $chCols, true)) {
            $this->pdo->exec('ALTER TABLE channels ADD COLUMN last_new_at INTEGER'); // son yeni gönderi (sakin kanallar seyrek okunur)
        }
        if (!in_array('ai_state', $cols, true)) {
            $this->pdo->exec("ALTER TABLE jobs ADD COLUMN ai_state TEXT NOT NULL DEFAULT ''");
        }
    }

    /** İşlemi tek seferde yazar (toplu ekleme için hızlı ve tutarlı). */
    public function tx(callable $fn)
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function all(string $sql, array $args = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public function one(string $sql, array $args = []): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public function run(string $sql, array $args = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $row = $this->one('SELECT v FROM settings WHERE k = ?', [$key]);
        return $row === null ? $default : $row['v'];
    }

    public function set(string $key, string $value): void
    {
        $this->run('INSERT INTO settings(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$key, $value]);
    }

    public function getJson(string $key, $default = null)
    {
        $v = $this->get($key);
        if ($v === null) {
            return $default;
        }
        $d = json_decode($v, true);
        return $d === null ? $default : $d;
    }

    public function setJson(string $key, $value): void
    {
        $this->set($key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function log(string $level, string $source, string $message): void
    {
        $this->run('INSERT INTO logs(ts, level, source, message) VALUES(?, ?, ?, ?)', [time(), $level, $source, mb_substr($message, 0, 4000)]);
        // Son 5000 kaydı tut.
        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM logs WHERE id <= (SELECT MAX(id) - 5000 FROM logs)');
        }
    }

    // --- işler ---

    public function job(int $id): ?array
    {
        $row = $this->one('SELECT * FROM jobs WHERE id = ?', [$id]);
        if ($row !== null) {
            $row['items'] = json_decode($row['items_json'], true) ?: [];
        }
        return $row;
    }

    public function saveItems(int $id, array $items): void
    {
        $this->run('UPDATE jobs SET items_json = ?, updated_at = ? WHERE id = ?', [
            json_encode($items, JSON_UNESCAPED_UNICODE), time(), $id,
        ]);
    }

    public function setStatus(int $id, string $status, string $note = ''): void
    {
        $this->run('UPDATE jobs SET status = ?, note = ?, updated_at = ? WHERE id = ?', [$status, $note, time(), $id]);
    }

    /**
     * Durumu yalnızca beklenen eski durumlardaysa değiştirir (iki kez basılan butonlara karşı).
     * @return bool değişti mi
     */
    public function transition(int $id, array $from, string $to, string $note = ''): bool
    {
        $in = implode(',', array_fill(0, count($from), '?'));
        return $this->run(
            "UPDATE jobs SET status = ?, note = ?, updated_at = ? WHERE id = ? AND status IN ($in)",
            array_merge([$to, $note, time(), $id], $from)
        ) === 1;
    }
}
