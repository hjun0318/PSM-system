<?php
    require_once "db.php";
    include "auth.php";

    // Grab matric_id securely from the session
    $matric_id = isset($_SESSION['matric_id']) ? $_SESSION['matric_id'] : null; 

    $error_msg = null;
    $success_msg = null;

    $student_faculty_code = null;
    $student_faculty_name = null;
    if (!$matric_id) {
        $error_msg = "Only registered students with a valid Matric ID can register for courses.";
    } else {
        $stu_fac_stmt = mysqli_prepare($conn, "
            SELECT s.faculty_code, f.faculty_name
            FROM student s
            LEFT JOIN faculty f ON s.faculty_code = f.faculty_code
            WHERE s.matric_id = ?
        ");
        mysqli_stmt_bind_param($stu_fac_stmt, "s", $matric_id);
        mysqli_stmt_execute($stu_fac_stmt);
        $stu_fac_row = mysqli_fetch_assoc(mysqli_stmt_get_result($stu_fac_stmt));
        mysqli_stmt_close($stu_fac_stmt);
        if ($stu_fac_row) {
            $student_faculty_code = $stu_fac_row['faculty_code'];
            $student_faculty_name = $stu_fac_row['faculty_name'];
        }
    }

    // 1. Fetch the Active Semester Context
    $sem_query = "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_result = mysqli_query($conn, $sem_query);
    $active_sem = mysqli_fetch_assoc($sem_result);
    $active_sem_id = $active_sem ? $active_sem['semester_id'] : 0;
    $sem_label = $active_sem ? $active_sem['academic_year'] . " — Semester " . $active_sem['semester_no'] : "No Active Semester";

    // SAFETY CHECK: Auto-ensure section_id exists in registered_course
    ensure_registered_course_section_column($conn);
    $column_check = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    $has_section_col = mysqli_num_rows($column_check) > 0;

    // if (!$has_section_col) {
    //     $error_msg = "System Warning: Please run 'ALTER TABLE registered_course ADD COLUMN section_id INT NULL;' in your database to fully enable section support.";
    // }

    // --- Handle Form Submissions (Register & Unregister) ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action']) && $matric_id) {
        
        // --- ACTION: REGISTER ---
        if ($_POST['action'] === 'register' && isset($_POST['course_code']) && isset($_POST['section_id'])) {
            $course_code = trim($_POST['course_code']);
            $section_id = intval($_POST['section_id']);

            // 0. Block enrollment if an exam session for this course is already ongoing or ended
            $today_str = date('Y-m-d');
            $now_str = date('H:i:s');
            $exam_chk = mysqli_prepare($conn, "
                SELECT es.session_id, es.status, hs.exam_date, hs.start_time, es.end_time
                FROM exam_session es
                JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                WHERE es.course_code = ?
            ");
            mysqli_stmt_bind_param($exam_chk, "s", $course_code);
            mysqli_stmt_execute($exam_chk);
            $exam_chk_res = mysqli_stmt_get_result($exam_chk);
            $course_exam_sessions = [];
            $blocked_reason = null;
            while ($es_row = mysqli_fetch_assoc($exam_chk_res)) {
                $course_exam_sessions[] = $es_row;
                $st_l = strtolower(trim($es_row['status'] ?? ''));
                $is_past = (!empty($es_row['exam_date']) && ($es_row['exam_date'] < $today_str || ($es_row['exam_date'] === $today_str && !empty($es_row['end_time']) && $es_row['end_time'] <= $now_str)));
                if (in_array($st_l, ['active', 'starting', 'paused'], true)) {
                    $blocked_reason = "Enrollment closed for $course_code: The exam session is currently ongoing.";
                } elseif (in_array($st_l, ['ended', 'completed'], true) || $is_past) {
                    $blocked_reason = "Enrollment closed for $course_code: The exam session has already ended.";
                }
            }
            mysqli_stmt_close($exam_chk);

            if ($active_sem_id <= 0) {
                $error_msg = "Course registration is currently unavailable because no active semester is configured.";
            } elseif ($blocked_reason !== null) {
                $error_msg = $blocked_reason;
            } else {
                // Validate that section_id belongs to this course AND is offered in the ACTIVE semester
                $sec_val_stmt = mysqli_prepare($conn, "SELECT section_id, section_code FROM course_section WHERE section_id = ? AND course_code = ? AND semester_id = ? LIMIT 1");
                mysqli_stmt_bind_param($sec_val_stmt, "isi", $section_id, $course_code, $active_sem_id);
                mysqli_stmt_execute($sec_val_stmt);
                $sec_val_row = mysqli_fetch_assoc(mysqli_stmt_get_result($sec_val_stmt));
                mysqli_stmt_close($sec_val_stmt);

                if (!$sec_val_row) {
                    $error_msg = "Registration blocked: $course_code (selected section) is not offered in the active semester ($sem_label).";
                } else {
                    $check_query = "SELECT * FROM registered_course WHERE matric_id = ? AND course_code = ?";
                    $check_stmt = mysqli_prepare($conn, $check_query);
                    mysqli_stmt_bind_param($check_stmt, "ss", $matric_id, $course_code);
                    mysqli_stmt_execute($check_stmt);
                    $check_result = mysqli_stmt_get_result($check_stmt);

                    if (mysqli_num_rows($check_result) > 0) {
                        $error_msg = "You are already registered for $course_code. You cannot register for the same course under another section/session.";
                    } else {
                        mysqli_begin_transaction($conn);

                        try {
                            // Insert into registered_course WITH validated section_id (FK -> course_section.section_id)
                            $reg_query = "INSERT INTO registered_course (matric_id, course_code, section_id) VALUES (?, ?, ?)";
                            $reg_stmt = mysqli_prepare($conn, $reg_query);
                            mysqli_stmt_bind_param($reg_stmt, "ssi", $matric_id, $course_code, $section_id);
                            mysqli_stmt_execute($reg_stmt);
                            
                            // Initialize attendance_record to Absent for any upcoming scheduled session(s)
                            $attn_query = "INSERT INTO attendance_record (session_id, matric_id, timestamp, status, manual_tick_by_user_id) VALUES (?, ?, NULL, 'Absent', NULL)";
                            $attn_stmt = mysqli_prepare($conn, $attn_query);
                            foreach ($course_exam_sessions as $session) {
                                $session_id = intval($session['session_id']);
                                mysqli_stmt_bind_param($attn_stmt, "is", $session_id, $matric_id);
                                mysqli_stmt_execute($attn_stmt);
                            }

                            mysqli_commit($conn);

                            // If this course already has a scheduled exam session, notify all admins to reallocate seats!
                            if (count($course_exam_sessions) > 0) {
                                $stu_name = $_SESSION['name'] ?? $matric_id;
                                $first_sess = $course_exam_sessions[0];
                                $sess_date = !empty($first_sess['exam_date']) ? date('j F Y', strtotime($first_sess['exam_date'])) : 'scheduled date';
                                $admin_msg = "Seat Reallocation Required: Student {$stu_name} ({$matric_id}) enrolled in {$course_code} (Sec {$sec_val_row['section_code']}) after exam scheduling (Session #{$first_sess['session_id']} on {$sess_date}). Please open Exam Scheduling to allocate a seat.";
                                $adm_q = mysqli_query($conn, "SELECT user_id FROM users WHERE LOWER(role) IN ('admin', 'administrator')");
                                if ($adm_q) {
                                    while ($adm = mysqli_fetch_assoc($adm_q)) {
                                        send_notification($conn, intval($adm['user_id']), $admin_msg, 'Schedule');
                                    }
                                }
                                $success_msg = "Successfully registered for $course_code (Sec " . htmlspecialchars($sec_val_row['section_code']) . ")! The administrator has been notified to allocate your exam seat.";
                            } else {
                                $success_msg = "Successfully registered for $course_code (Sec " . htmlspecialchars($sec_val_row['section_code']) . ")!";
                            }
                        } catch (Exception $e) {
                            mysqli_rollback($conn);
                            $error_msg = "An error occurred during registration. Please try again.";
                        }
                    }
                }
            }
        }
        // --- ACTION: UPDATE SECTION (for existing registrations missing section_id, active semester only) ---
        elseif ($_POST['action'] === 'update_section' && isset($_POST['course_code']) && isset($_POST['section_id'])) {
            $course_code = trim($_POST['course_code']);
            $section_id = intval($_POST['section_id']);

            $sec_val_stmt = mysqli_prepare($conn, "SELECT section_id, section_code FROM course_section WHERE section_id = ? AND course_code = ? AND semester_id = ? LIMIT 1");
            mysqli_stmt_bind_param($sec_val_stmt, "isi", $section_id, $course_code, $active_sem_id);
            mysqli_stmt_execute($sec_val_stmt);
            $sec_val_row = mysqli_fetch_assoc(mysqli_stmt_get_result($sec_val_stmt));
            mysqli_stmt_close($sec_val_stmt);

            if ($sec_val_row) {
                $upd_sec = mysqli_prepare($conn, "UPDATE registered_course SET section_id = ? WHERE matric_id = ? AND course_code = ?");
                mysqli_stmt_bind_param($upd_sec, "iss", $section_id, $matric_id, $course_code);
                if (mysqli_stmt_execute($upd_sec)) {
                    $success_msg = "Updated section for $course_code to Sec " . htmlspecialchars($sec_val_row['section_code']) . ".";
                } else {
                    $error_msg = "Failed to update section for $course_code.";
                }
                mysqli_stmt_close($upd_sec);
            } else {
                $error_msg = "Invalid section selected for $course_code in the active semester ($sem_label).";
            }
        }
        
        // --- ACTION: UNREGISTER ---
        elseif ($_POST['action'] === 'unregister' && isset($_POST['course_code'])) {
            $course_code = trim($_POST['course_code']);

            // Block unregistering if exam is already ongoing or ended
            $today_str = date('Y-m-d');
            $now_str = date('H:i:s');
            $unreg_chk = mysqli_prepare($conn, "SELECT es.status, hs.exam_date, es.end_time FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE es.course_code = ?");
            mysqli_stmt_bind_param($unreg_chk, "s", $course_code);
            mysqli_stmt_execute($unreg_chk);
            $unreg_res = mysqli_stmt_get_result($unreg_chk);
            $unreg_blocked = false;
            while ($es_r = mysqli_fetch_assoc($unreg_res)) {
                $st_l = strtolower(trim($es_r['status'] ?? ''));
                $is_past = (!empty($es_r['exam_date']) && ($es_r['exam_date'] < $today_str || ($es_r['exam_date'] === $today_str && !empty($es_r['end_time']) && $es_r['end_time'] <= $now_str)));
                if (in_array($st_l, ['active', 'starting', 'paused', 'ended', 'completed'], true) || $is_past) {
                    $unreg_blocked = true;
                    break;
                }
            }
            mysqli_stmt_close($unreg_chk);

            if ($unreg_blocked) {
                $error_msg = "Cannot unregister from $course_code because its exam session is already ongoing or has ended.";
            } else {
                mysqli_begin_transaction($conn);
                try {
                    // Delete from registered_course
                    $del_reg_query = "DELETE FROM registered_course WHERE matric_id = ? AND course_code = ?";
                    $del_reg_stmt = mysqli_prepare($conn, $del_reg_query);
                    mysqli_stmt_bind_param($del_reg_stmt, "ss", $matric_id, $course_code);
                    mysqli_stmt_execute($del_reg_stmt);
                    
                    // Delete the student's attendance records & seat allocations for all sessions linked to this course
                    $sess_query = "SELECT session_id FROM exam_session WHERE course_code = ?";
                    $sess_stmt = mysqli_prepare($conn, $sess_query);
                    mysqli_stmt_bind_param($sess_stmt, "s", $course_code);
                    mysqli_stmt_execute($sess_stmt);
                    $sess_result = mysqli_stmt_get_result($sess_stmt);
                    
                    $del_attn_stmt = mysqli_prepare($conn, "DELETE FROM attendance_record WHERE matric_id = ? AND session_id = ?");
                    $del_seat_stmt = mysqli_prepare($conn, "DELETE FROM exam_seat WHERE matric_id = ? AND session_id = ?");
                    
                    while ($session = mysqli_fetch_assoc($sess_result)) {
                        $session_id = $session['session_id'];
                        mysqli_stmt_bind_param($del_attn_stmt, "si", $matric_id, $session_id);
                        mysqli_stmt_execute($del_attn_stmt);
                        mysqli_stmt_bind_param($del_seat_stmt, "si", $matric_id, $session_id);
                        mysqli_stmt_execute($del_seat_stmt);
                    }
                    
                    mysqli_commit($conn);
                    $success_msg = "Successfully unregistered from $course_code.";
                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    $error_msg = "An error occurred while unregistering. Please try again.";
                }
            }
        }
    }

    // 3. Fetch courses offered ONLY in the active semester AND matching the student's faculty
    $offered_courses = [];
    if ($active_sem_id > 0) {
        if (!empty($student_faculty_code)) {
            $course_options_query = "
                SELECT c.course_code, c.course_name, c.faculty_code, cs.section_id, cs.section_code 
                FROM course_section cs
                JOIN course c ON cs.course_code = c.course_code
                WHERE cs.semester_id = ? AND c.faculty_code = ?
                ORDER BY c.course_code ASC, cs.section_code ASC
            ";
            $stmt_opt = mysqli_prepare($conn, $course_options_query);
            mysqli_stmt_bind_param($stmt_opt, "is", $active_sem_id, $student_faculty_code);
        } else {
            $course_options_query = "
                SELECT c.course_code, c.course_name, c.faculty_code, cs.section_id, cs.section_code 
                FROM course_section cs
                JOIN course c ON cs.course_code = c.course_code
                WHERE cs.semester_id = ?
                ORDER BY c.course_code ASC, cs.section_code ASC
            ";
            $stmt_opt = mysqli_prepare($conn, $course_options_query);
            mysqli_stmt_bind_param($stmt_opt, "i", $active_sem_id);
        }
        mysqli_stmt_execute($stmt_opt);
        $res_opt = mysqli_stmt_get_result($stmt_opt);
        
        while($row = mysqli_fetch_assoc($res_opt)) {
            $offered_courses[$row['course_code']]['name'] = $row['course_name'];
            $offered_courses[$row['course_code']]['faculty_code'] = $row['faculty_code'] ?? '';
            $offered_courses[$row['course_code']]['sections'][] = $row;
        }
        mysqli_stmt_close($stmt_opt);
    }

    // 4. Fetch enrolled courses for the active semester only (Linking to course_section safely to get section_code)
    if ($has_section_col) {
        $my_courses_query = "
            SELECT rc.course_code, c.course_name, cs.section_code 
            FROM registered_course rc
            JOIN course c ON rc.course_code = c.course_code
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            WHERE rc.matric_id = ?
              AND (
                  cs.semester_id = ?
                  OR (rc.section_id IS NULL AND EXISTS (
                      SELECT 1 FROM course_section cs2 WHERE cs2.course_code = rc.course_code AND cs2.semester_id = ?
                  ))
              )
            ORDER BY rc.course_code ASC
        ";
        $my_courses_stmt = mysqli_prepare($conn, $my_courses_query);
        mysqli_stmt_bind_param($my_courses_stmt, "sii", $matric_id, $active_sem_id, $active_sem_id);
    } else {
        $my_courses_query = "
            SELECT rc.course_code, c.course_name, NULL as section_code
            FROM registered_course rc
            JOIN course c ON rc.course_code = c.course_code
            WHERE rc.matric_id = ?
              AND EXISTS (SELECT 1 FROM course_section cs2 WHERE cs2.course_code = rc.course_code AND cs2.semester_id = ?)
            ORDER BY rc.course_code ASC
        ";
        $my_courses_stmt = mysqli_prepare($conn, $my_courses_query);
        mysqli_stmt_bind_param($my_courses_stmt, "si", $matric_id, $active_sem_id);
    }
    mysqli_stmt_execute($my_courses_stmt);
    $my_courses_result = mysqli_stmt_get_result($my_courses_stmt);

    $my_courses_list = [];
    $registered_course_codes = [];
    if ($my_courses_result) {
        while ($row = mysqli_fetch_assoc($my_courses_result)) {
            $my_courses_list[] = $row;
            $registered_course_codes[] = $row['course_code'];
        }
    }

    // Exclude already registered courses from available course catalog & compute exam lock state
    $course_exam_state = []; // course_code -> 'ongoing' | 'ended' | 'scheduled'
    $es_all_q = mysqli_query($conn, "SELECT es.course_code, es.status, hs.exam_date, es.end_time FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id");
    $today_ui = date('Y-m-d');
    $now_ui = date('H:i:s');
    if ($es_all_q) {
        while ($es_r = mysqli_fetch_assoc($es_all_q)) {
            $cc = $es_r['course_code'];
            $st_l = strtolower(trim($es_r['status'] ?? ''));
            $is_past = (!empty($es_r['exam_date']) && ($es_r['exam_date'] < $today_ui || ($es_r['exam_date'] === $today_ui && !empty($es_r['end_time']) && $es_r['end_time'] <= $now_ui)));
            if (in_array($st_l, ['active', 'starting', 'paused'], true)) {
                $course_exam_state[$cc] = 'ongoing';
            } elseif (in_array($st_l, ['ended', 'completed'], true) || $is_past) {
                if (($course_exam_state[$cc] ?? '') !== 'ongoing') $course_exam_state[$cc] = 'ended';
            } elseif (!isset($course_exam_state[$cc])) {
                $course_exam_state[$cc] = 'scheduled';
            }
        }
    }

    $available_offered_courses = [];
    foreach ($offered_courses as $code => $data) {
        if (!in_array($code, $registered_course_codes)) {
            $data['exam_state'] = $course_exam_state[$code] ?? null;
            $available_offered_courses[$code] = $data;
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Registration</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">

    <script src="js/sidebar.js"></script>
    <script src="js/register-course.js"></script>
    <style>
        .grid-layout { display: grid; grid-template-columns: 1fr; gap: 1.5rem; align-items: start; }
        @media (min-width: 1024px) { .grid-layout { grid-template-columns: 3fr 2fr; } }
        
        .grid-column-wrapper { min-width: 0; width: 100%; }
        .register-table { min-width: 100% !important; table-layout: fixed; }
        .register-table th, .register-table td { 
            padding: 0.85rem 1.15rem !important; 
            word-wrap: break-word; 
            white-space: normal; 
            overflow-wrap: break-word; 
            vertical-align: middle; 
        }
        
        /* Unified Form Action Group */
        .action-group {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.5rem;
            width: max-content;
            margin-left: auto;
        }
        .action-group select {
            border: 1px solid var(--psm-border-strong);
            background: var(--psm-surface);
            border-radius: 0.35rem;
            padding: 0.4rem 0.75rem;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--psm-text-muted);
            outline: none;
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
        }
        .btn-register { 
            background-color: var(--primary-blue); 
            color: white; 
            border: none; 
            padding: 0.5rem 1rem; 
            border-radius: 0.35rem; 
            font-weight: 600; 
            font-size: 0.85rem; 
            cursor: pointer; 
            transition: all 0.2s; 
            display: flex;
            align-items: center;
            gap: 0.25rem;
        }
        .btn-register:hover { background-color: var(--psm-primary-hover); }
        .btn-register:disabled { background-color: var(--psm-text-subtle); cursor: not-allowed; }

        @media (max-width: 720px) {
            .filter-bar { flex-direction: column; align-items: stretch !important; }
            .filter-bar .psm-search { min-width: 0 !important; max-width: 100% !important; width: 100%; }
            .register-table thead { display: none; }
            .register-table, .register-table tbody, .register-table tr, .register-table td {
                display: block;
                width: 100% !important;
                box-sizing: border-box;
            }
            .register-table tr.course-row {
                padding: 0.9rem 1rem;
                border-bottom: 1px solid var(--psm-border);
            }
            .register-table td {
                padding: 0.2rem 0 !important;
                border: none !important;
                text-align: left !important;
            }
            .register-table .action-group {
                width: 100%;
                margin-left: 0;
                margin-top: 0.55rem;
                justify-content: stretch;
            }
            .register-table .action-group select { flex: 1; min-width: 0; }
            .register-table .btn-register { flex-shrink: 0; justify-content: center; }
            .pagination-controls { padding: 0.85rem 1rem !important; gap: 0.5rem; }
        }

        /* Enrolled Courses Modern List */
        .enrolled-list {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            padding: 1.5rem;
        }
        .enrolled-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-left: 4px solid var(--primary-blue);
            padding: 1rem;
            border-radius: 0.5rem;
            box-shadow: 0 1px 2px rgba(0,0,0,0.05);
            transition: all var(--psm-dur) var(--psm-ease);
        }
        .enrolled-card:hover { transform: translateY(-2px); box-shadow: var(--psm-shadow-md); }
        .enrolled-info h4 { margin: 0 0 0.25rem 0; font-size: 1rem; color: var(--text-dark); }
        .enrolled-info p { margin: 0; font-size: 0.85rem; color: var(--text-muted); }
        .section-badge { background: var(--psm-primary-soft); color: var(--psm-primary-soft-text); padding: 0.35rem 0.75rem; border-radius: 9999px; font-weight: 700; font-size: 0.75rem; text-transform: uppercase; border: 1px solid var(--psm-primary-ring); }
        
        .empty-state-dashed {
            text-align: center;
            padding: 3rem 1.5rem;
            border: 2px dashed var(--psm-border-strong);
            border-radius: 0.75rem;
            background: var(--psm-surface-2);
            color: var(--psm-text-muted);
        }
        .empty-state-dashed svg { width: 48px; height: 48px; margin-bottom: 1rem; opacity: 0.5; }
        
        /* Action Buttons */
        .btn-icon { padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; transition: opacity 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-delete { color: var(--psm-danger); background: var(--psm-danger-soft); }
        .btn-delete:hover { background: var(--psm-danger-soft); }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Course Registration";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <?php if ($success_msg): ?>
                <div style="background-color: var(--psm-success-soft); color: var(--psm-success-text); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-success-border); display: flex; align-items: center; gap: 0.75rem; font-weight: 500;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <?= htmlspecialchars($success_msg) ?>
                </div>
            <?php endif; ?>

            <?php if ($error_msg): ?>
                <div style="background-color: var(--psm-danger-soft); color: var(--psm-danger-text); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-danger-border); display: flex; align-items: center; gap: 0.75rem; font-weight: 500;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="filter-bar" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem;">
                <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="courseSearch" class="psm-input" placeholder="Search by course code or name&hellip;" aria-label="Search course code or name">
                </div>
                
                <div style="background: var(--psm-surface); padding: 0.55rem 1.15rem; border-radius: 9999px; border: 1px solid var(--psm-border-strong); font-weight: 600; color: var(--psm-text-muted); font-size: 0.85rem; display: flex; align-items: center; gap: 0.5rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
                    <span style="display: inline-block; width: 8px; height: 8px; background: var(--psm-success); border-radius: 50%;"></span>
                    Active Semester: <span style="color: var(--psm-text);"><?= htmlspecialchars($sem_label) ?></span>
                </div>
            </div>

            <div class="grid-layout">
                <!-- Left Column: Course Catalog -->
                <div class="grid-column-wrapper">
                    <div class="table-card" style="overflow: hidden;">
                        <div class="table-responsive">
                            <table class="data-table register-table" id="courseTable">
                                <thead>
                                    <tr>
                                        <th style="width: 25%;">Course Code</th>
                                        <th style="width: 40%;">Course Name</th>
                                        <th style="width: 35%; text-align: right;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if(!empty($available_offered_courses)): ?>
                                        <?php foreach($available_offered_courses as $code => $data): ?>
                                            <tr class="course-row">
                                                <td class="course-code font-medium" style="color: var(--primary-blue); font-size: 1.05rem;"><?= htmlspecialchars($code) ?></td>
                                                <td class="course-name" style="color: var(--text-dark); font-weight: 500;"><?= htmlspecialchars($data['name']) ?></td>
                                                <td>
                                                    <?php $ex_state = $data['exam_state'] ?? null; ?>
                                                    <?php if ($ex_state === 'ongoing' || $ex_state === 'ended'): ?>
                                                        <div class="action-group">
                                                            <span class="psm-badge <?= $ex_state === 'ongoing' ? 'psm-badge--warning' : 'psm-badge--subtle' ?>" style="font-size: 0.78rem; padding: 0.35rem 0.75rem;">
                                                                <?= $ex_state === 'ongoing' ? 'Exam Ongoing (Closed)' : 'Exam Ended (Closed)' ?>
                                                            </span>
                                                        </div>
                                                    <?php else: ?>
                                                    <form action="register-course.php" method="POST" style="margin: 0;">
                                                        <input type="hidden" name="action" value="register">
                                                        <input type="hidden" name="course_code" value="<?= htmlspecialchars($code) ?>">
                                                        
                                                        <div class="action-group">
                                                            <select name="section_id" required>
                                                                <?php foreach($data['sections'] as $sec): ?>
                                                                    <option value="<?= $sec['section_id'] ?>">Sec <?= $sec['section_code'] ?></option>
                                                                <?php endforeach; ?>
                                                            </select>

                                                            <button type="submit" class="btn-register" <?= !$matric_id ? 'disabled' : '' ?>>
                                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 14px; height: 14px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                                                                Add
                                                            </button>
                                                        </div>
                                                    </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="3">
                                                <div class="empty-state-dashed" style="margin: 1.5rem; padding: 2.5rem 1.5rem;">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                    <p style="margin: 0; font-size: 1rem; font-weight: 600; color: var(--psm-text);">All Available Courses Registered</p>
                                                    <p style="margin: 0.35rem 0 0 0; font-size: 0.85rem; color: var(--psm-text-muted);">You have registered for all offered courses in this semester, or no further courses are available.</p>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        <div class="pagination-controls" id="paginationControls" style="display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; border-top: 1px solid var(--border-light); background-color: var(--psm-surface-2);">
                            <button id="prevPageBtn" style="padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid var(--psm-border-strong); background: var(--psm-surface); cursor: pointer; color: var(--psm-text); font-weight: 600; box-shadow: 0 1px 2px rgba(0,0,0,0.05); transition: background 0.2s;">Previous</button>
                            <span id="pageIndicator" style="font-size: 0.875rem; color: var(--psm-text-muted); font-weight: 600;">Page 1</span>
                            <button id="nextPageBtn" style="padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid var(--psm-border-strong); background: var(--psm-surface); cursor: pointer; color: var(--psm-text); font-weight: 600; box-shadow: 0 1px 2px rgba(0,0,0,0.05); transition: background 0.2s;">Next</button>
                        </div>
                        
                        <div id="noCourses" class="hidden">
                            <div class="empty-state-dashed" style="margin: 1.5rem;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <p style="margin: 0; font-size: 1rem; font-weight: 500;">No courses found matching your search.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: My Enrolled Courses Widget -->
                <div class="grid-column-wrapper">
                    <div class="table-card" style="padding: 1.5rem; background: var(--psm-surface); border: 1px solid var(--psm-border); border-radius: 1rem; box-shadow: var(--psm-shadow-sm);">
                        <div style="margin-bottom: 1.25rem; border-bottom: 1px solid var(--psm-border); padding-bottom: 0.75rem;">
                            <h2 style="font-size: 1.15rem; font-weight: 700; color: var(--psm-text); display: flex; align-items: center; gap: 0.5rem; margin: 0 0 0.25rem 0;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 20px; height: 20px; color: var(--primary-blue);"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                Your Enrolled Courses
                            </h2>
                            <p style="margin: 0; color: var(--psm-text-muted); font-size: 0.85rem;">Review the courses you've selected for this semester.</p>
                        </div>
                        
                        <div class="enrolled-list" style="padding: 0;">
                            <?php if (!empty($my_courses_list)): ?>
                                <?php foreach($my_courses_list as $row): ?>
                                    <div class="enrolled-card">
                                        <div class="enrolled-info">
                                            <h4><?= htmlspecialchars($row['course_code']) ?></h4>
                                            <p><?= htmlspecialchars($row['course_name']) ?></p>
                                        </div>
                                        <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
                                            <?php if ($has_section_col && !empty($row['section_code'])): ?>
                                                <div class="section-badge">Sec <?= htmlspecialchars($row['section_code']) ?></div>
                                            <?php elseif ($has_section_col && !empty($offered_courses[$row['course_code']]['sections'])): ?>
                                                <form action="register-course.php" method="POST" style="margin: 0; display: inline-flex; gap: 0.35rem; align-items: center;">
                                                    <input type="hidden" name="action" value="update_section">
                                                    <input type="hidden" name="course_code" value="<?= htmlspecialchars($row['course_code']) ?>">
                                                    <select name="section_id" required style="padding: 0.25rem 0.5rem; font-size: 0.78rem; border: 1px solid var(--psm-border-strong); border-radius: 0.35rem; background: var(--psm-surface); color: var(--psm-text);">
                                                        <option value="">Select Sec</option>
                                                        <?php foreach ($offered_courses[$row['course_code']]['sections'] as $sec_opt): ?>
                                                            <option value="<?= intval($sec_opt['section_id']) ?>">Sec <?= htmlspecialchars($sec_opt['section_code']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" class="btn-register" style="padding: 0.28rem 0.6rem; font-size: 0.75rem;">Save</button>
                                                </form>
                                            <?php endif; ?>
                                            
                                            <!-- Unregister Form -->
                                            <form action="register-course.php" method="POST" style="margin: 0;" onsubmit="return PSM.ask(event,{title:'Unregister from this course?',message:'Are you sure you want to unregister from <?= htmlspecialchars($row['course_code']) ?>?',confirmText:'Unregister',tone:'danger',submit:this})">
                                                <input type="hidden" name="action" value="unregister">
                                                <input type="hidden" name="course_code" value="<?= htmlspecialchars($row['course_code']) ?>">
                                                <button type="submit" class="btn-icon btn-delete" title="Unregister Course">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.15rem; height: 1.15rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="empty-state-dashed" style="background: var(--psm-surface-2);">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                                    <p style="margin: 0; font-size: 1rem; font-weight: 500;">You haven't registered for any courses yet.</p>
                                    <p style="margin: 0.5rem 0 0 0; font-size: 0.85rem;">Select a course from the catalog to get started.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>