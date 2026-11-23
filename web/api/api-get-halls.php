<?php
ob_start(); 
error_reporting(0); 
session_start();

require_once __DIR__ . "/../db.php";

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
$current_session_id = intval($data['session_id'] ?? 0);

if (empty($date) || empty($start_time) || empty($end_time)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing date or time parameters"]);
    exit();
}

// Fetch all halls and calculate occupied seats based on overlapping sessions
$query = "
    SELECT eh.exam_hall_id, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols,
        COALESCE((
            SELECT COUNT(seat.seat_number) 
            FROM exam_seat seat
            JOIN exam_session es ON seat.session_id = es.session_id
            WHERE es.exam_hall_id = eh.exam_hall_id 
            AND es.exam_date = ? 
            AND (es.start_time < ? AND es.end_time > ?) 
            AND es.session_id != ?
        ), 0) as occupied_seats
    FROM exam_hall eh
    ORDER BY eh.capacity ASC
";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, "sssi", $date, $end_time, $start_time, $current_session_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$available_halls = [];

while ($row = mysqli_fetch_assoc($result)) {
    $remaining_capacity = $row['capacity'] - $row['occupied_seats'];
    
    $is_available = true;
    $reason = "Available";

    // Block the hall if the remaining seats can't fit this specific course
    if ($remaining_capacity < $required_capacity) {
        $is_available = false;
        $reason = "Insufficient capacity (" . $remaining_capacity . " left)";
    }

    $available_halls[] = [
        "exam_hall_id" => $row['exam_hall_id'],
        "location" => $row['location'],
        "total_capacity" => $row['capacity'], // JS needs this to validate the grid layout
        "remaining_capacity" => $remaining_capacity,
        "layout_rows" => $row['layout_rows'],
        "layout_cols" => $row['layout_cols'],
        "is_available" => $is_available,
        "reason" => $reason
    ];
}
mysqli_stmt_close($stmt);

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "halls" => $available_halls
]);
exit();
?>