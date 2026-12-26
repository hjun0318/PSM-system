<?php
/**
 * ESP32 Alert Device Heartbeat Endpoint.
 * Called on boot and periodically (~30s) by each ESP32 buzzer unit to report its
 * current LAN IP address and keep its operational_status marked 'active'.
 * Authenticates via device_id + X-Device-Token header (constant-time hash_equals).
 */
require_once __DIR__ . "/../db.php";
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'POST required']);
    exit();
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$device_id = intval($data['device_id'] ?? 0);

// Read token robustly from HTTP_X_DEVICE_TOKEN, getallheaders() (case-insensitive), or JSON body
$token = trim((string)($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));
if ($token === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $h_name => $h_val) {
        if (strcasecmp($h_name, 'X-Device-Token') === 0) {
            $token = trim((string)$h_val);
            break;
        }
    }
}
if ($token === '') {
    $token = trim((string)($data['api_token'] ?? ''));
}

$reported_ip = trim((string)($data['ip_address'] ?? ($data['ip'] ?? '')));
$port = intval($data['port'] ?? 80);
if ($port <= 0 || $port > 65535) {
    $port = 80;
}

if ($token === '') {
    error_log("[HEARTBEAT 401] Missing X-Device-Token (device_id={$device_id}, reported_ip={$reported_ip})");
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Missing X-Device-Token']);
    exit();
}

// 1. Primary lookup by device_id
$device = null;
if ($device_id > 0) {
    $stmt = mysqli_prepare($conn, "SELECT device_id, api_token, exam_hall_id, is_muted, ip_address FROM alert_device WHERE device_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $device_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($row && hash_equals((string)$row['api_token'], $token)) {
        $device = $row;
    }
}

// 2. Fallback lookup by unique api_token (handles cases where device_id changed after re-creating/restoring)
if (!$device) {
    $stmt = mysqli_prepare($conn, "SELECT device_id, api_token, exam_hall_id, is_muted, ip_address FROM alert_device WHERE api_token = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "s", $token);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($row && hash_equals((string)$row['api_token'], $token)) {
        $device = $row;
        $device_id = intval($row['device_id']);
    }
}

if (!$device) {
    $tok_prefix = substr($token, 0, 6);
    error_log("[HEARTBEAT 401] Unauthorized token (received device_id={$device_id}, token_prefix={$tok_prefix}..., reported_ip={$reported_ip}, db={$dbname})");
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized device token']);
    exit();
}

// Validate reported LAN IP; reject empty / 0.0.0.0 so we never corrupt a valid stored IP
$is_valid_reported = (
    $reported_ip !== '' &&
    $reported_ip !== '0.0.0.0' &&
    strlen($reported_ip) <= 64 &&
    preg_match('/^[a-zA-Z0-9.\-:]+$/', $reported_ip)
);

if ($is_valid_reported) {
    $ip_address = $reported_ip;
} elseif (!empty($device['ip_address'])) {
    $ip_address = $device['ip_address'];
} else {
    $ip_address = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
}

$upd = mysqli_prepare($conn, "
    UPDATE alert_device
    SET ip_address = ?, port = ?, operational_status = 'active', last_seen = NOW()
    WHERE device_id = ?
");
mysqli_stmt_bind_param($upd, "sii", $ip_address, $port, $device_id);
$ok = mysqli_stmt_execute($upd);
mysqli_stmt_close($upd);

if (!$ok) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to update heartbeat']);
    exit();
}

echo json_encode([
    'status' => 'success',
    'device_id' => $device_id,
    'exam_hall_id' => $device['exam_hall_id'] !== null ? intval($device['exam_hall_id']) : null,
    'is_muted' => intval($device['is_muted']),
    'ip_address' => $ip_address,
    'port' => $port,
    'recommended_interval_ms' => 10000
]);
