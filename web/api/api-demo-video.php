<?php
ob_start();
@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . "/../db.php";

function demo_json_out($arr, $http_code = 200) {
    if (ob_get_length() !== false) {
        ob_clean();
    }
    http_response_code($http_code);
    header('Content-Type: application/json');
    echo json_encode($arr);
    exit();
}

$role = strtolower(trim($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
    demo_json_out(['ok' => false, 'error' => 'Unauthorized'], 403);
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$shared_root = is_dir('/app/shared') ? '/app/shared' : (dirname(dirname(__DIR__)) . '/shared');
$video_dir = $shared_root . '/accuracy_tests/videos';
if (!is_dir($video_dir)) {
    @mkdir($video_dir, 0777, true);
}

$ai_base = 'http://central_ai_engine:5005';
$action = strtolower(trim($_GET['action'] ?? $_POST['action'] ?? 'list'));

function call_ai_demo($method, $url, $payload = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 6);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload ?: []));
    }
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['ok' => false, 'error' => 'Cannot reach AI Engine: ' . $err];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : ['ok' => false, 'error' => 'Invalid AI Engine response'];
}

function list_mp4_files($dir) {
    $list = [];
    if (is_dir($dir)) {
        foreach (scandir($dir) as $f) {
            if ($f !== '.' && $f !== '..' && preg_match('/\.mp4$/i', $f)) {
                $full = $dir . '/' . $f;
                if (is_file($full)) {
                    $list[] = [
                        'filename' => $f,
                        'size_mb' => round(filesize($full) / (1024 * 1024), 2),
                        'mtime' => filemtime($full)
                    ];
                }
            }
        }
        usort($list, function($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    }
    return $list;
}

if ($action === 'toggle_mode') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $hall_id = intval($input['hall_id'] ?? 0);
    $enabled = !empty($input['enabled']);
    if ($hall_id <= 0) {
        demo_json_out(['ok' => false, 'error' => 'Missing hall_id']);
    }

    $mode_flag = psm_demo_mode_flag_path($hall_id);
    $legacy_flag = "/tmp/psm_demo_mode_hall_{$hall_id}";
    if ($enabled) {
        @file_put_contents($mode_flag, (string)time());
        demo_json_out(['ok' => true, 'demo_mode' => true, 'hall_id' => $hall_id]);
    } else {
        @unlink($mode_flag);
        @unlink($legacy_flag);
        // Clear all demo video overrides for every camera in this hall so normal camera verification resumes immediately
        $cq = mysqli_query($conn, "SELECT camera_id FROM camera WHERE exam_hall_id = {$hall_id}");
        if ($cq) {
            while ($cr = mysqli_fetch_assoc($cq)) {
                $cid = intval($cr['camera_id']);
                @unlink("/tmp/psm_demo_cam_{$cid}");
                call_ai_demo('POST', $ai_base . '/demo_video/clear', ['cam_id' => $cid]);
            }
        }
        demo_json_out(['ok' => true, 'demo_mode' => false, 'hall_id' => $hall_id]);
    }
}

if ($action === 'list') {
    $hall_id = intval($_GET['hall_id'] ?? 0);
    $status = call_ai_demo('GET', $ai_base . '/demo_video/status');
    demo_json_out([
        'ok' => true,
        'demo_mode' => ($hall_id > 0 && is_hall_demo_mode($hall_id)),
        'videos' => list_mp4_files($video_dir),
        'overrides' => $status['overrides'] ?? []
    ]);
}

if ($action === 'upload') {
    if (empty($_FILES['video_file'])) {
        $max_post = ini_get('post_max_size') ?: '50M';
        demo_json_out(['ok' => false, 'error' => "Upload failed or file exceeded server limit ({$max_post}). Please use an MP4 smaller than {$max_post}."]);
    }
    $up_err = intval($_FILES['video_file']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($up_err !== UPLOAD_ERR_OK) {
        $max_up = ini_get('upload_max_filesize') ?: '50M';
        $err_map = [
            UPLOAD_ERR_INI_SIZE => "File exceeds PHP upload_max_filesize ({$max_up}).",
            UPLOAD_ERR_FORM_SIZE => "File exceeds form size limit.",
            UPLOAD_ERR_PARTIAL => "File was only partially uploaded.",
            UPLOAD_ERR_NO_FILE => "No file was uploaded.",
            UPLOAD_ERR_NO_TMP_DIR => "Missing temporary upload folder on server.",
            UPLOAD_ERR_CANT_WRITE => "Server failed to write uploaded file to disk."
        ];
        demo_json_out(['ok' => false, 'error' => $err_map[$up_err] ?? ("Upload error code {$up_err}.")]);
    }
    $orig = basename($_FILES['video_file']['name']);
    if (!preg_match('/\.mp4$/i', $orig)) {
        demo_json_out(['ok' => false, 'error' => 'Only .mp4 video files are supported.']);
    }
    $clean = preg_replace('/[^a-zA-Z0-9._-]/', '_', $orig);
    $dest = $video_dir . '/' . $clean;
    if (!@move_uploaded_file($_FILES['video_file']['tmp_name'], $dest)) {
        demo_json_out(['ok' => false, 'error' => 'Failed to save uploaded video to ' . $video_dir . ' (check folder permissions).']);
    }
    demo_json_out([
        'ok' => true,
        'filename' => $clean,
        'videos' => list_mp4_files($video_dir)
    ]);
}

if ($action === 'set') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $cam_id = intval($input['cam_id'] ?? 0);
    $video_file = basename(trim($input['video_file'] ?? ''));
    if ($cam_id <= 0 || $video_file === '' || !is_file($video_dir . '/' . $video_file)) {
        demo_json_out(['ok' => false, 'error' => 'Please select a valid camera and .mp4 video.']);
    }
    $resp = call_ai_demo('POST', $ai_base . '/demo_video/set', [
        'cam_id' => $cam_id,
        'video_file' => $video_file,
        'loop' => false,
        'autoplay' => false
    ]);
    if (!empty($resp['ok'])) {
        @file_put_contents("/tmp/psm_demo_cam_{$cam_id}", $video_file);
        ensure_camera_source_type_column($conn);
        @mysqli_query($conn, "UPDATE camera SET operational_status = 'active', last_seen = NOW() WHERE camera_id = {$cam_id}");
    }
    demo_json_out($resp);
}

if ($action === 'play' || $action === 'pause' || $action === 'replay') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $cam_id = intval($input['cam_id'] ?? 0);
    if ($cam_id <= 0) {
        demo_json_out(['ok' => false, 'error' => 'Missing cam_id']);
    }
    $resp = call_ai_demo('POST', $ai_base . '/demo_video/' . $action, ['cam_id' => $cam_id]);
    demo_json_out($resp);
}

if ($action === 'clear') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $cam_id = intval($input['cam_id'] ?? 0);
    if ($cam_id <= 0) {
        demo_json_out(['ok' => false, 'error' => 'Missing cam_id']);
    }
    $resp = call_ai_demo('POST', $ai_base . '/demo_video/clear', ['cam_id' => $cam_id]);
    @unlink("/tmp/psm_demo_cam_{$cam_id}");
    demo_json_out($resp);
}

demo_json_out(['ok' => false, 'error' => 'Invalid action']);
