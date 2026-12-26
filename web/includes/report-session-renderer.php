<?php
if (!defined('PSM_REPORT_RENDERER')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/hall-seat-layouts.php';
require_once __DIR__ . '/report-charts.php';

// Bump this timestamp whenever the PDF report layout changes so older cached PDFs regenerate automatically.
define('PSM_REPORT_FORMAT_EPOCH', strtotime('2026-12-08 10:30:00'));

/**
 * Proportionally compress and base64-encode a portrait/snapshot image for DomPDF.
 */
function psm_report_thumbnail_base64($filePath, $maxW = 120, $maxH = 150) {
    if (empty($filePath) || !file_exists($filePath) || !is_readable($filePath)) return '';
    $info = @getimagesize($filePath);
    if (!$info) return '';
    list($origW, $origH, $type) = $info;
    if ($origW <= 0 || $origH <= 0) return '';

    $ratio = min($maxW / $origW, $maxH / $origH, 1.0);
    $newW = max(1, (int)round($origW * $ratio));
    $newH = max(1, (int)round($origH * $ratio));

    $src = null;
    if ($type === IMAGETYPE_JPEG) {
        $src = @imagecreatefromjpeg($filePath);
    } elseif ($type === IMAGETYPE_PNG) {
        $src = @imagecreatefrompng($filePath);
    }

    if (!$src) {
        $ext = ($type === IMAGETYPE_PNG) ? 'png' : 'jpeg';
        $data = @file_get_contents($filePath);
        return $data ? "data:image/$ext;base64," . base64_encode($data) : '';
    }

    $dst = imagecreatetruecolor($newW, $newH);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

    ob_start();
    imagejpeg($dst, null, 80);
    $thumbData = ob_get_clean();

    imagedestroy($src);
    imagedestroy($dst);

    return $thumbData ? "data:image/jpeg;base64," . base64_encode($thumbData) : '';
}

/**
 * Locate and encode student's official reference image strictly from reference/.
 */
function psm_report_student_ref_img($user_id) {
    if (empty($user_id)) return '';
    $web_root = dirname(__DIR__);
    $project_root = dirname($web_root);
    $dirs = [
        "/app/shared/user_face/{$user_id}/reference/",
        $project_root . "/shared/user_face/{$user_id}/reference/",
        $web_root . "/shared/user_face/{$user_id}/reference/"
    ];
    foreach ($dirs as $dir) {
        if (is_dir($dir)) {
            $files = glob($dir . "*");
            if ($files && count($files) > 0) {
                foreach ($files as $f) {
                    if (is_file($f) && preg_match('/\.(jpg|jpeg|png)$/i', $f)) {
                        return psm_report_thumbnail_base64($f, 120, 150);
                    }
                }
            }
        }
    }
    return '';
}

/**
 * Locate and encode student's captured exam-session image.
 */
function psm_report_student_cap_img($session_id, $user_id) {
    if (empty($session_id) || empty($user_id)) return '';
    $web_root = dirname(__DIR__);
    $project_root = dirname($web_root);
    $paths = [
        "/app/shared/exam_session/{$session_id}/{$user_id}.jpg",
        $project_root . "/shared/exam_session/{$session_id}/{$user_id}.jpg",
        $web_root . "/shared/exam_session/{$session_id}/{$user_id}.jpg"
    ];
    foreach ($paths as $path) {
        if (file_exists($path)) {
            return psm_report_thumbnail_base64($path, 120, 150);
        }
    }
    return '';
}

/**
 * Locate official UTHM logo as a base64 data URI.
 */
function psm_report_logo_base64() {
    $logo_path = dirname(__DIR__) . '/assets/img/Official-Logo-UTHM-2026.png';
    if (file_exists($logo_path)) {
        return 'data:image/png;base64,' . base64_encode(file_get_contents($logo_path));
    }
    return '';
}

/**
 * Fetch the latest semester metadata for official headers.
 */
function psm_report_active_semester($conn) {
    $sem_query = "SELECT semester_id, academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_res = @mysqli_query($conn, $sem_query);
    $row = ($sem_res) ? mysqli_fetch_assoc($sem_res) : null;
    return [
        'semester_id' => $row ? intval($row['semester_id']) : 0,
        'academic_year' => $row ? $row['academic_year'] : '2026/2027',
        'semester_no' => $row ? $row['semester_no'] : '1'
    ];
}

/**
 * Resolve the exact semester metadata for a report header.
 * Priority:
 *   1. Explicit $semester_id selected by the user (if > 0)
 *   2. Semester linked to $course_code via course_section (most recent offering)
 *   3. Fallback to latest active semester
 */
function psm_report_resolve_semester($conn, $semester_id = 0, $course_code = '') {
    $semester_id = intval($semester_id);
    if ($semester_id > 0) {
        $st = mysqli_prepare($conn, "SELECT semester_id, academic_year, semester_no FROM semester WHERE semester_id = ? LIMIT 1");
        if ($st) {
            mysqli_stmt_bind_param($st, "i", $semester_id);
            mysqli_stmt_execute($st);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
            mysqli_stmt_close($st);
            if ($r) {
                return [
                    'semester_id' => intval($r['semester_id']),
                    'academic_year' => $r['academic_year'],
                    'semester_no' => $r['semester_no']
                ];
            }
        }
    }

    $course_code = trim((string)$course_code);
    if ($course_code !== '') {
        $st = mysqli_prepare($conn, "
            SELECT s.semester_id, s.academic_year, s.semester_no
            FROM course_section cs
            JOIN semester s ON cs.semester_id = s.semester_id
            WHERE cs.course_code = ?
            ORDER BY s.academic_year DESC, s.semester_no DESC
            LIMIT 1
        ");
        if ($st) {
            mysqli_stmt_bind_param($st, "s", $course_code);
            mysqli_stmt_execute($st);
            $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
            mysqli_stmt_close($st);
            if ($r) {
                return [
                    'semester_id' => intval($r['semester_id']),
                    'academic_year' => $r['academic_year'],
                    'semester_no' => $r['semester_no']
                ];
            }
        }
    }

    return psm_report_active_semester($conn);
}

/**
 * Verify whether a cached session PDF file on disk is still current with the latest template and DB/file timestamps.
 */
function psm_is_cached_report_fresh($conn, $session_id, $file_path) {
    if (!file_exists($file_path) || filesize($file_path) <= 1000) {
        return false;
    }
    $pdf_mtime = filemtime($file_path);
    if ($pdf_mtime < PSM_REPORT_FORMAT_EPOCH) {
        return false;
    }

    // Check if any attendance timestamp or short_leave timestamp occurred after PDF generation
    $st = mysqli_prepare($conn, "SELECT UNIX_TIMESTAMP(MAX(timestamp)) as max_ts FROM attendance_record WHERE session_id = ?");
    if ($st) {
        mysqli_stmt_bind_param($st, "i", $session_id);
        mysqli_stmt_execute($st);
        $r = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
        mysqli_stmt_close($st);
        if (!empty($r['max_ts']) && intval($r['max_ts']) > $pdf_mtime) {
            return false;
        }
    }

    $sl_st = mysqli_prepare($conn, "SELECT UNIX_TIMESTAMP(MAX(GREATEST(leave_time, IFNULL(return_time, leave_time)))) as max_sl FROM temporary_leave WHERE session_id = ?");
    if ($sl_st) {
        mysqli_stmt_bind_param($sl_st, "i", $session_id);
        mysqli_stmt_execute($sl_st);
        $r = mysqli_fetch_assoc(mysqli_stmt_get_result($sl_st));
        mysqli_stmt_close($sl_st);
        if (!empty($r['max_sl']) && intval($r['max_sl']) > $pdf_mtime) {
            return false;
        }
    }

    // Invalidate cache if an alert was dismissed or attendance was manually edited/unticked
    $dismissed_tracker = sys_get_temp_dir() . "/psm_dismissed_alerts_" . $session_id . ".json";
    if (file_exists($dismissed_tracker) && filemtime($dismissed_tracker) > $pdf_mtime) {
        return false;
    }
    $dirty_marker = sys_get_temp_dir() . "/psm_report_dirty_" . $session_id;
    if (file_exists($dirty_marker) && filemtime($dirty_marker) > $pdf_mtime) {
        return false;
    }

    return true;
}

/**
 * Shared DomPDF stylesheet across single-session, multi-session, student, course, and faculty reports.
 */
function psm_report_common_css() {
    return <<<'CSS'
        @page {
            margin: 40px 40px 60px 40px;
        }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            font-size: 11px;
            color: #111;
            background: #fff;
        }
        .thick-divider {
            border-bottom: 2px solid #000;
            margin: 10px 0;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td {
            vertical-align: top;
            border: none;
        }
        .header-logo {
            width: 250px;
        }
        .header-title {
            text-align: right;
            font-size: 10px;
            text-transform: uppercase;
        }
        .header-title h2 {
            margin: 0 0 5px 0;
            font-size: 12px;
            font-weight: bold;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }
        .meta-table td {
            padding: 2px 0;
            border: none;
            vertical-align: top;
        }
        .meta-col-label { width: 120px; }
        .meta-col-colon { width: 15px; }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
            margin-bottom: 15px;
        }
        .data-table th, .data-table td {
            border: 1px solid #d1d5db;
            padding: 5px 6px;
            font-size: 9.5px;
            vertical-align: middle;
        }
        .data-table th {
            background-color: #000080;
            color: #ffffff;
            font-weight: bold;
            text-align: left;
            text-transform: uppercase;
        }
        .data-table th.center, .data-table td.center { text-align: center; }
        .data-table tbody tr:nth-child(even) { background-color: #f9fafb; }
        .student-thumb {
            max-width: 50px;
            max-height: 62px;
            width: auto;
            height: auto;
            border-radius: 3px;
            border: 1px solid #d1d5db;
            display: block;
            margin: 0 auto;
        }
        .no-photo-badge {
            display: inline-block;
            font-size: 8px;
            color: #6b7280;
            background: #f3f4f6;
            padding: 2px 4px;
            border-radius: 3px;
            border: 1px dashed #d1d5db;
        }
        .data-table tfoot td {
            background-color: #ffffff;
            font-weight: bold;
            text-align: right;
            padding: 8px;
            border: 1px solid #d1d5db;
        }
        .note-section {
            font-size: 10px;
            margin-top: 10px;
        }
        .note-section strong {
            font-size: 11px;
        }
        footer {
            position: fixed;
            bottom: -30px;
            left: 0;
            right: 0;
            font-size: 9px;
            color: #333;
            display: table;
            width: 100%;
        }
        .footer-left { display: table-cell; text-align: left; }
        .footer-right { display: table-cell; text-align: right; }
        .page-number:before {
            content: "Page " counter(page);
        }
        .page-break { page-break-before: always; }
        .seat-map-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 4px;
            margin: 0 auto 15px auto;
        }
        .lecturer-desk-bar {
            background: #fef3c7;
            border: 1px solid #f59e0b;
            color: #92400e;
            font-weight: bold;
            text-align: center;
            padding: 6px;
            margin: 0 auto 10px auto;
            width: 60%;
            font-size: 9.5px;
            border-radius: 4px;
            letter-spacing: 0.05em;
        }
        .insight-box {
            border: 1px solid #d1d5db;
            border-radius: 5px;
            padding: 9px 11px;
            margin: 10px 0 12px 0;
            background: #f8fafc;
        }
        .insight-title {
            font-size: 9.5px;
            font-weight: bold;
            color: #000080;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 7px;
        }
        .kpi-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 6px 0;
            margin: 0 -6px 8px -6px;
        }
        .kpi-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 6px 8px;
            text-align: center;
            width: 25%;
        }
        .kpi-val {
            font-size: 14px;
            font-weight: bold;
            color: #0f172a;
        }
        .kpi-lbl {
            font-size: 8px;
            color: #64748b;
            text-transform: uppercase;
            margin-top: 2px;
        }
        .stacked-bar {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
            height: 16px;
            border-radius: 3px;
            overflow: hidden;
        }
        .chart-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
        }
        .chart-table td {
            padding: 2.5px 4px;
            font-size: 8.5px;
            vertical-align: middle;
            border: none;
        }
        .bar-track {
            width: 100%;
            background: #e2e8f0;
            height: 10px;
            border-radius: 3px;
        }
        .bar-fill {
            height: 10px;
            border-radius: 3px;
        }
