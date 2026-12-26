<?php
    require_once "db.php";
    include "auth.php";

    // Load faculties dynamically from faculty table
    $faculties_list = [];
    $fac_res = mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_code ASC");
    if ($fac_res) {
        while ($frow = mysqli_fetch_assoc($fac_res)) {
            $faculties_list[] = $frow;
        }
    }

    // --- HANDLE FORM SUBMISSION (UPDATE) ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['user_id'])) {
        $user_id = intval($_POST['user_id']);
        $name = trim($_POST['name']);
        $email = trim($_POST['email']);
        $faculty_code = trim($_POST['faculty_code'] ?? $_POST['faculty'] ?? '');
        $programme = trim($_POST['programme']);

        // Update Users Table
        $stmt1 = mysqli_prepare($conn, "UPDATE users SET name=?, email=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt1, "ssi", $name, $email, $user_id);
        mysqli_stmt_execute($stmt1);
        mysqli_stmt_close($stmt1);

        // Update Student Table
        $stmt2 = mysqli_prepare($conn, "UPDATE student SET faculty_code=?, programme=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt2, "ssi", $faculty_code, $programme, $user_id);
        mysqli_stmt_execute($stmt2);
        mysqli_stmt_close($stmt2);

        header("Location: student-management.php?status=updated");
        exit();
    }

    // --- FETCH CURRENT DATA FOR THE FORM ---
    $user_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.faculty_code, f.faculty_name, s.programme as programme
              FROM users u
              JOIN student s ON u.user_id = s.user_id
              LEFT JOIN faculty f ON s.faculty_code = f.faculty_code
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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Student - Face Recognition Attendance</title>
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
                    <div>
                        <h1 class="psm-page-header__title">Edit Student</h1>
                        <p class="psm-page-header__desc">Matric Number <?= htmlspecialchars($student['matric_id']) ?></p>
                    </div>
                </div>
            </div>

            <form action="edit-student.php" method="post">
                <input type="hidden" name="user_id" value="<?= $student['user_id'] ?>">
                
                <div class="psm-panel psm-panel--pad psm-form-narrow">

                    <div class="psm-field">
                        <label class="psm-label" for="edit_matric">Matric Number (Read-only)</label>
                        <input class="psm-input psm-u-uppercase" type="text" id="edit_matric" value="<?= htmlspecialchars($student['matric_id']) ?>" disabled>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="edit_name">Full Name</label>
                        <input class="psm-input psm-u-uppercase" type="text" id="edit_name" name="name" required value="<?= htmlspecialchars($student['name']) ?>" oninput="this.value = this.value.toUpperCase()">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="edit_email">Email</label>
                        <input class="psm-input" type="email" id="edit_email" name="email" required value="<?= htmlspecialchars($student['email']) ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="facultySelect">Faculty</label>
                        <select class="psm-select" name="faculty_code" id="facultySelect" required>
                            <option value="">Select a Faculty</option>
                            <?php foreach ($faculties_list as $fac): ?>
                                <option value="<?= htmlspecialchars($fac['faculty_code']) ?>" <?= ($student['faculty_code'] === $fac['faculty_code']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($fac['faculty_code'] . ' - ' . $fac['faculty_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="programmeSelect">Programme</label>
                        <select class="psm-select" name="programme" id="programmeSelect" required>
                            <!-- Pre-populate with the student's existing programme -->
                            <option value="<?= htmlspecialchars($student['programme']) ?>" selected><?= htmlspecialchars($student['programme']) ?></option>
                        </select>
                    </div>
                    
                    <div class="psm-form-footer">
                        <button type="submit" class="psm-btn psm-btn--primary psm-btn--lg">Save Changes</button>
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
        const initialProgramme = <?= json_encode($student['programme']) ?>;

        function populateProgrammes(selectedFaculty, preserveProgramme) {
            programmeSelect.innerHTML = '<option value="">Select a Programme</option>';
            let matched = false;

            if (selectedFaculty && programmeMap[selectedFaculty]) {
                programmeMap[selectedFaculty].forEach(function(programme) {
                    const option = document.createElement('option');
                    option.value = programme;
                    option.textContent = programme;
                    if (preserveProgramme && programme === preserveProgramme) {
                        option.selected = true;
                        matched = true;
                    }
                    programmeSelect.appendChild(option);
                });
            }
            if (preserveProgramme && !matched) {
                const option = document.createElement('option');
                option.value = preserveProgramme;
                option.textContent = preserveProgramme;
                option.selected = true;
                programmeSelect.appendChild(option);
            }
            if (!selectedFaculty && !preserveProgramme) {
                programmeSelect.innerHTML = '<option value="">Please select a faculty first</option>';
            }
        }

        // Populate all programmes for the student's current faculty on load while preserving selection
        populateProgrammes(facultySelect.value, initialProgramme);

        facultySelect.addEventListener('change', function() {
            populateProgrammes(this.value, '');
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>