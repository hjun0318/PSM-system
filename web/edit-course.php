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

    // 2. Handle the update submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $new_name = mysqli_real_escape_string($conn, trim($_POST['course_name']));
        
        $update_query = "UPDATE course SET course_name = ? WHERE course_code = ?";
        $update_stmt = mysqli_prepare($conn, $update_query);
        mysqli_stmt_bind_param($update_stmt, "ss", $new_name, $course_code);
        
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Course - Face Recognition Attendance</title>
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
                    <a href="manage-courses.php" class="back-btn">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <span class="page-badge">Edit Course</span>
                </div>
                
                <button type="submit" form="editCourseForm" class="btn-create-submit">Save Updates</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card" style="max-width: 600px; margin: 0 auto;">
                <form id="editCourseForm" action="edit-course.php?id=<?= urlencode($course['course_code']) ?>" method="post">
                    
                    <div class="form-group" style="margin-bottom: 1.5rem;">
                        <label>Course Code</label>
                        <!-- Using readonly styling to prevent editing the primary key -->
                        <input type="text" name="course_code_display" value="<?= htmlspecialchars($course['course_code']) ?>" readonly style="background-color: #f3f4f6; color: #6b7280; cursor: not-allowed; border-color: #d1d5db;">
                        <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">The course code acts as a unique identifier and cannot be changed.</small>
                    </div>

                    <div class="form-group">
                        <label>Course Name</label>
                        <input type="text" name="course_name" required value="<?= htmlspecialchars($course['course_name']) ?>">
                    </div>

                </form>
            </div>

        </main>
    </div>

</body>
</html>