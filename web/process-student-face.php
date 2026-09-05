<?php
session_start();
require_once "db.php";
include "auth.php";

// Helper function to safely delete a folder and its contents
function deleteDirectory($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return @unlink($dir); // Added @ to suppress permission warnings
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return @rmdir($dir); // Added @ to suppress permission warnings
}

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized access.");
}

$user_id = $_SESSION['user_id'];
$target_dir = '/app/shared/temp/' . $user_id . '/';

// 1. Validation: Determine which methods were submitted
$has_files = isset($_FILES['photos']) && $_FILES['photos']['error'][0] != UPLOAD_ERR_NO_FILE;
$has_webcam = isset($_POST['captured_faces']) && !empty($_POST['captured_faces']);

// 2. Enforce "One Method Only" Rule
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

// 3. Clean Slate: If user re-registers, delete old data FIRST
$stmt_check = mysqli_prepare($conn, "SELECT has_face FROM student WHERE user_id = ?");
mysqli_stmt_bind_param($stmt_check, "i", $user_id);
mysqli_stmt_execute($stmt_check);
$student_data = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_check));
mysqli_stmt_close($stmt_check);

if ($student_data && $student_data['has_face'] == 1) {
    // A. Delete old facial embedding matrix from Database
    $stmt_del = mysqli_prepare($conn, "DELETE FROM facial_embedding WHERE user_id = ?");
    mysqli_stmt_bind_param($stmt_del, "i", $user_id);
    mysqli_stmt_execute($stmt_del);
    mysqli_stmt_close($stmt_del);
    
    // B. Delete old archived photos from the permanent shared folder
    $old_archive_dir = '/app/shared/user_face/' . $user_id;
    deleteDirectory($old_archive_dir);
}

// Clear out old temp folder just in case previous attempts were interrupted
deleteDirectory($target_dir);
mkdir($target_dir, 0755, true);

$uploaded_any = false;

// 3. Handle File Uploads (Only if webcam was NOT used)
if ($has_files) {
    $total_files = count($_FILES['photos']['name']);
    
    // Optional: Enforce exactly 10 photos
    if ($total_files !== 10) {
        $_SESSION['error_msg'] = "Please upload exactly 10 photos. You uploaded $total_files.";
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

// 4. Handle Webcam Photos (Only if files were NOT uploaded)
if ($has_webcam) {
    foreach ($_POST['captured_faces'] as $index => $base64_string) {
        $image_parts = explode(";base64,", $base64_string);
        
        if (count($image_parts) == 2) {
            $image_base64 = base64_decode($image_parts[1]);
            $file_name = 'webcam_' . time() . '_' . $index . '.jpg';
            
            file_put_contents($target_dir . $file_name, $image_base64);
            $uploaded_any = true;
        }
    }
}

// 3. Trigger Python Script & Update Database
if ($uploaded_any) {
    
    // Trigger the Python container via HTTP POST
    $payload = json_encode([
        'user_id' => (int)$user_id, 
        'folder_path' => $target_dir
    ]);
    $ch = curl_init('http://python:5000/register-face');
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30); 
    
    $response = curl_exec($ch);
    
    if(curl_errno($ch)){
        // If PHP cannot reach the Python container at all
        $_SESSION['error_msg'] = 'Connection Error: ' . curl_error($ch);
    } else {
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($http_code != 200) {
            // If Python throws a 500 Internal Server Error or 404
            $_SESSION['error_msg'] = 'Python API Error (' . $http_code . '): ' . $response;
        } else {
            // Success
            $_SESSION['success_msg'] = "Face embeddings successfully registered and updated.";
        }
    }
    curl_close($ch);

    // Update the database to reflect that this student has registered their face
    // Assumes your student table has columns like 'has_face' or 'face_registered'
    $update_query = "UPDATE student SET has_face = 1 WHERE user_id = ?";
    $stmt = mysqli_prepare($conn, $update_query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    // Set success message
    $_SESSION['success_msg'] = "Face embeddings successfully registered and updated.";
} else {
    // Set error message
    $_SESSION['error_msg'] = "Registration failed. No valid images were received.";
}

// Redirect back to the UI
header("Location: face-registration-student.php");
exit();
?>