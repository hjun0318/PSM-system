<?php
    require_once "db.php";
    include "auth.php";

    // Auto-Sync 'has_face' status with actual embedding data
    mysqli_query($conn, "
        UPDATE student s
        SET has_face = CASE 
            WHEN (SELECT COUNT(*) FROM facial_embedding fe WHERE fe.user_id = s.user_id) > 0 THEN 1 
            ELSE 0 
        END
    ");

    // Join both tables to get complete student information
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.has_face, s.faculty, s.programme_code 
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Management - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css">

    <script src="js/sidebar.js"></script>
    <script src="js/student-management.js"></script>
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
            
            <div class="action-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search by Name or Matric No...">
                </div>

                <a href="face-registration.php" class="btn-add-student">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Add New Student
                </a>
            </div>

            <div class="table-card">
                <div class="table-responsive">
                    <table class="data-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Matric No</th>
                                <th>Faculty</th>
                                <th>Prog.</th>
                                <th>Face Embeddings</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($students as $student): ?>
                            <tr class="student-row">
                                <td class="student-name font-medium"><?= htmlspecialchars($student['name']) ?></td>
                                <td class="student-matric"><?= strtoupper(htmlspecialchars($student['matric_id'])) ?></td>
                                <td><?= htmlspecialchars($student['faculty']) ?></td>
                                <td><?= htmlspecialchars($student['programme_code']) ?></td>
                                <td>
                                    <?php if($student['has_face']): ?>
                                        <span class="status-pill status-success">Registered</span>
                                    <?php else: ?>
                                        <span class="status-pill status-warning">Missing Face</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <div class="action-buttons">
                                        <a href="view-student.php?id=<?= $student['matric_id'] ?>" class="btn-icon" style="color: var(--primary-blue); background: #eff6ff; padding: 0.5rem; border-radius: 0.25rem; display: inline-flex;" title="View Details">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                        </a>
                                        <a href="edit-student.php?id=<?= $student['user_id'] ?>" class="btn-icon btn-edit" title="Edit Student">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                        </a>
                                        <button class="btn-icon btn-delete" onclick="confirmDelete(<?= $student['user_id'] ?>)" title="Delete Student">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="empty-state hidden">
                    <p>No students found matching your search.</p>
                </div>
            </div>

        </main>
    </div>

</body>
</html>