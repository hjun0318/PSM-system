<?php
session_start();
require_once __DIR__ . "/../db.php";

header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);
$hall_id = intval($data['hall_id'] ?? 0);
$location = trim($data['location'] ?? '');
$capacity = intval($data['capacity'] ?? 0);
$rows = intval($data['layout_rows'] ?? 0);
$cols = intval($data['layout_cols'] ?? 0);

if (empty($location) || $capacity <= 0 || $rows <= 0 || $cols <= 0) {
    echo json_encode(["status" => "error", "message" => "Invalid input data."]);
    exit();
}

if ($hall_id > 0) {
    // Update existing hall
    $stmt = mysqli_prepare($conn, "UPDATE exam_hall SET location=?, capacity=?, layout_rows=?, layout_cols=? WHERE exam_hall_id=?");
    mysqli_stmt_bind_param($stmt, "siiii", $location, $capacity, $rows, $cols, $hall_id);
} else {
    // Add new hall
    $stmt = mysqli_prepare($conn, "INSERT INTO exam_hall (location, capacity, layout_rows, layout_cols) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "siii", $location, $capacity, $rows, $cols);
}

if (mysqli_stmt_execute($stmt)) {
    echo json_encode(["status" => "success"]);
} else {
    echo json_encode(["status" => "error", "message" => "Database error: " . mysqli_error($conn)]);
}
mysqli_stmt_close($stmt);
?>