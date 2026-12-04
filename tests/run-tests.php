<?php
declare(strict_types=1);

/**
 * Run:  php tests/run-tests.php
 * Uses a temporary data folder, a local mock of the Higgsfield API and a local
 * PHP server. Nothing leaves your computer and no real keys are needed.
 */

$tmp = sys_get_temp_dir() . '/gjs-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
putenv('GJS_DATA_DIR=' . $tmp);

$_SERVER['HTTP_HOST']   = '127.0.0.1:18080';
$_SERVER['SCRIPT_NAME'] = '/api.php';
require __DIR__ . '/../config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
}

function spawn(string $cmd): mixed
{
    $p = proc_open($cmd, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__));
    return $p;
}

function wait_port(int $port): void
{
    for ($i = 0; $i < 50; $i++) {
        if (@fsockopen('127.0.0.1', $port, $en, $es, 0.2)) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException("port $port did not open");
}

function make_mp4(string $path, float $seconds, int $version = 0): void
{
    $ts = 1000;
    $d  = (int) round($seconds * $ts);
    $mvhd = $version === 1
        ? chr(1) . "\0\0\0" . str_repeat("\0", 16) . pack('N', $ts) . pack('J', $d) . str_repeat("\0", 80)
        : chr(0) . "\0\0\0" . str_repeat("\0", 8) . pack('N', $ts) . pack('N', $d) . str_repeat("\0", 80);
    $box = static fn(string $t, string $c) => pack('N', 8 + strlen($c)) . $t . $c;
    file_put_contents($path, $box('ftyp', 'isom' . pack('N', 0) . 'isom') . $box('mdat', str_repeat('x', 500)) . $box('moov', $box('mvhd', $mvhd)));
}

function add_user(string $email, int $credits): array
{
    db()->prepare('INSERT INTO users (google_sub, email, name, credits, created_at, last_login) VALUES (?,?,?,?,?,?)')
        ->execute(['sub-' . $email, $email, 'Test', 0, time(), time()]);
    $id = (int) db()->lastInsertId();
    if ($credits > 0) {
        change_credits($id, $credits, 'test grant');
    }
    return db()->query("SELECT * FROM users WHERE id = $id")->fetch();
}

function fresh(array $u): array
{
    return db()->query('SELECT * FROM users WHERE id = ' . (int) $u['id'])->fetch();
}

echo "Pricing and parsing\n";
set_setting('rate_720p', '8');
check('cost rounds seconds up', job_cost(6.2, '720p') === 7 * 8);
check('cost is capped at 30 seconds', job_cost(95.0, '720p') === 30 * 8);
check('unknown resolution costs 0', job_cost(10, '4k') === 0);
$packs = parse_packs_text("Small | 50 | 9.99\nBig | 500 | 80");
check('packs parse to cents', $packs[0]['price_cents'] === 999 && $packs[1]['credits'] === 500);
$bad = false;
try { parse_packs_text('Broken | x'); } catch (InvalidArgumentException) { $bad = true; }
check('bad pack line is rejected', $bad);

echo "Video duration reader\n";
make_mp4("$tmp/a.mp4", 6.5);
make_mp4("$tmp/b.mp4", 12.0, 1);
file_put_contents("$tmp/c.mp4", str_repeat('not a video', 50));
check('reads version 0 header', abs((float) mp4_duration("$tmp/a.mp4") - 6.5) < 0.01);
check('reads version 1 header', abs((float) mp4_duration("$tmp/b.mp4") - 12.0) < 0.01);
check('rejects non-video files', mp4_duration("$tmp/c.mp4") === null);

echo "Credits\n";
$u = add_user('credits@test.dev', 10);
check('cannot go below zero', change_credits((int) $u['id'], -11, 'x') === false && fresh($u)['credits'] === 10);
check('can spend exactly the balance', change_credits((int) $u['id'], -10, 'x') === true && (int) fresh($u)['credits'] === 0);

echo "Stripe signature\n";
$payload = '{"id":"evt_1"}';
$sec = 'webhook-test-secret';
$t = time();
$good = "t=$t,v1=" . hash_hmac('sha256', "$t.$payload", $sec);
check('valid signature passes', stripe_verify_signature($payload, $good, $sec));
check('wrong secret fails', !stripe_verify_signature($payload, $good, 'webhook-other-secret'));
check('changed payload fails', !stripe_verify_signature($payload . ' ', $good, $sec));
$old = $t - 4000;
check('old timestamp fails', !stripe_verify_signature($payload, "t=$old,v1=" . hash_hmac('sha256', "$old.$payload", $sec), $sec));
check('empty header fails', !stripe_verify_signature($payload, '', $sec));

echo "Stripe fulfillment\n";
$buyer = add_user('buyer@test.dev', 0);
$ins = db()->prepare('INSERT INTO payments (session_id, user_id, pack_name, credits, amount_cents, currency, status, created_at) VALUES (?,?,?,?,?,?,"pending",?)');
$ins->execute(['cs_1', $buyer['id'], 'Starter', 100, 2000, 'usd', time()]);
check('unpaid session gives nothing', !stripe_fulfill(['id' => 'cs_1', 'payment_status' => 'unpaid', 'amount_total' => 2000, 'currency' => 'usd']));
check('wrong amount gives nothing', !stripe_fulfill(['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 1, 'currency' => 'usd']));
check('unknown session gives nothing', !stripe_fulfill(['id' => 'cs_x', 'payment_status' => 'paid', 'amount_total' => 2000, 'currency' => 'usd']));
check('paid session gives credits', stripe_fulfill(['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 2000, 'currency' => 'usd']) && (int) fresh($buyer)['credits'] === 100);
check('same session cannot pay twice', !stripe_fulfill(['id' => 'cs_1', 'payment_status' => 'paid', 'amount_total' => 2000, 'currency' => 'usd']) && (int) fresh($buyer)['credits'] === 100);

echo "Signed media links\n";
check('safe file names only', safe_data_name(uuid4() . '.mp4') && !safe_data_name('../config.php') && !safe_data_name('x.php'));
$f = uuid4() . '.mp4';
check('signature matches', hash_equals(media_sig($f, 99), media_sig($f, 99)) && !hash_equals(media_sig($f, 99), media_sig($f, 100)));

echo "Starting local servers\n";
set_setting('hf_base', 'http://127.0.0.1:18081');
set_setting('hf_key_id', 'test');
set_setting('hf_key_secret', 'secret');
set_setting('stripe_webhook_secret', $sec);
$mock = spawn('php -S 127.0.0.1:18081 tests/mock-higgsfield.php');
$app  = spawn('php -S 127.0.0.1:18080');
try {
    wait_port(18081);
    wait_port(18080);

    echo "Job lifecycle with the mock service\n";
    $styles = hf_presets(true);
    check('styles load', count($styles['items']) === 1 && $styles['items'][0]['name'] === 'Cel-Shaded CG Anime');
    $preset = $styles['items'][0]['id'];

    $mk = function (array $user, string $prompt = '', float $secs = 6.5, string $preset_id = '', string $res = '720p') use ($tmp, $preset) {
        $v = $tmp . '/up-' . bin2hex(random_bytes(3)) . '.mp4';
        make_mp4($v, $secs);
        return job_create($user, ['video_tmp' => $v, 'video_name' => 'clip.mp4', 'images' => [], 'preset_id' => $preset_id ?: $preset,
            'prompt' => $prompt, 'resolution' => $res, 'mover' => 'rename']);
    };

    $maker = add_user('maker@test.dev', 200);
    $r = $mk($maker);
    check('job is accepted', $r['ok'] && $r['job']['status'] === 'queued' && $r['job']['request_id'] !== '');
    check('credits are taken (7 s x 8)', (int) fresh($maker)['credits'] === 200 - 56);
    $job = $r['job'];
    $job = job_refresh($job, true);
    check('first poll: in progress', $job['status'] === 'in_progress');
    $job = job_refresh($job, true);
    check('second poll: done with a saved video', $job['status'] === 'done' && is_file(DATA_DIR . '/outputs/' . $job['output_file']));
    check('uploads are removed after the job', !is_file(DATA_DIR . '/uploads/' . $job['input_file']));
    check('no refund for a good job', (int) $job['refunded'] === 0 && (int) fresh($maker)['credits'] === 144);

    $r = $mk($maker, 'please fail');
    $j = job_refresh(job_refresh($r['job'], true), true);
    check('failed job is marked failed', $j['status'] === 'failed');
    check('failed job is refunded once', (int) fresh($maker)['credits'] === 144 && (int) $j['refunded'] === 1);
    refund_job($j, 'again');
    check('refund cannot repeat', (int) fresh($maker)['credits'] === 144);

    $r = $mk($maker, 'nsfw');
    $j = job_refresh(job_refresh($r['job'], true), true);
    check('moderation block fails and refunds', $j['status'] === 'failed' && (int) fresh($maker)['credits'] === 144);

    echo "Input checks\n";
    $poor = add_user('poor@test.dev', 5);
    $r = $mk($poor);
    check('not enough credits is refused', !$r['ok'] && (int) fresh($poor)['credits'] === 5);
    $r = $mk($maker, '', 2.0);
    check('video under 4 seconds is refused', !$r['ok']);
    $r = $mk($maker, '', 6.5, '11111111-1111-4111-8111-111111111111');
    check('unknown style is refused', !$r['ok']);
    $r = $mk($maker, '', 6.5, '', '4k');
    check('unknown resolution is refused', !$r['ok']);
    $r = $mk($maker, str_repeat('a', 1001));
    check('very long prompt is refused', !$r['ok']);
    check('refused jobs cost nothing', (int) fresh($maker)['credits'] === 144);

    set_setting('max_active_jobs', '1');
    $a1 = $mk($maker);
    $a2 = $mk($maker);
    check('active job limit is enforced', $a1['ok'] && !$a2['ok']);
    set_setting('max_active_jobs', '3');

    echo "HTTP checks\n";
    $http = static function (string $method, string $url, array $headers = [], string $body = ''): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body]);
        $out = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, (string) $out];
    };
    $base = 'http://127.0.0.1:18080';
    [$code] = $http('GET', "$base/api.php?a=job&id=x");
    check('api needs a login (401)', $code === 401);
    [$code] = $http('POST', "$base/api.php?a=create");
    check('api POST without login is refused', $code === 401);
    [$code] = $http('GET', "$base/api.php?a=media&f=" . uuid4() . ".mp4&e=" . (time() + 60) . "&s=bad");
    check('media with a bad signature is 404', $code === 404);
    [$code] = $http('GET', "$base/admin.php");
    check('admin page redirects when signed out', $code === 302);
    [$code] = $http('GET', "$base/cron.php");
    check('cron needs its key', $code === 403);
    [$code] = $http('GET', "$base/index.php");
    check('landing page loads', $code === 200);

    $hook = json_encode(['id' => 'evt_9', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_hook', 'payment_status' => 'paid', 'amount_total' => 5400, 'currency' => 'usd']]]);
    $hookUser = add_user('hook@test.dev', 0);
    $ins->execute(['cs_hook', $hookUser['id'], 'Creator', 300, 5400, 'usd', time()]);
    $ts = time();
    $sigHeader = "t=$ts,v1=" . hash_hmac('sha256', "$ts.$hook", $sec);
    [$code] = $http('POST', "$base/webhook.php", ['Stripe-Signature: t=1,v1=00'], $hook);
    check('webhook with a bad signature is 400', $code === 400 && (int) fresh($hookUser)['credits'] === 0);
    [$code] = $http('POST', "$base/webhook.php", ["Stripe-Signature: $sigHeader"], $hook);
    check('signed webhook adds credits', $code === 200 && (int) fresh($hookUser)['credits'] === 300);
    $http('POST', "$base/webhook.php", ["Stripe-Signature: $sigHeader"], $hook);
    check('webhook replay adds nothing more', (int) fresh($hookUser)['credits'] === 300);
} finally {
    foreach ([$mock, $app] as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
        }
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
