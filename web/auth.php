<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header("Location: index.php");
    exit();
}

date_default_timezone_set('Asia/Kuala_Lumpur');

$current_page = basename($_SERVER['PHP_SELF']);
$user_role = strtolower($_SESSION['role']);
if ($user_role === 'exam invigilator') {
    $user_role = 'invigilator';
}

$shared_pages = ['homepage.php', 'logout.php'];

$role_permissions = [
    'admin' => [
        'topbar.php',
        'dashboard.php',
        'generate-report.php',
        'exam-scheduling.php',
        'create-exam-session.php',
        'edit-exam.php',
        'delete-exam.php',
        'exam-timetable.php',
        'view-exam-student.php',
        'update-session.php',
        'attendance-logging.php',
        'edit-attendance.php',
        'delete-attendance.php',
        'student-management.php',
        'edit-student.php',
        'delete-student.php',
        'face-registration.php',
        'add-student.php',
        'capture-upload.php',
        'delete-student.php',
        'camera-management.php',
        'add-camera.php',
        'edit-camera.php',
        'delete-camera.php',
        'camera-detail.php',
        'alert-device-management.php',
        'add-alert-device.php',
        'edit-alert-device.php',
        'delete-alert-device.php',
        'api-alert-device.php',
        'notification.php',
        'send-reminders.php',
        'api-notifications.php',
        'api-generate-report.php',
        'api-active-exams.php',
        'course-management.php',
        'view-course-details.php',
        'add-course.php',
        'edit-course.php',
        'update-attendance-ajax.php',
        'api-toggle-autostart.php',
        'view-student.php',
        'serve-image.php',
        'view-camera.php',
        'exam-session-management.php',
        'view-exam-session.php',
        'camera-status.php',
        'course-offering-management.php',
        'report.php',
        'process-report.php',
        'api-short-leave.php',
        'api-session-live-state.php',
        'test-suite.php',
        'api-test-db-tools.php',
        'face-accuracy-test.php',
        'api-face-accuracy-test.php',
        'hardware-camera-node.php',
        'api-camera-ingest.php'
    ],
    
    'invigilator' => [
        'topbar.php',
        'dashboard.php',
        'generate-report.php',
        'exam-timetable.php',
        'view-exam-student.php',
        'update-session.php',
        'attendance-logging-invigilator.php',
        'update-attendance-ajax.php',
        'notification.php',
        'api-notifications.php',
        'api-generate-report.php',
        'api-active-exams.php',
        'api-toggle-autostart.php',
        'exam-session-management.php',
        'view-exam-session.php',
        'invigilator-camera-status.php',
        'api-short-leave.php',
        'api-session-live-state.php',
        'view-camera.php',
        'camera-status.php',
        'stream-proxy.php',
        'api-check-camera.php',
        'api-alert-device.php',
        'serve-image.php',
        'report.php',
        'process-report.php',
        'face-accuracy-test.php',
        'api-face-accuracy-test.php',
        'hardware-camera-node.php',
        'api-camera-ingest.php'
    ],
    
    'student' => [
        'topbar.php',
        'exam-timetable-student.php',
        'attendance-history.php',
        'face-registration-student.php',
        'register-course.php',
        'notification.php',
        'process-student-face.php',
        'api-notifications.php',
        'serve-image.php'
    ]
];

// 3. CHECK AUTHORIZATION
$is_authorized = false;

if (in_array($current_page, $shared_pages)) {
    // It's a shared page, let them in
    $is_authorized = true;
} else {
    // Check if their role exists in the array AND if the current page is in their allowed list
    if (isset($role_permissions[$user_role]) && in_array($current_page, $role_permissions[$user_role])) {
        $is_authorized = true;
    }
}

// 4. KICK OUT UNAUTHORIZED USERS
if (!$is_authorized) {
    header("Location: homepage.php?error=access_denied");
    exit();
}
?>