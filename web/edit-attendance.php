<?php
    require_once "db.php";
    include "auth.php";

    // --- HANDLE FORM SUBMISSION (UPDATE) ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['record_id'])) {
        $record_id = intval($_POST['record_id']);
        $status = $_POST['status'];
        $timestamp = $_POST['timestamp']; 
        
        // Convert empty timestamp to NULL for the database
        if (empty($timestamp)) {
            $timestamp = NULL;
        }
        $is_absent_update = !in_array(strtolower(trim($status)), ['attend', 'present'], true);
        if ($is_absent_update) {
            $timestamp = NULL;
        }

        ensure_attendance_leave_column($conn);
        $info_stmt = mysqli_prepare($conn, "SELECT ar.session_id, s.user_id FROM attendance_record ar JOIN student s ON ar.matric_id = s.matric_id WHERE ar.record_id = ? LIMIT 1");
        $rec_sid = 0;
        $rec_suid = 0;
        if ($info_stmt) {
            mysqli_stmt_bind_param($info_stmt, "i", $record_id);
            mysqli_stmt_execute($info_stmt);
            $ir = mysqli_fetch_assoc(mysqli_stmt_get_result($info_stmt));
            mysqli_stmt_close($info_stmt);
            if ($ir) {
                $rec_sid = intval($ir['session_id']);
                $rec_suid = intval($ir['user_id']);
            }
        }

        if ($is_absent_update) {
            $stmt = mysqli_prepare($conn, "UPDATE attendance_record SET status=?, timestamp=NULL, leave_time=NULL WHERE record_id=?");
            mysqli_stmt_bind_param($stmt, "si", $status, $record_id);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE attendance_record SET status=?, timestamp=? WHERE record_id=?");
            mysqli_stmt_bind_param($stmt, "ssi", $status, $timestamp, $record_id);
        }
        
        if(mysqli_stmt_execute($stmt)) {
            if ($rec_sid > 0) {
                if ($is_absent_update && $rec_suid > 0) {
                    $project_root = dirname(__DIR__);
                    foreach (["/app/shared/exam_session/{$rec_sid}/", "{$project_root}/shared/exam_session/{$rec_sid}/"] as $d) {
                        foreach (["{$rec_suid}.jpg", "exam_leave_{$rec_suid}.jpg"] as $f) {
                            if (file_exists($d . $f)) @unlink($d . $f);
                        }
                    }
                }
                @touch(sys_get_temp_dir() . "/psm_report_dirty_{$rec_sid}");
            }
            header("Location: attendance-logging.php?status=updated");
            exit();
        } else {
            $error_msg = "Failed to update record.";
        }
        mysqli_stmt_close($stmt);
    }

    // --- FETCH CURRENT DATA ---
    if (!isset($_GET['id'])) {
        header("Location: attendance-logging.php");
        exit();
    }

    $record_id = intval($_GET['id']);
    $query = "SELECT 
                ar.record_id, 
                u.name, 
                s.matric_id, 
                es.course_code, 
                ar.timestamp, 
                ar.status 
              FROM attendance_record ar
              JOIN student s ON ar.matric_id = s.matric_id
              JOIN users u ON s.user_id = u.user_id
              JOIN exam_session es ON ar.session_id = es.session_id
              WHERE ar.record_id = ?";
              
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $record_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $record = mysqli_fetch_assoc($result);

    if(!$record) {
        die("Record not found.");
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Attendance - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css"> <!-- Reusing form styles -->

    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Attendance Logging";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="attendance-logging.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Attendance Logging" aria-label="Back to Attendance Logging">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <div>
                        <h1 class="psm-page-header__title">Edit Attendance Record</h1>
                        <p class="psm-page-header__desc">Record ID <?= htmlspecialchars($record['record_id']) ?></p>
                    </div>
                </div>
            </div>

            <?php if (isset($error_msg)): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= $error_msg ?>
                </div>
            <?php endif; ?>

            <form action="edit-attendance.php?id=<?= $record_id ?>" method="post">
                <input type="hidden" name="record_id" value="<?= $record['record_id'] ?>">
                
                <div class="psm-panel psm-panel--pad psm-form-narrow">
                    
                    <!-- Read-Only Context Information -->
                    <div class="psm-field">
                        <label class="psm-label" for="ctx_name">Student Name</label>
                        <input class="psm-input" type="text" id="ctx_name" value="<?= htmlspecialchars($record['name']) ?>" disabled>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="ctx_matric">Matric Number</label>
                        <input class="psm-input" type="text" id="ctx_matric" value="<?= htmlspecialchars($record['matric_id']) ?>" disabled>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="ctx_course">Exam Course</label>
                        <input class="psm-input" type="text" id="ctx_course" value="<?= htmlspecialchars($record['course_code']) ?>" disabled>
                    </div>

                    <hr class="psm-divider">

                    <!-- Editable Fields -->
                    <div class="psm-field">
                        <label class="psm-label" for="edit_status">Attendance Status</label>
                        <select class="psm-select" name="status" id="edit_status" required>
                            <option value="Attend" <?= strtolower($record['status']) == 'attend' ? 'selected' : '' ?>>Attend</option>
                            <option value="Absent" <?= strtolower($record['status']) == 'absent' ? 'selected' : '' ?>>Absent</option>
                            <option value="Late" <?= strtolower($record['status']) == 'late' ? 'selected' : '' ?>>Late</option>
                            <option value="Excused" <?= strtolower($record['status']) == 'excused' ? 'selected' : '' ?>>Excused</option>
                        </select>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="edit_timestamp">Time of Entry</label>
                        <!-- HTML5 datetime-local requires YYYY-MM-DDThh:mm format -->
                        <input class="psm-input" type="datetime-local" id="edit_timestamp" name="timestamp" value="<?= $record['timestamp'] ? date('Y-m-d\TH:i', strtotime($record['timestamp'])) : '' ?>">
                    </div>
                    
                    <div class="psm-form-footer">
                        <button type="submit" class="psm-btn psm-btn--primary psm-btn--lg">Save Changes</button>
                    </div>
                </div>
            </form>
        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>