CSS;
}

/**
 * Render the full new-format exam session report body (Attendance + Ref/Captured Photos + Short Leaves + Seat Map + Security Incident Log).
 * Returns HTML string or null if the session is not found.
 */
function psm_render_session_report_body($conn, $session_id, $logo_base64, $academic_year, $semester_no, $selected_sem_id = 0) {
    $session_id = intval($session_id);
    $web_root = dirname(__DIR__);
    $project_root = dirname($web_root);

    if (function_exists('ensure_exam_hall_layout_grid_column')) {
        ensure_exam_hall_layout_grid_column($conn);
    }
    if (function_exists('ensure_attendance_leave_column')) {
        ensure_attendance_leave_column($conn);
    }
    if (function_exists('ensure_registered_course_section_column')) {
        ensure_registered_course_section_column($conn);
    }

    // 1. Fetch Exam Details & Hall Dimensions + Custom Seat Layout Grid
    $exam_query = "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, hs.is_auto_start, hs.auto_start_time,
                          c.course_name, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols, eh.layout_grid
                   FROM exam_session es
                   JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                   JOIN course c ON es.course_code = c.course_code
                   LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
                   WHERE es.session_id = ?";
    $stmt = mysqli_prepare($conn, $exam_query);
    if (!$stmt) return null;
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $exam = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$exam) return null;

    // Resolve accurate semester for this session (selected semester > course's semester > active semester)
    $resolved_sem = psm_report_resolve_semester($conn, $selected_sem_id, $exam['course_code'] ?? '');
    if (!empty($resolved_sem['academic_year'])) {
        $academic_year = $resolved_sem['academic_year'];
        $semester_no = $resolved_sem['semester_no'];
    }

    // 2. Fetch Assigned Invigilators
    $inv_query = "SELECT u.name, si.role
                  FROM session_invigilator si
                  JOIN invigilator i ON si.invigilator_id = i.invigilator_id
                  JOIN users u ON i.user_id = u.user_id
                  WHERE si.session_id = ?
                  ORDER BY (si.role = 'Chief Invigilator') DESC, u.name ASC";
    $inv_stmt = mysqli_prepare($conn, $inv_query);
    $invigilator_list = [];
    $chief_name = '';
    if ($inv_stmt) {
        mysqli_stmt_bind_param($inv_stmt, "i", $session_id);
        mysqli_stmt_execute($inv_stmt);
        $inv_res = mysqli_stmt_get_result($inv_stmt);
        while ($inv_row = mysqli_fetch_assoc($inv_res)) {
            $invigilator_list[] = $inv_row['name'] . " (" . $inv_row['role'] . ")";
            if ($chief_name === '' && stripos((string)$inv_row['role'], 'chief') !== false && stripos((string)$inv_row['role'], 'assistant') === false) {
                $chief_name = $inv_row['name'];
            }
        }
        mysqli_stmt_close($inv_stmt);
    }
    $invigilators_text = count($invigilator_list) > 0 ? implode(', ', $invigilator_list) : 'None Assigned';

    // 3. Fetch Attendance Records, Seat Numbers, Leave Time & Section
    $attn_query = "SELECT ar.timestamp, ar.leave_time, ar.status, s.matric_id, s.user_id, u.name, esat.seat_number, sec.section_code,
                          ar.manual_tick_by_user_id, mu.name AS manual_by_name,
                          EXISTS(SELECT 1 FROM recognition_event re WHERE re.session_id = ar.session_id AND re.matric_id COLLATE utf8mb4_general_ci = ar.matric_id COLLATE utf8mb4_general_ci AND re.event_type = 'success') AS has_face_event
                   FROM attendance_record ar
                   JOIN student s ON ar.matric_id = s.matric_id
                   JOIN users u ON s.user_id = u.user_id
                   LEFT JOIN users mu ON ar.manual_tick_by_user_id = mu.user_id
                   LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
                   LEFT JOIN (
                       SELECT rc.matric_id, rc.course_code, MAX(cs.section_code) AS section_code
                       FROM registered_course rc
                       LEFT JOIN course_section cs ON rc.section_id = cs.section_id
                       GROUP BY rc.matric_id, rc.course_code
                   ) sec ON sec.matric_id = ar.matric_id AND sec.course_code = ?
                   WHERE ar.session_id = ?
                   ORDER BY (esat.seat_number IS NULL), CAST(esat.seat_number AS UNSIGNED) ASC, u.name ASC";
    $attn_stmt = mysqli_prepare($conn, $attn_query);
    mysqli_stmt_bind_param($attn_stmt, "si", $exam['course_code'], $session_id);
    mysqli_stmt_execute($attn_stmt);
    $attendance_result = mysqli_stmt_get_result($attn_stmt);

    $total_students = 0;
    $present_students = 0;
    $left_hall_count = 0;
    $section_stats = [];
    $records = [];
    $exam_start_ts = strtotime($exam['exam_date'] . ' ' . $exam['start_time']);
    $exam_end_ts = !empty($exam['end_time']) ? strtotime($exam['exam_date'] . ' ' . $exam['end_time']) : $exam_start_ts + 7200;
    if ($exam_end_ts <= $exam_start_ts) $exam_end_ts = $exam_start_ts + 7200;
    $face_count = 0;
    $manual_count = 0;
    $late_count = 0;
    $checkin_times = [];
    $absent_names = [];
    while ($row = mysqli_fetch_assoc($attendance_result)) {
        $total_students++;
        $is_p = in_array(strtolower($row['status']), ['attend', 'present'], true);
        // Method: a successful recognition event means the face engine verified the student;
        // otherwise a present record with manual_tick_by_user_id was ticked by an invigilator.
        $row['method'] = '-';
        $row['late_min'] = null;
        if ($is_p) {
            if (!empty($row['has_face_event']) || empty($row['manual_tick_by_user_id'])) {
                $row['method'] = 'Face';
                $face_count++;
            } else {
                $row['method'] = 'Manual';
                $manual_count++;
            }
            if (!empty($row['timestamp'])) {
                $ts = strtotime($row['timestamp']);
                $checkin_times[] = $ts;
                if ($ts > $exam_start_ts + 60) {
                    $late_count++;
                    $row['late_min'] = (int)round(($ts - $exam_start_ts) / 60);
                }
            }
        } else {
            $absent_names[] = $row['name'];
        }
        $records[] = $row;
        if ($is_p) {
            $present_students++;
            if (!empty($row['leave_time'])) {
                $left_hall_count++;
            }
        }
        $sec_label = trim((string)($row['section_code'] ?? ''));
        if ($sec_label !== '') {
            if (!isset($section_stats[$sec_label])) {
                $section_stats[$sec_label] = ['total' => 0, 'present' => 0];
            }
            $section_stats[$sec_label]['total']++;
            if ($is_p) $section_stats[$sec_label]['present']++;
        }
    }
    mysqli_stmt_close($attn_stmt);
    ksort($section_stats);
    $absent_students = max(0, $total_students - $present_students);
    $attendance_rate = ($total_students > 0) ? round(($present_students / $total_students) * 100) : 0;
    $absent_rate = ($total_students > 0) ? (100 - $attendance_rate) : 0;

    // 3.5 Fetch Temporary Leave Log (if any)
    $short_leaves = [];
    $sl_stmt = mysqli_prepare($conn, "
        SELECT sl.leave_id, sl.matric_id, u.name, sl.leave_time, sl.return_time, sl.duration
        FROM temporary_leave sl
        JOIN student s ON sl.matric_id = s.matric_id
        JOIN users u ON s.user_id = u.user_id
        WHERE sl.session_id = ?
        ORDER BY sl.leave_time ASC
    ");
    if ($sl_stmt) {
        mysqli_stmt_bind_param($sl_stmt, "i", $session_id);
        mysqli_stmt_execute($sl_stmt);
        $sl_res = mysqli_stmt_get_result($sl_stmt);
        while ($sl_r = mysqli_fetch_assoc($sl_res)) {
            $short_leaves[] = $sl_r;
        }
        mysqli_stmt_close($sl_stmt);
    }

    // 4. Fetch Seat Allocation Grid Map (indexed by both r_c and seat_number)
    $seat_grid_map = [];
    $seat_num_map = [];
    $seat_query = "SELECT esat.seat_number, esat.grid_row, esat.grid_col, esat.matric_id, ar.status, u.name
                   FROM exam_seat esat
                   LEFT JOIN attendance_record ar ON esat.session_id = ar.session_id AND esat.matric_id = ar.matric_id
                   LEFT JOIN student s ON esat.matric_id = s.matric_id
                   LEFT JOIN users u ON s.user_id = u.user_id
                   WHERE esat.session_id = ?";
    $seat_stmt = mysqli_prepare($conn, $seat_query);
    if ($seat_stmt) {
        mysqli_stmt_bind_param($seat_stmt, "i", $session_id);
        mysqli_stmt_execute($seat_stmt);
        $seat_res = mysqli_stmt_get_result($seat_stmt);
        while ($s_row = mysqli_fetch_assoc($seat_res)) {
            $k = $s_row['grid_row'] . '_' . $s_row['grid_col'];
            $seat_grid_map[$k] = $s_row;
            if (!empty($s_row['seat_number'])) {
                $seat_num_map[(string)$s_row['seat_number']] = $s_row;
            }
        }
        mysqli_stmt_close($seat_stmt);
    }

    // Fetch Overlapping Seats from other sessions in the same hall at the same time
    $other_seats_map = [];
    $other_seat_num_map = [];
    if (!empty($exam['exam_hall_id']) && !empty($exam['exam_date']) && !empty($exam['start_time']) && !empty($exam['end_time'])) {
        $overlap_q = "SELECT seat.seat_number, seat.grid_row, seat.grid_col, c.course_code
                      FROM exam_session es
                      JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                      JOIN exam_seat seat ON es.session_id = seat.session_id
                      JOIN course c ON es.course_code = c.course_code
                      WHERE hs.exam_hall_id = ?
                      AND hs.exam_date = ?
                      AND (hs.start_time < CAST(? AS TIME) AND es.end_time > CAST(? AS TIME))
                      AND es.session_id != ?";
        $ov_stmt = mysqli_prepare($conn, $overlap_q);
        if ($ov_stmt) {
            mysqli_stmt_bind_param($ov_stmt, "isssi", $exam['exam_hall_id'], $exam['exam_date'], $exam['end_time'], $exam['start_time'], $session_id);
            mysqli_stmt_execute($ov_stmt);
            $ov_res = mysqli_stmt_get_result($ov_stmt);
            while ($ov = mysqli_fetch_assoc($ov_res)) {
                $other_seats_map[$ov['grid_row'] . '_' . $ov['grid_col']] = $ov['course_code'];
                if (!empty($ov['seat_number'])) {
                    $other_seat_num_map[(string)$ov['seat_number']] = $ov['course_code'];
                }
            }
            mysqli_stmt_close($ov_stmt);
        }
    }

    // 5. Fetch Security Alerts (respecting dismissed alerts)
    $alerts = [];
    $dismissed_file_tracker = sys_get_temp_dir() . "/psm_dismissed_alerts_" . $session_id . ".json";
    $dismissed_alerts = file_exists($dismissed_file_tracker) ? (json_decode(file_get_contents($dismissed_file_tracker), true) ?? []) : [];

    $alert_dirs = [
        "/app/shared/exam_session/" . $session_id . "/",
        $project_root . "/shared/exam_session/" . $session_id . "/",
        $web_root . "/shared/exam_session/" . $session_id . "/"
    ];
    $found_dir = null;
    foreach ($alert_dirs as $d) {
        if (is_dir($d)) { $found_dir = $d; break; }
    }
    if ($found_dir) {
        $files = glob($found_dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
        if ($files) {
            foreach ($files as $file) {
                $filename = basename($file);
                if (in_array($filename, $dismissed_alerts, true)) {
                    continue;
                }
                $type = (strpos($filename, 'unauthorized') !== false) ? 'Wrong Hall (Unauthorized)' : 'Unknown Individual';
                $mtime = filemtime($file);
                $src = psm_report_thumbnail_base64($file, 130, 96);
                if ($src) {
                    $alerts[] = [
                        'type' => $type,
                        'time' => date("g:i:s A", $mtime),
                        'ts' => $mtime,
                        'src' => $src
                    ];
                }
            }
            usort($alerts, function($a, $b) { return $a['ts'] - $b['ts']; });
        }
    }

    ob_start();
    ?>
    <table class="header-table">
        <tr>
            <td class="header-logo">
                <?php if ($logo_base64): ?>
                    <img src="<?= $logo_base64 ?>" style="height: 55px;" alt="UTHM Logo">
                <?php else: ?>
                    <h1 style="color: #000080; margin:0;">UTHM</h1>
                <?php endif; ?>
            </td>
            <td class="header-title">
                <h2>OFFICIAL EXAM ATTENDANCE REPORT</h2>
                SEMESTER : <?= htmlspecialchars($semester_no) ?><br>
                SESSION : <?= htmlspecialchars($academic_year) ?>
            </td>
        </tr>
    </table>

    <div class="thick-divider"></div>

    <table class="meta-table">
        <tr>
            <td class="meta-col-label">Course Code</td>
            <td class="meta-col-colon">:</td>
            <td><strong><?= htmlspecialchars($exam['course_code']) ?></strong></td>
        </tr>
        <tr>
            <td class="meta-col-label">Course Name</td>
            <td class="meta-col-colon">:</td>
            <td><strong><?= htmlspecialchars(strtoupper($exam['course_name'])) ?></strong></td>
        </tr>
        <tr>
            <td class="meta-col-label">Examination Date</td>
            <td class="meta-col-colon">:</td>
            <td><?= date("d F Y", strtotime($exam['exam_date'])) ?></td>
        </tr>
        <tr>
            <td class="meta-col-label">Time &amp; Location</td>
            <td class="meta-col-colon">:</td>
            <td><?= date("g:i A", strtotime($exam['start_time'])) ?> - <?= date("g:i A", strtotime($exam['end_time'])) ?> @ <?= htmlspecialchars(strtoupper($exam['location'] ?? 'UNASSIGNED')) ?> (Capacity: <?= intval($exam['capacity'] ?? 0) ?>)</td>
        </tr>
        <tr>
            <td class="meta-col-label">Invigilators</td>
            <td class="meta-col-colon">:</td>
            <td><?= htmlspecialchars($invigilators_text) ?></td>
        </tr>
    </table>

    <div class="thick-divider"></div>

    <!-- SESSION ANALYTICS & INSIGHTS -->
    <div class="insight-box">
        <div class="insight-title">Attendance Summary &amp; Visual Insights</div>
        <table class="kpi-table">
            <tr>
                <td class="kpi-card">
                    <div class="kpi-val"><?= $total_students ?></div>
                    <div class="kpi-lbl">Total Enrolled</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-val" style="color: #047857;"><?= $present_students ?> (<?= $attendance_rate ?>%)</div>
                    <div class="kpi-lbl">Present &amp; Verified</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-val" style="color: #b91c1c;"><?= $absent_students ?> (<?= $absent_rate ?>%)</div>
                    <div class="kpi-lbl">Absent</div>
                </td>
                <td class="kpi-card">
                    <div class="kpi-val" style="color: #1d4ed8;"><?= count($short_leaves) ?> / <?= count($alerts) ?></div>
                    <div class="kpi-lbl">Short Leaves / Alerts</div>
                </td>
            </tr>
        </table>

        <!-- Plain-language session summary -->
        <?php
            $longest_leave = 0;
            $not_returned = 0;
            foreach ($short_leaves as $sl_x) {
                if ($sl_x['return_time']) $longest_leave = max($longest_leave, intval($sl_x['duration']));
                else $not_returned++;
            }
            $summary_lines = [];
            $summary_lines[] = "{$present_students} of {$total_students} students were present ({$attendance_rate}%)" . ($absent_students > 0 ? " and {$absent_students} absent" : " and no student was absent") . ".";
            if ($absent_students > 0) {
                $shown = array_slice(array_map('strtoupper', $absent_names), 0, 5);
                $summary_lines[] = "Absent: " . implode(', ', $shown) . (count($absent_names) > 5 ? ' and ' . (count($absent_names) - 5) . ' more' : '') . ".";
            }
            if ($present_students > 0) {
                $summary_lines[] = "{$face_count} student" . ($face_count === 1 ? ' was' : 's were') . " verified by face recognition" . ($manual_count > 0 ? " and {$manual_count} " . ($manual_count === 1 ? 'was' : 'were') . " marked manually by an invigilator" : " and none was marked manually") . ".";
                $summary_lines[] = $late_count > 0 ? "{$late_count} student" . ($late_count === 1 ? '' : 's') . " checked in after the exam started (" . date('g:i A', $exam_start_ts) . ")." : "All present students checked in before the exam started.";
            }
            if (count($short_leaves) > 0) {
                $summary_lines[] = count($short_leaves) . " temporary leave" . (count($short_leaves) === 1 ? '' : 's') . " recorded" . ($longest_leave > 0 ? ", the longest {$longest_leave} min" : '') . ($not_returned > 0 ? ", {$not_returned} not returned" : '') . ".";
            }
            $summary_lines[] = count($alerts) > 0 ? count($alerts) . " security alert" . (count($alerts) === 1 ? '' : 's') . " (unknown or unauthorised person) — see Appendix A." : "No security alert was raised.";
        ?>
        <div style="font-size: 8.5px; color: #334155; font-weight: bold; margin: 2px 0 3px 0;">Session Summary</div>
        <ul style="margin: 0 0 8px 0; padding-left: 14px; font-size: 9.5px; color: #1e293b; line-height: 1.45;">
            <?php foreach ($summary_lines as $sline): ?><li><?= htmlspecialchars($sline) ?></li><?php endforeach; ?>
        </ul>

        <?php if ($total_students > 0): ?>
        <table style="width: 100%; border-collapse: collapse; margin-bottom: 6px;">
            <tr>
                <td style="width: 66%; vertical-align: top; padding-right: 8px;">
                    <div style="font-size: 8.5px; color: #334155; font-weight: bold; margin-bottom: 3px;">Check-in Timeline</div>
                    <?= psm_chart_checkin_timeline($checkin_times, $exam_start_ts, $exam_end_ts, $total_students, 460, 170) ?>
                </td>
                <td style="width: 34%; vertical-align: top;">
                    <div style="font-size: 8.5px; color: #334155; font-weight: bold; margin-bottom: 3px;">How Attendance Was Confirmed</div>
                    <table style="width: 100%; border-collapse: collapse;">
                        <tr>
                            <td style="width: 112px; vertical-align: middle;">
                                <?= psm_chart_donut([['Face', $face_count, '#10b981'], ['Manual', $manual_count, '#6366f1'], ['Absent', $absent_students, '#ef4444']], $attendance_rate . '%', 'present', 110) ?>
                            </td>
                            <td style="vertical-align: middle; font-size: 8.5px; color: #334155; line-height: 1.9;">
                                <span style="display: inline-block; width: 8px; height: 8px; background: #10b981;"></span> Face <strong><?= $face_count ?></strong><br>
                                <span style="display: inline-block; width: 8px; height: 8px; background: #6366f1;"></span> Manual <strong><?= $manual_count ?></strong><br>
                                <span style="display: inline-block; width: 8px; height: 8px; background: #ef4444;"></span> Absent <strong><?= $absent_students ?></strong>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
        <?php endif; ?>

        <!-- Section Attendance Comparison Chart -->
        <?php if (count($section_stats) > 0): ?>
        <div style="margin-top: 4px;">
            <div style="font-size: 8.5px; color: #334155; font-weight: bold; margin-bottom: 2px;">Attendance Rate by Section</div>
            <table class="chart-table">
                <?php foreach ($section_stats as $sec_name => $s_stat):
                    $s_pct = $s_stat['total'] > 0 ? round(($s_stat['present'] / $s_stat['total']) * 100) : 0;
                    $s_bar_color = $s_pct >= 80 ? '#10b981' : ($s_pct >= 50 ? '#f59e0b' : '#ef4444');
                ?>
                <tr>
                    <td style="width: 68px; color: #475569; font-weight: bold;">Sec <?= htmlspecialchars($sec_name) ?></td>
                    <td>
                        <div class="bar-track">
                            <?php if ($s_pct > 0): ?>
                            <div class="bar-fill" style="width: <?= $s_pct ?>%; background: <?= $s_bar_color ?>;"></div>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="width: 72px; text-align: right; color: #1e293b; font-weight: bold;"><?= $s_stat['present'] ?>/<?= $s_stat['total'] ?> (<?= $s_pct ?>%)</td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <table class="data-table">
        <thead>
            <tr>
                <th class="center" style="width: 4%;">NO.</th>
                <th class="center" style="width: 6%;">SEAT</th>
                <th class="center" style="width: 11%;">REF PHOTO</th>
                <th class="center" style="width: 11%;">CAPTURED</th>
                <th style="width: 12%;">MATRIC NO</th>
                <th style="width: 20%;">STUDENT NAME</th>
                <th class="center" style="width: 9%;">STATUS</th>
                <th class="center" style="width: 9%;">METHOD</th>
                <th class="center" style="width: 9%;">TIME ENTRY</th>
                <th class="center" style="width: 9%;">LEAVE TIME</th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php $count = 1; foreach ($records as $rec):
                    $stat = strtoupper(htmlspecialchars($rec['status']));
                    $is_present = ($stat === 'ATTEND' || $stat === 'PRESENT');
                    $ref_img = psm_report_student_ref_img($rec['user_id']);
                    $cap_img = $is_present ? psm_report_student_cap_img($session_id, $rec['user_id']) : '';
                ?>
                <tr>
                    <td class="center"><?= $count++ ?>.</td>
                    <td class="center" style="font-weight: bold; font-size: 11px;"><?= htmlspecialchars($rec['seat_number'] ?? '-') ?></td>
                    <td class="center">
                        <?php if ($ref_img): ?>
                            <img src="<?= $ref_img ?>" class="student-thumb" alt="Ref">
                        <?php else: ?>
                            <span class="no-photo-badge">No Ref Photo</span>
                        <?php endif; ?>
                    </td>
                    <td class="center">
                        <?php if ($cap_img): ?>
                            <img src="<?= $cap_img ?>" class="student-thumb" alt="Captured">
                        <?php else: ?>
                            <span class="no-photo-badge"><?= $is_present ? 'No Snapshot' : 'Absent' ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= strtoupper(htmlspecialchars($rec['matric_id'])) ?></td>
                    <td><?= strtoupper(htmlspecialchars($rec['name'])) ?></td>
                    <td class="center">
                        <?php if ($is_present): ?>
                            <span style="color: #047857; font-weight: bold;">PRESENT</span>
                        <?php else: ?>
                            <span style="color: #b91c1c; font-weight: bold;"><?= $stat ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="center" style="font-size: 9px;">
                        <?php if ($rec['method'] === 'Face'): ?>
                            <span style="color: #047857; font-weight: bold;">FACE</span>
                        <?php elseif ($rec['method'] === 'Manual'): ?>
                            <span style="color: #4338ca; font-weight: bold;">MANUAL</span>
                            <?php if (!empty($rec['manual_by_name'])): ?><br><span style="font-size: 7px; color: #64748b;">by <?= htmlspecialchars($rec['manual_by_name']) ?></span><?php endif; ?>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                    <td class="center" style="font-size: 9px;">
                        <?= $rec['timestamp'] ? date("g:i:s A", strtotime($rec['timestamp'])) : '-' ?>
                        <?php if ($rec['late_min'] !== null): ?><br><span style="font-size: 7px; color: #b45309; font-weight: bold;">late <?= $rec['late_min'] ?> min</span><?php endif; ?>
                    </td>
                    <td class="center" style="font-size: 9px;"><?= !empty($rec['leave_time']) ? date("g:i:s A", strtotime($rec['leave_time'])) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="10" class="center">No students registered for this session.</td></tr>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="7" style="text-align: right;">TOTAL STUDENTS PRESENT</td>
                <td colspan="3" class="center"><?= $present_students ?> / <?= $total_students ?> (<?= $attendance_rate ?>%)</td>
            </tr>
        </tfoot>
    </table>

    <?php if (count($short_leaves) > 0): ?>
    <div style="margin-top: 12px;">
        <strong style="font-size: 10.5px; color: #000080;">SHORT LEAVE LOG</strong>
        <div style="margin-top: 6px; page-break-inside: avoid;">
            <div style="font-size: 8.5px; color: #334155; font-weight: bold; margin-bottom: 3px;">
                Temporary Leave Timeline
                <span style="font-weight: normal; color: #64748b;">(<span style="display: inline-block; width: 7px; height: 7px; background: #3b82f6;"></span> returned &nbsp; <span style="display: inline-block; width: 7px; height: 7px; background: #f59e0b;"></span> longer than 15 min &nbsp; <span style="display: inline-block; width: 7px; height: 7px; background: #ef4444;"></span> not returned)</span>
            </div>
            <?= psm_chart_leave_timeline(array_map(function ($sl_c) {
                $nm = strtoupper($sl_c['name']);
                if (strlen($nm) > 26) $nm = substr($nm, 0, 25) . '…';
                return [$nm, strtotime($sl_c['leave_time']), $sl_c['return_time'] ? strtotime($sl_c['return_time']) : null];
            }, $short_leaves), $exam_start_ts, $exam_end_ts) ?>
        </div>
        <table class="data-table" style="margin-top: 6px;">
            <thead>
                <tr>
                    <th class="center" style="width: 6%;">NO.</th>
                    <th style="width: 16%;">MATRIC NO</th>
                    <th style="width: 30%;">STUDENT NAME</th>
                    <th class="center" style="width: 16%;">LEAVE TIME</th>
                    <th class="center" style="width: 16%;">RETURN TIME</th>
                    <th class="center" style="width: 16%;">DURATION</th>
                </tr>
            </thead>
            <tbody>
                <?php $sl_idx = 1; foreach ($short_leaves as $sl): ?>
                <tr>
                    <td class="center"><?= $sl_idx++ ?>.</td>
                    <td><?= strtoupper(htmlspecialchars($sl['matric_id'])) ?></td>
                    <td><?= strtoupper(htmlspecialchars($sl['name'])) ?></td>
                    <td class="center"><?= date("g:i:s A", strtotime($sl['leave_time'])) ?></td>
                    <td class="center"><?= $sl['return_time'] ? date("g:i:s A", strtotime($sl['return_time'])) : 'Still Away' ?></td>
                    <td class="center"><?= !is_null($sl['duration']) ? (intval($sl['duration']) . ' min' . (intval($sl['duration']) === 1 ? '' : 's')) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="note-section">
        <strong>Note :</strong><br>
        If any attendance discrepancies are found, please do amend immediately. Please refer to Section 2 for the hall seat layout and Appendix A for unresolved security anomalies detected during this session.
    </div>

    <!-- SECTION 2: SEAT ALLOCATION & ATTENDANCE MAP -->
    <div class="page-break"></div>

    <table class="header-table">
        <tr>
            <td class="header-logo">
                <?php if ($logo_base64): ?>
                    <img src="<?= $logo_base64 ?>" style="height: 55px;" alt="UTHM Logo">
                <?php else: ?>
                    <h1 style="color: #000080; margin:0;">UTHM</h1>
                <?php endif; ?>
            </td>
            <td class="header-title">
                <h2>HALL SEAT ALLOCATION &amp; ATTENDANCE MAP</h2>
                HALL : <?= htmlspecialchars(strtoupper($exam['location'] ?? 'UNASSIGNED')) ?><br>
                COURSE : <?= htmlspecialchars($exam['course_code']) ?>
            </td>
        </tr>
    </table>
    <div class="thick-divider"></div>

    <table style="width: 100%; border-collapse: collapse; margin-bottom: 10px; font-size: 8.5px;">
        <tr>
            <td style="width: 20%; text-align: center;">
                <span style="display: inline-block; width: 10px; height: 10px; background: #ecfdf5; border: 1px solid #10b981; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Present</strong>
            </td>
            <td style="width: 20%; text-align: center;">
                <span style="display: inline-block; width: 10px; height: 10px; background: #fef2f2; border: 1px solid #ef4444; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Absent</strong>
            </td>
            <td style="width: 20%; text-align: center;">
                <span style="display: inline-block; width: 10px; height: 10px; background: #f3f4f6; border: 1px solid #9ca3af; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Other Session</strong>
            </td>
            <td style="width: 20%; text-align: center;">
                <span style="display: inline-block; width: 10px; height: 10px; background: #ffffff; border: 1px dashed #d1d5db; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Empty Seat</strong>
            </td>
            <td style="width: 20%; text-align: center;">
                <span style="display: inline-block; width: 10px; height: 10px; background: #e2e8f0; border: 1px solid #cbd5e1; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Non-Seat Space</strong>
            </td>
        </tr>
    </table>

    <?php
    $hall_layout = psm_build_hall_layout(
        $exam['location'] ?? '',
        intval($exam['layout_rows'] ?? 0),
        intval($exam['layout_cols'] ?? 0),
        $exam['layout_grid'] ?? null
    );
    $layout_rows = intval($hall_layout['rows'] ?? 0);
    $layout_cols = intval($hall_layout['cols'] ?? 0);
    $cells_map = $hall_layout['cells'] ?? [];
    $top_landmarks = $hall_layout['top_landmarks'] ?? [];
    $bottom_landmarks = $hall_layout['bottom_landmarks'] ?? [];

    // Automatically compact font & cell spacing for wide halls (e.g., F2 Atas 21 cols, DSI 27 cols)
    $is_dense = ($layout_cols > 15);
    $is_ultra_dense = ($layout_cols > 22);
    $cell_pad = $is_ultra_dense ? '1.5px 1px' : ($is_dense ? '2.5px 1px' : '5px 2px');
    $seat_num_fs = $is_ultra_dense ? '6px' : ($is_dense ? '7px' : '9px');
    $matric_fs = $is_ultra_dense ? '5px' : ($is_dense ? '5.8px' : '7.5px');
    $status_fs = $is_ultra_dense ? '4.5px' : ($is_dense ? '5.2px' : '6.5px');
    $table_spacing = $is_ultra_dense ? '1px' : ($is_dense ? '2px' : '4px');
    // Large halls (e.g. F2 Upper 41 x 21): compact one-page map with seat numbers only and a fixed row
    // height computed from the space left on the A4 page; matric numbers stay in the attendance table.
    $is_large_hall = ($layout_rows > 20 || $layout_rows * $layout_cols > 320);
    $compact_row_h = 0;
    if ($is_large_hall) {
        $landmark_count = max(1, count($top_landmarks) + count($bottom_landmarks));
        $avail_h = 1123 - 40 - 60 - 120 - 34 - 30 * $landmark_count - 70;   // page - margins - header - legend - landmarks - note/safety
        $compact_row_h = max(9, min(26, (int)floor($avail_h / max(1, $layout_rows)) - 1));
        $cell_pad = '0';
        $table_spacing = '1px';
        $seat_num_fs = $compact_row_h >= 16 ? '7px' : '6px';
    }
    $cell_h_style = $is_large_hall ? "height: {$compact_row_h}px; line-height: {$compact_row_h}px;" : '';
    ?>

    <?php foreach ($top_landmarks as $lm): ?>
        <div class="lecturer-desk-bar"><?= htmlspecialchars($lm) ?></div>
    <?php endforeach; ?>
    <?php if (empty($top_landmarks) && empty($bottom_landmarks)): ?>
        <div class="lecturer-desk-bar">MEJA PENGAWAS / FRONT OF HALL</div>
    <?php endif; ?>

    <?php if ($layout_rows > 0 && $layout_cols > 0): ?>
        <?php if ($is_large_hall): ?>
            <div style="text-align: center; font-size: 8px; color: #64748b; margin: -4px 0 4px 0;">Compact view for a large hall (<?= $layout_rows ?> rows &times; <?= $layout_cols ?> columns): seats show the seat number only; matric numbers are listed in the attendance table.</div>
        <?php endif; ?>
        <table class="seat-map-table" style="border-spacing: <?= $table_spacing ?>; table-layout: fixed;<?= $is_large_hall ? ' margin-bottom: 4px;' : '' ?>">
            <?php for ($r = 1; $r <= $layout_rows; $r++): ?>
                <tr>
                    <?php for ($c = 1; $c <= $layout_cols; $c++):
                        $key = $r . '_' . $c;
                        $cell_def = $cells_map[$key] ?? ['kind' => 'seat', 'seat' => (($c - 1) * $layout_rows + $r)];
                        $cell_kind = $cell_def['kind'] ?? 'seat';

                        if ($cell_kind === 'non_seat'):
                    ?>
                            <td style="background: #e2e8f0; border: 1px solid #cbd5e1; padding: <?= $cell_pad ?>; border-radius: 2px; <?= $cell_h_style ?>"><?= $is_large_hall ? '' : '&nbsp;' ?></td>
                    <?php
                            continue;
                        endif;

                        $seat_num = $cell_def['seat'] ?? (($c - 1) * $layout_rows + $r);
                        $seat_str = (string)$seat_num;
                        $st = $seat_grid_map[$key] ?? ($seat_num_map[$seat_str] ?? null);
                        $other_code = $other_seats_map[$key] ?? ($other_seat_num_map[$seat_str] ?? null);
                    ?>
                        <?php if ($st):
                            $is_present = (strtolower($st['status'] ?? '') == 'attend' || strtolower($st['status'] ?? '') == 'present');
                            $seat_bg = $is_present ? '#ecfdf5' : '#fef2f2';
                            $seat_border = $is_present ? '#10b981' : '#ef4444';
                            $seat_color = $is_present ? '#047857' : '#b91c1c';
                            $status_label = $is_present ? ($is_dense ? 'P' : 'PRESENT') : ($is_dense ? 'A' : 'ABSENT');
                        ?>
                            <?php if ($is_large_hall): ?>
                            <td class="seat-cell" style="background: <?= $seat_bg ?>; border: 1px solid <?= $seat_border ?>; padding: 0; text-align: center; border-radius: 2px; vertical-align: middle; overflow: hidden; font-weight: bold; font-size: <?= $seat_num_fs ?>; color: <?= $seat_color ?>; <?= $cell_h_style ?>"><?= htmlspecialchars($st['seat_number'] ?? $seat_str) ?></td>
                            <?php else: ?>
                            <td class="seat-cell" style="background: <?= $seat_bg ?>; border: 1px solid <?= $seat_border ?>; padding: <?= $cell_pad ?>; text-align: center; border-radius: 3px; vertical-align: middle; overflow: hidden;">
                                <div style="font-weight: bold; font-size: <?= $seat_num_fs ?>; color: <?= $seat_color ?>; line-height: 1.1;">
                                    <?= $is_dense ? '' : 'Seat ' ?><?= htmlspecialchars($st['seat_number'] ?? $seat_str) ?>
                                </div>
                                <div style="font-size: <?= $matric_fs ?>; color: #111; margin-top: 1px; font-weight: 600; line-height: 1.05;">
                                    <?= htmlspecialchars($st['matric_id'] ?? '') ?>
                                </div>
                                <div style="font-size: <?= $status_fs ?>; color: <?= $seat_color ?>; font-weight: bold; margin-top: 1px; line-height: 1;">
                                    <?= $status_label ?>
                                </div>
                            </td>
                            <?php endif; ?>
                        <?php elseif ($other_code && $is_large_hall): ?>
                            <td class="seat-cell" style="background: #f3f4f6; border: 1px solid #9ca3af; padding: 0; text-align: center; border-radius: 2px; vertical-align: middle; color: #4b5563; font-size: <?= $seat_num_fs ?>; <?= $cell_h_style ?>"><?= htmlspecialchars($seat_str) ?></td>
                        <?php elseif ($other_code): ?>
                            <td class="seat-cell" style="background: #f3f4f6; border: 1px solid #9ca3af; padding: <?= $cell_pad ?>; text-align: center; border-radius: 3px; vertical-align: middle; color: #4b5563; overflow: hidden;">
                                <div style="font-weight: bold; font-size: <?= $seat_num_fs ?>; line-height: 1.1;"><?= $is_dense ? '' : 'Seat ' ?><?= htmlspecialchars($seat_str) ?></div>
                                <div style="font-size: <?= $matric_fs ?>; color: #6b7280; font-weight: 500; line-height: 1.05;"><?= htmlspecialchars($other_code) ?></div>
                            </td>
                        <?php elseif ($is_large_hall): ?>
                            <td class="seat-cell" style="background: #ffffff; border: 1px dashed #d1d5db; padding: 0; text-align: center; border-radius: 2px; vertical-align: middle; color: #9ca3af; font-size: <?= $seat_num_fs ?>; <?= $cell_h_style ?>"><?= htmlspecialchars($seat_str) ?></td>
                        <?php else: ?>
                            <td class="seat-cell" style="background: #ffffff; border: 1px dashed #d1d5db; padding: <?= $cell_pad ?>; text-align: center; border-radius: 3px; vertical-align: middle; color: #9ca3af;">
                                <div style="font-size: <?= $seat_num_fs ?>; line-height: 1.1;"><?= $is_dense ? '' : 'Seat ' ?><?= htmlspecialchars($seat_str) ?></div>
                                <?php if (!$is_dense): ?>
                                    <div style="font-size: 6.5px; color: #d1d5db;">Empty</div>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    <?php endfor; ?>
                </tr>
            <?php endfor; ?>
        </table>
        <?php foreach ($bottom_landmarks as $lm): ?>
            <div class="lecturer-desk-bar" style="margin-top: 10px; margin-bottom: 0;"><?= htmlspecialchars($lm) ?></div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="text-align: center; color: #6b7280; font-size: 10px;">Physical seat layout is not configured for this hall.</p>
    <?php endif; ?>

    <?php if (count($alerts) > 0): ?>
    <div class="page-break"></div>

    <table class="header-table">
        <tr>
            <td class="header-logo">
                <?php if ($logo_base64): ?>
                    <img src="<?= $logo_base64 ?>" style="height: 55px;" alt="UTHM Logo">
                <?php else: ?>
                    <h1 style="color: #000080; margin:0;">UTHM</h1>
                <?php endif; ?>
            </td>
            <td class="header-title">
                <h2>APPENDIX A : SECURITY INCIDENT LOG</h2>
                SESSION : <?= $session_id ?>
            </td>
        </tr>
    </table>
    <div class="thick-divider"></div>

    <p style="font-size: 10px; margin-bottom: 12px;">The following individuals were captured by the AI monitoring system and remained unresolved at the closure of this examination session.</p>

    <table class="data-table" style="margin-top: 5px;">
        <thead>
            <tr>
                <th class="center" style="width: 6%;">NO.</th>
                <th class="center" style="width: 18%;">SNAPSHOT</th>
                <th style="width: 32%;">INCIDENT TYPE</th>
                <th class="center" style="width: 22%;">TIME DETECTED</th>
                <th style="width: 22%;">STATUS / ACTION</th>
            </tr>
        </thead>
        <tbody>
            <?php $a_idx = 1; foreach ($alerts as $alert): ?>
            <tr>
                <td class="center"><?= $a_idx++ ?>.</td>
                <td class="center">
                    <img src="<?= $alert['src'] ?>" style="max-height: 48px; max-width: 65px; border-radius: 3px; border: 1px solid #ef4444; display: block; margin: 0 auto;" alt="Snapshot">
                </td>
                <td><strong style="color: #b91c1c; font-size: 10px;"><?= htmlspecialchars($alert['type']) ?></strong></td>
                <td class="center" style="font-size: 9.5px;"><?= htmlspecialchars($alert['time']) ?></td>
                <td style="color: #6b7280; font-size: 9px;">Unresolved at session closure</td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}
