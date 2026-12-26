<?php
error_reporting(0);
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
require_once __DIR__ . "/../db.php";

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit();
}
session_write_close();

$session_id = intval($_GET['id'] ?? 0);
if ($session_id === 0) {
    echo json_encode(['status' => 'error', 'message' => 'Missing session ID']);
    exit();
}

$events = [];
// Fetch the 50 most recent events for this live session
$query = "SELECT * FROM recognition_event WHERE session_id = ? ORDER BY created_at DESC, id DESC LIMIT 50";
$stmt = mysqli_prepare($conn, $query);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    
    while ($row = mysqli_fetch_assoc($result)) {
        $events[] = [
            'type' => $row['event_type'],
            'matric' => $row['matric_id'] ?? 'N/A',
            'name' => $row['name'] ?? 'Unknown',
            'seat' => $row['seat'] ?? '-',
            'time' => date('h:i:s a', strtotime($row['created_at'])),
            'distance' => $row['distance'] ? number_format($row['distance'], 2) : '-'
        ];
    }
    mysqli_stmt_close($stmt);
}

// Generate a hash so the frontend knows if it needs to redraw the HTML
$latest_hash = md5(json_encode($events));

echo json_encode([
    'status' => 'success',
    'events' => $events,
    'latest_hash' => $latest_hash
]);
?>