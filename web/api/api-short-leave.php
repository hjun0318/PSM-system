<?php
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json');
require_once dirname(__DIR__) . "/db.php";

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}

$user_role = strtolower($_SESSION['role']);
if ($user_role === 'exam invigilator') {
    $user_role = 'invigilator';
}
if (!in_array($user_role, ['admin', 'invigilator'], true)) {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Forbidden"]);
    exit();
}
session_write_close();

$raw_input = json_decode(file_get_contents('php://input'), true);

$session_id = isset($_GET['session_id']) ? intval($_GET['session_id']) : 
              (isset($raw_input['session_id']) ? intval($raw_input['session_id']) : 
              (isset($_POST['session_id']) ? intval($_POST['session_id']) : 0));

$action = isset($_GET['action']) ? $_GET['action'] : 
          (isset($raw_input['action']) ? $raw_input['action'] : 
          (isset($_POST['action']) ? $_POST['action'] : 'fetch'));

if ($session_id <= 0) {
    echo json_encode(["status" => "error", "message" => "Invalid session ID"]);
    exit();
}

// Fetch active semester context for section fallback
$sem_q = mysqli_query($conn, "SELECT semester_id FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1");
$sem_row = $sem_q ? mysqli_fetch_assoc($sem_q) : null;
$active_sem_id = $sem_row ? intval($sem_row['semester_id']) : 0;

// Safe column check for registered_course.section_id
$col_chk = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
$has_section_col = ($col_chk && mysqli_num_rows($col_chk) > 0);

