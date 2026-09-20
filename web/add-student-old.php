<?php
require_once "db.php";

// 1. Handle the Basic Information (Text fields)
if (isset($_POST['name']) && isset($_POST['email']) && isset($_POST['matric'])) {
    $matric = trim($_POST['matric']);

    // 1. CHECK FOR DUPLICATE MATRIC ID
    $check_query = "SELECT matric_id FROM student WHERE matric_id = ?";
    $check_stmt = mysqli_prepare($conn, $check_query);
    mysqli_stmt_bind_param($check_stmt, "s", $matric);
    mysqli_stmt_execute($check_stmt);
    $check_result = mysqli_stmt_get_result($check_stmt);
    
    if (mysqli_num_rows($check_result) > 0) {
        header("Location: face-registration.php?error=duplicate_matric");
        exit();
    }

    $name = trim($_POST['name']);
    $email = trim($_POST['email']);
    $password = hash('sha256', $_POST['password']);
    $faculty = $_POST['faculty'];
    $programme_code = $_POST['programme-code'];
    $role = 'student';
    
    // 2. Insert User (Prepared Statement for safety)
    $add_user = "INSERT INTO users(name, email, password, role) VALUES (?, ?, ?, ?)";
    $stmt_user = mysqli_prepare($conn, $add_user);
    mysqli_stmt_bind_param($stmt_user, "ssss", $name, $email, $password, $role);
    mysqli_stmt_execute($stmt_user);
    
    // Get the newly created user_id
    $user_id = mysqli_insert_id($conn);

    // 3. Insert Student
    $add_student = "INSERT INTO student(matric_id, faculty, programme_code, user_id) VALUES (?, ?, ?, ?)";
    $stmt_student = mysqli_prepare($conn, $add_student);
    mysqli_stmt_bind_param($stmt_student, "sssi", $matric, $faculty, $programme_code, $user_id);
    mysqli_stmt_execute($stmt_student);

    // 4. Setup Folders (Using Docker shared volume path)
    $target_dir = '/app/shared/temp/' . $user_id . '/';
    if (!is_dir($target_dir)) {
        mkdir($target_dir, 0777, true);
    }

    $has_images = false;

    // 5. Handle File Uploads
    if (isset($_FILES['photos']) && $_FILES['photos']['error'][0] != UPLOAD_ERR_NO_FILE) {
        $total_files = count($_FILES['photos']['name']);
        for ($i = 0; $i < $total_files; $i++) {
            $tmp_path = $_FILES['photos']['tmp_name'][$i];
            if ($tmp_path != "") {
                $new_path = $target_dir . basename($_FILES['photos']['name'][$i]);
                if (move_uploaded_file($tmp_path, $new_path)) {
                    $has_images = true;
                }
            }
        }
    }

    // 6. Handle Webcam Photos
    if (isset($_POST['captured_faces'])) {
        foreach ($_POST['captured_faces'] as $index => $base64_string) {
            $image_parts = explode(";base64,", $base64_string);
            if (count($image_parts) == 2) {
                $image_base64 = base64_decode($image_parts[1]);
                $file_name = 'webcam_' . time() . '_' . $index . '.jpg';
                file_put_contents($target_dir . $file_name, $image_base64);
                $has_images = true;
            }
        }
    }

    // 7. Update status and call Python API
    if ($has_images) {
        $update_face = "UPDATE student SET has_face = 1 WHERE user_id = ?";
        $stmt_face = mysqli_prepare($conn, $update_face);
        mysqli_stmt_bind_param($stmt_face, "i", $user_id);
        mysqli_stmt_execute($stmt_face);

        // HTTP POST to Python service container
        $payload = json_encode([
            'user_id' => $user_id,
            'folder_path' => $target_dir
        ]);

        $ch = curl_init('http://python:5000/register-face');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2); // Return fast so UI does not hang
        curl_exec($ch);
        curl_close($ch);
    }

header("Location: student-management.php");
exit();
?>