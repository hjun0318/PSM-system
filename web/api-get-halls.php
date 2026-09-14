<?php
ob_start(); 
error_reporting(0); 
session_start();

require_once "db.php";

// API Auth Check: Return JSON instead of an HTML redirect
if (!isset($_SESSION['user_id'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Unauthorized session. Please log in again."]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

$date = $data['date'] ?? '';
$start_time = $data['start_time'] ?? '';
$end_time = $data['end_time'] ?? '';
$required_capacity = intval($data['students'] ?? 0);

if (empty($date) || empty($start_time) || empty($end_time)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing date or time parameters"]);
    exit();
}

$halls_query = "SELECT exam_hall_id, location, capacity, layout_rows, layout_cols FROM exam_hall";
$halls_result = mysqli_query($conn, $halls_query);

if (!$halls_result) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "SQL Error: " . mysqli_error($conn)]);
    exit();
}

$available_halls = [];

while ($hall = mysqli_fetch_assoc($halls_result)) {
    $hall_id = $hall['exam_hall_id'];
    
    $current_session_id = intval($data['session_id'] ?? 0);
    
    $conflict_query = "
        SELECT session_id FROM exam_session 
        WHERE exam_hall_id = $hall_id 
        AND exam_date = '$date'
        AND session_id != $current_session_id 
        AND (
            (start_time <= '$start_time' AND end_time > '$start_time') OR
            (start_time < '$end_time' AND end_time >= '$end_time') OR
            (start_time >= '$start_time' AND end_time <= '$end_time')
        )
        LIMIT 1
    ";
    
    $conflict_result = mysqli_query($conn, $conflict_query);
    // $has_conflict = mysqli_num_rows($conflict_result) > 0;
    $has_capacity = intval($hall['capacity']) >= $required_capacity;
    
    $available_halls[] = [
        "exam_hall_id" => $hall['exam_hall_id'],
        "location" => $hall['location'],
        "capacity" => $hall['capacity'],
        "layout_rows" => $hall['layout_rows'],
        "layout_cols" => $hall['layout_cols'],
        // "is_available" => !$has_conflict && $has_capacity,
        "is_available" => $has_capacity,
        "reason" => !$has_capacity ? "Insufficient capacity" :  "Available"
    ];
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "halls" => $available_halls
]);
exit();
?>