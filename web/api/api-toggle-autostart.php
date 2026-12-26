<?php
require_once __DIR__ . "/../db.php";
include __DIR__ . "/../auth.php";
header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
} // <-- This closing brace was missing in your original file!

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['session_id']) && isset($_POST['is_auto_start'])) {
    $session_id = intval($_POST['session_id']);
    $is_auto = intval($_POST['is_auto_start']);
    
    // Update the is_auto_start flag on the parent hall_sitting
    $stmt = mysqli_prepare($conn, "UPDATE hall_sitting hs JOIN exam_session es ON hs.sitting_id = es.sitting_id SET hs.is_auto_start = ? WHERE es.session_id = ?");
    mysqli_stmt_bind_param($stmt, "ii", $is_auto, $session_id);
    
    if (mysqli_stmt_execute($stmt)) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
    }
    mysqli_stmt_close($stmt);
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
}
?>