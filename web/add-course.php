<?php
    require_once "db.php"; 
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;

    // Fetch faculties for dropdown
    $faculties_list = [];
    $fac_res = mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_code ASC");
    if ($fac_res) {
        while ($frow = mysqli_fetch_assoc($fac_res)) {
            $faculties_list[] = $frow;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = mysqli_real_escape_string($conn, strtoupper(trim($_POST['course_code'])));
        $name = mysqli_real_escape_string($conn, trim($_POST['course_name']));
        $faculty_code = trim($_POST['faculty_code'] ?? 'FSKTM');
        if ($faculty_code === '') {
            $faculty_code = 'FSKTM';
        }
        
        // Check if the course code already exists
        $check = mysqli_query($conn, "SELECT course_code FROM course WHERE course_code = '$code'");
        
        if (mysqli_num_rows($check) > 0) {
            $error_msg = "The course code '$code' already exists in the system.";
        } else {
            // Insert the new course
            $insert_query = "INSERT INTO course (course_code, course_name, faculty_code) VALUES (?, ?, ?)";
            $stmt = mysqli_prepare($conn, $insert_query);
            mysqli_stmt_bind_param($stmt, "sss", $code, $name, $faculty_code);
            
            if (mysqli_stmt_execute($stmt)) {
                header("Location: course-management.php?status=added"); 
                exit();
            } else {
                $error_msg = "Database error: " . mysqli_error($conn);
            }
            mysqli_stmt_close($stmt);
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Course - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Manage Courses";
            include "topbar.php";
        ?>

        <main class="content-area">
            
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="course-management.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Course Management" aria-label="Back to Course Management">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Add New Course</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="addCourseForm" class="psm-btn psm-btn--primary">Save Course</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="addCourseForm" action="add-course.php" method="post">

                    <div class="psm-field">
                        <label class="psm-label" for="course_code">Course Code</label>
                        <input class="psm-input psm-u-uppercase" type="text" id="course_code" name="course_code" required placeholder="e.g., BIT3013" value="<?= isset($_POST['course_code']) ? htmlspecialchars($_POST['course_code']) : '' ?>">
                        <small class="psm-help">Must be unique. Spaces and special characters are allowed but not recommended.</small>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="course_name">Course Name</label>
                        <input class="psm-input" type="text" id="course_name" name="course_name" required placeholder="e.g., Web Development" value="<?= isset($_POST['course_name']) ? htmlspecialchars($_POST['course_name']) : '' ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="faculty_code">Faculty</label>
                        <select class="psm-select" id="faculty_code" name="faculty_code" required>
                            <option value="">Select a Faculty</option>
                            <?php foreach ($faculties_list as $fac): ?>
                                <option value="<?= htmlspecialchars($fac['faculty_code']) ?>" <?= (isset($_POST['faculty_code']) && $_POST['faculty_code'] === $fac['faculty_code']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($fac['faculty_code'] . ' - ' . $fac['faculty_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                </form>
            </div>

        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>