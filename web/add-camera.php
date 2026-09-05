<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;

    // Fetch exam halls for the dropdown
    $halls_query = "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $exam_hall_id = !empty($_POST['exam_hall_id']) ? intval($_POST['exam_hall_id']) : NULL;
        $rtsp = trim($_POST['rtsp']);
        $operational_status = 'offline'; // Default status upon creation

        $insert_query = "INSERT INTO camera (exam_hall_id, rtsp, operational_status) VALUES (?, ?, ?)";
        $stmt = mysqli_prepare($conn, $insert_query);
        mysqli_stmt_bind_param($stmt, "iss", $exam_hall_id, $rtsp, $operational_status);
        
        if (mysqli_stmt_execute($stmt)) {
            header("Location: camera-management.php?status=added");
            exit();
        } else {
            $error_msg = "Database error: " . mysqli_error($conn);
        }
        mysqli_stmt_close($stmt);
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Camera - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/create-exam-session.css">
    <script src="js/sidebar.js"></script>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php 
            $page_title = "Camera Management";
            include "topbar.php";
        ?>
        <main class="content-area">
            <div class="create-header">
                <div class="create-header-left">
                    <a href="camera-management.php" class="back-btn">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <span class="page-badge">Add New Camera</span>
                </div>
                <button type="submit" form="addCameraForm" class="btn-create-submit">Save Camera</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card" style="max-width: 600px; margin: 0 auto;">
                <form id="addCameraForm" action="add-camera.php" method="post">
                    <div class="form-group" style="margin-bottom: 1.5rem;">
                        <label>RTSP Stream URL</label>
                        <input type="text" name="rtsp" required placeholder="rtsp://username:password@ip_address:port/stream" value="<?= isset($_POST['rtsp']) ? htmlspecialchars($_POST['rtsp']) : '' ?>">
                        <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Enter the full RTSP link required to connect to the IP camera.</small>
                    </div>

                    <div class="form-group">
                        <label>Assign to Exam Hall (Optional)</label>
                        <select name="exam_hall_id" style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                            <option value="">-- Leave Unassigned --</option>
                            <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                <option value="<?= $hall['exam_hall_id'] ?>" <?= (isset($_POST['exam_hall_id']) && $_POST['exam_hall_id'] == $hall['exam_hall_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hall['location']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </form>
            </div>
        </main>
    </div>
</body>
</html>