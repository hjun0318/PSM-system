<?php
require_once "db.php";
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}

$query = "
    SELECT 
        es.session_id, es.course_code, c.course_name, eh.location, es.start_time, es.end_time, es.status
    FROM exam_session es
    JOIN course c ON es.course_code = c.course_code
    JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
    WHERE LOWER(es.status) IN ('active', 'starting')
    ORDER BY es.start_time ASC
";

$result = mysqli_query($conn, $query);
$active_exams = [];

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $sid = $row['session_id'];
        $row['start_time_formatted'] = date("g:i A", strtotime($row['start_time']));
        $row['end_time_formatted'] = date("g:i A", strtotime($row['end_time']));
        
        // Fetch student roster, statuses, and events
        $student_query = "
            SELECT s.matric_id, u.name, ar.status, ar.timestamp, ar.recognition_event
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            WHERE ar.session_id = $sid
            ORDER BY ar.timestamp DESC, u.name ASC
        ";
        $student_result = mysqli_query($conn, $student_query);
        
        $students = [];
        $events = [];
        $stats = [
            'total' => 0,
            'present' => 0,
            'absent' => 0,
            'attention' => 0
        ];

        while ($s = mysqli_fetch_assoc($student_result)) {
            $status_lower = strtolower($s['status']);
            $s['time_formatted'] = $s['timestamp'] ? date("H:i:s", strtotime($s['timestamp'])) : '-';
            
            // Calculate Stats
            $stats['total']++;
            if (in_array($status_lower, ['attend', 'present'])) {
                $stats['present']++;
            } elseif ($status_lower === 'low confidence' || $status_lower === 'unverified') {
                $stats['attention']++;
            } else {
                $stats['absent']++;
            }
            
            $students[] = $s;
            
            // Extract the top 5 most recent events where the python script wrote a log
            if (!empty($s['recognition_event']) && count($events) < 5) {
                $events[] = [
                    'time_formatted' => $s['time_formatted'],
                    'matric_id' => $s['matric_id'],
                    'event_desc' => $s['recognition_event']
                ];
            }
        }

        // Sort students alphabetically for the clean UI table
        usort($students, function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        // --- Fetch Security Alerts for this session ---
        $alerts = [];
        $dir = "/app/shared/exam_session/" . $sid . "/";
        if (is_dir($dir)) {
            $files = glob($dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
            if ($files) {
                foreach ($files as $file) {
                    $filename = basename($file);
                    $type = (strpos($filename, 'unauthorized') !== false) ? 'Wrong Hall' : 'Unknown Face';
                    $alerts[] = [
                        'file' => $filename,
                        'type' => $type,
                        'time' => filemtime($file)
                    ];
                }
                // Sort newest first
                usort($alerts, function($a, $b) { return $b['time'] - $a['time']; });
            }
        }
        $row['security_alerts'] = $alerts;
        // ----------------------------------------------

        $row['stats'] = $stats;
        $row['students'] = $students;
        $row['events'] = $events;
        
        $active_exams[] = $row;
    }
}

echo json_encode(["status" => "success", "data" => $active_exams]);
exit();
?>