<?php
    // 1. Fetch Notification Count for the logged-in user safely
    $user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 0;
    $role = isset($_SESSION['role']) ? htmlspecialchars($_SESSION['role']) : 'Guest';
    
    $notif_count = 0;
    if ($user_id > 0 && isset($conn)) {
        $notif_count_query = "SELECT COUNT(*) as count FROM notification WHERE user_id = ?";
        $notif_stmt = mysqli_prepare($conn, $notif_count_query);
        if ($notif_stmt) {
            mysqli_stmt_bind_param($notif_stmt, "i", $user_id);
            mysqli_stmt_execute($notif_stmt);
            $notif_result = mysqli_stmt_get_result($notif_stmt);
            $notif_count = ($notif_result) ? mysqli_fetch_assoc($notif_result)['count'] : 0;
            mysqli_stmt_close($notif_stmt);
        }
    }
    
    // 2. Fallback title if a specific page forgets to set it
    $display_title = isset($page_title) ? $page_title : "Face Recognition Attendance";
?>

<header class="topbar">
    <div class="topbar-left">
        <button class="menu-btn" onclick="openNav()">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
        </button>
        <h1 class="page-title"><?= htmlspecialchars($display_title) ?></h1>
        <span class="pill role-pill">Role: <?= $role ?></span>
    </div>
    
    <div class="topbar-right">
        <span class="pill time-pill"><?= date('g:i:s A'); ?></span>
        
        <a href="notification.php" class="bell-btn" style="position: relative; text-decoration: none; color: inherit; display: flex; align-items: center; justify-content: center;">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem;">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
            </svg>
            
            <?php if ($notif_count > 0): ?>
                <span class="notif-badge"><?= $notif_count ?></span>
            <?php endif; ?>
        </a>
    </div>
</header>

<script>
document.addEventListener('DOMContentLoaded', function() {
    let lastNotifCount = -1; // -1 indicates the first load hasn't happened yet

    function fetchNotificationCount() {
        fetch('api-notifications.php?action=get_unread_count')
            .then(response => response.json())
            .then(data => {
                if (data.status === 'success') {
                    updateBadgeUI(data.unread_count);
                    
                    // Trigger popup ONLY if we have more notifications than our last check
                    if (lastNotifCount !== -1 && data.unread_count > lastNotifCount) {
                        showNotificationPopup(`You have ${data.unread_count - lastNotifCount} new notification(s)!`);
                    }
                    
                    lastNotifCount = data.unread_count; // Update tracker
                }
            })
            .catch(error => console.error('Error fetching notifications:', error));
    }

    function updateBadgeUI(count) {
        let badge = document.querySelector('.notif-badge');
        const bellBtn = document.querySelector('.bell-btn');
        
        if (count > 0) {
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'notif-badge';
                bellBtn.appendChild(badge);
            }
            badge.textContent = count;
        } else if (badge) {
            badge.remove();
            lastNotifCount = 0; // Reset if all notifications are read
        }
    }

    function showNotificationPopup(message) {
        const popup = document.createElement('div');
        popup.style.cssText = `
            position: fixed;
            top: 20px;
            right: 20px;
            background: #ffffff;
            color: #1f2937;
            padding: 1rem 1.5rem;
            border-radius: 0.5rem;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            border-left: 4px solid #2563eb;
            z-index: 10000;
            font-weight: 600;
            font-family: 'Inter', sans-serif;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            transition: opacity 0.5s ease, transform 0.5s ease;
            transform: translateY(-10px);
            opacity: 0;
        `;
        
        popup.innerHTML = `
            <svg fill="none" stroke="#2563eb" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem;">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
            </svg>
            ${message}
        `;
        
        document.body.appendChild(popup);
        
        // Slide in animation
        requestAnimationFrame(() => {
            popup.style.transform = 'translateY(0)';
            popup.style.opacity = '1';
        });

        // Remove after 5 seconds
        setTimeout(() => {
            popup.style.opacity = '0';
            popup.style.transform = 'translateY(-10px)';
            setTimeout(() => popup.remove(), 500);
        }, 5000);
    }

    // Check immediately, then poll every 10 seconds for a livelier feel
    fetchNotificationCount();
    setInterval(fetchNotificationCount, 10000); 
});
</script>