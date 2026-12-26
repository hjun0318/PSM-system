<?php
error_reporting(0);
session_start();
require_once __DIR__ . "/../db.php";

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$session_id = intval($_POST['session_id'] ?? 0);
$is_auto_start = intval($_POST['is_auto_start'] ?? 0);
$auto_start_time = $_POST['auto_start_time'] ?? null;
$is_auto_end = intval($_POST['is_auto_end'] ?? 0);
$auto_end_time = $_POST['auto_end_time'] ?? null;

if ($session_id === 0) {
    echo json_encode(['success' => false, 'error' => 'Missing session ID']);
    exit();
}

// Option A (Normalized 3NF):
// - exam_session owns per-course auto-end (is_auto_end, auto_end_time)
// - hall_sitting owns shared hall auto-start (is_auto_start, auto_start_time)
$query = "UPDATE exam_session 
          SET is_auto_end = ?, auto_end_time = ? 
          WHERE session_id = ?";
          
$stmt = mysqli_prepare($conn, $query);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, "isi", $is_auto_end, $auto_end_time, $session_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Update parent hall_sitting auto-start settings (automatically shared by all courses in the sitting)
    $s_q = mysqli_query($conn, "SELECT sitting_id FROM exam_session WHERE session_id = $session_id");
    $s_row = $s_q ? mysqli_fetch_assoc($s_q) : null;
    if ($s_row && !empty($s_row['sitting_id'])) {
        $sitting_id = intval($s_row['sitting_id']);
        $hs_stmt = mysqli_prepare($conn, "UPDATE hall_sitting SET is_auto_start = ?, auto_start_time = ? WHERE sitting_id = ?");
        if ($hs_stmt) {
            mysqli_stmt_bind_param($hs_stmt, "isi", $is_auto_start, $auto_start_time, $sitting_id);
            mysqli_stmt_execute($hs_stmt);
            mysqli_stmt_close($hs_stmt);
        }
    }
    
    echo json_encode(['success' => $success]);
} else {
    echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
}
?>