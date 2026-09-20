<?php
session_start();
include "auth.php";

if (!isset($_SESSION['user_id']) || !isset($_GET['file'])) {
    http_response_code(403);
    exit();
}

// Default to the logged-in user's own ID to hide it from the URL
$target_uid = $_SESSION['user_id'];

// If admins need to view other users from a different dashboard
if (isset($_GET['t'])) {
    $decoded = base64_decode($_GET['t']);
    if (is_numeric($decoded) && in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator'])) {
        $target_uid = intval($decoded);
    }
}

$file_req = $_GET['file'];

// SECURITY: Prevent directory traversal attacks (e.g., passing "../../etc/passwd")
if (strpos($file_req, '..') !== false) {
    http_response_code(403);
    exit();
}

// Safely append the requested file/subfolder to the user's root directory
$path = "/app/shared/user_face/" . $target_uid . "/" . ltrim($file_req, '/');

if (file_exists($path) && is_file($path)) {
    $mime = mime_content_type($path);
    header("Content-Type: " . $mime);
    header("Cache-Control: public, max-age=86400");
    readfile($path);
} else {
    http_response_code(404);
}
?>