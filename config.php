<?php
declare(strict_types=1);

/**
 * Shared bootstrap: config, SQLite, settings, sessions, security helpers,
 * credits, Stripe, Higgsfield (Genjutsu) and job logic.
 * Every page includes this file first.
 */

const APP_VERSION = '1.0.0';
const MODEL_PATH  = 'higgsfield/genjutsu/restyle/v1.0';

define('ROOT', __DIR__);
define('DATA_DIR', getenv('GJS_DATA_DIR') ?: ROOT . '/data');

/* ------------------------------------------------------------------ */
/* Local config (config.local.php) and URLs                            */
/* ------------------------------------------------------------------ */

function local_cfg(string $key, mixed $default = null): mixed
{
    static $c = null;
    if ($c === null) {
        $c = is_file(ROOT . '/config.local.php') ? require ROOT . '/config.local.php' : [];
        if (!is_array($c)) {
            $c = [];
        }
    }
    return $c[$key] ?? $default;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function app_url(): string
{
    $u = trim((string) local_cfg('app_url', ''));
    if ($u === '') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
            $host = 'localhost';
        }
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        $u = (is_https() ? 'https' : 'http') . '://' . $host . $dir;
    }
    return rtrim($u, '/');
}

function admin_emails(): array
{
    $list = local_cfg('admin_emails', []);
    return array_values(array_filter(array_map(
        static fn($x) => strtolower(trim((string) $x)),
        is_array($list) ? $list : []
    )));
}

/* ------------------------------------------------------------------ */
/* Database                                                            */
/* ------------------------------------------------------------------ */

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    foreach ([DATA_DIR, DATA_DIR . '/uploads', DATA_DIR . '/outputs'] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create data folder: ' . basename($dir));
        }
    }
    // Block direct web access on Apache. For Nginx see the README.
    if (!is_file(DATA_DIR . '/.htaccess')) {
        @file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (!is_file(DATA_DIR . '/index.html')) {
        @file_put_contents(DATA_DIR . '/index.html', '');
    }

    $pdo = new PDO('sqlite:' . DATA_DIR . '/app.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('PRAGMA busy_timeout=8000');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        google_sub TEXT NOT NULL UNIQUE,
        email TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL DEFAULT "",
        picture TEXT NOT NULL DEFAULT "",
        credits INTEGER NOT NULL DEFAULT 0 CHECK (credits >= 0),
        is_admin INTEGER NOT NULL DEFAULT 0,
        is_blocked INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        last_login INTEGER NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uuid TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        status TEXT NOT NULL,
        preset_id TEXT NOT NULL,
        preset_name TEXT NOT NULL DEFAULT "",
        prompt TEXT NOT NULL DEFAULT "",
        resolution TEXT NOT NULL,
        duration REAL NOT NULL,
        cost INTEGER NOT NULL,
        input_file TEXT NOT NULL DEFAULT "",
        image_files TEXT NOT NULL DEFAULT "[]",
        request_id TEXT NOT NULL DEFAULT "",
        output_file TEXT NOT NULL DEFAULT "",
        error TEXT NOT NULL DEFAULT "",
        refunded INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        last_polled INTEGER NOT NULL DEFAULT 0
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_user ON jobs(user_id, id DESC)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_status ON jobs(status)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS ledger (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        delta INTEGER NOT NULL,
        reason TEXT NOT NULL,
        ref TEXT NOT NULL DEFAULT "",
        created_at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ledger_user ON ledger(user_id, id DESC)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        session_id TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        pack_name TEXT NOT NULL,
        credits INTEGER NOT NULL,
        amount_cents INTEGER NOT NULL,
        currency TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "pending",
        created_at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
        k TEXT PRIMARY KEY,
        v TEXT NOT NULL
    )');
}

/* ------------------------------------------------------------------ */
/* Settings                                                            */
/* ------------------------------------------------------------------ */

const SECRET_SETTINGS = ['hf_key_secret', 'stripe_secret', 'stripe_webhook_secret', 'google_client_secret'];

function setting_defaults(): array
{
    return [
        'site_name'             => 'Genjutsu Studio',
        'hf_base'               => 'https://api.higgsfield.ai',
        'hf_key_id'             => '',
        'hf_key_secret'         => '',
        'stripe_secret'         => '',
        'stripe_webhook_secret' => '',
        'currency'              => 'usd',
        'google_client_id'      => '',
        'google_client_secret'  => '',
        'rate_480p'             => '4',
        'rate_720p'             => '8',
        'rate_1080p'            => '18',
        'packs'                 => json_encode([
            ['name' => 'Starter', 'credits' => 100,  'price_cents' => 2000],
            ['name' => 'Creator', 'credits' => 300,  'price_cents' => 5400],
            ['name' => 'Studio',  'credits' => 1000, 'price_cents' => 16000],
        ]),
        'signup_credits'        => '0',
        'max_upload_mb'         => '100',
        'max_active_jobs'       => '3',
        'keep_days'             => '14',
        'maintenance'           => '0',
        'app_secret'            => '',
        'cron_key'              => '',
        'presets_cache'         => '',
        'presets_cached_at'     => '0',
    ];
}

function settings_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = setting_defaults();
        foreach (db()->query('SELECT k, v FROM settings') as $row) {
            $cache[$row['k']] = $row['v'];
        }
        foreach (['app_secret' => 32, 'cron_key' => 16] as $k => $bytes) {
            if ($cache[$k] === '') {
                $cache[$k] = bin2hex(random_bytes($bytes));
                db()->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)')->execute([$k, $cache[$k]]);
            }
        }
    }
    return $cache;
}

