<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
$admin = require_admin();
$tab = (string) ($_GET['tab'] ?? 'overview');
if (!in_array($tab, ['overview', 'users', 'jobs', 'payments', 'settings'], true)) {
    $tab = 'overview';
}
$pdo = db();

/* ---------------- actions (all POST + CSRF) ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    $do = (string) ($_POST['do'] ?? '');
    $back = 'admin.php?tab=' . $tab;
    try {
        if ($do === 'credits') {
            $uid = (int) ($_POST['user_id'] ?? 0);
            $delta = (int) ($_POST['delta'] ?? 0);
            $why = trim((string) ($_POST['reason'] ?? '')) ?: 'Admin adjustment';
            if ($delta === 0 || abs($delta) > 1000000 || !change_credits($uid, $delta, $why . ' (by ' . $admin['email'] . ')')) {
                throw new RuntimeException('Could not change credits (balance cannot go below zero).');
            }
            flash('Credits updated.');
        } elseif ($do === 'block' || $do === 'unblock') {
            $uid = (int) ($_POST['user_id'] ?? 0);
            if ($uid === (int) $admin['id']) {
                throw new RuntimeException('You cannot block yourself.');
            }
            $pdo->prepare('UPDATE users SET is_blocked = ? WHERE id = ?')->execute([$do === 'block' ? 1 : 0, $uid]);
            flash($do === 'block' ? 'User blocked.' : 'User unblocked.');
        } elseif ($do === 'make_admin' || $do === 'remove_admin') {
            $uid = (int) ($_POST['user_id'] ?? 0);
            if ($uid === (int) $admin['id'] && $do === 'remove_admin') {
                throw new RuntimeException('You cannot remove your own admin rights.');
            }
            $pdo->prepare('UPDATE users SET is_admin = ? WHERE id = ?')->execute([$do === 'make_admin' ? 1 : 0, $uid]);
            flash('Admin rights updated.');
        } elseif ($do === 'job_fail') {
            $job = get_job((string) ($_POST['id'] ?? ''));
            if ($job && in_array($job['status'], ACTIVE_STATUSES, true)) {
                fail_job($job, 'Stopped by an admin.');
                flash('Job stopped and credits returned.');
            }
        } elseif ($do === 'job_delete') {
            $job = get_job((string) ($_POST['id'] ?? ''));
            if ($job && !in_array($job['status'], ACTIVE_STATUSES, true)) {
                delete_job_files($job);
                $pdo->prepare('DELETE FROM jobs WHERE id = ?')->execute([$job['id']]);
                flash('Job deleted.');
            }
        } elseif ($do === 'refresh_styles') {
            $r = hf_presets(true);
            flash($r['error'] ?: 'Loaded ' . count($r['items']) . ' styles.', $r['error'] ? 'err' : 'ok');
        } elseif ($do === 'settings') {
            $text = ['site_name', 'hf_base', 'hf_key_id', 'stripe_secret', 'stripe_webhook_secret', 'currency', 'google_client_id', 'google_client_secret', 'hf_key_secret'];
            foreach ($text as $k) {
                $v = trim((string) ($_POST[$k] ?? ''));
                if (in_array($k, SECRET_SETTINGS, true) && $v === '') {
                    continue; // empty box keeps the saved secret
                }
                if ($k === 'hf_base' && !preg_match('#^https?://[^\s/]+#', $v)) {
                    throw new RuntimeException('API address must start with https://');
                }
                if ($k === 'currency' && !preg_match('/^[a-z]{3}$/i', $v)) {
                    throw new RuntimeException('Currency must be a 3-letter code like usd.');
                }
                set_setting($k, $v);
            }
            foreach (['rate_480p', 'rate_720p', 'rate_1080p'] as $k) {
                $n = (int) ($_POST[$k] ?? -1);
                if ($n < 1 || $n > 10000) {
                    throw new RuntimeException('Credits per second must be between 1 and 10000.');
                }
                set_setting($k, (string) $n);
            }
            foreach (['signup_credits' => [0, 100000], 'max_upload_mb' => [1, 2000], 'max_active_jobs' => [1, 20], 'keep_days' => [1, 365]] as $k => [$lo, $hi]) {
                $n = (int) ($_POST[$k] ?? -1);
                if ($n < $lo || $n > $hi) {
                    throw new RuntimeException("$k must be between $lo and $hi.");
                }
                set_setting($k, (string) $n);
            }
            set_setting('maintenance', !empty($_POST['maintenance']) ? '1' : '0');
            set_setting('packs', json_encode(parse_packs_text((string) ($_POST['packs'] ?? ''))));
            set_setting('presets_cached_at', '0');
            flash('Settings saved.');
        }
    } catch (Throwable $ex) {
        flash($ex->getMessage(), 'err');
    }
    redirect($back . (isset($_POST['keep']) ? '&' . http_build_query(['q' => $_POST['keep']]) : ''));
}

page_start('Admin', $tab, 'admin');

function mask(string $v): string
{
    return $v === '' ? 'not set' : '••••' . substr($v, -4);
}

function admin_post(string $do, array $fields, string $label, string $class = 'btn small ghost', string $confirm = ''): void
{
    echo '<form method="post" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="do" value="' . e($do) . '">';
    foreach ($fields as $k => $v) {
        echo '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    echo '<button class="' . e($class) . '">' . e($label) . '</button></form>';
}

if ($tab === 'overview'):
    $count = static fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
    $byStatus = $pdo->query('SELECT status, COUNT(*) c FROM jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $rev = $pdo->query('SELECT currency, SUM(amount_cents) s FROM payments WHERE status = "paid" GROUP BY currency')->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<h1>Overview</h1>
<div class="grid3">
  <div class="card"><h3><?= $count('SELECT COUNT(*) FROM users') ?></h3><p class="muted">Users</p></div>
  <div class="card"><h3><?= $count('SELECT COUNT(*) FROM jobs') ?></h3><p class="muted">Jobs in total</p></div>
  <div class="card"><h3><?= $count('SELECT COALESCE(SUM(credits),0) FROM users') ?></h3><p class="muted">Credits held by users</p></div>
</div>
<div class="grid3">
  <div class="card"><h3><?= $count('SELECT COUNT(*) FROM jobs WHERE status IN ("submitting","queued","in_progress","downloading")') ?></h3><p class="muted">Jobs running now</p></div>
  <div class="card"><h3><?= (int) ($byStatus['done'] ?? 0) ?> done · <?= (int) ($byStatus['failed'] ?? 0) ?> failed</h3><p class="muted">Finished jobs</p></div>
  <div class="card"><h3><?= $rev ? e(implode(' · ', array_map(static fn($c, $s) => money((int) $s, (string) $c), array_keys($rev), $rev))) : '0.00' ?></h3><p class="muted">Paid so far</p></div>
</div>
<h2>Setup checklist</h2>
<ul class="ticks">
  <li><?= hf_configured() ? 'Done' : 'To do' ?>: Higgsfield API key</li>
  <li><?= setting('google_client_id') !== '' && setting('google_client_secret') !== '' ? 'Done' : 'To do' ?>: Google sign-in keys</li>
  <li><?= stripe_configured() ? 'Done' : 'To do' ?>: Stripe secret key</li>
  <li><?= setting('stripe_webhook_secret') !== '' ? 'Done' : 'To do' ?>: Stripe webhook secret</li>
</ul>

<?php elseif ($tab === 'users'):
    $q = trim((string) ($_GET['q'] ?? ''));
    $st = $pdo->prepare('SELECT * FROM users WHERE email LIKE ? OR name LIKE ? ORDER BY id DESC LIMIT 100');
    $like = '%' . str_replace(['%', '_'], ['', ''], $q) . '%';
    $st->execute([$like, $like]);
    $users = $st->fetchAll();
?>
<h1>Users</h1>
<form method="get" class="row"><input type="hidden" name="tab" value="users"><input type="search" name="q" value="<?= e($q) ?>" placeholder="Search email or name"><button class="btn small">Search</button></form>
<div class="scroll"><table class="table">
  <tr><th>User</th><th class="num">Credits</th><th>Joined</th><th>Actions</th></tr>
<?php foreach ($users as $u): ?>
  <tr>
    <td><strong><?= e($u['name'] ?: '(no name)') ?></strong><br><span class="muted"><?= e($u['email']) ?></span>
      <?= (int) $u['is_admin'] ? '<span class="badge s-done">admin</span>' : '' ?><?= (int) $u['is_blocked'] ? '<span class="badge s-failed">blocked</span>' : '' ?></td>
    <td class="num"><?= (int) $u['credits'] ?></td>
    <td><?= e(date('Y-m-d', (int) $u['created_at'])) ?></td>
    <td class="actions">
      <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="do" value="credits"><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
        <input type="number" name="delta" placeholder="+50 or -20" required><input type="text" name="reason" placeholder="Reason"><button class="btn small">Apply</button></form>
      <?php admin_post((int) $u['is_blocked'] ? 'unblock' : 'block', ['user_id' => $u['id']], (int) $u['is_blocked'] ? 'Unblock' : 'Block'); ?>
      <?php admin_post((int) $u['is_admin'] ? 'remove_admin' : 'make_admin', ['user_id' => $u['id']], (int) $u['is_admin'] ? 'Remove admin' : 'Make admin'); ?>
    </td>
  </tr>
<?php endforeach; ?>
</table></div>

<?php elseif ($tab === 'jobs'):
    $f = (string) ($_GET['status'] ?? '');
    $sql = 'SELECT j.*, u.email FROM jobs j JOIN users u ON u.id = j.user_id' . ($f !== '' ? ' WHERE j.status = ?' : '') . ' ORDER BY j.id DESC LIMIT 100';
    $st = $pdo->prepare($sql);
    $st->execute($f !== '' ? [$f] : []);
    $jobs = $st->fetchAll();
?>
<h1>Jobs</h1>
<p class="row"><a class="btn small ghost" href="admin.php?tab=jobs">All</a>
<?php foreach (['queued', 'in_progress', 'done', 'failed'] as $s): ?><a class="btn small ghost" href="admin.php?tab=jobs&amp;status=<?= e($s) ?>"><?= e(status_label($s)) ?></a><?php endforeach; ?></p>
<div class="scroll"><table class="table">
  <tr><th>Job</th><th>User</th><th>Status</th><th class="num">Credits</th><th>Actions</th></tr>
<?php foreach ($jobs as $j): ?>
  <tr>
    <td><?= e(substr($j['uuid'], 0, 8)) ?><br><span class="muted"><?= e($j['preset_name']) ?> · <?= e($j['resolution']) ?> · <?= e(date('Y-m-d H:i', (int) $j['created_at'])) ?></span></td>
    <td><?= e($j['email']) ?></td>
    <td><span class="badge s-<?= e($j['status']) ?>"><?= e(status_label($j['status'])) ?></span><?= $j['error'] !== '' ? '<br><span class="muted">' . e($j['error']) . '</span>' : '' ?></td>
    <td class="num"><?= (int) $j['cost'] ?><?= (int) $j['refunded'] ? ' (refunded)' : '' ?></td>
    <td class="actions">
      <?php if (in_array($j['status'], ACTIVE_STATUSES, true)): admin_post('job_fail', ['id' => $j['uuid']], 'Stop + refund', 'btn small ghost', 'Stop this job and return the credits?');
      else: admin_post('job_delete', ['id' => $j['uuid']], 'Delete', 'btn small ghost', 'Delete this job and its video?'); endif; ?>
    </td>
  </tr>
<?php endforeach; ?>
</table></div>

<?php elseif ($tab === 'payments'):
    $rows = $pdo->query('SELECT p.*, u.email FROM payments p JOIN users u ON u.id = p.user_id ORDER BY p.id DESC LIMIT 100')->fetchAll();
?>
<h1>Payments</h1>
<div class="scroll"><table class="table">
  <tr><th>When</th><th>User</th><th>Pack</th><th class="num">Amount</th><th>Status</th></tr>
<?php foreach ($rows as $p): ?>
  <tr><td><?= e(date('Y-m-d H:i', (int) $p['created_at'])) ?></td><td><?= e($p['email']) ?></td><td><?= e($p['pack_name']) ?> (<?= (int) $p['credits'] ?>)</td>
  <td class="num"><?= e(money((int) $p['amount_cents'], $p['currency'])) ?></td><td><?= e($p['status']) ?></td></tr>
<?php endforeach; ?>
</table></div>

<?php else: $S = settings_all(); ?>
<h1>Settings</h1>
<form method="post" class="stack" autocomplete="off">
  <?= csrf_field() ?><input type="hidden" name="do" value="settings">
  <section class="card">
    <h3>Site</h3>
    <label>Site name <input name="site_name" value="<?= e($S['site_name']) ?>" maxlength="40"></label>
    <label class="check"><input type="checkbox" name="maintenance" value="1" <?= $S['maintenance'] === '1' ? 'checked' : '' ?>> Pause new jobs (maintenance)</label>
  </section>
  <section class="card">
    <h3>Higgsfield (Genjutsu)</h3>
    <label>API key ID <input name="hf_key_id" value="<?= e($S['hf_key_id']) ?>"></label>
    <label>API key secret <input type="password" name="hf_key_secret" placeholder="<?= e(mask($S['hf_key_secret'])) ?> (leave empty to keep)"></label>
    <label>API address <input name="hf_base" value="<?= e($S['hf_base']) ?>"></label>
  </section>
  <section class="card">
    <h3>Google sign-in</h3>
    <p class="muted">Redirect URI to add in Google Cloud: <code><?= e(app_url()) ?>/auth.php?a=callback</code></p>
    <label>Client ID <input name="google_client_id" value="<?= e($S['google_client_id']) ?>"></label>
    <label>Client secret <input type="password" name="google_client_secret" placeholder="<?= e(mask($S['google_client_secret'])) ?> (leave empty to keep)"></label>
  </section>
  <section class="card">
    <h3>Stripe</h3>
    <p class="muted">Webhook URL: <code><?= e(app_url()) ?>/webhook.php</code> · event: <code>checkout.session.completed</code></p>
    <label>Secret key <input type="password" name="stripe_secret" placeholder="<?= e(mask($S['stripe_secret'])) ?> (leave empty to keep)"></label>
    <label>Webhook signing secret <input type="password" name="stripe_webhook_secret" placeholder="<?= e(mask($S['stripe_webhook_secret'])) ?> (leave empty to keep)"></label>
    <label>Currency (3 letters) <input name="currency" value="<?= e($S['currency']) ?>" maxlength="3"></label>
  </section>
  <section class="card">
    <h3>Pricing</h3>
    <div class="cols">
      <label>480p credits/second <input type="number" name="rate_480p" value="<?= e($S['rate_480p']) ?>" min="1"></label>
      <label>720p credits/second <input type="number" name="rate_720p" value="<?= e($S['rate_720p']) ?>" min="1"></label>
      <label>1080p credits/second <input type="number" name="rate_1080p" value="<?= e($S['rate_1080p']) ?>" min="1"></label>
    </div>
    <label>Credit packs, one per line: Name | credits | price
      <textarea name="packs" rows="4"><?= e(packs_to_text()) ?></textarea></label>
    <p class="muted">Check your own margin: the model provider charges per second of source video and per resolution.</p>
  </section>
  <section class="card">
    <h3>Limits</h3>
    <div class="cols">
      <label>Welcome credits <input type="number" name="signup_credits" value="<?= e($S['signup_credits']) ?>" min="0"></label>
      <label>Max upload (MB) <input type="number" name="max_upload_mb" value="<?= e($S['max_upload_mb']) ?>" min="1"></label>
      <label>Max running jobs per user <input type="number" name="max_active_jobs" value="<?= e($S['max_active_jobs']) ?>" min="1"></label>
      <label>Keep finished videos (days) <input type="number" name="keep_days" value="<?= e($S['keep_days']) ?>" min="1"></label>
    </div>
  </section>
  <section class="card">
    <h3>Cron</h3>
    <p class="muted">Run every minute: <code>php <?= e(ROOT) ?>/cron.php</code> or call <code><?= e(app_url()) ?>/cron.php?key=<?= e($S['cron_key']) ?></code></p>
  </section>
  <button class="btn">Save settings</button>
</form>
<form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="do" value="refresh_styles"><button class="btn ghost small">Test Higgsfield: reload styles</button>
  <span class="muted"><?= count(json_decode($S['presets_cache'], true) ?: []) ?> styles cached</span></form>
<?php endif;
page_end();
