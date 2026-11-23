<?php
    require_once "db.php";
    // include "auth.php";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <title>Notification Tester</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div class="main-wrapper" style="padding: 2rem; margin-top: 60px;">
        <h2>API Notification Tester</h2>
        <div class="table-card" style="padding: 2rem; max-width: 500px; margin-top: 1rem;">
            <div style="display: flex; flex-direction: column; gap: 1rem;">
                <label>Target User ID (Check your DB for your admin ID):</label>
                <input type="number" id="testUserId" value="" style="padding: 0.5rem;">
                
                <label>Notification Type:</label>
                <input type="text" id="testType" value="" style="padding: 0.5rem;">
                
                <label>Message Payload:</label>
                <textarea id="testMessage" rows="3" style="padding: 0.5rem;"></textarea>
                
                <button onclick="fireTestNotification()" style="background: var(--psm-primary); color: #fff; padding: 0.75rem; border: none; border-radius: 0.25rem; cursor: pointer; font-weight: 600;">
                    Fire Event
                </button>
            </div>
            <div id="testResult" style="margin-top: 1rem; font-weight: 600;"></div>
        </div>
    </div>

    <script>
        function fireTestNotification() {
            const resultDiv = document.getElementById('testResult');
            resultDiv.textContent = "Sending...";
            resultDiv.style.color = "#4b5563";

            fetch('api/api-trigger-notification.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    user_id: document.getElementById('testUserId').value,
                    type: document.getElementById('testType').value,
                    message: document.getElementById('testMessage').value
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    resultDiv.textContent = "✅ Success: Event triggered.";
                    resultDiv.style.color = "#16a34a";
                } else {
                    resultDiv.textContent = "❌ Error: " + data.message;
                    resultDiv.style.color = "#dc2626";
                }
            })
            .catch(err => {
                resultDiv.textContent = "❌ Network Error.";
                console.error(err);
            });
        }
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>