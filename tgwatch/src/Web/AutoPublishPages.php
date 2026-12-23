<?php
declare(strict_types=1);

namespace TgWatch\Web;

use TgWatch\App;
use TgWatch\AutoPublish;

/** İşler → Otomatik yayın: panele import edilen yeni servislerin ad/açıklama yazımı, onay, düzeltme, geri alma. */
trait AutoPublishPages
{
    private function autoPublishPage(): void
    {
        $ap = new AutoPublish($this->db, null, $this->config);
        $counts = $ap->counts();
        $state = (string)($_GET['s'] ?? '');
        $state = isset(AutoPublish::STATES[$state]) ? $state : '';
        $mode = $ap->mode();
        $h = '<p class="muted lead">Panele import ettiğin yeni servisler burada. Onayladığın ad ve açıklama Admin API ile panele yazılır, geri okunup doğrulanır; onaya kadar kapattığımız servis açılır. Her yazmadan önce paneldeki eski ad/açıklama saklanır: “Geri al” onu geri yazar.</p>';
        if ($mode === 'off') {
            $h .= '<div class="flash warn">Otomatik yayın kapalı. ' . Ui::link('?p=settings&tab=publish', 'Ayarlar → Yayın', 'primary sm') . ' — önce “Deneme” ile başla.</div>';
        } elseif ($mode === 'dry') {
            $h .= '<div class="flash warn">Deneme modu: hiçbir şey panele yazılmıyor, servis kapatılmıyor; ne yapılacağı bota yazılıyor.</div>';
        }
        $unknownProv = (int)($this->db->one("SELECT COUNT(*) c FROM ap_items WHERE source_id = 0 AND created_at > ?", [time() - 30 * 86400])['c'] ?? 0);
        if ($unknownProv) {
            $h .= '<div class="flash warn">Son 30 günde ' . $unknownProv . ' servisin sağlayıcısı tanınmadı: panelin verdiği sağlayıcı adı tgwatch\'taki kaynaklarla eşleşmiyor. Eşleştirme yine servis ID + adla denenir, ama botta önceden verdiğin onay kaçabilir. '
                . Ui::link('?p=bank', 'Çeviri bankası → Test et', 'quiet sm') . ' “Sağlayıcı tgwatch\'ta” satırına bak; adı ' . Ui::link('?p=sources', 'Kaynaklar', 'quiet sm') . '\'da düzelt.</div>';
        }
        $h .= '<section class="strip" aria-label="Özet">';
        foreach (['waiting' => 'warn', 'pending_job' => 'warn', 'ready' => 'ok', 'done' => 'ok', 'failed' => 'bad', 'skipped' => 'warn'] as $k => $dot) {
            $h .= '<div><div class="k">' . Ui::dot($counts[$k] ? $dot : 'ok') . Ui::e(AutoPublish::STATES[$k]) . '</div><div class="v"><a href="?p=autopub&amp;s=' . $k . '">' . $counts[$k] . '</a></div></div>';
        }
        $h .= '</section>';
        $h .= '<div class="row gap-top">' . ($mode !== 'off' ? $this->ui->action('ap_scan', 'Paneli şimdi tara', [], 'primary sm', 'refresh')
                . $this->ui->action('ap_catchup', 'Adı çevrilmemiş servisleri bul', [], 'quiet sm', 'search') : '')
            . ($state !== '' ? Ui::link('?p=autopub', 'Hepsi', 'quiet sm') : '') . '</div>';
        $rows = $state !== ''
            ? $this->db->all('SELECT * FROM ap_items WHERE state = ? ORDER BY sid DESC LIMIT 200', [$state])
            : $this->db->all('SELECT * FROM ap_items ORDER BY updated_at DESC, sid DESC LIMIT 200');
        if (!$rows) {
            $h .= Ui::empty('Henüz servis yok', $mode === 'off' ? 'Otomatik yayını açınca panele import edilen yeni servisler burada görünür.' : 'Panele yeni servis import edilince birkaç dakika içinde burada görünür.');
            $this->render('Otomatik yayın', $h, ['active' => 'autopub']);
            return;
        }
        foreach ($rows as $r) {
            $sid = (int)$r['sid'];
            $issues = json_decode((string)$r['issues'], true) ?: [];
            $cls = ['waiting' => 'warn', 'pending_job' => 'warn', 'ready' => 'ok', 'done' => 'ok', 'failed' => 'bad', 'skipped' => 'warn', 'undone' => 'warn'][$r['state']] ?? 'ok';
            $h .= '<section class="card gap-top"><div class="card-h"><h3>#' . $sid . ' · ' . Ui::e((string)$r['name_new']) . '</h3>'
                . '<span>' . Ui::dot($cls) . Ui::e(AutoPublish::STATES[$r['state']] ?? $r['state']) . ((int)$r['held'] ? ' · 🔒 kapalı' : '') . ' · ' . Ui::ago((int)$r['updated_at']) . '</span></div>'
                . '<p class="muted">Panelde: ' . Ui::e((string)$r['name_src']) . ($r['category'] !== '' ? ' · ' . Ui::e((string)$r['category']) : '') . '</p>'
                . ($issues ? '<p class="lvl-warn">⚠️ ' . implode('<br>⚠️ ', array_map([Ui::class, 'e'], $issues)) . '</p>' : '')
                . ($r['ai_score'] !== null ? '<p>🤖 ' . (int)$r['ai_score'] . '/5 ' . Ui::e((string)$r['ai_note']) . '</p>' : '')
                . ($r['note'] !== '' ? '<p class="muted">' . Ui::e((string)$r['note']) . '</p>' : '');
            $editable = in_array($r['state'], ['waiting', 'skipped', 'failed', 'ready'], true);
            if ($editable) {
                $h .= '<details><summary>Düzelt / açıklamayı gör</summary><form method="post" action="?p=ap_edit" class="stack gap-top">' . $this->ui->csrfField()
                    . '<input type="hidden" name="sid" value="' . $sid . '"><label>Ad<input name="name" maxlength="1000" value="' . Ui::e((string)$r['name_new']) . '"></label>'
                    . '<label>Açıklama<textarea name="desc" rows="8" maxlength="3000">' . Ui::e((string)$r['desc_new']) . '</textarea></label>'
                    . '<div class="row"><button class="btn primary sm" name="do" value="save">Kaydet</button><button class="btn quiet sm" name="do" value="save_ok">Kaydet ve yaz</button></div></form></details>';
            } elseif ((string)$r['desc_new'] !== '') {
                $h .= '<details><summary>Açıklama</summary><div class="code"><pre>' . Ui::e((string)$r['desc_new']) . '</pre></div>'
                    . ($r['state'] === 'done' && $r['name_old'] !== null ? '<p class="muted">Önceki ad: ' . Ui::e((string)$r['name_old']) . '</p>' : '') . '</details>';
            }
            $h .= '<div class="row gap-top">';
            if (in_array($r['state'], ['waiting', 'skipped', 'failed'], true)) {
                $h .= $this->ui->action('ap_do', 'Yaz' . ((int)$r['held'] ? ' ve aç' : ''), ['sid' => $sid, 'do' => 'ok'], 'primary sm', 'check');
            }
            if ($r['state'] === 'waiting') {
                $h .= $this->ui->action('ap_do', 'Kapalı bırak', ['sid' => $sid, 'do' => 'skip'], 'quiet sm', 'x');
            }
            if ($r['state'] === 'done') {
                $h .= $this->ui->action('ap_do', 'Geri al', ['sid' => $sid, 'do' => 'undo'], 'quiet sm', 'refresh', 'Paneldeki ad/açıklama yazmadan önceki hâline dönsün mü?');
            }
            $h .= '</div></section>';
        }
        $this->render('Otomatik yayın', $h, ['active' => 'autopub']);
    }

