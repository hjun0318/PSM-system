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

    // Get the exact domain/IP the user is browsing from to ensure cross-network compatibility
    $server_host = $_SERVER['SERVER_NAME'];
    $stream_url = "http://" . $server_host . ":5002/preview/" . $camera_id;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Live Preview: CAM-<?= $camera_id ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <style>
        .preview-container {
            max-width: 800px;
            margin: 2rem auto;
            background: #fff;
            border-radius: 0.75rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            border: 1px solid #e5e7eb;
        }
        .preview-header {
            background: #1f2937;
            color: #fff;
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
</head>
<body style="background-color: #f3f4f6;">
    <div class="preview-container">
        <div class="preview-header">
            <div>
                <h2 style="margin: 0; font-size: 1.25rem;">Camera CAM-<?= $camera_id ?></h2>
                <span style="font-size: 0.85rem; color: #9ca3af;"><?= htmlspecialchars($camera['location'] ?? 'Unassigned') ?></span>
            </div>
            <button onclick="window.close()" style="background: #ef4444; color: #fff; border: none; padding: 0.5rem 1rem; border-radius: 0.375rem; cursor: pointer; font-weight: 600;">Close Tab</button>
        </div>
        <div class="stream-box">
            <img src="<?= $stream_url ?>" alt="Live Camera Stream">
        </div>
        <div style="padding: 1rem; color: #4b5563; font-size: 0.875rem; text-align: center; border-top: 1px solid #e5e7eb;">
            Diagnostic Stream via Dedicated Preview Service (Port 5002)
        </div>
    </div>
</body>
</html>