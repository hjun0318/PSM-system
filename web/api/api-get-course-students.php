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

// 1. Fetch all students enrolled in the course
$query = "
    SELECT rc.matric_id, u.name 
    FROM registered_course rc
    JOIN student s ON rc.matric_id = s.matric_id
    JOIN users u ON s.user_id = u.user_id
    WHERE rc.course_code = ?
    ORDER BY rc.matric_id ASC
";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, "s", $course_code);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$students = [];
while ($row = mysqli_fetch_assoc($result)) {
    $students[] = $row;
}
mysqli_stmt_close($stmt);

// 2. Fetch existing seating arrangements for THIS session
$allocations = [];
if ($session_id > 0) {
    $seat_query = "SELECT matric_id, seat_number, grid_row, grid_col FROM exam_seat WHERE session_id = ?";
    $seat_stmt = mysqli_prepare($conn, $seat_query);
    mysqli_stmt_bind_param($seat_stmt, "i", $session_id);
    mysqli_stmt_execute($seat_stmt);
    $seat_res = mysqli_stmt_get_result($seat_stmt);
    while ($seat_row = mysqli_fetch_assoc($seat_res)) {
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
        WHERE es.exam_hall_id = ? 
        AND es.exam_date = ? 
        AND (es.start_time < ? AND es.end_time > ?) 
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