<?php
    require_once "db.php"; 
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;

    // 1. Verify the course exists
    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: manage-courses.php");
        exit();
    }
    
    $course_code = mysqli_real_escape_string($conn, $_GET['id']);
    
    $fetch_query = "SELECT * FROM course WHERE course_code = ?";
    $stmt = mysqli_prepare($conn, $fetch_query);
    mysqli_stmt_bind_param($stmt, "s", $course_code);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $course = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$course) {
        header("Location: manage-courses.php");
        exit();
    }

    // Load faculties for dropdown
    $faculties_list = [];
    $fac_res = mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_code ASC");
    if ($fac_res) {
        while ($frow = mysqli_fetch_assoc($fac_res)) {
            $faculties_list[] = $frow;
        }
    }

    // 2. Handle the update submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $new_name = mysqli_real_escape_string($conn, trim($_POST['course_name']));
        $faculty_code = trim($_POST['faculty_code'] ?? ($course['faculty_code'] ?? 'FSKTM'));
        if ($faculty_code === '') {
            $faculty_code = 'FSKTM';
        }
        
        $update_query = "UPDATE course SET course_name = ?, faculty_code = ? WHERE course_code = ?";
        $update_stmt = mysqli_prepare($conn, $update_query);
        mysqli_stmt_bind_param($update_stmt, "sss", $new_name, $faculty_code, $course_code);
        
        if (mysqli_stmt_execute($update_stmt)) {
            header("Location: course-management.php?status=updated");
            exit();
        } else {
            $error_msg = "Database error: " . mysqli_error($conn);
        }
        mysqli_stmt_close($update_stmt);
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Course - Face Recognition Attendance</title>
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
                    <h1 class="psm-page-header__title">Edit Course</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="editCourseForm" class="psm-btn psm-btn--primary">Save Updates</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="editCourseForm" action="edit-course.php?id=<?= urlencode($course['course_code']) ?>" method="post">

                    <div class="psm-field">
                        <label class="psm-label" for="course_code_display">Course Code</label>
                        <!-- Read-only: the course code is the primary key -->
                        <input class="psm-input" type="text" id="course_code_display" name="course_code_display" value="<?= htmlspecialchars($course['course_code']) ?>" readonly>
                        <small class="psm-help">The course code acts as a unique identifier and cannot be changed.</small>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="course_name">Course Name</label>
                        <input class="psm-input" type="text" id="course_name" name="course_name" required value="<?= htmlspecialchars($course['course_name']) ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="faculty_code">Faculty</label>
                        <select class="psm-select" id="faculty_code" name="faculty_code" required>
                            <option value="">Select a Faculty</option>
                            <?php foreach ($faculties_list as $fac): ?>
                                <option value="<?= htmlspecialchars($fac['faculty_code']) ?>" <?= (($course['faculty_code'] ?? '') === $fac['faculty_code']) ? 'selected' : '' ?>>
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