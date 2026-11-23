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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Camera - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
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
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="camera-management.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Camera Management" aria-label="Back to Camera Management">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Edit Camera (CAM-<?= htmlspecialchars($camera['camera_id']) ?>)</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="editCameraForm" class="psm-btn psm-btn--primary">Save Updates</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="editCameraForm" action="edit-camera.php?id=<?= $camera_id ?>" method="post">

                    <div class="psm-field">
                        <label class="psm-label" for="camera_id">Camera ID</label>
                        <input class="psm-input" type="text" id="camera_id" value="CAM-<?= htmlspecialchars($camera['camera_id']) ?>" readonly>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="rtsp">RTSP Stream URL</label>
                        <input class="psm-input" type="text" id="rtsp" name="rtsp" required value="<?= htmlspecialchars($camera['rtsp']) ?>">
                        <small class="psm-help">Update the RTSP link if the camera IP or credentials have changed.</small>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="exam_hall_id">Assign to Exam Hall (Optional)</label>
                        <select class="psm-select" id="exam_hall_id" name="exam_hall_id">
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
<script src="js/psm/ui.js"></script>
</body>
</html>