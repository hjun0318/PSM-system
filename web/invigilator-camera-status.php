<?php
    require_once "db.php";
    include "auth.php";

    $user_role = strtolower($_SESSION['role'] ?? '');
    if (!in_array($user_role, ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $user_id = intval($_SESSION['user_id'] ?? 0);
    $is_admin = in_array($user_role, ['admin', 'administrator']);

    if ($is_admin) {
        $query = "
            SELECT c.camera_id, c.rtsp, c.type, c.operational_status, eh.location, eh.exam_hall_id,
                   es.session_id, es.course_code, cr.course_name, hs.exam_date, hs.start_time, es.end_time, es.status as session_status
            FROM camera c
            LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id
            LEFT JOIN hall_sitting hs ON eh.exam_hall_id = hs.exam_hall_id
            LEFT JOIN exam_session es ON hs.sitting_id = es.sitting_id
            LEFT JOIN course cr ON es.course_code = cr.course_code
            ORDER BY eh.location ASC, c.camera_id ASC
        ";
        $result = mysqli_query($conn, $query);
    } else {
        $query = "
            SELECT c.camera_id, c.rtsp, c.type, c.operational_status, eh.location, eh.exam_hall_id,
                   es.session_id, es.course_code, cr.course_name, hs.exam_date, hs.start_time, es.end_time, es.status as session_status
            FROM session_invigilator si
            JOIN invigilator i ON si.invigilator_id = i.invigilator_id
            JOIN exam_session es ON si.session_id = es.session_id
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
            JOIN camera c ON c.exam_hall_id = eh.exam_hall_id
            LEFT JOIN course cr ON es.course_code = cr.course_code
            WHERE i.user_id = ?
            ORDER BY hs.exam_date ASC, hs.start_time ASC, c.camera_id ASC
        ";
        $stmt = mysqli_prepare($conn, $query);
        mysqli_stmt_bind_param($stmt, "i", $user_id);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
    }

    $cameras_by_id = [];
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $cid = intval($row['camera_id']);
            if (!isset($cameras_by_id[$cid])) {
                $cameras_by_id[$cid] = [
                    'camera_id' => $cid,
                    'rtsp' => $row['rtsp'] ?? '',
                    'type' => $row['type'] ?? 'attendance',
                    'operational_status' => $row['operational_status'] ?? 'offline',
                    'location' => $row['location'] ?? 'Unassigned',
                    'exam_hall_id' => $row['exam_hall_id'] ?? null,
                    'sessions' => []
                ];
            }
            if (!empty($row['session_id'])) {
                $sid = intval($row['session_id']);
                if (!isset($cameras_by_id[$cid]['sessions'][$sid])) {
                    $cameras_by_id[$cid]['sessions'][$sid] = [
                        'session_id' => $sid,
                        'course_code' => $row['course_code'] ?? '',
                        'course_name' => $row['course_name'] ?? '',
                        'exam_date' => $row['exam_date'] ?? '',
                        'start_time' => $row['start_time'] ?? '',
                        'end_time' => $row['end_time'] ?? '',
                        'session_status' => $row['session_status'] ?? ''
                    ];
                }
            }
        }
    }
    $cameras = array_values($cameras_by_id);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assigned Session Cameras - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/student-management.css">
    <script src="js/sidebar.js"></script>
    <style>
        .rtsp-text {
            max-width: 220px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: inline-block;
            vertical-align: middle;
            color: var(--psm-text-muted);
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
            $page_title = "Camera Status";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <!-- <div class="psm-page-header">
                <div>
                    <h2 class="psm-page-header__title">Assigned Session Cameras</h2>
                    <p class="psm-page-header__desc">Monitor live status and video streams for cameras in exam halls assigned to your invigilation duties.</p>
                </div>
            </div> -->

            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search by hall, course, or camera ID&hellip;" aria-label="Search cameras">
                </div>
                <span class="psm-toolbar__spacer"></span>
                <span class="psm-u-subtle" id="cameraCountLabel"><?= count($cameras) ?> camera<?= count($cameras) === 1 ? '' : 's' ?> assigned</span>
            </div>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="cameraTable">
                        <thead>
                            <tr>
                                <th>Camera ID</th>
                                <th>Role / Type</th>
                                <th>Exam Hall Location</th>
                                <th>Assigned Exam Session</th>
                                <th>RTSP Stream Source</th>
                                <th>Live Status</th>
                                <th style="text-align: center; width: 120px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(!empty($cameras)): ?>
                                <?php foreach($cameras as $cam): 
                                    $is_active = (strtolower($cam['operational_status'] ?? '') === 'active');
                                    $cam_type_val = strtolower(trim($cam['type'] ?? 'attendance'));
                                    $cam_sessions = array_values($cam['sessions'] ?? []);
                                    $session_search_parts = [];
                                    foreach ($cam_sessions as $cs_item) {
                                        $session_search_parts[] = trim(($cs_item['course_code'] ?? '') . ' ' . ($cs_item['course_name'] ?? ''));
                                    }
                                    $search_blob = strtolower(trim(
                                        ($cam['camera_id'] ?? '') . ' ' .
                                        $cam_type_val . ' ' .
                                        ($cam['location'] ?? '') . ' ' .
                                        implode(' ', $session_search_parts)
                                    ));
                                ?>
                                <tr class="camera-row" data-cam-id="<?= $cam['camera_id'] ?>" data-search-text="<?= htmlspecialchars($search_blob) ?>">
                                    <td class="font-medium">
                                        <span class="psm-badge psm-badge--subtle" style="font-family: monospace;">CAM-<?= htmlspecialchars($cam['camera_id']) ?></span>
                                    </td>
                                    <td>
                                        <?php if ($cam_type_val === 'temp leave'): ?>
                                            <span class="psm-badge psm-badge--warning">Temp Leave</span>
                                        <?php else: ?>
                                            <span class="psm-badge psm-badge--brand">Attendance</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-weight: 600; color: var(--psm-text);"><?= htmlspecialchars($cam['location'] ?? 'Unassigned') ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($cam_sessions)): ?>
                                            <div style="display: flex; flex-direction: column; gap: 0.45rem;">
                                                <?php foreach ($cam_sessions as $cs_item): ?>
                                                    <div>
                                                        <div style="font-weight: 600; color: var(--psm-primary);"><?= htmlspecialchars($cs_item['course_code']) ?> <?= htmlspecialchars($cs_item['course_name'] ?? '') ?></div>
                                                        <div style="font-size: 0.8rem; color: var(--psm-text-muted); display: flex; align-items: center; gap: 0.35rem; margin-top: 2px;">
                                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="13" height="13"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                                            <?= date('d M Y', strtotime($cs_item['exam_date'])) ?> &bull; <?= date('g:ia', strtotime($cs_item['start_time'])) ?>-<?= date('g:ia', strtotime($cs_item['end_time'])) ?>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="psm-u-subtle">No active session</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="rtsp-text" title="<?= htmlspecialchars($cam['rtsp']) ?>"><?= htmlspecialchars($cam['rtsp']) ?></span>
                                    </td>
                                    <td class="status-cell">
                                        <?php if($is_active): ?>
                                            <span class="psm-status psm-status--success">Active</span>
                                        <?php else: ?>
                                            <span class="psm-status psm-status--warning">Offline</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="psm-table__actions" style="text-align: center;">
                                        <div style="display: flex; justify-content: center; align-items: center; width: 100%;">
                                            <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost-success btn-preview" title="Live Preview" aria-label="Open live preview for camera <?= htmlspecialchars($cam['camera_id']) ?>" data-cam-id="<?= $cam['camera_id'] ?>" <?= !$is_active ? 'disabled style="opacity: 0.4; cursor: not-allowed;"' : '' ?>>
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7">
                                        <div class="psm-empty">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 1rem auto; opacity: 0.5;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                            <p class="psm-empty__title">No Assigned Cameras Found</p>
                                            <p class="psm-empty__text">There are currently no active camera streams linked to your assigned exam halls.</p>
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
            // Live Preview Click Handler
            document.querySelectorAll('.btn-preview').forEach(btn => {
                btn.addEventListener('click', function() {
                    if (!this.disabled) {
                        const camId = this.getAttribute('data-cam-id');
                        window.open('view-camera.php?id=' + camId, '_blank');
                    }
                });
            });

            // Search Bar Filter
            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.addEventListener('input', function() {
                    const term = this.value.trim().toLowerCase();
                    let count = 0;
                    document.querySelectorAll('.camera-row').forEach(row => {
                        const text = row.getAttribute('data-search-text') || '';
                        const match = !term || text.includes(term);
                        row.style.display = match ? '' : 'none';
                        if (match) count++;
                    });
                    const countLabel = document.getElementById('cameraCountLabel');
                    if (countLabel) {
                        countLabel.textContent = count + ' camera' + (count === 1 ? '' : 's') + ' found';
                    }
                });
            }

            // Real-time Camera Health Polling (Every 3 seconds)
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
                .catch(error => console.error('Error polling camera status:', error));
            }

            checkCameraStatuses();
            setInterval(checkCameraStatuses, 3000);
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>
