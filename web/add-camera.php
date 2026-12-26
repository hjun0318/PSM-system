<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;
    ensure_camera_source_type_column($conn);

    // Fetch exam halls for the dropdown
    $halls_query = "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);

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
        $operational_status = 'offline'; // Default status upon creation

        $insert_query = "INSERT INTO camera (exam_hall_id, rtsp, source_type, type, operational_status) VALUES (?, ?, ?, ?, ?)";
        $stmt = mysqli_prepare($conn, $insert_query);
        mysqli_stmt_bind_param($stmt, "issss", $exam_hall_id, $rtsp, $source_type, $cam_type, $operational_status);
        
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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Camera - Face Recognition Attendance</title>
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
                    <h1 class="psm-page-header__title">Add New Camera</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="addCameraForm" class="psm-btn psm-btn--primary">Save Camera</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="addCameraForm" action="add-camera.php" method="post">

                    <div class="psm-field">
                        <label class="psm-label" for="source_type">Camera Source Type</label>
                        <select class="psm-select" id="source_type" name="source_type" onchange="toggleSourceFields()">
                            <option value="rtsp" <?= (($_POST['source_type'] ?? 'rtsp') === 'rtsp') ? 'selected' : '' ?>>IP Camera (RTSP Stream)</option>
                            <option value="hardware" <?= (($_POST['source_type'] ?? '') === 'hardware') ? 'selected' : '' ?>>Device Hardware Camera (Laptop / USB / Phone Browser Node)</option>
                        </select>
                        <small class="psm-help">Choose <strong>Device Hardware Camera</strong> when campus WiFi blocks IP camera RTSP streams.</small>
                    </div>

                    <div class="psm-field" id="rtspFieldWrap">
                        <label class="psm-label" for="rtsp">RTSP Stream URL</label>
                        <input class="psm-input" type="text" id="rtsp" name="rtsp" required placeholder="rtsp://username:password@ip_address:port/stream" value="<?= isset($_POST['rtsp']) ? htmlspecialchars($_POST['rtsp']) : '' ?>">
                        <small class="psm-help">Enter the full RTSP link required to connect to the IP camera.</small>
                    </div>

                    <div class="psm-field" id="hardwareDetectWrap" style="display: none;">
                        <div style="background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.65rem; padding: 1rem;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.6rem;">
                                <strong style="font-size: 0.88rem; color: var(--psm-text);">Local Hardware Camera Detection</strong>
                                <button type="button" class="psm-btn psm-btn--secondary psm-btn--sm" onclick="detectLocalHardwareCameras()">Detect Hardware Cameras</button>
                            </div>
                            <div id="hwDetectResult" style="font-size: 0.82rem; color: var(--psm-text-muted);">
                                Click <strong>Detect Hardware Cameras</strong> to scan cameras attached to this device. After saving, open <strong>Hardware Camera Node</strong> to start streaming.
                            </div>
                        </div>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="camera_type">Camera Role / Type</label>
                        <select class="psm-select" id="camera_type" name="type" required>
                            <option value="attendance" <?= (($_POST['type'] ?? 'attendance') === 'attendance') ? 'selected' : '' ?>>Attendance (Initial Verification Only)</option>
                            <option value="temp leave" <?= (($_POST['type'] ?? '') === 'temp leave') ? 'selected' : '' ?>>Temp Leave (Temporary Leave Departure &amp; Return)</option>
                        </select>
                        <small class="psm-help">Each exam hall requires at least 1 Attendance camera and 1 Temp Leave camera online to start an exam.</small>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="exam_hall_id">Assign to Exam Hall (Optional)</label>
                        <select class="psm-select" id="exam_hall_id" name="exam_hall_id">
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
<script src="js/psm/ui.js"></script>
<script>
    function toggleSourceFields() {
        const isHw = document.getElementById('source_type').value === 'hardware';
        document.getElementById('rtspFieldWrap').style.display = isHw ? 'none' : 'block';
        document.getElementById('hardwareDetectWrap').style.display = isHw ? 'block' : 'none';
        const rtspInput = document.getElementById('rtsp');
        rtspInput.required = !isHw;
        if (isHw && !rtspInput.value) rtspInput.value = 'hardware://browser';
    }
    async function detectLocalHardwareCameras() {
        const out = document.getElementById('hwDetectResult');
        if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
            out.innerHTML = '<span style="color:var(--psm-danger);">Browser camera API unavailable. Open this page via HTTPS (https://www.uthm-psm.com) or localhost.</span>';
            return;
        }
        out.textContent = 'Scanning attached camera hardware...';
        try {
            const tempStream = await navigator.mediaDevices.getUserMedia({ video: true });
            tempStream.getTracks().forEach(t => t.stop());
            const devices = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
            if (!devices.length) {
                out.innerHTML = '<span style="color:var(--psm-warning-text);">No hardware cameras detected on this device.</span>';
                return;
            }
            out.innerHTML = '<div style="color:var(--psm-success-text);font-weight:600;margin-bottom:0.35rem;">Detected ' + devices.length + ' hardware camera(s):</div>' +
                devices.map((d, idx) => `<div style="padding:0.2rem 0;">• <strong>Camera ${idx + 1}:</strong> ${d.label || ('Video Input #' + (idx + 1))}</div>`).join('');
        } catch (err) {
            out.innerHTML = '<span style="color:var(--psm-danger);">Permission denied or camera busy: ' + err.message + '</span>';
        }
    }
    document.addEventListener('DOMContentLoaded', toggleSourceFields);
</script>
</body>
</html>