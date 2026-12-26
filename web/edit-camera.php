<?php
    require_once "db.php";
    include "auth.php";

    // Restrict to Admin
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;
    ensure_camera_source_type_column($conn);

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
        $source_type = strtolower(trim($_POST['source_type'] ?? 'rtsp'));
        if (!in_array($source_type, ['rtsp', 'hardware'], true)) {
            $source_type = 'rtsp';
        }
        $rtsp = ($source_type === 'hardware') ? 'hardware://browser' : trim($_POST['rtsp'] ?? '');
        $cam_type = strtolower(trim($_POST['type'] ?? 'attendance'));
        if (!in_array($cam_type, ['attendance', 'temp leave'], true)) {
            $cam_type = 'attendance';
        }
        
        $update_query = "UPDATE camera SET rtsp = ?, source_type = ?, exam_hall_id = ?, type = ? WHERE camera_id = ?";
        $update_stmt = mysqli_prepare($conn, $update_query);
        mysqli_stmt_bind_param($update_stmt, "ssisi", $rtsp, $source_type, $exam_hall_id, $cam_type, $camera_id);
        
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
                        <label class="psm-label" for="source_type">Camera Source Type</label>
                        <?php $curr_src = (strtolower(trim($camera['source_type'] ?? 'rtsp')) === 'hardware' || stripos($camera['rtsp'] ?? '', 'hardware://') === 0) ? 'hardware' : 'rtsp'; ?>
                        <select class="psm-select" id="source_type" name="source_type" onchange="toggleSourceFields()">
                            <option value="rtsp" <?= ($curr_src === 'rtsp') ? 'selected' : '' ?>>IP Camera (RTSP Stream)</option>
                            <option value="hardware" <?= ($curr_src === 'hardware') ? 'selected' : '' ?>>Device Hardware Camera (Laptop / USB / Phone Browser Node)</option>
                        </select>
                    </div>

                    <div class="psm-field" id="rtspFieldWrap">
                        <label class="psm-label" for="rtsp">RTSP Stream URL</label>
                        <input class="psm-input" type="text" id="rtsp" name="rtsp" required value="<?= htmlspecialchars($camera['rtsp']) ?>">
                        <small class="psm-help">Update the RTSP link if the camera IP or credentials have changed.</small>
                    </div>

                    <div class="psm-field" id="hardwareInfoWrap" style="display: none;">
                        <div style="background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.65rem; padding: 0.9rem; font-size: 0.84rem; color: var(--psm-text-muted);">
                            This camera uses a <strong>Device Hardware Camera Node</strong> (laptop webcam, USB webcam, or phone camera). Open <a href="hardware-camera-node.php?cam=<?= $camera_id ?>" style="color: var(--psm-primary); font-weight: 600;">Hardware Camera Node</a> to stream from your device.
                        </div>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="camera_type">Camera Role / Type</label>
                        <?php $curr_type = strtolower(trim($camera['type'] ?? 'attendance')); ?>
                        <select class="psm-select" id="camera_type" name="type" required>
                            <option value="attendance" <?= ($curr_type === 'attendance') ? 'selected' : '' ?>>Attendance (Initial Verification Only)</option>
                            <option value="temp leave" <?= ($curr_type === 'temp leave') ? 'selected' : '' ?>>Temp Leave (Temporary Leave Departure &amp; Return)</option>
                        </select>
                        <small class="psm-help">Attendance cameras record initial check-ins; Temp Leave cameras track departures and returns.</small>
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
<script>
    function toggleSourceFields() {
        const isHw = document.getElementById('source_type').value === 'hardware';
        document.getElementById('rtspFieldWrap').style.display = isHw ? 'none' : 'block';
        document.getElementById('hardwareInfoWrap').style.display = isHw ? 'block' : 'none';
        const rtspInput = document.getElementById('rtsp');
        rtspInput.required = !isHw;
        if (isHw && !rtspInput.value) rtspInput.value = 'hardware://browser';
    }
    document.addEventListener('DOMContentLoaded', toggleSourceFields);
</script>
</body>
</html>