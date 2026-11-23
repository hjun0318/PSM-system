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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
<link rel="stylesheet" href="css/psm/psm.css">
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
            <?php if($result && mysqli_num_rows($result) > 0): ?>
                <div class="psm-u-stack">
                    <?php while($notif = mysqli_fetch_assoc($result)): 
                        $msg = $notif['message'];
                        $sid = null;
                        if (preg_match('/#(\d+)/', $msg, $m)) {
                            $sid = intval($m[1]);
                        } elseif (preg_match('/for\s+([A-Za-z0-9_-]+)\s+has\s+ENDED/i', $msg, $m)) {
                            $c_code = mysqli_real_escape_string($conn, $m[1]);
                            $sq = mysqli_query($conn, "SELECT session_id FROM exam_session WHERE course_code = '$c_code' ORDER BY session_id DESC LIMIT 1");
                            if ($srow = mysqli_fetch_assoc($sq)) {
                                $sid = intval($srow['session_id']);
                            }
                        }
                        $is_report_notif = (stripos($msg, 'report') !== false || stripos($notif['type'], 'report') !== false || stripos($notif['type'], 'Session Ended') !== false);
                    ?>
                    <article class="psm-panel">
                        <div class="psm-panel__header">
                            <span class="psm-badge psm-badge--brand"><?= htmlspecialchars($notif['type']) ?></span>
                            <span class="psm-u-subtle psm-u-nums"><?= date('d M Y, h:i A', strtotime($notif['created_at'])) ?></span>
                        </div>
                        <div class="psm-panel__body">
                            <p class="psm-u-muted" style="margin-bottom: <?= ($sid || $is_report_notif) ? '0.75rem' : '0' ?>;"><?= htmlspecialchars($notif['message']) ?></p>
                            <?php if ($sid): ?>
                                <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                                    <?php if ($is_report_notif): ?>
                                        <a href="generate-report.php?session_id=<?= $sid ?>&view=1" target="_blank" class="psm-btn psm-btn--primary psm-btn--sm" style="display: inline-flex; align-items: center; gap: 0.35rem; text-decoration: none;">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                            View Attendance Report
                                        </a>
                                    <?php endif; ?>
                                    <a href="view-exam-session.php?id=<?= $sid ?>" class="psm-btn psm-btn--secondary psm-btn--sm" style="display: inline-flex; align-items: center; gap: 0.35rem; text-decoration: none;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                        View Exam Session
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </article>
                    <?php endwhile; ?>
                </div>
            <?php else: ?>
                <div class="psm-panel">
                    <div class="psm-panel__body">
                        <div class="psm-empty">
                            <div class="psm-empty__icon">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2a2 2 0 01-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>
                            </div>
                            <p class="psm-empty__title">You have no new notifications.</p>
                            <p class="psm-empty__text">Alerts and system messages will appear here.</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
    <script src="js/sidebar.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Point to our new unified live API
            fetch('api/api-notifications-live.php?action=mark_read')
                .then(response => response.json())
                .then(data => {
                    if (data.status === 'success') {
                        const badge = document.querySelector('.notif-badge');
                        if (badge) badge.remove();
                    }
                })
                .catch(err => console.error("Error marking read:", err));
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>
