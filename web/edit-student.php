<?php
    require_once "db.php";
    include "auth.php";

    // --- HANDLE FORM SUBMISSION (UPDATE) ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['user_id'])) {
        $user_id = intval($_POST['user_id']);
        $name = $_POST['name'];
        $email = $_POST['email'];
        $faculty = $_POST['faculty'];
        $programme = $_POST['programme']; // Changed from programme_code to programme

        // Update Users Table
        $stmt1 = mysqli_prepare($conn, "UPDATE users SET name=?, email=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt1, "ssi", $name, $email, $user_id);
        mysqli_stmt_execute($stmt1);

        // Update Student Table
        $stmt2 = mysqli_prepare($conn, "UPDATE student SET faculty=?, programme=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt2, "ssi", $faculty, $programme, $user_id);
        mysqli_stmt_execute($stmt2);

        header("Location: student-management.php?status=updated");
        exit();
    }

    // --- FETCH CURRENT DATA FOR THE FORM ---
    $user_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.faculty, s.programme as programme
              FROM users u JOIN student s ON u.user_id = s.user_id 
              WHERE u.user_id = ?";
              
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $student = mysqli_fetch_assoc($result);

    if(!$student) {
        die("Student not found.");
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Edit Student - Face Recognition Attendance</title>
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
                <span class="page-badge">Editing: <?= htmlspecialchars($student['matric_id']) ?></span>
            </div>

            <form action="edit-student.php" method="post">
                <input type="hidden" name="user_id" value="<?= $student['user_id'] ?>">
                
                <div class="card info-card" style="max-width: 600px; margin: 0 auto; padding: 2rem; background: #ffffff; border-radius: 1rem; border: 1px solid #e5e7eb;">
                    
                    <div class="form-group" style="margin-bottom: 1rem;">
                        <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Matric Number (Read-only)</label>
                        <input type="text" value="<?= htmlspecialchars($student['matric_id']) ?>" disabled style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background-color: #f3f4f6; cursor: not-allowed; text-transform: uppercase;">
                    </div>

                    <div class="form-group" style="margin-bottom: 1rem;">
                        <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Full Name</label>
                        <input type="text" name="name" required value="<?= htmlspecialchars($student['name']) ?>" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()">
                    </div>

                    <div class="form-group" style="margin-bottom: 1rem;">
                        <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Email</label>
                        <input type="email" name="email" required value="<?= htmlspecialchars($student['email']) ?>" style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db;">
                    </div>

                    <div class="form-group" style="margin-bottom: 1rem;">
                        <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Faculty</label>
                        <select name="faculty" id="facultySelect" required style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: white;">
                            <option value="">Select a Faculty</option>
                            <option value="FKAAB" <?= $student['faculty'] == 'FKAAB' ? 'selected' : '' ?>>FKAAB</option>
                            <option value="FKEE" <?= $student['faculty'] == 'FKEE' ? 'selected' : '' ?>>FKEE</option>
                            <option value="FKMP" <?= $student['faculty'] == 'FKMP' ? 'selected' : '' ?>>FKMP</option>
                            <option value="FPTV" <?= $student['faculty'] == 'FPTV' ? 'selected' : '' ?>>FPTV</option>
                            <option value="FPTP" <?= $student['faculty'] == 'FPTP' ? 'selected' : '' ?>>FPTP</option>
                            <option value="FAST" <?= $student['faculty'] == 'FAST' ? 'selected' : '' ?>>FAST</option>
                            <option value="FSKTM" <?= $student['faculty'] == 'FSKTM' ? 'selected' : '' ?>>FSKTM</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label style="display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem;">Programme</label>
                        <select name="programme" id="programmeSelect" required style="width: 100%; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: white;">
                            <!-- Pre-populate with the student's existing programme -->
                            <option value="<?= htmlspecialchars($student['programme']) ?>" selected><?= htmlspecialchars($student['programme']) ?></option>
                        </select>
                    </div>
                    
                    <div class="form-footer" style="margin-top: 2rem; padding-bottom: 0; text-align: right;">
                        <button type="submit" style="background: #2563eb; color: white; border: none; padding: 0.8rem 2rem; border-radius: 9999px; font-weight: 600; font-size: 1rem; cursor: pointer;">Save Changes</button>
                    </div>
                </div>
            </form>
        </main>
    </div>

    <!-- Dynamic Dropdown Logic for Edit Page -->
    <script>
        const programmeMap = {
            "FKAAB": ["Bachelor of Civil Engineering with Honours", "Bachelor of Science in Architecture", "Master of Civil Engineering", "Master of Built Environment", "Doctor of Philosophy in Civil Engineering", "Doctor of Philosophy in Built Environment"],
            "FKEE": ["Bachelor of Electronic Engineering With Honours", "Bachelor of Electronic Engineering (Robotics and Artificial Intelligence Systems) with Honours", "Bachelor of Technology Internet of Things (IoT) With Honours", "Bachelor of Electrical Engineering With Honours", "Bachelor of Electronic Engineering (Semiconductor and Integrated Circuit Design) with Honours", "Master in Electrical Engineering - Coursework", "Master of Science in Internet of Things - Coursework", "Master in Electrical Engineering - Research", "Doctor of Philosophy in Electrical Engineering"],
            "FKMP": ["Bachelor of Mechanical Engineering With Honours", "Bachelor of Aeronautical Engineering Technology(Professional Piloting) With Honours", "Bachelor of Aeronautical Engineering Technology(Aircraft Maintenance) With Honours", "Bachelor of Engineering Technology (Aircraft Manufacturing) with Honours", "Bachelor of Technology in Oil and Gas Plant Operation with Honour", "Bachelor of Mechanical Engineering Technology (Plant) With Honours", "PhD in Mechanical Engineering", "PhD in Mechanical Engineering (Research)", "PhD in Mechanical Engineering (Coursework)", "Masters of Science in Manufacturing Engineering (Mix-mode)", "Masters of Science in Materials Engineering (Mix-mode)", "Master of Science in Sustainable Energy Engineering (Coursework)"],
            "FPTV": ["Bachelor of Vocational Education (General Machining) with Honours", "Bachelor of Vocational Education (Building Construction) with Honours", "Bachelor of Vocational Education (Catering) with Honours", "Bachelor of Vocational Education (Welding and Metal Fabrication) with Honours", "Bachelor of Vocational Education (Electrical and Electronic) with Honours", "Bachelor of Vocational Education (Creative Multimedia) with Honours", "Bachelor of Vocational Education (Refrigeration and Air Conditioning) with Honours", "Bachelor in Food Service Technology with Honours", "Bachelor of Technology in Building Construction with Honours", "Bachelor of Technology in Refrigeration and Air Conditioning with Honours", "Bachelor of Technology in Industrial Electronic Automation with Honours", "Bachelor of Technology in Electrical Maintenance System with Honours", "Bachelor of Technology in Welding with Honours", "Bachelor of Technology in Industrial Machining with Honours", "Bachelor in Food Service Industry with Honours", "Master of Technical Education (Instructional Design & Technology)", "Master of Technical and Vocational Education (Coursework)", "Master of Technical and Vocational Education (Research)", "Doctor of Education", "Doctor of Philosophy in Education", "Doctor of Philosophy in Technical and Vocational Education"],
            "FPTP": ["Bachelor Degree of Technology Management (with Honours)", "Bachelor Degree of Real Estate Management with Honours", "Bachelor Degree of Technology Management (Construction) with Honours", "Bachelor Degree of Technology Management (Production and Operation) with Honours", "PhD. In Technology Management (Research)", "PhD. In Real Estate and Facilities Management (Research)", "Master of Science in Technology Management (Research)", "Master of Science in Construction Technology Management (Coursework)", "Master of Science in Real Estate and Facilities Management (Research)", "Master of Science in Industrial Management (Coursework)"],
            "FAST": ["Bachelor of Science (Applied Physics) with Honours", "Bachelor of Science Industrial Chemistry with Honours", "Bachelor of Science (Mathematics Technology) with Honours", "Bachelor of Science (Industrial Statistics) with Honours", "Bachelor of Science (Computational Data Analytics) with Honours", "Bachelor of Science (Food Technology) with Honours", "Bachelor of Science (Biodiversity and Conservation) with Honours", "Master in Science (by Research)", "Doctor of Philosophy (in Science) by Research"],
            "FSKTM": ["Bachelor of Computer Science (Information Security) With Honours", "Bachelor of Computer Science (Multimedia Computing) With Honours", "Bachelor of Computer Science (Software Engineering) With Honours", "Bachelor of Computer Science (Web Technology) With Honours", "Bachelor of Information Technology With Honours"]
        };

        const facultySelect = document.getElementById('facultySelect');
        const programmeSelect = document.getElementById('programmeSelect');

        // Note: We don't trigger this on load because PHP already populates the student's existing programme.
        // It only overwrites the dropdown if the admin changes the faculty.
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
    </script>
</body>
</html>