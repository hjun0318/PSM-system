<?php
// serve-exam-image.php
error_reporting(0);
session_start();

// 1. Basic Security Check
if (!isset($_SESSION['user_id'])) {
    header("HTTP/1.0 403 Forbidden");
    exit("403 Forbidden: You are not logged in.");
}
session_write_close();

if (!isset($_GET['sid']) || !isset($_GET['file'])) {
    header("HTTP/1.0 400 Bad Request");
    exit("400 Error: Missing Session ID or File name.");
}

$sid = intval($_GET['sid']);
$file = basename($_GET['file']); // Prevents directory traversal hacks
$path = "/app/shared/exam_session/" . $sid . "/" . $file;

// 2. Check if the file exists
if (!file_exists($path)) {
    header("HTTP/1.0 404 Not Found");
    exit("404 Error: The system has not captured a face for this student yet.");
}

// 3. Output the Image
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = ($ext === 'png') ? 'image/png' : 'image/jpeg';

header("Content-Type: " . $mime);
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0"); 
readfile($path);
exit();
?>