<?php
ob_start(); 
error_reporting(0); 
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
$session_id = intval($data['session_id'] ?? 0); 

// NEW: Capture time and hall data for overlap checking
$exam_date = $data['exam_date'] ?? '';
$start_time = $data['start_time'] ?? '';
$end_time = $data['end_time'] ?? '';
$hall_id = intval($data['hall_id'] ?? 0);

if (empty($course_code)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing course code"]);
    exit();
}

// 1. Fetch all students enrolled in the course (including user_id for face photo & section_code via FK section_id)
ensure_registered_course_section_column($conn);
$query = "
    SELECT rc.matric_id, u.user_id, u.name, rc.section_id, cs.section_code
    FROM registered_course rc
    JOIN student s ON rc.matric_id = s.matric_id
    JOIN users u ON s.user_id = u.user_id
    LEFT JOIN course_section cs ON rc.section_id = cs.section_id
    WHERE rc.course_code = ?
    ORDER BY cs.section_code ASC, rc.matric_id ASC
";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, "s", $course_code);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$students = [];
while ($row = mysqli_fetch_assoc($result)) {
    $row['uid_token'] = base64_encode((string)$row['user_id']);
    $row['section_code'] = $row['section_code'] !== null ? (string)$row['section_code'] : '';
    $students[] = $row;
}
mysqli_stmt_close($stmt);

// 2. Fetch existing seating arrangements for THIS session (with user_id & section_code)
$allocations = [];
if ($session_id > 0) {
    $seat_query = "
        SELECT esat.matric_id, esat.seat_number, esat.grid_row, esat.grid_col,
               u.user_id, u.name, cs.section_code
        FROM exam_seat esat
        LEFT JOIN student s ON esat.matric_id = s.matric_id
        LEFT JOIN users u ON s.user_id = u.user_id
        LEFT JOIN registered_course rc ON esat.matric_id = rc.matric_id AND rc.course_code = ?
        LEFT JOIN course_section cs ON rc.section_id = cs.section_id
        WHERE esat.session_id = ?
    ";
    $seat_stmt = mysqli_prepare($conn, $seat_query);
    mysqli_stmt_bind_param($seat_stmt, "si", $course_code, $session_id);
    mysqli_stmt_execute($seat_stmt);
    $seat_res = mysqli_stmt_get_result($seat_stmt);
    while ($seat_row = mysqli_fetch_assoc($seat_res)) {
        $seat_row['uid_token'] = !empty($seat_row['user_id']) ? base64_encode((string)$seat_row['user_id']) : '';
        $seat_row['section_code'] = $seat_row['section_code'] !== null ? (string)$seat_row['section_code'] : '';
        $allocations[] = $seat_row;
    }
    mysqli_stmt_close($seat_stmt);
}

// 3. NEW: Fetch Blocked Seats from OVERLAPPING sessions
$other_allocations = [];
if (!empty($exam_date) && !empty($start_time) && !empty($end_time) && $hall_id > 0) {
    $overlap_query = "
        SELECT seat.grid_row, seat.grid_col 
        FROM exam_seat seat
        JOIN exam_session es ON seat.session_id = es.session_id
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        WHERE hs.exam_hall_id = ? 
        AND hs.exam_date = ? 
        AND (hs.start_time < ? AND es.end_time > ?) 
        AND es.session_id != ?
    ";
    
    $overlap_stmt = mysqli_prepare($conn, $overlap_query);
    mysqli_stmt_bind_param($overlap_stmt, "isssi", $hall_id, $exam_date, $end_time, $start_time, $session_id);
    mysqli_stmt_execute($overlap_stmt);
    $overlap_res = mysqli_stmt_get_result($overlap_stmt);
    while ($overlap_row = mysqli_fetch_assoc($overlap_res)) {
        $other_allocations[] = $overlap_row;
    }
    mysqli_stmt_close($overlap_stmt);
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "students" => $students,
    "existing_allocations" => $allocations,
    "other_allocations" => $other_allocations // NEW: Send blocked seats to frontend
]);
exit();
?>