// ----------------------------------------------------
// ACTION 1: FETCH SHORT LEAVES FOR SESSION
// ----------------------------------------------------
if ($action === 'fetch') {
    if ($has_section_col) {
        $query = "
            SELECT 
                sl.leave_id,
                sl.session_id,
                sl.matric_id,
                sl.leave_time,
                sl.return_time,
                sl.duration,
                u.user_id,
                u.name as student_name,
                COALESCE(cs.section_code, (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = es.course_code AND ($active_sem_id = 0 OR cs2.semester_id = $active_sem_id))) as section_code,
                TIMESTAMPDIFF(SECOND, sl.leave_time, IFNULL(sl.return_time, NOW())) as elapsed_seconds,
                TIMESTAMPDIFF(MINUTE, sl.leave_time, IFNULL(sl.return_time, NOW())) as elapsed_minutes
            FROM short_leave sl
            JOIN student s ON sl.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            JOIN exam_session es ON sl.session_id = es.session_id
            LEFT JOIN registered_course rc ON sl.matric_id = rc.matric_id AND rc.course_code = es.course_code
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            WHERE sl.session_id = ?
            ORDER BY (sl.return_time IS NULL) DESC, sl.leave_time DESC
        ";
    } else {
        $query = "
            SELECT 
                sl.leave_id,
                sl.session_id,
                sl.matric_id,
                sl.leave_time,
                sl.return_time,
                sl.duration,
                u.user_id,
                u.name as student_name,
                (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = es.course_code AND ($active_sem_id = 0 OR cs2.semester_id = $active_sem_id)) as section_code,
                TIMESTAMPDIFF(SECOND, sl.leave_time, IFNULL(sl.return_time, NOW())) as elapsed_seconds,
                TIMESTAMPDIFF(MINUTE, sl.leave_time, IFNULL(sl.return_time, NOW())) as elapsed_minutes
            FROM short_leave sl
            JOIN student s ON sl.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            JOIN exam_session es ON sl.session_id = es.session_id
            WHERE sl.session_id = ?
            ORDER BY (sl.return_time IS NULL) DESC, sl.leave_time DESC
        ";
    }

    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    $leaves = [];
    $active_count = 0;

    while ($row = mysqli_fetch_assoc($result)) {
        $is_active = is_null($row['return_time']);
        if ($is_active) {
            $active_count++;
        }

        $calc_duration = $row['duration'];
        if (is_null($calc_duration)) {
            $calc_duration = max(0, intval($row['elapsed_minutes']));
        }

        // Departure capture image check (when AI camera auto-detects student leaving)
        $leave_img_file = null;
        $leave_img_mtime = 0;
        $specific_leave = "/app/shared/exam_session/{$session_id}/leave_{$row['leave_id']}_{$row['matric_id']}.jpg";
        if (file_exists($specific_leave)) {
            $leave_img_file = "leave_{$row['leave_id']}_{$row['matric_id']}.jpg";
            $leave_img_mtime = @filemtime($specific_leave) ?: time();
        }
        $leave_image_url = $leave_img_file ? "serve-exam-image.php?sid={$session_id}&file={$leave_img_file}&t=" . $leave_img_mtime : null;

        // Return capture image check: specific return photo or live hall capture
        $return_img_file = null;
        $return_img_mtime = 0;
        $specific_return = "/app/shared/exam_session/{$session_id}/return_{$row['leave_id']}_{$row['matric_id']}.jpg";
        $fallback_capture = "/app/shared/exam_session/{$session_id}/{$row['user_id']}.jpg";
        if (file_exists($specific_return)) {
            $return_img_file = "return_{$row['leave_id']}_{$row['matric_id']}.jpg";
            $return_img_mtime = @filemtime($specific_return) ?: time();
        } elseif (!is_null($row['return_time']) && file_exists($fallback_capture)) {
            $return_img_file = "{$row['user_id']}.jpg";
            $return_img_mtime = @filemtime($fallback_capture) ?: time();
        }
        $return_image_url = $return_img_file ? "serve-exam-image.php?sid={$session_id}&file={$return_img_file}&t=" . $return_img_mtime : null;
        $ref_image_url = "serve-image.php?t=" . base64_encode($row['user_id']) . "&type=reference";

        $leaves[] = [
            'leave_id' => intval($row['leave_id']),
            'session_id' => intval($row['session_id']),
            'matric_id' => $row['matric_id'],
            'student_name' => $row['student_name'],
            'user_id' => intval($row['user_id']),
            'section_code' => !empty($row['section_code']) ? 'Sec ' . $row['section_code'] : 'N/A',
            'leave_time' => $row['leave_time'],
            'leave_time_formatted' => date('g:i a', strtotime($row['leave_time'])),
            'return_time' => $row['return_time'],
            'return_time_formatted' => $row['return_time'] ? date('g:i a', strtotime($row['return_time'])) : null,
            'duration' => $calc_duration,
            'duration_formatted' => $calc_duration . ' min' . ($calc_duration === 1 ? '' : 's'),
            'is_active' => $is_active,
            'elapsed_seconds' => intval($row['elapsed_seconds']),
            'leave_image_url' => $leave_image_url,
            'return_image_url' => $return_image_url,
            'ref_image_url' => $ref_image_url
        ];
    }
    mysqli_stmt_close($stmt);

    echo json_encode([
        "status" => "success",
        "active_count" => $active_count,
        "total_count" => count($leaves),
        "leaves" => $leaves
    ]);
    exit();
}

// ----------------------------------------------------
// ACTION 1.5: GET ENROLLED STUDENTS FOR SELECTION
// ----------------------------------------------------
if ($action === 'get_students') {
    if ($has_section_col) {
        $q = "
            SELECT ar.matric_id, u.name, u.user_id,
                   COALESCE(cs.section_code, (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = es.course_code AND ($active_sem_id = 0 OR cs2.semester_id = $active_sem_id))) as section_code,
                   esat.seat_number, ar.status as attendance_status
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            JOIN exam_session es ON ar.session_id = es.session_id
            LEFT JOIN registered_course rc ON ar.matric_id = rc.matric_id AND rc.course_code = es.course_code
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            WHERE ar.session_id = ?
            ORDER BY esat.seat_number ASC, u.name ASC
        ";
    } else {
        $q = "
            SELECT ar.matric_id, u.name, u.user_id,
                   (SELECT GROUP_CONCAT(DISTINCT cs2.section_code ORDER BY cs2.section_code ASC SEPARATOR ', ') FROM course_section cs2 WHERE cs2.course_code = es.course_code AND ($active_sem_id = 0 OR cs2.semester_id = $active_sem_id)) as section_code,
                   esat.seat_number, ar.status as attendance_status
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            JOIN exam_session es ON ar.session_id = es.session_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            WHERE ar.session_id = ?
            ORDER BY esat.seat_number ASC, u.name ASC
        ";
    }
    $st = mysqli_prepare($conn, $q);
    mysqli_stmt_bind_param($st, "i", $session_id);
    mysqli_stmt_execute($st);
    $r = mysqli_stmt_get_result($st);
    $students = [];
    while ($row = mysqli_fetch_assoc($r)) {
        $m_esc = mysqli_real_escape_string($conn, $row['matric_id']);
        $chk = mysqli_query($conn, "SELECT leave_id FROM short_leave WHERE session_id = '$session_id' AND matric_id = '$m_esc' AND return_time IS NULL LIMIT 1");
        $is_on_leave = ($chk && mysqli_num_rows($chk) > 0);
        $students[] = [
            'matric_id' => $row['matric_id'],
            'name' => $row['name'],
            'user_id' => intval($row['user_id']),
            'section_code' => !empty($row['section_code']) ? 'Sec ' . $row['section_code'] : 'N/A',
            'seat_number' => $row['seat_number'] ?? 'Unassigned',
            'attendance_status' => $row['attendance_status'],
            'is_on_leave' => $is_on_leave
        ];
    }
    mysqli_stmt_close($st);
    echo json_encode(["status" => "success", "students" => $students]);
    exit();
}

