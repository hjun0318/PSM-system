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
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>Camera deleted successfully.</div>";
        } elseif ($_GET['status'] == 'added') {
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>New camera added successfully.</div>";
        } elseif ($_GET['status'] == 'updated') {
            $message = "<div style='background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;'>Camera updated successfully.</div>";
        }
    }

    // Fetch all cameras with their exam hall locations
    $query = "SELECT c.camera_id, c.rtsp, c.operational_status, eh.location 
              FROM camera c 
              LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id 
              ORDER BY eh.location ASC, c.camera_id ASC";
    $result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Camera Management - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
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
            
            <div class="action-bar" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem;">
                <h2 style="font-size: 1.25rem; font-weight: 700; color: var(--text-dark);">System Cameras</h2>
                <a href="add-camera.php" class="btn-add-student" style="background: var(--primary-blue); color: white; padding: 0.625rem 1.25rem; border-radius: 0.5rem; text-decoration: none; font-weight: 600; display: flex; align-items: center; gap: 0.5rem;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Add New Camera
                </a>
            </div>

            <?= $message ?>

            <div class="table-card">
                <div class="table-responsive">
                    <table class="data-table" id="cameraTable">
                        <thead>
                            <tr>
                                <th>Camera ID</th>
                                <th>Exam Hall Location</th>
                                <th>RTSP Stream URL</th>
                                <th>Live Status</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if($result && mysqli_num_rows($result) > 0): ?>
                                <?php while($cam = mysqli_fetch_assoc($result)): ?>
                                <tr class="camera-row" data-cam-id="<?= $cam['camera_id'] ?>" data-rtsp="<?= htmlspecialchars($cam['rtsp']) ?>">
                                    <td class="font-medium">CAM-<?= htmlspecialchars($cam['camera_id']) ?></td>
                                    <td><?= htmlspecialchars($cam['location'] ?? 'Unassigned') ?></td>
                                    <td><span class="rtsp-text" title="<?= htmlspecialchars($cam['rtsp']) ?>"><?= htmlspecialchars($cam['rtsp']) ?></span></td>
                                    <td class="status-cell">
                                        <?php if(strtolower($cam['operational_status']) == 'active'): ?>
                                            <span class="status-pill status-success">Active</span>
                                        <?php else: ?>
                                            <span class="status-pill status-warning">Offline</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-right">
                                        <div class="action-buttons" style="display: flex; gap: 0.5rem; justify-content: flex-end;">
                                            <button type="button" class="btn-icon btn-preview" title="Live Preview" data-cam-id="<?= $cam['camera_id'] ?>" style="color: #10b981; background: #dcfce7; padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; transition: opacity 0.2s;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                            </button>
                                            <a href="edit-camera.php?id=<?= $cam['camera_id'] ?>" class="btn-icon btn-edit" title="Edit Camera" style="color: #2563eb; background: #eff6ff; padding: 0.4rem; border-radius: 0.3rem;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                            </a>
                                            <form action="delete-camera.php" method="POST" onsubmit="return confirm('Are you sure you want to delete this camera permanently?');" style="margin: 0;">
                                                <input type="hidden" name="camera_id" value="<?= $cam['camera_id'] ?>">
                                                <button type="submit" class="btn-icon btn-delete" title="Delete Camera" style="color: #dc2626; background: #fef2f2; padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer;">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" style="text-align: center; padding: 2rem; color: var(--text-muted);">No cameras found. Add a new camera to get started.</td>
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

            // Live Status Polling
            function checkCameraStatuses() {
                const rows = document.querySelectorAll('.camera-row');
                rows.forEach(row => {
                    const camId = row.getAttribute('data-cam-id');
                    const rtsp = row.getAttribute('data-rtsp');
                    const statusCell = row.querySelector('.status-cell');
                    const previewBtn = row.querySelector('.btn-preview');

                    const formData = new URLSearchParams();
                    formData.append('camera_id', camId);
                    formData.append('rtsp', rtsp);

                    fetch('api-check-camera.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: formData.toString()
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'active') {
                            statusCell.innerHTML = '<span class="status-pill status-success">Active</span>';
                            if (previewBtn) {
                                previewBtn.disabled = false;
                                previewBtn.style.opacity = '1';
                                previewBtn.style.cursor = 'pointer';
                            }
                        } else {
                            statusCell.innerHTML = '<span class="status-pill status-warning">Offline</span>';
                            if (previewBtn) {
                                previewBtn.disabled = true;
                                previewBtn.style.opacity = '0.4';
                                previewBtn.style.cursor = 'not-allowed';
                            }
                        }
                    })
                    .catch(error => console.error('Error checking camera status:', error));
                });
            }

            checkCameraStatuses();
            setInterval(checkCameraStatuses, 5000);
        });
    </script>
</body>
</html>