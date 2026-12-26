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
session_write_close();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_id']) && isset($_POST['is_checked'])) {
    
    $record_id = intval($_POST['record_id']);
    $is_checked = intval($_POST['is_checked']);

    // Look up session_id and student user_id once (used for photo availability & report cache invalidation)
    $info_stmt = mysqli_prepare($conn, "
        SELECT ar.session_id, s.user_id
        FROM attendance_record ar
        JOIN student s ON ar.matric_id = s.matric_id
        WHERE ar.record_id = ?
        LIMIT 1
    ");
    $rec_session_id = 0;
    $rec_student_uid = 0;
    if ($info_stmt) {
        mysqli_stmt_bind_param($info_stmt, "i", $record_id);
        mysqli_stmt_execute($info_stmt);
        $info_row = mysqli_fetch_assoc(mysqli_stmt_get_result($info_stmt));
        mysqli_stmt_close($info_stmt);
        if ($info_row) {
            $rec_session_id = intval($info_row['session_id']);
            $rec_student_uid = intval($info_row['user_id']);
        }
    }
    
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
            $has_capture = false;
            if ($rec_session_id > 0 && $rec_student_uid > 0) {
                $web_root = dirname(__DIR__);
                $project_root = dirname($web_root);
                foreach ([
                    "/app/shared/exam_session/{$rec_session_id}/{$rec_student_uid}.jpg",
                    "{$project_root}/shared/exam_session/{$rec_session_id}/{$rec_student_uid}.jpg",
                    "{$web_root}/shared/exam_session/{$rec_session_id}/{$rec_student_uid}.jpg"
                ] as $cap_path) {
                    if (file_exists($cap_path)) {
                        $has_capture = true;
                        break;
                    }
                }
                @touch(sys_get_temp_dir() . "/psm_report_dirty_{$rec_session_id}");
            }
            // Return success, formatted time, and whether a captured face photo exists
            echo json_encode([
                'success' => true, 
                'timestamp_display' => date("g:i:s A", strtotime($timestamp)),
                'has_capture' => $has_capture,
                'user_id' => $rec_student_uid
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => mysqli_error($conn)]);
        }
        
    } else {
        // Mark as Absent: clear timestamp & leave_time, but preserve any captured face photo on disk
        // so re-ticking the student restores their captured picture instead of permanently losing it.
        ensure_attendance_leave_column($conn);
        $status = 'Absent';
        
        $query = "UPDATE attendance_record 
                  SET status = ?, timestamp = NULL, leave_time = NULL, manual_tick_by_user_id = ? 
                  WHERE record_id = ?";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "sii", $status, $user_id, $record_id);
        
        if (mysqli_stmt_execute($stmt)) {
            if ($rec_session_id > 0) {
                @touch(sys_get_temp_dir() . "/psm_report_dirty_{$rec_session_id}");
            }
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