// ----------------------------------------------------
// ACTION 2: RECORD NEW SHORT LEAVE (DEPARTURE)
// ----------------------------------------------------
if ($action === 'record_leave') {
    $matric_id = isset($raw_input['matric_id']) ? trim($raw_input['matric_id']) : 
                 (isset($_POST['matric_id']) ? trim($_POST['matric_id']) : '');

    if (empty($matric_id)) {
        echo json_encode(["status" => "error", "message" => "Missing student matric ID"]);
        exit();
    }

    // Check if student belongs to this session
    $chk_q = "
        SELECT s.matric_id, u.name, u.user_id, esat.seat_number
        FROM attendance_record ar
        JOIN student s ON ar.matric_id = s.matric_id
        JOIN users u ON s.user_id = u.user_id
        LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
        WHERE ar.session_id = ? AND ar.matric_id = ?
    ";
    $chk_stmt = mysqli_prepare($conn, $chk_q);
    mysqli_stmt_bind_param($chk_stmt, "is", $session_id, $matric_id);
    mysqli_stmt_execute($chk_stmt);
    $chk_res = mysqli_stmt_get_result($chk_stmt);
    $student_info = mysqli_fetch_assoc($chk_res);
    mysqli_stmt_close($chk_stmt);

    if (!$student_info) {
        echo json_encode(["status" => "error", "message" => "Student is not enrolled in this exam session"]);
        exit();
    }

    // Check if student already has an active unclosed short leave
    $m_esc = mysqli_real_escape_string($conn, $matric_id);
    $active_chk = mysqli_query($conn, "SELECT leave_id FROM short_leave WHERE session_id = '$session_id' AND matric_id = '$m_esc' AND return_time IS NULL LIMIT 1");
    if ($active_chk && mysqli_num_rows($active_chk) > 0) {
        echo json_encode(["status" => "error", "message" => "Student already has an active ongoing short leave"]);
        exit();
    }

    // Insert new leave record
    $now = date('Y-m-d H:i:s');
    $ins_stmt = mysqli_prepare($conn, "INSERT INTO short_leave (session_id, matric_id, leave_time) VALUES (?, ?, ?)");
    mysqli_stmt_bind_param($ins_stmt, "iss", $session_id, $matric_id, $now);
    
    if (mysqli_stmt_execute($ins_stmt)) {
        $new_id = mysqli_insert_id($conn);
        mysqli_stmt_close($ins_stmt);

        // Record recognition event log
        $seat = $student_info['seat_number'] ?? 'N/A';
        $log_stmt = mysqli_prepare($conn, "INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat) VALUES (?, 'leave_depart', ?, ?, ?)");
        $event_label = $student_info['name'] . " (Departed on Short Leave)";
        mysqli_stmt_bind_param($log_stmt, "isss", $session_id, $matric_id, $event_label, $seat);
        mysqli_stmt_execute($log_stmt);
        mysqli_stmt_close($log_stmt);

        echo json_encode([
            "status" => "success",
            "message" => "Short leave recorded successfully",
            "leave_id" => $new_id
        ]);
    } else {
        echo json_encode(["status" => "error", "message" => "Failed to record short leave: " . mysqli_error($conn)]);
    }
    exit();
}

