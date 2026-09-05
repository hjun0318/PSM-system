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

        $stmt = mysqli_prepare($conn, "UPDATE attendance_record SET status=?, timestamp=? WHERE record_id=?");
        mysqli_stmt_bind_param($stmt, "ssi", $status, $timestamp, $record_id);
        
        if(mysqli_stmt_execute($stmt)) {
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Attendance - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css"> <!-- Reusing form styles -->

    <script src="js/sidebar.js"></script>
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
            <div class="page-header">
                <a href="attendance-logging.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <span class="page-badge">Record ID: <?= htmlspecialchars($record['record_id']) ?></span>
            </div>

            <?php if (isset($error_msg)): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= $error_msg ?>
                </div>
            <?php endif; ?>

            <form action="edit-attendance.php?id=<?= $record_id ?>" method="post">
                <input type="hidden" name="record_id" value="<?= $record['record_id'] ?>">
                
                <div class="card info-card" style="max-width: 600px; margin: 0 auto;">
                    
                    <!-- Read-Only Context Information -->
                    <div class="form-group">
                        <label>Student Name</label>
                        <input type="text" value="<?= htmlspecialchars($record['name']) ?>" disabled style="background-color: #f3f4f6;">
                    </div>

                    <div class="form-group">
                        <label>Matric Number</label>
                        <input type="text" value="<?= htmlspecialchars($record['matric_id']) ?>" disabled style="background-color: #f3f4f6;">
                    </div>

                    <div class="form-group">
                        <label>Exam Course</label>
                        <input type="text" value="<?= htmlspecialchars($record['course_code']) ?>" disabled style="background-color: #f3f4f6;">
                    </div>

                    <hr style="border: 0; border-top: 1px solid #e5e7eb; margin: 1rem 0;">

                    <!-- Editable Fields -->
                    <div class="form-group">
                        <label>Attendance Status</label>
                        <select name="status" required>
                            <option value="Attend" <?= strtolower($record['status']) == 'attend' ? 'selected' : '' ?>>Attend</option>
                            <option value="Absent" <?= strtolower($record['status']) == 'absent' ? 'selected' : '' ?>>Absent</option>
                            <option value="Late" <?= strtolower($record['status']) == 'late' ? 'selected' : '' ?>>Late</option>
                            <option value="Excused" <?= strtolower($record['status']) == 'excused' ? 'selected' : '' ?>>Excused</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Time of Entry</label>
                        <!-- HTML5 datetime-local requires YYYY-MM-DDThh:mm format -->
                        <input type="datetime-local" name="timestamp" 
                               value="<?= $record['timestamp'] ? date('Y-m-d\TH:i', strtotime($record['timestamp'])) : '' ?>">
                    </div>
                    
                    <div class="form-footer" style="margin-top: 1rem; padding-bottom: 0;">
                        <button type="submit" class="btn btn-submit-large">Save Changes</button>
                    </div>
                </div>
            </form>
        </main>
    </div>

</body>
</html>