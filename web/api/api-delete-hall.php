<?php
session_start();
require_once __DIR__ . "/../db.php";
header('Content-Type: application/json');

$role = strtolower(trim($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, ['admin', 'administrator'], true)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized: Admin access required.']);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);
$hall_id = intval($data['exam_hall_id'] ?? $_POST['exam_hall_id'] ?? 0);

if ($hall_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid exam hall ID.']);
    exit();
}

// Fetch hall info
$h_stmt = mysqli_prepare($conn, "SELECT exam_hall_id, location FROM exam_hall WHERE exam_hall_id = ? LIMIT 1");
mysqli_stmt_bind_param($h_stmt, "i", $hall_id);
mysqli_stmt_execute($h_stmt);
$hall = mysqli_fetch_assoc(mysqli_stmt_get_result($h_stmt));
mysqli_stmt_close($h_stmt);

if (!$hall) {
    echo json_encode(['status' => 'error', 'message' => 'Exam hall not found.']);
    exit();
}
$hall_name = $hall['location'];

// Safety check 1: Block deletion if any exam_session uses this hall
$es_cnt_res = mysqli_query($conn, "SELECT COUNT(*) AS c FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE hs.exam_hall_id = {$hall_id}");
$es_cnt = $es_cnt_res ? intval(mysqli_fetch_assoc($es_cnt_res)['c']) : 0;
if ($es_cnt > 0) {
    echo json_encode([
        'status' => 'error',
        'message' => "Cannot delete '{$hall_name}': It is linked to {$es_cnt} exam session(s). Please delete or reassign those sessions first."
    ]);
    exit();
}

// Safety check 2: Block deletion if any camera or alert_device is still assigned to this hall
$cam_cnt_res = mysqli_query($conn, "SELECT COUNT(*) AS c FROM camera WHERE exam_hall_id = {$hall_id}");
$cam_cnt = $cam_cnt_res ? intval(mysqli_fetch_assoc($cam_cnt_res)['c']) : 0;

$dev_cnt = 0;
$dev_tbl = @mysqli_query($conn, "SHOW TABLES LIKE 'alert_device'");
if ($dev_tbl && mysqli_num_rows($dev_tbl) > 0) {
    $dev_cnt_res = mysqli_query($conn, "SELECT COUNT(*) AS c FROM alert_device WHERE exam_hall_id = {$hall_id}");
    $dev_cnt = $dev_cnt_res ? intval(mysqli_fetch_assoc($dev_cnt_res)['c']) : 0;
}

if ($cam_cnt > 0 || $dev_cnt > 0) {
    $parts = [];
    if ($cam_cnt > 0) $parts[] = "{$cam_cnt} camera(s)";
    if ($dev_cnt > 0) $parts[] = "{$dev_cnt} alert device(s)";
    echo json_encode([
        'status' => 'error',
        'message' => "Cannot delete '{$hall_name}': Still assigned to " . implode(' and ', $parts) . ". Please reassign or remove them first."
    ]);
    exit();
}

// Clean up any empty hall_sitting rows for this hall, then delete the hall
@mysqli_query($conn, "DELETE FROM hall_sitting WHERE exam_hall_id = {$hall_id}");

$del_stmt = mysqli_prepare($conn, "DELETE FROM exam_hall WHERE exam_hall_id = ?");
mysqli_stmt_bind_param($del_stmt, "i", $hall_id);
if (mysqli_stmt_execute($del_stmt)) {
    mysqli_stmt_close($del_stmt);
    echo json_encode(['status' => 'success', 'message' => "Exam hall '{$hall_name}' deleted successfully."]);
} else {
    $err = mysqli_error($conn);
    mysqli_stmt_close($del_stmt);
    echo json_encode(['status' => 'error', 'message' => "Failed to delete exam hall: {$err}"]);
}
