<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['location'])) {
        header("Location: camera-status.php");
        exit();
    }

    $location = urldecode($_GET['location']);
    
    $query = "SELECT * FROM camera 
              JOIN exam_hall eh ON eh.exam_hall_id = camera.exam_hall_id
              WHERE location = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "s", $location);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Camera Details - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <style>
        .page-header-row { display: flex; align-items: center; gap: 1rem; margin-bottom: 1.5rem; }
        .back-btn { color: var(--text-dark); transition: color 0.2s; display: flex; align-items: center; }
        .back-btn:hover { color: var(--primary-blue); }
        .page-badge { background-color: var(--psm-surface); border: 1px solid var(--border-light); padding: 0.625rem 1.25rem; border-radius: 9999px; font-weight: 700; }
        
        .detail-grid { display: grid; grid-template-columns: 1fr; gap: 1.5rem; }
        @media (min-width: 1024px) { .detail-grid { grid-template-columns: 1fr 1fr; } }
        
        .layout-card { background-color: var(--psm-surface); border: 1px solid var(--border-light); border-radius: 1rem; padding: 2rem; display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 400px; position: relative; }
        .seat-area { background-color: var(--psm-surface-2); border-radius: 0.5rem; width: 80%; height: 60%; display: flex; align-items: center; justify-content: center; font-weight: 700; color: var(--text-dark); margin-top: auto; }
        
        .camera-table { width: 100%; border-collapse: collapse; background-color: var(--psm-surface); border-radius: 1rem; overflow: hidden; border: 1px solid var(--border-light); }
        .camera-table th, .camera-table td { padding: 1rem; text-align: left; border-bottom: 1px solid var(--border-light); border-right: 1px solid var(--border-light); }
        .camera-table th { background-color: var(--psm-surface-2); font-weight: 700; }
        .camera-table th:last-child, .camera-table td:last-child { border-right: none; }
        .camera-table tr:last-child td { border-bottom: none; }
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
            <div class="page-header-row">
                <a href="camera-status.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 2rem; height: 2rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <span class="page-badge">Location: <?= htmlspecialchars($location) ?></span>
            </div>

            <div class="detail-grid">
                <div class="layout-card">
                    <div style="position: absolute; top: 2rem; display: flex; width: 100%; justify-content: space-around; padding: 0 2rem;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 3rem; height: 3rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 3rem; height: 3rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                    </div>
                    <div class="seat-area">Seat Area</div>
                </div>

                <div style="padding: 1.5rem; background-color: var(--psm-surface); border-radius: 1rem; border: 1px solid var(--border-light);">
                    <table class="camera-table">
                        <thead>
                            <tr>
                                <th>Camera</th>
                                <th>Camera status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $cam_number = 1; while($cam = mysqli_fetch_assoc($result)): ?>
                            <tr>
                                <td><?= $cam_number++ ?></td>
                                <td><?= htmlspecialchars($cam['operational_status']) ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
    <script src="js/sidebar.js"></script>
<script src="js/psm/ui.js"></script>
</body>
</html>