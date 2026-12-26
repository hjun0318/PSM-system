<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id'])) {
        die("Camera ID missing.");
    }

    $camera_id = intval($_GET['id']);

    $query = "SELECT c.*, eh.location FROM camera c LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id WHERE c.camera_id = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $camera_id);
    mysqli_stmt_execute($stmt);
    $camera = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if (!$camera) {
        die("Camera not found.");
    }

    // Use same-origin PHP proxy so live preview works over HTTPS & Cloudflare Tunnel (no port 5102 / mixed-content issues)
    $is_hw_cam = (strtolower(trim($camera['source_type'] ?? 'rtsp')) === 'hardware') || (stripos(trim($camera['rtsp'] ?? ''), 'hardware://') === 0);
    $stream_url = $is_hw_cam
        ? ("stream-proxy.php?type=hardware&cam=" . $camera_id)
        : ("stream-proxy.php?type=preview&cam=" . $camera_id);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Live Preview: CAM-<?= $camera_id ?></title>
    <link rel="stylesheet" href="css/layout.css">
    <style>
        .preview-container {
            max-width: 800px;
            margin: 2rem auto;
            background: var(--psm-surface);
            border-radius: 0.75rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            border: 1px solid var(--psm-border);
        }
        .preview-header {
            background: var(--psm-surface-2);
            color: var(--psm-text);
            border-bottom: 1px solid var(--psm-border);
            padding: 1rem 1.5rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .stream-box {
            width: 100%;
            background: #000;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 480px;
        }
        .stream-box img {
            width: 100%;
            height: auto;
            display: block;
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body style="background-color: var(--psm-bg);">
    <div class="preview-container">
        <div class="preview-header">
            <div>
                <h2 style="margin: 0; font-size: 1.25rem; color: var(--psm-text);">Camera CAM-<?= $camera_id ?></h2>
                <span style="font-size: 0.85rem; color: var(--psm-text-subtle);"><?= htmlspecialchars($camera['location'] ?? 'Unassigned') ?></span>
            </div>
            <button onclick="window.close()" class="psm-btn psm-btn--danger psm-btn--sm">Close Tab</button>
        </div>
        <div class="stream-box">
            <img src="<?= $stream_url ?>" alt="Live Camera Stream">
        </div>
        <div style="padding: 1rem; color: var(--psm-text-muted); font-size: 0.875rem; text-align: center; border-top: 1px solid var(--psm-border);">
            Diagnostic Stream via Dedicated Preview Service (Port 5002)
        </div>
    </div>
<script src="js/psm/ui.js"></script>
</body>
</html>