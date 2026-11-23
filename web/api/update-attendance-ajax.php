<?php
require_once __DIR__ . "/../db.php";
include __DIR__ . "/../auth.php";

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$user_id = intval($_SESSION['user_id']); // The invigilator's ID

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_id']) && isset($_POST['is_checked'])) {
    
    $record_id = intval($_POST['record_id']);
    $is_checked = intval($_POST['is_checked']);
    
    if ($is_checked === 1) {
        date_default_timezone_set('Asia/Kuala_Lumpur');
        // Mark as Attend
        $status = 'Attend';
        $timestamp = date('Y-m-d H:i:s');
        
        $query = "UPDATE attendance_record 
                  SET status = ?, timestamp = ?, manual_tick_by_user_id = ? 
                  WHERE record_id = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "ssii", $status, $timestamp, $user_id, $record_id);
        
        if (mysqli_stmt_execute($stmt)) {
            // Return success and formatted time string for the UI
            echo json_encode([
                'success' => true, 
                'timestamp_display' => date("g:i:s A", strtotime($timestamp))
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
        }
        
    } else {
        // Mark as Absent
        $status = 'Absent';
        
        $query = "UPDATE attendance_record 
                  SET status = ?, timestamp = NULL, manual_tick_by_user_id = ? 
                  WHERE record_id = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "sii", $status, $user_id, $record_id);
        
        if (mysqli_stmt_execute($stmt)) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
        }
    }
    
    mysqli_stmt_close($stmt);
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
}

mysqli_close($conn);
?>