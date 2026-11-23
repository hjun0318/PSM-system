<?php
if (!defined('PSM_REPORT_RENDERER')) {
    http_response_code(403);
    exit('Forbidden');
}

// Bump this timestamp whenever the PDF report layout changes so older cached PDFs regenerate automatically.
define('PSM_REPORT_FORMAT_EPOCH', strtotime('2026-11-10 08:58:00'));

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
    $sem_query = "SELECT academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_res = @mysqli_query($conn, $sem_query);
    $row = ($sem_res) ? mysqli_fetch_assoc($sem_res) : null;
    return [
        'academic_year' => $row ? $row['academic_year'] : '2026/2027',
        'semester_no' => $row ? $row['semester_no'] : '1'
    ];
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

    $sl_st = mysqli_prepare($conn, "SELECT UNIX_TIMESTAMP(MAX(GREATEST(leave_time, IFNULL(return_time, leave_time)))) as max_sl FROM short_leave WHERE session_id = ?");
    if ($sl_st) {
        mysqli_stmt_bind_param($sl_st, "i", $session_id);
        mysqli_stmt_execute($sl_st);
        $r = mysqli_fetch_assoc(mysqli_stmt_get_result($sl_st));
        mysqli_stmt_close($sl_st);
        if (!empty($r['max_sl']) && intval($r['max_sl']) > $pdf_mtime) {
            return false;
        }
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
            margin: 0 auto 12px auto;
            width: 60%;
            font-size: 10px;
            border-radius: 4px;
            letter-spacing: 0.05em;
        }
CSS;
}

/**
 * Render the full new-format exam session report body (Attendance + Ref/Captured Photos + Short Leaves + Seat Map + Security Incident Log).
 * Returns HTML string or null if the session is not found.
 */
