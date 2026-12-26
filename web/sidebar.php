<?php
    // Get the current file name (e.g., 'homepage.php' or 'exam-scheduling.php')
    $current_page = basename($_SERVER['PHP_SELF']);

    // Safely get the user's role, default to guest if not set
    $role = isset($_SESSION['role']) ? strtolower($_SESSION['role']) : 'guest';

    // Identity shown in the rail footer card.
    $psm_user_name = '';
    if (isset($_SESSION['name']) && trim((string)$_SESSION['name']) !== '') {
        $psm_user_name = trim((string)$_SESSION['name']);
    } elseif (isset($_SESSION['email']) && trim((string)$_SESSION['email']) !== '') {
        $psm_user_name = trim((string)$_SESSION['email']);
    } else {
        $psm_user_name = 'Signed in';
    }
    $psm_user_initial = strtoupper(substr($psm_user_name, 0, 1));
    $psm_role_label = $role === 'guest' ? 'Guest' : $role;

    // Purge legacy Base64 avatar from $_SESSION (storing multi-MB Base64 in PHP session caused severe page slowdown)
    if (isset($_SESSION['user_avatar_base64'])) {
        unset($_SESSION['user_avatar_base64']);
    }

    // Resolve lightweight avatar URL (supports student reference photo & invigilator_images/{invigilator_id}.jpg)
    $psm_user_avatar_url = null;
    if (isset($_SESSION['user_id'])) {
        $uid = intval($_SESSION['user_id']);
        $shared_base = is_dir('/app/shared') ? '/app/shared' : (__DIR__ . '/../shared');
        $avatar_mtime = 0;

        // 1. Check biometric reference photo
        $ref_dir = $shared_base . "/user_face/{$uid}/reference";
        if (is_dir($ref_dir)) {
            foreach (scandir($ref_dir) as $f) {
                if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png|webp)$/i', $f)) {
                    $avatar_mtime = @filemtime($ref_dir . '/' . $f) ?: 1;
                    break;
                }
            }
        }

        // 2. Check invigilator_images/{invigilator_id}.*
        if ($avatar_mtime === 0) {
            if (!isset($_SESSION['invigilator_id']) && isset($conn)) {
                $inv_st = @mysqli_prepare($conn, "SELECT invigilator_id FROM invigilator WHERE user_id = ? LIMIT 1");
                if ($inv_st) {
                    mysqli_stmt_bind_param($inv_st, "i", $uid);
                    mysqli_stmt_execute($inv_st);
                    $inv_r = mysqli_fetch_assoc(mysqli_stmt_get_result($inv_st));
                    mysqli_stmt_close($inv_st);
                    $_SESSION['invigilator_id'] = ($inv_r && !empty($inv_r['invigilator_id'])) ? trim($inv_r['invigilator_id']) : '';
                }
            }
            $inv_id = trim((string)($_SESSION['invigilator_id'] ?? ''));
            if ($inv_id !== '') {
                $safe_inv = preg_replace('/[^a-zA-Z0-9._-]/', '', $inv_id);
                $inv_dir = $shared_base . "/invigilator_images";
                foreach (['jpg', 'jpeg', 'png', 'webp', 'JPG', 'JPEG', 'PNG'] as $ext) {
                    $cand = $inv_dir . '/' . $safe_inv . '.' . $ext;
                    if (is_file($cand)) {
                        $avatar_mtime = @filemtime($cand) ?: 1;
                        break;
                    }
                }
            }
        }

        if ($avatar_mtime > 0) {
            $psm_user_avatar_url = 'serve-image.php?t=' . urlencode(base64_encode((string)$uid)) . '&type=avatar&v=' . $avatar_mtime;
        }
    }

    // Heroicons (outline, 24x24) — stroke/currentColor come from the wrapper <svg>.
    $psm_icons = [
        'home'      => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h3.5v-5.5h5V21H18a1 1 0 0 0 1-1V9.5"/>',
        'dashboard' => '<path d="M3 13h8V3H3v10Zm10 8h8V11h-8v10ZM3 21h8v-5H3v5Zm10-13h8V3h-8v5Z"/>',
        'calendar'  => '<path d="M8 3v4M16 3v4M4 11h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/>',
        'sessions'  => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><path d="M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2"/><path d="m9 13 2 2 4-4"/>',
        'course'    => '<path d="M12 6.5v13"/><path d="M12 6.5C10.9 5.6 9.3 5 7.5 5S4.1 5.6 3 6.5v13C4.1 18.6 5.7 18 7.5 18s3.4.6 4.5 1.5"/><path d="M12 6.5C13.1 5.6 14.7 5 16.5 5S19.9 5.6 21 6.5v13C19.9 18.6 18.3 18 16.5 18s-3.4.6-4.5 1.5"/>',
        'offering'  => '<path d="M4 7.5 12 3.5l8 4-8 4-8-4Z"/><path d="m4 12.5 8 4 8-4"/><path d="m4 16.5 8 4 8-4"/>',
        'students'  => '<path d="M16 20v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V20"/><circle cx="9.5" cy="7.5" r="3.5"/><path d="M17 11a3 3 0 1 0 0-6"/><path d="M21 20v-1.5a4 4 0 0 0-3-3.87"/>',
        'attendance'=> '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>',
        'camera'    => '<rect x="3" y="7" width="12" height="10" rx="2"/><path d="m15 11 5-3v8l-5-3"/>',
        'buzzer'    => '<path d="M11 5 6 9H3v6h3l5 4V5Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/>',
        'analytics' => '<path d="M4 20h16"/><rect x="5" y="11" width="3" height="6" rx="1"/><rect x="10.5" y="7" width="3" height="10" rx="1"/><rect x="16" y="13" width="3" height="4" rx="1"/>',
        'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5V12l3 2"/>',
        'face'      => '<circle cx="12" cy="11" r="4"/><path d="M5.5 20a6.5 6.5 0 0 1 13 0"/><path d="M9.5 8.5 11 10l3.5-3.5"/>',
        'testing'   => '<path d="M9 3h6M10 3v5.2L5.2 16.5A2 2 0 0 0 6.9 19.5h10.2a2 2 0 0 0 1.7-3L14 8.2V3"/><path d="M8.5 14.5h7"/>',
        'logout'    => '<path d="M15 16l4-4-4-4"/><path d="M19 12H9"/><path d="M12 20H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6"/>',
    ];

    if (!function_exists('psm_nav_item')) {
        /**
         * Renders one rail entry. Keeps the legacy .nav-link / .active contract
         * that layout.css, compat.css and the page scripts rely on.
         */
        function psm_nav_item($href, $label, $icon_key, $is_active, $icons, $extra_class = '')
        {
            $cls = 'nav-link' . ($is_active ? ' active' : '') . ($extra_class !== '' ? ' ' . $extra_class : '');
            $path = isset($icons[$icon_key]) ? $icons[$icon_key] : '';
            echo '<a href="' . $href . '" class="' . $cls . '">'
               . '<svg class="psm-nav-icon" fill="none" stroke="currentColor" stroke-width="1.7" '
               . 'stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true">'
               . $path . '</svg>'
               . '<span class="nav-link__text">' . htmlspecialchars($label) . '</span>'
               . '</a>';
        }
    }

    if (!function_exists('psm_nav_group')) {
        function psm_nav_group($label)
        {
            echo '<div class="psm-nav-group">';
            if ($label !== '') {
                echo '<span class="psm-nav-group__label">' . htmlspecialchars($label) . '</span>';
            }
        }

        function psm_nav_group_end()
        {
            echo '</div>';
        }
    }
