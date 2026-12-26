<?php
    require_once "db.php";
    include "auth.php";

    // Restrict to Admin (Optional: adjust based on your role rules)
    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $message = "";
    if (isset($_GET['status'])) {
        if ($_GET['status'] == 'deleted') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>Camera deleted successfully.</div>";
        } elseif ($_GET['status'] == 'added') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>New camera added successfully.</div>";
        } elseif ($_GET['status'] == 'updated') {
            $message = "<div class='psm-alert psm-alert--success' role='status'>Camera updated successfully.</div>";
        }
    }

    // Fetch all cameras with their exam hall locations and role type
    $query = "SELECT c.camera_id, c.rtsp, c.type, c.operational_status, eh.location 
              FROM camera c 
              LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id 
              ORDER BY eh.location ASC, c.camera_id ASC";
    $result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Camera Management - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css"> <!-- Reusing table styles -->
    <script src="js/sidebar.js"></script>
    <style>
        .rtsp-text {
            max-width: 250px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: inline-block;
            vertical-align: middle;
            color: var(--text-muted);
            font-family: monospace;
            font-size: 0.85rem;
        }
    </style>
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
                <div>
                    <h2 class="psm-page-header__title">System Cameras</h2>
                    <!-- <p class="psm-page-header__desc">Hall cameras, their RTSP source and live status.</p> -->
                </div>
                <div class="psm-page-header__actions">
                    <a href="add-camera.php" class="psm-btn psm-btn--primary">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                        Add New Camera
                    </a>
                </div>
            </div>

            <?= $message ?>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="cameraTable">
                        <thead>
                            <tr>
                                <th>Camera ID</th>
                                <th>Role / Type</th>
                                <th>Exam Hall Location</th>
                                <th>RTSP Stream URL</th>
                                <th>Live Status</th>
                                <th class="psm-table__actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if($result && mysqli_num_rows($result) > 0): ?>
                                <?php while($cam = mysqli_fetch_assoc($result)): ?>
                                <?php
                                    $cam_type_val = strtolower(trim($cam['type'] ?? 'attendance'));
                                    $is_hw_cam = (strtolower(trim($cam['source_type'] ?? 'rtsp')) === 'hardware') || (stripos($cam['rtsp'] ?? '', 'hardware://') === 0);
                                ?>
                                <tr class="camera-row" data-cam-id="<?= $cam['camera_id'] ?>" data-rtsp="<?= htmlspecialchars($cam['rtsp']) ?>">
                                    <td class="font-medium">
                                        CAM-<?= htmlspecialchars($cam['camera_id']) ?>
                                        <?php if ($is_hw_cam): ?>
                                            <span class="psm-badge psm-badge--info" style="margin-left: 0.35rem; font-size: 0.68rem;">Hardware</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($cam_type_val === 'temp leave'): ?>
                                            <span class="psm-badge psm-badge--warning">Temp Leave</span>
                                        <?php else: ?>
                                            <span class="psm-badge psm-badge--brand">Attendance</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($cam['location'] ?? 'Unassigned') ?></td>
                                    <td>
                                        <?php if ($is_hw_cam): ?>
                                            <a href="hardware-camera-node.php?cam=<?= intval($cam['camera_id']) ?>" class="psm-btn psm-btn--secondary psm-btn--sm" style="font-size: 0.78rem;">Launch Camera Node</a>
                                        <?php else: ?>
                                            <span class="rtsp-text" title="<?= htmlspecialchars($cam['rtsp']) ?>"><?= htmlspecialchars($cam['rtsp']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="status-cell">
                                        <?php if(strtolower($cam['operational_status']) == 'active'): ?>
                                            <span class="psm-status psm-status--success">Active</span>
                                        <?php else: ?>
                                            <span class="psm-status psm-status--warning">Offline</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="psm-table__actions">
                                        <div class="psm-u-row psm-u-row-end psm-u-row-nowrap">
                                            <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost-success btn-preview" title="Live Preview" aria-label="Open live preview for camera <?= htmlspecialchars($cam['camera_id']) ?>" data-cam-id="<?= $cam['camera_id'] ?>">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                            </button>
                                            <a href="edit-camera.php?id=<?= $cam['camera_id'] ?>" class="psm-btn psm-btn--icon psm-btn--ghost-brand" title="Edit Camera" aria-label="Edit camera <?= htmlspecialchars($cam['camera_id']) ?>">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                            </a>
                                            <form action="delete-camera.php" method="POST" onsubmit="return PSM.ask(event,{title:'Delete this camera?',message:'Are you sure you want to delete this camera permanently?',confirmText:'Delete',tone:'danger',submit:this})" style="margin: 0;">
                                                <input type="hidden" name="camera_id" value="<?= $cam['camera_id'] ?>">
                                                <button type="submit" class="psm-btn psm-btn--icon psm-btn--ghost-danger" title="Delete Camera" aria-label="Delete camera <?= htmlspecialchars($cam['camera_id']) ?>">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5">
                                        <div class="psm-empty">
                                            <p class="psm-empty__title">No cameras found</p>
                                            <p class="psm-empty__text">Add a new camera to start monitoring exam halls.</p>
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
        document.addEventListener('DOMContentLoaded', function() {
            // Handle Preview Button Clicks
            document.querySelectorAll('.btn-preview').forEach(btn => {
                btn.addEventListener('click', function() {
                    if (!this.disabled) {
                        const camId = this.getAttribute('data-cam-id');
                        window.open('view-camera.php?id=' + camId, '_blank');
                    }
                });
            });

            // Live Status Polling (Optimized: 1 request instead of N requests)
            function checkCameraStatuses() {
                fetch('api/api-check-camera.php')
                .then(response => response.json())
                .then(result => {
                    if (result.status === 'success') {
                        const cameraData = result.data;
                        
                        document.querySelectorAll('.camera-row').forEach(row => {
                            const camId = row.getAttribute('data-cam-id');
                            const statusCell = row.querySelector('.status-cell');
                            const previewBtn = row.querySelector('.btn-preview');
                            
                            if (cameraData[camId]) {
                                if (cameraData[camId] === 'active') {
                                    statusCell.innerHTML = '<span class="psm-status psm-status--success">Active</span>';
                                    if (previewBtn) {
                                        previewBtn.disabled = false;
                                        previewBtn.style.opacity = '1';
                                        previewBtn.style.cursor = 'pointer';
                                    }
                                } else {
                                    statusCell.innerHTML = '<span class="psm-status psm-status--warning">Offline</span>';
                                    if (previewBtn) {
                                        previewBtn.disabled = true;
                                        previewBtn.style.opacity = '0.4';
                                        previewBtn.style.cursor = 'not-allowed';
                                    }
                                }
                            }
                        });
                    }
                })
                .catch(error => console.error('Error checking camera statuses:', error));
            }

            checkCameraStatuses();
            setInterval(checkCameraStatuses, 3000);
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>