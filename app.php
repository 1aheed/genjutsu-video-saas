<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
$user = require_login();
$page = (string) ($_GET['page'] ?? 'create');
if (!in_array($page, ['create', 'jobs', 'credits'], true)) {
    $page = 'create';
}

/* Back from Stripe: confirm the payment right away (the webhook does the same, only one wins) */
if ($page === 'credits' && !empty($_GET['session_id']) && stripe_configured()) {
    $sid = (string) $_GET['session_id'];
    $own = db()->prepare('SELECT id FROM payments WHERE session_id = ? AND user_id = ?');
    $own->execute([$sid, $user['id']]);
    if ($own->fetch()) {
        $r = stripe_request('GET', '/checkout/sessions/' . rawurlencode($sid));
        if ($r['code'] === 200) {
            stripe_fulfill($r['data']);
        }
    }
    redirect('app.php?page=credits&thanks=1');
}

page_start(['create' => 'Create', 'jobs' => 'My videos', 'credits' => 'Credits'][$page], $page, 'app');

if ($page === 'create'):
    $presets = hf_presets();
    $rates = ['480p' => rate_per_second('480p'), '720p' => rate_per_second('720p'), '1080p' => rate_per_second('1080p')];
?>
<h1>Create a video</h1>
<?php if (setting('maintenance') === '1'): ?>
  <div class="note err">New jobs are paused for maintenance.</div>
<?php elseif ($presets['error'] && !$presets['items']): ?>
  <div class="note err"><?= e($presets['error']) ?></div>
<?php else: ?>
<form id="create-form" class="stack" data-rates='<?= e(json_encode($rates)) ?>' data-credits="<?= (int) $user['credits'] ?>" data-max-mb="<?= (int) setting('max_upload_mb') ?>">
  <section class="card">
    <h3>1. Source video</h3>
    <p class="muted">MP4 or MOV, at least 4 seconds. Only the first 30 seconds are used. Max <?= (int) setting('max_upload_mb') ?> MB.</p>
    <input type="file" name="video" id="video" accept="video/mp4,video/quicktime,.mp4,.mov,.m4v" required>
    <video id="vpreview" class="hidden" controls muted playsinline></video>
  </section>

  <section class="card">
    <h3>2. Style</h3>
    <div class="styles">
      <?php foreach ($presets['items'] as $i => $p): ?>
      <label class="style">
        <input type="radio" name="preset_id" value="<?= e($p['id']) ?>" <?= $i === 0 ? 'checked' : '' ?>>
        <?php if ($p['preview_url']): ?><img src="<?= e($p['preview_url']) ?>" alt="" loading="lazy"><?php else: ?><span class="noimg">幻</span><?php endif; ?>
        <span><?= e($p['name']) ?></span>
      </label>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card">
    <h3>3. Details</h3>
    <label>Note for the model (optional)
      <textarea name="prompt" maxlength="1000" rows="3" placeholder="Example: keep the jacket red in every shot"></textarea>
    </label>
    <label>Character images (optional, up to 5, JPG or PNG)
      <input type="file" name="images[]" id="images" accept="image/jpeg,image/png" multiple>
    </label>
    <label>Resolution
      <select name="resolution" id="resolution">
        <?php foreach ($rates as $res => $rate): ?>
        <option value="<?= e($res) ?>" <?= $res === '720p' ? 'selected' : '' ?>><?= e($res) ?> · <?= (int) $rate ?> credits per second</option>
        <?php endforeach; ?>
      </select>
    </label>
  </section>

  <section class="card total">
    <div><strong id="cost">Choose a video to see the cost</strong><br><span class="muted">You have <?= (int) $user['credits'] ?> credits. Credits come back if the job fails.</span></div>
    <button class="btn" id="go" type="submit">Make video</button>
  </section>
  <div class="bar hidden" id="bar"><i></i></div>
  <div class="note err hidden" id="err"></div>
</form>
<?php endif;