    private function postAutoPublish(string $p): bool
    {
        if (!in_array($p, ['ap_scan', 'ap_do', 'ap_edit', 'ap_catchup'], true)) {
            return false;
        }
        $ap = new AutoPublish($this->db, App::telegram(), $this->config);
        $sid = (int)($_POST['sid'] ?? 0);
        switch ($p) {
            case 'ap_scan':
                @set_time_limit(120);
                $r = $ap->run(time() + 25, true);
                $this->say($r['error'] !== '' ? 'bad' : 'ok', $r['error'] !== '' ? $r['error']
                    : "Tarandı: {$r['new']} yeni servis, {$r['held']} kapatıldı, {$r['cards']} onay kartı, {$r['written']} yazıldı" . ($r['failed'] ? ", {$r['failed']} hata" : '') . '.');
                break;
            case 'ap_catchup':
                @set_time_limit(120);
                $n = $ap->catchUp();
                $c = $n ? $ap->run(time() + 25, false) : null; // kart hemen gitsin
                $this->say('ok', $n ? "$n servis bulundu: adı panelde İngilizce, bankada onaylı Azerice karşılığı var. Bota onay kartı gitti." : 'Adı çevrilmemiş (bankada onaylı karşılığı olan) servis yok.');
                break;
            case 'ap_edit':
                $ap->editItem($sid, (string)($_POST['name'] ?? ''), (string)($_POST['desc'] ?? ''));
                if (($_POST['do'] ?? '') === 'save_ok') {
                    $this->db->run("UPDATE ap_items SET state = 'ready', updated_at = ? WHERE sid = ? AND state IN ('waiting','skipped','failed','ready')", [time(), $sid]);
                    $w = $ap->write();
                    $this->say($w['failed'] ? 'bad' : 'ok', $ap->mode() === 'dry' ? 'Kaydedildi. Deneme modu: panele yazılmadı.' : "Kaydedildi; {$w['written']} servis yazıldı" . ($w['failed'] ? ", {$w['failed']} hata" : '') . '.');
                } else {
                    $this->say('ok', "#$sid kaydedildi; kontrol yeniden yapıldı.");
                }
                break;
            case 'ap_do':
                $do = (string)($_POST['do'] ?? '');
                if ($do === 'ok') {
                    $this->db->run("UPDATE ap_items SET state = 'ready', updated_at = ? WHERE sid = ? AND state IN ('waiting','skipped','failed')", [time(), $sid]);
                    $w = $ap->write();
                    $this->say($w['failed'] ? 'bad' : 'ok', $ap->mode() === 'dry' ? 'Deneme modu: panele yazılmadı, bota ne yazılacağı gönderildi.' : "{$w['written']} servis yazıldı" . ($w['failed'] ? ", {$w['failed']} hata (Kayıtlar)" : '') . '.');
                } elseif ($do === 'skip') {
                    $this->db->run("UPDATE ap_items SET state = 'skipped', updated_at = ? WHERE sid = ? AND state = 'waiting'", [time(), $sid]);
                    $this->say('ok', "#$sid kapalı bırakıldı.");
                } elseif ($do === 'undo') {
                    $this->say('ok', $ap->undo($this->db->all("SELECT * FROM ap_items WHERE sid = ? AND state = 'done'", [$sid])));
                }
                break;
        }
        $this->redirect('autopub', isset($_GET['s']) ? ['s' => (string)$_GET['s']] : []);
        return true;
    }
}
