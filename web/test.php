<?php
    require_once "db.php";
    // include "auth.php";
    
    // Placeholder variables for the non-functional mockup
    $total_students = "--";
    $total_courses = "--";
    $active_exams = "--";
    $attendance_rate = "--";
    $live_absent = "--";
    $live_unverified = "--";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <script src="js/sidebar.js"></script>
    <style>
        /* New Layout Specific Styles */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        
        .live-ops-grid {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 1.5rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 1024px) {
            .live-ops-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Progress Bar Styles */
        .progress-wrapper {
            margin: 1rem 0;
        }
        .progress-labels {
            display: flex;
            justify-content: space-between;
            font-size: 0.85rem;
            color: var(--text-muted);
            margin-bottom: 0.5rem;
            font-weight: 600;
        }
        .progress-track {
            width: 100%;
            height: 8px;
            background-color: var(--border-light);
            border-radius: 999px;
            overflow: hidden;
        }
        .progress-fill {
            height: 100%;
            background-color: var(--primary-blue);
            border-radius: 999px;
        }

        /* Live Feed Styles */
        .feed-container {
            max-height: 400px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            padding-right: 0.5rem;
        }
        .feed-item {
            padding: 0.75rem;
            border-radius: 0.5rem;
            font-size: 0.85rem;
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            border: 1px solid transparent;
        }
        .feed-item.alert {
            background-color: var(--psm-danger-soft);
            border-color: var(--psm-danger-border);
            color: var(--psm-danger-text);
        }
        .feed-item.success {
            background-color: var(--psm-surface-2);
            border-color: var(--border-light);
            color: var(--text-dark);
        }
        .feed-time {
            font-size: 0.75rem;
            color: var(--text-muted);
            white-space: nowrap;
        }

        /* Table Stack */
        .dashboard-details-split {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
        }
        @media (max-width: 1024px) {
            .dashboard-details-split {
                grid-template-columns: 1fr;
            }
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php 
            $page_title = "Command Center";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <!-- TIER 1: The "Pulse" (Real-Time KPI Row) -->
            <div class="stats-grid">
                <div class="card stat-card">
                    <h3>Active Exams</h3>
                    <p class="stat-number" id="stat-active" style="color: var(--psm-primary);">2</p>
                </div>
                <div class="card stat-card">
                    <h3>Exams Today</h3>
                    <p class="stat-number" id="stat-today">4</p>
                </div>
                <div class="card stat-card">
                    <h3>Live Attendance Rate</h3>
                    <p class="stat-number" id="stat-rate" style="color: var(--psm-success);">87%</p>
                </div>
                <div class="card stat-card">
                    <h3>Active Security Alerts</h3>
                    <p class="stat-number" id="stat-alerts" style="color: var(--psm-danger);">1</p>
                </div>
                <div class="card stat-card">
                    <h3>Offline Cameras</h3>
                    <p class="stat-number" id="stat-cameras" style="color: var(--psm-warning);">0</p>
                </div>
                <div class="card stat-card" style="border: 1px dashed var(--psm-primary-soft); background: var(--psm-primary-soft);">
                    <h3>Pending Registrations</h3>
                    <p class="stat-number" id="stat-unregistered" style="color: var(--psm-primary-active);">12</p>
                    <a href="send-reminders.php" style="font-size: 0.75rem; color: var(--psm-primary); font-weight: 600; text-decoration: none;">Send Reminder Blast &rarr;</a>
                </div>
            </div>

            <!-- TIER 2: Live Operations Split View -->
            <div class="live-ops-grid">
                <!-- Left: Active Exam Monitor -->
                <div class="card" style="display: flex; flex-direction: column; gap: 1.5rem;">
                    <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--psm-danger); margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                        <span style="display: inline-block; width: 10px; height: 10px; background-color: var(--psm-danger); border-radius: 50%;"></span> 
                        Live Exam Monitor
                    </h2>
                    
                    <!-- Mockup of an active exam card -->
                    <div style="border: 1px solid var(--border-light); border-radius: 0.75rem; padding: 1.5rem;">
                        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1rem;">
                            <div>
                                <h3 style="margin: 0 0 0.25rem 0; font-size: 1.15rem; color: var(--text-dark);">BIT3013 - Web Development</h3>
                                <p style="margin: 0; color: var(--text-muted); font-size: 0.85rem;">Location: DSI | Time: 9:00 AM - 11:00 AM</p>
                            </div>
                            <span class="status-pill status-success">Active</span>
                        </div>
                        
                        <div class="progress-wrapper">
                            <div class="progress-labels">
                                <span>Time Remaining</span>
                                <span>45 mins</span>
                            </div>
                            <div class="progress-track">
                                <div class="progress-fill" style="width: 65%;"></div>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1rem; text-align: center; margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid var(--border-light);">
                            <div>
                                <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Present</div>
                                <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-success);">42</div>
                            </div>
                            <div>
                                <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Unverified</div>
                                <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-warning);">3</div>
                            </div>
                            <div>
                                <div style="color: var(--text-muted); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">Absent</div>
                                <div style="font-size: 1.25rem; font-weight: 700; color: var(--psm-danger);">5</div>
                            </div>
                        </div>
                        
                        <div style="margin-top: 1.5rem; text-align: right;">
                            <a href="#" class="btn-status view-btn" style="background-color: var(--psm-surface-3); color: var(--psm-text-muted); border: 1px solid var(--psm-border-strong); text-decoration: none; padding: 0.5rem 1rem; border-radius: 0.5rem; font-size: 0.85rem;">Manage Session</a>
                        </div>
                    </div>
                </div>

                <!-- Right: Global Live Feed & Alerts -->
                <div class="card" style="display: flex; flex-direction: column;">
                    <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark); margin: 0 0 1rem 0;">System Event Feed</h2>
                    
                    <div class="feed-container">
                        <!-- Mockup Alerts -->
                        <div class="feed-item alert">
                            <div style="flex-grow: 1;">
                                <strong style="display: block; margin-bottom: 0.2rem;">Unknown Face Detected</strong>
                                Location: Hall FKAAB (BIT3013)
                            </div>
                            <span class="feed-time">Just now</span>
                        </div>
                        
                        <div class="feed-item success">
                            <div style="flex-grow: 1;">
                                <strong style="display: block; margin-bottom: 0.2rem; color: var(--primary-blue);">Student Verified</strong>
                                AI240126 - LEE HONG JUN logged in Hall DSI.
                            </div>
                            <span class="feed-time">2m ago</span>
                        </div>

                        <div class="feed-item success">
                            <div style="flex-grow: 1;">
                                <strong style="display: block; margin-bottom: 0.2rem; color: var(--primary-blue);">Student Verified</strong>
                                CI230011 - AHMAD BIN ABU logged in Hall DSI.
                            </div>
                            <span class="feed-time">5m ago</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TIER 3: Scheduling & Reports (Split Tables) -->
            <div class="dashboard-details-split">
                
                <!-- Upcoming Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; m-0">Upcoming Sessions (Next 7 Days)</h2>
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
                                <!-- Mockup Row -->
                                <tr>
                                    <td class="font-medium">
                                        <strong style="color: var(--text-dark);">BWA31603</strong><br>
                                        <span style="color: var(--text-muted);">Calculus II</span>
                                    </td>
                                    <td>Oct 12<br><span style="color: var(--text-muted);">2:00 PM</span></td>
                                    <td>FPTV Hall 1</td>
                                </tr>
                                <tr>
                                    <td class="font-medium">
                                        <strong style="color: var(--text-dark);">BIT30503</strong><br>
                                        <span style="color: var(--text-muted);">Artificial Intelligence</span>
                                    </td>
                                    <td>Oct 14<br><span style="color: var(--text-muted);">9:00 AM</span></td>
                                    <td>DSI</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Completed Sessions -->
                <div class="card table-card full-width-card">
                    <div class="card-header" style="border-bottom: 1px solid var(--border-light); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <h2 style="font-size: 1.125rem; m-0">Recently Completed</h2>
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
                                <!-- Mockup Row -->
                                <tr>
                                    <td class="font-medium">
                                        <strong style="color: var(--text-dark);">BIT20203</strong><br>
                                        <span style="color: var(--text-muted);">Database Systems</span>
                                    </td>
                                    <td>
                                        <span class="status-pill status-success">98% Present</span>
                                    </td>
                                    <td style="text-align: right;">
                                        <button type="button" class="btn-icon" style="color: var(--psm-danger); background: var(--psm-danger-soft); padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer;">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1rem; height: 1rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>
<script src="js/psm/ui.js"></script>
</body>
</html>