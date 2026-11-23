<?php
require_once __DIR__ . "/../db.php";
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}
session_write_close();

$user_id = $_SESSION['user_id'];

// --- NEW: Handle the request to clear the red dot ---
if (isset($_GET['action']) && $_GET['action'] === 'mark_read') {
    $clear_query = "UPDATE notification SET is_read = 1 WHERE user_id = ? AND is_read = 0";
    $clear_stmt = mysqli_prepare($conn, $clear_query);
    mysqli_stmt_bind_param($clear_stmt, "i", $user_id);
    mysqli_stmt_execute($clear_stmt);
    echo json_encode(["status" => "success"]);
    exit();
}
// ----------------------------------------------------

$last_id = isset($_GET['last_id']) ? intval($_GET['last_id']) : 0;

// 1. Get total unread count for the red dot badge
$query_count = "SELECT COUNT(*) as unread FROM notification WHERE user_id = ? AND is_read = 0";
$stmt = mysqli_prepare($conn, $query_count);
mysqli_stmt_bind_param($stmt, "i", $user_id);
mysqli_stmt_execute($stmt);
$unread_count = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['unread'];
mysqli_stmt_close($stmt);

// 2. Fetch only NEW notifications for the popup alerts
$new_notifs = [];
$max_id = $last_id;

if ($last_id > 0) {
    $query_new = "SELECT notification_id, type, message FROM notification WHERE user_id = ? AND notification_id > ? ORDER BY notification_id ASC";
    $stmt2 = mysqli_prepare($conn, $query_new);
    mysqli_stmt_bind_param($stmt2, "ii", $user_id, $last_id);
    mysqli_stmt_execute($stmt2);
    $result2 = mysqli_stmt_get_result($stmt2);
    
    while ($row = mysqli_fetch_assoc($result2)) {
        $new_notifs[] = $row;
        $max_id = max($max_id, $row['notification_id']);
    }
    mysqli_stmt_close($stmt2);
} else {
    // First load: just get the baseline max ID so we don't spam popups for old alerts
    $query_max = "SELECT MAX(notification_id) as max_id FROM notification WHERE user_id = ?";
    $stmt3 = mysqli_prepare($conn, $query_max);
    mysqli_stmt_bind_param($stmt3, "i", $user_id);
    mysqli_stmt_execute($stmt3);
    $row3 = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt3));
    $max_id = $row3['max_id'] ? $row3['max_id'] : 0;
    mysqli_stmt_close($stmt3);
}

echo json_encode([
    "status" => "success",
    "unread_count" => $unread_count,
    "new_notifications" => $new_notifs,
    "last_id" => $max_id
]);
?>