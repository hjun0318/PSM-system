<?php
session_start();
include "auth.php";

if (!isset($_SESSION['user_id']) || !isset($_GET['file'])) {
    http_response_code(403);
    exit();
}

// Default to the logged-in user's own ID to hide it from the URL
$target_uid = $_SESSION['user_id'];

// If admins need to view other users from a different dashboard, they pass a base64 encoded 't' parameter instead of raw 'uid'
if (isset($_GET['t'])) {
    $decoded = base64_decode($_GET['t']);
    if (is_numeric($decoded) && in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator'])) {
        $target_uid = intval($decoded);
    }
}

$file = basename($_GET['file']); 
$path = "/app/shared/user_face/" . $target_uid . "/" . $file;

if (file_exists($path)) {
    $mime = mime_content_type($path);
    header("Content-Type: " . $mime);
    header("Cache-Control: public, max-age=86400");
    readfile($path);
} else {
    http_response_code(404);
}
?>