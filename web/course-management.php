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
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>New course added successfully.</div>";
        } elseif ($_GET['status'] == 'updated') {
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>Course updated successfully.</div>";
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
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>Course $course_code deleted successfully.</div>";
        } else {
            $message = "<div style='background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;'>Cannot delete $course_code. It has active dependencies.</div>";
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Courses - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css"> <!-- Reusing standard list/table UI styles -->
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
            
            <div class="action-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search by Course Code or Name...">
                </div>
                <a href="add-course.php" class="btn-add-student">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Add New Course
                </a>
            </div>
            
            <?= $message ?>

            <div class="table-card">
                <div class="table-responsive">
                    <table class="data-table" id="courseTable">
                        <thead>
                            <tr>
                                <th>Course Code</th>
                                <th>Course Name</th>
                                <!-- <th>Registered Students</th>
                                <th>Exam Sessions</th> -->
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if($result && mysqli_num_rows($result) > 0): ?>
                                <?php while($row = mysqli_fetch_assoc($result)): ?>
                                <tr class="course-row">
                                    <td class="course-code font-medium" style="color: var(--primary-blue);"><?= htmlspecialchars($row['course_code']) ?></td>
                                    <td class="course-name"><?= htmlspecialchars($row['course_name']) ?></td>
                                    <!-- <td>
                                        <span style="background-color: #f3f4f6; padding: 0.25rem 0.75rem; border-radius: 9999px; font-size: 0.875rem; font-weight: 500; color: #4b5563;">
                                            <?= $row['total_students'] ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span style="background-color: #f3f4f6; padding: 0.25rem 0.75rem; border-radius: 9999px; font-size: 0.875rem; font-weight: 500; color: #4b5563;">
                                            <?= $row['total_exams'] ?>
                                        </span>
                                    </td> -->
                                    <td class="text-right">
                                        <div class="action-buttons">
                                            <!-- Manage / View Details -->
                                            <!-- <a href="view-course-details.php?id=<?= urlencode($row['course_code']) ?>" class="btn-icon" title="Manage Details" style="color: #4b5563; background-color: #f3f4f6;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                            </a> -->
                                            
                                            <!-- Edit -->
                                            <a href="edit-course.php?id=<?= urlencode($row['course_code']) ?>" class="btn-icon btn-edit" title="Edit Course">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                            </a>
                                            
                                            <!-- Delete -->
                                            <?php if ($row['total_students'] == 0 && $row['total_exams'] == 0): ?>
                                                <form method="POST" onsubmit="return confirm('Are you sure you want to delete this course permanently?');" style="margin: 0;">
                                                    <input type="hidden" name="course_code" value="<?= htmlspecialchars($row['course_code']) ?>">
                                                    <button type="submit" name="delete_course" class="btn-icon btn-delete" title="Delete Course">
                                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" disabled class="btn-icon" style="color: #9ca3af; background-color: #f3f4f6; cursor: not-allowed;" title="Cannot delete: Active dependencies exist">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="text-align: center; padding: 2rem; color: var(--text-muted);">No courses found in the system.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="empty-state hidden">
                    <p>No courses found matching your search.</p>
                </div>
            </div>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('searchInput');
            const tableRows = document.querySelectorAll('.course-row');
            const noResultsDiv = document.getElementById('noResults');
            const tableElement = document.getElementById('courseTable');

            if(searchInput) {
                searchInput.addEventListener('keyup', function() {
                    const filter = searchInput.value.toLowerCase();
                    let visibleCount = 0;

                    tableRows.forEach(row => {
                        const code = row.querySelector('.course-code').textContent.toLowerCase();
                        const name = row.querySelector('.course-name').textContent.toLowerCase();

                        if (code.includes(filter) || name.includes(filter)) {
                            row.style.display = '';
                            visibleCount++;
                        } else {
                            row.style.display = 'none';
                        }
                    });

                    if (visibleCount === 0) {
                        tableElement.style.display = 'none';
                        noResultsDiv.classList.remove('hidden');
                    } else {
                        tableElement.style.display = 'table';
                        noResultsDiv.classList.add('hidden');
                    }
                });
            }
        });
    </script>
</body>
</html>