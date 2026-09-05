<?php
    require_once "db.php";
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;

    // 1. Verify the camera exists
    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: camera-management.php");
        exit();
    }

    $camera_id = intval($_GET['id']);

    $fetch_query = "SELECT * FROM camera WHERE camera_id = ?";
    $stmt = mysqli_prepare($conn, $fetch_query);
    mysqli_stmt_bind_param($stmt, "i", $camera_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $camera = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$camera) {
        header("Location: camera-management.php");
        exit();
    }

    // Fetch exam halls for the dropdown
    $halls_query = "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);

    // 2. Handle the update submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $exam_hall_id = !empty($_POST['exam_hall_id']) ? intval($_POST['exam_hall_id']) : NULL;
        $rtsp = trim($_POST['rtsp']);
        
        $update_query = "UPDATE camera SET rtsp = ?, exam_hall_id = ? WHERE camera_id = ?";
        $update_stmt = mysqli_prepare($conn, $update_query);
        mysqli_stmt_bind_param($update_stmt, "sii", $rtsp, $exam_hall_id, $camera_id);
        
        if (mysqli_stmt_execute($update_stmt)) {
            header("Location: camera-management.php?status=updated");
            exit();
        } else {
            $error_msg = "Database error: " . mysqli_error($conn);
        }
        mysqli_stmt_close($update_stmt);
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Camera - Face Recognition Attendance</title>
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
                    <span class="page-badge">Edit Camera (CAM-<?= htmlspecialchars($camera['camera_id']) ?>)</span>
                </div>
                <button type="submit" form="editCameraForm" class="btn-create-submit">Save Updates</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card" style="max-width: 600px; margin: 0 auto;">
                <form id="editCameraForm" action="edit-camera.php?id=<?= $camera_id ?>" method="post">
                    
                    <div class="form-group" style="margin-bottom: 1.5rem;">
                        <label>Camera ID</label>
                        <input type="text" value="CAM-<?= htmlspecialchars($camera['camera_id']) ?>" readonly style="background-color: #f3f4f6; color: #6b7280; cursor: not-allowed; border-color: #d1d5db;">
                    </div>

                    <div class="form-group" style="margin-bottom: 1.5rem;">
                        <label>RTSP Stream URL</label>
                        <input type="text" name="rtsp" required value="<?= htmlspecialchars($camera['rtsp']) ?>">
                        <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Update the RTSP link if the camera IP or credentials have changed.</small>
                    </div>

                    <div class="form-group">
                        <label>Assign to Exam Hall (Optional)</label>
                        <select name="exam_hall_id" style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                            <option value="">-- Leave Unassigned --</option>
                            <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                <option value="<?= $hall['exam_hall_id'] ?>" <?= ($camera['exam_hall_id'] == $hall['exam_hall_id']) ? 'selected' : '' ?>>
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