// ----------------------------------------------------
// ACTION 3: MARK RETURN
// ----------------------------------------------------
if ($action === 'mark_return') {
    $leave_id = isset($raw_input['leave_id']) ? intval($raw_input['leave_id']) : 
                (isset($_POST['leave_id']) ? intval($_POST['leave_id']) : 0);

    if ($leave_id <= 0) {
        // Fallback by matric_id
        $matric_id = isset($raw_input['matric_id']) ? trim($raw_input['matric_id']) : 
                     (isset($_POST['matric_id']) ? trim($_POST['matric_id']) : '');
        if (!empty($matric_id)) {
            $m_esc = mysqli_real_escape_string($conn, $matric_id);
            $find_q = mysqli_query($conn, "SELECT leave_id FROM short_leave WHERE session_id = '$session_id' AND matric_id = '$m_esc' AND return_time IS NULL ORDER BY leave_time DESC LIMIT 1");
            if ($find_q && $f_row = mysqli_fetch_assoc($find_q)) {
                $leave_id = intval($f_row['leave_id']);
            }
        }
    }

    if ($leave_id <= 0) {
        echo json_encode(["status" => "error", "message" => "No active short leave record found"]);
        exit();
    }

    $now = date('Y-m-d H:i:s');
    $upd_stmt = mysqli_prepare($conn, "
        UPDATE short_leave 
        SET return_time = ?, 
            duration = GREATEST(0, TIMESTAMPDIFF(MINUTE, leave_time, ?))
        WHERE leave_id = ? AND session_id = ?
    ");
    mysqli_stmt_bind_param($upd_stmt, "ssii", $now, $now, $leave_id, $session_id);

    if (mysqli_stmt_execute($upd_stmt)) {
        mysqli_stmt_close($upd_stmt);

        // Fetch student name for recognition event
        $n_q = mysqli_query($conn, "SELECT u.name, sl.matric_id, sl.duration FROM short_leave sl JOIN student s ON sl.matric_id = s.matric_id JOIN users u ON s.user_id = u.user_id WHERE sl.leave_id = '$leave_id'");
        if ($n_q && $n_row = mysqli_fetch_assoc($n_q)) {
            $evt_name = $n_row['name'] . " (Returned from Short Leave - {$n_row['duration']}m)";
            $log_stmt = mysqli_prepare($conn, "INSERT INTO recognition_event (session_id, event_type, matric_id, name) VALUES (?, 'leave_return', ?, ?)");
            mysqli_stmt_bind_param($log_stmt, "iss", $session_id, $n_row['matric_id'], $evt_name);
            mysqli_stmt_execute($log_stmt);
            mysqli_stmt_close($log_stmt);
        }

        echo json_encode(["status" => "success", "message" => "Student return recorded successfully"]);
    } else {
        echo json_encode(["status" => "error", "message" => "Failed to update return: " . mysqli_error($conn)]);
    }
    exit();
}

// ----------------------------------------------------
// ACTION 4: DELETE SHORT LEAVE ENTRY
// ----------------------------------------------------
if ($action === 'delete_leave') {
    $leave_id = isset($raw_input['leave_id']) ? intval($raw_input['leave_id']) : 
                (isset($_POST['leave_id']) ? intval($_POST['leave_id']) : 0);

    if ($leave_id <= 0) {
        echo json_encode(["status" => "error", "message" => "Invalid leave ID"]);
        exit();
    }

    $del_stmt = mysqli_prepare($conn, "DELETE FROM short_leave WHERE leave_id = ? AND session_id = ?");
    mysqli_stmt_bind_param($del_stmt, "ii", $leave_id, $session_id);
    if (mysqli_stmt_execute($del_stmt)) {
        mysqli_stmt_close($del_stmt);
        echo json_encode(["status" => "success", "message" => "Short leave record removed"]);
    } else {
        echo json_encode(["status" => "error", "message" => "Failed to delete record: " . mysqli_error($conn)]);
    }
    exit();
}

echo json_encode(["status" => "error", "message" => "Unknown action"]);
exit();
