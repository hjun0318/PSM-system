<?php
require_once __DIR__ . "/../db.php";
header('Content-Type: application/json');

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit();
}

// Read and decode the incoming JSON payload
$input = file_get_contents('php://input');
$data = json_decode($input, true);

// Validate required fields
if (!isset($data['user_id']) || !isset($data['message']) || !isset($data['type'])) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Missing required fields: user_id, message, or type"]);
    exit();
}

$target_user_id = intval($data['user_id']);
$message = trim($data['message']);
$type = trim($data['type']);
$created_at = date('Y-m-d H:i:s'); 

// Insert the notification
$query = "INSERT INTO notification (user_id, message, type, created_at) VALUES (?, ?, ?, ?)";
$stmt = mysqli_prepare($conn, $query);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, "isss", $target_user_id, $message, $type, $created_at);
    
    if (mysqli_stmt_execute($stmt)) {
        http_response_code(201);
        echo json_encode(["status" => "success", "message" => "Notification triggered successfully"]);
    } else {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database insertion failed"]);
    }
    mysqli_stmt_close($stmt);
} else {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Failed to prepare statement"]);
}
?>