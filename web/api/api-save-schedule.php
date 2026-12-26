<?php
ob_start(); 
error_reporting(E_ALL); 
ini_set('display_errors', 1);

function jsonErrorHandler($errno, $errstr, $errfile, $errline) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "PHP Error: $errstr on line $errline"]);
    exit();
}
set_error_handler("jsonErrorHandler");
set_exception_handler(function($e) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Exception: " . $e->getMessage()]);
    exit();
});

session_start();
require_once __DIR__ . "/../db.php";

if (!isset($_SESSION['user_id'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Unauthorized session. Please log in again."]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

$course_code = $data['course_code'] ?? '';
$exam_date = $data['exam_date'] ?? '';
$start_time = $data['start_time'] ?? '';
$end_time = $data['end_time'] ?? '';
$course_end_time = !empty($data['course_end_time']) ? $data['course_end_time'] : $end_time;
$exam_hall_id = intval($data['exam_hall_id'] ?? 0);
$allocations = $data['allocations'] ?? [];
$session_id = intval($data['session_id'] ?? 0);

if (empty($course_code) || empty($exam_date) || empty($start_time) || empty($exam_hall_id)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing required scheduling fields."]);
    exit();
}

// Validation 1: Completed / Past sessions are locked and cannot be edited
if ($session_id > 0) {
    $lock_stmt = mysqli_prepare($conn, "
        SELECT es.status, es.sitting_id, hs.exam_date, es.end_time
        FROM exam_session es
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        WHERE es.session_id = ? LIMIT 1
    ");
    if ($lock_stmt) {
        mysqli_stmt_bind_param($lock_stmt, "i", $session_id);
        mysqli_stmt_execute($lock_stmt);
        $existing_sess = mysqli_fetch_assoc(mysqli_stmt_get_result($lock_stmt));
        mysqli_stmt_close($lock_stmt);

        if ($existing_sess) {
            $old_sitting_id = intval($existing_sess['sitting_id'] ?? 0);
            $today_str = date('Y-m-d');
            $now_str = date('H:i:s');
            $st_lower = strtolower(trim($existing_sess['status'] ?? ''));
            $ex_end = $existing_sess['end_time'] ?? '';
            $is_past = (!empty($existing_sess['exam_date']) && ($existing_sess['exam_date'] < $today_str || ($existing_sess['exam_date'] === $today_str && $ex_end !== '' && $ex_end < $now_str)));
            if (in_array($st_lower, ['ended', 'completed'], true) || $is_past) {
                ob_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    "status" => "error",
                    "message" => "Cannot edit this exam session: Completed or past exam sessions are locked to preserve attendance records and reports."
                ]);
                exit();
            }
        }
    }
}

// Validation 2: Cannot schedule a new exam session if there are 0 registered students
if ($session_id <= 0) {
    $sc_stmt = mysqli_prepare($conn, "SELECT COUNT(*) as cnt FROM registered_course WHERE course_code = ?");
    mysqli_stmt_bind_param($sc_stmt, "s", $course_code);
    mysqli_stmt_execute($sc_stmt);
    $sc_res = mysqli_stmt_get_result($sc_stmt);
    $sc_row = mysqli_fetch_assoc($sc_res);
    mysqli_stmt_close($sc_stmt);
    
    if (intval($sc_row['cnt'] ?? 0) <= 0) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Cannot schedule exam: There are no registered students for course " . $course_code . "."]);
        exit();
    }
}

// Validation 3: Prevent Student Double-Booking Conflict (same date + overlapping time, same OR different hall)
$conflict_stmt = mysqli_prepare($conn, "
    SELECT DISTINCT rc1.matric_id, es2.course_code AS conflict_course, hs2.start_time AS conflict_start,
           es2.end_time AS conflict_end,
           COALESCE(eh2.location, 'Unassigned Hall') AS conflict_hall
    FROM registered_course rc1
    JOIN registered_course rc2 ON rc1.matric_id = rc2.matric_id AND rc2.course_code != ?
    JOIN exam_session es2 ON es2.course_code = rc2.course_code
    JOIN hall_sitting hs2 ON es2.sitting_id = hs2.sitting_id
    LEFT JOIN exam_hall eh2 ON hs2.exam_hall_id = eh2.exam_hall_id
    WHERE rc1.course_code = ?
      AND es2.session_id != ?
      AND hs2.exam_date = ?
      AND hs2.start_time < CAST(? AS TIME)
      AND es2.end_time > CAST(? AS TIME)
    ORDER BY es2.course_code ASC, rc1.matric_id ASC
");
if ($conflict_stmt) {
    mysqli_stmt_bind_param($conflict_stmt, "ssisss", $course_code, $course_code, $session_id, $exam_date, $course_end_time, $start_time);
    mysqli_stmt_execute($conflict_stmt);
    $conflict_res = mysqli_stmt_get_result($conflict_stmt);
    $conflict_students = [];
    $conflict_courses_map = [];
    while ($cf = mysqli_fetch_assoc($conflict_res)) {
        $conflict_students[$cf['matric_id']] = true;
        $cc = $cf['conflict_course'];
        if (!isset($conflict_courses_map[$cc])) {
            $t_s = date('g:i A', strtotime($cf['conflict_start']));
            $t_e = date('g:i A', strtotime($cf['conflict_end']));
            $conflict_courses_map[$cc] = "{$cc} ({$t_s} - {$t_e} @ {$cf['conflict_hall']})";
        }
    }
    mysqli_stmt_close($conflict_stmt);

    if (count($conflict_students) > 0) {
        $total_cf = count($conflict_students);
        $sample_matrics = array_slice(array_keys($conflict_students), 0, 5);
        $more_str = $total_cf > 5 ? (" and " . ($total_cf - 5) . " more") : "";
        $courses_desc = implode('; ', array_values($conflict_courses_map));
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode([
            "status" => "error",
            "message" => "Student scheduling conflict: {$total_cf} student(s) enrolled in {$course_code} already have an overlapping exam on {$exam_date} — {$courses_desc}. Affected student(s): " . implode(', ', $sample_matrics) . $more_str . "."
        ]);
        exit();
    }
}

$final_session_id = 0;

// Update the permanent physical layout of the Exam Hall based on Admin edits
$hall_capacity = intval($data['hall_capacity'] ?? 0);
$hall_rows = intval($data['hall_rows'] ?? 0);
$hall_cols = intval($data['hall_cols'] ?? 0);

if ($hall_capacity > 0 && $hall_rows > 0 && $hall_cols > 0) {
    $update_hall = "UPDATE exam_hall SET capacity=?, layout_rows=?, layout_cols=? WHERE exam_hall_id=?";
    $h_stmt = mysqli_prepare($conn, $update_hall);
    if ($h_stmt) {
        mysqli_stmt_bind_param($h_stmt, "iiii", $hall_capacity, $hall_rows, $hall_cols, $exam_hall_id);
        mysqli_stmt_execute($h_stmt);
        mysqli_stmt_close($h_stmt);
    }
}

// Option A (Normalized 3NF): Auto-link into an existing overlapping hall_sitting or create/update one
$sitting_id = 0;
$shared_sitting = false;
$shared_courses = [];

$find_sit = mysqli_prepare($conn, "
    SELECT hs.sitting_id FROM hall_sitting hs
    WHERE hs.exam_hall_id = ? AND hs.exam_date = ?
      AND EXISTS (
          SELECT 1 FROM exam_session es_chk
          WHERE es_chk.sitting_id = hs.sitting_id
            AND es_chk.session_id != ?
            AND LOWER(COALESCE(es_chk.status, 'scheduled')) NOT IN ('ended', 'completed')
            AND hs.start_time < CAST(? AS TIME)
            AND es_chk.end_time > CAST(? AS TIME)
      )
    ORDER BY hs.sitting_id ASC LIMIT 1
");
if ($find_sit) {
    mysqli_stmt_bind_param($find_sit, "isiss", $exam_hall_id, $exam_date, $session_id, $course_end_time, $start_time);
    mysqli_stmt_execute($find_sit);
    $sit_row = mysqli_fetch_assoc(mysqli_stmt_get_result($find_sit));
    mysqli_stmt_close($find_sit);

    if ($sit_row) {
        $sitting_id = intval($sit_row['sitting_id']);
        $upd_sit = mysqli_prepare($conn, "
            UPDATE hall_sitting
            SET start_time = LEAST(start_time, CAST(? AS TIME)),
                end_time = GREATEST(end_time, CAST(? AS TIME))
            WHERE sitting_id = ?
        ");
        mysqli_stmt_bind_param($upd_sit, "ssi", $start_time, $course_end_time, $sitting_id);
        mysqli_stmt_execute($upd_sit);
        mysqli_stmt_close($upd_sit);

        $sc_q = mysqli_prepare($conn, "SELECT course_code FROM exam_session WHERE sitting_id = ? AND session_id != ?");
        mysqli_stmt_bind_param($sc_q, "ii", $sitting_id, $session_id);
        mysqli_stmt_execute($sc_q);
        $sc_res = mysqli_stmt_get_result($sc_q);
        while ($scr = mysqli_fetch_assoc($sc_res)) {
            $shared_courses[] = $scr['course_code'];
        }
        mysqli_stmt_close($sc_q);
        $shared_sitting = count($shared_courses) > 0;
    } else {
        $ins_sit = mysqli_prepare($conn, "
            INSERT INTO hall_sitting (exam_hall_id, exam_date, start_time, end_time, is_auto_start)
            VALUES (?, ?, ?, ?, 0)
        ");
        mysqli_stmt_bind_param($ins_sit, "isss", $exam_hall_id, $exam_date, $start_time, $course_end_time);
        mysqli_stmt_execute($ins_sit);
        $sitting_id = mysqli_insert_id($conn);
        mysqli_stmt_close($ins_sit);
    }
}

if ($session_id > 0) {
    // EDIT MODE: Update existing session to preserve attendance records
    $update_query = "UPDATE exam_session SET sitting_id=?, course_code=?, end_time=? WHERE session_id=?";
    $stmt = mysqli_prepare($conn, $update_query);
    if (!$stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Update Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    mysqli_stmt_bind_param($stmt, "issi", $sitting_id, $course_code, $course_end_time, $session_id);
    if (!mysqli_stmt_execute($stmt)) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Update Error: " . mysqli_error($conn)]);
        exit();
    }
    mysqli_stmt_close($stmt);

    // Clean up orphaned old hall_sitting if this session moved to a new sitting
    if (!empty($old_sitting_id) && $old_sitting_id !== $sitting_id) {
        $rem_old = mysqli_prepare($conn, "SELECT COUNT(*) AS c, MAX(end_time) AS max_end FROM exam_session WHERE sitting_id = ?");
        if ($rem_old) {
            mysqli_stmt_bind_param($rem_old, "i", $old_sitting_id);
            mysqli_stmt_execute($rem_old);
            $ro = mysqli_fetch_assoc(mysqli_stmt_get_result($rem_old));
            mysqli_stmt_close($rem_old);
            if ($ro && intval($ro['c']) === 0) {
                @mysqli_query($conn, "DELETE FROM hall_sitting WHERE sitting_id = " . intval($old_sitting_id));
            } elseif ($ro && !empty($ro['max_end'])) {
                $upd_old = mysqli_prepare($conn, "UPDATE hall_sitting SET end_time = ? WHERE sitting_id = ?");
                mysqli_stmt_bind_param($upd_old, "si", $ro['max_end'], $old_sitting_id);
                mysqli_stmt_execute($upd_old);
                mysqli_stmt_close($upd_old);
            }
        }
    }
    
    // Clear only the old seats so we can write the new grid
    $del_seats = "DELETE FROM exam_seat WHERE session_id=?";
    $del_stmt = mysqli_prepare($conn, $del_seats);
    mysqli_stmt_bind_param($del_stmt, "i", $session_id);
    mysqli_stmt_execute($del_stmt);
    mysqli_stmt_close($del_stmt);
    
    $final_session_id = $session_id;

} else {
    // CREATE MODE: Insert new session linked to hall_sitting
    $insert_query = "INSERT INTO exam_session (sitting_id, course_code, end_time, status, is_auto_end) VALUES (?, ?, ?, 'Scheduled', 0)";
    $stmt = mysqli_prepare($conn, $insert_query);
    if (!$stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Insert Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    mysqli_stmt_bind_param($stmt, "iss", $sitting_id, $course_code, $course_end_time);
    if (!mysqli_stmt_execute($stmt)) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Session Insert Error: " . mysqli_error($conn)]);
        exit();
    }
    
    $final_session_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
}

// --- VALIDATE & WRITE INVIGILATOR ASSIGNMENTS ---
$invigilators = $data['invigilators'] ?? [];

// Conflict check: ensure no assigned invigilator is booked in a DIFFERENT exam hall at this time
if (count($invigilators) > 0) {
    foreach ($invigilators as $inv) {
        $inv_id = $inv['invigilator_id'];
        $chk_stmt = mysqli_prepare($conn, "
            SELECT es.course_code, eh.location, u.name 
            FROM session_invigilator si
            JOIN exam_session es ON si.session_id = es.session_id
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
            JOIN invigilator i ON si.invigilator_id = i.invigilator_id
            JOIN users u ON i.user_id = u.user_id
            WHERE si.invigilator_id = ? 
              AND hs.exam_date = ? 
              AND hs.start_time < CAST(? AS TIME) 
              AND es.end_time > CAST(? AS TIME)
              AND es.session_id != ?
              AND hs.exam_hall_id != ?
            LIMIT 1
        ");
        if ($chk_stmt) {
            mysqli_stmt_bind_param($chk_stmt, "ssssii", $inv_id, $exam_date, $end_time, $start_time, $final_session_id, $exam_hall_id);
            mysqli_stmt_execute($chk_stmt);
            $chk_res = mysqli_stmt_get_result($chk_stmt);
            if ($conflict = mysqli_fetch_assoc($chk_res)) {
                ob_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    "status" => "error", 
                    "message" => "Invigilator conflict: {$conflict['name']} is already assigned to {$conflict['course_code']} at {$conflict['location']} at this time."
                ]);
                exit();
            }
            mysqli_stmt_close($chk_stmt);
        }
    }
}

// 1. Collect all active/scheduled sessions sharing this hall sitting (never touch completed/ended sessions!)
$sync_session_ids = [$final_session_id];
if (!empty($sitting_id)) {
    $sib_q = mysqli_prepare($conn, "SELECT session_id FROM exam_session WHERE sitting_id = ? AND session_id != ? AND LOWER(COALESCE(status, 'scheduled')) NOT IN ('ended', 'completed')");
    if ($sib_q) {
        mysqli_stmt_bind_param($sib_q, "ii", $sitting_id, $final_session_id);
        mysqli_stmt_execute($sib_q);
        $sib_res = mysqli_stmt_get_result($sib_q);
        while ($sr = mysqli_fetch_assoc($sib_res)) {
            $sync_session_ids[] = intval($sr['session_id']);
        }
        mysqli_stmt_close($sib_q);
    }
}

// 2. Clear & rewrite invigilators for this session and all sibling sessions in the same shared sitting
foreach ($sync_session_ids as $sync_sid) {
    mysqli_query($conn, "DELETE FROM session_invigilator WHERE session_id = " . intval($sync_sid));
}

if (count($invigilators) > 0) {
    $stmt_inv = mysqli_prepare($conn, "INSERT INTO session_invigilator (session_id, invigilator_id, role) VALUES (?, ?, ?)");
    foreach ($invigilators as $inv) {
        $inv_id_val = $inv['invigilator_id'];
        $inv_role_val = !empty($inv['role']) ? $inv['role'] : 'Invigilator';
        foreach ($sync_session_ids as $sync_sid) {
            mysqli_stmt_bind_param($stmt_inv, "iss", $sync_sid, $inv_id_val, $inv_role_val);
            mysqli_stmt_execute($stmt_inv);
        }

        // Send one notification to each invigilator
        $u_stmt = mysqli_prepare($conn, "SELECT user_id FROM invigilator WHERE invigilator_id = ?");
        if ($u_stmt) {
            mysqli_stmt_bind_param($u_stmt, "s", $inv_id_val);
            mysqli_stmt_execute($u_stmt);
            $u_res = mysqli_stmt_get_result($u_stmt);
            if ($u_row = mysqli_fetch_assoc($u_res)) {
                $courses_txt = (!empty($shared_sitting) && !empty($shared_courses))
                    ? implode(', ', array_unique(array_merge($shared_courses, [$course_code])))
                    : $course_code;
                $msg = "You have been assigned as {$inv_role_val} for {$courses_txt} exam on " . date('d M Y', strtotime($exam_date)) . " ({$start_time} - {$end_time}).";
                send_notification($conn, $u_row['user_id'], $msg, "Exam Assignment");
            }
            mysqli_stmt_close($u_stmt);
        }
    }
    mysqli_stmt_close($stmt_inv);
}

// Write the Seat Allocations
if (count($allocations) > 0) {
    $insert_seat_query = "INSERT INTO exam_seat (session_id, matric_id, seat_number, grid_row, grid_col) VALUES (?, ?, ?, ?, ?)";
    $seat_stmt = mysqli_prepare($conn, $insert_seat_query);
    
    if (!$seat_stmt) {
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Seat Prepare Error: " . mysqli_error($conn)]);
        exit();
    }
    
    foreach ($allocations as $seat) {
        $matric = $seat['matric_id'];
        $seat_num = strval($seat['seat_number']);
        $g_row = intval($seat['grid_row']);
        $g_col = intval($seat['grid_col']);
        
        mysqli_stmt_bind_param($seat_stmt, "issii", $final_session_id, $matric, $seat_num, $g_row, $g_col);
        
        if (!mysqli_stmt_execute($seat_stmt)) {
            ob_clean();
            header('Content-Type: application/json');
            echo json_encode(["status" => "error", "message" => "Seat Insert Error for $matric: " . mysqli_error($conn)]);
            exit();
        }

        // Send schedule notification to student
        $st_stmt = mysqli_prepare($conn, "SELECT user_id FROM student WHERE matric_id = ?");
        if ($st_stmt) {
            mysqli_stmt_bind_param($st_stmt, "s", $matric);
            mysqli_stmt_execute($st_stmt);
            $st_res = mysqli_stmt_get_result($st_stmt);
            if ($st_row = mysqli_fetch_assoc($st_res)) {
                $msg = "Your {$course_code} exam has been scheduled on " . date('d M Y', strtotime($exam_date)) . " ({$start_time} - {$end_time}) at Seat {$seat_num}.";
                send_notification($conn, $st_row['user_id'], $msg, "Exam Schedule");
            }
            mysqli_stmt_close($st_stmt);
        }
    }
    mysqli_stmt_close($seat_stmt);
}

// Auto-seed attendance_record for all enrolled students in this course so shared-hall sessions
// are immediately recognized by the AI engine even before opening their individual session page.
$seed_ar_stmt = mysqli_prepare($conn, "
    INSERT INTO attendance_record (session_id, matric_id, status)
    SELECT ?, rc.matric_id, 'Absent'
    FROM registered_course rc
    WHERE rc.course_code = ?
      AND NOT EXISTS (
          SELECT 1 FROM attendance_record ar
          WHERE ar.session_id = ? AND ar.matric_id = rc.matric_id
      )
");
if ($seed_ar_stmt) {
    mysqli_stmt_bind_param($seed_ar_stmt, "isi", $final_session_id, $course_code, $final_session_id);
    mysqli_stmt_execute($seed_ar_stmt);
    mysqli_stmt_close($seed_ar_stmt);
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success",
    "session_id" => $final_session_id,
    "sitting_id" => $sitting_id,
    "shared_sitting" => $shared_sitting,
    "shared_courses" => $shared_courses
]);
exit();
?>