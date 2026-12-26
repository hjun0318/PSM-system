<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

$role = strtolower(trim($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit();
}
// Release PHP session lock immediately so parallel frame uploads never queue behind each other
session_write_close();

$action = strtolower(trim($_GET['action'] ?? $_POST['action'] ?? 'frame'));
$cam_id = intval($_GET['cam_id'] ?? $_POST['cam_id'] ?? 0);

if ($cam_id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid camera_id']);
    exit();
}

if ($action === 'stop') {
    require_once __DIR__ . '/../db.php';
    ensure_camera_source_type_column($conn);
    $st = mysqli_prepare($conn, "UPDATE camera SET operational_status = 'offline' WHERE camera_id = ? AND (source_type = 'hardware' OR rtsp LIKE 'hardware://%')");
    if ($st) {
        mysqli_stmt_bind_param($st, "i", $cam_id);
        mysqli_stmt_execute($st);
        mysqli_stmt_close($st);
    }
    @unlink("/tmp/psm_hw_cam_hb_{$cam_id}");
    echo json_encode(['ok' => true, 'status' => 'offline']);
    exit();
}

// HOT PATH (0 database connections/queries on ~97% of frames!)
$raw_jpeg = file_get_contents('php://input');
if (!$raw_jpeg || strlen($raw_jpeg) < 200) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty or invalid JPEG frame']);
    exit();
}

// Forward directly to central_ai_engine:5005/ingest_frame/<cam_id>
$ch = curl_init("http://central_ai_engine:5005/ingest_frame/" . $cam_id);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: image/jpeg', 'Expect:']);
curl_setopt($ch, CURLOPT_POSTFIELDS, $raw_jpeg);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TCP_NODELAY, true);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 600);
curl_setopt($ch, CURLOPT_TIMEOUT_MS, 1200);
$resp = curl_exec($ch);
$curl_err = curl_error($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($resp === false || $http_code >= 400) {
    http_response_code(502);
    echo json_encode([
        'ok' => false,
        'error' => $curl_err ?: ("AI engine HTTP " . $http_code . " (restart central_ai_engine if newly updated)")
    ]);
    exit();
}

// Only touch MariaDB once every 5 seconds to refresh operational_status & last_seen
$hb_file = "/tmp/psm_hw_cam_hb_{$cam_id}";
$now = time();
$last_hb = is_file($hb_file) ? @filemtime($hb_file) : 0;
if (($now - $last_hb) >= 5) {
    @touch($hb_file); // Touch first so concurrent frames don't also open DB
    require_once __DIR__ . '/../db.php';
    ensure_camera_source_type_column($conn);
    $upd = mysqli_prepare($conn, "UPDATE camera SET operational_status = 'active', last_seen = NOW() WHERE camera_id = ?");
    if ($upd) {
        mysqli_stmt_bind_param($upd, "i", $cam_id);
        mysqli_stmt_execute($upd);
        mysqli_stmt_close($upd);
    }
}

echo $resp;
