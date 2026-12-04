<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
start_session();
$user  = current_user();
$packs = packs();
$cur   = setting('currency') ?: 'usd';
$cta   = $user ? '<a class="btn" href="app.php">Open the studio</a>' : '<a class="btn" href="auth.php?a=login">Sign in with Google</a>';

page_start('Restyle any video', 'landing');
?>
<section class="hero">
  <p class="eyebrow">Genjutsu video restyle</p>
  <h1>Turn a video into a new visual style. Keep the motion.</h1>
  <p class="lead">Upload a clip, pick a style, and get back the same movement, camera and audio in a new look. One model, no settings maze. Pay with credits, only for what you make.</p>
  <div class="cta"><?= $cta ?> <a class="btn ghost" href="#pricing">See pricing</a></div>
</section>

<section class="grid3" id="how">
  <div class="card"><h3>1. Upload</h3><p>Add an MP4 or MOV, 4 to 30 seconds. Longer clips use the first 30 seconds. Optionally add up to 5 character images.</p></div>
  <div class="card"><h3>2. Choose a style</h3><p>Pick one of the styles offered by the model, add a short note if you want, and choose 480p, 720p or 1080p.</p></div>
  <div class="card"><h3>3. Download</h3><p>You see the credit cost before you start. When the render is done you can watch and download the video.</p></div>
</section>

<section class="split">
  <div>
    <h2>What you get</h2>
    <ul class="ticks">
      <li>Same motion, camera and original audio as your source clip</li>
      <li>Credits are taken when you start and returned if a job fails</li>
      <li>Sign in with Google, no passwords to remember</li>
      <li>Your uploads are deleted from our server when the job ends</li>
    </ul>
  </div>
  <div class="card">
    <h3>Good to know</h3>
    <p>The model can reject videos or results that break its content rules. In that case the job fails and your credits are returned.</p>
  </div>
</section>

<section id="pricing">
  <h2>Credit packs</h2>
  <p class="muted">Cost per second of source video: <?= rate_per_second('480p') ?> credits at 480p, <?= rate_per_second('720p') ?> at 720p, <?= rate_per_second('1080p') ?> at 1080p. Seconds are rounded up.</p>
  <?php if ($packs): ?>
  <div class="grid3">
    <?php foreach ($packs as $p): ?>
    <div class="card pack">
      <h3><?= e($p['name']) ?></h3>
      <p class="price"><?= e(money((int) $p['price_cents'], $cur)) ?></p>
      <p><?= (int) $p['credits'] ?> credits</p>
      <p class="muted"><?= (int) floor($p['credits'] / max(1, rate_per_second('720p'))) ?> seconds at 720p</p>
    </div>
    <?php endforeach; ?>
  </div>
  <?php else: ?>
  <p class="muted">Pricing will appear here soon.</p>
  <?php endif; ?>
  <div class="cta"><?= $cta ?></div>
</section>

<section>
  <h2>Questions</h2>
  <details><summary>Which video formats work?</summary><p>MP4 or MOV files that play in a normal player, 4 to 30 seconds. Files longer than 30 seconds are trimmed to the first 30 seconds.</p></details>
  <details><summary>What happens if a job fails?</summary><p>Your credits are returned automatically and you can try again.</p></details>
  <details><summary>Can I get a refund for unused credits?</summary><p>Credits are for use on this site. Contact the site owner for payment questions.</p></details>
</section>
<?php page_end();
