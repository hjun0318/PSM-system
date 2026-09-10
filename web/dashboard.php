<?php
    require_once "db.php";
    include "auth.php";

    // --- INITIAL FETCH FOR PAGE LOAD ---
    $student_count_query = "SELECT COUNT(*) as total_students FROM student";
    $total_students = mysqli_fetch_assoc(mysqli_query($conn, $student_count_query))['total_students'];

    $course_count_query = "SELECT COUNT(*) as total_courses FROM course";
    $total_courses = mysqli_fetch_assoc(mysqli_query($conn, $course_count_query))['total_courses'];

    $active_exam_query = "SELECT COUNT(*) as active_exams FROM exam_session WHERE LOWER(status) = 'active'";
    $active_exams = mysqli_fetch_assoc(mysqli_query($conn, $active_exam_query))['active_exams'];

    $tot_attn = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(ar.record_id) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'ended'"))['c'];
    $pres_attn = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(ar.record_id) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'ended' AND LOWER(ar.status) IN ('attend', 'present')"))['c'];
    $attendance_rate = ($tot_attn > 0) ? round(($pres_attn / $tot_attn) * 100) : 0;

    $live_absent = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'active' AND LOWER(ar.status) = 'absent'"))['c'];
    $live_unverified = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as c FROM attendance_record ar JOIN exam_session es ON ar.session_id = es.session_id WHERE LOWER(es.status) = 'active' AND LOWER(ar.status) IN ('low confidence', 'unverified')"))['c'];

    // --- FETCH EXAM LISTS ---
    $exam_list_query = "SELECT es.*, c.course_name, eh.location FROM exam_session es JOIN course c ON es.course_code = c.course_code JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE LOWER(es.status) IN ('off', 'upcoming') ORDER BY es.exam_date ASC, es.start_time ASC";
    $exam_list_result = mysqli_query($conn, $exam_list_query);

    $ended_exam_query = "SELECT es.*, c.course_name, eh.location FROM exam_session es JOIN course c ON es.course_code = c.course_code JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id WHERE LOWER(es.status) = 'ended' ORDER BY es.exam_date DESC, es.start_time DESC LIMIT 5";
    $ended_exam_result = mysqli_query($conn, $ended_exam_query);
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
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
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
            
            <!-- 6-Card Global Stats Row (Dynamically Updated via JS) -->
            <div class="stats-grid">
                <div class="card stat-card">
                    <h3>Total Enrolled Students</h3>
                    <p class="stat-number" id="stat-students"><?= htmlspecialchars($total_students) ?></p>
                </div>
                <div class="card stat-card">
                    <h3>Active Exam Sessions</h3>
                    <p class="stat-number" id="stat-active" style="color: #2563eb;"><?= htmlspecialchars($active_exams) ?></p>
                </div>
                <div class="card stat-card">
                    <h3>Live Absent</h3>
                    <p class="stat-number" id="stat-absent" style="color: #ef4444;"><?= htmlspecialchars($live_absent) ?></p>
                </div>
                <div class="card stat-card">
                    <h3>Live Unverified</h3>
                    <p class="stat-number" id="stat-unverified" style="color: #f59e0b;"><?= htmlspecialchars($live_unverified) ?></p>
                </div>
                <div class="card stat-card">
                    <h3>Avg Attendance Rate</h3>
                    <p class="stat-number" id="stat-rate"><?= htmlspecialchars($attendance_rate) ?>%</p>
                </div>
                <div class="card stat-card">
                    <h3>Total Available Courses</h3>
                    <p class="stat-number" id="stat-courses"><?= htmlspecialchars($total_courses) ?></p>
                </div>
            </div>

            <?php if (isset($_SESSION['role']) && (strtolower($_SESSION['role']) == 'administrator' || strtolower($_SESSION['role']) == 'admin')): ?>
            <div class="card insights-card" style="margin-bottom: 2rem; display: flex; flex-direction: column; gap: 1rem;">
                <h2 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark); margin: 0;">Administrative Actions</h2>
                <?php if (isset($_GET['notif_success'])): ?>
                    <div style="background-color: #dcfce7; color: #166534; padding: 0.75rem; border-radius: 0.5rem; border: 1px solid #bbf7d0; font-size: 0.875rem; font-weight: 600;">
                        Successfully sent reminders to <?= intval($_GET['notif_success']) ?> unregistered student(s).
                    </div>
                <?php endif; ?>
                <div style="display: flex; flex-direction: column; gap: 1rem; align-items: flex-start; justify-content: space-between; border-top: 1px solid var(--border-light); padding-top: 1rem;">
                    <div>
                        <strong style="display: block; font-size: 0.95rem; margin-bottom: 0.25rem; color: var(--text-dark);">Face Registration Reminders</strong>
                        <p style="font-size: 0.85rem; color: var(--text-muted); margin: 0;">Send the reminders to students missing from their face embeddings</p>
                    </div>
                    <a href="send-reminders.php" onclick="return confirm('Are you sure you want to blast a reminder to all unregistered students?')" style="background-color: var(--primary-blue); color: white; padding: 0.625rem 1.25rem; border-radius: 0.5rem; text-decoration: none; font-weight: 600; font-size: 0.9rem; transition: background-color 0.2s; white-space: nowrap;">
                        Send Reminders Now
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <!-- Live Active Exams Container (Injected via JS) -->
            <div id="liveActiveExamsContainer" style="display: none; flex-direction: column; gap: 1.5rem; margin-bottom: 2rem;"></div>

            <div class="dashboard-details-stack">
                <div class="card table-card full-width-card">
                    <div class="card-header">
                        <h2>Scheduled Upcoming Exam Sessions</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Date</th>
                                    <th>Time</th>
                                    <th>Location</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody id="upcomingExamsBody">
                                <?php if ($exam_list_result && mysqli_num_rows($exam_list_result) > 0): ?>
                                    <?php while($exam = mysqli_fetch_assoc($exam_list_result)): ?>
                                    <tr class="upcoming-exam-row">
                                        <td class="font-medium">
                                            <strong><?= htmlspecialchars($exam['course_code']) ?></strong><br>
                                            <span class="subtext"><?= htmlspecialchars($exam['course_name']) ?></span>
                                        </td>
                                        <td><?= date("d M Y", strtotime($exam['exam_date'])) ?></td>
                                        <td><?= date("g:i A", strtotime($exam['start_time'])) ?></td>
                                        <td><?= htmlspecialchars($exam['location']) ?></td>
                                        <td><span class="badge badge-blue">Scheduled</span></td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="5" class="text-center text-muted">No scheduled exams.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($exam_list_result && mysqli_num_rows($exam_list_result) > 5): ?>
                    <div class="pagination-controls" id="dashboardPagination" style="display: flex; justify-content: space-between; align-items: center; padding: 1rem; border-top: 1px solid var(--border-light); background-color: #fff;">
                        <button id="prevDashboardBtn" style="padding: 0.4rem 0.8rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: #fff; cursor: pointer; color: #374151; font-size: 0.85rem; font-weight: 500;">Previous</button>
                        <span id="dashboardPageIndicator" style="font-size: 0.85rem; color: #6b7280; font-weight: 500;">Page 1</span>
                        <button id="nextDashboardBtn" style="padding: 0.4rem 0.8rem; border-radius: 0.5rem; border: 1px solid #d1d5db; background: #fff; cursor: pointer; color: #374151; font-size: 0.85rem; font-weight: 500;">Next</button>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="card table-card full-width-card" style="margin-top: 2rem;">
                    <div class="card-header">
                        <h2>Completed Exams & Attendance Reports</h2>
                    </div>
                    <div class="table-responsive">
                        <table class="dashboard-table stretch-table">
                            <thead>
                                <tr>
                                    <th>Course</th>
                                    <th>Date</th>
                                    <th>Location</th>
                                    <th style="text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($ended_exam_result && mysqli_num_rows($ended_exam_result) > 0): ?>
                                    <?php while($ended = mysqli_fetch_assoc($ended_exam_result)): ?>
                                    <tr>
                                        <td class="font-medium">
                                            <strong><?= htmlspecialchars($ended['course_code']) ?></strong><br>
                                            <span class="subtext"><?= htmlspecialchars($ended['course_name']) ?></span>
                                        </td>
                                        <td><?= date("d M Y", strtotime($ended['exam_date'])) ?></td>
                                        <td><?= htmlspecialchars($ended['location']) ?></td>
                                        <td style="text-align: right;">
                                            <button type="button" class="btn-pdf" onclick="generatePDF(this, <?= $ended['session_id'] ?>)">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                                <span>Generate PDF</span>
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="4" class="text-center text-muted">No completed exams found.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </main>
    </div>

    <script>
        // PDF Generation
        // PDF Generation
        function generatePDF(buttonElement, sessionId) {
            const textSpan = buttonElement.querySelector('span');
            const originalText = textSpan.textContent;
            buttonElement.disabled = true;
            textSpan.textContent = 'Generating...';
            buttonElement.style.opacity = '0.7';

            fetch(`api-generate-report.php?session_id=${sessionId}`)
                .then(response => response.text()) // Read as raw text first to catch PHP fatal errors
                .then(text => {
                    try {
                        const data = JSON.parse(text);
                        if (data.status === 'success') {
                            window.open(data.file_url, '_blank');
                        } else {
                            alert('Failed to generate report: ' + data.message);
                        }
                    } catch (e) {
                        console.error("FATAL PHP ERROR:", text);
                        alert("The server crashed while building the PDF. Press F12 and check the Console tab for the exact error line.");
                    }
                })
                .catch(error => {
                    console.error("Network Exception:", error);
                    alert('A network connection error occurred.');
                })
                .finally(() => {
                    buttonElement.disabled = false;
                    textSpan.textContent = originalText;
                    buttonElement.style.opacity = '1';
                });
        }

        // Dashboard Live Polling Logic
        document.addEventListener('DOMContentLoaded', function() {
            const activeExamsContainer = document.getElementById('liveActiveExamsContainer');

            // 1. Poll Global Dashboard Stats
            function fetchDashboardStats() {
                fetch('api-dashboard-stats.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'success') {
                            document.getElementById('stat-students').textContent = data.data.total_students;
                            document.getElementById('stat-active').textContent = data.data.active_exams;
                            document.getElementById('stat-absent').textContent = data.data.live_absent;
                            document.getElementById('stat-unverified').textContent = data.data.live_unverified;
                            document.getElementById('stat-rate').textContent = data.data.attendance_rate + '%';
                            document.getElementById('stat-courses').textContent = data.data.total_courses;
                        }
                    })
                    .catch(error => console.error('Error fetching global stats:', error));
            }

            // 2. Poll Active Exams Detailed Feed
            function fetchActiveExams() {
                fetch('api-active-exams.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'success' && data.data.length > 0) {
                            renderActiveExams(data.data);
                        } else {
                            activeExamsContainer.style.display = 'none';
                            activeExamsContainer.innerHTML = '';
                        }
                    })
                    .catch(error => console.error('Error fetching active exams:', error));
            }

            // Render Light-Themed Detailed Exam Card
            function renderActiveExams(exams) {
                activeExamsContainer.style.display = 'flex';
                let htmlContent = '<h2 style="font-size: 1.125rem; font-weight: 700; color: #dc2626; margin: 0; display: flex; align-items: center; gap: 0.5rem;"><span style="display: inline-block; width: 10px; height: 10px; background-color: #dc2626; border-radius: 50%; animation: pulse 2s infinite;"></span> Live Exam Monitoring</h2>';

                exams.forEach(exam => {
                    const isStarting = exam.status.toLowerCase() === 'starting';
                    
                    if (isStarting) {
                        htmlContent += `
                        <div class="card" style="border-left: 4px solid #f59e0b; padding: 1.5rem;">
                            <h3 style="margin: 0 0 0.25rem 0; font-size: 1.25rem; color: var(--text-dark);">${exam.course_code} - ${exam.course_name}</h3>
                            <div style="text-align: center; background-color: #fef3c7; padding: 0.75rem 1.5rem; border-radius: 0.5rem; border: 1px solid #fde68a; margin-top: 1rem;">
                                <span style="display: block; font-size: 0.8rem; color: #92400e; text-transform: uppercase; font-weight: 600;">Camera Initializing...</span>
                                <strong style="font-size: 1rem; color: #b45309;">Please Wait</strong>
                            </div>
                        </div>`;
                        return; 
                    }

                    let studentRows = '';
                    exam.students.forEach(s => {
                        let dotColor = '#ef4444'; // Red
                        let statusText = 'Not Detected';
                        
                        if (['attend', 'present'].includes(s.status.toLowerCase())) {
                            dotColor = '#10b981'; // Green
                            statusText = 'Present';
                        } else if (s.status.toLowerCase() === 'low confidence' || s.status.toLowerCase() === 'unverified') {
                            dotColor = '#f59e0b'; // Yellow
                            statusText = 'Low Confidence';
                        }

                        studentRows += `
                            <tr style="border-bottom: 1px solid var(--border-light);">
                                <td style="padding: 0.5rem; display: flex; align-items: center; gap: 0.5rem;">
                                    <span style="display:inline-block; width:10px; height:10px; border-radius:50%; background-color:${dotColor};"></span>
                                    <span style="font-weight: 500; color: var(--text-dark);">${s.matric_id.toUpperCase()}</span>
                                </td>
                                <td style="padding: 0.5rem; color: var(--text-dark);">${s.name}</td>
                                <td style="padding: 0.5rem; color: var(--text-muted);">${statusText}</td>
                                <td style="padding: 0.5rem; color: var(--text-muted); text-align: right;">${s.time_formatted}</td>
                            </tr>
                        `;
                    });

                    // --- Render Security Alerts Row ---
                    let alertsHtml = '';
                    if (exam.security_alerts && exam.security_alerts.length > 0) {
                        let alertCards = '';
                        exam.security_alerts.forEach(alert => {
                            const imgSrc = `serve-exam-image.php?sid=${exam.session_id}&file=${alert.file}&t=${alert.time}`;
                            const badgeColor = alert.type === 'Wrong Hall' ? 'background: #f59e0b;' : 'background: #ef4444;';
                            alertCards += `
                                <div style="flex: 0 0 120px; border: 1px solid #e5e7eb; border-radius: 0.5rem; overflow: hidden; background: #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.05); position: relative;">
                                    <span style="position: absolute; top: 0; left: 0; width: 100%; ${badgeColor} color: #fff; font-size: 0.65rem; font-weight: bold; text-align: center; padding: 0.2rem 0; z-index: 10;">${alert.type}</span>
                                    <a href="view-exam-student.php?id=${exam.session_id}" target="_blank">
                                        <img src="${imgSrc}" style="width: 100%; height: 120px; object-fit: cover; margin-top: 1.2rem; cursor: pointer;">
                                    </a>
                                    <button onclick="dismissDashboardAlert('${exam.session_id}', '${alert.file}')" style="width: 100%; padding: 0.4rem; background: #f9fafb; color: #4b5563; border: none; border-top: 1px solid #e5e7eb; font-size: 0.75rem; font-weight: 600; cursor: pointer;">Dismiss</button>
                                </div>
                            `;
                        });
                        
                        alertsHtml = `
                            <div style="margin-bottom: 1.5rem; border: 1px solid #fecaca; border-radius: 0.5rem; overflow: hidden;">
                                <div style="background-color: #fef2f2; padding: 0.75rem 1rem; border-bottom: 1px solid #fecaca;">
                                    <h4 style="margin: 0; font-size: 0.95rem; font-weight: 700; color: #b91c1c; display: flex; align-items: center; gap: 0.5rem;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                        Security Alerts: Unauthorized Activity
                                    </h4>
                                </div>
                                <div style="display: flex; gap: 1rem; padding: 1rem; overflow-x: auto; background: #fff;">
                                    ${alertCards}
                                </div>
                            </div>
                        `;
                    }

                    let eventRows = '';
                    if (exam.events.length > 0) {
                        exam.events.forEach(e => {
                            eventRows += `<div style="padding: 0.5rem 0; border-bottom: 1px dashed var(--border-light); font-size: 0.85rem;">
                                <strong style="color: var(--text-muted); margin-right: 0.5rem;">${e.time_formatted}</strong> 
                                <span style="font-weight: 600; color: var(--primary-blue);">Student ${e.matric_id.toUpperCase()}</span> &mdash; <span style="color: var(--text-dark);">${e.event_desc}</span>
                            </div>`;
                        });
                    } else {
                        eventRows = '<div style="padding: 1rem; color: var(--text-muted); font-style: italic; text-align: center;">Waiting for recognition events...</div>';
                    }

                    // Render Standard Light Theme Details Card
                    htmlContent += `
                    <div class="card" style="border-left: 4px solid #dc2626; padding: 1.5rem; display: flex; flex-direction: column; gap: 1.5rem;">
                        
                        <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; border-bottom: 1px solid var(--border-light); padding-bottom: 1rem;">
                            <div>
                                <h3 style="margin: 0 0 0.25rem 0; font-size: 1.25rem; color: var(--text-dark);">${exam.course_code} - ${exam.course_name}</h3>
                                <p style="margin: 0; color: var(--text-muted); font-size: 0.9rem;">
                                    <strong>Location:</strong> ${exam.location} &nbsp;|&nbsp; 
                                    <strong>Time:</strong> ${exam.start_time_formatted} - ${exam.end_time_formatted}
                                </p>
                            </div>
                            <div style="display: flex; gap: 0.75rem; align-items: center;">
                                <a href="view-exam-student.php?id=${exam.session_id}" class="btn-status view-btn" style="background-color: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; text-decoration: none; padding: 0.5rem 1rem; border-radius: 0.5rem; font-weight: 600;">View Students</a>
                                <form action="update-session.php" method="POST" style="margin: 0;" onsubmit="return confirm('Are you sure you want to end this exam session?');">
                                    <input type="hidden" name="session_id" value="${exam.session_id}">
                                    <input type="hidden" name="action" value="end">
                                    <button type="submit" class="btn-status end-btn" style="background-color: #fef2f2; color: #dc2626; border: 1px solid #fecaca; padding: 0.5rem 1rem; border-radius: 0.5rem; cursor: pointer; font-weight: 600;">End Session</button>
                                </form>
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 1rem; text-align: center; border-bottom: 1px solid var(--border-light); padding-bottom: 1.5rem;">
                            <div style="border-right: 1px solid var(--border-light);">
                                <div style="color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-transform: uppercase;">Students</div>
                                <div style="font-size: 1.5rem; font-weight: 700; color: var(--text-dark);">${exam.stats.total}</div>
                            </div>
                            <div style="border-right: 1px solid var(--border-light);">
                                <div style="color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-transform: uppercase;">Present</div>
                                <div style="font-size: 1.5rem; font-weight: 700; color: #10b981;">${exam.stats.present}</div>
                            </div>
                            <div style="border-right: 1px solid var(--border-light);">
                                <div style="color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-transform: uppercase;">Absent</div>
                                <div style="font-size: 1.5rem; font-weight: 700; color: #ef4444;">${exam.stats.absent}</div>
                            </div>
                            <div>
                                <div style="color: var(--text-muted); font-size: 0.85rem; font-weight: 600; text-transform: uppercase;">Attention</div>
                                <div style="font-size: 1.5rem; font-weight: 700; color: #f59e0b;">${exam.stats.attention}</div>
                            </div>
                        </div>

                        ${alertsHtml}
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 2rem;">
                            <div>
                                <h4 style="font-size: 1rem; font-weight: 600; color: var(--text-dark); margin-bottom: 1rem;">Live Attendance</h4>
                                <div style="max-height: 200px; overflow-y: auto; padding-right: 0.5rem; border: 1px solid var(--border-light); border-radius: 0.5rem; background-color: var(--bg-white);">
                                    <table style="width: 100%; text-align: left; border-collapse: collapse; font-size: 0.9rem;">
                                        <tbody>${studentRows}</tbody>
                                    </table>
                                </div>
                            </div>
                            <div>
                                <h4 style="font-size: 1rem; font-weight: 600; color: var(--text-dark); margin-bottom: 1rem;">Recognition Events</h4>
                                <div style="background-color: #f8fafc; border: 1px solid var(--border-light); border-radius: 0.5rem; padding: 0.5rem;">
                                    ${eventRows}
                                </div>
                            </div>
                        </div>
                    </div>`;
                });

                activeExamsContainer.innerHTML = htmlContent;
            }

            const style = document.createElement('style');
            style.innerHTML = `@keyframes pulse { 0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); } 70% { transform: scale(1); box-shadow: 0 0 0 10px rgba(220, 38, 38, 0); } 100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); } }`;
            document.head.appendChild(style);

            window.dismissDashboardAlert = function(sessionId, filename) {
                fetch(`api-security-alerts.php?id=${sessionId}&action=delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ file: filename })
                })
                .then(res => res.text()) // Read as raw text first
                .then(text => {
                    try {
                        const data = JSON.parse(text);
                        if (data.status === 'success') {
                            fetchActiveExams();
                        } else {
                            alert("Failed: " + data.message);
                        }
                    } catch (e) {
                        console.error("PHP Error Output:", text);
                        alert("Server Error: Check browser console for details.");
                    }
                })
                .catch(err => console.error("Network Error:", err));
            };

            // Execute Polling Every 5 Seconds
            fetchDashboardStats();
            fetchActiveExams();
            setInterval(() => {
                fetchDashboardStats();
                fetchActiveExams();
            }, 5000);

            // --- Basic Pagination for Scheduled Exams ---
            const tableRows = Array.from(document.querySelectorAll('.upcoming-exam-row'));
            if(tableRows.length > 5) {
                const prevBtn = document.getElementById('prevDashboardBtn');
                const nextBtn = document.getElementById('nextDashboardBtn');
                const pageIndicator = document.getElementById('dashboardPageIndicator');
                let currentPage = 1;
                const totalPages = Math.ceil(tableRows.length / 5);

                function updateDashboardView() {
                    tableRows.forEach(row => row.style.display = 'none');
                    for (let i = (currentPage - 1) * 5; i < (currentPage * 5) && i < tableRows.length; i++) {
                        tableRows[i].style.display = '';
                    }
                    if(pageIndicator) pageIndicator.textContent = `Page ${currentPage} of ${totalPages}`;
                    if(prevBtn) { prevBtn.disabled = (currentPage === 1); prevBtn.style.opacity = (currentPage === 1) ? '0.5' : '1'; }
                    if(nextBtn) { nextBtn.disabled = (currentPage === totalPages); nextBtn.style.opacity = (currentPage === totalPages) ? '0.5' : '1'; }
                }

                if(prevBtn) prevBtn.addEventListener('click', () => { if (currentPage > 1) { currentPage--; updateDashboardView(); } });
                if(nextBtn) nextBtn.addEventListener('click', () => { if (currentPage < totalPages) { currentPage++; updateDashboardView(); } });
                updateDashboardView();
            }
        });
    </script>
</body>
</html>