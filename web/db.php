<?php
// 1. Force PHP to use Malaysia time globally for all date() functions
date_default_timezone_set('Asia/Kuala_Lumpur');

$host = "db"; 
$user = "root"; 
$pass = "psm"; 
$dbname = "psm_db"; 

$conn = mysqli_connect($host, $user, $pass, $dbname);

if (!$conn) {
    die("Connection failed: " . mysqli_connect_error());
}

// 2. Force the MariaDB database to use Malaysia time for all NOW() and timestamp inserts
mysqli_query($conn, "SET time_zone = '+08:00'");

function send_notification($conn, $user_id, $message, $type = 'Notice') {
    $created_at = date('Y-m-d H:i:s');
    $stmt = mysqli_prepare($conn, "INSERT INTO notification (user_id, message, type, created_at) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "isss", $user_id, $message, $type, $created_at);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}
?>