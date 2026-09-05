document.addEventListener("DOMContentLoaded", function() {
    const sidenav = document.getElementById('mySidenav');
    const backdrop = document.getElementById('sidebarBackdrop');

    // Make the functions globally available
    window.openNav = function() {
        if(sidenav && backdrop) {
            sidenav.classList.add('open');
            backdrop.classList.add('show');
        }
    };

    window.closeNav = function() {
        if(sidenav && backdrop) {
            sidenav.classList.remove('open');
            backdrop.classList.remove('show');
        }
    };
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