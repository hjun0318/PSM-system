<?php
require_once "db.php";
include "auth.php";

$error_msg = "";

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
        // Validate Image Upload
        if (!isset($_FILES['photo']) || $_FILES['photo']['error'] === UPLOAD_ERR_NO_FILE) {
            $error_msg = "Error: Please upload a reference image.";
        } else {
            $name = trim($_POST['name']);
            $email = trim($_POST['email']);
            $password = hash('sha256', $_POST['password']);
            $faculty = $_POST['faculty'];
            $programme = $_POST['programme']; // Replaced programme-code with programme
            $role = 'student';
            
            // 2. Insert User 
            $add_user = "INSERT INTO users(name, email, password, role) VALUES (?, ?, ?, ?)";
            $stmt_user = mysqli_prepare($conn, $add_user);
            mysqli_stmt_bind_param($stmt_user, "ssss", $name, $email, $password, $role);
            mysqli_stmt_execute($stmt_user);
            $user_id = mysqli_insert_id($conn);

            // 3. Insert Student
            $add_student = "INSERT INTO student(matric_id, faculty, programme, user_id, has_face) VALUES (?, ?, ?, ?, 0)";
            $stmt_student = mysqli_prepare($conn, $add_student);
            mysqli_stmt_bind_param($stmt_student, "sssi", $matric, $faculty, $programme, $user_id);
            mysqli_stmt_execute($stmt_student);

            // 4. Setup Folders & Move File
            $target_dir = '/app/shared/user_face/' . $user_id . '/reference/';
            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            // Extract extension to keep format intact (e.g. .jpg, .png)
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            $filename = $user_id . "_reference." . $ext;
            $new_path = $target_dir . $filename;

            if (move_uploaded_file($_FILES['photo']['tmp_name'], $new_path)) {
                // 5. Update Status
                $update_face = "UPDATE student SET has_face = 1 WHERE user_id = ?";
                $stmt_face = mysqli_prepare($conn, $update_face);
                mysqli_stmt_bind_param($stmt_face, "i", $user_id);
                mysqli_stmt_execute($stmt_face);

                // 6. HTTP POST to new Python service endpoint
                $payload = json_encode([
                    'user_id' => $user_id,
                    'image_path' => $new_path
                ]);

                $ch = curl_init('http://python:5000/register-reference');
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 2); 
                curl_exec($ch);
                curl_close($ch);

                header("Location: student-management.php");
                exit();
            } else {
                $error_msg = "Error: Failed to save the uploaded image.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Student & Reference Image</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    <script src="js/sidebar.js"></script>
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
            
            <div class="page-header">
                <a href="student-management.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <span class="page-badge">Add New Student</span>
            </div>

            <?php if (!empty($error_msg)): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <form action="add-student.php" method="post" enctype="multipart/form-data">
                <div class="registration-grid" style="display: grid; grid-template-columns: 1fr 1fr; gap: 2rem;">
                    
                    <!-- Left Column: Basic Information Card -->
                    <div class="card info-card" style="background: #ffffff; padding: 2rem; border-radius: 1rem; border: 1px solid #e5e7eb;">
                        <h3 style="margin-top: 0; color: #111827; margin-bottom: 1.5rem;">Student Details</h3>
                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Full Name (as Identity Card)</label>
                            <input type="text" name="name" required placeholder="e.g., LEE HONG JUN" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()">
                        </div>

                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Email</label>
                            <input type="email" name="email" required pattern="^[a-zA-Z0-9._%+-]+@(student\.uthm\.edu\.my|uthm\.edu\.my)$" title="Please use a valid UTHM email address" placeholder="e.g., ai240126@student.uthm.edu.my" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db;">
                        </div>

                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Password</label>
                            <input type="password" name="password" required placeholder="••••••••" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db;">
                        </div>

                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Matric Number</label>
                            <input type="text" name="matric" required placeholder="e.g., AI240126" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()">
                        </div>

                        <!-- Update 1: Added IDs to the faculty selection -->
                        <div class="form-group" style="margin-bottom: 1rem;">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Faculty</label>
                            <select name="faculty" id="facultySelect" required style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: white;">
                                <option value="">Select a Faculty</option>
                                <option value="FKAAB">FKAAB (Faculty of Civil Engineering and Built Environment)</option>
                                <option value="FKEE">FKEE (Faculty of Electric and Electronic Engineering)</option>
                                <option value="FKMP">FKMP (Faculty of Mechanical and Manufacturing Engineering)</option>
                                <option value="FPTV">FPTV (Faculty of Technical and Vocational Education)</option>
                                <option value="FPTP">FPTP (Faculty of Technology Management and Business)</option>
                                <option value="FAST">FAST (Faculty of Applied Science and Technology)</option>
                                <option value="FSKTM">FSKTM (Faculty of Science Computer and Information Technology)</option>
                            </select>
                        </div>

                        <!-- Update 2: Changed to a select dropdown for Programmes -->
                        <div class="form-group">
                            <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Programme</label>
                            <select name="programme" id="programmeSelect" required style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: white;">
                                <option value="">Please select a faculty first</option>
                            </select>
                        </div>
                    </div>

                    <!-- Right Column: Single Image Upload -->
                    <div class="media-column">
                        <div class="card upload-card" style="background: #ffffff; padding: 2rem; border-radius: 1rem; border: 1px dashed #d1d5db; text-align: center; height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center;">
                            <label for="photo" class="upload-label" style="cursor: pointer; display: flex; flex-direction: column; align-items: center;">
                                <div style="background: #eff6ff; color: #3b82f6; width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin-bottom: 1rem;">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="32" height="32"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                                </div>
                                <span style="font-weight: 700; color: #111827; font-size: 1.1rem; display: block; margin-bottom: 0.25rem;">Upload Reference Image</span>
                                <span style="color: #6b7280; font-size: 0.9rem;">Select exactly 1 clear photo of the face</span>
                                <input type="file" name="photo" id="photo" accept="image/*" class="hidden" required style="display: none;">
                            </label>
                            
                            <!-- Single Upload Preview -->
                            <div id="uploadGallery" style="margin-top: 1.5rem;"></div>
                        </div>
                    </div>
                </div>

                <div class="form-footer" style="margin-top: 2rem; text-align: right;">
                    <button type="submit" id="submitBtn" disabled style="background: #2563eb; color: white; border: none; padding: 0.8rem 2rem; border-radius: 9999px; font-weight: 600; font-size: 1rem; cursor: not-allowed; opacity: 0.5; transition: all 0.2s;">Save Student</button>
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
                alert("Please select exactly 1 reference image.");
                fileInput.value = ''; // Clear the invalid selection
                return;
            }
            
            const file = files[0]; 
            if (file && file.type.startsWith('image/')) {
                const reader = new FileReader();
                reader.onload = function(e) {
                    const img = document.createElement('img');
                    img.src = e.target.result;
                    img.style.width = '140px';
                    img.style.height = '140px';
                    img.style.objectFit = 'cover';
                    img.style.borderRadius = '0.5rem';
                    img.style.border = '2px solid #2563eb';
                    img.style.boxShadow = '0 4px 6px rgba(0,0,0,0.1)';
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
</body>
</html>