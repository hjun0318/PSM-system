document.addEventListener("DOMContentLoaded", function() {
    const sidenav = document.getElementById('mySidenav');
    const backdrops = document.querySelectorAll('#sidebarBackdrop');

    function isDesktop() {
        return window.innerWidth >= 1024;
    }

    function setBackdrop(show) {
        backdrops.forEach(function(el) {
            el.classList.toggle('show', show);
        });
    }

    // Initialize desktop collapsed state from localStorage
    try {
        if (isDesktop() && localStorage.getItem('psm-sidebar-collapsed') === 'true') {
            document.documentElement.classList.add('psm-sidebar-collapsed');
        }
    } catch (e) {}

    // Make the functions globally available
    window.openNav = function() {
        if (isDesktop()) {
            document.documentElement.classList.remove('psm-sidebar-collapsed');
            try { localStorage.setItem('psm-sidebar-collapsed', 'false'); } catch (e) {}
        } else if (sidenav) {
            sidenav.classList.add('open');
            setBackdrop(true);
        }
    };

    window.closeNav = function() {
        if (isDesktop()) {
            document.documentElement.classList.add('psm-sidebar-collapsed');
            try { localStorage.setItem('psm-sidebar-collapsed', 'true'); } catch (e) {}
        } else if (sidenav) {
            sidenav.classList.remove('open');
            setBackdrop(false);
        }
    };

    window.toggleNav = function() {
        if (isDesktop()) {
            const isCollapsed = document.documentElement.classList.toggle('psm-sidebar-collapsed');
            try { localStorage.setItem('psm-sidebar-collapsed', isCollapsed ? 'true' : 'false'); } catch (e) {}
        } else if (sidenav) {
            if (sidenav.classList.contains('open')) {
                window.closeNav();
            } else {
                window.openNav();
            }
        }
    };

    // Escape closes the drawer on narrow viewports
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            if (!isDesktop() && sidenav && sidenav.classList.contains('open')) {
                window.closeNav();
            }
        }
    });
});

document.addEventListener('DOMContentLoaded', function() {
    // Find the time pill on the page
    const timePill = document.querySelector('.time-pill');
    
    if (timePill) {
        // Update the time every 1 second
        setInterval(() => {
            const now = new Date();
            
            // Format the time to match your PHP format (e.g., "5:15:50 PM")
            const timeString = now.toLocaleTimeString('en-US', {
                hour: 'numeric',
                minute: '2-digit',
                second: '2-digit',
                hour12: true
            });
            
            timePill.textContent = timeString;
        }, 1000); // 1000ms = 1 second
    }
});