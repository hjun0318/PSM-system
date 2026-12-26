<?php
/**
 * Lightweight JSON endpoint returning live attendance rows, counts, and seat states
 * for view-exam-session.php so polling does not re-fetch and parse full HTML pages.
 */
require_once __DIR__ . "/../db.php";
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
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

// Release PHP file-session lock immediately so concurrent polling/UI actions don't stall
session_write_close();

$session_id = intval($_GET['id'] ?? 0);
if ($session_id <= 0) {
    echo json_encode(["status" => "error", "message" => "Invalid session ID"]);
    exit();
}

$client_hash = isset($_GET['hash']) ? (string)$_GET['hash'] : '';

$sem_res = mysqli_query($conn, "SELECT semester_id FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1");
$active_sem = $sem_res ? mysqli_fetch_assoc($sem_res) : null;
$active_sem_id = $active_sem ? intval($active_sem['semester_id']) : 0;

$exam_stmt = mysqli_prepare($conn, "
    SELECT es.session_id, es.course_code, es.status,
           (SELECT GROUP_CONCAT(DISTINCT cs.section_code ORDER BY cs.section_code ASC SEPARATOR ', ')
            FROM course_section cs
            WHERE cs.course_code = es.course_code AND (? = 0 OR cs.semester_id = ?)) as sections
    FROM exam_session es
    WHERE es.session_id = ?
");
mysqli_stmt_bind_param($exam_stmt, "iii", $active_sem_id, $active_sem_id, $session_id);
mysqli_stmt_execute($exam_stmt);
$exam_res = mysqli_stmt_get_result($exam_stmt);
$exam = mysqli_fetch_assoc($exam_res);
mysqli_stmt_close($exam_stmt);

if (!$exam) {
    echo json_encode(["status" => "error", "message" => "Exam session not found"]);
    exit();
}

ensure_attendance_leave_column($conn);
ensure_registered_course_section_column($conn);

$col_chk = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
$has_section_col = ($col_chk && mysqli_num_rows($col_chk) > 0);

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

$students = [];
$verified_count = 0;

while ($row = mysqli_fetch_assoc($student_result)) {
    $status_lower = strtolower($row['status'] ?? '');
    $is_present = ($status_lower === 'attend' || $status_lower === 'present');
    if ($is_present) {
        $verified_count++;
    }
    $students[] = [
        'record_id' => intval($row['record_id']),
        'user_id' => intval($row['user_id']),
        'matric_id' => $row['matric_id'],
        'name' => $row['name'],
        'section_code' => !empty($row['section_code']) ? $row['section_code'] : (!empty($exam['sections']) ? $exam['sections'] : 'N/A'),
        'is_present' => $is_present,
        'has_left' => !empty($row['leave_time']),
        'status_label' => $is_present ? (!empty($row['leave_time']) ? 'Attend (Left)' : 'Attend') : 'Absent',
        'timestamp_display' => !empty($row['timestamp']) ? date("g:i a.", strtotime($row['timestamp'])) : 'N/A',
        'leave_time_display' => !empty($row['leave_time']) ? date("g:i a.", strtotime($row['leave_time'])) : '-',
        'grid_row' => $row['grid_row'] !== null ? intval($row['grid_row']) : null,
        'grid_col' => $row['grid_col'] !== null ? intval($row['grid_col']) : null,
        'seat_number' => $row['seat_number']
    ];
}
mysqli_stmt_close($student_stmt);

$total_students = count($students);
$not_detected_count = $total_students - $verified_count;
$session_status = strtolower($exam['status'] ?? '');

$state_hash = md5(json_encode([$session_status, $verified_count, $students]));

if ($client_hash !== '' && hash_equals($state_hash, $client_hash)) {
    echo json_encode([
        'status' => 'success',
        'changed' => false,
        'hash' => $state_hash,
        'session_status' => $session_status
    ]);
    exit();
}

echo json_encode([
    'status' => 'success',
    'changed' => true,
    'hash' => $state_hash,
    'session_status' => $session_status,
    'verified_count' => $verified_count,
    'not_detected_count' => $not_detected_count,
    'total_students' => $total_students,
    'students' => $students
]);
