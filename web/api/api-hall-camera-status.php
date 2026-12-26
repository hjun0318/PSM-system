<?php
ob_start();
@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . "/../db.php";

function cam_status_out($arr, $code = 200) {
    if (ob_get_length() !== false) {
        ob_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($arr);
    exit();
}

if (!isset($_SESSION['user_id'])) {
    cam_status_out(['status' => 'error', 'message' => 'Unauthorized'], 403);
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$hall_id = isset($_GET['hall_id']) ? intval($_GET['hall_id']) : 0;
$live_ping = isset($_GET['ping']) && intval($_GET['ping']) === 1;

if ($hall_id <= 0) {
    cam_status_out(['status' => 'error', 'message' => 'Missing hall_id']);
}

ensure_camera_source_type_column($conn);

$stmt = mysqli_prepare($conn, "
    SELECT camera_id, rtsp, COALESCE(source_type, 'rtsp') AS source_type, type, operational_status,
           TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age_sec
    FROM camera
    WHERE exam_hall_id = ?
    ORDER BY camera_id ASC
");
if (!$stmt) {
    cam_status_out(['status' => 'error', 'message' => 'DB error: ' . mysqli_error($conn)]);
}
mysqli_stmt_bind_param($stmt, "i", $hall_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);

$cameras = [];
$online_total = 0;
$online_attendance = 0;
$online_temp_leave = 0;
$hall_demo_mode = is_hall_demo_mode($hall_id);
$has_demo_cam = $hall_demo_mode;

while ($cam = mysqli_fetch_assoc($res)) {
    $cid = intval($cam['camera_id']);
    $rtsp = trim($cam['rtsp'] ?? '');
    $src_type = strtolower(trim($cam['source_type'] ?? 'rtsp'));
    $is_hw = ($src_type === 'hardware' || stripos($rtsp, 'hardware://') === 0);
    $role_raw = strtolower(trim($cam['type'] ?? 'attendance'));
    $role_label = ($role_raw === 'temp leave') ? 'Temp Leave' : 'Attendance';
    $age_sec = isset($cam['age_sec']) && $cam['age_sec'] !== null ? intval($cam['age_sec']) : 999999;

    $has_mp4 = $hall_demo_mode && is_file("/tmp/psm_demo_cam_{$cid}");
    $is_online = false;
    if ($hall_demo_mode) {
        $is_online = true;
    } elseif ($is_hw) {
        $hb_file = "/tmp/psm_hw_cam_hb_{$cid}";
        $hb_fresh = is_file($hb_file) && ((time() - @filemtime($hb_file)) <= 15);
        $is_online = ($hb_fresh || (strtolower(trim($cam['operational_status'] ?? '')) === 'active' && $age_sec <= 15));
    } elseif ($live_ping) {
        $parsed = parse_url($rtsp);
        $host = $parsed['host'] ?? '';
        $scheme = strtolower($parsed['scheme'] ?? 'http');
        $port = $parsed['port'] ?? ($scheme === 'rtsp' ? 554 : 80);
        if ($host) {
            $fp = @fsockopen($host, $port, $errno, $errstr, 1);
            if ($fp) {
                fclose($fp);
                $is_online = true;
            }
        }
        $st_str = $is_online ? 'active' : 'offline';
        @mysqli_query($conn, "UPDATE camera SET operational_status = '{$st_str}' WHERE camera_id = {$cid}");
    } else {
        $is_online = (strtolower(trim($cam['operational_status'] ?? '')) === 'active');
    }

    if ($is_online) {
        $online_total++;
        if ($role_raw === 'temp leave') {
            $online_temp_leave++;
        } else {
            $online_attendance++;
        }
    }

    $cameras[] = [
        'camera_id' => $cid,
        'role' => $role_label,
        'source_type' => $has_mp4 ? 'Demo MP4' : ($hall_demo_mode ? 'Demo Mode' : ($is_hw ? 'Hardware' : 'RTSP')),
        'is_online' => $is_online,
        'status' => $is_online ? 'Online' : 'Offline'
    ];
}
mysqli_stmt_close($stmt);

cam_status_out([
    'status' => 'success',
    'total' => count($cameras),
    'online_total' => $online_total,
    'online_attendance' => $online_attendance,
    'online_temp_leave' => $online_temp_leave,
    'has_demo_cam' => $has_demo_cam,
    'cameras' => $cameras
]);
