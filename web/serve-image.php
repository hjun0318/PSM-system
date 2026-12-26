<?php
// Authenticated biometric images must NEVER be publicly cached (prevents cross-user / stale CDN caching)
session_start();
include "auth.php";

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    exit();
}

// Capture session values we need, then release session lock immediately so parallel image requests don't queue
$session_uid = intval($_SESSION['user_id']);
$session_role = strtolower($_SESSION['role'] ?? '');
$session_inv_id = $_SESSION['invigilator_id'] ?? null;
session_write_close();

// Default to the logged-in user's own ID
$target_uid = $session_uid;

// If admins or invigilators need to view other users (e.g. from attendance/student view)
if (isset($_GET['t'])) {
    $decoded = base64_decode($_GET['t']);
    if (is_numeric($decoded) && in_array($session_role, ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        $target_uid = intval($decoded);
    }
} elseif (isset($_GET['uid']) && is_numeric($_GET['uid'])) {
    if (in_array($session_role, ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        $target_uid = intval($_GET['uid']);
    }
}

$shared_root = is_dir('/app/shared') ? '/app/shared' : (__DIR__ . '/../shared');

// Support type=avatar: lightweight 96x96 thumbnail for sidebar (supports student reference & invigilator_images)
if (isset($_GET['type']) && $_GET['type'] === 'avatar') {
    $found_file = null;

    // 1. Check user's biometric reference photo
    $ref_dir = $shared_root . "/user_face/" . $target_uid . "/reference";
    if (is_dir($ref_dir)) {
        foreach (scandir($ref_dir) as $f) {
            if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png|webp)$/i', $f)) {
                $found_file = $ref_dir . "/" . $f;
                break;
            }
        }
    }

    // 2. Fallback: Check invigilator_images/{invigilator_id}.*
    if (!$found_file) {
        $inv_id = ($target_uid === $session_uid && !empty($session_inv_id)) ? $session_inv_id : null;
        if (!$inv_id) {
            require_once __DIR__ . "/db.php";
            $st = mysqli_prepare($conn, "SELECT invigilator_id FROM invigilator WHERE user_id = ? LIMIT 1");
            if ($st) {
                mysqli_stmt_bind_param($st, "i", $target_uid);
                mysqli_stmt_execute($st);
                $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
                mysqli_stmt_close($st);
                if ($r && !empty($r['invigilator_id'])) {
                    $inv_id = trim($r['invigilator_id']);
                }
            }
        }
        if ($inv_id) {
            $safe_inv = preg_replace('/[^a-zA-Z0-9._-]/', '', $inv_id);
            $inv_dir = $shared_root . "/invigilator_images";
            foreach (['jpg', 'jpeg', 'png', 'webp', 'JPG', 'JPEG', 'PNG'] as $ext) {
                $cand = $inv_dir . "/" . $safe_inv . "." . $ext;
                if (is_file($cand)) {
                    $found_file = $cand;
                    break;
                }
            }
        }
    }

    if (!$found_file || !is_file($found_file)) {
        http_response_code(404);
        exit();
    }

    $mtime = filemtime($found_file);
    $etag = '"av-' . md5($found_file . $mtime . filesize($found_file)) . '"';
    header("Cache-Control: private, max-age=3600");
    header("ETag: " . $etag);
    header("Last-Modified: " . gmdate("D, d M Y H:i:s", $mtime) . " GMT");

    if ((isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) ||
        (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= $mtime)) {
        http_response_code(304);
        exit();
    }

    // If image is large (> 40 KB) and GD is available, resize to crisp 96x96 JPEG thumbnail (~3 KB)
    if (filesize($found_file) > 40960 && function_exists('imagecreatefromstring')) {
        $raw = @file_get_contents($found_file);
        $src = $raw ? @imagecreatefromstring($raw) : false;
        if ($src) {
            $w = imagesx($src);
            $h = imagesy($src);
            $side = min($w, $h);
            $sx = (int)(($w - $side) / 2);
            $sy = (int)(($h - $side) / 2);
            $dst = imagecreatetruecolor(96, 96);
            imagecopyresampled($dst, $src, 0, 0, $sx, $sy, 96, 96, $side, $side);
            header("Content-Type: image/jpeg");
            imagejpeg($dst, null, 82);
            imagedestroy($src);
            imagedestroy($dst);
            exit();
        }
    }

    header("Content-Type: " . mime_content_type($found_file));
    readfile($found_file);
    exit();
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
        header("Cache-Control: private, no-cache, must-revalidate");
        header("Pragma: no-cache");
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