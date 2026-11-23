<?php
    require_once "db.php";
    include "auth.php";

    // Group cameras by location to get the count
    $query = "SELECT eh.location, COUNT(camera_id) as camera_count 
              FROM camera
              JOIN exam_hall eh ON eh.exam_hall_id = camera.exam_hall_id 
              GROUP BY location 
              ORDER BY location ASC";
    $result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Camera Status - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <style>
        .camera-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1.5rem;
            margin-top: 1.5rem;
        }
        @media (min-width: 640px) { .camera-grid { grid-template-columns: repeat(2, 1fr); } }
        
        .camera-card {
            background-color: var(--psm-surface);
            border: 1px solid var(--border-light);
            border-radius: 1rem;
            padding: 1.5rem;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
            text-decoration: none;
            color: inherit;
            display: flex;
            flex-direction: column;
            align-items: center;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .camera-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.05);
            border-color: var(--primary-blue);
        }
        .camera-card-header {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-weight: 700;
            font-size: 1.125rem;
            margin-bottom: 1.5rem;
        }
        .camera-count {
            font-size: 2rem;
            font-weight: 700;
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
            <span class="page-badge" style="background-color: var(--psm-surface); border: 1px solid var(--border-light); padding: 0.625rem 1.25rem; border-radius: 9999px; font-weight: 700; display: inline-block;">
                Exam Hall Selection
            </span>

            <div class="camera-grid">
                <?php if($result && mysqli_num_rows($result) > 0): ?>
                    <?php while($row = mysqli_fetch_assoc($result)): ?>
                        <a href="camera-detail.php?location=<?= urlencode($row['location']) ?>" class="camera-card">
                            <div class="camera-card-header">
                                <svg fill="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
                                <?= htmlspecialchars($row['location']) ?>
                            </div>
                            <div class="camera-count">
                                <?= htmlspecialchars($row['camera_count']) ?> camera<?= $row['camera_count'] > 1 ? 's' : '' ?>
                            </div>
                        </a>
                    <?php endwhile; ?>
                <?php else: ?>
                    <p>No cameras registered in the system.</p>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <script src="js/sidebar.js"></script>
<script src="js/psm/ui.js"></script>
</body>
</html>