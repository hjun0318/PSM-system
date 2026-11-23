<?php
    require_once "db.php";
    include "auth.php";
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: exam-session-management.php");
        exit();
    }
    $session_id = intval($_GET['id']);

    // Fetch active semester context
    $sem_query = "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_result = mysqli_query($conn, $sem_query);
    $active_sem = mysqli_fetch_assoc($sem_result);
    $active_sem_id = $active_sem ? $active_sem['semester_id'] : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    // 1. Fetch Exam Details, Automation Settings & Hall Layout (Including Sections)
    $exam_query = "
        SELECT es.*, c.course_name, eh.location, eh.layout_rows, eh.layout_cols,
        (SELECT GROUP_CONCAT(DISTINCT cs.section_code ORDER BY cs.section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = es.course_code AND cs.semester_id = ?) as sections
        FROM exam_session es
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        WHERE es.session_id = ?
    ";
    $stmt = mysqli_prepare($conn, $exam_query);
    mysqli_stmt_bind_param($stmt, "ii", $active_sem_id, $session_id);
    mysqli_stmt_execute($stmt);
    $exam_result = mysqli_stmt_get_result($stmt);
    $exam = mysqli_fetch_assoc($exam_result);
    
    if (!$exam) {
        die("Exam session not found.");
    }

    // --- FETCH ASSIGNED INVIGILATORS ---
    $inv_query = "SELECT u.name, si.role FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id JOIN users u ON i.user_id = u.user_id WHERE si.session_id = ?";
    $inv_stmt = mysqli_prepare($conn, $inv_query);
    mysqli_stmt_bind_param($inv_stmt, "i", $session_id);
    mysqli_stmt_execute($inv_stmt);
    $inv_res = mysqli_stmt_get_result($inv_stmt);
    $invigilators = [];
    while($row = mysqli_fetch_assoc($inv_res)){
        $invigilators[] = $row['name'] . ' (' . $row['role'] . ')';
    }
    $invigilator_str = count($invigilators) > 0 ? implode(' • ', $invigilators) : 'No Invigilators Assigned';
    mysqli_stmt_close($inv_stmt);

    // --- AUTO-HEAL MISSING RECORDS ---
    $heal_query = "
        INSERT INTO attendance_record (session_id, matric_id, status)
        SELECT ?, rc.matric_id, 'Absent'
        FROM registered_course rc
        WHERE rc.course_code = ? 
        AND rc.matric_id NOT IN (SELECT matric_id FROM attendance_record WHERE session_id = ?)
    ";
    $heal_stmt = mysqli_prepare($conn, $heal_query);
    mysqli_stmt_bind_param($heal_stmt, "isi", $session_id, $exam['course_code'], $session_id);
    mysqli_stmt_execute($heal_stmt);
    mysqli_stmt_close($heal_stmt);

    // 2. Fetch All Cameras & Detect Offline Status
    $all_cameras = [];
    $total_cameras = 0;
    $online_cameras = 0;
    
    if (!empty($exam['exam_hall_id'])) {
        $cam_query = "SELECT camera_id, rtsp, operational_status FROM camera WHERE exam_hall_id = ?";
        $cam_stmt = mysqli_prepare($conn, $cam_query);
        mysqli_stmt_bind_param($cam_stmt, "i", $exam['exam_hall_id']);
        mysqli_stmt_execute($cam_stmt);
        $cam_result = mysqli_stmt_get_result($cam_stmt);
        while ($c = mysqli_fetch_assoc($cam_result)) {
            $all_cameras[] = $c;
            $total_cameras++;
            if (strtolower($c['operational_status']) === 'active') {
                $online_cameras++;
            }
        }
        mysqli_stmt_close($cam_stmt);
    }

    // 3. Fetch Students Registered + Grid Positions + Sections (Safe column check)
    $column_check = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    $has_section_col = mysqli_num_rows($column_check) > 0;

    if ($has_section_col) {
        $student_query = "
            SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number,
                   COALESCE(cs.section_code, (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = ? AND (? = 0 OR cs2.semester_id = ?))) as section_code
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            LEFT JOIN registered_course rc ON ar.matric_id = rc.matric_id AND rc.course_code = ?
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            WHERE ar.session_id = ?
            ORDER BY cs.section_code ASC, u.name ASC
        ";
        $student_stmt = mysqli_prepare($conn, $student_query);
        mysqli_stmt_bind_param($student_stmt, "siisi", $exam['course_code'], $active_sem_id, $active_sem_id, $exam['course_code'], $session_id);
    } else {
         $student_query = "
            SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number,
                   (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = ? AND (? = 0 OR cs2.semester_id = ?)) as section_code
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            WHERE ar.session_id = ?
            ORDER BY u.name ASC
        ";
        $student_stmt = mysqli_prepare($conn, $student_query);
        mysqli_stmt_bind_param($student_stmt, "siii", $exam['course_code'], $active_sem_id, $active_sem_id, $session_id);
    }
    mysqli_stmt_execute($student_stmt);
    $student_result = mysqli_stmt_get_result($student_stmt);
    
    $total_students = mysqli_num_rows($student_result);

    // 3.5 Fetch Overlapping Seats (Other Sessions)
    $other_seats_map = [];
    $overlap_query = "
        SELECT seat.grid_row, seat.grid_col, c.course_code 
        FROM exam_seat seat
        JOIN exam_session es ON seat.session_id = es.session_id
        JOIN course c ON es.course_code = c.course_code
        WHERE es.exam_hall_id = ? AND es.exam_date = ? 
        AND (es.start_time < ? AND es.end_time > ?) AND es.session_id != ?
    ";
    $overlap_stmt = mysqli_prepare($conn, $overlap_query);
    mysqli_stmt_bind_param($overlap_stmt, "isssi", $exam['exam_hall_id'], $exam['exam_date'], $exam['end_time'], $exam['start_time'], $session_id);
    mysqli_stmt_execute($overlap_stmt);
    $overlap_result = mysqli_stmt_get_result($overlap_stmt);
    while ($row = mysqli_fetch_assoc($overlap_result)) {
        $other_seats_map[$row['grid_row'] . '_' . $row['grid_col']] = $row['course_code'];
    }
    mysqli_stmt_close($overlap_stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Exam Session</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
    <style>
        /* Nav Pills for Session View Tabs */
        .nav-pills {
            display: flex;
            gap: 0.75rem;
            margin-top: 1.5rem;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
        }
        .pill-btn {
            background: var(--psm-surface);
            border: 1px solid var(--psm-border-strong);
            color: var(--psm-text-muted);
            padding: 0.55rem 1.35rem;
            border-radius: 9999px;
            font-weight: 600;
            font-size: 0.92rem;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            user-select: none;
        }
        .pill-btn:hover {
            color: var(--psm-text);
            border-color: var(--psm-primary);
            background: var(--psm-surface-hover);
        }
        .pill-btn.active {
            border: 2px solid var(--psm-primary);
            color: var(--psm-primary);
            background: var(--psm-primary-soft);
        }

        /* Compact Attention Alert Rows */
        .psm-attention-list {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            max-height: 480px;
            overflow-y: auto;
            padding-right: 0.25rem;
        }
        .psm-attention-row-compact {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.6rem 0.85rem;
            background: var(--psm-danger-soft);
            border: 1px solid var(--psm-danger-border);
            border-radius: 0.625rem;
            gap: 0.75rem;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .psm-attention-row-compact:hover {
            border-color: var(--psm-danger);
            background: rgba(239, 68, 68, 0.14);
        }
        .psm-attention-main {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            min-width: 0;
            flex: 1;
        }
        .psm-attention-main .psm-thumb {
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            border-radius: 0.5rem;
            position: relative;
        }
        .psm-attention-info {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 0.15rem;
        }
        .psm-attention-headline {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .psm-attention-filename {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--psm-text);
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .psm-attention-sub {
            font-size: 0.75rem;
            color: var(--psm-text-muted);
        }
        .psm-attention-meta {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            flex-shrink: 0;
        }
        .psm-attention-time {
            font-size: 0.8rem;
            color: var(--psm-text-muted);
            font-weight: 600;
        }

        /* Image Hover Zoom & Lightbox */
        .psm-thumb {
            position: relative;
            overflow: hidden;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .psm-thumb.psm-zoomable {
            cursor: zoom-in;
        }
        .psm-thumb.psm-zoomable:hover {
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.25);
            z-index: 10;
        }
        .psm-zoom-indicator {
            position: absolute;
            bottom: 2px;
            right: 2px;
            background: rgba(0, 0, 0, 0.65);
            color: #ffffff;
            border-radius: 3px;
            padding: 1px 3px;
            font-size: 9px;
            line-height: 1;
            pointer-events: none;
            opacity: 0;
            transition: opacity 0.2s ease;
        }
        .psm-thumb:hover .psm-zoom-indicator {
            opacity: 1;
        }

        /* Floating Hover Zoom Popover */
        .psm-hover-zoom {
            position: fixed !important;
            z-index: 9999990 !important;
            pointer-events: none !important;
            background: var(--psm-surface, #ffffff);
            border: 2px solid var(--psm-primary, #6656d9);
            border-radius: 0.75rem;
            box-shadow: 0 16px 36px rgba(0, 0, 0, 0.35);
            padding: 0.4rem;
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            width: 210px;
            max-width: 240px;
            animation: psmPopIn 0.15s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .psm-hover-zoom img {
            width: 100%;
            height: 190px;
            object-fit: cover;
            border-radius: 0.5rem;
            display: block;
            background: #0f172a;
        }
        .psm-hover-zoom__caption {
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--psm-text);
            text-align: center;
            padding: 2px 4px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Lightbox Modal (Pinned strictly to Viewport root) */
        .psm-lightbox {
            position: fixed !important;
            inset: 0 !important;
            top: 0 !important;
            left: 0 !important;
            right: 0 !important;
            bottom: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            background: rgba(0, 0, 0, 0.82) !important;
            backdrop-filter: blur(8px) !important;
            -webkit-backdrop-filter: blur(8px) !important;
            z-index: 9999999 !important;
            display: none;
            align-items: center !important;
            justify-content: center !important;
            padding: 1.5rem !important;
            margin: 0 !important;
            box-sizing: border-box !important;
            animation: psmFadeIn 0.2s ease;
        }
        @keyframes psmFadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        .psm-lightbox__card {
            position: relative;
            background: var(--psm-surface);
            border: 1px solid var(--psm-border-strong);
            border-radius: 1rem;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
            max-width: 90vw;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: psmPopIn 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes psmPopIn {
            from { transform: scale(0.92); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
        .psm-lightbox__close {
            position: absolute;
            top: 0.75rem;
            right: 0.75rem;
            background: rgba(0, 0, 0, 0.65);
            color: #ffffff;
            border: none;
            border-radius: 50%;
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            cursor: pointer;
            z-index: 10;
            transition: background 0.2s;
        }
        .psm-lightbox__close:hover {
            background: var(--psm-danger);
        }
        .psm-lightbox__img-wrap {
            padding: 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #0b0f19;
            min-height: 240px;
            max-height: calc(85vh - 80px);
        }
        .psm-lightbox__img-wrap img {
            max-width: 100%;
            max-height: calc(85vh - 100px);
            object-fit: contain;
            border-radius: 0.5rem;
        }
        .psm-lightbox__meta {
            padding: 0.85rem 1.25rem;
            background: var(--psm-surface);
            border-top: 1px solid var(--psm-border);
        }
        .psm-lightbox__title {
            font-weight: 700;
            font-size: 1rem;
            color: var(--psm-text);
        }
        .psm-lightbox__caption {
            font-size: 0.85rem;
            color: var(--psm-text-muted);
            margin-top: 0.2rem;
        }

        /* Short Leave Pulse Dot */
        .psm-pulse-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: var(--psm-warning, #f59e0b);
            box-shadow: 0 0 0 0 rgba(245, 158, 11, 0.7);
            animation: psmPulse 1.6s infinite;
            margin-right: 6px;
            vertical-align: middle;
        }
        @keyframes psmPulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(245, 158, 11, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(245, 158, 11, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(245, 158, 11, 0); }
        }

        /* Generic Modal Overlay for Short Leave Dialog */
        .psm-modal-overlay {
            position: fixed !important;
            inset: 0 !important;
            top: 0 !important;
            left: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            background: rgba(0, 0, 0, 0.65) !important;
            backdrop-filter: blur(4px) !important;
            -webkit-backdrop-filter: blur(4px) !important;
            z-index: 9999990 !important;
            display: none;
            align-items: center !important;
            justify-content: center !important;
            padding: 1rem !important;
            margin: 0 !important;
            box-sizing: border-box !important;
            animation: psmFadeIn 0.2s ease;
        }
        .psm-modal-box {
            background: var(--psm-surface, #ffffff);
            border: 1px solid var(--psm-border-strong);
            border-radius: 1rem;
            width: 100%;
            max-width: 520px;
            box-shadow: 0 20px 48px rgba(0, 0, 0, 0.35);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: psmPopIn 0.2s cubic-bezier(0.16, 1, 0.3, 1);
        }
        .psm-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 1.15rem 1.35rem;
            border-bottom: 1px solid var(--psm-border);
        }
        .psm-modal-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: var(--psm-text);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        .psm-modal-body {
            padding: 1.35rem;
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .psm-modal-footer {
            padding: 1rem 1.35rem;
            background: var(--psm-surface-2, #f8fafc);
            border-top: 1px solid var(--psm-border);
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.75rem;
        }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Session Management";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            <?php 
                $today = date('Y-m-d');
                $now_time = date('H:i:s');
                $is_date_passed = ($exam['exam_date'] < $today) || ($exam['exam_date'] === $today && !empty($exam['end_time']) && $exam['end_time'] < $now_time);
                $s_val = strtolower($exam['status'] ?? 'scheduled');
            ?>

            <?php if (isset($_GET['error']) && $_GET['error'] === 'no_cameras'): ?>
                <div class="psm-alert psm-alert--danger" style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; padding: 0.9rem 1.2rem; background: var(--psm-danger-soft); border: 1px solid var(--psm-danger-border); border-radius: 8px; color: var(--psm-danger-text);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <div>
                        <strong style="font-weight: 600;">Cannot Start Exam Session:</strong> No active live cameras were detected in this hall. An exam session cannot start without at least one working live camera.
                    </div>
                </div>
            <?php elseif (isset($_GET['error']) && $_GET['error'] === 'date_passed'): ?>
                <div class="psm-alert psm-alert--danger" style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; padding: 0.9rem 1.2rem; background: var(--psm-danger-soft); border: 1px solid var(--psm-danger-border); border-radius: 8px; color: var(--psm-danger-text);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <div>
                        <strong style="font-weight: 600;">Cannot Start Exam Session:</strong> The scheduled date or time for this exam has already passed. Past exam sessions cannot be started.
                    </div>
                </div>
            <?php elseif (isset($_GET['error']) && $_GET['error'] === 'session_ended'): ?>
                <div class="psm-alert psm-alert--danger" style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; padding: 0.9rem 1.2rem; background: var(--psm-danger-soft); border: 1px solid var(--psm-danger-border); border-radius: 8px; color: var(--psm-danger-text);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <div>
                        <strong style="font-weight: 600;">Cannot Start Exam Session:</strong> This exam session has already ended and concluded.
                    </div>
                </div>
            <?php elseif ($is_date_passed && $s_val !== 'ended' && $s_val !== 'active' && $s_val !== 'paused'): ?>
                <div class="psm-alert psm-alert--warning" style="margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; padding: 0.9rem 1.2rem; background: var(--psm-warning-soft); border: 1px solid var(--psm-warning-border); border-radius: 8px; color: var(--psm-warning-text);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <div>
                        <strong style="font-weight: 600;">Scheduled Date Passed:</strong> The scheduled date for this exam (<?= date('j F Y', strtotime($exam['exam_date'])) ?>) has passed. Starting this session is disabled.
                    </div>
                </div>
            <?php endif; ?>

            <!-- 1. Header & Meta Information -->
            <div class="psm-page-header">
                <div class="psm-u-row">
                <a href="exam-session-management.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Exam Session Management" aria-label="Back to Exam Session Management">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <div>
                    <h1 class="psm-page-header__title">
                        <?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?>
                        <span class="psm-badge psm-badge--brand psm-u-uppercase">
                            (<?= htmlspecialchars($academic_context_str) ?> | Sec <?= htmlspecialchars($exam['sections'] ?: 'None') ?>)
                        </span>
                        <?php 
                            $badge_class = 'psm-badge--brand';
                            $badge_text = strtoupper($s_val);
                            if ($s_val === 'active') { $badge_class = 'psm-badge--success'; }
                            elseif ($s_val === 'paused') { $badge_class = 'psm-badge--warning'; }
                            elseif ($s_val === 'ended') { $badge_class = 'psm-badge--muted'; $badge_text = 'COMPLETED'; }
                            elseif ($s_val === 'starting') { $badge_class = 'psm-badge--info'; $badge_text = 'INITIALIZING'; }
                            elseif ($is_date_passed) { $badge_class = 'psm-badge--muted'; $badge_text = 'ENDED (DATE PASSED)'; }
                        ?>
                        <span class="psm-badge <?= $badge_class ?>" style="font-weight: 700; font-size: 0.8rem; letter-spacing: 0.05em;"><?= $badge_text ?></span>
                    </h1>
                    <div class="psm-u-row psm-u-subtle">
                        <span class="psm-u-row">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                            <?= date('j F Y', strtotime($exam['exam_date'])) ?>
                        </span>
                        <span class="psm-u-row">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($exam['start_time']))) ?> - <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($exam['end_time']))) ?>
                        </span>
                        <span class="psm-u-row">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                            <?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?>
                        </span>
                        <span class="psm-u-row" title="Assigned Invigilators">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                            <?= htmlspecialchars($invigilator_str) ?>
                        </span>
                    </div>
                </div>
                </div>
            </div>

            <!-- 2. Automation Settings -->
            <section class="psm-section">
                <h3 class="psm-panel__title" style="margin-bottom: 0.75rem;">Automation Settings</h3>
                <div class="psm-u-row" style="align-items: stretch;">
                    <!-- Auto-Start Toggle -->
                    <div class="psm-panel psm-panel--pad psm-u-row" style="margin: 0;">
                        <label class="psm-switch">
                            <input type="checkbox" id="toggleAutoStart" class="auto-setting-trigger" <?= !empty($exam['is_auto_start']) ? 'checked' : '' ?>>
                            <span class="psm-switch__track"></span>
                        </label>
                        <span class="psm-switch__label">Auto-Start</span>
                        <input type="time" id="timeAutoStart" class="psm-input auto-setting-trigger" value="<?= $exam['auto_start_time'] ?? date('H:i', strtotime($exam['start_time'] . ' - 15 minutes')) ?>">
                    </div>

                    <!-- Auto-End Toggle -->
                    <div class="psm-panel psm-panel--pad psm-u-row" style="margin: 0;">
                        <label class="psm-switch">
                            <!-- Assuming you might add is_auto_end in the DB, using a safe fallback here -->
                            <input type="checkbox" id="toggleAutoEnd" class="auto-setting-trigger" <?= !empty($exam['is_auto_end']) ? 'checked' : '' ?>>
                            <span class="psm-switch__track"></span>
                        </label>
                        <span class="psm-switch__label">Auto-End</span>
                        <input type="time" id="timeAutoEnd" class="psm-input auto-setting-trigger" value="<?= $exam['auto_end_time'] ?? date('H:i', strtotime($exam['end_time'])) ?>">
                    </div>
                </div>
            </section>

            <!-- 3. Live Exam Monitor & Controls -->
            <section class="psm-section">
                <h3 class="psm-panel__title">Live Exam Monitor</h3>
                <div class="psm-panel">
                    <!-- Camera Container -->
                    <div class="psm-panel__body psm-camera-grid" id="cameraFeedContainer">
                        <?php if (strtolower($exam['status']) === 'paused'): ?>
                            <div class="psm-camera psm-camera--wide" style="background: rgba(245, 158, 11, 0.08); border: 2px dashed #f59e0b; padding: 2.5rem 1rem;">
                                <div class="psm-u-center" style="color: #d97706;">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    <p style="font-weight: 700; font-size: 1.15rem; margin-top: 0.75rem; letter-spacing: 0.05em;">EXAM SESSION IS PAUSED</p>
                                    <p class="psm-u-subtle" style="color: #92400e; max-width: 480px; margin: 0 auto;">Biometric facial recognition and live attendance recording are temporarily suspended. Click &quot;Resume Session&quot; below to reactivate monitoring.</p>
                                </div>
                            </div>
                        <?php elseif (strtolower($exam['status']) === 'active' && count($all_cameras) > 0): ?>
                            <?php foreach ($all_cameras as $cam): ?>
                                <?php if (strtolower($cam['operational_status']) === 'active'): ?>
                                    <div class="psm-camera">
                                        <span class="psm-camera__badge psm-badge psm-badge--solid">CAM-<?= htmlspecialchars($cam['camera_id']) ?></span>
                                        <img class="psm-camera__feed" src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>" data-stream-src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>" alt="Camera Stream" onerror="this.onerror=null; this.src='img/placeholder.jpg';">
                                    </div>
                                <?php else: ?>
                                    <div class="psm-camera psm-camera--offline">
                                        <span class="psm-camera__badge psm-badge psm-badge--solid">CAM-<?= htmlspecialchars($cam['camera_id']) ?></span>
                                        <div class="psm-u-center">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 5.636a9 9 0 010 12.728m-2.828-9.9a5 5 0 010 7.072m-2.828-4.244a1 1 0 010-1.414m-2.828-4.244a5 5 0 000 7.072m-2.828-9.9a9 9 0 000 12.728"></path></svg>
                                            <div class="psm-u-uppercase">NO SIGNAL</div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="psm-camera psm-camera--offline psm-camera--wide">
                                <div class="psm-u-center">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                    <p>Camera feed offline.</p>
                                    <p class="psm-u-subtle">Session is not active or no cameras are linked.</p>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Action Buttons -->
                    <div class="psm-panel__footer psm-panel__footer--between">
                        
                        <div style="display: flex; gap: 0.75rem; align-items: center;">
                            <!-- Start / Pause / Resume Button -->
                            <?php if (strtolower($exam['status']) === 'active'): ?>
                                <!-- Pause Button -->
                                <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'Pause exam session?',message:'Are you sure you want to pause this exam session? Biometric verification will be suspended until resumed.',confirmText:'Pause session',tone:'warning',submit:this})">
                                    <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                    <input type="hidden" name="action" value="pause">
                                    <button type="submit" class="psm-btn psm-btn--warning psm-btn--lg">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        Pause Session
                                    </button>
                                </form>
                            <?php elseif (strtolower($exam['status']) === 'paused'): ?>
                                <!-- Resume Button -->
                                <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'Resume exam session?',message:'Resume this exam session? Biometric monitoring and attendance verification will be re-activated.',confirmText:'Resume session',tone:'success',submit:this})">
                                    <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                    <input type="hidden" name="action" value="resume">
                                    <button type="submit" class="psm-btn psm-btn--primary psm-btn--lg">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        Resume Session
                                    </button>
                                </form>
                            <?php elseif ($is_date_passed && strtolower($exam['status']) !== 'active'): ?>
                                <!-- Start Button Disabled: Date Passed -->
                                <button type="button" class="psm-btn psm-btn--primary psm-btn--lg" disabled style="opacity: 0.55; cursor: not-allowed;" title="The scheduled date for this exam session has passed.">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    Date Passed
                                </button>
                            <?php elseif (strtolower($exam['status']) !== 'ended'): ?>
                                <!-- Start Button -->
                                <form action="update-session.php" method="POST" onsubmit="return confirmStart(this, <?= $total_cameras ?>, <?= $online_cameras ?>, <?= $is_date_passed ? 'true' : 'false' ?>);">
                                    <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                    <input type="hidden" name="action" value="start">
                                    <button type="submit" class="psm-btn psm-btn--primary psm-btn--lg">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        Start Session
                                    </button>
                                </form>
                            <?php else: ?>
                                <button class="psm-btn psm-btn--primary psm-btn--lg" disabled>
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    Start Session
                                </button>
                            <?php endif; ?>
                        </div>

                        <!-- End Button -->
                        <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'End this exam session?',message:'Are you sure you want to end this exam session? The camera feed will be terminated immediately.',confirmText:'End session',tone:'danger',submit:this})">
                            <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                            <input type="hidden" name="action" value="end">
                            <?php if (strtolower($exam['status']) === 'active' || strtolower($exam['status']) === 'paused'): ?>
                                <button type="submit" class="psm-btn psm-btn--lg psm-btn--ghost-danger">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                    End Session
                                </button>
                            <?php else: ?>
                                <button type="button" class="psm-btn psm-btn--lg psm-btn--ghost-danger" disabled>
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                    End Session
                                </button>
                            <?php endif; ?>
                        </form>

                    </div>

                    <!-- Camera Validation Logic -->
                    <script>
                        function confirmStart(form, totalCameras, onlineCameras, isDatePassed) {
                            if (isDatePassed) {
                                PSM.alert("Cannot start exam session: The scheduled date or time for this exam has already passed.");
                                return false; // Blocks the form submission
                            }
                            if (onlineCameras === 0) {
                                PSM.alert("Error: No active live cameras detected in this exam hall.\n\nYou cannot start an exam session without at least one working live camera.");
                                return false; // Blocks the form submission
                            }
                            if (totalCameras > onlineCameras) {
                                PSM.confirm({
                                    title: 'Some cameras are offline',
                                    message: "Warning: " + (totalCameras - onlineCameras) + " camera(s) in this hall are currently OFFLINE.\n\nDo you want to proceed and start the session with the remaining active camera(s)?",
                                    confirmText: 'Start anyway',
                                    tone: 'warning'
                                }).then(function (ok) {
                                    if (ok) { HTMLFormElement.prototype.submit.call(form); }
                                });
                                return false; // Blocks the form submission until the dialog resolves
                            }
                            return true; // Starts normally
                        }
                    </script>
                </div>
            </section>
            
            <?php
                $students_data = [];
                $grid_map = []; // Map for O(1) grid coordinate lookups
                $verified_count = 0;
                
                while($s = mysqli_fetch_assoc($student_result)){
                    $students_data[] = $s;
                    if(in_array(strtolower($s['status']), ['attend', 'present'])) {
                        $verified_count++;
                    }
                    if ($s['grid_row'] && $s['grid_col']) {
                        $grid_map[$s['grid_row'] . '_' . $s['grid_col']] = $s;
                    }
                }
                $not_detected_count = $total_students - $verified_count;
            ?>

            <!-- 4. Real-time Stats Grid -->
            <div class="psm-u-grid-auto psm-section" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));">
                <div class="psm-stat">
                    <span class="psm-stat__value"><?= $total_students ?></span>
                    <span class="psm-stat__label">Total Students</span>
                </div>
                <div class="psm-stat psm-stat--success">
                    <span class="psm-stat__value" id="statVerified"><?= $verified_count ?></span>
                    <span class="psm-stat__label">Verified</span>
                </div>
                <div class="psm-stat">
                    <span class="psm-stat__value" id="statNotDetected"><?= $not_detected_count ?></span>
                    <span class="psm-stat__label">Not Detected</span>
                </div>
                <div class="psm-stat psm-stat--danger" id="statAttentionCard" style="display: none;">
                    <span class="psm-stat__value" id="statAttentionCount">0</span>
                    <span class="psm-stat__label">Attention</span>
                </div>
                <div class="psm-stat psm-stat--warning" id="statShortLeaveCard" style="cursor: pointer;" onclick="switchSessionTab('shortLeaveTab', document.getElementById('btnTabShortLeave'))">
                    <span class="psm-stat__value" id="statShortLeaveCount">0</span>
                    <span class="psm-stat__label">On Short Leave</span>
                </div>
            </div>
            
            <!-- 5. TABS NAVIGATION (Pills) -->
            <div class="nav-pills">
                <button type="button" class="pill-btn active" id="btnTabSeatMap" onclick="switchSessionTab('seatMapTab', this)">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="vertical-align: middle; margin-right: 0.35rem;"><rect x="4" y="4" width="16" height="16" rx="2" stroke-width="2"/><path d="M4 10h16M10 4v16" stroke-width="2"/></svg>
                    Live Seat Map
                </button>
                <button type="button" class="pill-btn" id="btnTabAttention" onclick="switchSessionTab('attentionTab', this)">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="vertical-align: middle; margin-right: 0.35rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    Attention
                    <span id="tabAttentionBadge" class="psm-badge psm-badge--danger" style="display: none; margin-left: 0.4rem; padding: 2px 7px; font-size: 0.72rem; border-radius: 9999px;">0</span>
                </button>
                <button type="button" class="pill-btn" id="btnTabAttendance" onclick="switchSessionTab('attendanceTab', this)">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="vertical-align: middle; margin-right: 0.35rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    Attendance List
                    <span id="tabAttendanceBadge" class="psm-badge psm-badge--subtle" style="margin-left: 0.4rem; padding: 2px 7px; font-size: 0.72rem; border-radius: 9999px;"><?= $verified_count ?>/<?= $total_students ?></span>
                </button>
                <button type="button" class="pill-btn" id="btnTabShortLeave" onclick="switchSessionTab('shortLeaveTab', this)">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="vertical-align: middle; margin-right: 0.35rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                    Short Leave
                    <span id="tabShortLeaveBadge" class="psm-badge psm-badge--warning" style="display: none; margin-left: 0.4rem; padding: 2px 7px; font-size: 0.72rem; border-radius: 9999px;">0</span>
                </button>
            </div>

            <!-- TAB 1: LIVE SEAT MAP -->
            <div id="seatMapTab" class="session-tab-content">
                <div class="psm-seat-map">
                    <div class="psm-seat-map__main" id="liveSeatMapContainer">
                        <!-- Color Legend -->
                        <div class="psm-seat-map__legend">
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--present"></span> Verified</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--absent"></span> Absent</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--other"></span> Other Session</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch"></span> Empty</span>
                        </div>

                        <div class="psm-seat-grid psm-seat-grid--fixed" style="--psm-seat-cols: <?= $exam['layout_cols'] ?? 0 ?>;">
                            <?php 
                            $rows = $exam['layout_rows'] ?? 0;
                            $cols = $exam['layout_cols'] ?? 0;
                            for ($r = 1; $r <= $rows; $r++): 
                                for ($c = 1; $c <= $cols; $c++): 
                                    $seatNum = ($rows > 0) ? (($c - 1) * $rows + $r) : 0;
                                    $key = $r . '_' . $c;
                                    
                                    // State 1: Seat belongs to the current session
                                    if (isset($grid_map[$key])): 
                                        $st = $grid_map[$key];
                                        $is_present = (strtolower($st['status']) == 'attend' || strtolower($st['status']) == 'present');
                                        $seat_class = $is_present ? 'psm-seat--present' : 'psm-seat--flagged';
                                        
                                        $resolved_sec = !empty($st['section_code']) ? $st['section_code'] : (!empty($exam['sections']) ? $exam['sections'] : 'N/A');
                                        $json_data = htmlspecialchars(json_encode([
                                            'type' => 'current',
                                            'name' => $st['name'],
                                            'matric' => $st['matric_id'],
                                            'uid_token' => base64_encode($st['user_id']),
                                            'uid' => $st['user_id'],
                                            'seat' => $st['seat_number'] ?? $seatNum,
                                            'course' => $exam['course_code'],
                                            'section' => $resolved_sec
                                        ]), ENT_QUOTES, 'UTF-8');
                                        ?>
                                        <div class="psm-seat psm-seat--clickable <?= $seat_class ?>" data-seat-key="<?= $key ?>" onclick="showStudentInfo(this, <?= $json_data ?>)"><?= htmlspecialchars($st['seat_number'] ?? $seatNum) ?></div>
                                    
                                    <?php 
                                    // State 2: Seat belongs to another overlapping exam
                                    elseif (isset($other_seats_map[$key])): 
                                        $course_code = $other_seats_map[$key];
                                        $json_data = htmlspecialchars(json_encode([
                                            'type' => 'other',
                                            'course' => $course_code
                                        ]), ENT_QUOTES, 'UTF-8');
                                        ?>
                                        <div class="psm-seat psm-seat--other-session psm-seat--clickable" onclick="showStudentInfo(this, <?= $json_data ?>)">-</div>
                                    
                                    <?php 
                                    // State 3: Seat is completely empty
                                    else: ?>
                                        <div class="psm-seat psm-seat--empty">-</div>
                                    <?php endif; 
                                endfor; 
                            endfor; ?>
                        </div>
                    </div>

                    <!-- Seat Map Sidebar Panel -->
                    <div class="psm-seat-map__side">
                        <h3 class="psm-panel__title" id="infoSeatNumber">Select a seat</h3>
                        
                        <div id="infoProfileContainer" style="display: none;">
                            <div class="psm-thumb psm-thumb--xl psm-zoomable" id="infoStudentPhotoWrap" onclick="expandSidebarPhoto()" title="Click to enlarge" style="cursor: zoom-in;">
                                <img id="infoStudentPhoto" src="" style="display: none;" alt="Student">
                                <svg id="infoPhotoPlaceholder" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="40" height="40"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span class="psm-zoom-indicator">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                </span>
                            </div>

                            <p class="psm-stat__label">Name:</p>
                            <p id="infoStudentName">-</p>
                            
                            <p class="psm-stat__label">Matric Number:</p>
                            <p id="infoStudentMatric">-</p>
                            
                            <p class="psm-stat__label">Section:</p>
                            <p id="infoStudentSection">-</p>
                        </div>

                        <p class="psm-stat__label">Course Assigned:</p>
                        <p id="infoStudentCourse">-</p>
                    </div>
                </div>
            </div>

            <!-- TAB 2: ATTENTION & INCIDENTS -->
            <div id="attentionTab" class="session-tab-content" style="display: none;">
                <!-- Security Alerts (Compact list) -->
                <section class="psm-section" id="attentionSection">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">
                        <h3 class="psm-panel__title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                            <span class="psm-badge psm-badge--danger" style="font-size: 0.8rem; padding: 2px 8px;">Security Alerts</span>
                            Active Incidents
                        </h3>
                        <span style="font-size: 0.82rem; color: var(--psm-text-muted);">Click any photo to enlarge</span>
                    </div>

                    <div id="attentionEmptyPanel" class="psm-panel" style="margin-bottom: 1.5rem;">
                        <div class="psm-panel__body">
                            <div id="attentionEmptyMsg" class="psm-empty">
                                <div class="psm-empty__icon">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="28" height="28"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                                </div>
                                <p class="psm-empty__title">No Active Security Alerts</p>
                                <p class="psm-empty__text">All biometric facial recognitions in this exam hall are normal and verified.</p>
                            </div>
                        </div>
                    </div>

                    <div id="attentionContainer" class="psm-attention-list" style="display: none;">
                        <!-- JS will inject compact cards here -->
                    </div>
                </section>

                <!-- Recognition Event Log -->
                <section class="psm-section" id="recognitionEventSection">
                    <h3 class="psm-panel__title">Live Recognition Event Feed</h3>
                    <div class="psm-log" id="recognitionLogBox">
                        <div class="psm-log__empty" id="emptyLogMsg">Waiting for camera recognition events...</div>
                    </div>
                </section>
            </div>

            <!-- TAB 3: ATTENDANCE LIST -->
            <div id="attendanceTab" class="session-tab-content" style="display: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem; flex-wrap: wrap; gap: 0.75rem;">
                    <h3 class="psm-panel__title" style="margin: 0;">Attendance Roll Sheet</h3>
                    <span style="font-size: 0.82rem; color: var(--psm-text-muted);">Hover or click any student photo to enlarge</span>
                </div>
                <div class="psm-table-wrap">
                    <table class="psm-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Reference Image</th>
                                <th>Capture Image</th>
                                <th>Name</th>
                                <th>Matric No</th>
                                <?php if($has_section_col): ?><th>Section</th><?php endif; ?>
                                <th>Time Entry</th>
                                <th>Status</th>
                                <th></th> <!-- Manual Tick Column -->
                            </tr>
                        </thead>
                        <tbody id="studentTableBody">
                            <?php if (count($students_data) > 0): ?>
                                <?php foreach($students_data as $student): ?>
                                    <?php 
                                        $is_present = (strtolower($student['status']) == 'attend' || strtolower($student['status']) == 'present');
                                        $ref_img_url = "serve-image.php?t=" . base64_encode($student['user_id']) . "&type=reference";
                                        $cap_img_url = "serve-exam-image.php?sid={$session_id}&file={$student['user_id']}.jpg&t=" . time();
                                        $student_safe_name = htmlspecialchars($student['name'], ENT_QUOTES);
                                        $student_safe_matric = htmlspecialchars($student['matric_id'], ENT_QUOTES);
                                    ?>
                                    <tr data-record-id="<?= $student['record_id'] ?>" data-uid="<?= $student['user_id'] ?>" data-name="<?= $student_safe_name ?>" data-matric="<?= $student_safe_matric ?>" data-present="<?= $is_present ? '1' : '0' ?>">
                                        <td>
                                            <!-- Reference Image -->
                                            <div class="psm-thumb psm-zoomable" 
                                                 onclick="openLightbox('<?= $ref_img_url ?>', '<?= $student_safe_name ?>', 'Matric: <?= $student_safe_matric ?> &bull; Reference Photo')" 
                                                 data-zoom-src="<?= $ref_img_url ?>" 
                                                 data-zoom-caption="<?= $student_safe_name ?> &bull; Reference" 
                                                 title="Hover or click to enlarge">
                                                <img src="<?= $ref_img_url ?>" 
                                                     onerror='this.onerror=null; this.parentElement.classList.remove("psm-zoomable"); this.parentElement.removeAttribute("data-zoom-src"); this.parentElement.removeAttribute("onclick"); this.parentElement.innerHTML="<svg fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\" width=\"24\" height=\"24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z\"></path></svg>";' 
                                                     alt="Reference">
                                                <span class="psm-zoom-indicator">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <!-- Captured Image -->
                                            <div class="psm-thumb <?= $is_present ? 'psm-thumb--present psm-zoomable' : '' ?>" 
                                                 <?= $is_present ? "onclick=\"openLightbox('{$cap_img_url}', '{$student_safe_name}', 'Matric: {$student_safe_matric} &bull; Live Hall Capture')\" data-zoom-src=\"{$cap_img_url}\" data-zoom-caption=\"{$student_safe_name} &bull; Hall Capture\" title=\"Hover or click to enlarge\"" : "" ?>>
                                                <?php if ($is_present): ?>
                                                    <img src="<?= $cap_img_url ?>" 
                                                         onerror='this.onerror=null; this.parentElement.classList.remove("psm-zoomable"); this.parentElement.removeAttribute("data-zoom-src"); this.parentElement.removeAttribute("onclick"); this.parentElement.innerHTML="<svg fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\" width=\"24\" height=\"24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M5 13l4 4L19 7\"></path></svg>";'
                                                         alt="Captured">
                                                    <span class="psm-zoom-indicator">
                                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                                    </span>
                                                <?php else: ?>
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?= htmlspecialchars($student['name']) ?></td>
                                        <td><?= htmlspecialchars($student['matric_id']) ?></td>
                                        
                                        <?php if($has_section_col): ?>
                                            <td><?= !empty($student['section_code']) ? 'Sec ' . htmlspecialchars($student['section_code']) : 'N/A' ?></td>
                                        <?php endif; ?>

                                        <td class="time-cell"><?= $student['timestamp'] ? date("g:i a.", strtotime($student['timestamp'])) : "N/A" ?></td>
                                        <td class="status-cell"><?= $is_present ? 'Attend' : 'Absent' ?></td>
                                        <td>
                                            <?php if (strtolower($exam['status']) === 'active'): ?>
                                                <label class="psm-check">
                                                    <input type="checkbox" 
                                                           class="manual-tick-checkbox" 
                                                           data-record-id="<?= $student['record_id'] ?>" 
                                                           <?= $is_present ? 'checked' : '' ?>>
                                                </label>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="<?= $has_section_col ? '8' : '7' ?>" class="psm-table__empty">No students registered for this course.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- TAB 4: SHORT LEAVE MANAGEMENT -->
            <div id="shortLeaveTab" class="session-tab-content" style="display: none;">
                <!-- <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1rem; flex-wrap: wrap; gap: 1rem;">
                    <div>
                        <h3 class="psm-panel__title" style="margin: 0 0 0.25rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <span class="psm-badge psm-badge--warning" style="font-size: 0.8rem; padding: 2px 8px;">Short Leave Detection</span>
                            Temporary Leave Roster
                        </h3>
                        <p class="psm-u-subtle" style="margin: 0; font-size: 0.85rem;">Automatically detects and logs when verified students leave or return past the exam hall camera. Manual controls remain available for invigilator override.</p>
                    </div>
                    <div>
                        <?php if (strtolower($exam['status']) === 'active'): ?>
                            <button type="button" class="psm-btn psm-btn--primary" id="btnRecordShortLeave" onclick="openRecordLeaveModal()">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                                Record Short Leave
                            </button>
                        <?php else: ?>
                            <button type="button" class="psm-btn psm-btn--primary" id="btnRecordShortLeave" disabled style="opacity: 0.55; cursor: not-allowed;" title="Short leave can only be initiated when the exam session is Active.">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                                Record Short Leave
                            </button>
                        <?php endif; ?>
                    </div>
                </div> -->

                <!-- Standard PSM Search Bar & Filters -->
                <div class="psm-toolbar" style="margin-bottom: 1rem;">
                    <div class="psm-search" style="min-width: 280px; max-width: 400px; width: 100%;">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="shortLeaveSearchInput" class="psm-input" placeholder="Search by student name or matric&hellip;" aria-label="Search short leave list" oninput="filterShortLeaves()">
                    </div>
                    <span class="psm-toolbar__spacer"></span>
                    <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                        <button type="button" class="psm-btn psm-btn--sm psm-btn--primary" id="filterSlAll" onclick="setShortLeaveFilter('all', this)">All Records</button>
                        <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost" id="filterSlAway" onclick="setShortLeaveFilter('away', this)">Currently Away</button>
                        <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost" id="filterSlReturned" onclick="setShortLeaveFilter('returned', this)">Returned</button>
                    </div>
                </div>

                <div class="psm-table-wrap">
                    <table class="psm-table" id="shortLeaveTable">
                        <thead>
                            <tr>
                                <th style="width: 72px;">Reference</th>
                                <th style="width: 76px;">Leave Capture</th>
                                <th style="width: 76px;">Return Capture</th>
                                <th style="min-width: 155px;">Name</th>
                                <th style="white-space: nowrap;">Matric No</th>
                                <th style="white-space: nowrap;">Section</th>
                                <th style="white-space: nowrap;">Leave Time</th>
                                <th style="white-space: nowrap;">Return Time</th>
                                <th style="white-space: nowrap;">Duration</th>
                                <th style="text-align: right; white-space: nowrap;">Status &amp; Action</th>
                            </tr>
                        </thead>
                        <tbody id="shortLeaveTableBody">
                            <tr>
                                <td colspan="10" class="psm-table__empty">Loading short leave records...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- JavaScript Engine -->
            <script>
                const SESSION_ID = <?= $session_id ?>;
                let currentStatus = '<?= strtolower($exam['status']) ?>';
                let selectedSeatEl = null;

                // --- TAB SWITCHING LOGIC ---
                function switchSessionTab(tabId, btnElement) {
                    document.querySelectorAll('.session-tab-content').forEach(tab => tab.style.display = 'none');
                    document.querySelectorAll('.pill-btn').forEach(btn => btn.classList.remove('active'));

                    const activeTab = document.getElementById(tabId);
                    if (activeTab) activeTab.style.display = 'block';
                    if (btnElement) btnElement.classList.add('active');

                    try { sessionStorage.setItem('viewSessionActiveTab_' + SESSION_ID, tabId); } catch(e) {}
                }

                // --- IMAGE LIGHTBOX LOGIC ---
                function openLightbox(src, title, caption) {
                    if (!src) return;
                    const box = document.getElementById('psmImageLightbox');
                    const img = document.getElementById('psmLightboxImg');
                    const titleEl = document.getElementById('psmLightboxTitle');
                    const capEl = document.getElementById('psmLightboxCaption');

                    if (box && box.parentElement !== document.body) {
                        document.body.appendChild(box);
                    }

                    img.src = src;
                    titleEl.textContent = title || 'Image Preview';
                    capEl.innerHTML = caption || '';
                    box.style.display = 'flex';
                    document.body.style.overflow = 'hidden';

                    document.addEventListener('keydown', onLightboxKey);
                }

                function closeLightbox(e) {
                    if (e && e.target && e.target.id !== 'psmImageLightbox' && !e.target.classList.contains('psm-lightbox__close')) return;
                    const box = document.getElementById('psmImageLightbox');
                    if (box) {
                        box.style.display = 'none';
                        document.body.style.overflow = '';
                    }
                    document.removeEventListener('keydown', onLightboxKey);
                }

                function onLightboxKey(e) {
                    if (e.key === 'Escape') closeLightbox({ target: { id: 'psmImageLightbox' } });
                }

                function expandSidebarPhoto() {
                    const photoEl = document.getElementById('infoStudentPhoto');
                    if (photoEl && photoEl.src && photoEl.style.display !== 'none') {
                        const name = document.getElementById('infoStudentName').innerText;
                        const matric = document.getElementById('infoStudentMatric').innerText;
                        const seat = document.getElementById('infoSeatNumber').innerText;
                        openLightbox(photoEl.src, name, `Matric: ${matric} &bull; ${seat}`);
                    }
                }

                function showStudentInfo(seatEl, seatData) {
                    if (selectedSeatEl) selectedSeatEl.classList.remove('psm-seat--selected');
                    seatEl.classList.add('psm-seat--selected');
                    selectedSeatEl = seatEl;

                    const profileContainer = document.getElementById('infoProfileContainer');
                    const photoEl = document.getElementById('infoStudentPhoto');
                    const placeholder = document.getElementById('infoPhotoPlaceholder');
                    const seatNumLabel = document.getElementById('infoSeatNumber');
                    const wrapEl = document.getElementById('infoStudentPhotoWrap');

                    if (seatData.type === 'current') {
                        // Display student info for the current session
                        seatNumLabel.innerText = "Seat " + seatData.seat;
                        document.getElementById('infoStudentName').innerText = seatData.name;
                        document.getElementById('infoStudentMatric').innerText = seatData.matric;
                        document.getElementById('infoStudentCourse').innerText = seatData.course;
                        const secVal = String(seatData.section || '').trim();
                        document.getElementById('infoStudentSection').innerText = (secVal && secVal !== 'N/A') ? (/^sec\b/i.test(secVal) ? secVal : 'Sec ' + secVal) : 'N/A';
                        
                        profileContainer.style.display = 'block';
                        
                        // Reference image from reference folder
                        const refSrc = `serve-image.php?t=${seatData.uid_token}&type=reference`;
                        photoEl.src = refSrc;
                        photoEl.style.display = 'block';
                        placeholder.style.display = 'none';

                        if (wrapEl) {
                            wrapEl.setAttribute('data-zoom-src', refSrc);
                            wrapEl.setAttribute('data-zoom-caption', `${seatData.name} &bull; Seat ${seatData.seat}`);
                        }
                        
                        photoEl.onerror = function() {
                            this.style.display = 'none';
                            placeholder.style.display = 'block';
                            if (wrapEl) {
                                wrapEl.removeAttribute('data-zoom-src');
                            }
                        };
                    } else if (seatData.type === 'other') {
                        // Hide student profile, show course occupation
                        seatNumLabel.innerText = "Occupied";
                        profileContainer.style.display = 'none';
                        document.getElementById('infoStudentCourse').innerText = seatData.course + " (Other Session)";
                    }
                }

                // --- SHORT LEAVE STATE & ENGINE ---
                let rawShortLeaves = [];
                let currentSlFilter = 'all';
                let lastRenderedSlSig = null;

                function formatLiveDuration(totalSec) {
                    totalSec = Math.max(0, parseInt(totalSec) || 0);
                    const mins = Math.floor(totalSec / 60);
                    const secs = totalSec % 60;
                    if (mins === 0) return `${secs}s`;
                    return `${mins}m ${secs < 10 ? '0' : ''}${secs}s`;
                }

                function setShortLeaveFilter(filter, btn) {
                    currentSlFilter = filter;
                    document.querySelectorAll('#filterSlAll, #filterSlAway, #filterSlReturned').forEach(b => {
                        b.classList.remove('psm-btn--primary');
                        b.classList.add('psm-btn--ghost');
                    });
                    if (btn) {
                        btn.classList.remove('psm-btn--ghost');
                        btn.classList.add('psm-btn--primary');
                    }
                    renderShortLeaveTable(true);
                }

                function filterShortLeaves() {
                    renderShortLeaveTable(true);
                }

                function onThumbImgError(imgEl, type) {
                    if (!imgEl || !imgEl.parentElement) return;
                    imgEl.onerror = null;
                    const wrap = imgEl.parentElement;
                    wrap.classList.remove('psm-zoomable');
                    wrap.removeAttribute('data-zoom-src');
                    wrap.removeAttribute('onclick');
                    if (type === 'ref') {
                        wrap.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>';
                    } else {
                        wrap.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
                    }
                }

                function openShortLeaveLightbox(leaveId, imgType) {
                    const item = rawShortLeaves.find(l => l.leave_id === leaveId);
                    if (!item) return;
                    let url = item.ref_image_url;
                    let label = 'Reference Photo';
                    if (imgType === 'return') {
                        url = item.return_image_url;
                        label = 'Return Capture';
                    } else if (imgType === 'leave') {
                        url = item.leave_image_url;
                        label = 'Departure Capture';
                    }
                    if (url) {
                        openLightbox(url, item.student_name, `Matric: ${item.matric_id} &bull; ${label}`);
                    }
                }

                function escHtml(str) {
                    const d = document.createElement('div');
                    d.textContent = str || '';
                    return d.innerHTML;
                }

                function renderShortLeaveTable(forceRender = false) {
                    const tbody = document.getElementById('shortLeaveTableBody');
                    if (!tbody) return;

                    const searchVal = (document.getElementById('shortLeaveSearchInput')?.value || '').toLowerCase().trim();

                    let filtered = rawShortLeaves.filter(item => {
                        // Status filter
                        if (currentSlFilter === 'away' && !item.is_active) return false;
                        if (currentSlFilter === 'returned' && item.is_active) return false;

                        // Search filter
                        if (searchVal) {
                            const nameMatch = (item.student_name || '').toLowerCase().includes(searchVal);
                            const matricMatch = (item.matric_id || '').toLowerCase().includes(searchVal);
                            const secMatch = (item.section_code || '').toLowerCase().includes(searchVal);
                            if (!nameMatch && !matricMatch && !secMatch) return false;
                        }
                        return true;
                    });

                    const sig = JSON.stringify({
                        filter: currentSlFilter,
                        search: searchVal,
                        rows: filtered.map(i => [i.leave_id, i.return_time, i.duration, i.leave_image_url, i.return_image_url, i.is_active])
                    });
                    if (!forceRender && sig === lastRenderedSlSig) {
                        return;
                    }
                    lastRenderedSlSig = sig;

                    if (filtered.length === 0) {
                        const msg = rawShortLeaves.length === 0 
                            ? "No short leaves recorded for this exam session."
                            : "No short leave records match your filter criteria.";
                        tbody.innerHTML = `<tr><td colspan="10" class="psm-table__empty">${msg}</td></tr>`;
                        return;
                    }

                    let html = '';
                    filtered.forEach(item => {
                        const safeNameHtml = escHtml(item.student_name);
                        const safeMatricHtml = escHtml(item.matric_id);
                        const safeSecHtml = escHtml(item.section_code);
                        const refUrl = item.ref_image_url;
                        const leaveUrl = item.leave_image_url;
                        const returnUrl = item.return_image_url;

                        // Departure photo cell content
                        let leavePhotoHtml = '';
                        if (leaveUrl) {
                            leavePhotoHtml = `
                                <div class="psm-thumb psm-zoomable" style="border-color: rgba(245, 158, 11, 0.5);"
                                     onclick="openShortLeaveLightbox(${item.leave_id}, 'leave')" 
                                     data-zoom-src="${escHtml(leaveUrl)}" 
                                     data-zoom-caption="${safeNameHtml} &bull; Departure Capture" 
                                     title="Hover or click to enlarge">
                                    <img src="${escHtml(leaveUrl)}" onerror="onThumbImgError(this, 'return')" alt="Departure Capture">
                                    <span class="psm-zoom-indicator">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                    </span>
                                </div>
                            `;
                        } else {
                            leavePhotoHtml = `
                                <div class="psm-thumb" style="background: rgba(245, 158, 11, 0.08); border-color: rgba(245, 158, 11, 0.25);" title="Recorded manually">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20" style="color: #d97706;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                                </div>
                            `;
                        }

                        // Return photo cell content
                        let returnPhotoHtml = '';
                        if (returnUrl) {
                            returnPhotoHtml = `
                                <div class="psm-thumb psm-thumb--present psm-zoomable" 
                                     onclick="openShortLeaveLightbox(${item.leave_id}, 'return')" 
                                     data-zoom-src="${escHtml(returnUrl)}" 
                                     data-zoom-caption="${safeNameHtml} &bull; Return Capture" 
                                     title="Hover or click to enlarge">
                                    <img src="${escHtml(returnUrl)}" onerror="onThumbImgError(this, 'return')" alt="Return Capture">
                                    <span class="psm-zoom-indicator">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                    </span>
                                </div>
                            `;
                        } else if (item.is_active) {
                            returnPhotoHtml = `
                                <div class="psm-thumb" style="background: rgba(245, 158, 11, 0.1); border-color: rgba(245, 158, 11, 0.3);" title="Currently away - waiting for return">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22" style="color: #d97706;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                </div>
                            `;
                        } else {
                            returnPhotoHtml = `
                                <div class="psm-thumb psm-thumb--present" title="Returned">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="22" height="22"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                </div>
                            `;
                        }

                        // Duration & status cell content
                        let durationHtml = '';
                        let statusActionHtml = '';

                        if (item.is_active) {
                            durationHtml = `<span class="psm-badge psm-badge--warning live-sl-timer" data-elapsed="${item.elapsed_seconds}">${formatLiveDuration(item.elapsed_seconds)}</span>`;
                            statusActionHtml = `
                                <div style="display: flex; align-items: center; justify-content: flex-end; gap: 0.5rem;">
                                    <span class="psm-badge psm-badge--warning" style="display: inline-flex; align-items: center;">
                                        <span class="psm-pulse-dot"></span>Away
                                    </span>
                                    <button type="button" class="psm-btn psm-btn--sm psm-btn--primary" onclick="markStudentReturn(${item.leave_id})" title="Manually verify student return">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14" style="margin-right: 3px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                                        Mark Returned
                                    </button>
                                </div>
                            `;
                        } else {
                            durationHtml = `<span style="font-weight: 600; color: var(--psm-text);">${escHtml(item.duration_formatted)}</span>`;
                            statusActionHtml = `
                                <div style="text-align: right;">
                                    <span class="psm-badge psm-badge--success" style="display: inline-flex; align-items: center; gap: 4px;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                                        Returned
                                    </span>
                                </div>
                            `;
                        }

                        html += `
                            <tr>
                                <td>
                                    <div class="psm-thumb psm-zoomable" 
                                         onclick="openShortLeaveLightbox(${item.leave_id}, 'ref')" 
                                         data-zoom-src="${escHtml(refUrl)}" 
                                         data-zoom-caption="${safeNameHtml} &bull; Reference" 
                                         title="Hover or click to enlarge">
                                        <img src="${escHtml(refUrl)}" 
                                             onerror="onThumbImgError(this, 'ref')" 
                                             alt="Reference">
                                        <span class="psm-zoom-indicator">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                        </span>
                                    </div>
                                </td>
                                <td>${leavePhotoHtml}</td>
                                <td>${returnPhotoHtml}</td>
                                <td style="font-weight: 600; white-space: nowrap;">${safeNameHtml}</td>
                                <td style="white-space: nowrap;">${safeMatricHtml}</td>
                                <td style="white-space: nowrap;">${safeSecHtml}</td>
                                <td class="time-cell" style="white-space: nowrap;">${escHtml(item.leave_time_formatted)}</td>
                                <td class="time-cell" style="white-space: nowrap;">${item.return_time_formatted ? escHtml(item.return_time_formatted) : '<span style="color: var(--psm-text-muted);">&mdash;</span>'}</td>
                                <td style="white-space: nowrap;">${durationHtml}</td>
                                <td style="white-space: nowrap;">${statusActionHtml}</td>
                            </tr>
                        `;
                    });

                    tbody.innerHTML = html;
                }

                function fetchShortLeaves() {
                    fetch(`api/api-short-leave.php?session_id=${SESSION_ID}&action=fetch`)
                    .then(res => res.json())
                    .then(data => {
                        if (data.status === 'success') {
                            rawShortLeaves = data.leaves || [];
                            
                            // Update badge in tabs
                            const badge = document.getElementById('tabShortLeaveBadge');
                            if (badge) {
                                if (data.active_count > 0) {
                                    badge.style.display = 'inline-block';
                                    badge.className = 'psm-badge psm-badge--warning';
                                    badge.textContent = `${data.active_count} Away`;
                                } else if (data.total_count > 0) {
                                    badge.style.display = 'inline-block';
                                    badge.className = 'psm-badge psm-badge--subtle';
                                    badge.textContent = `${data.total_count}`;
                                } else {
                                    badge.style.display = 'none';
                                }
                            }

                            // Update top stat card
                            const statCount = document.getElementById('statShortLeaveCount');
                            if (statCount) {
                                statCount.textContent = data.active_count;
                            }

                            renderShortLeaveTable();
                        }
                    })
                    .catch(err => console.error("Short leave fetch error:", err));
                }

                function markStudentReturn(leaveId) {
                    const item = rawShortLeaves.find(l => l.leave_id === leaveId);
                    const label = item ? `${item.student_name} (${item.matric_id})` : `#${leaveId}`;
                    PSM.confirm({
                        title: 'Verify Student Return',
                        message: `Confirm that student ${label} has returned to the exam hall?`,
                        confirmText: 'Verify Return',
                        tone: 'success'
                    }).then(ok => {
                        if (!ok) return;
                        fetch(`api/api-short-leave.php?session_id=${SESSION_ID}&action=mark_return`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ leave_id: leaveId, matric_id: item ? item.matric_id : '' })
                        })
                        .then(res => res.json())
                        .then(res => {
                            if (res.status === 'success') {
                                fetchShortLeaves();
                            } else {
                                PSM.alert("Error: " + (res.message || "Failed to mark return"));
                            }
                        })
                        .catch(err => PSM.alert("Network error: " + err.message));
                    });
                }

                // Modal logic for recording new short leave
                function openRecordLeaveModal() {
                    const modal = document.getElementById('recordLeaveModal');
                    const select = document.getElementById('modalSlStudent');
                    const timeInput = document.getElementById('modalSlTime');

                    if (!modal) return;
                    if (modal.parentElement !== document.body) {
                        document.body.appendChild(modal);
                    }

                    // Set default current Malaysia time (UTC+8)
                    try {
                        const myTime = new Intl.DateTimeFormat('en-GB', {
                            timeZone: 'Asia/Kuala_Lumpur',
                            hour: '2-digit',
                            minute: '2-digit',
                            hour12: false
                        }).format(new Date());
                        if (timeInput) timeInput.value = myTime;
                    } catch (e) {
                        const now = new Date();
                        if (timeInput) timeInput.value = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
                    }

                    // Fetch students
                    if (select) {
                        select.innerHTML = '<option value="">Loading students...</option>';
                        fetch(`api/api-short-leave.php?session_id=${SESSION_ID}&action=get_students`)
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === 'success' && data.students) {
                                let options = '<option value="">-- Choose a student --</option>';
                                data.students.forEach(s => {
                                    const disabled = s.is_on_leave ? 'disabled' : '';
                                    const leaveBadge = s.is_on_leave ? ' (Already on leave)' : '';
                                    options += `<option value="${escHtml(s.matric_id)}" ${disabled}>Seat ${escHtml(s.seat_number)} - ${escHtml(s.name)} (${escHtml(s.matric_id)})${leaveBadge}</option>`;
                                });
                                select.innerHTML = options;
                            } else {
                                select.innerHTML = '<option value="">No eligible students found</option>';
                            }
                        })
                        .catch(() => { select.innerHTML = '<option value="">Failed to load students</option>'; });
                    }

                    modal.style.display = 'flex';
                    document.body.style.overflow = 'hidden';
                    document.addEventListener('keydown', onRecordLeaveKey);
                }

                function onRecordLeaveKey(e) {
                    if (e.key === 'Escape') closeRecordLeaveModal();
                }

                function closeRecordLeaveModal() {
                    const modal = document.getElementById('recordLeaveModal');
                    if (modal) {
                        modal.style.display = 'none';
                        document.body.style.overflow = '';
                    }
                    document.removeEventListener('keydown', onRecordLeaveKey);
                }

                function submitRecordLeave() {
                    const select = document.getElementById('modalSlStudent');
                    const matricId = select ? select.value : '';

                    if (!matricId) {
                        PSM.alert("Please select a student from the list.");
                        return;
                    }

                    const btn = document.getElementById('btnSubmitRecordLeave');
                    if (btn) btn.disabled = true;

                    fetch(`api/api-short-leave.php?session_id=${SESSION_ID}&action=record_leave`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ matric_id: matricId })
                    })
                    .then(res => res.json())
                    .then(data => {
                        if (data.status === 'success') {
                            closeRecordLeaveModal();
                            fetchShortLeaves();
                            switchSessionTab('shortLeaveTab', document.getElementById('btnTabShortLeave'));
                        } else {
                            PSM.alert(data.message || "Failed to record short leave.");
                        }
                    })
                    .catch(err => PSM.alert("Error: " + err.message))
                    .finally(() => { if (btn) btn.disabled = false; });
                }

                document.addEventListener('DOMContentLoaded', function() {
                    // --- Restore active tab from session ---
                    const savedTab = sessionStorage.getItem('viewSessionActiveTab_' + SESSION_ID);
                    if (savedTab && document.getElementById(savedTab)) {
                        const btn = document.querySelector(`button[onclick*="${savedTab}"]`);
                        if (btn) switchSessionTab(savedTab, btn);
                    }

                    // Stat cards click shortcuts to tabs
                    const attentionStat = document.getElementById('statAttentionCard');
                    if (attentionStat) {
                        attentionStat.style.cursor = 'pointer';
                        attentionStat.addEventListener('click', () => {
                            switchSessionTab('attentionTab', document.getElementById('btnTabAttention'));
                        });
                    }
                    const verifiedStat = document.getElementById('statVerified');
                    if (verifiedStat && verifiedStat.closest('.psm-stat')) {
                        verifiedStat.closest('.psm-stat').style.cursor = 'pointer';
                        verifiedStat.closest('.psm-stat').addEventListener('click', () => {
                            switchSessionTab('attendanceTab', document.getElementById('btnTabAttendance'));
                        });
                    }
                    const notDetectedStat = document.getElementById('statNotDetected');
                    if (notDetectedStat && notDetectedStat.closest('.psm-stat')) {
                        notDetectedStat.closest('.psm-stat').style.cursor = 'pointer';
                        notDetectedStat.closest('.psm-stat').addEventListener('click', () => {
                            switchSessionTab('attendanceTab', document.getElementById('btnTabAttendance'));
                        });
                    }

                    // --- 1. Handle Automation Toggles ---
                    document.querySelectorAll('.auto-setting-trigger').forEach(el => {
                        el.addEventListener('change', function() {
                            const isAutoStart = document.getElementById('toggleAutoStart').checked ? 1 : 0;
                            const timeAutoStart = document.getElementById('timeAutoStart').value;
                            const isAutoEnd = document.getElementById('toggleAutoEnd').checked ? 1 : 0;
                            const timeAutoEnd = document.getElementById('timeAutoEnd').value;
                            
                            this.disabled = true;
                            
                            fetch('api/api-update-automation.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: `session_id=${SESSION_ID}&is_auto_start=${isAutoStart}&auto_start_time=${timeAutoStart}&is_auto_end=${isAutoEnd}&auto_end_time=${timeAutoEnd}`
                            })
                            .then(res => res.json())
                            .then(data => {
                                if (!data.success) PSM.alert("Failed to update automation settings.");
                            })
                            .catch(err => console.error("Error updating settings:", err))
                            .finally(() => { this.disabled = false; });
                        });
                    });

                    // --- 2. Handle Manual Checkbox Ticks ---
                    function attachCheckboxes() {
                        document.querySelectorAll('.manual-tick-checkbox').forEach(box => {
                            if (box.dataset.bound) return;
                            box.dataset.bound = true;

                            box.addEventListener('change', function() {
                                this.disabled = true;
                                const recordId = this.getAttribute('data-record-id');
                                const isChecked = this.checked ? 1 : 0;
                                const row = this.closest('tr');
                                
                                fetch('update-attendance-ajax.php', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                    body: `record_id=${recordId}&is_checked=${isChecked}`
                                })
                                .then(res => res.json())
                                .then(data => {
                                    if(data.success) {
                                        row.querySelector('.status-cell').textContent = isChecked ? 'Attend' : 'Absent';
                                        row.querySelector('.time-cell').textContent = isChecked ? data.timestamp_display : 'N/A';
                                        
                                        const imgBox = row.querySelectorAll('.psm-thumb')[1];
                                        if(isChecked) {
                                            imgBox.classList.add('psm-thumb--present');
                                            imgBox.classList.remove('psm-zoomable');
                                            imgBox.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
                                        } else {
                                            imgBox.classList.remove('psm-thumb--present', 'psm-zoomable');
                                            imgBox.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>';
                                        }
                                        
                                        let currentVerified = parseInt(document.getElementById('statVerified').textContent);
                                        let currentNotDetected = parseInt(document.getElementById('statNotDetected').textContent);
                                        
                                        const newVerified = isChecked ? currentVerified + 1 : currentVerified - 1;
                                        const newNotDetected = isChecked ? currentNotDetected - 1 : currentNotDetected + 1;
                                        document.getElementById('statVerified').textContent = newVerified;
                                        document.getElementById('statNotDetected').textContent = newNotDetected;

                                        const tabAttBadge = document.getElementById('tabAttendanceBadge');
                                        if (tabAttBadge) {
                                            tabAttBadge.textContent = `${newVerified}/<?= $total_students ?>`;
                                        }
                                    } else {
                                        this.checked = !isChecked;
                                        PSM.alert("Failed: " + data.error);
                                    }
                                })
                                .finally(() => { this.disabled = false; });
                            });
                        });
                    }
                    attachCheckboxes();

                    // --- 3. GLOBAL STATUS SYNC (Fix for Problem 2) ---
                    setInterval(() => {
                        fetch('api/api-exam-status-sync.php')
                        .then(res => res.json())
                        .then(statuses => {
                            const liveStatus = statuses[SESSION_ID];
                            if (liveStatus && liveStatus !== currentStatus) {
                                window.location.reload();
                            }
                        })
                        .catch(err => console.error('Status Sync Error:', err));
                    }, 3000);

                    // --- 4. Security Alerts Fetcher (Compact List & Dynamic Badges) ---
                    function fetchAlerts() {
                        fetch(`api/api-security-alerts.php?id=${SESSION_ID}`)
                        .then(res => res.json())
                        .then(data => {
                            if(data.status === 'success') {
                                const container = document.getElementById('attentionContainer');
                                const emptyPanel = document.getElementById('attentionEmptyPanel');
                                const statCard = document.getElementById('statAttentionCard');
                                const statCount = document.getElementById('statAttentionCount');
                                const tabBadge = document.getElementById('tabAttentionBadge');
                                
                                if (data.alerts && data.alerts.length > 0) {
                                    if (emptyPanel) emptyPanel.style.display = 'none';
                                    if (container) container.style.display = 'flex';
                                    if (statCard) statCard.style.display = 'flex';
                                    if (statCount) statCount.textContent = data.alerts.length;
                                    if (tabBadge) {
                                        tabBadge.style.display = 'inline-block';
                                        tabBadge.textContent = data.alerts.length;
                                    }
                                    
                                    let html = '';
                                    data.alerts.forEach(alert => {
                                        const timeDisplay = new Date(parseInt(alert.time) * 1000).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', second:'2-digit'}).toLowerCase().replace(' ', '');
                                        const imgSrc = `serve-exam-image.php?sid=${SESSION_ID}&file=${encodeURIComponent(alert.file)}&t=${alert.time}`;
                                        
                                        html += `
                                            <div class="psm-attention-row-compact">
                                                <div class="psm-attention-main">
                                                    <div class="psm-thumb psm-thumb--alert psm-zoomable" 
                                                         onclick="openLightbox('${imgSrc}', '${alert.type} Incident', '${alert.file} &bull; ${timeDisplay}')" 
                                                         data-zoom-src="${imgSrc}" 
                                                         data-zoom-caption="${alert.type} Incident &bull; ${timeDisplay}" 
                                                         title="Hover or click to enlarge">
                                                        <img src="${imgSrc}" alt="Alert Image" loading="lazy">
                                                        <span class="psm-zoom-indicator">
                                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                                        </span>
                                                    </div>
                                                    <div class="psm-attention-info">
                                                        <div class="psm-attention-headline">
                                                            <span class="psm-badge psm-badge--danger" style="font-size: 0.72rem; padding: 1px 6px;">${alert.type}</span>
                                                            <span class="psm-attention-filename">${alert.file}</span>
                                                        </div>
                                                        <div class="psm-attention-sub">Biometric flag detected by live hall monitor</div>
                                                    </div>
                                                </div>
                                                <div class="psm-attention-meta">
                                                    <span class="psm-attention-time">${timeDisplay}</span>
                                                    <button type="button" class="psm-btn psm-btn--sm psm-btn--danger" onclick="dismissAlert('${alert.file}')" title="Dismiss Alert">
                                                        Dismiss
                                                    </button>
                                                </div>
                                            </div>
                                        `;
                                    });
                                    if(container && container.dataset.raw !== JSON.stringify(data.alerts)) {
                                        container.innerHTML = html;
                                        container.dataset.raw = JSON.stringify(data.alerts);
                                    }
                                } else {
                                    if (container) {
                                        container.style.display = 'none';
                                        container.dataset.raw = '';
                                        container.innerHTML = '';
                                    }
                                    if (emptyPanel) emptyPanel.style.display = 'block';
                                    if (statCard) statCard.style.display = 'none';
                                    if (tabBadge) tabBadge.style.display = 'none';
                                }
                            }
                        })
                        .catch(err => console.error("Alert Fetch Error:", err));
                    }

                    // --- 6. Recognition Event Logger ---
                    function fetchRecognitionLogs() {
                        fetch(`api/api-recognition-events.php?id=${SESSION_ID}`)
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === 'success' && data.events.length > 0) {
                                const logBox = document.getElementById('recognitionLogBox');
                                const emptyMsg = document.getElementById('emptyLogMsg');
                                
                                if (emptyMsg) emptyMsg.style.display = 'none';
                                
                                let newLogsHTML = '';
                                data.events.forEach(event => {
                                    if (event.type === 'success') {
                                        newLogsHTML += `
                                            <div class="psm-log__item psm-log__item--success">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                                <span>Matric no: ${event.matric} | Name: ${event.name} | Seat: ${event.seat} | Time: ${event.time} | Dist: ${event.distance}</span>
                                            </div>
                                        `;
                                    } else if (event.type === 'leave_depart') {
                                        newLogsHTML += `
                                            <div class="psm-log__item" style="color: var(--psm-warning, #d97706);">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                                                <span>[Short Leave Departure] Matric: ${event.matric} | Name: ${event.name} | Seat: ${event.seat} | Time: ${event.time}</span>
                                            </div>
                                        `;
                                    } else if (event.type === 'leave_return') {
                                        newLogsHTML += `
                                            <div class="psm-log__item psm-log__item--success">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                <span>[Short Leave Return] Matric: ${event.matric} | Name: ${event.name} | Seat: ${event.seat} | Time: ${event.time}</span>
                                            </div>
                                        `;
                                    } else if (event.type === 'unknown') {
                                        newLogsHTML += `
                                            <div class="psm-log__item psm-log__item--danger">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                                <span>Unknown | Time: ${event.time}</span>
                                            </div>
                                        `;
                                    }
                                });
                                
                                if(logBox && logBox.dataset.lastLog !== data.latest_hash) {
                                    logBox.innerHTML = newLogsHTML;
                                    logBox.dataset.lastLog = data.latest_hash;
                                }
                            }
                        })
                        .catch(err => console.error("Event Log Error:", err));
                    }

                    if (currentStatus === 'active' || currentStatus === 'ended') {
                        setInterval(() => {
                            if (!document.hidden) fetchRecognitionLogs();
                        }, 3000);
                    }

                    window.dismissAlert = function(filename) {
                        fetch(`api/api-security-alerts.php?id=${SESSION_ID}&action=delete`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ file: filename })
                        }).then(() => fetchAlerts());
                    };

                    // --- 7. FLOATING HOVER ZOOM PREVIEW CONTROLLER ---
                    const hoverCard = document.getElementById('psmHoverZoomCard');
                    const hoverImg = document.getElementById('psmHoverZoomImg');
                    const hoverCap = document.getElementById('psmHoverZoomCaption');

                    if (hoverCard && hoverCard.parentElement !== document.body) {
                        document.body.appendChild(hoverCard);
                    }

                    function positionHoverCard(targetEl) {
                        if (!hoverCard || !targetEl) return;
                        const rect = targetEl.getBoundingClientRect();
                        const cardW = 210;
                        const cardH = 230;
                        const margin = 12;

                        // Horizontal: prefer right of thumbnail; flip left if not enough space
                        let left = rect.right + margin;
                        if (left + cardW > window.innerWidth - margin) {
                            left = rect.left - cardW - margin;
                        }
                        if (left < margin) left = margin;

                        // Vertical: vertically center relative to thumbnail, clamped inside viewport
                        let top = rect.top + (rect.height / 2) - (cardH / 2);
                        if (top + cardH > window.innerHeight - margin) {
                            top = window.innerHeight - cardH - margin;
                        }
                        if (top < margin) top = margin;

                        hoverCard.style.left = `${Math.round(left)}px`;
                        hoverCard.style.top = `${Math.round(top)}px`;
                    }

                    document.addEventListener('mouseover', function(e) {
                        const thumb = e.target.closest('.psm-zoomable');
                        if (!thumb || !hoverCard) return;
                        const img = thumb.querySelector('img');
                        if (!img || img.style.display === 'none') return;
                        const zoomSrc = thumb.getAttribute('data-zoom-src') || img.src;
                        if (!zoomSrc) return;

                        const cap = thumb.getAttribute('data-zoom-caption') || 'Image Preview';
                        hoverImg.src = zoomSrc;
                        hoverCap.textContent = cap;
                        positionHoverCard(thumb);
                        hoverCard.style.display = 'flex';
                    });

                    document.addEventListener('mouseout', function(e) {
                        const thumb = e.target.closest('.psm-zoomable');
                        if (!thumb || !hoverCard) return;
                        const rel = e.relatedTarget;
                        if (rel && thumb.contains(rel)) return;
                        hoverCard.style.display = 'none';
                    });

                    window.addEventListener('scroll', () => {
                        if (hoverCard) hoverCard.style.display = 'none';
                    }, true);

                    document.addEventListener('click', () => {
                        if (hoverCard) hoverCard.style.display = 'none';
                    }, true);

                    // --- 8. LIVE DATA SYNC (Alerts, Short Leaves & Attendance Table) ---
                    fetchAlerts();
                    setInterval(() => { if (!document.hidden) fetchAlerts(); }, 4000);

                    fetchShortLeaves();
                    setInterval(() => { if (!document.hidden) fetchShortLeaves(); }, 4000);

                    // Live ticking elapsed timer for students currently on short leave
                    setInterval(() => {
                        if (document.hidden) return;
                        document.querySelectorAll('.live-sl-timer').forEach(el => {
                            let sec = parseInt(el.getAttribute('data-elapsed') || 0) + 1;
                            el.setAttribute('data-elapsed', sec);
                            el.textContent = formatLiveDuration(sec);
                        });
                    }, 1000);

                    // Lightweight JSON live state sync (avoids full HTML re-fetch and DOM teardown)
                    let lastLiveStateHash = '';

                    function updateCaptureThumb(imgBox, isPresent, uid, safeName, safeMatric) {
                        if (!imgBox) return;
                        if (isPresent) {
                            const capUrl = `serve-exam-image.php?sid=${SESSION_ID}&file=${uid}.jpg&t=${Date.now()}`;
                            imgBox.className = 'psm-thumb psm-thumb--present psm-zoomable';
                            imgBox.setAttribute('data-zoom-src', capUrl);
                            imgBox.setAttribute('data-zoom-caption', `${safeName} \u2022 Hall Capture`);
                            imgBox.setAttribute('title', 'Hover or click to enlarge');
                            imgBox.onclick = function() {
                                openLightbox(capUrl, safeName, `Matric: ${safeMatric} \u2022 Live Hall Capture`);
                            };
                            imgBox.innerHTML = '';
                            const img = document.createElement('img');
                            img.src = capUrl;
                            img.alt = 'Captured';
                            img.onerror = function() {
                                this.onerror = null;
                                imgBox.classList.remove('psm-zoomable');
                                imgBox.removeAttribute('data-zoom-src');
                                imgBox.onclick = null;
                                imgBox.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
                            };
                            const zoomBadge = document.createElement('span');
                            zoomBadge.className = 'psm-zoom-indicator';
                            zoomBadge.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="10" height="10"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>';
                            imgBox.append(img, zoomBadge);
                        } else {
                            imgBox.className = 'psm-thumb';
                            imgBox.removeAttribute('data-zoom-src');
                            imgBox.removeAttribute('data-zoom-caption');
                            imgBox.removeAttribute('title');
                            imgBox.onclick = null;
                            imgBox.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>';
                        }
                    }

                    function syncLiveAttendanceState() {
                        fetch(`api/api-session-live-state.php?id=${SESSION_ID}&hash=${encodeURIComponent(lastLiveStateHash)}`)
                        .then(res => res.json())
                        .then(data => {
                            if (!data || data.status !== 'success' || !data.changed) return;
                            lastLiveStateHash = data.hash || '';

                            const verEl = document.getElementById('statVerified');
                            if (verEl) verEl.textContent = data.verified_count;
                            const notDetEl = document.getElementById('statNotDetected');
                            if (notDetEl) notDetEl.textContent = data.not_detected_count;
                            const tabAttEl = document.getElementById('tabAttendanceBadge');
                            if (tabAttEl) tabAttEl.textContent = `${data.verified_count}/${data.total_students}`;

                            (data.students || []).forEach(st => {
                                const row = document.querySelector(`#studentTableBody tr[data-record-id="${st.record_id}"]`);
                                if (row) {
                                    const wasPresent = row.getAttribute('data-present') === '1';
                                    const timeCell = row.querySelector('.time-cell');
                                    const statusCell = row.querySelector('.status-cell');
                                    const prevTime = timeCell ? timeCell.textContent : '';

                                    if (wasPresent !== Boolean(st.is_present) || prevTime !== st.timestamp_display) {
                                        row.setAttribute('data-present', st.is_present ? '1' : '0');
                                        if (timeCell) timeCell.textContent = st.timestamp_display;
                                        if (statusCell) statusCell.textContent = st.status_label;
                                        const chk = row.querySelector('.manual-tick-checkbox');
                                        if (chk) chk.checked = Boolean(st.is_present);
                                        const imgBox = row.querySelectorAll('.psm-thumb')[1];
                                        if (wasPresent !== Boolean(st.is_present)) {
                                            updateCaptureThumb(imgBox, st.is_present, st.user_id, st.name, st.matric_id);
                                        }
                                    }
                                }

                                if (st.grid_row !== null && st.grid_col !== null) {
                                    const seatEl = document.querySelector(`#liveSeatMapContainer .psm-seat[data-seat-key="${st.grid_row}_${st.grid_col}"]`);
                                    if (seatEl) {
                                        seatEl.classList.toggle('psm-seat--present', Boolean(st.is_present));
                                        seatEl.classList.toggle('psm-seat--flagged', !st.is_present);
                                    }
                                }
                            });
                        })
                        .catch(err => console.error('Live State Sync Error:', err));
                    }

                    syncLiveAttendanceState();
                    setInterval(() => {
                        if (!document.hidden) syncLiveAttendanceState();
                    }, 3000);

                    // Release persistent MJPEG HTTP connections when tab is hidden or navigating away
                    // so multi-session tabs do not exhaust the browser's per-origin HTTP/1.1 socket limit.
                    const BLANK_IMG = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
                    function setCameraStreamsActive(active) {
                        document.querySelectorAll('img.psm-camera__feed[data-stream-src]').forEach(img => {
                            if (active) {
                                const base = img.getAttribute('data-stream-src');
                                if (base && (!img.src || img.src === BLANK_IMG || img.src.startsWith('data:'))) {
                                    img.src = base + (base.includes('?') ? '&' : '?') + '_t=' + Date.now();
                                }
                            } else {
                                img.src = BLANK_IMG;
                            }
                        });
                    }

                    document.addEventListener('visibilitychange', () => {
                        if (document.hidden) {
                            setCameraStreamsActive(false);
                        } else {
                            setCameraStreamsActive(true);
                            syncLiveAttendanceState();
                            fetchAlerts();
                            fetchShortLeaves();
                            fetchRecognitionLogs();
                        }
                    });
                    window.addEventListener('pagehide', () => setCameraStreamsActive(false));
                    window.addEventListener('beforeunload', () => setCameraStreamsActive(false));
                });
            </script>
        </main>
    </div>

    <!-- Hover Floating Preview Card (Root Level to Prevent Containing Block Displacement) -->
    <div id="psmHoverZoomCard" class="psm-hover-zoom" style="display: none;">
        <img id="psmHoverZoomImg" src="" alt="Hover Preview">
        <div id="psmHoverZoomCaption" class="psm-hover-zoom__caption">Image Preview</div>
    </div>

    <!-- Lightbox Modal for Enlarging Photos (Root Level to Always Center in Viewport) -->
    <div id="psmImageLightbox" class="psm-lightbox" style="display: none;" onclick="closeLightbox(event)">
        <div class="psm-lightbox__card" onclick="event.stopPropagation()">
            <button type="button" class="psm-lightbox__close" onclick="closeLightbox()" aria-label="Close image preview">&times;</button>
            <div class="psm-lightbox__img-wrap">
                <img id="psmLightboxImg" src="" alt="Enlarged Preview">
            </div>
            <div class="psm-lightbox__meta">
                <div id="psmLightboxTitle" class="psm-lightbox__title">-</div>
                <div id="psmLightboxCaption" class="psm-lightbox__caption">-</div>
            </div>
        </div>
    </div>

    <!-- Record Short Leave Modal (Root Level) -->
    <div id="recordLeaveModal" class="psm-modal-overlay" style="display: none;" onclick="if(event.target === this) closeRecordLeaveModal()">
        <div class="psm-modal-box" onclick="event.stopPropagation()">
            <div class="psm-modal-header">
                <h3 class="psm-modal-title">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20" style="color: var(--psm-primary);"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                    Record Student Short Leave
                </h3>
                <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost" onclick="closeRecordLeaveModal()" aria-label="Close modal">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="psm-modal-body">
                <div>
                    <label for="modalSlStudent" style="display: block; font-size: 0.85rem; font-weight: 600; color: var(--psm-text); margin-bottom: 0.4rem;">Select Student Leaving Hall</label>
                    <select id="modalSlStudent" class="psm-input" style="width: 100%; height: 42px;">
                        <option value="">Loading students...</option>
                    </select>
                </div>
                <div>
                    <label for="modalSlTime" style="display: block; font-size: 0.85rem; font-weight: 600; color: var(--psm-text); margin-bottom: 0.4rem;">Departure Time</label>
                    <input type="time" id="modalSlTime" class="psm-input" style="width: 100%;" readonly>
                    <p style="font-size: 0.78rem; color: var(--psm-text-muted); margin-top: 0.35rem;">Return time will be recorded automatically when the student returns and is verified by the exam hall camera.</p>
                </div>
            </div>
            <div class="psm-modal-footer">
                <button type="button" class="psm-btn psm-btn--ghost" onclick="closeRecordLeaveModal()">Cancel</button>
                <button type="button" class="psm-btn psm-btn--primary" id="btnSubmitRecordLeave" onclick="submitRecordLeave()">Confirm Departure</button>
            </div>
        </div>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>
