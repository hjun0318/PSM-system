<?php
ob_start(); 
error_reporting(E_ALL); 
ini_set('display_errors', 1);

function jsonErrorHandler($errno, $errstr, $errfile, $errline) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "PHP Error: $errstr on line $errline"]);
    exit();
}
set_error_handler("jsonErrorHandler");
set_exception_handler(function($e) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Exception: " . $e->getMessage()]);
    exit();
});

session_start();
require_once __DIR__ . "/../db.php";

if (!isset($_SESSION['user_id'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Unauthorized session. Please log in again."]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

$course_code = $data['course_code'] ?? '';
$exam_date = $data['exam_date'] ?? '';
$start_time = $data['start_time'] ?? '';
$end_time = $data['end_time'] ?? '';
$exam_hall_id = intval($data['exam_hall_id'] ?? 0);
$allocations = $data['allocations'] ?? [];
$session_id = intval($data['session_id'] ?? 0);

if (empty($course_code) || empty($exam_date) || empty($start_time) || empty($exam_hall_id)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing required scheduling fields."]);
    exit();
}

// Validation: Cannot schedule a new exam session if there are 0 registered students
if ($session_id <= 0) {
    $sc_stmt = mysqli_prepare($conn, "SELECT COUNT(*) as cnt FROM registered_course WHERE course_code = ?");
    mysqli_stmt_bind_param($sc_stmt, "s", $course_code);
    mysqli_stmt_execute($sc_stmt);
    $sc_res = mysqli_stmt_get_result($sc_stmt);
    $sc_row = mysqli_fetch_assoc($sc_res);
    mysqli_stmt_close($sc_stmt);
    
    if (intval($sc_row['cnt'] ?? 0) <= 0) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Cannot schedule exam: There are no registered students for course " . $course_code . "."]);
        exit();
    }
}

$final_session_id = 0;

// Update the permanent physical layout of the Exam Hall based on Admin edits
$hall_capacity = intval($data['hall_capacity'] ?? 0);
$hall_rows = intval($data['hall_rows'] ?? 0);
$hall_cols = intval($data['hall_cols'] ?? 0);

if ($hall_capacity > 0 && $hall_rows > 0 && $hall_cols > 0) {
    $update_hall = "UPDATE exam_hall SET capacity=?, layout_rows=?, layout_cols=? WHERE exam_hall_id=?";
    $h_stmt = mysqli_prepare($conn, $update_hall);
    if ($h_stmt) {
        mysqli_stmt_bind_param($h_stmt, "iiii", $hall_capacity, $hall_rows, $hall_cols, $exam_hall_id);
        mysqli_stmt_execute($h_stmt);
        mysqli_stmt_close($h_stmt);
    }
}

if ($session_id > 0) {
    // EDIT MODE: Update existing session to preserve attendance records
    $update_query = "UPDATE exam_session SET course_code=?, exam_date=?, start_time=?, end_time=?, exam_hall_id=? WHERE session_id=?";
    $stmt = mysqli_prepare($conn, $update_query);
    if (!$stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Update Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    mysqli_stmt_bind_param($stmt, "ssssii", $course_code, $exam_date, $start_time, $end_time, $exam_hall_id, $session_id);
    if (!mysqli_stmt_execute($stmt)) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Update Error: " . mysqli_error($conn)]);
        exit();
    }
    mysqli_stmt_close($stmt);
    
    // Clear only the old seats so we can write the new grid
    $del_seats = "DELETE FROM exam_seat WHERE session_id=?";
    $del_stmt = mysqli_prepare($conn, $del_seats);
    mysqli_stmt_bind_param($del_stmt, "i", $session_id);
    mysqli_stmt_execute($del_stmt);
    mysqli_stmt_close($del_stmt);
    
    $final_session_id = $session_id;

} else {
    // CREATE MODE: Insert new session (FIXED: Added is_auto_end)
    $insert_query = "INSERT INTO exam_session (course_code, exam_date, start_time, end_time, exam_hall_id, status, is_auto_start, is_auto_end) VALUES (?, ?, ?, ?, ?, 'Scheduled', 0, 0)";
    $stmt = mysqli_prepare($conn, $insert_query);
    if (!$stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Insert Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    mysqli_stmt_bind_param($stmt, "ssssi", $course_code, $exam_date, $start_time, $end_time, $exam_hall_id);
    if (!mysqli_stmt_execute($stmt)) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Insert Error: " . mysqli_error($conn)]);
        exit();
    }
    
    $final_session_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
}

// --- VALIDATE & WRITE INVIGILATOR ASSIGNMENTS ---
$invigilators = $data['invigilators'] ?? [];

// Conflict check: ensure no assigned invigilator is booked in a DIFFERENT exam hall at this time
if (count($invigilators) > 0) {
    foreach ($invigilators as $inv) {
        $inv_id = $inv['invigilator_id'];
        $chk_stmt = mysqli_prepare($conn, "
            SELECT es.course_code, eh.location, u.name 
            FROM session_invigilator si
            JOIN exam_session es ON si.session_id = es.session_id
            JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
            JOIN invigilator i ON si.invigilator_id = i.invigilator_id
            JOIN users u ON i.user_id = u.user_id
            WHERE si.invigilator_id = ? 
              AND es.exam_date = ? 
              AND es.start_time < CAST(? AS TIME) 
              AND es.end_time > CAST(? AS TIME)
              AND es.session_id != ?
              AND es.exam_hall_id != ?
            LIMIT 1
        ");
        if ($chk_stmt) {
            mysqli_stmt_bind_param($chk_stmt, "ssssii", $inv_id, $exam_date, $end_time, $start_time, $final_session_id, $exam_hall_id);
            mysqli_stmt_execute($chk_stmt);
            $chk_res = mysqli_stmt_get_result($chk_stmt);
            if ($conflict = mysqli_fetch_assoc($chk_res)) {
                ob_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    "status" => "error", 
                    "message" => "Invigilator conflict: {$conflict['name']} is already assigned to {$conflict['course_code']} at {$conflict['location']} at this time."
                ]);
                exit();
            }
            mysqli_stmt_close($chk_stmt);
        }
    }
}

// 1. Clear old invigilators for this session (crucial for edit mode)
mysqli_query($conn, "DELETE FROM session_invigilator WHERE session_id = $final_session_id");

// 2. Insert the updated list of invigilators
if (count($invigilators) > 0) {
    $stmt_inv = mysqli_prepare($conn, "INSERT INTO session_invigilator (session_id, invigilator_id, role) VALUES (?, ?, ?)");
    foreach ($invigilators as $inv) {
        mysqli_stmt_bind_param($stmt_inv, "iss", $final_session_id, $inv['invigilator_id'], $inv['role']);
        mysqli_stmt_execute($stmt_inv);

        // Send notification to invigilator
        $u_stmt = mysqli_prepare($conn, "SELECT user_id FROM invigilator WHERE invigilator_id = ?");
        if ($u_stmt) {
            mysqli_stmt_bind_param($u_stmt, "s", $inv['invigilator_id']);
            mysqli_stmt_execute($u_stmt);
            $u_res = mysqli_stmt_get_result($u_stmt);
            if ($u_row = mysqli_fetch_assoc($u_res)) {
                $msg = "You have been assigned as {$inv['role']} for {$course_code} exam on " . date('d M Y', strtotime($exam_date)) . " ({$start_time} - {$end_time}).";
                send_notification($conn, $u_row['user_id'], $msg, "Exam Assignment");
            }
            mysqli_stmt_close($u_stmt);
        }
    }
    mysqli_stmt_close($stmt_inv);
}

// Write the Seat Allocations
if (count($allocations) > 0) {
    $insert_seat_query = "INSERT INTO exam_seat (session_id, matric_id, seat_number, grid_row, grid_col) VALUES (?, ?, ?, ?, ?)";
    $seat_stmt = mysqli_prepare($conn, $insert_seat_query);
    
    if (!$seat_stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Seat Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    foreach ($allocations as $seat) {
        $matric = $seat['matric_id'];
        $seat_num = strval($seat['seat_number']);
        $g_row = intval($seat['grid_row']);
        $g_col = intval($seat['grid_col']);
        
        mysqli_stmt_bind_param($seat_stmt, "issii", $final_session_id, $matric, $seat_num, $g_row, $g_col);
        
        if (!mysqli_stmt_execute($seat_stmt)) {
            ob_clean();
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => "Seat Insert Error for $matric: " . mysqli_error($conn)]);
            exit();
        }

        // Send schedule notification to student
        $st_stmt = mysqli_prepare($conn, "SELECT user_id FROM student WHERE matric_id = ?");
        if ($st_stmt) {
            mysqli_stmt_bind_param($st_stmt, "s", $matric);
            mysqli_stmt_execute($st_stmt);
            $st_res = mysqli_stmt_get_result($st_stmt);
            if ($st_row = mysqli_fetch_assoc($st_res)) {
                $msg = "Your {$course_code} exam has been scheduled on " . date('d M Y', strtotime($exam_date)) . " ({$start_time} - {$end_time}) at Seat {$seat_num}.";
                send_notification($conn, $st_row['user_id'], $msg, "Exam Schedule");
            }
            mysqli_stmt_close($st_stmt);
        }
    }
    mysqli_stmt_close($seat_stmt);
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode(["status" => "success"]);
exit();
?>