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
require_once "db.php";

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

// --- NEW: WRITE INVIGILATOR ASSIGNMENTS ---
$invigilators = $data['invigilators'] ?? [];

// 1. Clear old invigilators for this session (crucial for edit mode)
mysqli_query($conn, "DELETE FROM session_invigilator WHERE session_id = $final_session_id");

// 2. Insert the updated list of invigilators
if (count($invigilators) > 0) {
    $stmt_inv = mysqli_prepare($conn, "INSERT INTO session_invigilator (session_id, invigilator_id, role) VALUES (?, ?, ?)");
    foreach ($invigilators as $inv) {
        mysqli_stmt_bind_param($stmt_inv, "iss", $final_session_id, $inv['invigilator_id'], $inv['role']);
        mysqli_stmt_execute($stmt_inv);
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
    }
    mysqli_stmt_close($seat_stmt);
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode(["status" => "success"]);
exit();
?>