<?php
session_start();
require_once "db.php";
include "auth.php";

function deleteDirectory($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return @unlink($dir); 
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return @rmdir($dir); 
}

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized access.");
}

$user_id = $_SESSION['user_id'];
$target_dir = '/app/shared/temp/' . $user_id . '/';

$has_files = isset($_FILES['photos']) && $_FILES['photos']['error'][0] != UPLOAD_ERR_NO_FILE;
$has_webcam = isset($_POST['captured_faces']) && !empty($_POST['captured_faces']);

if ($has_files && $has_webcam) {
    $_SESSION['error_msg'] = "Validation Error: You cannot use both methods. Please use EITHER the webcam OR file upload.";
    header("Location: face-registration-student.php");
    exit();
}

if (!$has_files && !$has_webcam) {
    $_SESSION['error_msg'] = "Validation Error: Please provide exactly 10 photos using the webcam or file upload.";
    header("Location: face-registration-student.php");
    exit();
}

// Clear out old temp folder just in case previous attempts were interrupted
deleteDirectory($target_dir);
mkdir($target_dir, 0755, true);

$uploaded_any = false;

if ($has_files) {
    $total_files = count($_FILES['photos']['name']);
    if ($total_files < 10 || $total_files > 11) {
        $_SESSION['error_msg'] = "Please upload 10 or 11 photos (including face with mask). You uploaded $total_files.";
        header("Location: face-registration-student.php");
        exit();
    }
    for ($i = 0; $i < $total_files; $i++) {
        $tmp_path = $_FILES['photos']['tmp_name'][$i];
        if ($tmp_path != "") {
            $new_path = $target_dir . basename($_FILES['photos']['name'][$i]);
            if (move_uploaded_file($tmp_path, $new_path)) {
                $uploaded_any = true;
            }
        }
    }
}

if ($has_webcam) {
    $total_webcam = count($_POST['captured_faces']);
    $timestamp = time();
    foreach ($_POST['captured_faces'] as $index => $base64_string) {
        $image_parts = explode(";base64,", $base64_string);
        if (count($image_parts) == 2) {
            $image_base64 = base64_decode($image_parts[1]);
            // Step 11 is index 10 (or if 11th image, it represents the mask face capture)
            $is_mask = ($index === 10 || ($total_webcam === 11 && $index === 10));
            $file_name = 'webcam_' . $timestamp . '_' . sprintf('%02d', $index) . ($is_mask ? '_mask.jpg' : '.jpg');
            file_put_contents($target_dir . $file_name, $image_base64);
            $uploaded_any = true;
        }
    }
}

if ($uploaded_any) {
    $payload = json_encode([
        'user_id' => (int)$user_id, 
        'folder_path' => $target_dir
    ]);
    
    $ch = curl_init('http://python:5000/register-face');
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 2); // FAST RETURN: Don't wait for AI to finish
    curl_exec($ch);
    curl_close($ch);

    unset($_SESSION['user_avatar_base64']);
    $_SESSION['success_msg'] = "Your photos have been submitted and are processing in the background. You will receive a notification once verified.";
} else {
    $_SESSION['error_msg'] = "Registration failed. No valid images were received.";
}

header("Location: face-registration-student.php");
exit();
?>