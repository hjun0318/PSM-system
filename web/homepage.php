<?php
    session_start();
    require_once "db.php";
    include "auth.php";

    // Grab user details from session
    $user_name = isset($_SESSION['name']) ? $_SESSION['name'] : 'User';
    $user_role = isset($_SESSION['role']) ? $_SESSION['role'] : 'Student';
    
    // Normalize role for easy comparison
    $role_check = strtolower(trim($user_role));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="css/layout.css">
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Homepage";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            
            <div class="psm-hero">
                <div class="psm-hero__content">
                    <h2 class="psm-hero__title">Welcome back, <?= htmlspecialchars($user_name) ?>!</h2>
                    <p class="psm-hero__text">What would you like to access today? Select a module below to get started.</p>
                </div>
                <div class="psm-hero__date">
                    <span class="psm-hero__day"><?= date('d') ?></span>
                    <span class="psm-hero__month"><?= date('F Y') ?></span>
                </div>
            </div>

            <div class="psm-nav-grid">
                
                <?php if ($role_check == 'admin' || $role_check == 'administrator'): ?>
                    
                    <a href="dashboard.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Dashboard & Reporting</h3>
                            <p class="psm-nav-card__text">View system-wide statistics, active exams, overall attendance rates, and generate report.</p>
                        </div>
                    </a>

                    <a href="student-management.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--green">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Student Management</h3>
                            <p class="psm-nav-card__text">Register students and manage profiles.</p>
                        </div>
                    </a>

                    <a href="exam-scheduling.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--purple">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Exam Scheduling</h3>
                            <p class="psm-nav-card__text">Create, edit, and view the master calendar of all exam sessions.</p>
                        </div>
                    </a>

                    <a href="exam-session-management.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--orange">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Exam Timetable</h3>
                            <p class="psm-nav-card__text">Monitor live exam sessions and trigger backend attendance systems.</p>
                        </div>
                    </a>

                    <a href="attendance-logging.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--red">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Attendance Logging</h3>
                            <p class="psm-nav-card__text">Review, filter, and manually edit biometric attendance records.</p>
                        </div>
                    </a>
                    
                    <a href="camera-management.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Camera Management</h3>
                            <p class="psm-nav-card__text">Monitor the operational status and views of examination hall cameras.</p>
                        </div>
                    </a>

                <?php elseif ($role_check == 'exam invigilator' || $role_check == 'invigilator'): ?>
                    
                    <a href="dashboard.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Dashboard & Reporting</h3>
                            <p class="psm-nav-card__text">View system-wide statistics, active exams, overall attendance rates, and generate report.</p>
                        </div>
                    </a>

                    <a href="exam-timetable.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--purple">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Exam Timetable</h3>
                            <p class="psm-nav-card__text">Control panel to start and end exam sessions.</p>
                        </div>
                    </a>

                    <a href="attendance-logging-invigilator.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--orange">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Attendance Logging</h3>
                            <p class="psm-nav-card__text">Monitor real-time biometric check-ins for your active exams.</p>
                        </div>
                    </a>

                <?php else: ?>
                    
                    <a href="register-course.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--red">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Course Registration</h3>
                            <p class="psm-nav-card__text">Enroll in upcoming modules to sync with your exam schedule.</p>
                        </div>
                    </a>

                    <a href="exam-timetable-student.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--purple">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">My Exam Timetable</h3>
                            <p class="psm-nav-card__text">View your upcoming exam dates, times, and locations.</p>
                        </div>
                    </a>

                    <a href="attendance-history.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--orange">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Attendance History</h3>
                            <p class="psm-nav-card__text">Check your past exam attendance records and status.</p>
                        </div>
                    </a>

                    <a href="face-registration-student.php" class="psm-nav-card">
                        <div class="psm-nav-card__icon psm-nav-card__icon--green">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.121 17.804A13.937 13.937 0 0112 16c2.5 0 4.847.655 6.879 1.804M15 10a3 3 0 11-6 0 3 3 0 016 0zm6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <div class="psm-nav-card__body">
                            <h3 class="psm-nav-card__title">Face Registration</h3>
                            <p class="psm-nav-card__text">Register or upload your picture for biometric verification.</p>
                        </div>
                    </a>

                <?php endif; ?>

            </div>
        </main>
    </div>

    <script src="js/sidebar.js"></script>
<script src="js/psm/ui.js"></script>
</body>
</html>