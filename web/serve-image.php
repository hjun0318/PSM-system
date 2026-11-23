<?php
// Set public cache limiter before session_start so PHP doesn't inject no-cache headers
session_cache_limiter('public');
session_cache_expire(1440); // 24 hours
session_start();
include "auth.php";

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit();
}
session_write_close();

// Default to the logged-in user's own ID
$target_uid = $_SESSION['user_id'];

// If admins or invigilators need to view other users (e.g. from attendance/student view)
if (isset($_GET['t'])) {
    $decoded = base64_decode($_GET['t']);
    if (is_numeric($decoded) && in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        $target_uid = intval($decoded);
    }
} elseif (isset($_GET['uid']) && is_numeric($_GET['uid'])) {
    if (in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        $target_uid = intval($_GET['uid']);
    }
}

// Support type=reference: find and serve the reference anchor photo
if (isset($_GET['type']) && $_GET['type'] === 'reference') {
    $ref_dir = "/app/shared/user_face/" . $target_uid . "/reference";
    $found_file = null;
    if (is_dir($ref_dir)) {
        foreach (scandir($ref_dir) as $f) {
            if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png|webp|JPG|PNG)$/i', $f)) {
                $found_file = $ref_dir . "/" . $f;
                break;
            }
        }
    }
    // Strictly serve from reference folder only (never fall back to trained folder)
    if ($found_file && file_exists($found_file)) {
        $mime = mime_content_type($found_file);
        $mtime = filemtime($found_file);
        $etag = '"' . md5($found_file . $mtime . filesize($found_file)) . '"';

        header("Content-Type: " . $mime);
        header("Cache-Control: public, max-age=86400, stale-while-revalidate=604800");
        header("ETag: " . $etag);
        header("Last-Modified: " . gmdate("D, d M Y H:i:s", $mtime) . " GMT");

        if ((isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) ||
            (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtime)) {
            http_response_code(304);
            exit();
        }

        readfile($found_file);
        exit();
    }
    http_response_code(404);
    exit();
}

if (!isset($_GET['file'])) {
    http_response_code(400);
    exit();
}

$file_req = $_GET['file'];

// SECURITY: Prevent directory traversal attacks
if (strpos($file_req, '..') !== false) {
    http_response_code(403);
    exit();
}

$path = "/app/shared/user_face/" . $target_uid . "/" . ltrim($file_req, '/');

if (file_exists($path) && is_file($path)) {
    $mime = mime_content_type($path);
    $mtime = filemtime($path);
    $etag = '"' . md5($path . $mtime . filesize($path)) . '"';

    header("Content-Type: " . $mime);
    header("Cache-Control: public, max-age=86400, stale-while-revalidate=604800");
    header("ETag: " . $etag);
    header("Last-Modified: " . gmdate("D, d M Y H:i:s", $mtime) . " GMT");

    if ((isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) ||
        (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtime)) {
        http_response_code(304);
        exit();
    }

    readfile($path);
} else {
    http_response_code(404);
}
?>