function psm_render_session_report_body($conn, $session_id, $logo_base64, $academic_year, $semester_no) {
    $session_id = intval($session_id);
    $web_root = dirname(__DIR__);
    $project_root = dirname($web_root);

    // 1. Fetch Exam Details & Hall Dimensions
    $exam_query = "SELECT es.*, c.course_name, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols
                   FROM exam_session es
                   JOIN course c ON es.course_code = c.course_code
                   LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
                   WHERE es.session_id = ?";
    $stmt = mysqli_prepare($conn, $exam_query);
    if (!$stmt) return null;
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $exam = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$exam) return null;

    // 2. Fetch Assigned Invigilators
    $inv_query = "SELECT u.name, si.role
                  FROM session_invigilator si
                  JOIN invigilator i ON si.invigilator_id = i.invigilator_id
                  JOIN users u ON i.user_id = u.user_id
                  WHERE si.session_id = ?
                  ORDER BY (si.role = 'Chief Invigilator') DESC, u.name ASC";
    $inv_stmt = mysqli_prepare($conn, $inv_query);
    $invigilator_list = [];
    if ($inv_stmt) {
        mysqli_stmt_bind_param($inv_stmt, "i", $session_id);
        mysqli_stmt_execute($inv_stmt);
        $inv_res = mysqli_stmt_get_result($inv_stmt);
        while ($inv_row = mysqli_fetch_assoc($inv_res)) {
            $invigilator_list[] = $inv_row['name'] . " (" . $inv_row['role'] . ")";
        }
        mysqli_stmt_close($inv_stmt);
    }
    $invigilators_text = count($invigilator_list) > 0 ? implode(', ', $invigilator_list) : 'None Assigned';

    // 3. Fetch Attendance Records & Seat Numbers
    $attn_query = "SELECT ar.timestamp, ar.status, s.matric_id, s.user_id, u.name, esat.seat_number
                   FROM attendance_record ar
                   JOIN student s ON ar.matric_id = s.matric_id
                   JOIN users u ON s.user_id = u.user_id
                   LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
                   WHERE ar.session_id = ?
                   ORDER BY (esat.seat_number IS NULL), CAST(esat.seat_number AS UNSIGNED) ASC, u.name ASC";
    $attn_stmt = mysqli_prepare($conn, $attn_query);
    mysqli_stmt_bind_param($attn_stmt, "i", $session_id);
    mysqli_stmt_execute($attn_stmt);
    $attendance_result = mysqli_stmt_get_result($attn_stmt);

    $total_students = 0;
    $present_students = 0;
    $records = [];
    while ($row = mysqli_fetch_assoc($attendance_result)) {
        $records[] = $row;
        $total_students++;
        if (in_array(strtolower($row['status']), ['attend', 'present'], true)) {
            $present_students++;
        }
    }
    mysqli_stmt_close($attn_stmt);
    $attendance_rate = ($total_students > 0) ? round(($present_students / $total_students) * 100) : 0;

    // 3.5 Fetch Short Leave Log (if any)
    $short_leaves = [];
    $sl_stmt = mysqli_prepare($conn, "
        SELECT sl.leave_id, sl.matric_id, u.name, sl.leave_time, sl.return_time, sl.duration
        FROM short_leave sl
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

    // 4. Fetch Seat Allocation Grid Map
    $seat_grid_map = [];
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
        }
        mysqli_stmt_close($seat_stmt);
    }

    // Fetch Overlapping Seats from other sessions in the same hall at the same time
    $other_seats_map = [];
    if (!empty($exam['exam_hall_id']) && !empty($exam['exam_date']) && !empty($exam['start_time']) && !empty($exam['end_time'])) {
        $overlap_q = "SELECT seat.grid_row, seat.grid_col, c.course_code
                      FROM exam_session es
                      JOIN exam_seat seat ON es.session_id = seat.session_id
                      JOIN course c ON es.course_code = c.course_code
                      WHERE es.exam_hall_id = ?
                      AND es.exam_date = ?
                      AND (es.start_time < CAST(? AS TIME) AND es.end_time > CAST(? AS TIME))
                      AND es.session_id != ?";
        $ov_stmt = mysqli_prepare($conn, $overlap_q);
        if ($ov_stmt) {
            mysqli_stmt_bind_param($ov_stmt, "isssi", $exam['exam_hall_id'], $exam['exam_date'], $exam['end_time'], $exam['start_time'], $session_id);
            mysqli_stmt_execute($ov_stmt);
            $ov_res = mysqli_stmt_get_result($ov_stmt);
            while ($ov = mysqli_fetch_assoc($ov_res)) {
                $other_seats_map[$ov['grid_row'] . '_' . $ov['grid_col']] = $ov['course_code'];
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

    <table class="data-table">
        <thead>
            <tr>
                <th class="center" style="width: 4%;">NO.</th>
                <th class="center" style="width: 7%;">SEAT</th>
                <th class="center" style="width: 13%;">REF PHOTO</th>
                <th class="center" style="width: 13%;">CAPTURED</th>
                <th style="width: 15%;">MATRIC NO</th>
                <th style="width: 26%;">STUDENT NAME</th>
                <th class="center" style="width: 10%;">STATUS</th>
                <th class="center" style="width: 12%;">TIME ENTRY</th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php $count = 1; foreach ($records as $rec):
                    $ref_img = psm_report_student_ref_img($rec['user_id']);
                    $cap_img = psm_report_student_cap_img($session_id, $rec['user_id']);
                    $stat = strtoupper(htmlspecialchars($rec['status']));
                    $is_present = ($stat === 'ATTEND' || $stat === 'PRESENT');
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
                    <td class="center"><?= $rec['timestamp'] ? date("g:i:s A", strtotime($rec['timestamp'])) : '-' ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="8" class="center">No students registered for this session.</td></tr>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="6" style="text-align: right;">TOTAL STUDENTS PRESENT</td>
                <td colspan="2" class="center"><?= $present_students ?> / <?= $total_students ?> (<?= $attendance_rate ?>%)</td>
            </tr>
        </tfoot>
    </table>

    <?php if (count($short_leaves) > 0): ?>
    <div style="margin-top: 12px;">
        <strong style="font-size: 10.5px; color: #000080;">SHORT LEAVE LOG</strong>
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

    <table style="width: 100%; border-collapse: collapse; margin-bottom: 12px; font-size: 8.5px;">
        <tr>
            <td style="width: 25%; text-align: center;">
                <span style="display: inline-block; width: 11px; height: 11px; background: #ecfdf5; border: 1px solid #10b981; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Present (Verified)</strong>
            </td>
            <td style="width: 25%; text-align: center;">
                <span style="display: inline-block; width: 11px; height: 11px; background: #fef2f2; border: 1px solid #ef4444; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Absent</strong>
            </td>
            <td style="width: 25%; text-align: center;">
                <span style="display: inline-block; width: 11px; height: 11px; background: #f3f4f6; border: 1px solid #9ca3af; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Other Exam Session</strong>
            </td>
            <td style="width: 25%; text-align: center;">
                <span style="display: inline-block; width: 11px; height: 11px; background: #ffffff; border: 1px dashed #d1d5db; vertical-align: middle; margin-right: 4px;"></span>
                <strong>Empty Seat</strong>
            </td>
        </tr>
    </table>

    <div class="lecturer-desk-bar">
        FRONT OF HALL / LECTURER DESK
    </div>

    <?php
    $layout_rows = intval($exam['layout_rows'] ?? 0);
    $layout_cols = intval($exam['layout_cols'] ?? 0);
    ?>
    <?php if ($layout_rows > 0 && $layout_cols > 0): ?>
        <table class="seat-map-table">
            <?php for ($r = 1; $r <= $layout_rows; $r++): ?>
                <tr>
                    <?php for ($c = 1; $c <= $layout_cols; $c++):
                        $key = $r . '_' . $c;
                        $computed_seat = ($c - 1) * $layout_rows + $r;
                    ?>
                        <?php if (isset($seat_grid_map[$key])):
                            $st = $seat_grid_map[$key];
                            $is_present = (strtolower($st['status'] ?? '') == 'attend' || strtolower($st['status'] ?? '') == 'present');
                            $seat_bg = $is_present ? '#ecfdf5' : '#fef2f2';
                            $seat_border = $is_present ? '#10b981' : '#ef4444';
                            $seat_color = $is_present ? '#047857' : '#b91c1c';
                            $status_label = $is_present ? 'PRESENT' : 'ABSENT';
                        ?>
                            <td class="seat-cell" style="background: <?= $seat_bg ?>; border: 1px solid <?= $seat_border ?>; padding: 5px 2px; text-align: center; border-radius: 4px; vertical-align: middle;">
                                <div style="font-weight: bold; font-size: 9.5px; color: <?= $seat_color ?>;">
                                    Seat <?= htmlspecialchars($st['seat_number'] ?? $computed_seat) ?>
                                </div>
                                <div style="font-size: 7.5px; color: #111; margin-top: 1px; font-weight: 600;">
                                    <?= htmlspecialchars($st['matric_id'] ?? '') ?>
                                </div>
                                <div style="font-size: 6.5px; color: <?= $seat_color ?>; font-weight: bold; margin-top: 1px;">
                                    <?= $status_label ?>
                                </div>
                            </td>
                        <?php elseif (isset($other_seats_map[$key])): ?>
                            <td class="seat-cell" style="background: #f3f4f6; border: 1px solid #9ca3af; padding: 5px 2px; text-align: center; border-radius: 4px; vertical-align: middle; color: #4b5563;">
                                <div style="font-weight: bold; font-size: 8.5px;">Seat <?= $computed_seat ?></div>
                                <div style="font-size: 7px; color: #6b7280; font-weight: 500;"><?= htmlspecialchars($other_seats_map[$key]) ?></div>
                            </td>
                        <?php else: ?>
                            <td class="seat-cell" style="background: #ffffff; border: 1px dashed #d1d5db; padding: 5px 2px; text-align: center; border-radius: 4px; vertical-align: middle; color: #9ca3af;">
                                <div style="font-size: 8px;">Seat <?= $computed_seat ?></div>
                                <div style="font-size: 7px; color: #d1d5db;">Empty</div>
                            </td>
                        <?php endif; ?>
                    <?php endfor; ?>
                </tr>
            <?php endfor; ?>
        </table>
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
