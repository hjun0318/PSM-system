<?php
    require_once "db.php";
    include "auth.php";

    $user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0;

    $query = "SELECT * FROM notification WHERE user_id = ? ORDER BY created_at DESC";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <style>
        .notification-list { display: flex; flex-direction: column; gap: 1rem; }
        .notification-card { background-color: var(--bg-white); border: 1px solid var(--border-light); border-radius: 0.5rem; padding: 1.5rem; box-shadow: 0 1px 2px rgba(0,0,0,0.05); }
        .notif-header { display: flex; justify-content: space-between; margin-bottom: 0.5rem; }
        .notif-type { font-weight: 700; color: var(--primary-blue); text-transform: capitalize; }
        .notif-date { color: var(--text-muted); font-size: 0.875rem; }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Notification";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div class="notification-list">
                <?php if($result && mysqli_num_rows($result) > 0): ?>
                    <?php while($notif = mysqli_fetch_assoc($result)): ?>
                    <div class="notification-card">
                        <div class="notif-header">
                            <span class="notif-type"><?= htmlspecialchars($notif['type']) ?></span>
                            <span class="notif-date"><?= date('d M Y, h:i A', strtotime($notif['created_at'])) ?></span>
                        </div>
                        <p><?= htmlspecialchars($notif['message']) ?></p>
                    </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <div class="notification-card"><p>You have no new notifications.</p></div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <script src="js/sidebar.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Silently mark all notifications as read in the database
            fetch('api-notifications.php?action=mark_read')
                .then(response => response.json())
                .then(data => {
                    if (data.status === 'success') {
                        // Instantly remove the red badge from the topbar UI
                        const badge = document.querySelector('.notif-badge');
                        if (badge) badge.remove();
                    }
                });
        });
    </script>
</body>
</html>