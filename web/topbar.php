<?php
    date_default_timezone_set('Asia/Kuala_Lumpur'); // Fixes the 8-hour Docker delay

    $role = isset($_SESSION['role']) ? htmlspecialchars($_SESSION['role']) : 'Guest';
    $display_title = isset($page_title) ? $page_title : "Face Recognition Attendance";
?>

<header class="topbar">
    <div class="topbar-left">
        <button class="menu-btn" onclick="toggleNav()" aria-label="Toggle navigation">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
        </button>
        <h1 class="page-title"><?= htmlspecialchars($display_title) ?></h1>
        <span class="pill role-pill">Role: <?= $role ?></span>
    </div>

    <div class="topbar-right">
        <span class="pill time-pill"><?= date('g:i:s A'); ?></span>

        <a href="notification.php" class="bell-btn" aria-label="Notifications" style="position: relative;">
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
            </svg>
            <!-- Red dot badge rendering handed completely over to JavaScript -->
        </a>
    </div>
</header>

<script>
document.addEventListener('DOMContentLoaded', function() {
    let lastNotifId = 0; 
    let isFirstLoad = true;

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
        }
    }

    function showNotificationPopup(rawMessage) {
        let displayMessage = rawMessage;
        if (displayMessage.length > 45) {
            displayMessage = displayMessage.substring(0, 45).trim() + '...';
        }

        // Solid theme-aware background applied inline as well so mobile browsers with
        // cached CSS never render a translucent notification popup.
        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        const popup = document.createElement('div');
        popup.className = 'psm-notif-popup';
        popup.style.cursor = 'pointer';
        popup.style.backgroundColor = isDark ? '#141c30' : '#ffffff';
        popup.style.color = isDark ? '#f4f6ff' : '#20243a';
        popup.style.borderColor = isDark ? 'rgba(255, 255, 255, 0.22)' : 'rgba(32, 36, 58, 0.16)';
        popup.style.borderLeftColor = isDark ? '#60a5fa' : '#2563eb';
        popup.style.boxShadow = isDark
            ? '0 14px 36px rgba(0, 0, 0, 0.55)'
            : '0 14px 32px rgba(15, 23, 42, 0.18)';
        popup.title = 'Click to open notification / report';

        // Static icon markup only — never interpolate data into innerHTML.
        const icon = document.createElement('span');
        icon.className = 'psm-notif-popup__icon';
        icon.innerHTML = `
            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
            </svg>
        `;
        // The message text comes from the notifications table, so it is set as
        // text: the previous innerHTML template executed any markup it contained.
        const messageSpan = document.createElement('span');
        messageSpan.className = 'psm-notif-popup__text';
        messageSpan.textContent = 'Notice: ' + displayMessage;
        popup.append(icon.firstElementChild, messageSpan);
        
        document.body.appendChild(popup);
        
        // Slide in
        requestAnimationFrame(() => {
            popup.style.transform = 'translateY(0) translateX(0)';
            popup.style.opacity = '1';
        });

        // --- SWIPE / CLICK LOGIC ---
        let startX = 0;
        let currentX = 0;
        let isDragging = false;
        let hasMoved = false;
        let autoDismissTimer;

        const startDrag = (e) => {
            isDragging = true;
            hasMoved = false;
            startX = e.type.includes('mouse') ? e.pageX : e.touches[0].clientX;
            popup.style.transition = 'none'; // Lock 1:1 to finger
            clearTimeout(autoDismissTimer); // Pause auto-dismiss if user is interacting
        };

        const moveDrag = (e) => {
            if (!isDragging) return;
            const x = e.type.includes('mouse') ? e.pageX : e.touches[0].clientX;
            currentX = x - startX;
            if (Math.abs(currentX) > 6) {
                hasMoved = true;
                popup.style.cursor = 'grabbing';
            }
            // Move popup and slightly fade out as it gets further away
            popup.style.transform = `translateY(0) translateX(${currentX}px)`;
            popup.style.opacity = 1 - (Math.abs(currentX) / 300);
        };

        const endDrag = () => {
            if (!isDragging) return;
            isDragging = false;
            popup.style.cursor = 'pointer';
            popup.style.transition = 'opacity 0.3s ease, transform 0.3s ease'; // Turn animations back on

            if (!hasMoved) {
                // User simply clicked/tapped the notification popup!
                const sessionMatch = rawMessage.match(/#(\d+)/);
                if ((rawMessage.toLowerCase().includes('report') || rawMessage.toLowerCase().includes('ended')) && sessionMatch) {
                    window.location.href = 'generate-report.php?session_id=' + sessionMatch[1] + '&view=1';
                } else {
                    window.location.href = 'notification.php';
                }
                return;
            }

            if (Math.abs(currentX) > 80) { // If swiped more than 80px
                const direction = currentX > 0 ? 1 : -1;
                popup.style.transform = `translateX(${direction * 300}px)`;
                popup.style.opacity = '0';
                setTimeout(() => popup.remove(), 300);
            } else { // Snap back to center if barely swiped
                popup.style.transform = 'translateY(0) translateX(0)';
                popup.style.opacity = '1';
                currentX = 0;
                startAutoDismiss(); // Resume timer
            }
        };

        // Bind Mouse Events (Desktop)
        popup.addEventListener('mousedown', startDrag);
        window.addEventListener('mousemove', moveDrag);
        window.addEventListener('mouseup', endDrag);

        // Bind Touch Events (Mobile)
        popup.addEventListener('touchstart', startDrag, {passive: false});
        window.addEventListener('touchmove', moveDrag, {passive: false});
        window.addEventListener('touchend', endDrag);

        // Standard Auto-Dismiss Timer
        const startAutoDismiss = () => {
            autoDismissTimer = setTimeout(() => {
                if (document.body.contains(popup)) {
                    popup.style.opacity = '0';
                    popup.style.transform = 'translateY(-10px)';
                    setTimeout(() => popup.remove(), 400);
                }
            }, 6000);
        };
        
        startAutoDismiss();
    }

    function fetchLiveNotifications() {
        fetch(`api/api-notifications-live.php?last_id=${lastNotifId}`)
            .then(response => response.json())
            .then(data => {
                if (data.status === 'success') {
                    // Update red dot silently
                    updateBadgeUI(data.unread_count);
                    
                    // Trigger popup for any brand new notifications
                    if (!isFirstLoad && data.new_notifications.length > 0) {
                        data.new_notifications.forEach(notif => {
                            showNotificationPopup(notif.message);
                        });
                    }
                    
                    lastNotifId = data.last_id;
                    isFirstLoad = false;
                }
            })
            .catch(err => console.error("Notification sync error:", err));
    }

    // Run immediately on page load, then check every 4 seconds while visible
    fetchLiveNotifications();
    setInterval(() => {
        if (!document.hidden) fetchLiveNotifications();
    }, 4000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) fetchLiveNotifications();
    });
});
</script>
