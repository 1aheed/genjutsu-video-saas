<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
send_security_headers();

$a = (string) ($_GET['a'] ?? '');

/* Signed media for the video service (no login; the signature is the proof) */
if ($a === 'media') {
    $file = (string) ($_GET['f'] ?? '');
    $exp  = (int) ($_GET['e'] ?? 0);
    $sig  = (string) ($_GET['s'] ?? '');
    $path = DATA_DIR . '/uploads/' . $file;
    if (!safe_data_name($file) || $exp < now() || !hash_equals(media_sig($file, $exp), $sig) || !is_file($path)) {
        http_response_code(404);
        exit('Not found');
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'jpg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? 'application/octet-stream';
    stream_file($path, $mime);
}

$user = require_login(true);

/* Finished video for its owner */
if ($a === 'output') {
    $job = get_job((string) ($_GET['id'] ?? ''), (int) $user['id']);
    $path = $job ? DATA_DIR . '/outputs/' . $job['output_file'] : '';
    if (!$job || $job['output_file'] === '' || !safe_data_name($job['output_file']) || !is_file($path)) {
        http_response_code(404);
        exit('Not found');
    }
    stream_file($path, 'video/mp4', isset($_GET['dl']) ? 'video-' . substr($job['uuid'], 0, 8) . '.mp4' : null);
}

/* Job status (the browser polls this) */
if ($a === 'job') {
    $job = get_job((string) ($_GET['id'] ?? ''), (int) $user['id']);
    if (!$job) {
        json_out(['ok' => false, 'error' => 'Not found'], 404);
    }
    session_write_close();
    $job = job_refresh($job);
    json_out(['ok' => true, 'job' => job_public($job)]);
}

/* Everything below changes data */
require_csrf(true);

if ($a === 'create') {
    $limit = ini_bytes((string) ini_get('post_max_size'));
    if (empty($_FILES['video']) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
        json_out(['ok' => false, 'error' => 'The upload is bigger than this server allows (' . ini_get('post_max_size') . '). See the README to raise the limit.'], 413);
    }
    $v = $_FILES['video'] ?? null;
    if (!$v || ($v['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $v['tmp_name'])) {
        $why = ($v['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'The video is bigger than the server upload limit.' : 'Choose a video file.';
        json_out(['ok' => false, 'error' => $why], 400);
    }
    $images = [];
    $im = $_FILES['images'] ?? null;
    if ($im && is_array($im['name'])) {
        foreach ($im['name'] as $i => $name) {
            if (($im['error'][$i] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $im['tmp_name'][$i])) {
                $images[] = [$im['tmp_name'][$i], (string) $name];
            }
        }
    }
    session_write_close();
    @set_time_limit(120);
    $r = job_create($user, [
        'video_tmp'  => $v['tmp_name'],
        'video_name' => $v['name'],
        'images'     => $images,
        'preset_id'  => (string) ($_POST['preset_id'] ?? ''),
        'prompt'     => (string) ($_POST['prompt'] ?? ''),
        'resolution' => (string) ($_POST['resolution'] ?? ''),
    ]);
    if (!$r['ok']) {
        json_out(['ok' => false, 'error' => $r['error']], 422);
    }
    json_out(['ok' => true, 'job' => job_public($r['job'])]);
}

if ($a === 'delete') {
    $job = get_job((string) ($_POST['id'] ?? ''), (int) $user['id']);
    if (!$job || in_array($job['status'], ACTIVE_STATUSES, true)) {
        json_out(['ok' => false, 'error' => 'This video cannot be deleted right now.'], 400);
    }
    delete_job_files($job);
    db()->prepare('DELETE FROM jobs WHERE id = ?')->execute([$job['id']]);
    json_out(['ok' => true]);
}

if ($a === 'checkout') {
    $r = stripe_checkout_create($user, (int) ($_POST['pack'] ?? -1));
    json_out($r, $r['ok'] ? 200 : 400);
}

json_out(['ok' => false, 'error' => 'Unknown action'], 404);
