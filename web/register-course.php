<?php

    require_once "db.php";
    include "auth.php";

    // Grab matric_id securely from the session
    $matric_id = isset($_SESSION['matric_id']) ? $_SESSION['matric_id'] : null; 

    $error_msg = null;
    $success_msg = null;

    // Prevent non-students from trying to register for courses
    if (!$matric_id) {
        $error_msg = "Only registered students with a valid Matric ID can register for courses.";
    }

    // --- Handle Form Submission ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['course_code']) && $matric_id) {
        $course_code = mysqli_real_escape_string($conn, $_POST['course_code']);

        $check_query = "SELECT * FROM registered_course WHERE matric_id = ? AND course_code = ?";
        $check_stmt = mysqli_prepare($conn, $check_query);
        mysqli_stmt_bind_param($check_stmt, "ss", $matric_id, $course_code);
        mysqli_stmt_execute($check_stmt);
        $check_result = mysqli_stmt_get_result($check_stmt);

        if (mysqli_num_rows($check_result) > 0) {
            $error_msg = "You have already registered for $course_code.";
        } else {
            mysqli_begin_transaction($conn);

            try {
                // 1. Insert into registered_course
                $reg_query = "INSERT INTO registered_course (matric_id, course_code) VALUES (?, ?)";
                $reg_stmt = mysqli_prepare($conn, $reg_query);
                mysqli_stmt_bind_param($reg_stmt, "ss", $matric_id, $course_code);
                mysqli_stmt_execute($reg_stmt);
                
                // 2. Fetch exam sessions for this course
                $session_query = "SELECT session_id FROM exam_session WHERE course_code = ?";
                $session_stmt = mysqli_prepare($conn, $session_query);
                mysqli_stmt_bind_param($session_stmt, "s", $course_code);
                mysqli_stmt_execute($session_stmt);
                $session_result = mysqli_stmt_get_result($session_stmt);

                // 3. Initialize attendance_record to Absent
                $attn_query = "INSERT INTO attendance_record (session_id, matric_id, timestamp, status, manual_tick_by_user_id) VALUES (?, ?, NULL, 'Absent', NULL)";
                $attn_stmt = mysqli_prepare($conn, $attn_query);

                while ($session = mysqli_fetch_assoc($session_result)) {
                    $session_id = $session['session_id'];
                    mysqli_stmt_bind_param($attn_stmt, "is", $session_id, $matric_id);
                    mysqli_stmt_execute($attn_stmt);
                }

                mysqli_commit($conn);
                $success_msg = "Successfully registered for $course_code!";
            } catch (Exception $e) {
                mysqli_rollback($conn);
                $error_msg = "An error occurred. Please try again.";
            }
        }
    }

    // Fetch all courses
    $course_options_query = "SELECT course_code, course_name FROM course ORDER BY course_code ASC";
    $course_options_result = mysqli_query($conn, $course_options_query);

    // Fetch enrolled courses
    $my_courses_query = "SELECT rc.course_code, c.course_name 
                         FROM registered_course rc
                         JOIN course c ON rc.course_code = c.course_code
                         WHERE rc.matric_id = ? ORDER BY rc.course_code ASC";
    $my_courses_stmt = mysqli_prepare($conn, $my_courses_query);
    mysqli_stmt_bind_param($my_courses_stmt, "s", $matric_id);
    mysqli_stmt_execute($my_courses_stmt);
    $my_courses_result = mysqli_stmt_get_result($my_courses_stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Registration</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">

    <script src="js/sidebar.js"></script>
    <script src="js/register-course.js"></script>
    <style>
        .grid-layout { display: grid; grid-template-columns: 1fr; gap: 2rem; }
        @media (min-width: 1024px) { .grid-layout { grid-template-columns: 3fr 2fr; } }
        
        .btn-register { background-color: var(--bg-white); color: var(--text-dark); border: 1px solid var(--border-light); padding: 0.5rem 1rem; border-radius: 9999px; font-weight: 600; font-size: 0.875rem; cursor: pointer; transition: all 0.2s; box-shadow: 0 1px 2px rgba(0,0,0,0.05); white-space: nowrap; }
        .btn-register:hover { background-color: #f9fafb; border-color: var(--primary-blue); color: var(--primary-blue); }
        
        /* Layout fixes to prevent table overflow */
        .grid-column-wrapper { min-width: 0; width: 100%; }
        
        /* Override the 800px min-width from attendance-logging.css */
        .register-table { min-width: 100% !important; table-layout: fixed; }
        .register-table th, .register-table td { word-wrap: break-word; white-space: normal; overflow-wrap: break-word; }
        .text-right { text-align: right !important; }
    </style>
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Course Registration";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <?php if ($success_msg): ?>
                <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($success_msg) ?>
                </div>
            <?php endif; ?>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="filter-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="courseSearch" class="search-input" placeholder="Search course code or name...">
                </div>
            </div>
            <div class="grid-layout">
                <div class="grid-column-wrapper">
                    <div class="table-card">
                        <div class="table-responsive">
                            <table class="data-table register-table" id="courseTable">
                                <thead>
                                    <tr>
                                        <th style="width: 25%;">Course Code</th>
                                        <th style="width: 55%;">Course Name</th>
                                        <th style="width: 20%;" class="text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if($course_options_result && mysqli_num_rows($course_options_result) > 0): ?>
                                        <?php while($course = mysqli_fetch_assoc($course_options_result)): ?>
                                            <tr class="course-row">
                                                <td class="course-code font-medium text-primary-blue"><?= htmlspecialchars($course['course_code']) ?></td>
                                                <td class="course-name"><?= htmlspecialchars($course['course_name']) ?></td>
                                                <td class="text-right">
                                                    <form action="register-course.php" method="POST" style="margin: 0;">
                                                        <input type="hidden" name="course_code" value="<?= htmlspecialchars($course['course_code']) ?>">
                                                        <button type="submit" class="btn-register" <?= !$matric_id ? 'disabled' : '' ?>>Register</button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endwhile; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="pagination-controls" id="paginationControls" style="display: flex; justify-content: space-between; align-items: center; padding: 1rem; border-top: 1px solid var(--border-light); background-color: #fff;">
                            <button id="prevPageBtn" style="padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: #fff; cursor: pointer; color: #374151; font-weight: 500;">Previous</button>
                            <span id="pageIndicator" style="font-size: 0.875rem; color: #6b7280; font-weight: 500;">Page 1</span>
                            <button id="nextPageBtn" style="padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: #fff; cursor: pointer; color: #374151; font-weight: 500;">Next</button>
                        </div>
                        
                        <div id="noCourses" class="empty-state hidden">
                            <p>No courses found matching your search.</p>
                        </div>
                    </div>
                </div>

                <div class="grid-column-wrapper">
                    <div class="table-card">
                        <div style="padding: 1.5rem; border-bottom: 1px solid var(--border-light); background-color: #fafafa;">
                            <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark);">Your Enrolled Courses</h2>
                        </div>
                        <div class="table-responsive">
                            <table class="data-table register-table">
                                <thead>
                                    <tr>
                                        <th style="width: 30%;">Course Code</th>
                                        <th style="width: 70%;">Course Name</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($my_courses_result && mysqli_num_rows($my_courses_result) > 0): ?>
                                        <?php while($row = mysqli_fetch_assoc($my_courses_result)): ?>
                                        <tr>
                                            <td class="font-medium"><?= htmlspecialchars($row['course_code']) ?></td>
                                            <td><?= htmlspecialchars($row['course_name']) ?></td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="2" style="text-align: center; color: var(--text-muted); padding: 2rem;">No courses registered yet.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

</body>
</html>