function setting(string $key): string
{
    return (string) (settings_all()[$key] ?? '');
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)')->execute([$key, $value]);
    settings_all(true);
}

function site_name(): string
{
    return setting('site_name') !== '' ? setting('site_name') : 'Genjutsu Studio';
}

/* ------------------------------------------------------------------ */
/* Small helpers                                                       */
/* ------------------------------------------------------------------ */

function e(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): int
{
    return time();
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
}

function log_line(string $msg): void
{
    @file_put_contents(DATA_DIR . '/app.log', '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ini_bytes(string $v): int
{
    $v = trim($v);
    $n = (int) $v;
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1024 ** 3,
        'm' => $n * 1024 ** 2,
        'k' => $n * 1024,
        default => $n,
    };
}

function money(int $cents, string $currency): string
{
    return number_format($cents / 100, 2) . ' ' . strtoupper($currency);
}

function time_ago(int $ts): string
{
    $d = max(0, now() - $ts);
    if ($d < 60) return 'just now';
    if ($d < 3600) return intdiv($d, 60) . ' min ago';
    if ($d < 86400) return intdiv($d, 3600) . ' h ago';
    return intdiv($d, 86400) . ' d ago';
}

/* ------------------------------------------------------------------ */
/* Security: headers, sessions, CSRF                                   */
/* ------------------------------------------------------------------ */

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; media-src 'self' blob:; "
        . "style-src 'self' 'unsafe-inline'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('gjs');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    start_session();
    $sent = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return $sent !== '' && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

function require_csrf(bool $json = false): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_ok()) {
        if ($json) {
            json_out(['ok' => false, 'error' => 'Your session expired. Reload the page and try again.'], 403);
        }
        http_response_code(403);
        exit('Invalid request. Reload the page and try again.');
    }
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    start_session();
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

/* ------------------------------------------------------------------ */
/* Users and auth                                                      */
/* ------------------------------------------------------------------ */

function current_user(): ?array
{
    static $u = false;
    if ($u !== false) {
        return $u;
    }
    start_session();
    $u = null;
    if (!empty($_SESSION['uid'])) {
        $st = db()->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([(int) $_SESSION['uid']]);
        $row = $st->fetch();
        if ($row && !(int) $row['is_blocked']) {
            $u = $row;
        } else {
            unset($_SESSION['uid']);
        }
    }
    return $u;
}

function require_login(bool $json = false): array
{
    $u = current_user();
    if (!$u) {
        if ($json) {
            json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
        }
        redirect('index.php');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if (!(int) $u['is_admin']) {
        http_response_code(403);
        exit('Admins only.');
    }
    return $u;
}

function upsert_google_user(array $info): array
{
    $pdo = db();
    $sub   = (string) $info['sub'];
    $email = strtolower((string) $info['email']);
    $name  = mb_substr((string) ($info['name'] ?? ''), 0, 120);
    $pic   = (string) ($info['picture'] ?? '');
    if (!preg_match('#^https://#', $pic)) {
        $pic = '';
    }
    $isAdmin = in_array($email, admin_emails(), true) ? 1 : 0;

    $st = $pdo->prepare('SELECT * FROM users WHERE google_sub = ?');
    $st->execute([$sub]);
    $row = $st->fetch();
    if ($row) {
        $pdo->prepare('UPDATE users SET email=?, name=?, picture=?, last_login=?, is_admin = MAX(is_admin, ?) WHERE id=?')
            ->execute([$email, $name, $pic, now(), $isAdmin, $row['id']]);
        $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$row['id']]);
        return $st->fetch();
    }
    $pdo->prepare('INSERT INTO users (google_sub, email, name, picture, credits, is_admin, created_at, last_login) VALUES (?,?,?,?,0,?,?,?)')
        ->execute([$sub, $email, $name, $pic, $isAdmin, now(), now()]);
    $id = (int) $pdo->lastInsertId();
    $bonus = max(0, (int) setting('signup_credits'));
    if ($bonus > 0) {
        change_credits($id, $bonus, 'Welcome credits');
    }
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
}

/* ------------------------------------------------------------------ */
/* Credits and pricing                                                 */
/* ------------------------------------------------------------------ */

const RESOLUTIONS = ['480p', '720p', '1080p'];
const MIN_SECONDS = 4;
const MAX_BILLED_SECONDS = 30;

function rate_per_second(string $res): int
{
    return in_array($res, RESOLUTIONS, true) ? max(0, (int) setting('rate_' . $res)) : 0;
}

