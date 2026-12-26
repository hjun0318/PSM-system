<?php
    require_once "db.php";
    include "auth.php";
    
    // --- INITIAL FETCH FOR TIER 1 KPIs, HARDWARE HEALTH & TIER 3 TABLES ---
    ensure_camera_source_type_column($conn);
    $user_role_lower = strtolower(trim($_SESSION['role'] ?? ''));
    $is_admin_user = in_array($user_role_lower, ['admin', 'administrator'], true);
    $camera_page_url = $is_admin_user ? 'camera-management.php' : 'invigilator-camera-status.php';

    // 0. Active Semester Context
    $active_sem_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1"));
    $active_sem_label = $active_sem_row ? ($active_sem_row['academic_year'] . ' — Semester ' . $active_sem_row['semester_no']) : 'No Active Semester';

    // 1. Exams Today & Scheduled Next 7 Days
    $exams_today = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE hs.exam_date = CURDATE()"))['c'] ?? 0);
    $exams_week = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE hs.exam_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)"))['c'] ?? 0);

    // 2. Cameras Online / Total & Per-Hall Health
    $total_cams = 0;
    $online_cams = 0;
    $offline_cams = 0;
    $camera_list = [];
    $cam_all_q = mysqli_query($conn, "
        SELECT c.camera_id, c.type, COALESCE(c.source_type, 'rtsp') AS source_type, c.rtsp, c.operational_status,
               TIMESTAMPDIFF(SECOND, c.last_seen, NOW()) AS age_sec, COALESCE(eh.location, 'Unassigned') AS hall_name
        FROM camera c
        LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id
        ORDER BY eh.location ASC, c.camera_id ASC
    ");
    if ($cam_all_q) {
        while ($c_r = mysqli_fetch_assoc($cam_all_q)) {
            $cid = intval($c_r['camera_id']);
            $is_hw = (strtolower($c_r['source_type']) === 'hardware' || stripos(trim($c_r['rtsp'] ?? ''), 'hardware://') === 0);
            $is_on = (strtolower(trim($c_r['operational_status'] ?? '')) === 'active');
            if ($is_hw) {
                $hb_f = "/tmp/psm_hw_cam_hb_{$cid}";
                $hb_ok = is_file($hb_f) && ((time() - @filemtime($hb_f)) <= 15);
                $age = ($c_r['age_sec'] !== null) ? intval($c_r['age_sec']) : 999999;
                $is_on = ($hb_ok || ($is_on && $age <= 15));
            }
            if (is_file("/tmp/psm_demo_cam_{$cid}")) {
                $is_on = true;
            }
            $c_r['is_online'] = $is_on;
            $c_r['is_hw'] = $is_hw;
            $camera_list[] = $c_r;
            $total_cams++;
            if ($is_on) $online_cams++; else $offline_cams++;
        }
    }

    // 2.5 Hall Alert Devices (ESP32 Buzzers)
    $total_buzzers = 0;
    $online_buzzers = 0;
    $buzzer_list = [];
    $ad_tbl = @mysqli_query($conn, "SHOW TABLES LIKE 'alert_device'");
    if ($ad_tbl && mysqli_num_rows($ad_tbl) > 0) {
        $ad_q = mysqli_query($conn, "
            SELECT ad.device_id, ad.device_name, ad.operational_status, ad.is_muted, ad.last_seen,
                   COALESCE(eh.location, 'Unassigned') AS hall_name
            FROM alert_device ad
            LEFT JOIN exam_hall eh ON ad.exam_hall_id = eh.exam_hall_id
            ORDER BY eh.location ASC, ad.device_id ASC
        ");
        if ($ad_q) {
            while ($ad = mysqli_fetch_assoc($ad_q)) {
                $is_fresh = (!empty($ad['last_seen']) && strtotime($ad['last_seen']) >= time() - 75);
                $ad['is_online'] = (strtolower($ad['operational_status'] ?? '') === 'active' && $is_fresh);
                $total_buzzers++;
                if ($ad['is_online']) $online_buzzers++;
                $buzzer_list[] = $ad;
            }
        }
    }

    // 3. Student Face Registration Progress & Overall Historical Attendance Rate
    $total_students_db = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM student"))['c'] ?? 0);
    $pending_reg = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM student WHERE has_face = 0"))['c'] ?? 0);
    $registered_faces = max(0, $total_students_db - $pending_reg);
    $face_reg_pct = $total_students_db > 0 ? round(($registered_faces / $total_students_db) * 100) : 0;

    $total_courses_db = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM course"))['c'] ?? 0);
    $total_halls_db = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM exam_hall"))['c'] ?? 0);

    $overall_attn_row = mysqli_fetch_assoc(mysqli_query($conn, "
        SELECT COUNT(*) AS tot,
               SUM(CASE WHEN LOWER(ar.status) IN ('attend', 'present') THEN 1 ELSE 0 END) AS pres
        FROM attendance_record ar
        JOIN exam_session es ON ar.session_id = es.session_id
        WHERE LOWER(es.status) IN ('ended', 'completed')
    "));
    $overall_attn_tot = intval($overall_attn_row['tot'] ?? 0);
    $overall_attn_pres = intval($overall_attn_row['pres'] ?? 0);
    $overall_attn_rate = $overall_attn_tot > 0 ? round(($overall_attn_pres / $overall_attn_tot) * 100) : 0;

    // 4. Upcoming Sessions (Next 7 Days)
    $upcoming_query = "
        SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, hs.is_auto_start, hs.auto_start_time,
               c.course_name, eh.location,
               (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = es.course_code) AS enrolled_cnt
        FROM exam_session es 
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        JOIN course c ON es.course_code = c.course_code 
        JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id 
        WHERE hs.exam_date >= CURDATE() AND LOWER(es.status) IN ('off', 'scheduled', 'upcoming') 
        ORDER BY hs.exam_date ASC, hs.start_time ASC LIMIT 6
    ";
    $upcoming_result = mysqli_query($conn,$upcoming_query);

    // 5. Recently Completed Sessions (store in array so we can render both Trend Chart & Table)
    $completed_query = "
        SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, c.course_name, eh.location,
            (SELECT COUNT(*) FROM attendance_record WHERE session_id = es.session_id) as total_students,
            (SELECT COUNT(*) FROM attendance_record WHERE session_id = es.session_id AND LOWER(status) IN ('attend', 'present')) as present_students
        FROM exam_session es 
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        JOIN course c ON es.course_code = c.course_code 
        JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
        WHERE LOWER(es.status) = 'ended' 
        ORDER BY hs.exam_date DESC, hs.start_time DESC LIMIT 6
    ";
    $completed_result = mysqli_query($conn,$completed_query);
    $completed_sessions = [];
    if ($completed_result) {
        while ($er = mysqli_fetch_assoc($completed_result)) {
            $er['rate'] = ($er['total_students'] > 0) ? round(($er['present_students'] / $er['total_students']) * 100) : 0;
            $completed_sessions[] = $er;
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <script src="js/sidebar.js"></script>
    <style>
        /* Welcome Banner & Quick Actions */
        .dash-hero {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            margin-bottom: 1.25rem;
            padding: 1.1rem 1.35rem;
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-radius: 0.9rem;
        }
        .dash-hero__title {
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--psm-text);
            margin: 0 0 0.25rem 0;
        }
        .dash-hero__sub {
            font-size: 0.84rem;
            color: var(--psm-text-muted);
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .quick-actions-bar {
            display: flex;
            gap: 0.5rem;
            flex-wrap: wrap;
            align-items: center;
        }
        .quick-action-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.48rem 0.9rem;
            border-radius: 9999px;
            font-size: 0.82rem;
            font-weight: 600;
            text-decoration: none;
            background: var(--psm-surface-2);
            color: var(--psm-text);
            border: 1px solid var(--psm-border-strong);
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .quick-action-pill:hover {
            border-color: var(--psm-primary);
            color: var(--psm-primary);
            background: var(--psm-primary-soft);
        }
        .quick-action-pill--primary {
            background: var(--psm-primary);
            color: #ffffff;
            border-color: var(--psm-primary);
        }
        .quick-action-pill--primary:hover {
            background: var(--psm-primary-hover);
            color: #ffffff;
        }

        /* TIER 1: KPI Row */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .stat-sub {
            font-size: 0.76rem;
            color: var(--psm-text-muted);
            margin-top: 0.25rem;
        }
        .mini-bar-track {
            width: 100%;
            height: 6px;
            background: var(--psm-surface-3);
            border-radius: 9999px;
            overflow: hidden;
            margin-top: 0.45rem;
        }
        .mini-bar-fill {
            height: 100%;
            border-radius: 9999px;
            background: var(--psm-primary);
        }

        /* Insights & Hardware Row */
        .dash-insights-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.25rem;
            margin-bottom: 1.5rem;
        }
        .trend-row {
            display: flex;
            flex-direction: column;
            gap: 0.3rem;
            padding: 0.55rem 0;
            border-bottom: 1px solid var(--psm-surface-3);
        }
        .trend-row:last-child { border-bottom: none; }
        .trend-row__top {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 0.5rem;
            font-size: 0.84rem;
        }
        .hw-chip-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
            gap: 0.6rem;
        }
        .hw-chip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding: 0.55rem 0.75rem;
            border-radius: 0.6rem;
            border: 1px solid var(--psm-border);
            background: var(--psm-surface-2);
            font-size: 0.8rem;
        }
        .hw-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            flex-shrink: 0;
        }

        /* TIER 2: Split View */
        .live-ops-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 1.25rem;
            margin-bottom: 1.5rem;
        }
        @media (max-width: 1024px) {
            .live-ops-grid,
            .dash-insights-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 640px) {
            .dash-hero {
                padding: 0.9rem 1rem;
                flex-direction: column;
                align-items: stretch;
            }
            .dash-hero__title { font-size: 1.05rem; }
            .quick-actions-bar {
                flex-wrap: nowrap;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                padding-bottom: 0.2rem;
            }
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 0.7rem;
                margin-bottom: 1.15rem;
            }
            .stat-card { padding: 0.85rem !important; }
            .stat-card h3 { font-size: 0.75rem !important; }
            .stat-number { font-size: 1.35rem !important; }
            .card { padding: 1rem !important; }
            .hw-chip-grid { grid-template-columns: 1fr; }
            .dashboard-table th, .dashboard-table td {
                padding: 0.55rem 0.5rem !important;
                font-size: 0.78rem !important;
            }
        }

        /* Progress Bar */
        .progress-wrapper { margin: 1.5rem 0; }
        .progress-labels { display: flex; justify-content: space-between; font-size: 0.85rem; color: var(--text-muted); margin-bottom: 0.5rem; font-weight: 600; }
        .progress-track { width: 100%; height: 8px; background-color: var(--border-light); border-radius: 999px; overflow: hidden; }
        .progress-fill { height: 100%; background-color: var(--primary-blue); border-radius: 999px; transition: width 1s ease-in-out; }

        /* Live Feed */
        .feed-container { max-height: 450px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.75rem; padding-right: 0.5rem; }
        .feed-item { padding: 0.75rem; border-radius: 0.65rem; font-size: 0.85rem; display: flex; align-items: center; gap: 0.75rem; border: 1px solid transparent; }
        .feed-item.alert { background-color: var(--psm-danger-soft); border-color: var(--psm-danger-border); color: var(--psm-danger-text); }
        .feed-item.success { background-color: var(--psm-surface-2); border-color: var(--border-light); color: var(--text-dark); }
        .feed-item.warning { background-color: var(--psm-warning-soft); border-color: var(--psm-warning-border); color: var(--psm-warning-text); }
        .feed-thumb {
            width: 44px;
            height: 44px;
            border-radius: 0.5rem;
            overflow: hidden;
            flex-shrink: 0;
            background: var(--psm-surface-3);
            border: 1px solid var(--psm-border-strong);
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: zoom-in;
        }
        .feed-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .feed-thumb--placeholder { cursor: default; color: var(--psm-text-muted); }
        .feed-time { font-size: 0.75rem; color: var(--text-muted); white-space: nowrap; }

        /* Dashboard Lightbox */
        .dash-lightbox {
            position: fixed !important;
            inset: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            background: rgba(0, 0, 0, 0.8) !important;
            backdrop-filter: blur(6px);
            z-index: 9999999 !important;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            box-sizing: border-box;
        }
        .dash-lightbox__card {
            position: relative;
            background: var(--psm-surface);
            border: 1px solid var(--psm-border-strong);
            border-radius: 1rem;
            overflow: hidden;
            max-width: 90vw;
            max-height: 88vh;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.5);
            display: flex;
            flex-direction: column;
        }
        .dash-lightbox__close {
            position: absolute;
            top: 0.65rem;
            right: 0.65rem;
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: rgba(0, 0, 0, 0.65);
            color: #fff;
            border: none;
            font-size: 1.25rem;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
        }
        .dash-lightbox__img-wrap {
            padding: 1rem;
            background: #0b0f19;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .dash-lightbox__img-wrap img {
            max-width: 100%;
            max-height: calc(85vh - 100px);
            object-fit: contain;
            border-radius: 0.5rem;
        }
        .dash-lightbox__meta {
            padding: 0.85rem 1.25rem;
            background: var(--psm-surface);
            border-top: 1px solid var(--psm-border);
        }

        /* TIER 3: Table Stack */
        .dashboard-details-split { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; }
        @media (max-width: 1024px) { .dashboard-details-split { grid-template-columns: 1fr; } }
        
        /* Animations */
        @keyframes pulse-red { 0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); } 70% { transform: scale(1); box-shadow: 0 0 0 10px rgba(220, 38, 38, 0); } 100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); } }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php 
            $page_title = "Dashboard & Reporting";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <?php if (isset($_GET['notif_success'])): ?>
                <div style="background-color: var(--psm-success-soft); color: var(--psm-success-text); padding: 1rem; border-radius: 0.5rem; border: 1px solid var(--psm-success-border); font-weight: 600; margin-bottom: 1.5rem;">
                    Successfully sent reminders to <?= intval($_GET['notif_success']) ?> unregistered student(s).
                </div>
            <?php endif; ?>

            <!-- Context Hero & Quick Actions -->
            <div class="dash-hero">
                <div>
                    <h1 class="dash-hero__title">Welcome back, <?= htmlspecialchars($_SESSION['name'] ?? 'User') ?></h1>
                    <div class="dash-hero__sub">
                        <span class="psm-badge psm-badge--brand"><?= htmlspecialchars($active_sem_label) ?></span>
                        <span><?= date('l, j F Y') ?></span>
                        <span>&bull; <?= $total_courses_db ?> Courses &bull; <?= $total_halls_db ?> Exam Halls</span>
                    </div>
                </div>
                <div class="quick-actions-bar">
                    <?php if ($is_admin_user): ?>
                        <a href="exam-scheduling.php" class="quick-action-pill quick-action-pill--primary">+ Schedule Exam</a>
                    <?php endif; ?>
                    <a href="exam-session-management.php" class="quick-action-pill">Exam Sessions</a>
                    <a href="report.php" class="quick-action-pill">Reports</a>
                    <a href="<?= $camera_page_url ?>" class="quick-action-pill">Cameras</a>
                    <?php if ($is_admin_user): ?>
                        <a href="alert-device-management.php" class="quick-action-pill">Alert Devices</a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- TIER 1: Real-Time & System KPI Row -->
            <div class="stats-grid">
                <div class="card stat-card">
                    <h3>Active Exams</h3>
                    <p class="stat-number" id="stat-active" style="color: var(--psm-primary);">0</p>
                    <div class="stat-sub">Live monitoring now</div>
                </div>
                <div class="card stat-card">
                    <h3>Exams Today</h3>
                    <p class="stat-number"><?= htmlspecialchars($exams_today) ?></p>
                    <div class="stat-sub"><?= $exams_week ?> in next 7 days</div>
                </div>
                <div class="card stat-card">
                    <h3 id="stat-rate-label">Attendance Rate</h3>
                    <p class="stat-number" id="stat-rate" data-overall="<?= $overall_attn_rate ?>" style="color: var(--psm-success);"><?= $overall_attn_rate ?>%</p>
                    <div class="stat-sub" id="stat-rate-sub"><?= $overall_attn_pres ?>/<?= $overall_attn_tot ?> historical</div>
                </div>
                <div class="card stat-card">
                    <h3>Security Alerts</h3>
                    <p class="stat-number" id="stat-alerts" style="color: var(--psm-danger);">0</p>
                    <div class="stat-sub">Active unresolved</div>
                </div>
                <div class="card stat-card">
                    <h3>Hall Cameras</h3>
                    <p class="stat-number" style="color: <?= $offline_cams > 0 ? '#f59e0b' : 'var(--psm-success)' ?>;"><?= $online_cams ?>/<?= $total_cams ?></p>
                    <div class="stat-sub"><?= $offline_cams > 0 ? ($offline_cams . ' offline') : 'All online' ?></div>
                </div>
                <div class="card stat-card">
                    <h3>Hall Buzzers</h3>
                    <p class="stat-number" style="color: <?= ($total_buzzers > 0 && $online_buzzers === 0) ? '#f59e0b' : 'var(--psm-primary)' ?>;"><?= $online_buzzers ?>/<?= $total_buzzers ?></p>
                    <div class="stat-sub"><?= $total_buzzers > 0 ? ($online_buzzers . ' ESP32 online') : 'None configured' ?></div>
                </div>
                <div class="card stat-card" style="<?= $is_admin_user ? 'border: 1px dashed var(--psm-primary-ring); background: var(--psm-primary-soft);' : '' ?>">
                    <h3>Face Registered</h3>
                    <p class="stat-number" style="color: var(--psm-primary-soft-text);"><?= $face_reg_pct ?>%</p>
                    <div class="mini-bar-track"><div class="mini-bar-fill" style="width: <?= $face_reg_pct ?>%;"></div></div>
                    <div class="stat-sub">
                        <?= $registered_faces ?>/<?= $total_students_db ?> students
                        <?php if ($is_admin_user && $pending_reg > 0): ?>
                            &bull; <a href="send-reminders.php" onclick="return PSM.ask(event,{title:'Send reminder blast?',message:'Blast a reminder to all <?= $pending_reg ?> unregistered student(s)?',confirmText:'Send blast',tone:'danger',href:this.href})" style="color: var(--psm-primary); font-weight: 600; text-decoration: none;">Remind (<?= $pending_reg ?>) &rarr;</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- TIER 2: Live Operations Split View -->
            <div class="live-ops-grid">
                
                <!-- Left: Active Exam Monitor -->
                <div class="card" style="display: flex; flex-direction: column; gap: 1.5rem;">
                    <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--psm-danger); margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                        <span style="display: inline-block; width: 10px; height: 10px; background-color: var(--psm-danger); border-radius: 50%; animation: pulse-red 2s infinite;"></span> 
                        Live Exam Monitor
                    </h2>
                    
                    <div id="active-exam-container" style="display: flex; flex-direction: column; gap: 1rem;">
                        <div style="padding: 2rem; text-align: center; color: var(--text-muted); border: 1px dashed var(--border-light); border-radius: 0.75rem;">
                            Polling system for active sessions...
                        </div>
                    </div>
                </div>

                <!-- Right: Global Live Feed & Alerts -->
                <div class="card" style="display: flex; flex-direction: column;">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark); margin: 0;">System Event Feed</h2>
                    </div>
                    
                    <div class="feed-container" id="global-feed-container">
                        <div style="color: var(--text-muted); font-size: 0.85rem; padding: 1rem; text-align: center;">Waiting for incoming data...</div>
                    </div>
                </div>
            </div>

            <!-- TIER 2.5: Attendance Trend & Hardware Health Snapshot -->
            <div class="dash-insights-grid">
                <div class="card">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-light); padding-bottom: 0.75rem; margin-bottom: 0.75rem;">
                        <h2 style="font-size: 1.05rem; margin: 0;">Recent Attendance Trend</h2>
                        <a href="report.php" style="font-size: 0.8rem; color: var(--psm-primary); font-weight: 600; text-decoration: none;">Full Reports &rarr;</a>
                    </div>
                    <?php if (count($completed_sessions) > 0): ?>
                        <?php foreach ($completed_sessions as $cs):
                            $bar_c = $cs['rate'] >= 80 ? '#10b981' : ($cs['rate'] >= 50 ? '#f59e0b' : '#ef4444');
                        ?>
                        <div class="trend-row">
                            <div class="trend-row__top">
                                <span><strong><?= htmlspecialchars($cs['course_code']) ?></strong> <span style="color: var(--psm-text-muted); font-size: 0.76rem;">&bull; <?= date('d M', strtotime($cs['exam_date'])) ?></span></span>
                                <span style="font-weight: 700; color: <?= $bar_c ?>;"><?= intval($cs['present_students']) ?>/<?= intval($cs['total_students']) ?> (<?= $cs['rate'] ?>%)</span>
                            </div>
                            <div class="mini-bar-track" style="margin-top: 0;">
                                <?php if ($cs['rate'] > 0): ?>
                                <div class="mini-bar-fill" style="width: <?= $cs['rate'] ?>%; background: <?= $bar_c ?>;"></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div style="padding: 1.25rem; text-align: center; color: var(--psm-text-muted); font-size: 0.85rem;">No completed exam sessions yet.</div>
                    <?php endif; ?>
                </div>

                <div class="card">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-light); padding-bottom: 0.75rem; margin-bottom: 0.75rem;">
                        <h2 style="font-size: 1.05rem; margin: 0;">Hardware &amp; Hall Readiness</h2>
                        <a href="<?= $camera_page_url ?>" style="font-size: 0.8rem; color: var(--psm-primary); font-weight: 600; text-decoration: none;">Manage &rarr;</a>
                    </div>
                    <div class="hw-chip-grid">
                        <?php foreach ($camera_list as $cam_i):
                            $role_lbl = (strtolower(trim($cam_i['type'] ?? 'attendance')) === 'temp leave') ? 'Temp Leave' : 'Attendance';
                        ?>
                        <div class="hw-chip">
                            <div style="min-width: 0;">
                                <div style="font-weight: 700; color: var(--psm-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">CAM-<?= intval($cam_i['camera_id']) ?> &bull; <?= htmlspecialchars($cam_i['hall_name']) ?></div>
                                <div style="font-size: 0.72rem; color: var(--psm-text-muted);"><?= $role_lbl ?> &bull; <?= $cam_i['is_hw'] ? 'Hardware' : 'RTSP' ?></div>
                            </div>
                            <span class="hw-dot" style="background: <?= $cam_i['is_online'] ? '#10b981' : '#ef4444' ?>;" title="<?= $cam_i['is_online'] ? 'Online' : 'Offline' ?>"></span>
                        </div>
                        <?php endforeach; ?>
                        <?php foreach ($buzzer_list as $bz_i): ?>
                        <div class="hw-chip">
                            <div style="min-width: 0;">
                                <div style="font-weight: 700; color: var(--psm-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($bz_i['device_name']) ?></div>
                                <div style="font-size: 0.72rem; color: var(--psm-text-muted);">ESP32 Buzzer &bull; <?= htmlspecialchars($bz_i['hall_name']) ?></div>
                            </div>
                            <span class="hw-dot" style="background: <?= $bz_i['is_online'] ? '#10b981' : '#ef4444' ?>;" title="<?= $bz_i['is_online'] ? 'Online' : 'Offline' ?>"></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (count($camera_list) === 0 && count($buzzer_list) === 0): ?>
                            <div style="color: var(--psm-text-muted); font-size: 0.85rem;">No cameras or alert devices configured yet.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- TIER 3: Scheduling & Reports -->
            <div class="dashboard-details-split">
                
                <!-- Upcoming Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; margin: 0;">Upcoming Sessions (Next 7 Days)</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Date & Time</th>
                                    <th>Location</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($upcoming_result && mysqli_num_rows($upcoming_result) > 0): ?>
                                    <?php while($exam = mysqli_fetch_assoc($upcoming_result)): ?>
                                    <tr>
                                        <td class="font-medium">
                                            <strong style="color: var(--text-dark);"><?= htmlspecialchars($exam['course_code']) ?></strong><br>
                                            <span style="color: var(--text-muted);"><?= htmlspecialchars($exam['course_name']) ?></span>
                                        </td>
                                        <td><?= date("d M Y", strtotime($exam['exam_date'])) ?><br><span style="color: var(--text-muted);"><?= date("g:i A", strtotime($exam['start_time'])) ?></span></td>
                                        <td><?= htmlspecialchars($exam['location']) ?></td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" class="text-center text-muted">No upcoming exams scheduled.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Completed Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; margin: 0;">Recently Completed</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Attendance</th>
                                    <th style="text-align: right;">Report</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($completed_sessions) > 0): ?>
                                    <?php foreach ($completed_sessions as $ended): 
                                        $rate = $ended['rate'];
                                    ?>
                                    <tr>
                                        <td class="font-medium">
                                            <strong style="color: var(--text-dark);"><?= htmlspecialchars($ended['course_code']) ?></strong><br>
                                            <span style="color: var(--text-muted);"><?= htmlspecialchars($ended['course_name']) ?></span>
                                        </td>
                                        <td>
                                            <span class="status-pill <?= $rate >= 80 ? 'status-success' : 'status-warning' ?>"><?= $rate ?>% Present</span>
                                        </td>
                                        <td style="text-align: right;">
                                            <a href="generate-report.php?session_id=<?= $ended['session_id'] ?>&view=1"
                                               target="_blank"
                                               rel="noopener"
                                               class="psm-btn psm-btn--sm"
                                               style="display: inline-flex; align-items: center; gap: 0.35rem; color: var(--psm-primary); background: var(--psm-primary-soft); border: 1px solid var(--psm-primary-ring); text-decoration: none; font-weight: 600;"
                                               title="View Attendance Report">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 0.95rem; height: 0.95rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                                View Report
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" class="text-center text-muted">No completed exams found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <script>
        // Dashboard Live Polling Logic
        document.addEventListener('DOMContentLoaded', function() {
            const activeExamContainer = document.getElementById('active-exam-container');
            const globalFeedContainer = document.getElementById('global-feed-container');

            function fetchLiveOperations() {
                fetch('api/api-active-exams.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'success') {
                            renderActiveExamsAndFeed(data.data);
                        }
                    })
                    .catch(error => console.error('Error fetching live operations:', error));
            }

            function renderActiveExamsAndFeed(exams) {
                let monitorHtml = '';
                let feedItems = [];
                let totalAlerts = 0;
                let totalLiveStudents = 0;
                let totalLivePresent = 0;

                if (exams.length === 0) {
                    monitorHtml = '<div style="padding: 2rem; text-align: center; color: var(--text-muted); border: 1px dashed var(--border-light); border-radius: 0.75rem;">No exams are currently active.</div>';
                }

                exams.forEach(exam => {
                    const isStarting = exam.status.toLowerCase() === 'starting';
                    
                    // Aggregate Global KPIs
                    totalLiveStudents += exam.stats.total;
                    totalLivePresent += exam.stats.present;
                    
                    // 1. Progress Bar Logic
                    let progressHtml = '';
                    if (isStarting) {
                        progressHtml = `<div style="color: var(--psm-warning-text); font-weight: 600; font-size: 0.85rem; padding: 0.5rem; background: var(--psm-warning-soft); border-radius: 0.5rem; text-align: center; margin: 1.5rem 0;">Camera Initializing...</div>`;
                    } else {
                        const now = new Date();
                        
                        // Parse DB time strings into proper JS Dates for today
                        const [startH, startM, startS] = exam.start_time.split(':');
                        const [endH, endM, endS] = exam.end_time.split(':');
                        
                        let startTime = new Date();
                        startTime.setHours(startH, startM, startS, 0);
                        
                        let endTime = new Date();
                        endTime.setHours(endH, endM, endS, 0);

                        let totalDur = endTime - startTime;
                        let elapsed = now - startTime;
                        let pct = Math.min(Math.max((elapsed / totalDur) * 100, 0), 100);
                        let minsLeft = Math.max(Math.round((endTime - now) / 60000), 0);
                        
                        progressHtml = `
                            <div class="progress-wrapper">
                                <div class="progress-labels">
                                    <span>Time Remaining</span>
                                    <span>${minsLeft > 0 ? minsLeft + ' mins' : 'Ending Soon'}</span>
                                </div>
                                <div class="progress-track">
                                    <div class="progress-fill" style="width: ${pct}%; background-color: ${pct > 90 ? '#ef4444' : 'var(--primary-blue)'};"></div>
                                </div>
                            </div>
                        `;
                    }

                    // Build Active Exam Card
                    monitorHtml += `
                        <div style="border: 1px solid var(--border-light); border-radius: 0.75rem; padding: 1.5rem;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 0.5rem;">
                                <div>
                                    <h3 style="margin: 0 0 0.25rem 0; font-size: 1.15rem; color: var(--psm-text);">${exam.course_code} - ${exam.course_name}</h3>
                                    <p style="margin: 0; color: var(--psm-text-muted); font-size: 0.85rem;">Location: ${exam.location} | Time: ${exam.start_time_formatted} - ${exam.end_time_formatted}</p>
                                </div>
                                <span class="status-pill ${isStarting ? 'status-warning' : 'status-success'}">${isStarting ? 'Starting' : 'Active'}</span>
                            </div>
                            
                            ${progressHtml}

                            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem; text-align: center; margin-top: 1rem; padding-top: 1.25rem; border-top: 1px solid var(--border-light);">
                                <div>
                                    <div style="color: var(--psm-text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Present</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-success);">${exam.stats.present}</div>
                                </div>
                                <div>
                                    <div style="color: var(--psm-text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Unverified</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-warning);">${exam.stats.attention}</div>
                                </div>
                                <div>
                                    <div style="color: var(--psm-text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Absent</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-danger);">${exam.stats.absent}</div>
                                </div>
                            </div>
                            
                            <div style="margin-top: 1rem; text-align: right;">
                                <a href="view-exam-session.php?id=${exam.session_id}" class="psm-btn psm-btn--sm psm-btn--primary" style="text-decoration: none;">Manage Session &rarr;</a>
                            </div>
                        </div>
                    `;

                    // 2. Collect Alerts
                    if (exam.security_alerts && exam.security_alerts.length > 0) {
                        totalAlerts += exam.security_alerts.length;
                        exam.security_alerts.forEach(alert => {
                            const thumbHtml = alert.image_url
                                ? `<div class="feed-thumb" style="border-color: var(--psm-danger-border);" onclick="openDashLightbox('${dashEscAttr(alert.image_url)}', '${dashEscAttr(alert.type)} Alert', '${dashEscAttr(exam.course_code + ' • ' + exam.location + ' • ' + alert.file)}')" title="Click to enlarge"><img src="${dashEscAttr(alert.image_url)}" alt="Alert Capture"></div>`
                                : `<div class="feed-thumb feed-thumb--placeholder"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 20h14a2 2 0 001.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 17A2 2 0 005 20z"></path></svg></div>`;
                            feedItems.push({
                                type: 'alert',
                                isAlert: true,
                                ts: parseInt(alert.time || 0),
                                html: `
                                    <div class="feed-item alert">
                                        ${thumbHtml}
                                        <div style="flex-grow: 1; min-width: 0;">
                                            <strong style="display: block; margin-bottom: 0.15rem;">${dashEscHtml(alert.type)}</strong>
                                            <div style="font-size: 0.8rem; opacity: 0.9;">Location: ${dashEscHtml(exam.location)} (${dashEscHtml(exam.course_code)})</div>
                                        </div>
                                        <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 0.3rem; flex-shrink: 0;">
                                            <span class="feed-time">${dashEscHtml(alert.time_formatted || 'Needs Review')}</span>
                                            <button onclick="dismissDashboardAlert('${exam.session_id}', '${dashEscAttr(alert.file)}')" style="background: transparent; border: none; color: var(--psm-danger-text); font-size: 0.75rem; font-weight: 600; cursor: pointer; text-decoration: underline;">Dismiss</button>
                                        </div>
                                    </div>
                                `
                            });
                        });
                    }

                    // 3. Collect Recognition & Short Leave Events
                    if (exam.events && exam.events.length > 0) {
                        exam.events.forEach(ev => {
                            const evType = (ev.event_type || 'success').toLowerCase();
                            const itemClass = evType === 'leave_depart' ? 'warning' : 'success';
                            const titleColor = evType === 'leave_depart' ? 'var(--psm-warning-text)' : (evType === 'leave_return' ? 'var(--psm-success-text)' : 'var(--psm-primary)');
                            const titleLabel = evType === 'leave_depart' ? 'Short Leave Departure' : (evType === 'leave_return' ? 'Short Leave Return' : 'Recognition Event');
                            const thumbHtml = ev.image_url
                                ? `<div class="feed-thumb" onclick="openDashLightbox('${dashEscAttr(ev.image_url)}', '${dashEscAttr(ev.student_name || ev.matric_id)}', '${dashEscAttr(titleLabel + ' • ' + ev.matric_id + ' • ' + exam.location)}')" title="Click to enlarge"><img src="${dashEscAttr(ev.image_url)}" alt="Captured Face" onerror="this.parentElement.classList.add('feed-thumb--placeholder'); this.parentElement.removeAttribute('onclick'); this.parentElement.innerHTML='<svg fill=&quot;none&quot; stroke=&quot;currentColor&quot; viewBox=&quot;0 0 24 24&quot; width=&quot;20&quot; height=&quot;20&quot;><path stroke-linecap=&quot;round&quot; stroke-linejoin=&quot;round&quot; stroke-width=&quot;2&quot; d=&quot;M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z&quot;></path></svg>';"></div>`
                                : `<div class="feed-thumb feed-thumb--placeholder"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg></div>`;
                            feedItems.push({
                                type: 'event',
                                isAlert: false,
                                ts: parseInt(ev.timestamp_epoch || 0),
                                html: `
                                    <div class="feed-item ${itemClass}">
                                        ${thumbHtml}
                                        <div style="flex-grow: 1; min-width: 0;">
                                            <strong style="display: block; margin-bottom: 0.15rem; color: ${titleColor};">${titleLabel}</strong>
                                            <div style="font-size: 0.8rem;">${dashEscHtml((ev.matric_id || '').toUpperCase())} - ${dashEscHtml(ev.event_desc)} in ${dashEscHtml(exam.location)}</div>
                                        </div>
                                        <span class="feed-time" style="flex-shrink: 0;">${dashEscHtml(ev.time_formatted)}</span>
                                    </div>
                                `
                            });
                        });
                    }
                });

                // Update DOM elements
                activeExamContainer.innerHTML = monitorHtml;
                
                // Update KPI Row Dynamic Stats
                document.getElementById('stat-active').innerText = exams.length;
                document.getElementById('stat-alerts').innerText = totalAlerts;
                
                const rateEl = document.getElementById('stat-rate');
                const rateLbl = document.getElementById('stat-rate-label');
                const rateSub = document.getElementById('stat-rate-sub');
                if (exams.length > 0 && totalLiveStudents > 0) {
                    let liveRate = Math.round((totalLivePresent / totalLiveStudents) * 100);
                    rateEl.innerText = liveRate + '%';
                    if (rateLbl) rateLbl.innerText = 'Live Attendance';
                    if (rateSub) rateSub.innerText = `${totalLivePresent}/${totalLiveStudents} live now`;
                } else {
                    const overall = rateEl.getAttribute('data-overall') || '0';
                    rateEl.innerText = overall + '%';
                    if (rateLbl) rateLbl.innerText = 'Attendance Rate';
                }

                // Render Global Feed (Alerts at the top, followed by newest events)
                let feedHtml = '';
                if (feedItems.length === 0) {
                    feedHtml = '<div style="color: var(--text-muted); font-size: 0.85rem; padding: 1rem; text-align: center; border: 1px dashed var(--border-light); border-radius: 0.5rem;">No recent events or alerts.</div>';
                } else {
                    feedItems.sort((a, b) => {
                        if (a.isAlert !== b.isAlert) return a.isAlert ? -1 : 1;
                        return (b.ts || 0) - (a.ts || 0);
                    });
                    feedItems.forEach(item => feedHtml += item.html);
                }
                globalFeedContainer.innerHTML = feedHtml;
            }

            // Helper functions for System Event Feed thumbnails & lightbox
            function dashEscHtml(str) {
                const d = document.createElement('div');
                d.textContent = str || '';
                return d.innerHTML;
            }
            function dashEscAttr(str) {
                return String(str || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            }
            window.openDashLightbox = function(src, title, caption) {
                const box = document.getElementById('dashImageLightbox');
                if (!box || !src) return;
                if (box.parentElement !== document.body) document.body.appendChild(box);
                document.getElementById('dashLightboxImg').src = src;
                document.getElementById('dashLightboxTitle').textContent = title || 'Capture Preview';
                document.getElementById('dashLightboxCaption').textContent = caption || '';
                box.style.display = 'flex';
                document.body.style.overflow = 'hidden';
            };
            window.closeDashLightbox = function(e) {
                const box = document.getElementById('dashImageLightbox');
                if (!box) return;
                if (e && e.target && e.target.id !== 'dashImageLightbox' && !e.target.classList.contains('dash-lightbox__close')) return;
                box.style.display = 'none';
                document.body.style.overflow = '';
            };
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    const box = document.getElementById('dashImageLightbox');
                    if (box && box.style.display === 'flex') closeDashLightbox();
                }
            });

            // Expose dismissal function globally
            window.dismissDashboardAlert = function(sessionId, filename) {
                fetch(`api/api-security-alerts.php?id=${sessionId}&action=delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ file: filename })
                })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') {
                        fetchLiveOperations(); // Force instant refresh of feed
                    }
                })
                .catch(err => console.error("Dismissal Error:", err));
            };

            // Start Polling
            fetchLiveOperations();
            setInterval(fetchLiveOperations, 5000);
        });
    </script>
    <div id="dashImageLightbox" class="dash-lightbox" style="display: none;" onclick="closeDashLightbox(event)">
        <div class="dash-lightbox__card" onclick="event.stopPropagation()">
            <button type="button" class="dash-lightbox__close" onclick="closeDashLightbox()" aria-label="Close preview">&times;</button>
            <div class="dash-lightbox__img-wrap">
                <img id="dashLightboxImg" src="" alt="Captured Face">
            </div>
            <div class="dash-lightbox__meta">
                <div id="dashLightboxTitle" style="font-weight: 700; color: var(--psm-text); font-size: 1rem;">-</div>
                <div id="dashLightboxCaption" style="font-size: 0.85rem; color: var(--psm-text-muted); margin-top: 0.2rem;">-</div>
            </div>
        </div>
    </div>
<script src="js/psm/ui.js"></script>
</body>
</html>