<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    // Mark stale devices offline before rendering
    mysqli_query($conn, "
        UPDATE alert_device
        SET operational_status = 'offline'
        WHERE LOWER(operational_status) = 'active'
          AND (last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 35 SECOND))
    ");

    $message = "";
    if (isset($_GET['status'])) {
        if ($_GET['status'] === 'added') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>Alert device added successfully. Copy its Device ID and API Token into your ESP32 sketch.</div>";
        } elseif ($_GET['status'] === 'updated') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>Alert device updated successfully.</div>";
        } elseif ($_GET['status'] === 'deleted') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>Alert device deleted successfully.</div>";
        }
    }

    $query = "
        SELECT d.*, eh.location
        FROM alert_device d
        LEFT JOIN exam_hall eh ON d.exam_hall_id = eh.exam_hall_id
        ORDER BY eh.location ASC, d.device_id ASC
    ";
    $result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alert Device Management - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css">
    <script src="js/sidebar.js"></script>
    <link rel="stylesheet" href="css/psm/psm.css">
    <style>
        .token-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.78rem;
            padding: 0.25rem 0.55rem;
            border-radius: 0.4rem;
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            color: var(--psm-text-muted);
        }
        .token-copy-btn {
            border: none;
            background: transparent;
            color: var(--psm-primary);
            cursor: pointer;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 0 0.2rem;
        }
    </style>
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
                <div>
                    <h2 class="psm-page-header__title">ESP32 Alert Devices</h2>
                    <p class="psm-page-header__desc">Manage hall sound-alert buzzers triggered automatically on unknown or wrong-hall detections.</p>
                </div>
                <div class="psm-page-header__actions">
                    <a href="add-alert-device.php" class="psm-btn psm-btn--primary">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                        Add Alert Device
                    </a>
                </div>
            </div>

            <?= $message ?>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="alertDeviceTable">
                        <thead>
                            <tr>
                                <th>Device ID</th>
                                <th>Device Name</th>
                                <th>Exam Hall</th>
                                <th>IP : Port</th>
                                <th>API Token</th>
                                <th>Status</th>
                                <th>Sound</th>
                                <th class="psm-table__actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($result && mysqli_num_rows($result) > 0): ?>
                                <?php while ($dev = mysqli_fetch_assoc($result)):
                                    $is_online = (strtolower($dev['operational_status'] ?? '') === 'active');
                                    $is_muted = intval($dev['is_muted'] ?? 0) === 1;
                                    $tok = $dev['api_token'];
                                    $masked = strlen($tok) > 10 ? (substr($tok, 0, 6) . '...' . substr($tok, -4)) : $tok;
                                ?>
                                <tr class="device-row" data-device-id="<?= $dev['device_id'] ?>">
                                    <td class="font-medium psm-u-mono">DEV-<?= intval($dev['device_id']) ?></td>
                                    <td class="font-medium"><?= htmlspecialchars($dev['device_name']) ?></td>
                                    <td><?= htmlspecialchars($dev['location'] ?? 'Unassigned') ?></td>
                                    <td class="psm-u-mono ip-cell" style="font-size: 0.85rem;">
                                        <?= !empty($dev['ip_address']) ? htmlspecialchars($dev['ip_address'] . ':' . $dev['port']) : '<span class="psm-u-subtle">Waiting heartbeat</span>' ?>
                                    </td>
                                    <td>
                                        <span class="token-chip" title="Click Copy to copy full API token">
                                            <span><?= htmlspecialchars($masked) ?></span>
                                            <button type="button" class="token-copy-btn" onclick="copyToken('<?= htmlspecialchars($tok, ENT_QUOTES) ?>', this)">Copy</button>
                                        </span>
                                    </td>
                                    <td class="status-cell">
                                        <?php if ($is_online): ?>
                                            <span class="psm-status psm-status--success">Active</span>
                                        <?php else: ?>
                                            <span class="psm-status psm-status--warning">Offline</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="mute-cell">
                                        <button type="button" class="psm-btn psm-btn--sm <?= $is_muted ? 'psm-btn--ghost-danger' : 'psm-btn--ghost' ?>" onclick="toggleMute(<?= intval($dev['device_id']) ?>, this)">
                                            <?= $is_muted ? 'Muted' : 'Enabled' ?>
                                        </button>
                                    </td>
                                    <td class="psm-table__actions">
                                        <div class="psm-u-row psm-u-row-end psm-u-row-nowrap">
                                            <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost-success" title="Test Buzzer Sound" aria-label="Test sound for device <?= intval($dev['device_id']) ?>" onclick="testAlertDevice(<?= intval($dev['device_id']) ?>, this)">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072m2.828-9.9a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"></path></svg>
                                            </button>
                                            <a href="edit-alert-device.php?id=<?= intval($dev['device_id']) ?>" class="psm-btn psm-btn--icon psm-btn--ghost-brand" title="Edit Device" aria-label="Edit device <?= intval($dev['device_id']) ?>">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                            </a>
                                            <form action="delete-alert-device.php" method="POST" onsubmit="return PSM.ask(event,{title:'Delete alert device?',message:'Are you sure you want to remove this ESP32 alert device?',confirmText:'Delete',tone:'danger',submit:this})" style="margin: 0;">
                                                <input type="hidden" name="device_id" value="<?= intval($dev['device_id']) ?>">
                                                <button type="submit" class="psm-btn psm-btn--icon psm-btn--ghost-danger" title="Delete Device" aria-label="Delete device <?= intval($dev['device_id']) ?>">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8">
                                        <div class="psm-empty">
                                            <p class="psm-empty__title">No alert devices registered</p>
                                            <p class="psm-empty__text">Add an ESP32 alert device and assign it to an exam hall to enable sound alerts.</p>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <script>
        function copyToken(token, btn) {
            navigator.clipboard.writeText(token).then(() => {
                const orig = btn.textContent;
                btn.textContent = 'Copied!';
                setTimeout(() => { btn.textContent = orig; }, 1500);
            }).catch(() => PSM.alert('API Token: ' + token));
        }

        function testAlertDevice(deviceId, btn) {
            btn.disabled = true;
            fetch('api/api-alert-device.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'test', device_id: deviceId, type: 'test' })
            })
            .then(r => r.json())
            .then(res => {
                PSM.alert(res.message || (res.status === 'success' ? 'Sound triggered.' : 'Failed to trigger device.'));
                pollAlertDeviceStatuses();
            })
            .catch(() => PSM.alert('Network error contacting server.'))
            .finally(() => { btn.disabled = false; });
        }

        function toggleMute(deviceId, btn) {
            btn.disabled = true;
            fetch('api/api-alert-device.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'toggle_mute', device_id: deviceId })
            })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    btn.textContent = res.is_muted ? 'Muted' : 'Enabled';
                    btn.className = 'psm-btn psm-btn--sm ' + (res.is_muted ? 'psm-btn--ghost-danger' : 'psm-btn--ghost');
                }
            })
            .finally(() => { btn.disabled = false; });
        }

        function pollAlertDeviceStatuses() {
            if (document.hidden) return;
            fetch('api/api-alert-device.php?action=status')
                .then(r => r.json())
                .then(res => {
                    if (res.status !== 'success') return;
                    (res.data || []).forEach(dev => {
                        const row = document.querySelector(`tr.device-row[data-device-id="${dev.device_id}"]`);
                        if (!row) return;
                        const ipCell = row.querySelector('.ip-cell');
                        if (ipCell) {
                            ipCell.innerHTML = dev.ip_address
                                ? `${dev.ip_address}:${dev.port}`
                                : '<span class="psm-u-subtle">Waiting heartbeat</span>';
                        }
                        const statusCell = row.querySelector('.status-cell');
                        if (statusCell) {
                            const lastSeenHtml = dev.last_seen && dev.last_seen !== 'Never'
                                ? `<div style="font-size:0.72rem;color:var(--psm-text-muted);margin-top:2px;">${dev.last_seen}</div>`
                                : '';
                            statusCell.innerHTML = (dev.operational_status === 'active'
                                ? '<span class="psm-status psm-status--success">Active</span>'
                                : '<span class="psm-status psm-status--warning">Offline</span>') + lastSeenHtml;
                        }
                    });
                })
                .catch(() => {});
        }

        pollAlertDeviceStatuses();
        setInterval(pollAlertDeviceStatuses, 4000);
    </script>
    <script src="js/psm/ui.js"></script>
</body>
</html>
