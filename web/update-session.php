<?php
require_once "db.php";
include "auth.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['session_id']) && isset($_POST['action'])) {
    
    $session_id = intval($_POST['session_id']);
    $action = $_POST['action'];

    if ($action === 'start') {
        // 0. DATE VALIDATION: Check if exam date/time has passed
        $date_check_stmt = mysqli_prepare($conn, "SELECT exam_date, end_time, status FROM exam_session WHERE session_id = ?");
        mysqli_stmt_bind_param($date_check_stmt, "i", $session_id);
        mysqli_stmt_execute($date_check_stmt);
        $date_check_res = mysqli_stmt_get_result($date_check_stmt);
        $session_data = mysqli_fetch_assoc($date_check_res);
        mysqli_stmt_close($date_check_stmt);

        if ($session_data) {
            $today = date('Y-m-d');
            $now_time = date('H:i:s');
            $is_passed = ($session_data['exam_date'] < $today) || ($session_data['exam_date'] === $today && !empty($session_data['end_time']) && $session_data['end_time'] < $now_time);
            $current_status = strtolower($session_data['status'] ?? '');

            if ($current_status === 'ended') {
                $_SESSION['flash_error'] = "Cannot start exam session: This session has already ended.";
                header("Location: view-exam-session.php?id=" . $session_id . "&error=session_ended");
                exit();
            }

            if ($is_passed && $current_status !== 'active' && $current_status !== 'paused') {
                $_SESSION['flash_error'] = "Cannot start exam session: The scheduled date or time has already passed.";
                header("Location: view-exam-session.php?id=" . $session_id . "&error=date_passed");
                exit();
            }
        }

        // 1. JUST-IN-TIME CAMERA VERIFICATION
        $hall_query = mysqli_query($conn, "SELECT es.exam_hall_id, es.course_code, eh.location FROM exam_session es LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $hall_row = mysqli_fetch_assoc($hall_query);
        
        $active_cameras = 0;
        $total_cameras = 0;

        if ($hall_row && $hall_row['exam_hall_id']) {
            $hall_id = intval($hall_row['exam_hall_id']);
            
            // Ping all cameras assigned to this hall to get their true live status
            $cam_query = mysqli_query($conn, "SELECT camera_id, rtsp FROM camera WHERE exam_hall_id = $hall_id");
            while ($cam = mysqli_fetch_assoc($cam_query)) {
                $total_cameras++;
                $cam_id = $cam['camera_id'];
                $url = trim($cam['rtsp']);
                $parsed = parse_url($url);
                $host = $parsed['host'] ?? '';
                
                $scheme = strtolower($parsed['scheme'] ?? 'http');
                $port = $parsed['port'] ?? ($scheme === 'rtsp' ? 554 : 80);
                
                $actual_status = 'offline';
                if ($host) {
                    $fp = @fsockopen($host, $port, $errno, $errstr, 1);
                    if ($fp) {
                        fclose($fp);
                        $actual_status = 'active';
                        $active_cameras++;
                    }
                }
                mysqli_query($conn, "UPDATE camera SET operational_status = '$actual_status' WHERE camera_id = $cam_id");
            }
        }

        // STRICT VALIDATION: Session CANNOT start when there is no live camera!
        if ($active_cameras === 0) {
            $_SESSION['flash_error'] = "Cannot start exam session: No active live cameras detected in this hall. At least one working camera is required.";
            header("Location: view-exam-session.php?id=" . $session_id . "&error=no_cameras");
            exit();
        }

        // 2. Update Database Status to 'starting'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'starting' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // 3. Trigger Python via HTTP API
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/start-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);

        // 4. Trigger Notifications: Notify Invigilators and Students
        $course_code = $hall_row['course_code'] ?? 'Exam';
        $location = $hall_row['location'] ?? 'Hall';
        $inv_q = mysqli_query($conn, "SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = $session_id");
        while ($inv = mysqli_fetch_assoc($inv_q)) {
            send_notification($conn, $inv['user_id'], "Exam session for {$course_code} in {$location} has STARTED.", "Exam Session");
        }
        $stu_q = mysqli_query($conn, "SELECT DISTINCT s.user_id FROM attendance_record ar JOIN student s ON ar.matric_id = s.matric_id WHERE ar.session_id = $session_id");
        while ($stu = mysqli_fetch_assoc($stu_q)) {
            send_notification($conn, $stu['user_id'], "Your exam session for {$course_code} has STARTED. Please remain seated and face the camera.", "Exam Session");
        }

    } elseif ($action === 'pause') {
        $info_q = mysqli_query($conn, "SELECT es.course_code, eh.location FROM exam_session es LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $course_code = $info['course_code'] ?? 'Exam';

        // 1. Update Database Status to 'paused'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'paused' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // 2. Tell the Python container to pause
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/pause-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);

        // 3. Trigger Notifications
        $inv_q = mysqli_query($conn, "SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = $session_id");
        while ($inv = mysqli_fetch_assoc($inv_q)) {
            send_notification($conn, $inv['user_id'], "Exam session for {$course_code} has been PAUSED.", "Session Paused");
        }
        $stu_q = mysqli_query($conn, "SELECT DISTINCT s.user_id FROM attendance_record ar JOIN student s ON ar.matric_id = s.matric_id WHERE ar.session_id = $session_id");
        while ($stu = mysqli_fetch_assoc($stu_q)) {
            send_notification($conn, $stu['user_id'], "Your exam session for {$course_code} is temporarily PAUSED by the invigilator.", "Session Paused");
        }

    } elseif ($action === 'resume') {
        $info_q = mysqli_query($conn, "SELECT es.course_code, eh.location FROM exam_session es LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $course_code = $info['course_code'] ?? 'Exam';

        // 1. Update Database Status to 'active'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'active' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        // 2. Tell the Python container to resume
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/resume-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);

        // 3. Trigger Notifications
        $inv_q = mysqli_query($conn, "SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = $session_id");
        while ($inv = mysqli_fetch_assoc($inv_q)) {
            send_notification($conn, $inv['user_id'], "Exam session for {$course_code} has RESUMED.", "Session Resumed");
        }
        $stu_q = mysqli_query($conn, "SELECT DISTINCT s.user_id FROM attendance_record ar JOIN student s ON ar.matric_id = s.matric_id WHERE ar.session_id = $session_id");
        while ($stu = mysqli_fetch_assoc($stu_q)) {
            send_notification($conn, $stu['user_id'], "Your exam session for {$course_code} has RESUMED. Biometric monitoring is active.", "Session Resumed");
        }

    } elseif ($action === 'end') {
        $info_q = mysqli_query($conn, "SELECT es.course_code, eh.location FROM exam_session es LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $course_code = $info['course_code'] ?? 'Exam';

        // 1. Update Database Status to 'ended'
        $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'ended' WHERE session_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $session_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        
        // 2. Tell the Python container to kill the process via HTTP API
        $payload = json_encode(['session_id' => (int)$session_id]);
        $ch = curl_init('http://python:5000/stop-exam');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);
        
        // 3. Auto-Generate the Final Snapshot Report
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'];
        $path = dirname($_SERVER['REQUEST_URI']);
        $report_url = "$protocol://$host$path/api/api-generate-report.php?session_id=$session_id";
        
        $ch_pdf = curl_init($report_url);
        curl_setopt($ch_pdf, CURLOPT_COOKIE, session_name() . '=' . session_id());
        curl_setopt($ch_pdf, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_pdf, CURLOPT_TIMEOUT, 5); 
        curl_exec($ch_pdf);
        curl_close($ch_pdf);

        // 4. Trigger Notifications on Session End
        $inv_q = mysqli_query($conn, "SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = $session_id");
        while ($inv = mysqli_fetch_assoc($inv_q)) {
            send_notification($conn, $inv['user_id'], "Exam session #{$session_id} ({$course_code}) has ENDED. Final attendance report is ready.", "Session Ended");
        }
        $admin_q = mysqli_query($conn, "SELECT user_id FROM users WHERE LOWER(role) IN ('admin', 'administrator')");
        while ($adm = mysqli_fetch_assoc($admin_q)) {
            send_notification($conn, $adm['user_id'], "Exam session #{$session_id} ({$course_code}) has concluded. Attendance report generated.", "Session Ended");
        }
    }

    // Redirect immediately to view the specific exam session
    header("Location: view-exam-session.php?id=" . $session_id);
    exit();
} else {
    header("Location: exam-session-management.php");
    exit();
}
?>