elseif ($page === 'jobs'):
    $st = db()->prepare('SELECT * FROM jobs WHERE user_id = ? ORDER BY id DESC LIMIT 50');
    $st->execute([$user['id']]);
    $jobs = $st->fetchAll();
?>
<h1>My videos</h1>
<?php if (!$jobs): ?>
  <p class="muted">Nothing here yet. <a href="app.php?page=create">Make your first video</a>.</p>
<?php endif; ?>
<div class="jobs">
<?php foreach ($jobs as $j): $p = job_public($j); ?>
  <article class="card job" data-id="<?= e($p['id']) ?>" data-active="<?= $p['active'] ? '1' : '0' ?>">
    <div class="jhead">
      <div><strong><?= e($p['style']) ?></strong> <span class="muted">· <?= e($p['resolution']) ?> · <?= (int) $p['seconds'] ?> s · <?= (int) $p['cost'] ?> credits · <span class="ago"><?= e($p['created']) ?></span></span></div>
      <span class="badge s-<?= e($p['status']) ?>"><?= e($p['label']) ?></span>
    </div>
    <div class="jbody">
<?php if ($p['has_output']): ?>
      <video controls playsinline preload="metadata" src="api.php?a=output&amp;id=<?= e($p['id']) ?>"></video>
      <div class="row"><a class="btn small" href="api.php?a=output&amp;id=<?= e($p['id']) ?>&amp;dl=1">Download</a>
      <button class="btn small ghost js-delete" type="button">Delete</button></div>
<?php elseif ($p['status'] === 'failed'): ?>
      <p class="err-text"><?= e(rtrim($p['error'], '.') . '.') ?><?= $p['refunded'] ? ' Your credits were returned.' : '' ?></p>
      <button class="btn small ghost js-delete" type="button">Remove</button>
<?php else: ?>
      <p class="muted">Rendering can take a few minutes. You can leave this page open or come back later.</p>
<?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>
</div>
<?php

else:
    $cur = setting('currency') ?: 'usd';
    $led = db()->prepare('SELECT * FROM ledger WHERE user_id = ? ORDER BY id DESC LIMIT 20');
    $led->execute([$user['id']]);
?>
<h1>Credits</h1>
<?php if (!empty($_GET['thanks'])): ?><div class="note ok">Thanks! If your payment went through, the credits are in your balance.</div><?php endif; ?>
<?php if (!empty($_GET['canceled'])): ?><div class="note">Payment canceled. You were not charged.</div><?php endif; ?>
<p class="lead">Balance: <strong><?= (int) $user['credits'] ?> credits</strong></p>
<p class="muted">Cost per second of video: <?= rate_per_second('480p') ?> (480p), <?= rate_per_second('720p') ?> (720p), <?= rate_per_second('1080p') ?> (1080p) credits.</p>
<?php if (!stripe_configured()): ?>
  <div class="note">Payments are not set up yet.</div>
<?php endif; ?>
<div class="grid3">
<?php foreach (packs() as $i => $p): ?>
  <div class="card pack">
    <h3><?= e($p['name']) ?></h3>
    <p class="price"><?= e(money((int) $p['price_cents'], $cur)) ?></p>
    <p><?= (int) $p['credits'] ?> credits</p>
    <button class="btn js-buy" data-pack="<?= (int) $i ?>" <?= stripe_configured() ? '' : 'disabled' ?>>Buy</button>
  </div>
<?php endforeach; ?>
</div>
<div class="note err hidden" id="err"></div>

<h2>Recent activity</h2>
<table class="table">
  <tr><th>When</th><th>What</th><th class="num">Credits</th></tr>
<?php foreach ($led as $r): ?>
  <tr><td><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td><td><?= e($r['reason']) ?></td><td class="num <?= $r['delta'] < 0 ? 'neg' : 'pos' ?>"><?= $r['delta'] > 0 ? '+' : '' ?><?= (int) $r['delta'] ?></td></tr>
<?php endforeach; ?>
</table>
<?php endif;
page_end();
