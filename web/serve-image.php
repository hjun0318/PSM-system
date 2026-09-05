<?php
session_start();
include "auth.php";

// Ensure only admins/authorized users can fetch these images
if (!isset($_SESSION['user_id']) || !isset($_GET['uid']) || !isset($_GET['file'])) {
    http_response_code(403);
    exit();
}

$uid = intval($_GET['uid']);
$file = basename($_GET['file']); // basename() strictly prevents directory traversal hacks

$path = "/app/shared/user_face/" . $uid . "/" . $file;

if (file_exists($path)) {
    $mime = mime_content_type($path);
    header("Content-Type: " . $mime);
    header("Cache-Control: public, max-age=86400"); // Cache image for 1 day
    readfile($path);
} else {
    http_response_code(404);
}
?>