<?php
/**
 * Browser AJAX endpoint for Alert Device status polling, mute toggling, and test buzz triggering.
 */
require_once __DIR__ . "/../db.php";
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit();
}

$role = strtolower($_SESSION['role']);
if ($role === 'exam invigilator') {
    $role = 'invigilator';
}
if (!in_array($role, ['admin', 'administrator', 'invigilator'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
    exit();
}
session_write_close();

$raw = json_decode(file_get_contents('php://input'), true);
if (!is_array($raw)) {
    $raw = [];
}

$action = $_GET['action'] ?? ($raw['action'] ?? ($_POST['action'] ?? 'status'));

// Mark devices offline if heartbeat is older than 35 seconds
mysqli_query($conn, "
    UPDATE alert_device
    SET operational_status = 'offline'
    WHERE LOWER(operational_status) = 'active'
      AND (last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 35 SECOND))
");

if ($action === 'status') {
    $hall_id = isset($_GET['hall_id']) ? intval($_GET['hall_id']) : 0;
    if ($hall_id > 0) {
        $stmt = mysqli_prepare($conn, "
            SELECT d.device_id, d.device_name, d.exam_hall_id, eh.location, d.ip_address, d.port,
                   d.operational_status, d.is_muted, d.last_seen
            FROM alert_device d
            LEFT JOIN exam_hall eh ON d.exam_hall_id = eh.exam_hall_id
            WHERE d.exam_hall_id = ?
            ORDER BY d.device_id ASC
        ");
        mysqli_stmt_bind_param($stmt, "i", $hall_id);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
    } else {
        $res = mysqli_query($conn, "
            SELECT d.device_id, d.device_name, d.exam_hall_id, eh.location, d.ip_address, d.port,
                   d.operational_status, d.is_muted, d.last_seen
            FROM alert_device d
            LEFT JOIN exam_hall eh ON d.exam_hall_id = eh.exam_hall_id
            ORDER BY eh.location ASC, d.device_id ASC
        ");
    }

    $devices = [];
    while ($res && $row = mysqli_fetch_assoc($res)) {
        $devices[] = [
            'device_id' => intval($row['device_id']),
            'device_name' => $row['device_name'],
            'exam_hall_id' => $row['exam_hall_id'] !== null ? intval($row['exam_hall_id']) : null,
            'location' => $row['location'] ?? 'Unassigned',
            'ip_address' => $row['ip_address'] ?? '',
            'port' => intval($row['port'] ?? 80),
            'operational_status' => strtolower($row['operational_status'] ?? 'offline'),
            'is_muted' => intval($row['is_muted'] ?? 0) === 1,
            'last_seen' => $row['last_seen'] ? date('d M Y, g:i:s a', strtotime($row['last_seen'])) : 'Never'
        ];
    }
    echo json_encode(['status' => 'success', 'data' => $devices]);
    exit();
}

if ($action === 'toggle_mute') {
    $device_id = intval($raw['device_id'] ?? ($_POST['device_id'] ?? 0));
    $hall_id = intval($raw['hall_id'] ?? ($_POST['hall_id'] ?? 0));
    $is_muted = isset($raw['is_muted']) ? (intval($raw['is_muted']) ? 1 : 0)
              : (isset($_POST['is_muted']) ? (intval($_POST['is_muted']) ? 1 : 0) : null);

    if ($device_id > 0) {
        if ($is_muted === null) {
            mysqli_query($conn, "UPDATE alert_device SET is_muted = IF(is_muted = 1, 0, 1) WHERE device_id = $device_id");
        } else {
            $st = mysqli_prepare($conn, "UPDATE alert_device SET is_muted = ? WHERE device_id = ?");
            mysqli_stmt_bind_param($st, "ii", $is_muted, $device_id);
            mysqli_stmt_execute($st);
            mysqli_stmt_close($st);
        }
        $q = mysqli_query($conn, "SELECT is_muted FROM alert_device WHERE device_id = $device_id");
        $r = $q ? mysqli_fetch_assoc($q) : null;
        echo json_encode(['status' => 'success', 'device_id' => $device_id, 'is_muted' => ($r && intval($r['is_muted']) === 1)]);
        exit();
    } elseif ($hall_id > 0) {
        $target_mute = ($is_muted === null) ? 1 : $is_muted;
        $st = mysqli_prepare($conn, "UPDATE alert_device SET is_muted = ? WHERE exam_hall_id = ?");
        mysqli_stmt_bind_param($st, "ii", $target_mute, $hall_id);
        mysqli_stmt_execute($st);
        mysqli_stmt_close($st);
        echo json_encode(['status' => 'success', 'hall_id' => $hall_id, 'is_muted' => ($target_mute === 1)]);
        exit();
    }
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id or hall_id']);
    exit();
}

if ($action === 'test') {
    $device_id = intval($raw['device_id'] ?? ($_POST['device_id'] ?? 0));
    $hall_id = intval($raw['hall_id'] ?? ($_POST['hall_id'] ?? 0));
    $alert_type = strtolower(trim($raw['type'] ?? ($_POST['type'] ?? 'test')));
    if (!in_array($alert_type, ['test', 'unknown', 'wrong_hall'], true)) {
        $alert_type = 'test';
    }

    $targets = [];
    if ($device_id > 0) {
        $st = mysqli_prepare($conn, "SELECT device_id, device_name, ip_address, port, api_token FROM alert_device WHERE device_id = ?");
        mysqli_stmt_bind_param($st, "i", $device_id);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        while ($row = mysqli_fetch_assoc($res)) $targets[] = $row;
        mysqli_stmt_close($st);
    } elseif ($hall_id > 0) {
        $st = mysqli_prepare($conn, "SELECT device_id, device_name, ip_address, port, api_token FROM alert_device WHERE exam_hall_id = ? AND is_muted = 0");
        mysqli_stmt_bind_param($st, "i", $hall_id);
        mysqli_stmt_execute($st);
        $res = mysqli_stmt_get_result($st);
        while ($row = mysqli_fetch_assoc($res)) $targets[] = $row;
        mysqli_stmt_close($st);
    }

    if (empty($targets)) {
        echo json_encode(['status' => 'error', 'message' => 'No matching alert device found.']);
        exit();
    }

    $results = [];
    $any_ok = false;
    foreach ($targets as $dev) {
        $ip = trim($dev['ip_address'] ?? '');
        $port = intval($dev['port'] ?? 80);
        if ($ip === '') {
            $results[] = ['device_id' => intval($dev['device_id']), 'ok' => false, 'message' => 'No IP address reported yet (waiting for ESP32 heartbeat).'];
            continue;
        }
        $url = "http://{$ip}:{$port}/buzz?type=" . urlencode($alert_type);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-Device-Token: ' . $dev['api_token']]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        $resp = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($http_code === 200) {
            $any_ok = true;
            $did = intval($dev['device_id']);
            mysqli_query($conn, "UPDATE alert_device SET operational_status = 'active', last_seen = NOW() WHERE device_id = $did");
            $results[] = ['device_id' => $did, 'ok' => true, 'message' => 'Sound triggered successfully.'];
        } else {
            $err_msg = $curl_err ? $curl_err : "HTTP {$http_code}";
            $results[] = ['device_id' => intval($dev['device_id']), 'ok' => false, 'message' => "Device unreachable ({$err_msg})."];
        }
    }

    echo json_encode([
        'status' => $any_ok ? 'success' : 'error',
        'message' => $any_ok ? 'Sound alert sent to ESP32 device.' : ($results[0]['message'] ?? 'Device unreachable.'),
        'results' => $results
    ]);
    exit();
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
