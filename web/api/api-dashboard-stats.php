<?php
require_once __DIR__ . "/../db.php";
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error"]);
    exit();
}
session_write_close();

$stats = [];

// 1. Total Enrolled Students
$res = mysqli_query($conn, "SELECT COUNT(*) as c FROM student");
$stats['total_students'] = mysqli_fetch_assoc($res)['c'];

// 2. Active Exam Sessions
$res = mysqli_query($conn, "SELECT COUNT(*) as c FROM exam_session WHERE LOWER(status) = 'active'");
$stats['active_exams'] = mysqli_fetch_assoc($res)['c'];

// 3. Average Attendance Rate (For ended exams)
$res_tot = mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'ended'");
$tot = mysqli_fetch_assoc($res_tot)['c'];

$res_pres = mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'ended' AND LOWER(ar.status) IN ('attend', 'present')");
$pres = mysqli_fetch_assoc($res_pres)['c'];

$stats['attendance_rate'] = ($tot > 0) ? round(($pres / $tot) * 100) : 0;

// 4. Total Available Courses
$res = mysqli_query($conn, "SELECT COUNT(*) as c FROM course");
$stats['total_courses'] = mysqli_fetch_assoc($res)['c'];

// 5. Live Absent (Absent students in CURRENTLY active exams)
$res = mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'active' AND LOWER(ar.status) = 'absent'");
$stats['live_absent'] = mysqli_fetch_assoc($res)['c'];

// 6. Live Unverified / Attention Required (In CURRENTLY active exams)
$res = mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'active' AND LOWER(ar.status) IN ('low confidence', 'unverified')");
$stats['live_unverified'] = mysqli_fetch_assoc($res)['c'];

echo json_encode(["status" => "success", "data" => $stats]);
?>