?>

<aside id="mySidenav" class="sidebar">
    <div class="sidebar-header" style="justify-content: flex-end;">
        <button class="close-btn" onclick="toggleNav()" aria-label="Collapse navigation" title="Collapse sidebar">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"></path></svg>
        </button>
    </div>

    <nav class="sidebar-nav">
        <?php if ($role === 'administrator' || $role === 'admin'): ?>
            <?php psm_nav_group('Overview'); ?>
                <?php psm_nav_item('homepage.php', 'Home Page', 'home', $current_page === 'homepage.php', $psm_icons); ?>
                <?php psm_nav_item('dashboard.php', 'Dashboard & Reporting', 'dashboard', $current_page === 'dashboard.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

            <?php psm_nav_group('Scheduling'); ?>
                <?php psm_nav_item('exam-scheduling.php', 'Exam Scheduling', 'calendar', in_array($current_page, ['exam-scheduling.php', 'create-exam.php', 'edit-exam.php'], true), $psm_icons); ?>
                <?php psm_nav_item('exam-session-management.php', 'Exam Session Management', 'sessions', in_array($current_page, ['exam-session-management.php', 'view-exam-session.php'], true), $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

            <?php psm_nav_group('Academics'); ?>
                <?php psm_nav_item('course-management.php', 'Course Management', 'course', in_array($current_page, ['course-management.php', 'edit-course.php'], true), $psm_icons); ?>
                <?php psm_nav_item('course-offering-management.php', 'Course Offerings', 'offering', $current_page === 'course-offering-management.php', $psm_icons); ?>
                <?php psm_nav_item('student-management.php', 'Student Management', 'students', in_array($current_page, ['student-management.php', 'view-student.php', 'edit-student.php'], true), $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

            <?php psm_nav_group('Operations'); ?>
                <?php psm_nav_item('attendance-logging.php', 'Attendance Logging', 'attendance', in_array($current_page, ['attendance-logging.php', 'edit-attendance.php'], true), $psm_icons); ?>
                <?php psm_nav_item('camera-management.php', 'Camera Management', 'camera', in_array($current_page, ['camera-management.php', 'camera-detail.php'], true), $psm_icons); ?>
                <!-- <?php psm_nav_item('hardware-camera-node.php', 'Hardware Camera Node', 'camera', $current_page === 'hardware-camera-node.php', $psm_icons); ?> -->
                <?php psm_nav_item('alert-device-management.php', 'Alert Devices', 'buzzer', in_array($current_page, ['alert-device-management.php', 'add-alert-device.php', 'edit-alert-device.php'], true), $psm_icons); ?>
                <?php psm_nav_item('report.php', 'Reporting and Analytics', 'analytics', $current_page === 'report.php', $psm_icons); ?>
                <!-- <?php psm_nav_item('face-accuracy-test.php', 'Accuracy Testing', 'testing', $current_page === 'face-accuracy-test.php', $psm_icons); ?> -->
                <!-- <?php psm_nav_item('test-suite.php', 'Testing & DB Reset', 'testing', $current_page === 'test-suite.php', $psm_icons); ?> -->
            <?php psm_nav_group_end(); ?>

        <?php elseif ($role === 'exam invigilator' || $role === 'invigilator'): ?>
            <?php psm_nav_group('Overview'); ?>
                <?php psm_nav_item('homepage.php', 'Home Page', 'home', $current_page === 'homepage.php', $psm_icons); ?>
                <?php psm_nav_item('dashboard.php', 'Dashboard & Reporting', 'dashboard', $current_page === 'dashboard.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

            <?php psm_nav_group('My Duties'); ?>
                <?php psm_nav_item('exam-session-management.php', 'Exam Sessions', 'sessions', in_array($current_page, ['exam-session-management.php', 'view-exam-session.php'], true), $psm_icons); ?>
                <?php psm_nav_item('invigilator-camera-status.php', 'Camera Status', 'camera', in_array($current_page, ['invigilator-camera-status.php', 'camera-status.php', 'view-camera.php'], true), $psm_icons); ?>
                <?php psm_nav_item('hardware-camera-node.php', 'Hardware Camera Node', 'camera', $current_page === 'hardware-camera-node.php', $psm_icons); ?>
                <?php psm_nav_item('attendance-logging-invigilator.php', 'Attendance Logging', 'attendance', in_array($current_page, ['attendance-logging-invigilator.php', 'edit-attendance.php'], true), $psm_icons); ?>
                <?php psm_nav_item('report.php', 'Reporting and Analytics', 'analytics', $current_page === 'report.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

        <?php elseif ($role === 'student'): ?>
            <?php psm_nav_group('My Studies'); ?>
                <?php psm_nav_item('homepage.php', 'Home Page', 'home', $current_page === 'homepage.php', $psm_icons); ?>
                <?php psm_nav_item('exam-timetable-student.php', 'My Exam Timetable', 'calendar', $current_page === 'exam-timetable-student.php', $psm_icons); ?>
                <?php psm_nav_item('attendance-history.php', 'Attendance History', 'clock', $current_page === 'attendance-history.php', $psm_icons); ?>
                <?php psm_nav_item('register-course.php', 'Course Registration', 'course', $current_page === 'register-course.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

            <?php psm_nav_group('Account'); ?>
                <?php psm_nav_item('face-registration-student.php', 'Face Registration', 'face', $current_page === 'face-registration-student.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>

        <?php else: ?>
            <?php psm_nav_group(''); ?>
                <?php psm_nav_item('homepage.php', 'Home Page', 'home', $current_page === 'homepage.php', $psm_icons); ?>
            <?php psm_nav_group_end(); ?>
        <?php endif; ?>

        <div class="psm-sidebar-user">
            <?php if (!empty($psm_user_avatar_url)): ?>
                <img src="<?= htmlspecialchars($psm_user_avatar_url) ?>" alt="<?= htmlspecialchars($psm_user_name) ?>" class="psm-sidebar-user__avatar" style="object-fit: cover; width: 30px; height: 30px; border-radius: 50%; padding: 0;" onerror="this.style.display='none'; this.nextElementSibling.style.display='grid';">
                <span class="psm-sidebar-user__avatar" aria-hidden="true" style="display: none;"><?= htmlspecialchars($psm_user_initial) ?></span>
            <?php else: ?>
                <span class="psm-sidebar-user__avatar" aria-hidden="true"><?= htmlspecialchars($psm_user_initial) ?></span>
            <?php endif; ?>
            <span class="psm-sidebar-user__meta">
                <span class="psm-sidebar-user__name"><?= htmlspecialchars($psm_user_name) ?></span>
                <span class="psm-sidebar-user__role"><?= htmlspecialchars($psm_role_label) ?></span>
            </span>
        </div>

        <?php psm_nav_item('logout.php', 'Logout', 'logout', false, $psm_icons, 'logout-link'); ?>
    </nav>
</aside>
