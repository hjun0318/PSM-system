<?php
    require_once "db.php"; 
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $code = mysqli_real_escape_string($conn, strtoupper(trim($_POST['course_code'])));
        $name = mysqli_real_escape_string($conn, trim($_POST['course_name']));
        
        // Check if the course code already exists
        $check = mysqli_query($conn, "SELECT course_code FROM course WHERE course_code = '$code'");
        
        if (mysqli_num_rows($check) > 0) {
            $error_msg = "The course code '$code' already exists in the system.";
        } else {
            // Insert the new course
            $insert_query = "INSERT INTO course (course_code, course_name) VALUES (?, ?)";
            $stmt = mysqli_prepare($conn, $insert_query);
            mysqli_stmt_bind_param($stmt, "ss", $code, $name);
            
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Course - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/create-exam-session.css">
    <script src="js/sidebar.js"></script>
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
            
            <div class="create-header">
                <div class="create-header-left">
                    <a href="course-management.php" class="back-btn">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <span class="page-badge">Add New Course</span>
                </div>
                
                <button type="submit" form="addCourseForm" class="btn-create-submit">Save Course</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card" style="max-width: 600px; margin: 0 auto;">
                <form id="addCourseForm" action="add-course.php" method="post">
                    
                    <div class="form-group" style="margin-bottom: 1.5rem;">
                        <label>Course Code</label>
                        <input type="text" name="course_code" required placeholder="e.g., BIT3013" style="text-transform: uppercase;" value="<?= isset($_POST['course_code']) ? htmlspecialchars($_POST['course_code']) : '' ?>">
                        <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Must be unique. Spaces and special characters are allowed but not recommended.</small>
                    </div>

                    <div class="form-group">
                        <label>Course Name</label>
                        <input type="text" name="course_name" required placeholder="e.g., Web Development" value="<?= isset($_POST['course_name']) ? htmlspecialchars($_POST['course_name']) : '' ?>">
                    </div>

                </form>
            </div>

        </main>
    </div>

</body>
</html>