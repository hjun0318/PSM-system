<?php
require_once __DIR__ . "/../db.php";
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}
session_write_close();

$query = "
    SELECT 
        es.session_id, es.course_code, c.course_name, eh.location, hs.start_time, es.end_time, es.status
    FROM exam_session es
    JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
    JOIN course c ON es.course_code = c.course_code
    JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
    WHERE LOWER(es.status) IN ('active', 'starting')
    ORDER BY hs.start_time ASC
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
            SELECT s.matric_id, s.user_id, u.name, ar.status, ar.timestamp, ar.recognition_event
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
            
            // Collect legacy event string fallback
            if (!empty($s['recognition_event'])) {
                // Handled below via recognition_event table primary source
            }
        }

        // Fetch live recognition & short leave events with captured images
        $dir = "/app/shared/exam_session/" . $sid . "/";
        $re_stmt = mysqli_prepare($conn, "
            SELECT re.id, re.event_type, re.matric_id, re.name, re.seat, re.distance, re.created_at, s.user_id
            FROM recognition_event re
            LEFT JOIN student s ON re.matric_id COLLATE utf8mb4_general_ci = s.matric_id
            WHERE re.session_id = ? AND re.event_type IN ('success', 'exam_leave', 'leave_depart', 'leave_return')
            ORDER BY re.created_at DESC, re.id DESC
            LIMIT 12
        ");
        if ($re_stmt) {
            mysqli_stmt_bind_param($re_stmt, "i", $sid);
            mysqli_stmt_execute($re_stmt);
            $re_res = mysqli_stmt_get_result($re_stmt);
            while ($re = mysqli_fetch_assoc($re_res)) {
                $uid = !empty($re['user_id']) ? intval($re['user_id']) : 0;
                $matric_raw = $re['matric_id'] ?? '';
                $matric_safe = basename($matric_raw);
                $ev_type = strtolower($re['event_type']);

                // Resolve best captured image for this event
                $img_url = null;
                $cap_file = null;
                if (is_dir($dir)) {
                    if ($ev_type === 'exam_leave' && $uid > 0 && file_exists($dir . "exam_leave_" . $uid . ".jpg")) {
                        $cap_file = "exam_leave_" . $uid . ".jpg";
                    } elseif ($ev_type === 'leave_return' && $matric_safe !== '') {
                        $matches = glob($dir . "return_*_" . $matric_safe . ".jpg");
                        if ($matches) {
                            usort($matches, function($a, $b) { return filemtime($b) - filemtime($a); });
                            $cap_file = basename($matches[0]);
                        }
                    } elseif ($ev_type === 'leave_depart' && $matric_safe !== '') {
                        $matches = glob($dir . "leave_*_" . $matric_safe . ".jpg");
                        if ($matches) {
                            usort($matches, function($a, $b) { return filemtime($b) - filemtime($a); });
                            $cap_file = basename($matches[0]);
                        }
                    }
                    if (!$cap_file && $uid > 0 && file_exists($dir . $uid . ".jpg")) {
                        $cap_file = $uid . ".jpg";
                    }
                }

                if ($cap_file && file_exists($dir . $cap_file)) {
                    $img_url = "serve-exam-image.php?sid={$sid}&file=" . urlencode($cap_file) . "&t=" . filemtime($dir . $cap_file);
                } elseif ($uid > 0) {
                    $ref_dir = "/app/shared/user_face/{$uid}/reference";
                    if (is_dir($ref_dir) && count(glob($ref_dir . "/*.{jpg,jpeg,png,JPG,JPEG,PNG}", GLOB_BRACE)) > 0) {
                        $img_url = "serve-image.php?t=" . base64_encode((string)$uid) . "&type=reference";
                    }
                }

                $desc = "Verified Entry";
                if ($ev_type === 'exam_leave') $desc = "Finished & Left Exam Hall";
                elseif ($ev_type === 'leave_depart') $desc = "Short Leave Departure";
                elseif ($ev_type === 'leave_return') $desc = "Returned from Short Leave";
                if (!empty($re['seat']) && $re['seat'] !== '-') {
                    $desc .= " (Seat " . $re['seat'] . ")";
                }

                $events[] = [
                    'event_type' => $ev_type,
                    'time_formatted' => $re['created_at'] ? date("g:i A", strtotime($re['created_at'])) : '-',
                    'timestamp_epoch' => $re['created_at'] ? strtotime($re['created_at']) : 0,
                    'matric_id' => $matric_raw ?: 'N/A',
                    'student_name' => $re['name'] ?? 'Student',
                    'event_desc' => $desc,
                    'image_url' => $img_url
                ];
            }
            mysqli_stmt_close($re_stmt);
        }

        // Legacy fallback if recognition_event table has no rows yet
        if (empty($events)) {
            foreach ($students as $st) {
                if (!empty($st['recognition_event']) && count($events) < 8) {
                    $uid = intval($st['user_id'] ?? 0);
                    $cap_file = ($uid > 0 && file_exists($dir . $uid . ".jpg")) ? ($uid . ".jpg") : null;
                    $img_url = $cap_file ? ("serve-exam-image.php?sid={$sid}&file=" . urlencode($cap_file) . "&t=" . filemtime($dir . $cap_file)) : null;
                    $events[] = [
                        'event_type' => 'success',
                        'time_formatted' => $st['time_formatted'],
                        'timestamp_epoch' => !empty($st['timestamp']) ? strtotime($st['timestamp']) : 0,
                        'matric_id' => $st['matric_id'],
                        'student_name' => $st['name'],
                        'event_desc' => $st['recognition_event'],
                        'image_url' => $img_url
                    ];
                }
            }
        }

        // Sort students alphabetically for the clean UI table
        usort($students, function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        // --- Fetch Security Alerts for this session (respecting dismissed list) ---
        $alerts = [];
        $dismissed_file_tracker = sys_get_temp_dir() . "/psm_dismissed_alerts_" . $sid . ".json";
        $dismissed_alerts = file_exists($dismissed_file_tracker) ? (json_decode(file_get_contents($dismissed_file_tracker), true) ?? []) : [];

        if (is_dir($dir)) {
            $files = glob($dir . "{unknown_*,unauthorized_*}.jpg", GLOB_BRACE);
            if ($files) {
                foreach ($files as $file) {
                    $filename = basename($file);
                    if (in_array($filename, $dismissed_alerts, true)) {
                        continue;
                    }
                    $type = (strpos($filename, 'unauthorized') !== false) ? 'Wrong Hall' : 'Unknown Face';
                    $mtime = filemtime($file);
                    $alerts[] = [
                        'file' => $filename,
                        'type' => $type,
                        'time' => $mtime,
                        'time_formatted' => date("g:i A", $mtime),
                        'image_url' => "serve-exam-image.php?sid={$sid}&file=" . urlencode($filename) . "&t=" . $mtime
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