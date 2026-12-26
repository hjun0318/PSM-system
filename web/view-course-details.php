<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id'])) { 
        header("Location: manage-courses.php"); 
        exit(); 
    }
    
    $course_code = mysqli_real_escape_string($conn, $_GET['id']);
    
    // Handle Removals
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['remove_student'])) {
            $matric = mysqli_real_escape_string($conn, $_POST['matric_id']);
            
            // 1. Delete orphaned attendance records for any exam sessions linked to this course
            $delete_attendance = "
                DELETE ar FROM attendance_record ar
                JOIN exam_session es ON ar.session_id = es.session_id
                WHERE ar.matric_id = '$matric' AND es.course_code = '$course_code'
            ";
            mysqli_query($conn, $delete_attendance);
            
            // 2. Remove the student from the course enrollment
            mysqli_query($conn, "DELETE FROM registered_course WHERE course_code = '$course_code' AND matric_id = '$matric'");
        }
        
        if (isset($_POST['delete_exam'])) {
            $session_id = intval($_POST['session_id']);
            
            // 1. First, delete all attendance records tied to this session to prevent foreign key errors
            mysqli_query($conn, "DELETE FROM attendance_record WHERE session_id = $session_id");
            
            // 2. Now that the dependencies are cleared, it is safe to delete the exam session
            mysqli_query($conn, "DELETE FROM exam_session WHERE session_id = $session_id");
        }
        header("Location: view-course-details.php?id=" . urlencode($course_code));
        exit();
    }

    ensure_registered_course_section_column($conn);
    $course_query = mysqli_query($conn, "SELECT * FROM course WHERE course_code = '$course_code'");
    $course = mysqli_fetch_assoc($course_query);
    
    $students = mysqli_query($conn, "SELECT rc.matric_id, u.name, cs.section_code FROM registered_course rc JOIN student s ON rc.matric_id = s.matric_id JOIN users u ON s.user_id = u.user_id LEFT JOIN course_section cs ON rc.section_id = cs.section_id WHERE rc.course_code = '$course_code' ORDER BY cs.section_code ASC, u.name ASC");
    $exams = mysqli_query($conn, "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE es.course_code = '$course_code' ORDER BY hs.exam_date ASC");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Details - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css"> <!-- Reusing table styles -->
    <script src="js/sidebar.js"></script>
    <style>
        /* Responsive 2-column grid for the tables */
        .grid-layout { display: grid; grid-template-columns: 1fr; gap: 2rem; margin-top: 1.5rem; }
        @media (min-width: 1024px) { .grid-layout { grid-template-columns: 1fr 1fr; } }
        
        .card-header-title { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--psm-border); background-color: var(--psm-surface-2); border-radius: 1rem 1rem 0 0; }
        .card-header-title h3 { font-size: 1.125rem; font-weight: 700; color: var(--psm-text); margin: 0; }
        
        /* OVERRIDES: Prevent table overflow forcing a horizontal scroll */
        .grid-column-wrapper { min-width: 0; width: 100%; }
        .details-table { min-width: 100% !important; table-layout: fixed; }
        .details-table th, .details-table td { word-wrap: break-word; white-space: normal; overflow-wrap: break-word; }
    </style>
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
            
            <div class="create-header" style="display: flex; align-items: center; margin-bottom: 2rem;">
                <a href="course-management.php" class="back-btn" style="display: inline-flex; align-items: center; color: var(--psm-text-muted); text-decoration: none; font-weight: 500; transition: color 0.2s;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem; margin-right: 0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    Back to Courses
                </a>
            </div>

            <div>
                <h2 style="font-size: 1.5rem; font-weight: 700; color: var(--psm-text);">
                    <?= htmlspecialchars($course['course_code']) ?> - <?= htmlspecialchars($course['course_name']) ?>
                </h2>
                <p style="color: var(--psm-text-muted); margin-top: 0.25rem;">Manage enrolled students and attached examination sessions for this course.</p>
            </div>

            <div class="grid-layout">
                
                <!-- Left Column: Students Table -->
                <div class="grid-column-wrapper">
                    <div class="table-card">
                        <div class="card-header-title">
                            <h3>Registered Students</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="data-table details-table">
                                <thead>
                                    <tr>
                                        <!-- Explicit width controls -->
                                        <th style="width: 45%;">Student Name</th>
                                        <th style="width: 35%;">Matric No</th>
                                        <th style="width: 20%;" class="text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(mysqli_num_rows($students) > 0): ?>
                                        <?php while($s = mysqli_fetch_assoc($students)): ?>
                                        <tr>
                                            <td class="font-medium"><?= htmlspecialchars($s['name']) ?></td>
                                            <td>
                                                <span style="color: var(--text-muted);"><?= strtoupper(htmlspecialchars($s['matric_id'])) ?></span>
                                                <?php if (!empty($s['section_code'])): ?>
                                                    <span class="psm-badge psm-badge--brand" style="margin-left: 0.4rem; font-size: 0.72rem; padding: 1px 7px;">Sec <?= htmlspecialchars($s['section_code']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-right">
                                                <form method="POST" onsubmit="return PSM.ask(event,{title:'Remove this student?',message:'Remove this student from the course?',confirmText:'Remove',tone:'danger',submit:this})" style="margin: 0; display: inline-block;">
                                                    <input type="hidden" name="matric_id" value="<?= $s['matric_id'] ?>">
                                                    <button type="submit" name="remove_student" class="btn-icon btn-delete" title="Remove Student">
                                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="3" style="text-align: center; padding: 2rem; color: var(--text-muted);">No students registered for this course yet.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Exams Table -->
                <div class="grid-column-wrapper">
                    <div class="table-card">
                        <div class="card-header-title">
                            <h3>Attached Exam Sessions</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="data-table details-table">
                                <thead>
                                    <tr>
                                        <!-- Explicit width controls -->
                                        <th style="width: 50%;">Date & Time</th>
                                        <th style="width: 30%;">Status</th>
                                        <th style="width: 20%;" class="text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(mysqli_num_rows($exams) > 0): ?>
                                        <?php while($e = mysqli_fetch_assoc($exams)): ?>
                                        <tr>
                                            <td>
                                                <strong><?= date("d M Y", strtotime($e['exam_date'])) ?></strong><br>
                                                <span style="font-size: 0.85rem; color: var(--text-muted);"><?= date("g:i A", strtotime($e['start_time'])) ?> - <?= date("g:i A", strtotime($e['end_time'])) ?></span>
                                            </td>
                                            <td>
                                                <?php if(strtolower($e['status']) == 'active'): ?>
                                                    <span class="status-pill status-success">Active</span>
                                                <?php elseif(strtolower($e['status']) == 'ended'): ?>
                                                    <span class="status-pill" style="background-color: var(--psm-border); color: var(--psm-text-muted);">Ended</span>
                                                <?php else: ?>
                                                    <span class="status-pill" style="background-color: var(--psm-primary-soft); color: var(--psm-primary); border: 1px solid var(--psm-primary-soft);">Upcoming</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-right">
                                                <form method="POST" onsubmit="return PSM.ask(event,{title:'Delete this exam session?',message:'Delete this exam session entirely? This will remove all associated attendance records.',confirmText:'Delete',tone:'danger',submit:this})" style="margin: 0; display: inline-block;">
                                                    <input type="hidden" name="session_id" value="<?= $e['session_id'] ?>">
                                                    <button type="submit" name="delete_exam" class="btn-icon btn-delete" title="Delete Exam Session">
                                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="3" style="text-align: center; padding: 2rem; color: var(--text-muted);">No exam sessions scheduled.</td>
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
<script src="js/psm/ui.js"></script>
</body>
</html>