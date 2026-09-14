<?php
ob_start(); 
error_reporting(0); 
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
$session_id = intval($data['session_id'] ?? 0); // NEW: Track the current session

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

// 2. Fetch existing seating arrangements if we are editing an active session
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

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "students" => $students,
    "existing_allocations" => $allocations
]);
exit();
?>