<?php
declare(strict_types=1);

/**
 * Tiny local stand-in for the Higgsfield API, used by the tests and for trying
 * the app without spending money. Start it with:
 *   php -S 127.0.0.1:8081 tests/mock-higgsfield.php
 * Then set "API address" in Admin > Settings to http://127.0.0.1:8081
 *
 * Behavior: a job is "in_progress" on the first status check and "completed" on
 * the second. A prompt containing "fail" or "nsfw" ends with that status instead.
 * Set MOCK_OUTPUT=/path/to/video.mp4 to return a real video file as the result.
 */

$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$state  = sys_get_temp_dir() . '/gjs-mock-';

function reply(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($d);
    exit;
}

if (str_starts_with($path, '/out/')) {
    $file = getenv('MOCK_OUTPUT');
    header('Content-Type: video/mp4');
    echo ($file && is_file($file)) ? file_get_contents($file) : 'mock-video-bytes';
    exit;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Key [^:\s]+:\S+$/', $auth)) {
    reply(['detail' => 'Invalid credentials'], 401);
}

if ($method === 'GET' && $path === '/models/higgsfield/genjutsu/restyle/v1.0/presets') {
    reply(['model' => 'higgsfield/genjutsu/restyle/v1.0', 'items' => [
        ['id' => 'c2143317-f28d-4c3c-a0b8-39bd547e08a7', 'name' => 'Cel-Shaded CG Anime', 'preview_url' => ''],
    ]]);
}

if ($method === 'POST' && $path === '/higgsfield/genjutsu/restyle/v1.0') {
    $b = json_decode((string) file_get_contents('php://input'), true) ?: [];
    if (empty($_SERVER['HTTP_IDEMPOTENCY_KEY'])
        || !preg_match('/^[0-9a-f-]{36}$/', (string) ($b['preset_id'] ?? ''))
        || !in_array($b['resolution'] ?? '', ['480p', '720p', '1080p'], true)
        || !is_array($b['image_urls'] ?? null)
        || count($b) !== 5) {
        reply(['detail' => 'Invalid request body'], 422);
    }
    // The real service downloads the video itself, so check that the link works.
    $head = @get_headers((string) ($b['video_url'] ?? ''));
    if (!$head || !str_contains($head[0], '200')) {
        reply(['detail' => 'Could not download video_url'], 422);
    }
    $id = bin2hex(random_bytes(8));
    file_put_contents($state . $id, json_encode(['polls' => 0, 'prompt' => (string) ($b['prompt'] ?? '')]));
    $base = 'http://' . $_SERVER['HTTP_HOST'];
    reply(['status' => 'queued', 'request_id' => $id, 'status_url' => "$base/requests/$id/status", 'cancel_url' => "$base/requests/$id/cancel"], 202);
}

if ($method === 'GET' && preg_match('#^/requests/([0-9a-f]{16})/status$#', $path, $m)) {
    $f = $state . $m[1];
    if (!is_file($f)) {
        reply(['detail' => 'Not found'], 404);
    }
    $s = json_decode((string) file_get_contents($f), true);
    $s['polls']++;
    file_put_contents($f, json_encode($s));
    if ($s['polls'] < 2) {
        reply(['status' => 'in_progress', 'request_id' => $m[1]]);
    }
    if (str_contains($s['prompt'], 'nsfw')) {
        reply(['status' => 'nsfw', 'request_id' => $m[1]]);
    }
    if (str_contains($s['prompt'], 'fail')) {
        reply(['status' => 'failed', 'request_id' => $m[1], 'error' => 'mock failure']);
    }
    reply(['status' => 'completed', 'request_id' => $m[1], 'video' => ['url' => 'http://' . $_SERVER['HTTP_HOST'] . '/out/' . $m[1] . '.mp4']]);
}

reply(['detail' => 'Not found'], 404);