function job_cost(float $duration, string $res): int
{
    $seconds = (int) ceil(min($duration, (float) MAX_BILLED_SECONDS));
    return max(1, $seconds) * rate_per_second($res);
}

/** Nested-safe transactions (PDO::inTransaction() does not see a raw BEGIN IMMEDIATE). */
function tx_depth(?int $change = null): int
{
    static $d = 0;
    if ($change !== null) {
        $d = max(0, $d + $change);
    }
    return $d;
}

function tx_begin(): void
{
    if (tx_depth() === 0) {
        db()->exec('BEGIN IMMEDIATE');
    }
    tx_depth(1);
}

function tx_commit(): void
{
    tx_depth(-1);
    if (tx_depth() === 0) {
        db()->exec('COMMIT');
    }
}

function tx_rollback(): void
{
    if (tx_depth() > 0) {
        tx_depth(-tx_depth());
        try {
            db()->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }
    }
}

function change_credits(int $uid, int $delta, string $reason, string $ref = ''): bool
{
    $pdo = db();
    tx_begin();
    try {
        $st = $pdo->prepare('UPDATE users SET credits = credits + ? WHERE id = ? AND credits + ? >= 0');
        $st->execute([$delta, $uid, $delta]);
        if ($st->rowCount() !== 1) {
            tx_rollback();
            return false;
        }
        $pdo->prepare('INSERT INTO ledger (user_id, delta, reason, ref, created_at) VALUES (?,?,?,?,?)')
            ->execute([$uid, $delta, mb_substr($reason, 0, 200), $ref, now()]);
        tx_commit();
        return true;
    } catch (Throwable $t) {
        tx_rollback();
        throw $t;
    }
}

/* ---- packs ---- */

function packs(): array
{
    $list = json_decode(setting('packs'), true);
    return is_array($list) ? $list : [];
}

/** Parse admin text: one pack per line, "Name | credits | price" (price in major units, like 20.00). */
function parse_packs_text(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Each pack needs: Name | credits | price');
        }
        [$name, $credits, $price] = $parts;
        $credits = (int) $credits;
        $cents = (int) round(((float) str_replace(',', '.', $price)) * 100);
        if ($name === '' || mb_strlen($name) > 40 || $credits < 1 || $credits > 1000000 || $cents < 50 || $cents > 10000000) {
            throw new InvalidArgumentException('Check pack "' . mb_substr($name, 0, 40) . '": credits 1-1,000,000, price at least 0.50.');
        }
        $out[] = ['name' => $name, 'credits' => $credits, 'price_cents' => $cents];
    }
    if (count($out) > 6) {
        throw new InvalidArgumentException('Use 6 packs at most.');
    }
    return $out;
}

function packs_to_text(): string
{
    $lines = [];
    foreach (packs() as $p) {
        $lines[] = $p['name'] . ' | ' . $p['credits'] . ' | ' . number_format($p['price_cents'] / 100, 2, '.', '');
    }
    return implode("\n", $lines);
}

/* ------------------------------------------------------------------ */
/* HTTP (cURL)                                                         */
/* ------------------------------------------------------------------ */

function http_json(string $method, string $url, array $headers = [], array|string|null $body = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body) : $body;
    }
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return ['code' => $code, 'data' => is_array($data) ? $data : [], 'raw' => is_string($raw) ? $raw : '', 'err' => $err];
}

function api_error_text(array $res, string $fallback): string
{
    foreach (['detail', 'error', 'message'] as $k) {
        if (isset($res['data'][$k]) && is_string($res['data'][$k]) && $res['data'][$k] !== '') {
            return mb_substr($res['data'][$k], 0, 200);
        }
    }
    return $fallback;
}

/* ------------------------------------------------------------------ */
/* Signed media URLs (so Higgsfield can fetch uploaded files)          */
/* ------------------------------------------------------------------ */

function media_sig(string $file, int $exp): string
{
    return hash_hmac('sha256', $file . '|' . $exp, setting('app_secret'));
}

function media_url(string $file, int $ttl = 21600): string
{
    $exp = now() + $ttl;
    return app_url() . '/api.php?a=media&f=' . rawurlencode($file) . '&e=' . $exp . '&s=' . media_sig($file, $exp);
}

function safe_data_name(string $name): bool
{
    return (bool) preg_match('/^[a-f0-9\-]{36}(-\d)?\.[a-z0-9]{2,4}$/', $name);
}

/* ------------------------------------------------------------------ */
/* Video checks (pure PHP, no ffmpeg needed)                           */
/* ------------------------------------------------------------------ */

function mp4_duration(string $path): ?float
{
    $size = @filesize($path);
    if (!$size || $size < 32 || !($fp = @fopen($path, 'rb'))) {
        return null;
    }
    $dur = null;
    $pos = 0;
    while ($pos + 8 <= $size) {
        [$len, $type, $hdr] = mp4_box($fp, $pos, $size);
        if ($len === null) {
            break;
        }
        if ($type === 'moov') {
            $dur = mp4_mvhd($fp, $pos + $hdr, min($pos + $len, $size));
            break;
        }
        $pos += $len;
    }
    fclose($fp);
    return $dur;
}

