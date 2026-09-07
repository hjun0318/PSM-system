<?php
require_once "db.php";
include "auth.php";

date_default_timezone_set('Asia/Kuala_Lumpur');

// Ensure only administrators can trigger this
$user_role = isset($_SESSION['role']) ? strtolower($_SESSION['role']) : '';
if ($user_role !== 'administrator' && $user_role !== 'admin') {
    die("Unauthorized access.");
}

// 1. Find all students who have NO records in the registered_course table
$query = "SELECT u.user_id, s.has_face
          FROM users u
          JOIN student s ON u.user_id = s.user_id
          WHERE s.has_face = 0 
          AND LOWER(u.role) = 'student'";

$result = mysqli_query($conn, $query);

if ($result) {
    $count = 0;
    $message = "System Reminder: You have not registered your face. Please navigate to Face Registration to complete your registration.";
    $type = "Reminder";
    $created_at = date('Y-m-d H:i:s');
    
    while ($row = mysqli_fetch_assoc($result)) {
        $target_user_id = $row['user_id'];
        send_notification($conn, $target_user_id, $message, $type = 'Notice');
        $count++;
    }
    
    // Redirect back to dashboard with a success message
    header("Location: dashboard.php?notif_success=" . $count);
    exit();
} else {
    // Redirect with error
    header("Location: dashboard.php?notif_error=1");
    exit();
}
?>