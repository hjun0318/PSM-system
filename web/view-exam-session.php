<?php
    require_once "db.php";
    require_once "includes/hall-seat-layouts.php";
    include "auth.php";

    $flash_error = null;
    if (isset($_SESSION['flash_error'])) {
        $flash_error = $_SESSION['flash_error'];
        unset($_SESSION['flash_error']);
    }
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
    ensure_exam_hall_layout_grid_column($conn);
    $exam_query = "
        SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, hs.is_auto_start, hs.auto_start_time,
               c.course_name, eh.location, eh.layout_rows, eh.layout_cols, eh.layout_grid,
        (SELECT GROUP_CONCAT(DISTINCT cs.section_code ORDER BY cs.section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = es.course_code AND cs.semester_id = ?) as sections
        FROM exam_session es
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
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

    // Fetch sibling courses in the same hall_sitting (Option A)
    $sibling_sessions = [];
    if (!empty($exam['sitting_id'])) {
        $sib_stmt = mysqli_prepare($conn, "
            SELECT es.session_id, es.course_code, c.course_name, es.status,
                   es.end_time as eff_end_time
            FROM exam_session es
            JOIN course c ON es.course_code = c.course_code
            WHERE es.sitting_id = ?
            ORDER BY es.session_id ASC
        ");
        if ($sib_stmt) {
            mysqli_stmt_bind_param($sib_stmt, "i", $exam['sitting_id']);
            mysqli_stmt_execute($sib_stmt);
            $sib_res = mysqli_stmt_get_result($sib_stmt);
            while ($sr = mysqli_fetch_assoc($sib_res)) {
                $sibling_sessions[] = $sr;
            }
            mysqli_stmt_close($sib_stmt);
        }
    }
    $effective_course_end = $exam['end_time'];

    // --- FETCH ASSIGNED INVIGILATORS (Chief first) ---
    $inv_query = "
        SELECT u.name, COALESCE(si.role, 'Assistant') AS role
        FROM session_invigilator si
        JOIN invigilator i ON si.invigilator_id = i.invigilator_id
        JOIN users u ON i.user_id = u.user_id
        WHERE si.session_id = ?
        ORDER BY CASE WHEN LOWER(COALESCE(si.role, '')) LIKE '%chief%' THEN 0 ELSE 1 END, u.name ASC
    ";
    $inv_stmt = mysqli_prepare($conn, $inv_query);
    mysqli_stmt_bind_param($inv_stmt, "i", $session_id);
    mysqli_stmt_execute($inv_stmt);
    $inv_res = mysqli_stmt_get_result($inv_stmt);
    $invigilators_list = [];
    while($row = mysqli_fetch_assoc($inv_res)){
        $invigilators_list[] = [
            'name' => $row['name'],
            'role' => $row['role'] ?: 'Assistant'
        ];
    }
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

    // 2. Fetch All Cameras & Detect Offline Status + Role Types
    $all_cameras = [];
    $total_cameras = 0;
    $online_cameras = 0;
    $online_attendance_cameras = 0;
    $online_temp_leave_cameras = 0;
    
    $hall_demo_mode = (!empty($exam['exam_hall_id']) && is_hall_demo_mode($exam['exam_hall_id']));
    if (!empty($exam['exam_hall_id'])) {
        ensure_camera_source_type_column($conn);
        $cam_query = "SELECT camera_id, rtsp, COALESCE(source_type, 'rtsp') AS source_type, type, operational_status,
                             TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age_sec
                      FROM camera WHERE exam_hall_id = ?";
        $cam_stmt = mysqli_prepare($conn, $cam_query);
        mysqli_stmt_bind_param($cam_stmt, "i", $exam['exam_hall_id']);
        mysqli_stmt_execute($cam_stmt);
        $cam_result = mysqli_stmt_get_result($cam_stmt);
        while ($c = mysqli_fetch_assoc($cam_result)) {
            $is_hw = (strtolower(trim($c['source_type'] ?? 'rtsp')) === 'hardware' || stripos(trim($c['rtsp'] ?? ''), 'hardware://') === 0);
            $is_online = (strtolower(trim($c['operational_status'] ?? '')) === 'active');
            if ($hall_demo_mode) {
                $is_online = true;
                $c['operational_status'] = 'active';
                $c['is_demo_mp4'] = is_file("/tmp/psm_demo_cam_" . intval($c['camera_id']));
            } elseif ($is_hw) {
                $hb_file = "/tmp/psm_hw_cam_hb_" . intval($c['camera_id']);
                $hb_fresh = is_file($hb_file) && ((time() - @filemtime($hb_file)) <= 15);
                $age_sec = isset($c['age_sec']) && $c['age_sec'] !== null ? intval($c['age_sec']) : 999999;
                $is_online = ($hb_fresh || ($is_online && $age_sec <= 15));
                $c['operational_status'] = $is_online ? 'active' : 'offline';
            }
            $all_cameras[] = $c;
            $total_cameras++;
            if ($is_online) {
                $online_cameras++;
                $ctype = strtolower(trim($c['type'] ?? 'attendance'));
                if ($ctype === 'temp leave') {
                    $online_temp_leave_cameras++;
                } else {
                    $online_attendance_cameras++;
                }
            }
        }
        mysqli_stmt_close($cam_stmt);
    }

    // 2.5 Fetch Hall Alert Devices (ESP32 Sound Buzzers)
    $hall_alert_devices = [];
    $online_alert_devices = 0;
    $all_alert_devices_muted = false;
    if (!empty($exam['exam_hall_id'])) {
        $ad_stmt = mysqli_prepare($conn, "
            SELECT device_id, device_name, operational_status, is_muted, last_seen
            FROM alert_device
            WHERE exam_hall_id = ?
            ORDER BY device_id ASC
        ");
        if ($ad_stmt) {
            mysqli_stmt_bind_param($ad_stmt, "i", $exam['exam_hall_id']);
            mysqli_stmt_execute($ad_stmt);
            $ad_res = mysqli_stmt_get_result($ad_stmt);
            $muted_cnt = 0;
            while ($ad = mysqli_fetch_assoc($ad_res)) {
                $is_fresh = (!empty($ad['last_seen']) && strtotime($ad['last_seen']) >= time() - 35);
                $ad['is_online'] = (strtolower($ad['operational_status'] ?? '') === 'active' && $is_fresh);
                if ($ad['is_online']) $online_alert_devices++;
                if (intval($ad['is_muted'] ?? 0) === 1) $muted_cnt++;
                $hall_alert_devices[] = $ad;
            }
            mysqli_stmt_close($ad_stmt);
            $all_alert_devices_muted = (count($hall_alert_devices) > 0 && $muted_cnt === count($hall_alert_devices));
        }
    }

    // 3. Fetch Students Registered + Grid Positions + Sections (Auto-ensure section_id column)
    ensure_attendance_leave_column($conn);
    ensure_registered_course_section_column($conn);
    $column_check = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    $has_section_col = ($column_check && mysqli_num_rows($column_check) > 0);

    if ($has_section_col) {
        $student_query = "
            SELECT ar.record_id, ar.status, ar.timestamp, ar.leave_time, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number,
                   COALESCE(cs.section_code, (SELECT CASE WHEN COUNT(DISTINCT cs2.section_code) = 1 THEN MIN(cs2.section_code) ELSE NULL END FROM course_section cs2 WHERE cs2.course_code = ? AND (? = 0 OR cs2.semester_id = ?))) as section_code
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
            SELECT ar.record_id, ar.status, ar.timestamp, ar.leave_time, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number,
                   (SELECT CASE WHEN COUNT(DISTINCT cs2.section_code) = 1 THEN MIN(cs2.section_code) ELSE NULL END FROM course_section cs2 WHERE cs2.course_code = ? AND (? = 0 OR cs2.semester_id = ?)) as section_code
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
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        JOIN course c ON es.course_code = c.course_code
        WHERE hs.exam_hall_id = ? AND hs.exam_date = ? 
        AND (hs.start_time < ? AND es.end_time > ?) AND es.session_id != ?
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
        .seat-detail-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            margin-top: 1rem;
        }
        .seat-detail-field {
            padding: 0.65rem 0.75rem;
            border-radius: 0.5rem;
            background: var(--psm-surface-2, rgba(148, 163, 184, 0.08));
            border: 1px solid var(--psm-border, rgba(148, 163, 184, 0.18));
        }
        .seat-detail-field__label {
            margin: 0 0 0.25rem 0;
            font-size: 0.72rem;
            font-weight: 600;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--psm-text-muted);
        }
        .seat-detail-field__value {
            margin: 0;
            font-size: 0.94rem;
            font-weight: 600;
            color: var(--psm-text);
            word-break: break-word;
            line-height: 1.35;
        }
        .sitting-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.6rem;
            padding: 0.85rem 1.1rem;
            margin-bottom: 1.25rem;
            border-radius: 0.75rem;
            background: var(--psm-surface-2, rgba(148, 163, 184, 0.08));
            border: 1px solid var(--psm-border);
        }
        .sitting-bar__label {
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--psm-text-muted);
            margin-right: 0.25rem;
        }
        .sitting-course-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.4rem 0.85rem;
            border-radius: 9999px;
            border: 1px solid var(--psm-border-strong);
            background: var(--psm-surface);
            color: var(--psm-text);
            font-size: 0.84rem;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.15s ease;
        }
        .sitting-course-chip:hover {
            border-color: var(--psm-primary);
            color: var(--psm-primary);
        }
        .sitting-course-chip.active {
            border-color: var(--psm-primary);
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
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

        /* Enhanced Invigilator Header Bar */
        .session-inv-bar {
            display: flex;
            align-items: flex-start;
            gap: 0.6rem;
            margin-top: 0.65rem;
            padding-top: 0.65rem;
            border-top: 1px dashed var(--psm-border);
            flex-wrap: wrap;
        }
        .session-inv-bar__label {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--psm-text-muted);
            padding-top: 0.25rem;
            flex-shrink: 0;
        }
        .session-inv-bar__chips {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
            align-items: center;
        }
        .inv-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.22rem 0.68rem;
            border-radius: 9999px;
            font-size: 0.8rem;
            font-weight: 500;
            background: var(--psm-surface-2);
            color: var(--psm-text);
            border: 1px solid var(--psm-border);
        }
        .inv-chip--chief {
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border-color: var(--psm-primary-ring);
            font-weight: 600;
        }
        .inv-chip__role {
            font-size: 0.66rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            padding: 0.06rem 0.42rem;
            border-radius: 9999px;
            background: var(--psm-surface-3);
            color: var(--psm-text-muted);
        }
        .inv-chip--chief .inv-chip__role {
            background: var(--psm-primary);
            color: #ffffff;
        }
        .inv-chip--empty {
            color: var(--psm-text-muted);
            font-style: italic;
            border-style: dashed;
        }

        /* Official UTHM Architectural Live Seat Map Styles */
        @keyframes psmSeatPulse {
            0%, 100% { box-shadow: 0 0 0 3px #f59e0b, 0 0 14px rgba(245, 158, 11, 0.85); transform: scale(1.14); }
            50% { box-shadow: 0 0 0 5px #fbbf24, 0 0 22px rgba(245, 158, 11, 0.95); transform: scale(1.22); }
        }
        .psm-seat--search-match {
            position: relative !important;
            z-index: 8 !important;
            border: 2px solid #d97706 !important;
            animation: psmSeatPulse 1.1s ease-in-out infinite !important;
        }
        .psm-seat--search-dim {
            opacity: 0.28 !important;
            transition: opacity 0.18s ease;
        }
        .hall-landmark-stack {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            margin: 0.5rem 0;
        }
        .hall-landmark-bar {
            background: #1e293b;
            color: #f8fafc;
            text-align: center;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            padding: 0.35rem 0.75rem;
            border-radius: 0.4rem;
            text-transform: uppercase;
        }
        .hall-landmark-bar--desk {
            background: var(--psm-warning-soft);
            color: var(--psm-warning-text);
            border: 1px solid var(--psm-warning-border);
        }
        .hall-door-strip {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.45rem;
            margin: 0.4rem 0 0.6rem 0;
        }
        .hall-door-pill {
            font-size: 0.68rem;
            font-weight: 700;
            padding: 0.18rem 0.6rem;
            border-radius: 9999px;
            background: var(--psm-surface-2);
            color: var(--psm-text-muted);
            border: 1px dashed var(--psm-border-strong);
        }
        .psm-seat-grid--arch {
            display: grid;
            gap: 3px;
            width: max-content;
            margin-inline: auto;
        }
        .psm-seat-grid--arch .psm-seat {
            width: 30px;
            height: 30px;
            font-size: 0.68rem;
        }
        .psm-seat-cell--aisle { width: 18px; height: 30px; }
        .psm-seat-cell--void { width: 30px; height: 30px; }
        .psm-seat-cell--non-seat {
            width: 30px;
            height: 30px;
            border-radius: 0.35rem;
            background: var(--psm-surface-3);
            border: 1px dashed var(--psm-border-strong);
            opacity: 0.55;
        }
        .psm-seat-cell--pillar {
            width: 30px;
            height: 30px;
            border-radius: 9999px;
            background: var(--psm-surface-3);
            border: 2px solid var(--psm-border-strong);
            color: var(--psm-text-muted);
            font-size: 0.62rem;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .psm-seat-cell--room {
            width: 30px;
            height: 30px;
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            color: var(--psm-text-muted);
            font-size: 0.56rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            white-space: nowrap;
            overflow: visible;
            z-index: 1;
        }
        /* Seat details panel follows the page while a large hall map is scrolled */
        #seatMapTab .psm-seat-map__side {
            position: sticky;
            top: 80px;
            align-self: flex-start;
            max-height: calc(100vh - 96px);
            overflow-y: auto;
        }
        @media (max-width: 860px) {
            #seatMapTab .psm-seat-map__side { position: static; max-height: none; }
        }
        #liveSeatGridWrap { overflow-x: auto; padding-bottom: 0.5rem; }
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
                            <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($exam['start_time']))) ?> - <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($effective_course_end))) ?>
                        </span>
                        <span class="psm-u-row">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                            <?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?>
                        </span>
                    </div>
                    <div class="session-inv-bar" title="Assigned Invigilators">
                        <span class="session-inv-bar__label">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                            Invigilators (<?= count($invigilators_list) ?>):
                        </span>
                        <div class="session-inv-bar__chips">
                            <?php if (count($invigilators_list) > 0): ?>
                                <?php foreach ($invigilators_list as $inv_item):
                                    $is_chief = stripos($inv_item['role'], 'chief') !== false;
                                ?>
                                    <span class="inv-chip <?= $is_chief ? 'inv-chip--chief' : '' ?>">
                                        <span><?= htmlspecialchars($inv_item['name']) ?></span>
                                        <span class="inv-chip__role"><?= htmlspecialchars($inv_item['role']) ?></span>
                                    </span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="inv-chip inv-chip--empty">No Invigilators Assigned</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                </div>
            </div>

            <!-- 2. Automation Settings -->
            <?php if (count($sibling_sessions) > 1): ?>
                <div class="sitting-bar">
                    <span class="sitting-bar__label">Shared Hall Sitting (<?= htmlspecialchars($exam['location'] ?? 'Hall') ?>):</span>
                    <?php foreach ($sibling_sessions as $sib): ?>
                        <?php $is_cur_sib = (intval($sib['session_id']) === $session_id); ?>
                        <a href="view-exam-session.php?id=<?= $sib['session_id'] ?>" class="sitting-course-chip <?= $is_cur_sib ? 'active' : '' ?>">
                            <span><?= htmlspecialchars($sib['course_code']) ?></span>
                            <span style="font-size: 0.74rem; opacity: 0.8;">Ends <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($sib['eff_end_time']))) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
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
                <?php if (!empty($flash_error)): ?>
                    <div class="psm-alert psm-alert--danger" role="alert" style="margin-bottom: 1rem;">
                        <?= htmlspecialchars($flash_error) ?>
                    </div>
                <?php endif; ?>
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 0.75rem;">
                    <h3 class="psm-panel__title" style="margin: 0;">Live Exam Monitor</h3>
                    <div style="display: inline-flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                        <?php if (!empty($exam['exam_hall_id'])): ?>
                            <?php $cams_ready = ($online_attendance_cameras >= 1 && $online_temp_leave_cameras >= 1); ?>
                            <span id="hallCamSummaryBadge" class="psm-badge <?= $cams_ready ? 'psm-badge--success' : ($online_cameras > 0 ? 'psm-badge--warning' : 'psm-badge--danger') ?>">
                                Hall Cameras: <?= $online_cameras ?>/<?= $total_cameras ?> Online (Att: <?= $online_attendance_cameras ?>, Temp: <?= $online_temp_leave_cameras ?>)
                            </span>
                            <button type="button" id="btnToggleCamDrawer"
                                    class="psm-btn psm-btn--sm psm-btn--ghost"
                                    onclick="toggleHallCameraDrawer()">
                                View Cameras
                            </button>
                            <button type="button" id="btnRefreshCamStatus"
                                    class="psm-btn psm-btn--sm psm-btn--ghost-brand"
                                    onclick="refreshHallCameraStatus(<?= intval($exam['exam_hall_id']) ?>, this)">
                                Check Status
                            </button>
                            <button type="button" id="btnToggleDemoMode"
                                    class="psm-btn psm-btn--sm <?= $hall_demo_mode ? 'psm-btn--primary' : 'psm-btn--ghost' ?>"
                                    data-enabled="<?= $hall_demo_mode ? '1' : '0' ?>"
                                    onclick="toggleHallDemoMode(<?= intval($exam['exam_hall_id']) ?>, this)">
                                Demo Mode: <?= $hall_demo_mode ? 'ON' : 'OFF' ?>
                            </button>
                            <button type="button" id="btnToggleDemoVideo"
                                    class="psm-btn psm-btn--sm psm-btn--ghost"
                                    style="<?= $hall_demo_mode ? '' : 'display: none;' ?>"
                                    onclick="toggleDemoVideoDrawer()">
                                Demo Video (MP4)
                            </button>
                        <?php endif; ?>
                        <?php if (count($hall_alert_devices) > 0): ?>
                            <span id="hallBuzzerStatusBadge" class="psm-badge <?= $online_alert_devices > 0 ? 'psm-badge--success' : 'psm-badge--subtle' ?>">
                                Hall Buzzer: <?= $online_alert_devices > 0 ? ($online_alert_devices . ' Online') : 'Offline' ?>
                            </span>
                            <button type="button" id="btnHallBuzzerMute"
                                    class="psm-btn psm-btn--sm <?= $all_alert_devices_muted ? 'psm-btn--ghost-danger' : 'psm-btn--ghost' ?>"
                                    data-muted="<?= $all_alert_devices_muted ? '1' : '0' ?>"
                                    onclick="toggleHallBuzzerMute(<?= intval($exam['exam_hall_id']) ?>, this)">
                                <?= $all_alert_devices_muted ? 'Unmute Buzzer' : 'Mute Buzzer' ?>
                            </button>
                            <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost-success"
                                    onclick="testHallBuzzer(<?= intval($exam['exam_hall_id']) ?>, this)">
                                Test Sound
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($exam['exam_hall_id'])): ?>
                <div id="hallCameraStatusDrawer" style="display: none; background: var(--psm-surface); border: 1px solid var(--psm-border); border-radius: 0.65rem; padding: 0.85rem 1rem; margin-bottom: 0.85rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.6rem; flex-wrap: wrap; gap: 0.5rem;">
                        <strong style="font-size: 0.88rem; color: var(--psm-text);">Assigned Hall Cameras (<?= htmlspecialchars($exam['location'] ?? 'Hall') ?>)</strong>
                        <span style="font-size: 0.78rem; color: var(--psm-text-muted);">Requires at least 1 Attendance &amp; 1 Temp Leave camera online to start</span>
                    </div>
                    <div id="hallCameraStatusList" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 0.6rem;">
                        <?php if (count($all_cameras) === 0): ?>
                            <div style="font-size: 0.85rem; color: var(--psm-text-muted);">No cameras assigned to this exam hall.</div>
                        <?php else: ?>
                            <?php foreach ($all_cameras as $c_item):
                                $c_online = (strtolower(trim($c_item['operational_status'] ?? '')) === 'active');
                                $c_role = (strtolower(trim($c_item['type'] ?? 'attendance')) === 'temp leave') ? 'Temp Leave' : 'Attendance';
                                $c_src = (strtolower(trim($c_item['source_type'] ?? 'rtsp')) === 'hardware' || stripos(trim($c_item['rtsp'] ?? ''), 'hardware://') === 0) ? 'Hardware' : 'RTSP';
                            ?>
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.55rem 0.75rem; border: 1px solid var(--psm-border); border-radius: 0.5rem; background: var(--psm-surface-2);">
                                <div>
                                    <div style="font-weight: 700; font-size: 0.85rem; color: var(--psm-text);">CAM-<?= intval($c_item['camera_id']) ?></div>
                                    <div style="font-size: 0.75rem; color: var(--psm-text-muted);"><?= $c_role ?> &bull; <?= $c_src ?></div>
                                </div>
                                <span class="psm-badge <?= $c_online ? 'psm-badge--success' : 'psm-badge--danger' ?>">
                                    <?= $c_online ? 'Online' : 'Offline' ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <!-- Temporary Demo MP4 Override Drawer -->
                <div id="demoVideoDrawer" style="display: none; background: var(--psm-surface); border: 1px dashed var(--psm-primary-ring); border-radius: 0.65rem; padding: 0.9rem 1rem; margin-bottom: 0.85rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.6rem; flex-wrap: wrap; gap: 0.5rem;">
                        <strong style="font-size: 0.88rem; color: var(--psm-primary);">Temporary Demo Mode &mdash; Replace Camera Stream with MP4</strong>
                        <span style="font-size: 0.76rem; color: var(--psm-text-muted);">Loops MP4 through the live AI engine (attendance, alerts &amp; ESP32 hall buzzer all work normally)</span>
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1.2fr auto; gap: 0.6rem; align-items: end;">
                        <div>
                            <label style="display: block; font-size: 0.74rem; font-weight: 600; color: var(--psm-text-muted); margin-bottom: 0.25rem;">Target Hall Camera</label>
                            <select id="demoCamSelect" class="psm-select" style="height: 36px;">
                                <?php foreach ($all_cameras as $dc):
                                    $dc_role = (strtolower(trim($dc['type'] ?? 'attendance')) === 'temp leave') ? 'Temp Leave' : 'Attendance';
                                ?>
                                    <option value="<?= intval($dc['camera_id']) ?>">CAM-<?= intval($dc['camera_id']) ?> (<?= $dc_role ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="display: block; font-size: 0.74rem; font-weight: 600; color: var(--psm-text-muted); margin-bottom: 0.25rem;">Select MP4 Video</label>
                            <select id="demoMp4Select" class="psm-select" style="height: 36px;">
                                <option value="">Loading videos...</option>
                            </select>
                        </div>
                        <button type="button" class="psm-btn psm-btn--sm psm-btn--primary" style="height: 36px;" onclick="activateDemoVideo(this)">
                            Activate Demo MP4
                        </button>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.5rem; margin-top: 0.6rem; flex-wrap: wrap;">
                        <input type="file" id="demoMp4Upload" accept=".mp4,video/mp4" class="psm-input" style="max-width: 280px; padding: 0.3rem; font-size: 0.8rem;">
                        <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost" onclick="uploadDemoMp4(this)">Upload New MP4</button>
                        <div id="demoActiveOverrides" style="display: flex; gap: 0.4rem; flex-wrap: wrap; margin-left: auto;"></div>
                    </div>
                </div>
                <?php endif; ?>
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
                                <?php $cam_type_lbl = (strtolower(trim($cam['type'] ?? 'attendance')) === 'temp leave') ? 'Temp Leave' : 'Attendance'; ?>
                                <?php if (strtolower($cam['operational_status']) === 'active'): ?>
                                    <div class="psm-camera">
                                        <span class="psm-camera__badge psm-badge psm-badge--solid">
                                            CAM-<?= htmlspecialchars($cam['camera_id']) ?> &bull; <?= $cam_type_lbl ?>
                                            <?php if (!empty($cam['is_demo_mp4'])): ?>
                                                &bull; Demo MP4
                                            <?php endif; ?>
                                        </span>
                                        <?php if (!empty($cam['is_demo_mp4'])): ?>
                                            <div style="position: absolute; top: 0.65rem; right: 0.65rem; z-index: 4; display: inline-flex; gap: 0.35rem;">
                                                <button type="button"
                                                        onclick="controlDemoVideo(<?= intval($cam['camera_id']) ?>, 'play', this)"
                                                        title="Play demo video"
                                                        style="padding: 0.25rem 0.6rem; border-radius: 9999px; border: 1px solid rgba(16,185,129,0.6); background: rgba(6, 78, 59, 0.88); color: #ffffff; font-size: 0.74rem; font-weight: 700; cursor: pointer;">
                                                    &#9654; Play
                                                </button>
                                                <button type="button"
                                                        onclick="controlDemoVideo(<?= intval($cam['camera_id']) ?>, 'pause', this)"
                                                        title="Pause demo video"
                                                        style="padding: 0.25rem 0.55rem; border-radius: 9999px; border: 1px solid rgba(255,255,255,0.35); background: rgba(15, 23, 42, 0.8); color: #ffffff; font-size: 0.74rem; font-weight: 700; cursor: pointer;">
                                                    &#10074;&#10074; Pause
                                                </button>
                                                <button type="button"
                                                        onclick="controlDemoVideo(<?= intval($cam['camera_id']) ?>, 'replay', this)"
                                                        title="Replay demo video from start"
                                                        style="padding: 0.25rem 0.6rem; border-radius: 9999px; border: 1px solid rgba(99,102,241,0.6); background: rgba(30, 27, 75, 0.88); color: #ffffff; font-size: 0.74rem; font-weight: 700; cursor: pointer;">
                                                    &#8635; Replay
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                        <img class="psm-camera__feed" src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>&mode=snapshot" data-stream-src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>&mode=snapshot" alt="Camera Stream" onerror="this.onerror=null; this.src='img/placeholder.jpg';">
                                    </div>
                                <?php else: ?>
                                    <div class="psm-camera psm-camera--offline">
                                        <span class="psm-camera__badge psm-badge psm-badge--solid">CAM-<?= htmlspecialchars($cam['camera_id']) ?> &bull; <?= $cam_type_lbl ?></span>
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
                                <form action="update-session.php" method="POST" onsubmit="return confirmStart(this, <?= $total_cameras ?>, <?= $online_cameras ?>, <?= $online_attendance_cameras ?>, <?= $online_temp_leave_cameras ?>, <?= $is_date_passed ? 'true' : 'false' ?>);">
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

                        <!-- End Button(s) -->
                        <div style="display: flex; gap: 0.6rem; align-items: center; flex-wrap: wrap;">
                            <?php if (count($sibling_sessions) > 1 && (strtolower($exam['status']) === 'active' || strtolower($exam['status']) === 'paused')): ?>
                                <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'End only <?= htmlspecialchars($exam['course_code'], ENT_QUOTES) ?>?',message:'End only <?= htmlspecialchars($exam['course_code'], ENT_QUOTES) ?> and generate its report? Other courses in this hall sitting will continue running.',confirmText:'End this course',tone:'warning',submit:this})">
                                    <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                    <input type="hidden" name="action" value="end">
                                    <input type="hidden" name="scope" value="course">
                                    <button type="submit" class="psm-btn psm-btn--lg psm-btn--ghost">
                                        End <?= htmlspecialchars($exam['course_code']) ?> Only
                                    </button>
                                </form>
                            <?php endif; ?>
                            <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'<?= count($sibling_sessions) > 1 ? 'End entire hall sitting?' : 'End this exam session?' ?>',message:'<?= count($sibling_sessions) > 1 ? 'Are you sure you want to end all active courses in this shared hall sitting? The camera feed will be terminated immediately.' : 'Are you sure you want to end this exam session? The camera feed will be terminated immediately.' ?>',confirmText:'<?= count($sibling_sessions) > 1 ? 'End sitting' : 'End session' ?>',tone:'danger',submit:this})">
                                <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                <input type="hidden" name="action" value="end">
                                <?php if (strtolower($exam['status']) === 'active' || strtolower($exam['status']) === 'paused'): ?>
                                    <button type="submit" class="psm-btn psm-btn--lg psm-btn--ghost-danger">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                        <?= count($sibling_sessions) > 1 ? 'End Sitting' : 'End Session' ?>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="psm-btn psm-btn--lg psm-btn--ghost-danger" disabled>
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                        <?= count($sibling_sessions) > 1 ? 'End Sitting' : 'End Session' ?>
                                    </button>
                                <?php endif; ?>
                            </form>
                        </div>

                    </div>

                    <!-- Camera Validation Logic -->
                    <script>
                        let liveCamCounts = {
                            total: <?= intval($total_cameras) ?>,
                            online: <?= intval($online_cameras) ?>,
                            att: <?= intval($online_attendance_cameras) ?>,
                            temp: <?= intval($online_temp_leave_cameras) ?>,
                            hasDemo: <?= $hall_demo_mode ? 'true' : 'false' ?>
                        };

                        async function toggleHallDemoMode(hallId, btn) {
                            const nextEnabled = btn.getAttribute('data-enabled') !== '1';
                            btn.disabled = true;
                            try {
                                const res = await fetch('api/api-demo-video.php?action=toggle_mode', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ hall_id: hallId, enabled: nextEnabled ? 1 : 0 })
                                });
                                const data = await res.json();
                                if (data.ok) {
                                    btn.setAttribute('data-enabled', data.demo_mode ? '1' : '0');
                                    btn.textContent = 'Demo Mode: ' + (data.demo_mode ? 'ON' : 'OFF');
                                    btn.className = 'psm-btn psm-btn--sm ' + (data.demo_mode ? 'psm-btn--primary' : 'psm-btn--ghost');
                                    const vidBtn = document.getElementById('btnToggleDemoVideo');
                                    const drawer = document.getElementById('demoVideoDrawer');
                                    if (vidBtn) vidBtn.style.display = data.demo_mode ? '' : 'none';
                                    if (drawer) drawer.style.display = data.demo_mode ? 'block' : 'none';
                                    if (data.demo_mode) {
                                        await loadDemoVideos();
                                    }
                                    refreshHallCameraStatus(hallId);
                                } else {
                                    PSM.alert(data.error || 'Failed to toggle Demo Mode.');
                                }
                            } catch (e) {
                                PSM.alert('Network error toggling Demo Mode.');
                            } finally {
                                btn.disabled = false;
                            }
                        }

                        function toggleDemoVideoDrawer() {
                            const drawer = document.getElementById('demoVideoDrawer');
                            if (!drawer) return;
                            const isOpen = drawer.style.display !== 'none';
                            drawer.style.display = isOpen ? 'none' : 'block';
                            if (!isOpen) loadDemoVideos();
                        }

                        async function loadDemoVideos(selectFilename = null) {
                            const sel = document.getElementById('demoMp4Select');
                            const box = document.getElementById('demoActiveOverrides');
                            try {
                                const res = await fetch('api/api-demo-video.php?action=list');
                                const data = await res.json();
                                if (!data.ok) return;
                                if (sel) {
                                    const vids = data.videos || [];
                                    sel.innerHTML = vids.length
                                        ? vids.map(v => `<option value="${v.filename}" ${selectFilename === v.filename ? 'selected' : ''}>${v.filename} (${v.size_mb} MB)</option>`).join('')
                                        : '<option value="">-- Upload an .mp4 video below --</option>';
                                }
                                if (box) {
                                    const ovs = data.overrides || {};
                                    const entries = Object.entries(ovs);
                                    if (!entries.length) {
                                        box.innerHTML = '<span style="font-size: 0.76rem; color: var(--psm-text-muted);">No demo overrides active</span>';
                                    } else {
                                        box.innerHTML = entries.map(([cid, fname]) => `
                                            <span class="psm-badge psm-badge--brand" style="display: inline-flex; align-items: center; gap: 0.35rem;">
                                                CAM-${cid}: ${fname}
                                                <button type="button" onclick="controlDemoVideo(${cid}, 'play', this)" style="border: none; background: rgba(16,185,129,0.28); color: inherit; font-weight: 700; cursor: pointer; padding: 1px 6px; border-radius: 4px; font-size: 0.72rem;" title="Play">&#9654; Play</button>
                                                <button type="button" onclick="controlDemoVideo(${cid}, 'replay', this)" style="border: none; background: rgba(255,255,255,0.22); color: inherit; font-weight: 700; cursor: pointer; padding: 1px 6px; border-radius: 4px; font-size: 0.72rem;" title="Replay from start">&#8635; Replay</button>
                                                <button type="button" onclick="clearDemoVideo(${cid})" style="border: none; background: transparent; color: inherit; font-weight: 700; cursor: pointer; padding: 0 2px;" title="Restore Live Camera">&times;</button>
                                            </span>
                                        `).join('');
                                    }
                                }
                            } catch (e) {}
                        }

                        async function uploadDemoMp4(btn) {
                            const inp = document.getElementById('demoMp4Upload');
                            if (!inp || !inp.files || !inp.files[0]) {
                                PSM.alert('Please choose an .mp4 file first.');
                                return;
                            }
                            btn.disabled = true;
                            btn.textContent = 'Uploading...';
                            try {
                                const fd = new FormData();
                                fd.append('action', 'upload');
                                fd.append('video_file', inp.files[0]);
                                const res = await fetch('api/api-demo-video.php?action=upload', { method: 'POST', body: fd });
                                const rawText = await res.text();
                                let data = null;
                                try { data = JSON.parse(rawText); } catch (parseErr) {
                                    PSM.alert('Server returned an unexpected response while uploading (file may exceed 50MB PHP upload limit).');
                                    return;
                                }
                                if (data.ok) {
                                    inp.value = '';
                                    await loadDemoVideos(data.filename);
                                    PSM.alert(`Uploaded "${data.filename}" successfully.`);
                                } else {
                                    PSM.alert(data.error || 'Upload failed.');
                                }
                            } catch (e) {
                                PSM.alert('Upload error: ' + e.message);
                            } finally {
                                btn.disabled = false;
                                btn.textContent = 'Upload New MP4';
                            }
                        }

                        async function activateDemoVideo(btn) {
                            const camId = parseInt(document.getElementById('demoCamSelect')?.value || '0', 10);
                            const vFile = document.getElementById('demoMp4Select')?.value || '';
                            if (!camId || !vFile) {
                                PSM.alert('Please select both a target camera and an .mp4 video.');
                                return;
                            }
                            btn.disabled = true;
                            btn.textContent = 'Activating...';
                            try {
                                const res = await fetch('api/api-demo-video.php?action=set', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ cam_id: camId, video_file: vFile })
                                });
                                const data = await res.json();
                                if (data.ok) {
                                    await loadDemoVideos(vFile);
                                    refreshHallCameraStatus(<?= intval($exam['exam_hall_id'] ?? 0) ?>);
                                    PSM.alert(`Demo MP4 "${vFile}" is now streaming on CAM-${camId}! Attendance, alerts, and Hall Buzzer will respond live.`);
                                } else {
                                    PSM.alert(data.error || 'Failed to activate demo video.');
                                }
                            } catch (e) {
                                PSM.alert('Network error: ' + e.message);
                            } finally {
                                btn.disabled = false;
                                btn.textContent = 'Activate Demo MP4';
                            }
                        }

                        async function controlDemoVideo(camId, action, btn) {
                            if (btn) btn.disabled = true;
                            try {
                                const res = await fetch(`api/api-demo-video.php?action=${encodeURIComponent(action)}`, {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ cam_id: camId })
                                });
                                const data = await res.json();
                                if (!data.ok) {
                                    PSM.alert(data.error || `Could not ${action} demo video.`);
                                }
                            } catch (e) {
                                PSM.alert(`Network error while sending ${action} command.`);
                            } finally {
                                if (btn) btn.disabled = false;
                            }
                        }

                        async function clearDemoVideo(camId) {
                            try {
                                const res = await fetch('api/api-demo-video.php?action=clear', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({ cam_id: camId })
                                });
                                const data = await res.json();
                                if (data.ok) {
                                    await loadDemoVideos();
                                    refreshHallCameraStatus(<?= intval($exam['exam_hall_id'] ?? 0) ?>);
                                }
                            } catch (e) {}
                        }

                        function toggleHallCameraDrawer() {
                            const drawer = document.getElementById('hallCameraStatusDrawer');
                            const btn = document.getElementById('btnToggleCamDrawer');
                            if (!drawer) return;
                            const isOpen = drawer.style.display !== 'none';
                            drawer.style.display = isOpen ? 'none' : 'block';
                            if (btn) btn.textContent = isOpen ? 'View Cameras' : 'Hide Cameras';
                        }

                        function refreshHallCameraStatus(hallId, btn) {
                            if (btn) {
                                btn.disabled = true;
                                btn.textContent = 'Checking...';
                            }
                            fetch(`api/api-hall-camera-status.php?hall_id=${encodeURIComponent(hallId)}&ping=1`)
                                .then(r => r.json())
                                .then(res => {
                                    if (res.status !== 'success') return;
                                    liveCamCounts = {
                                        total: res.total,
                                        online: res.online_total,
                                        att: res.online_attendance,
                                        temp: res.online_temp_leave,
                                        hasDemo: !!res.has_demo_cam
                                    };
                                    const badge = document.getElementById('hallCamSummaryBadge');
                                    if (badge) {
                                        const ready = (res.online_attendance >= 1 && res.online_temp_leave >= 1);
                                        badge.className = 'psm-badge ' + (ready ? 'psm-badge--success' : (res.online_total > 0 ? 'psm-badge--warning' : 'psm-badge--danger'));
                                        badge.textContent = `Hall Cameras: ${res.online_total}/${res.total} Online (Att: ${res.online_attendance}, Temp: ${res.online_temp_leave})`;
                                    }
                                    const list = document.getElementById('hallCameraStatusList');
                                    if (list) {
                                        if (!res.cameras || res.cameras.length === 0) {
                                            list.innerHTML = '<div style="font-size: 0.85rem; color: var(--psm-text-muted);">No cameras assigned to this exam hall.</div>';
                                        } else {
                                            list.innerHTML = res.cameras.map(c => `
                                                <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.55rem 0.75rem; border: 1px solid var(--psm-border); border-radius: 0.5rem; background: var(--psm-surface-2);">
                                                    <div>
                                                        <div style="font-weight: 700; font-size: 0.85rem; color: var(--psm-text);">CAM-${c.camera_id}</div>
                                                        <div style="font-size: 0.75rem; color: var(--psm-text-muted);">${c.role} &bull; ${c.source_type}</div>
                                                    </div>
                                                    <span class="psm-badge ${c.is_online ? 'psm-badge--success' : 'psm-badge--danger'}">${c.status}</span>
                                                </div>
                                            `).join('');
                                        }
                                    }
                                    const drawer = document.getElementById('hallCameraStatusDrawer');
                                    const toggleBtn = document.getElementById('btnToggleCamDrawer');
                                    if (drawer && drawer.style.display === 'none') {
                                        drawer.style.display = 'block';
                                        if (toggleBtn) toggleBtn.textContent = 'Hide Cameras';
                                    }
                                })
                                .catch(() => PSM.alert('Failed to check camera status.'))
                                .finally(() => {
                                    if (btn) {
                                        btn.disabled = false;
                                        btn.textContent = 'Check Status';
                                    }
                                });
                        }

                        function toggleHallBuzzerMute(hallId, btn) {
                            const nextMute = btn.getAttribute('data-muted') === '1' ? 0 : 1;
                            btn.disabled = true;
                            fetch('api/api-alert-device.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action: 'toggle_mute', hall_id: hallId, is_muted: nextMute })
                            })
                            .then(r => r.json())
                            .then(res => {
                                if (res.status === 'success') {
                                    btn.setAttribute('data-muted', res.is_muted ? '1' : '0');
                                    btn.textContent = res.is_muted ? 'Unmute Buzzer' : 'Mute Buzzer';
                                    btn.className = 'psm-btn psm-btn--sm ' + (res.is_muted ? 'psm-btn--ghost-danger' : 'psm-btn--ghost');
                                }
                            })
                            .finally(() => { btn.disabled = false; });
                        }

                        function testHallBuzzer(hallId, btn) {
                            btn.disabled = true;
                            fetch('api/api-alert-device.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action: 'test', hall_id: hallId, type: 'test' })
                            })
                            .then(r => r.json())
                            .then(res => {
                                PSM.alert(res.message || 'Done');
                                syncHallBuzzerStatus(hallId);
                            })
                            .catch(() => PSM.alert('Failed to reach server.'))
                            .finally(() => { btn.disabled = false; });
                        }

                        function syncHallBuzzerStatus(hallId) {
                            const badge = document.getElementById('hallBuzzerStatusBadge');
                            if (!badge || !hallId) return;
                            fetch(`api/api-alert-device.php?action=status&hall_id=${encodeURIComponent(hallId)}`, { cache: 'no-store' })
                                .then(r => r.json())
                                .then(res => {
                                    if (!res || res.status !== 'success' || !Array.isArray(res.data)) return;
                                    const devices = res.data;
                                    const onlineCount = devices.filter(d => d.operational_status === 'active').length;
                                    const allMuted = devices.length > 0 && devices.every(d => Boolean(d.is_muted));
                                    badge.textContent = onlineCount > 0 ? `Hall Buzzer: ${onlineCount} Online` : 'Hall Buzzer: Offline';
                                    badge.className = 'psm-badge ' + (onlineCount > 0 ? 'psm-badge--success' : 'psm-badge--subtle');
                                    const muteBtn = document.getElementById('btnHallBuzzerMute');
                                    if (muteBtn) {
                                        muteBtn.setAttribute('data-muted', allMuted ? '1' : '0');
                                        muteBtn.textContent = allMuted ? 'Unmute Buzzer' : 'Mute Buzzer';
                                        muteBtn.className = 'psm-btn psm-btn--sm ' + (allMuted ? 'psm-btn--ghost-danger' : 'psm-btn--ghost');
                                    }
                                })
                                .catch(() => {});
                        }

                        <?php if (!empty($exam['exam_hall_id']) && count($hall_alert_devices) > 0): ?>
                        setInterval(() => {
                            if (!document.hidden) syncHallBuzzerStatus(<?= intval($exam['exam_hall_id']) ?>);
                        }, 10000);
                        <?php endif; ?>

                        function confirmStart(form, totalCameras, onlineCameras, onlineAttendanceCams, onlineTempLeaveCams, isDatePassed) {
                            totalCameras = liveCamCounts.total;
                            onlineCameras = liveCamCounts.online;
                            onlineAttendanceCams = liveCamCounts.att;
                            onlineTempLeaveCams = liveCamCounts.temp;
                            if (liveCamCounts.hasDemo) {
                                // Demo MP4 mode is active — allow starting immediately so the MP4 plays when the session starts
                                totalCameras = Math.max(totalCameras, 2);
                                onlineCameras = Math.max(onlineCameras, 2);
                                onlineAttendanceCams = Math.max(onlineAttendanceCams, 1);
                                onlineTempLeaveCams = Math.max(onlineTempLeaveCams, 1);
                            }
                            if (isDatePassed) {
                                PSM.alert("Cannot start exam session: The scheduled date or time for this exam has already passed.");
                                return false; // Blocks the form submission
                            }
                            if (onlineCameras < 2 || onlineAttendanceCams < 1 || onlineTempLeaveCams < 1) {
                            // if (onlineCameras < 1) {
                                PSM.alert(
                                    "Cannot start exam session: At least 2 active cameras are required in this exam hall (minimum 1 'Attendance' camera and 1 'Temp Leave' camera).\n\n" +
                                    "Currently online: " + onlineAttendanceCams + " Attendance camera(s), " + onlineTempLeaveCams + " Temp Leave camera(s)."
                                );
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
                    <span class="psm-stat__label">On Temporary Leave</span>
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
                    Temporary Leave
                    <span id="tabShortLeaveBadge" class="psm-badge psm-badge--warning" style="display: none; margin-left: 0.4rem; padding: 2px 7px; font-size: 0.72rem; border-radius: 9999px;">0</span>
                </button>
            </div>

            <!-- TAB 1: LIVE SEAT MAP -->
            <div id="seatMapTab" class="session-tab-content">
                <div class="psm-seat-map">
                    <div class="psm-seat-map__main" id="liveSeatMapContainer">
                        <!-- Live Seat Map Student Search -->
                        <div style="display: flex; align-items: center; gap: 0.6rem; flex-wrap: wrap; margin-bottom: 0.75rem;">
                            <div class="psm-search" style="min-width: 240px; max-width: 380px; flex: 1; margin: 0;">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input type="text" id="seatMapSearchInput" class="psm-input" placeholder="Search student name, matric ID, or seat #&hellip;" oninput="filterLiveSeatMap(false)" onkeydown="if(event.key==='Enter'){event.preventDefault(); filterLiveSeatMap(true);}">
                            </div>
                            <span id="seatMapSearchStatus" style="font-size: 0.8rem; font-weight: 600; color: var(--psm-text-muted);"></span>
                            <button type="button" id="btnClearSeatSearch" class="psm-btn psm-btn--sm psm-btn--ghost" style="display: none;" onclick="clearLiveSeatMapSearch()">Clear</button>
                            <button type="button" id="btnSeatMapFit" class="psm-btn psm-btn--sm psm-btn--ghost" style="margin-left: auto;" onclick="toggleLiveSeatMapFit()" title="Scale the seat map so the whole hall fits on the screen">Fit to screen</button>
                        </div>

                        <!-- Color Legend -->
                        <div class="psm-seat-map__legend">
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--present"></span> Verified</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--absent"></span> Absent</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch psm-seat-map__swatch--other"></span> Other Session</span>
                            <span class="psm-seat-map__key"><span class="psm-seat-map__swatch"></span> Empty</span>
                        </div>

                        <?php
                            $hall_layout = psm_build_hall_layout($exam['location'] ?? '', $exam['layout_rows'] ?? 10, $exam['layout_cols'] ?? 15, $exam['layout_grid'] ?? null);
                            $is_arch_layout = true;
                            $rows = $hall_layout['rows'];
                            $cols = $hall_layout['cols'];

                            // Also build seat_number lookup so existing sessions map cleanly onto official UTHM seat numbers
                            $seat_num_map = [];
                            foreach ($grid_map as $g_st) {
                                if (!empty($g_st['seat_number'])) {
                                    $seat_num_map[(string)$g_st['seat_number']] = $g_st;
                                }
                            }
                        ?>

                        <?php if (!empty($hall_layout['top_landmarks'])): ?>
                            <div class="hall-landmark-stack">
                                <?php foreach ($hall_layout['top_landmarks'] as $lm): ?>
                                    <div class="hall-landmark-bar <?= stripos($lm, 'MEJA') !== false ? 'hall-landmark-bar--desk' : '' ?>"><?= htmlspecialchars($lm) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php
                            $side_doors = array_merge($hall_layout['left_doors'] ?? [], $hall_layout['right_doors'] ?? []);
                            if (!empty($side_doors)):
                        ?>
                            <div class="hall-door-strip">
                                <?php foreach ($side_doors as $door_lbl): ?>
                                    <span class="hall-door-pill"><?= htmlspecialchars($door_lbl) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div id="liveSeatGridWrap">
                        <div class="<?= $is_arch_layout ? 'psm-seat-grid--arch' : 'psm-seat-grid psm-seat-grid--fixed' ?>" style="<?= $is_arch_layout ? "grid-template-columns: repeat({$cols}, auto);" : "--psm-seat-cols: {$cols};" ?>">
                            <?php 
                            for ($r = 1; $r <= $rows; $r++): 
                                for ($c = 1; $c <= $cols; $c++): 
                                    $key = $r . '_' . $c;
                                    $cell = $hall_layout['cells'][$key] ?? ['kind' => 'void', 'seat' => null, 'label' => ''];

                                    if ($cell['kind'] !== 'seat'):
                                        if ($cell['kind'] === 'non_seat'): ?>
                                            <div class="psm-seat-cell--non-seat" title="Non-Seat (Wall / Aisle / Pillar / Lift)"></div>
                                        <?php elseif ($cell['kind'] === 'aisle'): ?>
                                            <div class="psm-seat-cell--aisle"></div>
                                        <?php elseif ($cell['kind'] === 'pillar'): ?>
                                            <div class="psm-seat-cell--pillar" title="Structural Pillar">●</div>
                                        <?php elseif ($cell['kind'] === 'room'): ?>
                                            <div class="psm-seat-cell--room"><?= htmlspecialchars($cell['label']) ?></div>
                                        <?php else: ?>
                                            <div class="psm-seat-cell--void"></div>
                                        <?php endif;
                                        continue;
                                    endif;

                                    $seatNum = $cell['seat'];
                                    $st = $grid_map[$key] ?? ($seat_num_map[(string)$seatNum] ?? null);
                                    
                                    // State 1: Seat belongs to the current session
                                    if ($st !== null): 
                                        $is_present = (strtolower($st['status']) == 'attend' || strtolower($st['status']) == 'present');
                                        $seat_class = $is_present ? 'psm-seat--present' : 'psm-seat--flagged';
                                        $st_key = ($st['grid_row'] !== null && $st['grid_col'] !== null) ? ($st['grid_row'] . '_' . $st['grid_col']) : $key;
                                        
                                        $resolved_sec = !empty($st['section_code']) ? $st['section_code'] : 'N/A';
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
                                        <div class="psm-seat psm-seat--clickable <?= $seat_class ?>" data-seat-key="<?= htmlspecialchars($st_key) ?>" data-seat-num="<?= htmlspecialchars((string)($st['seat_number'] ?? $seatNum)) ?>" data-student-name="<?= htmlspecialchars(strtolower($st['name'] ?? ''), ENT_QUOTES) ?>" data-student-matric="<?= htmlspecialchars(strtolower($st['matric_id'] ?? ''), ENT_QUOTES) ?>" onclick="showStudentInfo(this, <?= $json_data ?>)"><?= htmlspecialchars($st['seat_number'] ?? $seatNum) ?></div>
                                    
                                    <?php 
                                    // State 2: Seat belongs to another overlapping exam
                                    elseif (isset($other_seats_map[$key])): 
                                        $course_code = $other_seats_map[$key];
                                        $json_data = htmlspecialchars(json_encode([
                                            'type' => 'other',
                                            'course' => $course_code
                                        ]), ENT_QUOTES, 'UTF-8');
                                        ?>
                                        <div class="psm-seat psm-seat--other-session psm-seat--clickable" onclick="showStudentInfo(this, <?= $json_data ?>)"><?= htmlspecialchars((string)$seatNum) ?></div>
                                    
                                    <?php 
                                    // State 3: Seat is completely empty
                                    else: ?>
                                        <div class="psm-seat psm-seat--empty" title="Empty Seat <?= htmlspecialchars((string)$seatNum) ?>"><?= htmlspecialchars((string)$seatNum) ?></div>
                                    <?php endif; 
                                endfor; 
                            endfor; ?>
                        </div>
                        </div>

                        <?php if (!empty($hall_layout['bottom_landmarks'])): ?>
                            <div class="hall-landmark-stack">
                                <?php foreach ($hall_layout['bottom_landmarks'] as $lm): ?>
                                    <div class="hall-landmark-bar <?= stripos($lm, 'MEJA') !== false ? 'hall-landmark-bar--desk' : '' ?>"><?= htmlspecialchars($lm) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Seat Map Sidebar Panel -->
                    <div class="psm-seat-map__side">
                        <h3 class="psm-panel__title" id="infoSeatNumber" style="margin-bottom: 0.75rem;">Select a seat</h3>
                        
                        <div id="infoProfileContainer" style="display: none;">
                            <div class="psm-thumb psm-thumb--xl psm-zoomable" id="infoStudentPhotoWrap" onclick="expandSidebarPhoto()" title="Click to enlarge" style="cursor: zoom-in; margin: 0 auto 1rem auto;">
                                <img id="infoStudentPhoto" src="" style="display: none;" alt="Student">
                                <svg id="infoPhotoPlaceholder" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="40" height="40"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span class="psm-zoom-indicator">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="12" height="12"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v6m3-3H7"></path></svg>
                                </span>
                            </div>

                            <div class="seat-detail-list">
                                <div class="seat-detail-field">
                                    <p class="seat-detail-field__label">Student Name</p>
                                    <p class="seat-detail-field__value" id="infoStudentName">-</p>
                                </div>
                                <div class="seat-detail-field">
                                    <p class="seat-detail-field__label">Matric Number</p>
                                    <p class="seat-detail-field__value psm-u-mono" id="infoStudentMatric">-</p>
                                </div>
                                <div class="seat-detail-field">
                                    <p class="seat-detail-field__label">Section</p>
                                    <p class="seat-detail-field__value" id="infoStudentSection">-</p>
                                </div>
                            </div>
                        </div>

                        <div class="seat-detail-list">
                            <div class="seat-detail-field">
                                <p class="seat-detail-field__label">Course Assigned</p>
                                <p class="seat-detail-field__value" id="infoStudentCourse">-</p>
                            </div>
                        </div>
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
                <div class="psm-toolbar" style="flex-wrap: wrap; gap: 0.65rem; margin-bottom: 0.85rem;">
                    <div class="psm-search" style="min-width: 240px; max-width: 380px; flex: 1; margin: 0;">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="attendanceSearchInput" class="psm-input" placeholder="Search name, matric ID, or section&hellip;" oninput="attCurrentPage = 1; applyAttendanceFilterAndPagination();">
                    </div>
                    <select id="attendanceStatusFilter" class="psm-select" style="width: auto; min-width: 145px; height: 40px;" onchange="attCurrentPage = 1; applyAttendanceFilterAndPagination();">
                        <option value="">All Status</option>
                        <option value="present">Attend / Present</option>
                        <option value="absent">Absent</option>
                    </select>
                    <span id="attFilterCount" class="psm-badge psm-badge--subtle"><?= count($students_data) ?> students</span>
                </div>
                <div class="psm-table-wrap">
                    <table class="psm-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Reference Image</th>
                                <th>Capture Image</th>
                                <th>Name</th>
                                <th>Matric No</th>
                                <th>Section</th>
                                <th>Time Entry</th>
                                <th>Time Exit</th>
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
                                        
                                        <td><?= !empty($student['section_code']) ? 'Sec ' . htmlspecialchars($student['section_code']) : 'N/A' ?></td>

                                        <td class="time-cell"><?= $student['timestamp'] ? date("g:i a.", strtotime($student['timestamp'])) : "N/A" ?></td>
                                        <td class="leave-time-cell"><?= !empty($student['leave_time']) ? date("g:i a.", strtotime($student['leave_time'])) : "-" ?></td>
                                        <td class="status-cell"><?= $is_present ? (!empty($student['leave_time']) ? 'Attend (Left)' : 'Attend') : 'Absent' ?></td>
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
                <div id="attNoResults" class="psm-empty" style="display: none;">
                    <p class="psm-empty__text">No students found matching your search or filter.</p>
                </div>
                <div id="attPaginationControls" style="display: flex; justify-content: space-between; align-items: center; padding: 0.9rem 1.25rem; border-top: 1px solid var(--psm-border); background: var(--psm-surface); border-radius: 0 0 0.75rem 0.75rem; flex-wrap: wrap; gap: 0.5rem;">
                    <button type="button" id="attPrevPageBtn" class="psm-btn psm-btn--secondary psm-btn--sm" onclick="if(attCurrentPage > 1){ attCurrentPage--; applyAttendanceFilterAndPagination(); }">&larr; Previous</button>
                    <span id="attPageIndicator" style="font-size: 0.85rem; font-weight: 600; color: var(--psm-text-muted);">Page 1 of 1</span>
                    <button type="button" id="attNextPageBtn" class="psm-btn psm-btn--secondary psm-btn--sm" onclick="attCurrentPage++; applyAttendanceFilterAndPagination();">Next &rarr;</button>
                </div>
                <script>
                    let attCurrentPage = 1;
                    const attRowsPerPage = 10;

                    function applyAttendanceFilterAndPagination() {
                        const tbody = document.getElementById('studentTableBody');
                        const tableEl = document.getElementById('studentTable');
                        const noResEl = document.getElementById('attNoResults');
                        const pagEl = document.getElementById('attPaginationControls');
                        const countEl = document.getElementById('attFilterCount');
                        const prevBtn = document.getElementById('attPrevPageBtn');
                        const nextBtn = document.getElementById('attNextPageBtn');
                        const indEl = document.getElementById('attPageIndicator');
                        if (!tbody) return;

                        const allRows = Array.from(tbody.querySelectorAll('tr[data-record-id]'));
                        if (allRows.length === 0) {
                            if (pagEl) pagEl.style.display = 'none';
                            return;
                        }

                        const q = (document.getElementById('attendanceSearchInput')?.value || '').toLowerCase().trim();
                        const stFilter = (document.getElementById('attendanceStatusFilter')?.value || '').toLowerCase();

                        const matched = allRows.filter(tr => {
                            const name = (tr.getAttribute('data-name') || '').toLowerCase();
                            const matric = (tr.getAttribute('data-matric') || '').toLowerCase();
                            const text = tr.textContent.toLowerCase();
                            const isPres = tr.getAttribute('data-present') === '1' || (tr.querySelector('.status-cell')?.textContent || '').toLowerCase().includes('attend');
                            if (q && !name.includes(q) && !matric.includes(q) && !text.includes(q)) return false;
                            if (stFilter === 'present' && !isPres) return false;
                            if (stFilter === 'absent' && isPres) return false;
                            return true;
                        });

                        if (countEl) {
                            countEl.textContent = (q || stFilter) ? `${matched.length} / ${allRows.length} students` : `${allRows.length} students`;
                        }

                        if (matched.length === 0) {
                            allRows.forEach(r => r.style.display = 'none');
                            if (tableEl) tableEl.style.display = 'none';
                            if (noResEl) noResEl.style.display = 'block';
                            if (pagEl) pagEl.style.display = 'none';
                            return;
                        }

                        if (tableEl) tableEl.style.display = '';
                        if (noResEl) noResEl.style.display = 'none';

                        const totalPages = Math.max(1, Math.ceil(matched.length / attRowsPerPage));
                        if (attCurrentPage > totalPages) attCurrentPage = totalPages;
                        if (attCurrentPage < 1) attCurrentPage = 1;

                        const start = (attCurrentPage - 1) * attRowsPerPage;
                        const end = start + attRowsPerPage;

                        allRows.forEach(r => r.style.display = 'none');
                        for (let i = start; i < end && i < matched.length; i++) {
                            matched[i].style.display = '';
                        }

                        if (pagEl) pagEl.style.display = totalPages > 1 ? 'flex' : 'none';
                        if (indEl) indEl.textContent = `Page ${attCurrentPage} of ${totalPages} (${matched.length} students)`;
                        if (prevBtn) {
                            prevBtn.disabled = attCurrentPage <= 1;
                            prevBtn.style.opacity = attCurrentPage <= 1 ? '0.5' : '1';
                            prevBtn.style.cursor = attCurrentPage <= 1 ? 'not-allowed' : 'pointer';
                        }
                        if (nextBtn) {
                            nextBtn.disabled = attCurrentPage >= totalPages;
                            nextBtn.style.opacity = attCurrentPage >= totalPages ? '0.5' : '1';
                            nextBtn.style.cursor = attCurrentPage >= totalPages ? 'not-allowed' : 'pointer';
                        }
                    }

                    function filterLiveSeatMap(focusFirst = false) {
                        const input = document.getElementById('seatMapSearchInput');
                        const statusEl = document.getElementById('seatMapSearchStatus');
                        const clearBtn = document.getElementById('btnClearSeatSearch');
                        const q = (input ? input.value : '').toLowerCase().trim();
                        const allSeats = document.querySelectorAll('#liveSeatMapContainer .psm-seat');

                        allSeats.forEach(s => {
                            s.classList.remove('psm-seat--search-match', 'psm-seat--search-dim');
                        });

                        if (!q) {
                            if (statusEl) statusEl.textContent = '';
                            if (clearBtn) clearBtn.style.display = 'none';
                            return;
                        }

                        if (clearBtn) clearBtn.style.display = '';
                        const matches = [];
                        allSeats.forEach(s => {
                            const sName = (s.getAttribute('data-student-name') || '').toLowerCase();
                            const sMatric = (s.getAttribute('data-student-matric') || '').toLowerCase();
                            const sNum = (s.getAttribute('data-seat-num') || '').toLowerCase();
                            const isMatch = (sName && sName.includes(q)) || (sMatric && sMatric.includes(q)) || (sNum && (sNum === q || ('seat ' + sNum).includes(q)));
                            if (isMatch) {
                                s.classList.add('psm-seat--search-match');
                                matches.push(s);
                            } else {
                                s.classList.add('psm-seat--search-dim');
                            }
                        });

                        if (statusEl) {
                            statusEl.textContent = matches.length > 0
                                ? `${matches.length} seat${matches.length === 1 ? '' : 's'} highlighted`
                                : 'No matching student found';
                            statusEl.style.color = matches.length > 0 ? 'var(--psm-primary)' : 'var(--psm-danger)';
                        }

                        if (matches.length === 1 || (focusFirst && matches.length > 0)) {
                            const first = matches[0];
                            first.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
                            if (typeof first.onclick === 'function') {
                                first.click();
                            }
                        }
                    }

                    function clearLiveSeatMapSearch() {
                        const input = document.getElementById('seatMapSearchInput');
                        if (input) input.value = '';
                        filterLiveSeatMap(false);
                    }

                    document.addEventListener('DOMContentLoaded', () => {
                        applyAttendanceFilterAndPagination();
                    });
                </script>
            </div>

            <!-- TAB 4: SHORT LEAVE MANAGEMENT -->
            <div id="shortLeaveTab" class="session-tab-content" style="display: none;">
                <!-- <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1rem; flex-wrap: wrap; gap: 1rem;">
                    <div>
                        <h3 class="psm-panel__title" style="margin: 0 0 0.25rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <span class="psm-badge psm-badge--warning" style="font-size: 0.8rem; padding: 2px 8px;">Temporary Leave Detection</span>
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

                // ---- Fit-to-screen for large halls (scale the seat grid so the whole hall is visible) ----
                function liveSeatMapApplyFit() {
                    const wrap = document.getElementById('liveSeatGridWrap');
                    const main = document.getElementById('liveSeatMapContainer');
                    const btn = document.getElementById('btnSeatMapFit');
                    if (!wrap || !main) return;
                    const grid = wrap.firstElementChild;
                    const on = localStorage.getItem('psmLiveSeatFit') === '1';
                    if (wrap.offsetParent === null) { if (btn) btn.textContent = on ? 'Actual size' : 'Fit to screen'; return; }   // tab hidden
                    wrap.style.zoom = 1;
                    if (on && grid) {
                        const topbar = document.querySelector('.psm-topbar, header');
                        const topH = topbar ? topbar.getBoundingClientRect().height : 64;
                        const above = wrap.getBoundingClientRect().top - main.getBoundingClientRect().top;
                        let below = 0;
                        let el = wrap.nextElementSibling;
                        while (el) { below += el.getBoundingClientRect().height; el = el.nextElementSibling; }
                        const availH = window.innerHeight - topH - above - below - 48;
                        const availW = wrap.clientWidth - 4;
                        const z = Math.min(1, availW / grid.scrollWidth, availH / grid.scrollHeight);
                        wrap.style.zoom = Math.max(0.25, Math.floor(z * 100) / 100);
                    }
                    if (btn) btn.textContent = on ? 'Actual size' : 'Fit to screen';
                }
                function toggleLiveSeatMapFit() {
                    const on = localStorage.getItem('psmLiveSeatFit') === '1';
                    localStorage.setItem('psmLiveSeatFit', on ? '0' : '1');
                    liveSeatMapApplyFit();
                    if (!on) {
                        const main = document.getElementById('liveSeatMapContainer');
                        if (main) window.scrollTo({ top: window.scrollY + main.getBoundingClientRect().top - 90, behavior: 'smooth' });
                    }
                }
                window.addEventListener('load', liveSeatMapApplyFit);
                window.addEventListener('resize', () => { clearTimeout(window._psmFitT); window._psmFitT = setTimeout(liveSeatMapApplyFit, 150); });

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
                                        row.setAttribute('data-present', isChecked ? '1' : '0');
                                        row.querySelector('.status-cell').textContent = isChecked ? 'Attend' : 'Absent';
                                        row.querySelector('.time-cell').textContent = isChecked ? data.timestamp_display : 'N/A';
                                        if (!isChecked) {
                                            const leaveCell = row.querySelector('.leave-time-cell');
                                            if (leaveCell) leaveCell.textContent = '-';
                                        }
                                        
                                        const imgBox = row.querySelectorAll('.psm-thumb')[1];
                                        if (isChecked) {
                                            const uid = data.user_id || row.getAttribute('data-uid');
                                            if (data.has_capture && uid && typeof updateCaptureThumb === 'function') {
                                                updateCaptureThumb(imgBox, true, uid, row.getAttribute('data-name') || '', row.getAttribute('data-matric') || '');
                                            } else {
                                                imgBox.classList.add('psm-thumb--present');
                                                imgBox.classList.remove('psm-zoomable');
                                                imgBox.removeAttribute('data-zoom-src');
                                                imgBox.removeAttribute('data-zoom-caption');
                                                imgBox.onclick = null;
                                                imgBox.innerHTML = '<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
                                            }
                                        } else {
                                            imgBox.classList.remove('psm-thumb--present', 'psm-zoomable');
                                            imgBox.removeAttribute('data-zoom-src');
                                            imgBox.removeAttribute('data-zoom-caption');
                                            imgBox.onclick = null;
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
                                    } else if (event.type === 'exam_leave') {
                                        newLogsHTML += `
                                            <div class="psm-log__item" style="color: var(--psm-primary, #2563eb);">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                                                <span>[Exam Finished / Left Hall] Matric: ${event.matric} | Name: ${event.name} | Seat: ${event.seat} | Time: ${event.time} | Dist: ${event.distance}</span>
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
                                    } else if (event.type === 'wrong_hall' || (event.type === 'unknown' && event.name && event.name.toLowerCase().includes('wrong hall'))) {
                                        const cleanName = (event.name || '').replace(/^Wrong Hall:\s*/i, '');
                                        newLogsHTML += `
                                            <div class="psm-log__item psm-log__item--danger">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                                <span>[Wrong Hall] Matric: ${event.matric} | Name: ${cleanName} | Time: ${event.time} | Dist: ${event.distance}</span>
                                            </div>
                                        `;
                                    } else if (event.type === 'unknown') {
                                        newLogsHTML += `
                                            <div class="psm-log__item psm-log__item--danger">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                                <span>[Unknown Individual] Time: ${event.time}</span>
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
                                    const leaveTimeCell = row.querySelector('.leave-time-cell');
                                    const statusCell = row.querySelector('.status-cell');
                                    const prevTime = timeCell ? timeCell.textContent : '';
                                    const prevLeaveTime = leaveTimeCell ? leaveTimeCell.textContent : '';
                                    const nextLeaveTime = st.leave_time_display || '-';

                                    if (wasPresent !== Boolean(st.is_present) || prevTime !== st.timestamp_display || prevLeaveTime !== nextLeaveTime) {
                                        row.setAttribute('data-present', st.is_present ? '1' : '0');
                                        if (timeCell) timeCell.textContent = st.timestamp_display;
                                        if (leaveTimeCell) leaveTimeCell.textContent = nextLeaveTime;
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

                    // Self-paced single-frame JPEG snapshot loop:
                    // - Zero Cloudflare Tunnel MJPEG buffer accumulation (always shows the latest live frame <0.3s)
                    // - Zero persistent Apache/PHP worker lockup across multiple concurrent users
                    // - Smooth flicker-free swap via off-screen Image preloader; auto-pauses when tab is hidden
                    const streamTimers = new Map();
                    let streamsRunning = !document.hidden;

                    function stopCameraSnapshotLoop() {
                        streamsRunning = false;
                        streamTimers.forEach(t => clearTimeout(t));
                        streamTimers.clear();
                    }

                    function pumpCameraSnapshot(img) {
                        if (!streamsRunning || document.hidden) return;
                        const base = img.getAttribute('data-stream-src');
                        if (!base) return;
                        const loader = new Image();
                        const started = Date.now();
                        const scheduleNext = (delayMs) => {
                            if (!streamsRunning || document.hidden) return;
                            const elapsed = Date.now() - started;
                            const wait = Math.max(delayMs, 125 - elapsed);
                            streamTimers.set(img, setTimeout(() => pumpCameraSnapshot(img), wait));
                        };
                        loader.onload = () => {
                            if (!streamsRunning || document.hidden) return;
                            img.src = loader.src;
                            scheduleNext(0);
                        };
                        loader.onerror = () => {
                            scheduleNext(600);
                        };
                        loader.src = base + (base.includes('?') ? '&' : '?') + '_t=' + started;
                    }

                    function setCameraStreamsActive(active) {
                        if (active) {
                            if (streamsRunning) return;
                            streamsRunning = true;
                            document.querySelectorAll('img.psm-camera__feed[data-stream-src]').forEach(img => {
                                pumpCameraSnapshot(img);
                            });
                        } else {
                            stopCameraSnapshotLoop();
                        }
                    }

                    if (!document.hidden) {
                        document.querySelectorAll('img.psm-camera__feed[data-stream-src]').forEach(img => {
                            pumpCameraSnapshot(img);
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
