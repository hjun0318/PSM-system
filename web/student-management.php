<?php
    require_once "db.php";
    include "auth.php";

    // Auto-Sync 'has_face' status with actual embedding data
    mysqli_query($conn, "
        UPDATE student s
        SET has_face = CASE 
            WHEN (SELECT COUNT(*) FROM facial_embedding fe WHERE fe.user_id = s.user_id) > 9 THEN 1 
            ELSE 0 
        END
    ");

    // Join both tables to get complete student information
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.has_face, s.faculty, s.programme
              FROM users u 
              JOIN student s ON u.user_id = s.user_id
              WHERE u.role = 'student'"; // Optional: assuming you track role as 'Student'
              
    $result = mysqli_query($conn, $query);
    $students = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $students[] = $row;
        }
    }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Management - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css">

    <script src="js/sidebar.js"></script>
    <script src="js/student-management.js"></script>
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

            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search by name or matric no&hellip;" aria-label="Search students by name or matric number">
                </div>
                <span class="psm-toolbar__spacer"></span>
                <span class="psm-u-subtle" id="studentCount"><?= count($students) ?> student<?= count($students) === 1 ? '' : 's' ?></span>
                <a href="add-student.php" class="psm-btn psm-btn--primary">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Add New Student
                </a>
            </div>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Matric No</th>
                                <th>Faculty</th>
                                <th>Prog.</th>
                                <th>Face Embeddings</th>
                                <th class="psm-table__actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($students as $student): ?>
                            <tr class="student-row">
                                <td class="student-name font-medium"><?= htmlspecialchars($student['name']) ?></td>
                                <td class="student-matric psm-u-mono"><?= strtoupper(htmlspecialchars($student['matric_id'])) ?></td>
                                <td><?= htmlspecialchars($student['faculty']) ?></td>
                                <td><?= htmlspecialchars($student['programme']) ?></td>
                                <td>
                                    <?php if($student['has_face']): ?>
                                        <span class="psm-status psm-status--success">Registered</span>
                                    <?php else: ?>
                                        <span class="psm-status psm-status--warning">Missing Face</span>
                                    <?php endif; ?>
                                </td>
                                <td class="psm-table__actions">
                                    <div class="action-buttons">
                                        <a href="view-student.php?id=<?= $student['matric_id'] ?>" class="psm-btn psm-btn--icon psm-btn--ghost-brand" title="View details" aria-label="View details for <?= htmlspecialchars($student['name']) ?>">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                        </a>
                                        <a href="edit-student.php?id=<?= $student['user_id'] ?>" class="psm-btn psm-btn--icon psm-btn--ghost" title="Edit student" aria-label="Edit <?= htmlspecialchars($student['name']) ?>">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                        </a>
                                        <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost-danger" onclick="confirmDelete(<?= $student['user_id'] ?>)" title="Delete student" aria-label="Delete <?= htmlspecialchars($student['name']) ?>">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="psm-empty hidden">
                    <p class="psm-empty__text">No students found matching your search.</p>
                </div>
            </div>

        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>