function mp4_box($fp, int $pos, int $size): array
{
    fseek($fp, $pos);
    $h = fread($fp, 8);
    if ($h === false || strlen($h) < 8) {
        return [null, '', 0];
    }
    $len  = unpack('N', substr($h, 0, 4))[1];
    $type = substr($h, 4, 4);
    $hdr  = 8;
    if ($len === 1) {
        $ext = fread($fp, 8);
        if ($ext === false || strlen($ext) < 8) {
            return [null, '', 0];
        }
        $len = unpack('J', $ext)[1];
        $hdr = 16;
    } elseif ($len === 0) {
        $len = $size - $pos;
    }
    return $len < $hdr ? [null, '', 0] : [$len, $type, $hdr];
}

function mp4_mvhd($fp, int $start, int $end): ?float
{
    $pos = $start;
    while ($pos + 8 <= $end) {
        [$len, $type, $hdr] = mp4_box($fp, $pos, $end);
        if ($len === null) {
            return null;
        }
        if ($type === 'mvhd') {
            fseek($fp, $pos + $hdr);
            $b = fread($fp, 32);
            if ($b === false || strlen($b) < 28) {
                return null;
            }
            if (ord($b[0]) === 1) {
                $ts = unpack('N', substr($b, 20, 4))[1];
                $d  = unpack('J', substr($b, 24, 8))[1];
            } else {
                $ts = unpack('N', substr($b, 12, 4))[1];
                $d  = unpack('N', substr($b, 16, 4))[1];
            }
            return $ts > 0 ? $d / $ts : null;
        }
        $pos += $len;
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Higgsfield (Genjutsu Restyle)                                       */
/* ------------------------------------------------------------------ */

function hf_base(): string
{
    return rtrim(setting('hf_base') !== '' ? setting('hf_base') : 'https://api.higgsfield.ai', '/');
}

function hf_configured(): bool
{
    return setting('hf_key_id') !== '' && setting('hf_key_secret') !== '';
}

function hf_headers(array $extra = []): array
{
    return array_merge(['Authorization: Key ' . setting('hf_key_id') . ':' . setting('hf_key_secret'), 'Accept: application/json'], $extra);
}

/** Style list, cached for one hour. Returns ['items' => [...], 'error' => ?string]. */
function hf_presets(bool $force = false): array
{
    $cached = json_decode(setting('presets_cache'), true);
    $fresh  = (now() - (int) setting('presets_cached_at')) < 3600;
    if (!$force && is_array($cached) && $cached && $fresh) {
        return ['items' => $cached, 'error' => null];
    }
    if (!hf_configured()) {
        return ['items' => is_array($cached) ? $cached : [], 'error' => 'The video service is not set up yet.'];
    }
    $res = http_json('GET', hf_base() . '/models/' . MODEL_PATH . '/presets', hf_headers());
    if ($res['code'] !== 200 || !is_array($res['data']['items'] ?? null)) {
        log_line('presets failed: HTTP ' . $res['code'] . ' ' . $res['err']);
        return ['items' => is_array($cached) ? $cached : [], 'error' => 'Could not load styles (' . api_error_text($res, 'HTTP ' . $res['code']) . ').'];
    }
    $items = [];
    foreach ($res['data']['items'] as $it) {
        if (!empty($it['id']) && preg_match('/^[0-9a-f\-]{36}$/i', (string) $it['id'])) {
            $items[] = [
                'id'          => (string) $it['id'],
                'name'        => mb_substr((string) ($it['name'] ?? 'Style'), 0, 80),
                'preview_url' => preg_match('#^https://#', (string) ($it['preview_url'] ?? '')) ? (string) $it['preview_url'] : '',
            ];
        }
    }
    set_setting('presets_cache', json_encode($items));
    set_setting('presets_cached_at', (string) now());
    return ['items' => $items, 'error' => null];
}

function hf_submit(array $job): array
{
    $images = array_map('media_url', json_decode($job['image_files'], true) ?: []);
    $body = [
        'video_url'  => media_url($job['input_file']),
        'preset_id'  => $job['preset_id'],
        'image_urls' => $images,
        'prompt'     => (string) $job['prompt'],
        'resolution' => $job['resolution'],
    ];
    $res = http_json('POST', hf_base() . '/higgsfield/genjutsu/restyle/v1.0',
        hf_headers(['Content-Type: application/json', 'Idempotency-Key: ' . $job['uuid']]),
        json_encode($body, JSON_UNESCAPED_SLASHES));
    if (in_array($res['code'], [200, 201, 202], true) && !empty($res['data']['request_id'])) {
        return ['ok' => true, 'request_id' => (string) $res['data']['request_id']];
    }
    log_line('submit failed for job ' . $job['uuid'] . ': HTTP ' . $res['code'] . ' ' . $res['err'] . ' ' . mb_substr($res['raw'], 0, 300));
    $msg = match (true) {
        in_array($res['code'], [401, 403], true) => 'The video service refused the API key. Please tell the site owner.',
        $res['code'] === 0                       => 'Could not reach the video service. Try again later.',
        default                                  => api_error_text($res, 'The video service could not accept this job.'),
    };
    return ['ok' => false, 'error' => $msg];
}

function hf_status(string $requestId): array
{
    $res = http_json('GET', hf_base() . '/requests/' . rawurlencode($requestId) . '/status', hf_headers());
    if ($res['code'] !== 200 || empty($res['data']['status'])) {
        return ['ok' => false, 'error' => 'HTTP ' . $res['code'] . ' ' . $res['err']];
    }
    return ['ok' => true, 'data' => $res['data']];
}

function download_to(string $url, string $dest, int $maxBytes = 1_000_000_000): bool
{
    $p = parse_url($url);
    $host = strtolower((string) ($p['host'] ?? ''));
    $scheme = strtolower((string) ($p['scheme'] ?? ''));
    $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if ($host === '' || !($scheme === 'https' || ($scheme === 'http' && $local))) {
        return false;
    }
    if (!$local) {
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    $tmp = $dest . '.part';
    $fh = fopen($tmp, 'wb');
    if (!$fh) {
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fh,
        CURLOPT_TIMEOUT        => 900,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOPROGRESS     => false,
        CURLOPT_PROGRESSFUNCTION => static fn($r, $dt, $d) => ($dt > $maxBytes || $d > $maxBytes) ? 1 : 0,
    ]);
    $ok   = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fh);
    if ($ok === false || $code !== 200 || filesize($tmp) < 1) {
        @unlink($tmp);
        return false;
    }
    return rename($tmp, $dest);
}

/* ------------------------------------------------------------------ */
/* Jobs                                                                */
/* ------------------------------------------------------------------ */

const ACTIVE_STATUSES = ['submitting', 'queued', 'in_progress', 'downloading'];

function get_job(string $uuid, ?int $userId = null): ?array
{
    $sql = 'SELECT * FROM jobs WHERE uuid = ?' . ($userId !== null ? ' AND user_id = ?' : '');
    $st = db()->prepare($sql);
    $st->execute($userId !== null ? [$uuid, $userId] : [$uuid]);
    return $st->fetch() ?: null;
}

function refund_job(array $job, string $why): void
{
    $pdo = db();
    tx_begin();
    try {
        $st = $pdo->prepare('UPDATE jobs SET refunded = 1 WHERE id = ? AND refunded = 0');
        $st->execute([$job['id']]);
        if ($st->rowCount() === 1) {
            change_credits((int) $job['user_id'], (int) $job['cost'], $why, $job['uuid']);
        }
        tx_commit();
    } catch (Throwable $t) {
        tx_rollback();
        throw $t;
    }
}

function remove_input_files(array $job): void
{
    foreach (array_merge([$job['input_file']], json_decode($job['image_files'], true) ?: []) as $f) {
        if ($f !== '' && safe_data_name($f)) {
            @unlink(DATA_DIR . '/uploads/' . $f);
        }
    }
}

function fail_job(array $job, string $error): void
{
    db()->prepare('UPDATE jobs SET status = "failed", error = ?, updated_at = ? WHERE id = ?')
        ->execute([mb_substr($error, 0, 300), now(), $job['id']]);
    refund_job($job, 'Refund: job failed');
    remove_input_files($job);
}

/**
 * Validate input, take credits, store files, submit to Higgsfield.
 * $in: video_tmp, video_name, images (list of [tmp,name]), preset_id, prompt, resolution
 * Returns ['ok'=>bool, 'error'=>?, 'job'=>?]
 */
function job_create(array $user, array $in): array
{
    if (setting('maintenance') === '1') {
        return ['ok' => false, 'error' => 'New jobs are paused for maintenance. Try again later.'];
    }
    if (!hf_configured()) {
        return ['ok' => false, 'error' => 'The video service is not set up yet.'];
    }
    $res = (string) ($in['resolution'] ?? '');
    if (!in_array($res, RESOLUTIONS, true)) {
        return ['ok' => false, 'error' => 'Pick a resolution.'];
    }
    $prompt = trim((string) ($in['prompt'] ?? ''));
    if (mb_strlen($prompt) > 1000) {
        return ['ok' => false, 'error' => 'The prompt is too long (1000 characters max).'];
    }

    $presetId = strtolower((string) ($in['preset_id'] ?? ''));
    $presetName = '';
    foreach (hf_presets()['items'] as $p) {
        if (strtolower($p['id']) === $presetId) {
            $presetName = $p['name'];
        }
    }
    if ($presetName === '') {
        return ['ok' => false, 'error' => 'Pick a style from the list.'];
    }

    $active = db()->prepare('SELECT COUNT(*) FROM jobs WHERE user_id = ? AND status IN ("submitting","queued","in_progress","downloading")');
    $active->execute([$user['id']]);
    if ((int) $active->fetchColumn() >= max(1, (int) setting('max_active_jobs'))) {
        return ['ok' => false, 'error' => 'You already have the maximum number of jobs running. Wait for one to finish.'];
    }

    // Video
    $vtmp = (string) ($in['video_tmp'] ?? '');
    $ext = strtolower(pathinfo((string) ($in['video_name'] ?? ''), PATHINFO_EXTENSION));
    if (!is_file($vtmp) || !in_array($ext, ['mp4', 'mov', 'm4v'], true)) {
        return ['ok' => false, 'error' => 'Upload an MP4 or MOV video.'];
    }
    $maxBytes = max(1, (int) setting('max_upload_mb')) * 1024 * 1024;
    if (filesize($vtmp) > $maxBytes) {
        return ['ok' => false, 'error' => 'The video is larger than ' . (int) setting('max_upload_mb') . ' MB.'];
    }
    $duration = mp4_duration($vtmp);
    if ($duration === null) {
        return ['ok' => false, 'error' => 'We could not read this video. Use a standard MP4 or MOV (H.264).'];
    }
    if ($duration < MIN_SECONDS) {
        return ['ok' => false, 'error' => 'The video must be at least ' . MIN_SECONDS . ' seconds long.'];
    }

    // Character images
    $images = array_slice((array) ($in['images'] ?? []), 0, 5);
    $imgCheck = [];
    foreach ($images as [$tmp, $name]) {
        $info = @getimagesize($tmp);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || filesize($tmp) > 10 * 1024 * 1024) {
            return ['ok' => false, 'error' => 'Character images must be JPG or PNG, 10 MB or smaller.'];
        }
        $imgCheck[] = [$tmp, $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
    }

    $cost = job_cost($duration, $res);
    if ($cost < 1) {
        return ['ok' => false, 'error' => 'Pricing is not set up yet.'];
    }
    if ((int) $user['credits'] < $cost) {
        return ['ok' => false, 'error' => 'You need ' . $cost . ' credits for this video. You have ' . (int) $user['credits'] . '.'];
    }

    // Store files
    $uuid = uuid4();
    $videoFile = $uuid . '.' . ($ext === 'mov' ? 'mov' : 'mp4');
    $mover = $in['mover'] ?? 'move_uploaded_file';
    $stored = [];
    if (!$mover($vtmp, DATA_DIR . '/uploads/' . $videoFile)) {
        return ['ok' => false, 'error' => 'Could not save the upload.'];
    }
    $stored[] = $videoFile;
    $imageFiles = [];
    foreach ($imgCheck as $i => [$tmp, $iext]) {
        $f = $uuid . '-' . ($i + 1) . '.' . $iext;
        if ($mover($tmp, DATA_DIR . '/uploads/' . $f)) {
            $imageFiles[] = $f;
        }
    }

    // Take credits and create the job in one transaction
    $pdo = db();
    tx_begin();
    try {
        if (!change_credits((int) $user['id'], -$cost, 'Video job', $uuid)) {
            tx_rollback();
            foreach (array_merge($stored, $imageFiles) as $f) {
                @unlink(DATA_DIR . '/uploads/' . $f);
            }
            return ['ok' => false, 'error' => 'Not enough credits.'];
        }
        $pdo->prepare('INSERT INTO jobs (uuid, user_id, status, preset_id, preset_name, prompt, resolution, duration, cost, input_file, image_files, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$uuid, $user['id'], 'submitting', $presetId, $presetName, $prompt, $res, $duration, $cost, $videoFile, json_encode($imageFiles), now(), now()]);
        tx_commit();
    } catch (Throwable $t) {
        tx_rollback();
        throw $t;
    }

    $job = get_job($uuid);
    $sub = hf_submit($job);
    if ($sub['ok']) {
        $pdo->prepare('UPDATE jobs SET status = "queued", request_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$sub['request_id'], now(), $job['id']]);
    } else {
        fail_job($job, $sub['error']);
    }
    $job = get_job($uuid);
    return $sub['ok'] ? ['ok' => true, 'job' => $job] : ['ok' => false, 'error' => $sub['error'] . ' Your credits were returned.', 'job' => $job];
}

/** Ask Higgsfield where a job stands and finish it when done. Safe to call often. */
function job_refresh(array $job, bool $force = false): array
{
    if (!in_array($job['status'], ['queued', 'in_progress'], true) || $job['request_id'] === '') {
        return $job;
    }
    $pdo = db();
    $st = $pdo->prepare('UPDATE jobs SET last_polled = ? WHERE id = ? AND (CAST(? AS INTEGER) = 1 OR last_polled < ?)');
    $st->execute([now(), $job['id'], $force ? 1 : 0, now() - 4]);
    if ($st->rowCount() !== 1) {
        return $job;
    }

    $r = hf_status($job['request_id']);
    if (!$r['ok']) {
        // Give up only after a long time with no answer
        if (now() - (int) $job['created_at'] > 6 * 3600) {
            fail_job($job, 'The video service did not answer for too long.');
        }
        return get_job($job['uuid']);
    }
    $status = (string) $r['data']['status'];
    if ($status === 'queued' || $status === 'in_progress') {
        $pdo->prepare('UPDATE jobs SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, now(), $job['id']]);
    } elseif ($status === 'completed') {
        $url = (string) ($r['data']['video']['url'] ?? '');
        $lock = $pdo->prepare('UPDATE jobs SET status = "downloading", updated_at = ? WHERE id = ? AND status IN ("queued","in_progress")');
        $lock->execute([now(), $job['id']]);
        if ($lock->rowCount() === 1) {
            $out = $job['uuid'] . '.mp4';
            @set_time_limit(900);
            if ($url !== '' && download_to($url, DATA_DIR . '/outputs/' . $out)) {
                $pdo->prepare('UPDATE jobs SET status = "done", output_file = ?, updated_at = ? WHERE id = ?')->execute([$out, now(), $job['id']]);
                remove_input_files($job);
            } else {
                fail_job($job, 'The video was made but we could not download it.');
            }
        }
    } elseif ($status === 'nsfw') {
        fail_job($job, 'The video service blocked this job (content moderation).');
    } elseif ($status === 'canceled') {
        fail_job($job, 'The job was canceled.');
    } elseif ($status === 'failed') {
        fail_job($job, 'The video service could not finish this job: ' . mb_substr((string) ($r['data']['error'] ?? 'unknown error'), 0, 150));
    }
    return get_job($job['uuid']);
}

function delete_job_files(array $job): void
{
    remove_input_files($job);
    if ($job['output_file'] !== '' && safe_data_name($job['output_file'])) {
        @unlink(DATA_DIR . '/outputs/' . $job['output_file']);
    }
}

function status_label(string $s): string
{
    return match ($s) {
        'submitting' => 'Sending',
        'queued'     => 'In queue',
        'in_progress' => 'Rendering',
        'downloading' => 'Finishing',
        'done'       => 'Ready',
        'failed'     => 'Failed',
        default      => $s,
    };
}

function job_public(array $j): array
{
    return [
        'id'         => $j['uuid'],
        'status'     => $j['status'],
        'label'      => status_label($j['status']),
        'active'     => in_array($j['status'], ACTIVE_STATUSES, true),
        'style'      => $j['preset_name'],
        'resolution' => $j['resolution'],
        'seconds'    => (int) ceil(min((float) $j['duration'], (float) MAX_BILLED_SECONDS)),
        'cost'       => (int) $j['cost'],
        'error'      => $j['error'],
        'refunded'   => (bool) $j['refunded'],
        'has_output' => $j['output_file'] !== '',
        'created'    => time_ago((int) $j['created_at']),
    ];
}

/* ------------------------------------------------------------------ */
/* Stripe (plain cURL, no SDK)                                         */
/* ------------------------------------------------------------------ */

function stripe_configured(): bool
{
    return setting('stripe_secret') !== '';
}

function stripe_request(string $method, string $path, array $params = []): array
{
    $url = 'https://api.stripe.com/v1' . $path;
    $headers = ['Authorization: Bearer ' . setting('stripe_secret'), 'Stripe-Version: 2024-06-20'];
    if ($method === 'GET') {
        return http_json('GET', $params ? $url . '?' . http_build_query($params) : $url, $headers);
    }
    return http_json($method, $url, $headers, $params);
}

function stripe_checkout_create(array $user, int $packIndex): array
{
    $packs = packs();
    if (!stripe_configured() || !isset($packs[$packIndex])) {
        return ['ok' => false, 'error' => 'Payments are not available right now.'];
    }
    $p = $packs[$packIndex];
    $currency = strtolower(setting('currency') ?: 'usd');
    $res = stripe_request('POST', '/checkout/sessions', [
        'mode'                => 'payment',
        'success_url'         => app_url() . '/app.php?page=credits&session_id={CHECKOUT_SESSION_ID}',
        'cancel_url'          => app_url() . '/app.php?page=credits&canceled=1',
        'client_reference_id' => (string) $user['id'],
        'customer_email'      => $user['email'],
        'line_items'          => [[
            'quantity'   => 1,
            'price_data' => [
                'currency'     => $currency,
                'unit_amount'  => (int) $p['price_cents'],
                'product_data' => ['name' => $p['name'] . ' pack: ' . $p['credits'] . ' credits'],
            ],
        ]],
    ]);
    if ($res['code'] !== 200 || empty($res['data']['id']) || empty($res['data']['url'])) {
        log_line('stripe checkout failed: HTTP ' . $res['code'] . ' ' . mb_substr($res['raw'], 0, 300));
        return ['ok' => false, 'error' => 'Could not start the payment. Please try again.'];
    }
    db()->prepare('INSERT INTO payments (session_id, user_id, pack_name, credits, amount_cents, currency, status, created_at) VALUES (?,?,?,?,?,?,"pending",?)')
        ->execute([$res['data']['id'], $user['id'], $p['name'], $p['credits'], $p['price_cents'], $currency, now()]);
    return ['ok' => true, 'url' => $res['data']['url']];
}

/**
 * Give credits for a paid Checkout Session. Uses OUR payment record (not
 * Stripe metadata) for the credit amount, checks the paid amount, and can
 * only ever succeed once per session.
 */
function stripe_fulfill(array $session): bool
{
    $sid = (string) ($session['id'] ?? '');
    if ($sid === '' || ($session['payment_status'] ?? '') !== 'paid') {
        return false;
    }
    $pdo = db();
    tx_begin();
    try {
        $st = $pdo->prepare('SELECT * FROM payments WHERE session_id = ?');
        $st->execute([$sid]);
        $pay = $st->fetch();
        if (!$pay || $pay['status'] !== 'pending'
            || (int) ($session['amount_total'] ?? -1) !== (int) $pay['amount_cents']
            || strtolower((string) ($session['currency'] ?? '')) !== $pay['currency']) {
            tx_rollback();
            return false;
        }
        $pdo->prepare('UPDATE payments SET status = "paid" WHERE id = ?')->execute([$pay['id']]);
        change_credits((int) $pay['user_id'], (int) $pay['credits'], 'Bought ' . $pay['pack_name'] . ' pack', $sid);
        tx_commit();
        return true;
    } catch (Throwable $t) {
        tx_rollback();
        throw $t;
    }
}

function stripe_verify_signature(string $payload, string $header, string $secret, int $tolerance = 300, ?int $nowTs = null): bool
{
    $t = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) === 2) {
            if ($kv[0] === 't') {
                $t = (int) $kv[1];
            } elseif ($kv[0] === 'v1') {
                $sigs[] = $kv[1];
            }
        }
    }
    if ($t === null || !$sigs || $secret === '' || abs(($nowTs ?? now()) - $t) > $tolerance) {
        return false;
    }
    $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
    foreach ($sigs as $s) {
        if (hash_equals($expected, $s)) {
            return true;
        }
    }
    return false;
}

/* ------------------------------------------------------------------ */
/* File streaming with Range support                                   */
/* ------------------------------------------------------------------ */

function stream_file(string $path, string $mime, ?string $downloadName = null): never
{
    $size = (int) filesize($path);
    $start = 0;
    $end = $size - 1;
    $status = 200;
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            if ($m[2] !== '') {
                $end = min($end, (int) $m[2]);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $status = 206;
        header("Content-Range: bytes $start-$end/$size");
    }
    http_response_code($status);
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . ($end - $start + 1));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header('Content-Disposition: ' . ($downloadName ? 'attachment; filename="' . $downloadName . '"' : 'inline'));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        exit;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp)) {
        $chunk = fread($fp, min(65536, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        flush();
    }
    fclose($fp);
    exit;
}

/* ------------------------------------------------------------------ */
/* Page layout                                                         */
/* ------------------------------------------------------------------ */

function page_start(string $title, string $page = '', string $nav = 'site'): void
{
    send_security_headers();
    start_session();
    $u = current_user();
    $f = flash();
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="static/app.css">
</head>
<body data-page="<?= e($page) ?>">
<header class="top">
  <a class="brand" href="index.php"><span class="logo">幻</span><?= e(site_name()) ?></a>
  <nav>
<?php if ($u && $nav === 'app'): ?>
    <a href="app.php?page=create" class="<?= $page === 'create' ? 'on' : '' ?>">Create</a>
    <a href="app.php?page=jobs" class="<?= $page === 'jobs' ? 'on' : '' ?>">My videos</a>
    <a href="app.php?page=credits" class="<?= $page === 'credits' ? 'on' : '' ?>">Credits</a>
<?php if ((int) $u['is_admin']): ?>
    <a href="admin.php">Admin</a>
<?php endif; ?>
<?php elseif ($u && $nav === 'admin'): ?>
    <a href="admin.php?tab=overview" class="<?= $page === 'overview' ? 'on' : '' ?>">Overview</a>
    <a href="admin.php?tab=users" class="<?= $page === 'users' ? 'on' : '' ?>">Users</a>
    <a href="admin.php?tab=jobs" class="<?= $page === 'jobs' ? 'on' : '' ?>">Jobs</a>
    <a href="admin.php?tab=payments" class="<?= $page === 'payments' ? 'on' : '' ?>">Payments</a>
    <a href="admin.php?tab=settings" class="<?= $page === 'settings' ? 'on' : '' ?>">Settings</a>
    <a href="app.php">Back to app</a>
<?php endif; ?>
  </nav>
  <div class="who">
<?php if ($u): ?>
    <span class="chip" title="Your credits"><?= (int) $u['credits'] ?> credits</span>
    <form method="post" action="auth.php?a=logout"><?= csrf_field() ?><button class="link">Sign out</button></form>
<?php else: ?>
    <a class="btn small" href="auth.php?a=login">Sign in with Google</a>
<?php endif; ?>
  </div>
</header>
<main class="wrap">
<?php if ($f): ?>
  <div class="note <?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
<?php endif;
}

function page_end(): void
{
    ?>
</main>
<footer class="foot">
  <span><?= e(site_name()) ?> · Videos are made with the Genjutsu model by Higgsfield. This site is not affiliated with Higgsfield.</span>
</footer>
<script src="static/app.js"></script>
</body>
</html>
<?php
}
