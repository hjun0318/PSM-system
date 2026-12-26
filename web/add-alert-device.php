<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $error_msg = null;
    $halls_result = mysqli_query($conn, "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC");
    $default_token = 'psm_' . bin2hex(random_bytes(14));

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $device_name = trim($_POST['device_name'] ?? '');
        $exam_hall_id = !empty($_POST['exam_hall_id']) ? intval($_POST['exam_hall_id']) : null;
        $ip_address = trim($_POST['ip_address'] ?? '');
        $ip_val = ($ip_address !== '') ? $ip_address : null;
        $port = intval($_POST['port'] ?? 80);
        if ($port <= 0 || $port > 65535) $port = 80;
        $api_token = trim($_POST['api_token'] ?? '');
        if ($api_token === '') {
            $api_token = 'psm_' . bin2hex(random_bytes(14));
        }

        if ($device_name === '') {
            $error_msg = "Device name is required.";
        } else {
            $stmt = mysqli_prepare($conn, "
                INSERT INTO alert_device (device_name, exam_hall_id, ip_address, port, api_token, operational_status, is_muted)
                VALUES (?, ?, ?, ?, ?, 'offline', 0)
            ");
            mysqli_stmt_bind_param($stmt, "sisis", $device_name, $exam_hall_id, $ip_val, $port, $api_token);
            if (mysqli_stmt_execute($stmt)) {
                mysqli_stmt_close($stmt);
                header("Location: alert-device-management.php?status=added");
                exit();
            } else {
                $error_msg = "Database error: " . mysqli_error($conn);
                mysqli_stmt_close($stmt);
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
    <title>Add Alert Device - Face Recognition Attendance</title>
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
                    <h1 class="psm-page-header__title">Add New Alert Device</h1>
                </div>
                <div class="psm-page-header__actions">
                    <button type="submit" form="addAlertDeviceForm" class="psm-btn psm-btn--primary">Save Device</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert"><?= htmlspecialchars($error_msg) ?></div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad psm-form-narrow">
                <form id="addAlertDeviceForm" action="add-alert-device.php" method="post">
                    <div class="psm-field">
                        <label class="psm-label" for="device_name">Device Name</label>
                        <input class="psm-input" type="text" id="device_name" name="device_name" required placeholder="e.g., Hall 9 Entrance Buzzer" value="<?= htmlspecialchars($_POST['device_name'] ?? '') ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="exam_hall_id">Assign to Exam Hall</label>
                        <select class="psm-select" id="exam_hall_id" name="exam_hall_id">
                            <option value="">-- Leave Unassigned --</option>
                            <?php while ($hall = mysqli_fetch_assoc($halls_result)): ?>
                                <option value="<?= $hall['exam_hall_id'] ?>" <?= (isset($_POST['exam_hall_id']) && intval($_POST['exam_hall_id']) === intval($hall['exam_hall_id'])) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hall['location']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                        <small class="psm-help">Alerts detected in this hall will automatically trigger this ESP32 buzzer.</small>
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="ip_address">IP Address (Optional &mdash; Auto-updated by ESP32 Heartbeat)</label>
                        <input class="psm-input" type="text" id="ip_address" name="ip_address" placeholder="e.g., 192.168.0.150" value="<?= htmlspecialchars($_POST['ip_address'] ?? '') ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="port">Port</label>
                        <input class="psm-input" type="number" id="port" name="port" min="1" max="65535" value="<?= intval($_POST['port'] ?? 80) ?>">
                    </div>

                    <div class="psm-field">
                        <label class="psm-label" for="api_token">API Token (Auto-Generated)</label>
                        <div style="display: flex; gap: 0.5rem;">
                            <input class="psm-input psm-u-mono" type="text" id="api_token" name="api_token" required value="<?= htmlspecialchars($_POST['api_token'] ?? $default_token) ?>">
                            <button type="button" class="psm-btn psm-btn--ghost" onclick="regenToken()">Regenerate</button>
                        </div>
                        <small class="psm-help">Copy this token into <code>API_TOKEN</code> inside your ESP32 Arduino code.</small>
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
