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

// Update the database with the new separate start and end automation flags
$query = "UPDATE exam_session 
          SET is_auto_start = ?, auto_start_time = ?, is_auto_end = ?, auto_end_time = ? 
          WHERE session_id = ?";
          
$stmt = mysqli_prepare($conn, $query);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, "isisi", $is_auto_start, $auto_start_time, $is_auto_end, $auto_end_time, $session_id);
    $success = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    
    echo json_encode(['success' => $success]);
} else {
    echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
}
?>