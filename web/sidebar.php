<?php
    // Get the current file name (e.g., 'homepage.php' or 'exam-scheduling.php')
    $current_page = basename($_SERVER['PHP_SELF']);
    
    // Safely get the user's role, default to guest if not set
    $role = isset($_SESSION['role']) ? strtolower($_SESSION['role']) : 'guest';
?>

<div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

<aside id="mySidenav" class="sidebar">
    <div class="sidebar-header">
        <h2>Menu</h2>
        <button class="close-btn" onclick="closeNav()">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>
    </div>
    
    <nav class="sidebar-nav">
        <a href="homepage.php" class="nav-link <?= ($current_page == 'homepage.php') ? 'active' : '' ?>">Home Page</a>

        <?php if ($role === 'administrator' || $role === 'admin'): ?>
            <!-- Administrator Links -->
            <a href="dashboard.php" class="nav-link <?= ($current_page == 'dashboard.php') ? 'active' : '' ?>">Dashboard & Reporting</a>
            <a href="exam-scheduling.php" class="nav-link <?= ($current_page == 'exam-scheduling.php' || $current_page == 'create-exam.php' || $current_page == 'edit-exam.php') ? 'active' : '' ?>">Exam Scheduling</a>
            <a href="exam-session-management.php" class="nav-link <?= ($current_page == 'exam-session-management.php' || $current_page == 'view-exam-session.php') ? 'active' : '' ?>">Exam Session Management</a>
            <a href="course-management.php" class="nav-link <?= ($current_page == 'course-management.php' || $current_page == 'edit-course.php') ? 'active' : '' ?>">Course Management</a>
            <a href="course-offering-management.php" class="nav-link <?= ($current_page == 'course-offering-management.php') ? 'active' : '' ?>">Course Offering Management</a>
            <a href="attendance-logging.php" class="nav-link <?= ($current_page == 'attendance-logging.php' || $current_page == 'edit-attendance.php') ? 'active' : '' ?>">Attendance Logging</a>
            <a href="student-management.php" class="nav-link <?= ($current_page == 'student-management.php' || $current_page == 'view-student   .php' || $current_page == 'edit-student.php') ? 'active' : '' ?>">Student Management</a>
            <a href="camera-management.php" class="nav-link <?= ($current_page == 'camera-management.php' || $current_page == 'camera-detail.php') ? 'active' : '' ?>">Camera Management</a>
            <a href="report.php" class="nav-link <?= ($current_page == 'report.php') ? 'active' : '' ?>">Reporting and Analytics</a>
            
        <?php elseif ($role === 'exam invigilator' || $role === 'invigilator'): ?>
            <!-- Invigilator Links -->
            <a href="dashboard.php" class="nav-link <?= ($current_page == 'dashboard.php') ? 'active' : '' ?>">Dashboard & Reporting</a>
            <a href="exam-timetable.php" class="nav-link <?= ($current_page == 'exam-timetable.php') ? 'active' : '' ?>">Exam Timetable</a>
            <a href="attendance-logging-invigilator.php" class="nav-link <?= ($current_page == 'attendance-logging-invigilator.php' || $current_page == 'edit-attendance.php') ? 'active' : '' ?>">Attendance Logging</a>
        
        <?php elseif ($role === 'student'): ?>
            <!-- Student Links -->
            <a href="exam-timetable-student.php" class="nav-link <?= ($current_page == 'exam-timetable-student.php') ? 'active' : '' ?>">My Exam Timetable</a>
            <a href="attendance-history.php" class="nav-link <?= ($current_page == 'attendance-history.php') ? 'active' : '' ?>">Attendance History</a>
            <a href="face-registration-student.php" class="nav-link <?= ($current_page == 'face-registration-student.php') ? 'active' : '' ?>">Face Registration</a>
            <a href="register-course.php" class="nav-link <?= ($current_page == 'register-course.php') ? 'active' : '' ?>">Course Registration</a>
        
        <?php endif; ?>

        <a href="logout.php" class="nav-link logout-link">Logout</a>
    </nav>
</aside>