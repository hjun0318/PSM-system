<?php
    require_once "db.php";
    include "auth.php";
    
    // --- INITIAL FETCH FOR TIER 1 KPIs & TIER 3 TABLES ---
    
    // 1. Exams Today
    $exams_today_query = "SELECT COUNT(*) as c FROM exam_session WHERE exam_date = CURDATE()";
    $exams_today = mysqli_fetch_assoc(mysqli_query($conn,$exams_today_query))['c'];

    // 2. Offline Cameras
    $offline_cams_query = "SELECT COUNT(*) as c FROM camera WHERE LOWER(operational_status) = 'offline'";
    $offline_cams = mysqli_fetch_assoc(mysqli_query($conn,$offline_cams_query))['c'];

    // 3. Pending Face Registrations
    $pending_reg_query = "SELECT COUNT(*) as c FROM student WHERE has_face = 0";
    $pending_reg = mysqli_fetch_assoc(mysqli_query($conn,$pending_reg_query))['c'];

    // 4. Upcoming Sessions (Next 7 Days)
    $upcoming_query = "
        SELECT es.*, c.course_name, eh.location 
        FROM exam_session es 
        JOIN course c ON es.course_code = c.course_code 
        JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id 
        WHERE es.exam_date >= CURDATE() AND LOWER(es.status) IN ('off', 'scheduled', 'upcoming') 
        ORDER BY es.exam_date ASC, es.start_time ASC LIMIT 5
    ";
    $upcoming_result = mysqli_query($conn,$upcoming_query);

    // 5. Recently Completed Sessions
    $completed_query = "
        SELECT es.*, c.course_name, eh.location,
            (SELECT COUNT(*) FROM attendance_record WHERE session_id = es.session_id) as total_students,
            (SELECT COUNT(*) FROM attendance_record WHERE session_id = es.session_id AND LOWER(status) IN ('attend', 'present')) as present_students
        FROM exam_session es 
        JOIN course c ON es.course_code = c.course_code 
        JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        WHERE LOWER(es.status) = 'ended' 
        ORDER BY es.exam_date DESC, es.start_time DESC LIMIT 5
    ";
    $completed_result = mysqli_query($conn,$completed_query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <script src="js/sidebar.js"></script>
    <style>
        /* TIER 1: KPI Row */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        /* TIER 2: Split View */
        .live-ops-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        @media (max-width: 1024px) { .live-ops-grid { grid-template-columns: 1fr; } }

        /* Progress Bar */
        .progress-wrapper { margin: 1.5rem 0; }
        .progress-labels { display: flex; justify-content: space-between; font-size: 0.85rem; color: var(--text-muted); margin-bottom: 0.5rem; font-weight: 600; }
        .progress-track { width: 100%; height: 8px; background-color: var(--border-light); border-radius: 999px; overflow: hidden; }
        .progress-fill { height: 100%; background-color: var(--primary-blue); border-radius: 999px; transition: width 1s ease-in-out; }

        /* Live Feed */
        .feed-container { max-height: 450px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.75rem; padding-right: 0.5rem; }
        .feed-item { padding: 0.75rem; border-radius: 0.5rem; font-size: 0.85rem; display: flex; align-items: flex-start; gap: 0.75rem; border: 1px solid transparent; }
        .feed-item.alert { background-color: #fef2f2; border-color: #fecaca; color: #991b1b; }
        .feed-item.success { background-color: #f8fafc; border-color: var(--border-light); color: var(--text-dark); }
        .feed-time { font-size: 0.75rem; color: var(--text-muted); white-space: nowrap; margin-top: 0.2rem; }

        /* TIER 3: Table Stack */
        .dashboard-details-split { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; }
        @media (max-width: 1024px) { .dashboard-details-split { grid-template-columns: 1fr; } }
        
        /* Animations */
        @keyframes pulse-red { 0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); } 70% { transform: scale(1); box-shadow: 0 0 0 10px rgba(220, 38, 38, 0); } 100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); } }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php 
            $page_title = "Dashboard & Reporting";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <?php if (isset($_GET['notif_success'])): ?>
                <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; border: 1px solid #bbf7d0; font-weight: 600; margin-bottom: 1.5rem;">
                    Successfully sent reminders to <?= intval($_GET['notif_success']) ?> unregistered student(s).
                </div>
            <?php endif; ?>

            <!-- TIER 1: Real-Time KPI Row -->
            <div class="stats-grid">
                <div class="card stat-card">
                    <h3>Active Exams</h3>
                    <p class="stat-number" id="stat-active" style="color: #2563eb;">0</p>
                </div>
                <div class="card stat-card">
                    <h3>Exams Today</h3>
                    <p class="stat-number"><?= htmlspecialchars($exams_today) ?></p>
                </div>
                <div class="card stat-card">
                    <h3>Live Attendance Rate</h3>
                    <p class="stat-number" id="stat-rate" style="color: #10b981;">0%</p>
                </div>
                <div class="card stat-card">
                    <h3>Active Security Alerts</h3>
                    <p class="stat-number" id="stat-alerts" style="color: #ef4444;">0</p>
                </div>
                <div class="card stat-card">
                    <h3>Offline Cameras</h3>
                    <p class="stat-number" style="color: <?= $offline_cams > 0 ? '#f59e0b' : 'inherit' ?>;"><?= htmlspecialchars($offline_cams) ?></p>
                </div>
                
                <?php if (isset($_SESSION['role']) && (strtolower($_SESSION['role']) == 'administrator' || strtolower($_SESSION['role']) == 'admin')): ?>
                <div class="card stat-card" style="border: 1px dashed #bfdbfe; background: #eff6ff; display: flex; flex-direction: column; justify-content: center;">
                    <h3>Pending Registrations</h3>
                    <p class="stat-number" style="color: #1e3a8a; margin-bottom: 0.25rem;"><?= htmlspecialchars($pending_reg) ?></p>
                    <?php if ($pending_reg > 0): ?>
                        <a href="send-reminders.php" onclick="return confirm('Blast a reminder to all unregistered students?')" style="font-size: 0.75rem; color: #2563eb; font-weight: 600; text-decoration: none;">Send Reminder Blast &rarr;</a>
                    <?php else: ?>
                        <span style="font-size: 0.75rem; color: #6b7280;">All students registered</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- TIER 2: Live Operations Split View -->
            <div class="live-ops-grid">
                
                <!-- Left: Active Exam Monitor -->
                <div class="card" style="display: flex; flex-direction: column; gap: 1.5rem;">
                    <h2 style="font-size: 1.125rem; font-weight: 700; color: #dc2626; margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                        <span style="display: inline-block; width: 10px; height: 10px; background-color: #dc2626; border-radius: 50%; animation: pulse-red 2s infinite;"></span> 
                        Live Exam Monitor
                    </h2>
                    
                    <div id="active-exam-container" style="display: flex; flex-direction: column; gap: 1rem;">
                        <div style="padding: 2rem; text-align: center; color: var(--text-muted); border: 1px dashed var(--border-light); border-radius: 0.75rem;">
                            Polling system for active sessions...
                        </div>
                    </div>
                </div>

                <!-- Right: Global Live Feed & Alerts -->
                <div class="card" style="display: flex; flex-direction: column;">
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark); margin: 0;">System Event Feed</h2>
                    </div>
                    
                    <div class="feed-container" id="global-feed-container">
                        <div style="color: var(--text-muted); font-size: 0.85rem; padding: 1rem; text-align: center;">Waiting for incoming data...</div>
                    </div>
                </div>
            </div>

            <!-- TIER 3: Scheduling & Reports -->
            <div class="dashboard-details-split">
                
                <!-- Upcoming Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; margin: 0;">Upcoming Sessions (Next 7 Days)</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Date & Time</th>
                                    <th>Location</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($upcoming_result && mysqli_num_rows($upcoming_result) > 0): ?>
                                    <?php while($exam = mysqli_fetch_assoc($upcoming_result)): ?>
                                    <tr>
                                        <td class="font-medium">
                                            <strong style="color: var(--text-dark);"><?= htmlspecialchars($exam['course_code']) ?></strong><br>
                                            <span style="color: var(--text-muted);"><?= htmlspecialchars($exam['course_name']) ?></span>
                                        </td>
                                        <td><?= date("d M Y", strtotime($exam['exam_date'])) ?><br><span style="color: var(--text-muted);"><?= date("g:i A", strtotime($exam['start_time'])) ?></span></td>
                                        <td><?= htmlspecialchars($exam['location']) ?></td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" class="text-center text-muted">No upcoming exams scheduled.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Completed Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; margin: 0;">Recently Completed</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table" style="font-size: 0.85rem;">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Attendance</th>
                                    <th style="text-align: right;">Report</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($completed_result && mysqli_num_rows($completed_result) > 0): ?>
                                    <?php while($ended = mysqli_fetch_assoc($completed_result)): 
                                        $rate = ($ended['total_students'] > 0) ? round(($ended['present_students'] /$ended['total_students']) * 100) : 0;
                                    ?>
                                    <tr>
                                        <td class="font-medium">
                                            <strong style="color: var(--text-dark);"><?= htmlspecialchars($ended['course_code']) ?></strong><br>
                                            <span style="color: var(--text-muted);"><?= htmlspecialchars($ended['course_name']) ?></span>
                                        </td>
                                        <td>
                                            <span class="status-pill <?= $rate >= 80 ? 'status-success' : 'status-warning' ?>"><?= $rate ?>% Present</span>
                                        </td>
                                        <td style="text-align: right;">
                                            <button type="button" class="btn-icon" onclick="generatePDF(this, <?= $ended['session_id'] ?>)" style="color: #2563eb; background: #eff6ff; padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer;" title="Download PDF">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1rem; height: 1rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" class="text-center text-muted">No completed exams found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <script>
        // PDF Generation Trigger
        function generatePDF(buttonElement, sessionId) {
            buttonElement.disabled = true;
            buttonElement.style.opacity = '0.5';
            fetch(`api-generate-report.php?session_id=${sessionId}`)
                .then(response => response.json())
                .then(data => {
                    if (data.status === 'success') {
                        window.open(data.file_url, '_blank');
                    } else {
                        alert('Failed to generate report: ' + data.message);
                    }
                })
                .catch(error => { alert('A network error occurred.'); })
                .finally(() => {
                    buttonElement.disabled = false;
                    buttonElement.style.opacity = '1';
                });
        }

        // Dashboard Live Polling Logic
        document.addEventListener('DOMContentLoaded', function() {
            const activeExamContainer = document.getElementById('active-exam-container');
            const globalFeedContainer = document.getElementById('global-feed-container');

            function fetchLiveOperations() {
                fetch('api-active-exams.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'success') {
                            renderActiveExamsAndFeed(data.data);
                        }
                    })
                    .catch(error => console.error('Error fetching live operations:', error));
            }

            function renderActiveExamsAndFeed(exams) {
                let monitorHtml = '';
                let feedItems = [];
                let totalAlerts = 0;
                let totalLiveStudents = 0;
                let totalLivePresent = 0;

                if (exams.length === 0) {
                    monitorHtml = '<div style="padding: 2rem; text-align: center; color: var(--text-muted); border: 1px dashed var(--border-light); border-radius: 0.75rem;">No exams are currently active.</div>';
                }

                exams.forEach(exam => {
                    const isStarting = exam.status.toLowerCase() === 'starting';
                    
                    // Aggregate Global KPIs
                    totalLiveStudents += exam.stats.total;
                    totalLivePresent += exam.stats.present;
                    
                    // 1. Progress Bar Logic
                    let progressHtml = '';
                    if (isStarting) {
                        progressHtml = `<div style="color: #b45309; font-weight: 600; font-size: 0.85rem; padding: 0.5rem; background: #fef3c7; border-radius: 0.5rem; text-align: center; margin: 1.5rem 0;">Camera Initializing...</div>`;
                    } else {
                        const now = new Date();
                        
                        // Parse DB time strings into proper JS Dates for today
                        const [startH, startM, startS] = exam.start_time.split(':');
                        const [endH, endM, endS] = exam.end_time.split(':');
                        
                        let startTime = new Date();
                        startTime.setHours(startH, startM, startS, 0);
                        
                        let endTime = new Date();
                        endTime.setHours(endH, endM, endS, 0);

                        let totalDur = endTime - startTime;
                        let elapsed = now - startTime;
                        let pct = Math.min(Math.max((elapsed / totalDur) * 100, 0), 100);
                        let minsLeft = Math.max(Math.round((endTime - now) / 60000), 0);
                        
                        progressHtml = `
                            <div class="progress-wrapper">
                                <div class="progress-labels">
                                    <span>Time Remaining</span>
                                    <span>${minsLeft > 0 ? minsLeft + ' mins' : 'Ending Soon'}</span>
                                </div>
                                <div class="progress-track">
                                    <div class="progress-fill" style="width: ${pct}%; background-color: ${pct > 90 ? '#ef4444' : 'var(--primary-blue)'};"></div>
                                </div>
                            </div>
                        `;
                    }

                    // Build Active Exam Card
                    monitorHtml += `
                        <div style="border: 1px solid var(--border-light); border-radius: 0.75rem; padding: 1.5rem;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 0.5rem;">
                                <div>
                                    <h3 style="margin: 0 0 0.25rem 0; font-size: 1.15rem; color: var(--text-dark);">${exam.course_code} - ${exam.course_name}</h3>
                                    <p style="margin: 0; color: var(--text-muted); font-size: 0.85rem;">Location: ${exam.location} | Time: ${exam.start_time_formatted} - ${exam.end_time_formatted}</p>
                                </div>
                                <span class="status-pill ${isStarting ? 'status-warning' : 'status-success'}">${isStarting ? 'Starting' : 'Active'}</span>
                            </div>
                            
                            ${progressHtml}

                            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem; text-align: center; margin-top: 1rem; padding-top: 1.25rem; border-top: 1px solid var(--border-light);">
                                <div>
                                    <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Present</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: #10b981;">${exam.stats.present}</div>
                                </div>
                                <div>
                                    <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Unverified</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: #f59e0b;">${exam.stats.attention}</div>
                                </div>
                                <div>
                                    <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Absent</div>
                                    <div style="font-size: 1.25rem; font-weight: 700; color: #ef4444;">${exam.stats.absent}</div>
                                </div>
                            </div>
                            
                            <div style="margin-top: 1rem; text-align: right;">
                                <a href="view-exam-session.php?id=${exam.session_id}" class="btn-status view-btn" style="background-color: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; text-decoration: none; padding: 0.5rem 1rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 600;">Manage Session &rarr;</a>
                            </div>
                        </div>
                    `;

                    // 2. Collect Alerts
                    if (exam.security_alerts && exam.security_alerts.length > 0) {
                        totalAlerts += exam.security_alerts.length;
                        exam.security_alerts.forEach(alert => {
                            feedItems.push({
                                type: 'alert',
                                isAlert: true,
                                html: `
                                    <div class="feed-item alert">
                                        <div style="flex-grow: 1;">
                                            <strong style="display: block; margin-bottom: 0.2rem;">${alert.type}</strong>
                                            Location: ${exam.location} (${exam.course_code})
                                        </div>
                                        <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 0.4rem;">
                                            <span class="feed-time">Needs Review</span>
                                            <button onclick="dismissDashboardAlert('${exam.session_id}', '${alert.file}')" style="background: transparent; border: none; color: #991b1b; font-size: 0.75rem; font-weight: 600; cursor: pointer; text-decoration: underline;">Dismiss</button>
                                        </div>
                                    </div>
                                `
                            });
                        });
                    }

                    // 3. Collect Events
                    if (exam.events && exam.events.length > 0) {
                        exam.events.forEach(ev => {
                            feedItems.push({
                                type: 'event',
                                isAlert: false,
                                html: `
                                    <div class="feed-item success">
                                        <div style="flex-grow: 1;">
                                            <strong style="display: block; margin-bottom: 0.2rem; color: var(--primary-blue);">Recognition Event</strong>
                                            Student ${ev.matric_id.toUpperCase()} - ${ev.event_desc} in ${exam.location}
                                        </div>
                                        <span class="feed-time">${ev.time_formatted}</span>
                                    </div>
                                `
                            });
                        });
                    }
                });

                // Update DOM elements
                activeExamContainer.innerHTML = monitorHtml;
                
                // Update KPI Row Dynamic Stats
                document.getElementById('stat-active').innerText = exams.length;
                document.getElementById('stat-alerts').innerText = totalAlerts;
                
                let liveRate = totalLiveStudents > 0 ? Math.round((totalLivePresent / totalLiveStudents) * 100) : 0;
                document.getElementById('stat-rate').innerText = liveRate + '%';

                // Render Global Feed (Alerts at the top, followed by general events)
                let feedHtml = '';
                if (feedItems.length === 0) {
                    feedHtml = '<div style="color: var(--text-muted); font-size: 0.85rem; padding: 1rem; text-align: center; border: 1px dashed var(--border-light); border-radius: 0.5rem;">No recent events or alerts.</div>';
                } else {
                    feedItems.sort((a, b) => (a.isAlert === b.isAlert) ? 0 : a.isAlert ? -1 : 1);
                    feedItems.forEach(item => feedHtml += item.html);
                }
                globalFeedContainer.innerHTML = feedHtml;
            }

            // Expose dismissal function globally
            window.dismissDashboardAlert = function(sessionId, filename) {
                fetch(`api-security-alerts.php?id=${sessionId}&action=delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ file: filename })
                })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') {
                        fetchLiveOperations(); // Force instant refresh of feed
                    }
                })
                .catch(err => console.error("Dismissal Error:", err));
            };

            // Start Polling
            fetchLiveOperations();
            setInterval(fetchLiveOperations, 5000);
        });
    </script>
</body>
</html>