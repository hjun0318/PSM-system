<?php
    require_once "db.php";
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $message = "";
    
    // Handle URL Status Messages (from add/edit pages)
    if (isset($_GET['status'])) {
        if ($_GET['status'] == 'added') {
            $message = '<div class="psm-alert psm-alert--success" role="status">New course added successfully.</div>';
        } elseif ($_GET['status'] == 'updated') {
            $message = '<div class="psm-alert psm-alert--success" role="status">Course updated successfully.</div>';
        }
    }

    // Handle Safe Deletion
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_course'])) {
        $course_code = mysqli_real_escape_string($conn, $_POST['course_code']);
        
        // Double-check dependencies before deleting
        $dep_check = mysqli_query($conn, "SELECT 
            (SELECT COUNT(*) FROM registered_course WHERE course_code = '$course_code') as student_count,
            (SELECT COUNT(*) FROM exam_session WHERE course_code = '$course_code') as exam_count");
        $deps = mysqli_fetch_assoc($dep_check);

        if ($deps['student_count'] == 0 && $deps['exam_count'] == 0) {
            mysqli_query($conn, "DELETE FROM course WHERE course_code = '$course_code'");
            $message = "<div class='psm-alert psm-alert--success' role='status'>Course " . htmlspecialchars($course_code) . " deleted successfully.</div>";
        } else {
            $message = "<div class='psm-alert psm-alert--danger' role='alert'>Cannot delete " . htmlspecialchars($course_code) . ". It has active dependencies.</div>";
        }
    }

    // Fetch courses and their dependency counts
    $query = "SELECT c.course_code, c.course_name, 
              (SELECT COUNT(*) FROM registered_course WHERE course_code = c.course_code) as total_students,
              (SELECT COUNT(*) FROM exam_session WHERE course_code = c.course_code) as total_exams
              FROM course c ORDER BY c.course_code ASC";
    $result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Courses - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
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
            
            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search by course code or name&hellip;" aria-label="Search courses by code or name">
                </div>
                <span class="psm-toolbar__spacer"></span>
                <a href="add-course.php" class="psm-btn psm-btn--primary">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Add New Course
                </a>
            </div>
            
            <?= $message ?>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="courseTable">
                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <th class="psm-table__actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if($result && mysqli_num_rows($result) > 0): ?>
                                <?php while($row = mysqli_fetch_assoc($result)): ?>
                                <tr class="course-row">
                                    <td class="course-code font-medium"><?= htmlspecialchars($row['course_code']) ?></td>
                                    <td class="course-name"><?= htmlspecialchars($row['course_name']) ?></td>
                                    <td class="psm-table__actions">
                                        <div class="action-buttons">
                                            <!-- Edit -->
                                            <a href="edit-course.php?id=<?= urlencode($row['course_code']) ?>" class="psm-btn psm-btn--icon psm-btn--ghost-brand" title="Edit course" aria-label="Edit <?= htmlspecialchars($row['course_code']) ?>">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                            </a>
                                            
                                            <!-- Delete -->
                                            <?php if ($row['total_students'] == 0 && $row['total_exams'] == 0): ?>
                                                <form method="POST" onsubmit="return PSM.ask(event,{title:'Delete this course?',message:'Are you sure you want to delete this course permanently?',confirmText:'Delete',tone:'danger',submit:this})" style="margin: 0;">
                                                    <input type="hidden" name="course_code" value="<?= htmlspecialchars($row['course_code']) ?>">
                                                    <button type="submit" name="delete_course" class="psm-btn psm-btn--icon psm-btn--ghost-danger" title="Delete course" aria-label="Delete <?= htmlspecialchars($row['course_code']) ?>">
                                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" disabled class="psm-btn psm-btn--icon psm-btn--ghost" title="Cannot delete: active dependencies exist" aria-label="Cannot delete <?= htmlspecialchars($row['course_code']) ?>: active dependencies exist">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="3" class="psm-u-muted" style="text-align: center; padding: 2rem;">No courses found in the system.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="psm-empty hidden" style="display: none;">
                    <p class="psm-empty__text">No courses found matching your search.</p>
                </div>
            </div>
        </main>
    </div>

    <script src="js/psm/ui.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Shared implementation (js/psm/ui.js) — searches Course Code and Name.
            PSM.filterTable(
                document.getElementById('searchInput'),
                document.getElementById('courseTable'),
                {
                    columns: ['.course-code', '.course-name'],
                    emptySelector: '#noResults',
                    hideTable: true
                }
            );
        });
    </script>
</body>
</html>
