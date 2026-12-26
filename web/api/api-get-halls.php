<?php
ob_start(); 
error_reporting(0); 
session_start();

require_once __DIR__ . "/../db.php";

// API Auth Check: Return JSON instead of an HTML redirect
if (!isset($_SESSION['user_id'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Unauthorized session. Please log in again."]);
    exit();
}

$data = json_decode(file_get_contents('php://input'), true);

$date = $data['date'] ?? '';
$start_time = $data['start_time'] ?? '';
$end_time = $data['end_time'] ?? '';
$required_capacity = intval($data['students'] ?? 0);
$current_session_id = intval($data['session_id'] ?? 0);
$course_code = trim($data['course_code'] ?? '');

if (empty($date) || empty($start_time) || empty($end_time)) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(["status" => "error", "message" => "Missing date or time parameters"]);
    exit();
}

// Fetch all halls and calculate occupied seats based on overlapping sessions
ensure_exam_hall_layout_grid_column($conn);
$query = "
    SELECT eh.exam_hall_id, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols, eh.layout_grid,
        COALESCE((
            SELECT COUNT(seat.seat_number) 
            FROM exam_seat seat
            JOIN exam_session es ON seat.session_id = es.session_id
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            WHERE hs.exam_hall_id = eh.exam_hall_id 
            AND hs.exam_date = ? 
            AND (hs.start_time < ? AND es.end_time > ?) 
            AND es.session_id != ?
        ), 0) as occupied_seats
    FROM exam_hall eh
    ORDER BY eh.capacity ASC
";

$stmt = mysqli_prepare($conn, $query);
mysqli_stmt_bind_param($stmt, "sssi", $date, $end_time, $start_time, $current_session_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

$available_halls = [];

while ($row = mysqli_fetch_assoc($result)) {
    $remaining_capacity = $row['capacity'] - $row['occupied_seats'];
    
    $is_available = true;
    $reason = "Available";

    // Block the hall if the remaining seats can't fit this specific course
    if ($remaining_capacity < $required_capacity) {
        $is_available = false;
        $reason = "Insufficient capacity (" . $remaining_capacity . " left)";
    }

    $available_halls[] = [
        "exam_hall_id" => $row['exam_hall_id'],
        "location" => $row['location'],
        "total_capacity" => $row['capacity'], // JS needs this to validate the grid layout
        "remaining_capacity" => $remaining_capacity,
        "layout_rows" => $row['layout_rows'],
        "layout_cols" => $row['layout_cols'],
        "layout_grid" => $row['layout_grid'] ?? null,
        "is_available" => $is_available,
        "reason" => $reason
    ];
}
mysqli_stmt_close($stmt);

// Early Step 1 Check: Detect student double-booking conflicts across ALL halls for this date & time
$student_conflict = null;
if ($course_code !== '') {
    $cf_stmt = mysqli_prepare($conn, "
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
    if ($cf_stmt) {
        mysqli_stmt_bind_param($cf_stmt, "ssisss", $course_code, $course_code, $current_session_id, $date, $end_time, $start_time);
        mysqli_stmt_execute($cf_stmt);
        $cf_res = mysqli_stmt_get_result($cf_stmt);
        $cf_students = [];
        $cf_courses = [];
        while ($cf = mysqli_fetch_assoc($cf_res)) {
            $cf_students[$cf['matric_id']] = true;
            $cc = $cf['conflict_course'];
            if (!isset($cf_courses[$cc])) {
                $t_s = date('g:i A', strtotime($cf['conflict_start']));
                $t_e = date('g:i A', strtotime($cf['conflict_end']));
                $cf_courses[$cc] = "{$cc} ({$t_s} - {$t_e} @ {$cf['conflict_hall']})";
            }
        }
        mysqli_stmt_close($cf_stmt);

        if (count($cf_students) > 0) {
            $tot_cf = count($cf_students);
            $samples = array_slice(array_keys($cf_students), 0, 5);
            $more = $tot_cf > 5 ? (" and " . ($tot_cf - 5) . " more") : "";
            $courses_desc = implode('; ', array_values($cf_courses));
            $student_conflict = [
                'count' => $tot_cf,
                'message' => "Student scheduling conflict: {$tot_cf} student(s) enrolled in {$course_code} already have an overlapping exam on {$date} — {$courses_desc}. Affected student(s): " . implode(', ', $samples) . $more . "."
            ];
        }
    }
}

ob_clean(); 
header('Content-Type: application/json');
echo json_encode([
    "status" => "success", 
    "halls" => $available_halls,
    "student_conflict" => $student_conflict
]);
exit();
?>