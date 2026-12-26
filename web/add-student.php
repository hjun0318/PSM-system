<?php
require_once "db.php";
include "auth.php";

$error_msg = "";

// Load faculties dynamically from faculty table
$faculties_list = [];
$fac_res = mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_code ASC");
if ($fac_res) {
    while ($frow = mysqli_fetch_assoc($fac_res)) {
        $faculties_list[] = $frow;
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $matric = trim($_POST['matric']);

    // 1. CHECK FOR DUPLICATE MATRIC ID
    $check_query = "SELECT matric_id FROM student WHERE matric_id = ?";
    $check_stmt = mysqli_prepare($conn, $check_query);
    mysqli_stmt_bind_param($check_stmt, "s", $matric);
    mysqli_stmt_execute($check_stmt);
    $check_result = mysqli_stmt_get_result($check_stmt);
    
    if (mysqli_num_rows($check_result) > 0) {
        $error_msg = "Error: The Matric Number entered is already registered in the system.";
    } else {
        // 1b. Validate Image Upload (strict file type + real MIME + AI face verification BEFORE inserting into DB)
        if (!isset($_FILES['photo']) || $_FILES['photo']['error'] === UPLOAD_ERR_NO_FILE) {
            $error_msg = "Error: Please upload a reference image.";
        } elseif ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            $error_msg = "Error: Failed to upload the reference image (upload error code " . intval($_FILES['photo']['error']) . ").";
        } else {
            $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
            $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp'];
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            $img_info = @getimagesize($_FILES['photo']['tmp_name']);
            $real_mime = $img_info ? strtolower($img_info['mime'] ?? '') : '';

            if (!in_array($ext, $allowed_exts, true) || !in_array($real_mime, $allowed_mimes, true)) {
                $error_msg = "Error: Unsupported file type. Please upload a valid JPG, JPEG, PNG, or WEBP image.";
            } else {
                // Save to shared temp path first so Python can verify a face exists BEFORE creating the student account
                $temp_dir = '/app/shared/temp/';
                if (!is_dir($temp_dir)) {
                    @mkdir($temp_dir, 0777, true);
                }
                $tmp_verify_path = $temp_dir . 'verify_ref_' . uniqid('', true) . '.' . $ext;

                if (!move_uploaded_file($_FILES['photo']['tmp_name'], $tmp_verify_path)) {
                    $error_msg = "Error: Failed to save the uploaded image for verification.";
                } else {
                    // Synchronous face verification via Python AI service
                    $v_payload = json_encode(['image_path' => $tmp_verify_path]);
                    $v_ch = curl_init('http://python:5000/verify-face');
                    curl_setopt($v_ch, CURLOPT_POSTFIELDS, $v_payload);
                    curl_setopt($v_ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($v_ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($v_ch, CURLOPT_CONNECTTIMEOUT, 5);
                    curl_setopt($v_ch, CURLOPT_TIMEOUT, 15);
                    $v_raw = curl_exec($v_ch);
                    $v_err = curl_error($v_ch);
                    curl_close($v_ch);

                    $v_res = $v_raw ? json_decode($v_raw, true) : null;
                    if (!is_array($v_res) || empty($v_res['ok'])) {
                        @unlink($tmp_verify_path);
                        $reason = is_array($v_res) && !empty($v_res['error'])
                            ? $v_res['error']
                            : ("Face verification service unavailable" . ($v_err ? ": $v_err" : ". Please try again."));
                        $error_msg = "Error: " . $reason;
                    } else {
                        // Face verified! Now create user + student and move image into permanent reference folder
                        $name = trim($_POST['name']);
                        $email = trim($_POST['email']);
                        $password = hash('sha256', $_POST['password']);
                        $faculty_code = trim($_POST['faculty_code'] ?? $_POST['faculty'] ?? '');
                        $programme = $_POST['programme'];
                        $role = 'student';

                        // 2. Insert User
                        $add_user = "INSERT INTO users(name, email, password, role) VALUES (?, ?, ?, ?)";
                        $stmt_user = mysqli_prepare($conn, $add_user);
                        mysqli_stmt_bind_param($stmt_user, "ssss", $name, $email, $password, $role);
                        mysqli_stmt_execute($stmt_user);
                        $user_id = mysqli_insert_id($conn);

                        // 3. Insert Student
                        $add_student = "INSERT INTO student(matric_id, faculty_code, programme, user_id, has_face) VALUES (?, ?, ?, ?, 0)";
                        $stmt_student = mysqli_prepare($conn, $add_student);
                        mysqli_stmt_bind_param($stmt_student, "sssi", $matric, $faculty_code, $programme, $user_id);
                        mysqli_stmt_execute($stmt_student);

                        // 4. Move verified image into permanent reference folder
                        $target_dir = '/app/shared/user_face/' . $user_id . '/reference/';
                        if (!is_dir($target_dir)) {
                            mkdir($target_dir, 0777, true);
                        }
                        $filename = $user_id . "_reference." . $ext;
                        $new_path = $target_dir . $filename;

                        if (@rename($tmp_verify_path, $new_path) || (@copy($tmp_verify_path, $new_path) && @unlink($tmp_verify_path))) {
                            // 5. Update Status
                            $update_face = "UPDATE student SET has_face = 1 WHERE user_id = ?";
                            $stmt_face = mysqli_prepare($conn, $update_face);
                            mysqli_stmt_bind_param($stmt_face, "i", $user_id);
                            mysqli_stmt_execute($stmt_face);

                            // 6. Queue embedding generation
                            $payload = json_encode([
                                'user_id' => $user_id,
                                'image_path' => $new_path
                            ]);

                            $ch = curl_init('http://python:5000/register-reference');
                            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
                            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            curl_setopt($ch, CURLOPT_TIMEOUT, 3);
                            curl_exec($ch);
                            curl_close($ch);

                            header("Location: student-management.php");
                            exit();
                        } else {
                            @unlink($tmp_verify_path);
                            $error_msg = "Error: Failed to move the verified reference image.";
                        }
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Student & Reference Image</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Student Management";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="student-management.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Student Management" aria-label="Back to Student Management">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Add New Student</h1>
                </div>
            </div>

            <?php if (!empty($error_msg)): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <form action="add-student.php" method="post" enctype="multipart/form-data">
                <div class="psm-form-grid psm-form-grid--2">
                    
                    <!-- Left Column: Basic Information -->
                    <div class="psm-panel psm-panel--pad">
                        <h2 class="psm-panel__title">Student Details</h2>

                        <div class="psm-field">
                            <label class="psm-label" for="student_name">Full Name</label>
                            <input class="psm-input psm-u-uppercase" type="text" id="student_name" name="name" required placeholder="Name" oninput="this.value = this.value.toUpperCase()">
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="student_email">Email</label>
                            <input class="psm-input" type="email" id="student_email" name="email" required pattern="^[a-zA-Z0-9._%+-]+@(student\.uthm\.edu\.my|uthm\.edu\.my)$" title="Please use a valid UTHM email address" placeholder="e.g., xxxxxxxx@student.uthm.edu.my">
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="student_password">Password</label>
                            <input class="psm-input" type="password" id="student_password" name="password" required placeholder="••••••••">
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="student_matric">Matric Number</label>
                            <input class="psm-input psm-u-uppercase" type="text" id="student_matric" name="matric" required placeholder="e.g., xxxxxxxx" oninput="this.value = this.value.toUpperCase()">
                        </div>

                        <!-- The faculty dropdown drives the programme dropdown (see the inline script) -->
                        <div class="psm-field">
                            <label class="psm-label" for="facultySelect">Faculty</label>
                            <select class="psm-select" name="faculty_code" id="facultySelect" required>
                                <option value="">Select a Faculty</option>
                                <?php foreach ($faculties_list as $fac): ?>
                                    <option value="<?= htmlspecialchars($fac['faculty_code']) ?>"><?= htmlspecialchars($fac['faculty_code'] . ' (' . $fac['faculty_name'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="programmeSelect">Programme</label>
                            <select class="psm-select" name="programme" id="programmeSelect" required>
                                <option value="">Please select a faculty first</option>
                            </select>
                        </div>
                    </div>

                    <!-- Right Column: Single Image Upload -->
                    <div class="psm-panel psm-panel--pad psm-upload">
                        <label for="photo" class="psm-upload__label">
                            <span class="psm-upload__icon">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="32" height="32"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                            </span>
                            <span class="psm-upload__title">Upload Reference Image</span>
                            <span class="psm-upload__text">Select 1 clear front-facing photo (JPG, JPEG, PNG, or WEBP only)</span>
                            <input type="file" name="photo" id="photo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" class="hidden" required style="display: none;">
                        </label>
                            
                            <!-- Single Upload Preview -->
                        <div id="uploadGallery" class="psm-upload__gallery"></div>
                    </div>
                </div>

                <div class="psm-form-footer">
                    <button type="submit" id="submitBtn" class="psm-btn psm-btn--primary psm-btn--lg" disabled>Save Student</button>
                </div>
            </form>
        </main>
    </div>

    <!-- Update 3: Dynamic Dropdown Logic Based on Faculty Selection -->
    <script>
        // Data parsed directly from 'All Programme.xlsx'
        const programmeMap = {
            "FKAAB": [
                "Bachelor of Civil Engineering with Honours",
                "Bachelor of Science in Architecture",
                "Master of Civil Engineering",
                "Master of Built Environment",
                "Doctor of Philosophy in Civil Engineering",
                "Doctor of Philosophy in Built Environment"
            ],
            "FKEE": [
                "Bachelor of Electronic Engineering With Honours",
                "Bachelor of Electronic Engineering (Robotics and Artificial Intelligence Systems) with Honours",
                "Bachelor of Technology Internet of Things (IoT) With Honours",
                "Bachelor of Electrical Engineering With Honours",
                "Bachelor of Electronic Engineering (Semiconductor and Integrated Circuit Design) with Honours",
                "Master in Electrical Engineering - Coursework",
                "Master of Science in Internet of Things - Coursework",
                "Master in Electrical Engineering - Research",
                "Doctor of Philosophy in Electrical Engineering"
            ],
            "FKMP": [
                "Bachelor of Mechanical Engineering With Honours",
                "Bachelor of Aeronautical Engineering Technology(Professional Piloting) With Honours",
                "Bachelor of Aeronautical Engineering Technology(Aircraft Maintenance) With Honours",
                "Bachelor of Engineering Technology (Aircraft Manufacturing) with Honours",
                "Bachelor of Technology in Oil and Gas Plant Operation with Honour",
                "Bachelor of Mechanical Engineering Technology (Plant) With Honours",
                "PhD in Mechanical Engineering",
                "PhD in Mechanical Engineering (Research)",
                "PhD in Mechanical Engineering (Coursework)",
                "Masters of Science in Manufacturing Engineering (Mix-mode)",
                "Masters of Science in Materials Engineering (Mix-mode)",
                "Master of Science in Sustainable Energy Engineering (Coursework)"
            ],
            "FPTV": [
                "Bachelor of Vocational Education (General Machining) with Honours",
                "Bachelor of Vocational Education (Building Construction) with Honours",
                "Bachelor of Vocational Education (Catering) with Honours",
                "Bachelor of Vocational Education (Welding and Metal Fabrication) with Honours",
                "Bachelor of Vocational Education (Electrical and Electronic) with Honours",
                "Bachelor of Vocational Education (Creative Multimedia) with Honours",
                "Bachelor of Vocational Education (Refrigeration and Air Conditioning) with Honours",
                "Bachelor in Food Service Technology with Honours",
                "Bachelor of Technology in Building Construction with Honours",
                "Bachelor of Technology in Refrigeration and Air Conditioning with Honours",
                "Bachelor of Technology in Industrial Electronic Automation with Honours",
                "Bachelor of Technology in Electrical Maintenance System with Honours",
                "Bachelor of Technology in Welding with Honours",
                "Bachelor of Technology in Industrial Machining with Honours",
                "Bachelor in Food Service Industry with Honours",
                "Master of Technical Education (Instructional Design & Technology)",
                "Master of Technical and Vocational Education (Coursework)",
                "Master of Technical and Vocational Education (Research)",
                "Doctor of Education",
                "Doctor of Philosophy in Education",
                "Doctor of Philosophy in Technical and Vocational Education"
            ],
            "FPTP": [
                "Bachelor Degree of Technology Management (with Honours)",
                "Bachelor Degree of Real Estate Management with Honours",
                "Bachelor Degree of Technology Management (Construction) with Honours",
                "Bachelor Degree of Technology Management (Production and Operation) with Honours",
                "PhD. In Technology Management (Research)",
                "PhD. In Real Estate and Facilities Management (Research)",
                "Master of Science in Technology Management (Research)",
                "Master of Science in Construction Technology Management (Coursework)",
                "Master of Science in Real Estate and Facilities Management (Research)",
                "Master of Science in Industrial Management (Coursework)"
            ],
            "FAST": [
                "Bachelor of Science (Applied Physics) with Honours",
                "Bachelor of Science Industrial Chemistry with Honours",
                "Bachelor of Science (Mathematics Technology) with Honours",
                "Bachelor of Science (Industrial Statistics) with Honours",
                "Bachelor of Science (Computational Data Analytics) with Honours",
                "Bachelor of Science (Food Technology) with Honours",
                "Bachelor of Science (Biodiversity and Conservation) with Honours",
                "Master in Science (by Research)",
                "Doctor of Philosophy (in Science) by Research"
            ],
            "FSKTM": [
                "Bachelor of Computer Science (Information Security) With Honours",
                "Bachelor of Computer Science (Multimedia Computing) With Honours",
                "Bachelor of Computer Science (Software Engineering) With Honours",
                "Bachelor of Computer Science (Web Technology) With Honours",
                "Bachelor of Information Technology With Honours"
            ]
        };

        const facultySelect = document.getElementById('facultySelect');
        const programmeSelect = document.getElementById('programmeSelect');

        facultySelect.addEventListener('change', function() {
            const selectedFaculty = this.value;
            programmeSelect.innerHTML = '<option value="">Select a Programme</option>';
            
            if (selectedFaculty && programmeMap[selectedFaculty]) {
                programmeMap[selectedFaculty].forEach(function(programme) {
                    const option = document.createElement('option');
                    option.value = programme;
                    option.textContent = programme;
                    programmeSelect.appendChild(option);
                });
            } else {
                programmeSelect.innerHTML = '<option value="">Please select a faculty first</option>';
            }
        });

        // Strict Photo Upload Validation
        const fileInput = document.getElementById('photo');
        const submitBtn = document.getElementById('submitBtn');

        fileInput.addEventListener('change', function(event) {
            const gallery = document.getElementById('uploadGallery');
            gallery.innerHTML = ''; 
            const files = event.target.files; 
            
            // Lock button by default on change
            submitBtn.disabled = true;
            submitBtn.style.opacity = '0.5';
            submitBtn.style.cursor = 'not-allowed';

            if (files.length > 1) {
                PSM.alert("Please select exactly 1 reference image.");
                fileInput.value = ''; // Clear the invalid selection
                return;
            }
            
            const file = files[0];
            const allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
            const allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            const fileExt = file ? (file.name.split('.').pop() || '').toLowerCase() : '';
            if (!file || !allowedMimes.includes((file.type || '').toLowerCase()) || !allowedExts.includes(fileExt)) {
                PSM.alert("Unsupported file type. Please upload a valid JPG, JPEG, PNG, or WEBP image.");
                fileInput.value = '';
                return;
            }
            if (file) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    const img = document.createElement('img');
                    img.src = e.target.result;
                    img.style.width = '140px';
                    img.style.height = '140px';
                    img.style.objectFit = 'cover';
                    img.style.borderRadius = '0.5rem';
                    img.style.border = '2px solid var(--psm-primary)';
                    img.style.boxShadow = 'var(--psm-shadow-md)';
                    gallery.appendChild(img);
                    
                    // Unlock the submit button now that a valid image is present
                    submitBtn.disabled = false;
                    submitBtn.style.opacity = '1';
                    submitBtn.style.cursor = 'pointer';
                }
                reader.readAsDataURL(file);
            }
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>