<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $device_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    if ($device_id <= 0) {
        header("Location: alert-device-management.php");
        exit();
    }

    $stmt = mysqli_prepare($conn, "SELECT * FROM alert_device WHERE device_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $device_id);
    mysqli_stmt_execute($stmt);
    $device = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$device) {
        header("Location: alert-device-management.php");
        exit();
    }

    $error_msg = null;
    $halls_result = mysqli_query($conn, "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $device_name = trim($_POST['device_name'] ?? '');
        $exam_hall_id = !empty($_POST['exam_hall_id']) ? intval($_POST['exam_hall_id']) : null;
        $ip_address = trim($_POST['ip_address'] ?? '');
        $ip_val = ($ip_address !== '') ? $ip_address : null;
        $port = intval($_POST['port'] ?? 80);
        if ($port <= 0 || $port > 65535) $port = 80;
        $api_token = trim($_POST['api_token'] ?? $device['api_token']);
        $is_muted = isset($_POST['is_muted']) ? 1 : 0;

        if ($device_name === '' || $api_token === '') {
            $error_msg = "Device name and API token are required.";
        } else {
            $upd = mysqli_prepare($conn, "
                UPDATE alert_device
                SET device_name = ?, exam_hall_id = ?, ip_address = ?, port = ?, api_token = ?, is_muted = ?
                WHERE device_id = ?
            ");
            mysqli_stmt_bind_param($upd, "sisisii", $device_name, $exam_hall_id, $ip_val, $port, $api_token, $is_muted, $device_id);
            if (mysqli_stmt_execute($upd)) {
                mysqli_stmt_close($upd);
                header("Location: alert-device-management.php?status=updated");
                exit();
            } else {
                $error_msg = "Database error: " . mysqli_error($conn);
                mysqli_stmt_close($upd);
            }
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Alert Device - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    <link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php
            $page_title = "Alert Device Management";
            include "topbar.php";
        ?>
        <main class="content-area">
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="alert-device-management.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Alert Devices" aria-label="Back to Alert Devices">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Edit Alert Device (DEV-<?= intval($device['device_id']) ?>)</h1>
                </div>
                <div class="psm-page-header__actions">
                    <button type="submit" form="editAlertDeviceForm" class="psm-btn psm-btn--primary">Save Updates</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert"><?= htmlspecialchars($error_msg) ?></div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="editAlertDeviceForm" action="edit-alert-device.php?id=<?= intval($device['device_id']) ?>" method="post">
                    <div class="psm-field">
                        <label class="psm-label" for="device_id_disp">Device ID</label>
                        <input class="psm-input psm-u-mono" type="text" id="device_id_disp" value="DEV-<?= intval($device['device_id']) ?>" readonly>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="device_name">Device Name</label>
                        <input class="psm-input" type="text" id="device_name" name="device_name" required value="<?= htmlspecialchars($device['device_name']) ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="exam_hall_id">Assign to Exam Hall</label>
                        <select class="psm-select" id="exam_hall_id" name="exam_hall_id">
                            <option value="">-- Leave Unassigned --</option>
                            <?php while ($hall = mysqli_fetch_assoc($halls_result)): ?>
                                <option value="<?= $hall['exam_hall_id'] ?>" <?= (intval($device['exam_hall_id'] ?? 0) === intval($hall['exam_hall_id'])) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hall['location']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="ip_address">IP Address</label>
                        <input class="psm-input" type="text" id="ip_address" name="ip_address" placeholder="Auto-filled on ESP32 heartbeat" value="<?= htmlspecialchars($device['ip_address'] ?? '') ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="port">Port</label>
                        <input class="psm-input" type="number" id="port" name="port" min="1" max="65535" value="<?= intval($device['port'] ?? 80) ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="api_token">API Token</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <input class="psm-input psm-u-mono" type="text" id="api_token" name="api_token" required value="<?= htmlspecialchars($device['api_token']) ?>">
                            <button type="button" class="psm-btn psm-btn--ghost" onclick="regenToken()">Regenerate</button>
                        </div>
                        <small class="psm-help">If you regenerate the token, remember to update <code>API_TOKEN</code> on the ESP32 as well.</small>
                    </div>

                    <div class="psm-field" style="display: flex; align-items: center; gap: 0.6rem;">
                        <input type="checkbox" id="is_muted" name="is_muted" value="1" <?= intval($device['is_muted'] ?? 0) === 1 ? 'checked' : '' ?>>
                        <label for="is_muted" style="margin: 0; font-weight: 500; cursor: pointer;">Mute buzzer alerts for this device</label>
                    </div>
                </form>
            </div>
        </main>
    </div>
    <script>
        function regenToken() {
            const bytes = new Uint8Array(14);
            crypto.getRandomValues(bytes);
            const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
            document.getElementById('api_token').value = 'psm_' + hex;
        }
    </script>
    <script src="js/psm/ui.js"></script>
</body>
</html>
