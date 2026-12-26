<?php
require_once "db.php";
include "auth.php";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['session_id']) && isset($_POST['action'])) {
    
    $session_id = intval($_POST['session_id']);
    $action = $_POST['action'];

    if ($action === 'start') {
        // 0. DATE VALIDATION: Check if exam date/time has passed
        $date_check_stmt = mysqli_prepare($conn, "SELECT hs.exam_date, es.end_time, es.status FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id WHERE es.session_id = ?");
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
        $hall_query = mysqli_query($conn, "SELECT hs.exam_hall_id, es.course_code, eh.location FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $hall_row = mysqli_fetch_assoc($hall_query);
        
        $active_cameras = 0;
        $active_attendance_cameras = 0;
        $active_temp_leave_cameras = 0;
        $has_demo_camera = false;
        $total_cameras = 0;

        if ($hall_row && $hall_row['exam_hall_id']) {
            $hall_id = intval($hall_row['exam_hall_id']);
            $hall_demo_mode = is_hall_demo_mode($hall_id);
            ensure_camera_source_type_column($conn);
            
            // Ping RTSP cameras and verify live heartbeat for hardware/browser cameras
            $cam_query = mysqli_query($conn, "
                SELECT camera_id, rtsp, COALESCE(source_type, 'rtsp') AS source_type, type, operational_status,
                       TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age_sec
                FROM camera
                WHERE exam_hall_id = $hall_id
            ");
            while ($cam = mysqli_fetch_assoc($cam_query)) {
                $total_cameras++;
                $cam_id = intval($cam['camera_id']);
                $cam_type = strtolower(trim($cam['type'] ?? 'attendance'));
                $src_type = strtolower(trim($cam['source_type'] ?? 'rtsp'));
                $url = trim($cam['rtsp'] ?? '');
                $is_hardware = ($src_type === 'hardware' || stripos($url, 'hardware://') === 0);

                $actual_status = 'offline';
                if (!empty($hall_demo_mode)) {
                    $actual_status = 'active';
                    $has_demo_camera = true;
                } elseif ($is_hardware) {
                    $age_sec = isset($cam['age_sec']) && $cam['age_sec'] !== null ? intval($cam['age_sec']) : 999999;
                    $hb_file = "/tmp/psm_hw_cam_hb_{$cam_id}";
                    $hb_fresh = is_file($hb_file) && ((time() - @filemtime($hb_file)) <= 15);
                    if ($hb_fresh || ($age_sec <= 15 && strtolower(trim($cam['operational_status'] ?? '')) === 'active')) {
                        $actual_status = 'active';
                    }
                } else {
                    $parsed = parse_url($url);
                    $host = $parsed['host'] ?? '';
                    $scheme = strtolower($parsed['scheme'] ?? 'http');
                    $port = $parsed['port'] ?? ($scheme === 'rtsp' ? 554 : 80);
                    if ($host) {
                        $fp = @fsockopen($host, $port, $errno, $errstr, 1);
                        if ($fp) {
                            fclose($fp);
                            $actual_status = 'active';
                        }
                    }
                }

                if ($actual_status === 'active') {
                    $active_cameras++;
                    if ($cam_type === 'temp leave') {
                        $active_temp_leave_cameras++;
                    } else {
                        $active_attendance_cameras++;
                    }
                }
                mysqli_query($conn, "UPDATE camera SET operational_status = '$actual_status' WHERE camera_id = $cam_id");
            }
        }

        // STRICT VALIDATION: Session requires at least 2 online cameras (>=1 attendance AND >=1 temp leave),
        // unless Temporary Demo MP4 Mode is active on at least 1 hall camera.
        if (!$has_demo_camera && ($active_cameras < 2 || $active_attendance_cameras < 1 || $active_temp_leave_cameras < 1)) {
        // if ($active_cameras < 1) {
            $_SESSION['flash_error'] = "Cannot start exam session: At least 2 online cameras are required (minimum 1 'Attendance' camera and 1 'Temp Leave' camera). Currently online: {$active_attendance_cameras} Attendance, {$active_temp_leave_cameras} Temp Leave.";
            header("Location: view-exam-session.php?id=" . $session_id . "&error=camera_requirements");
            exit();
        }

        // 2. Update Database Status to 'starting' (sync across shared hall_sitting if linked)
        $sit_q = mysqli_query($conn, "SELECT sitting_id FROM exam_session WHERE session_id = $session_id");
        $sit_row = $sit_q ? mysqli_fetch_assoc($sit_q) : null;
        $sitting_id = ($sit_row && !empty($sit_row['sitting_id'])) ? intval($sit_row['sitting_id']) : 0;

        if ($sitting_id > 0) {
            // Ensure attendance_record rows exist for EVERY course sharing this hall sitting
            $seed_sit = mysqli_prepare($conn, "
                INSERT INTO attendance_record (session_id, matric_id, status)
                SELECT es.session_id, rc.matric_id, 'Absent'
                FROM exam_session es
                JOIN registered_course rc ON rc.course_code = es.course_code
                WHERE es.sitting_id = ? AND LOWER(es.status) != 'ended'
                  AND NOT EXISTS (
                      SELECT 1 FROM attendance_record ar
                      WHERE ar.session_id = es.session_id AND ar.matric_id = rc.matric_id
                  )
            ");
            if ($seed_sit) {
                mysqli_stmt_bind_param($seed_sit, "i", $sitting_id);
                mysqli_stmt_execute($seed_sit);
                mysqli_stmt_close($seed_sit);
            }
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'starting' WHERE sitting_id = ? AND LOWER(status) != 'ended'");
            mysqli_stmt_bind_param($stmt, "i", $sitting_id);
        } else {
            $seed_one = mysqli_prepare($conn, "
                INSERT INTO attendance_record (session_id, matric_id, status)
                SELECT es.session_id, rc.matric_id, 'Absent'
                FROM exam_session es
                JOIN registered_course rc ON rc.course_code = es.course_code
                WHERE es.session_id = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM attendance_record ar
                      WHERE ar.session_id = es.session_id AND ar.matric_id = rc.matric_id
                  )
            ");
            if ($seed_one) {
                mysqli_stmt_bind_param($seed_one, "i", $session_id);
                mysqli_stmt_execute($seed_one);
                mysqli_stmt_close($seed_one);
            }
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'starting' WHERE session_id = ?");
            mysqli_stmt_bind_param($stmt, "i", $session_id);
        }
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
        $info_q = mysqli_query($conn, "SELECT es.course_code, eh.location FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $course_code = $info['course_code'] ?? 'Exam';

        // 1. Update Database Status to 'paused' (sync across shared hall_sitting if linked)
        $sit_q = mysqli_query($conn, "SELECT sitting_id FROM exam_session WHERE session_id = $session_id");
        $sit_row = $sit_q ? mysqli_fetch_assoc($sit_q) : null;
        $sitting_id = ($sit_row && !empty($sit_row['sitting_id'])) ? intval($sit_row['sitting_id']) : 0;

        if ($sitting_id > 0) {
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'paused' WHERE sitting_id = ? AND LOWER(status) IN ('active', 'starting')");
            mysqli_stmt_bind_param($stmt, "i", $sitting_id);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'paused' WHERE session_id = ?");
            mysqli_stmt_bind_param($stmt, "i", $session_id);
        }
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
        $info_q = mysqli_query($conn, "SELECT es.course_code, eh.location FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $course_code = $info['course_code'] ?? 'Exam';

        // 1. Update Database Status to 'active' (sync across shared hall_sitting if linked)
        $sit_q = mysqli_query($conn, "SELECT sitting_id FROM exam_session WHERE session_id = $session_id");
        $sit_row = $sit_q ? mysqli_fetch_assoc($sit_q) : null;
        $sitting_id = ($sit_row && !empty($sit_row['sitting_id'])) ? intval($sit_row['sitting_id']) : 0;

        if ($sitting_id > 0) {
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'active' WHERE sitting_id = ? AND (session_id = ? OR LOWER(status) = 'paused')");
            mysqli_stmt_bind_param($stmt, "ii", $sitting_id, $session_id);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'active' WHERE session_id = ?");
            mysqli_stmt_bind_param($stmt, "i", $session_id);
        }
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
        $end_scope = strtolower(trim($_POST['scope'] ?? 'sitting'));
        $info_q = mysqli_query($conn, "SELECT es.sitting_id, es.course_code, eh.location FROM exam_session es JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id WHERE es.session_id = $session_id");
        $info = mysqli_fetch_assoc($info_q);
        $sitting_id = ($info && !empty($info['sitting_id'])) ? intval($info['sitting_id']) : 0;

        // Collect all sessions to end (either just this course or all non-ended courses in the shared sitting)
        $sessions_to_end = [];
        if ($sitting_id > 0 && $end_scope !== 'course') {
            $q_all = mysqli_query($conn, "SELECT session_id, course_code FROM exam_session WHERE sitting_id = $sitting_id AND LOWER(status) != 'ended'");
            while ($q_all && $r_all = mysqli_fetch_assoc($q_all)) {
                $sessions_to_end[] = $r_all;
            }
        }
        if (empty($sessions_to_end)) {
            $sessions_to_end[] = ['session_id' => $session_id, 'course_code' => $info['course_code'] ?? 'Exam'];
        }

        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'];
        $path = dirname($_SERVER['REQUEST_URI']);

        foreach ($sessions_to_end as $target) {
            $t_sid = intval($target['session_id']);
            $t_course = $target['course_code'] ?? 'Exam';

            // 1. Update Database Status to 'ended'
            $stmt = mysqli_prepare($conn, "UPDATE exam_session SET status = 'ended' WHERE session_id = ?");
            mysqli_stmt_bind_param($stmt, "i", $t_sid);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            // 2. Tell the Python container to stop this session
            $payload = json_encode(['session_id' => $t_sid]);
            $ch = curl_init('http://python:5000/stop-exam');
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            curl_exec($ch);
            curl_close($ch);

            // 3. Auto-Generate the Final Snapshot Report
            $report_url = "$protocol://$host$path/api/api-generate-report.php?session_id=$t_sid";
            $ch_pdf = curl_init($report_url);
            curl_setopt($ch_pdf, CURLOPT_COOKIE, session_name() . '=' . session_id());
            curl_setopt($ch_pdf, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch_pdf, CURLOPT_TIMEOUT, 5);
            curl_exec($ch_pdf);
            curl_close($ch_pdf);

            // 4. Trigger Notifications on Session End
            $inv_q = mysqli_query($conn, "SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = $t_sid");
            while ($inv_q && $inv = mysqli_fetch_assoc($inv_q)) {
                send_notification($conn, $inv['user_id'], "Exam session #{$t_sid} ({$t_course}) has ENDED. Final attendance report is ready.", "Session Ended");
            }
            $admin_q = mysqli_query($conn, "SELECT user_id FROM users WHERE LOWER(role) IN ('admin', 'administrator')");
            while ($admin_q && $adm = mysqli_fetch_assoc($admin_q)) {
                send_notification($conn, $adm['user_id'], "Exam session #{$t_sid} ({$t_course}) has concluded. Attendance report generated.", "Session Ended");
            }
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