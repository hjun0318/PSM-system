<?php
require_once "db.php";
include "auth.php";

// Ensure only admins can delete exams
$user_role = isset($_SESSION['role']) ? strtolower($_SESSION['role']) : '';
if ($user_role !== 'administrator' && $user_role !== 'admin') {
    die("Unauthorized access.");
}

if (isset($_GET['id']) && !empty($_GET['id'])) {
    $session_id = intval($_GET['id']);

    // Fetch exam details & affected users BEFORE deleting so we can notify them
    $info_stmt = mysqli_prepare($conn, "
        SELECT es.course_code, es.sitting_id, c.course_name, hs.exam_date, hs.start_time, es.end_time, eh.location
        FROM exam_session es
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        LEFT JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
        WHERE es.session_id = ?
        LIMIT 1
    ");
    mysqli_stmt_bind_param($info_stmt, "i", $session_id);
    mysqli_stmt_execute($info_stmt);
    $exam_info = mysqli_fetch_assoc(mysqli_stmt_get_result($info_stmt));
    mysqli_stmt_close($info_stmt);

    $student_user_ids = [];
    $invigilator_user_ids = [];

    if ($exam_info) {
        $course_code = $exam_info['course_code'];
        $stu_q = mysqli_prepare($conn, "
            SELECT DISTINCT s.user_id
            FROM student s
            WHERE s.matric_id IN (
                SELECT matric_id FROM attendance_record WHERE session_id = ?
                UNION
                SELECT matric_id FROM registered_course WHERE course_code = ?
            )
        ");
        mysqli_stmt_bind_param($stu_q, "is", $session_id, $course_code);
        mysqli_stmt_execute($stu_q);
        $stu_res = mysqli_stmt_get_result($stu_q);
        while ($row = mysqli_fetch_assoc($stu_res)) {
            $student_user_ids[] = intval($row['user_id']);
        }
        mysqli_stmt_close($stu_q);

        $inv_q = mysqli_prepare($conn, "
            SELECT DISTINCT i.user_id
            FROM session_invigilator si
            JOIN invigilator i ON si.invigilator_id = i.invigilator_id
            WHERE si.session_id = ?
        ");
        mysqli_stmt_bind_param($inv_q, "i", $session_id);
        mysqli_stmt_execute($inv_q);
        $inv_res = mysqli_stmt_get_result($inv_q);
        while ($row = mysqli_fetch_assoc($inv_res)) {
            $invigilator_user_ids[] = intval($row['user_id']);
        }
        mysqli_stmt_close($inv_q);
    }

    mysqli_begin_transaction($conn);

    try {
        // Delete child records cleanly before removing the exam session
        foreach ([
            "DELETE FROM exam_seat WHERE session_id = ?",
            "DELETE FROM session_invigilator WHERE session_id = ?",
            "DELETE FROM temporary_leave WHERE session_id = ?",
            "DELETE FROM recognition_event WHERE session_id = ?",
            "DELETE FROM attendance_record WHERE session_id = ?",
            "DELETE FROM report WHERE session_id = ?",
            "DELETE FROM exam_session WHERE session_id = ?"
        ] as $del_sql) {
            $stmt_del = mysqli_prepare($conn, $del_sql);
            if ($stmt_del) {
                mysqli_stmt_bind_param($stmt_del, "i", $session_id);
                mysqli_stmt_execute($stmt_del);
                mysqli_stmt_close($stmt_del);
            }
        }

        // Commit transaction
        mysqli_commit($conn);

        // Send cancellation notifications to all affected students and invigilators
        if ($exam_info) {
            $date_fmt = !empty($exam_info['exam_date']) ? date('j F Y', strtotime($exam_info['exam_date'])) : 'scheduled date';
            $time_fmt = (!empty($exam_info['start_time']) && !empty($exam_info['end_time']))
                ? (date('g:ia', strtotime($exam_info['start_time'])) . ' - ' . date('g:ia', strtotime($exam_info['end_time'])))
                : '';
            $hall_str = !empty($exam_info['location']) ? " at {$exam_info['location']}" : '';
            $course_label = $exam_info['course_code'] . (!empty($exam_info['course_name']) ? " ({$exam_info['course_name']})" : '');

            $stu_msg = "Exam Cancelled: The scheduled exam for {$course_label} on {$date_fmt}" . ($time_fmt ? " ({$time_fmt})" : "") . "{$hall_str} has been removed by the administrator.";
            foreach ($student_user_ids as $uid) {
                send_notification($conn, $uid, $stu_msg, 'Schedule');
            }

            // Check if other sibling sessions still remain in this shared sitting (their invigilators are untouched!)
            $remaining_sibling_courses = [];
            if (!empty($exam_info['sitting_id'])) {
                $rem_q = mysqli_prepare($conn, "SELECT course_code FROM exam_session WHERE sitting_id = ?");
                if ($rem_q) {
                    $sit_id_val = intval($exam_info['sitting_id']);
                    mysqli_stmt_bind_param($rem_q, "i", $sit_id_val);
                    mysqli_stmt_execute($rem_q);
                    $rem_res = mysqli_stmt_get_result($rem_q);
                    while ($rr = mysqli_fetch_assoc($rem_res)) {
                        $remaining_sibling_courses[] = $rr['course_code'];
                    }
                    mysqli_stmt_close($rem_q);
                }
            }

            if (count($remaining_sibling_courses) > 0) {
                $rem_list = implode(', ', $remaining_sibling_courses);
                $inv_msg = "Shared Sitting Updated: {$course_label} on {$date_fmt}{$hall_str} was removed, but your invigilation duty remains active for: {$rem_list}.";
            } else {
                if (!empty($exam_info['sitting_id'])) {
                    @mysqli_query($conn, "DELETE FROM hall_sitting WHERE sitting_id = " . intval($exam_info['sitting_id']));
                }
                $inv_msg = "Duty Cancelled: The exam session for {$course_label} on {$date_fmt}" . ($time_fmt ? " ({$time_fmt})" : "") . "{$hall_str} has been deleted by the administrator.";
            }
            foreach ($invigilator_user_ids as $uid) {
                send_notification($conn, $uid, $inv_msg, 'Schedule');
            }
        }

        header("Location: exam-scheduling.php?status=deleted");
        exit();

    } catch (mysqli_sql_exception $exception) {
        mysqli_rollback($conn);
        die("Database deletion error: " . $exception->getMessage());
    }
} else {
    header("Location: exam-scheduling.php");
    exit();
}
?>
