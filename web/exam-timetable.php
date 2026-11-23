<?php
    require_once "db.php";
    include "auth.php";

    // Legacy page retired: Redirect to the modern Exam Session Management module
    header("Location: exam-session-management.php");
    exit();
    $query = "SELECT es.*, c.course_name, eh.location
               FROM exam_session es
               JOIN course c ON es.course_code = c.course_code
               LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
               ORDER BY es.exam_date ASC, es.start_time ASC";
         
    $result = mysqli_query($conn, $query);
    
    // Split the results into two arrays for better organization
    $active_upcoming_exams = [];
    $ended_exams = [];
    
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            if (strtolower($row['status']) === 'ended') {
                $ended_exams[] = $row;
            } else {
                $active_upcoming_exams[] = $row;
            }
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Timetable - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/invigilator-timetable.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Timetable";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div id="liveActiveExamsContainer" style="display: none; flex-direction: column; gap: 1rem; margin-bottom: 2rem;"></div>

            <!-- SECTION 1: Active & Scheduled Exams -->
            <div style="margin-bottom: 3rem;">
                <h2 style="font-size: 1.25rem; font-weight: 700; color: var(--text-dark); margin-bottom: 1rem; border-bottom: 2px solid var(--border-light); padding-bottom: 0.5rem;">Live & Upcoming Sessions</h2>
                
                <?php if (count($active_upcoming_exams) > 0): ?>
                    <div class="exam-cards-grid">
                    <?php foreach($active_upcoming_exams as $exam): ?>
                        <?php 
                            // Calculate time differences for validation
                            date_default_timezone_set('Asia/Kuala_Lumpur');
                            $current_time = time();
                            $exam_start = strtotime($exam['exam_date'] . ' ' . $exam['start_time']);
                            $exam_end = strtotime($exam['exam_date'] . ' ' . $exam['end_time']);
                            $minutes_to_start = ($exam_start - $current_time) / 60;
                        ?>
                        <div class="exam-card">
                            <div class="exam-card-header">
                                <h2><?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?></h2>
                            </div>
                            
                            <div class="exam-card-body">
                                <p><strong>Date:</strong> <?= htmlspecialchars($exam['exam_date']) ?></p>
                                <p><strong>Official Time:</strong> <?= date("g:i A", strtotime($exam['start_time'])) ?> - <?= date("g:i A", strtotime($exam['end_time'])) ?></p>
                                <?php if (!empty($exam['auto_start_time']) || !empty($exam['auto_end_time'])): ?>
                                    <p><strong>Auto Schedule:</strong> 
                                        <span style="color: var(--primary-blue); font-weight: 500;">
                                            <?= !empty($exam['auto_start_time']) ? date("g:i A", strtotime($exam['auto_start_time'])) : date("g:i A", strtotime($exam['start_time'])) ?> - 
                                            <?= !empty($exam['auto_end_time']) ? date("g:i A", strtotime($exam['auto_end_time'])) : date("g:i A", strtotime($exam['end_time'])) ?>
                                        </span>
                                    </p>
                                <?php endif; ?>
                                <p><strong>Location:</strong> <?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?></p>
                                
                                <div class="exam-card-action" style="display: flex; gap: 0.5rem; justify-content: flex-end; align-items: center; width: 100%; flex-wrap: wrap;">
                                    
                                    <!-- View Students Button -->
                                    <a href="view-exam-student.php?id=<?= $exam['session_id'] ?>" class="btn-status view-btn" style="background-color: var(--psm-surface-3); color: var(--psm-text-muted); border: 1px solid var(--psm-border-strong); text-decoration: none;">
                                        View Students
                                    </a>

                                    <!-- Admin Only Edit Button -->
                                    <?php if (in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator'])): ?>
                                        <a href="edit-exam.php?id=<?= $exam['session_id'] ?>&return_page=exam-timetable.php" class="btn-status edit-btn" style="background-color: var(--psm-primary-soft); color: var(--psm-primary); border: 1px solid var(--psm-primary-soft); text-decoration: none;">
                                            Edit
                                        </a>
                                    <?php endif; ?>

                                    <!-- Time-Validated Start Button -->
                                    <?php if(in_array(strtolower($exam['status']), ['off', 'error'])): ?>
                                        
                                        <!-- Auto-Start Toggle -->
                                        <div style="display: flex; align-items: center; gap: 0.5rem; margin-right: 1rem; padding: 0.4rem 0.8rem; background: var(--psm-surface-3); border-radius: 0.5rem; border: 1px solid var(--psm-border);">
                                            <input type="checkbox" class="autostart-toggle" data-session-id="<?= $exam['session_id'] ?>" id="auto_<?= $exam['session_id'] ?>" <?= isset($exam['is_auto_start']) && $exam['is_auto_start'] ? 'checked' : '' ?> style="cursor: pointer;">
                                            <label for="auto_<?= $exam['session_id'] ?>" style="font-size: 0.85rem; font-weight: 600; color: var(--psm-text-muted); cursor: pointer; margin: 0;">Auto-Start</label>
                                        </div>

                                        <?php if(strtolower($exam['status']) === 'error'): ?>
                                            <span style="color: var(--psm-danger); font-size: 0.8rem; font-weight: bold; margin-right: 10px;">⚠️ Start Failed</span>
                                        <?php endif; ?>
                                        
                                        <?php if ($current_time > $exam_end): ?>
                                            <button class="btn-status" disabled style="background-color: var(--psm-border); color: var(--psm-text-subtle); border: none;">Date Passed</button>
                                        <?php elseif ($minutes_to_start > 30): ?>
                                            <?php $seconds_until_unlock = ($exam_start - (30 * 60)) - $current_time; ?>
                                            <button class="btn-status too-early-btn" data-seconds-left="<?= $seconds_until_unlock ?>" disabled style="background-color: var(--psm-border); color: var(--psm-text-subtle); border: none;" title="Unlocks 30 mins before the exam">Too Early</button>
                                        <?php else: ?>
                                            <form action="update-session.php" method="POST" style="margin: 0;">
                                                <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                                <input type="hidden" name="action" value="start">
                                                <button type="submit" class="btn-status start"><?= strtolower($exam['status']) === 'error' ? 'Retry Start' : 'Start Session' ?></button>
                                            </form>
                                        <?php endif; ?>

                                    <?php elseif(strtolower($exam['status']) === 'starting'): ?>
                                        <button class="btn-status" style="background-color: var(--psm-warning); color: white; border-color: var(--psm-warning); cursor: wait;" disabled>Initializing...</button>
                                    <?php elseif(strtolower($exam['status']) === 'active'): ?>
                                        <div style="display: flex; gap: 0.5rem; align-items: center;">
                                            <span class="status-pill status-success" style="padding: 0.625rem 1rem; border-radius: 9999px;">Active</span>
                                            <form action="update-session.php" method="POST" style="margin: 0;">
                                                <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                                <input type="hidden" name="action" value="end">
                                                <button type="submit" class="btn-status end-btn" style="background-color: var(--psm-danger-soft); color: var(--psm-danger-text); border-color: var(--psm-danger-border);">End Session</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="color: var(--text-muted); font-style: italic;">No upcoming exams scheduled at this time.</p>
                <?php endif; ?>
            </div>

            <!-- SECTION 2: Completed Exams -->
            <div>
                <h2 style="font-size: 1.25rem; font-weight: 700; color: var(--psm-text-muted); margin-bottom: 1rem; border-bottom: 2px solid var(--border-light); padding-bottom: 0.5rem;">Completed Sessions</h2>
                
                <?php if (!empty($ended_exams) && count($ended_exams) > 0): ?>
                    <div class="exam-cards-grid">
                        <?php foreach($ended_exams as $exam): ?>
                            <div class="exam-card" style="background-color: var(--psm-surface-2); border-color: var(--psm-border); opacity: 0.85;">
                                <div class="exam-card-header" style="background-color: var(--psm-border); color: var(--psm-text-muted);">
                                    <h2><?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?></h2>
                                </div>
                                
                                <div class="exam-card-body" style="color: var(--psm-text-muted);">
                                    <p><strong>Date:</strong> <?= htmlspecialchars($exam['exam_date']) ?></p>
                                    <p><strong>Official Time:</strong> <?= date("g:i A", strtotime($exam['start_time'])) ?> - <?= date("g:i A", strtotime($exam['end_time'])) ?></p>
                                    <?php if (!empty($exam['auto_start_time']) || !empty($exam['auto_end_time'])): ?>
                                        <p><strong>Auto Schedule:</strong> 
                                            <span style="color: var(--primary-blue); font-weight: 500;">
                                                <?= !empty($exam['auto_start_time']) ? date("g:i A", strtotime($exam['auto_start_time'])) : date("g:i A", strtotime($exam['start_time'])) ?> - 
                                                <?= !empty($exam['auto_end_time']) ? date("g:i A", strtotime($exam['auto_end_time'])) : date("g:i A", strtotime($exam['end_time'])) ?>
                                            </span>
                                        </p>
                                    <?php endif; ?>
                                    <p><strong>Location:</strong> <?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?></p>
                                    
                                    <div class="exam-card-action" style="display: flex; gap: 0.5rem; justify-content: flex-end; align-items: center; width: 100%;">
                                        <a href="view-exam-student.php?id=<?= $exam['session_id'] ?>" class="btn-status view-btn" style="background-color: var(--psm-surface); color: var(--psm-text-muted); border: 1px solid var(--psm-border-strong); text-decoration: none;">
                                            View Report
                                        </a>

                                        <?php if (in_array(strtolower($_SESSION['role'] ?? ''), ['admin', 'administrator'])): ?>
                                            <a href="edit-exam.php?id=<?= $exam['session_id'] ?>&return_page=exam-timetable.php" class="btn-status edit-btn" style="background-color: var(--psm-primary-soft); color: var(--psm-primary); border: 1px solid var(--psm-primary-soft); text-decoration: none;">
                                                Edit
                                            </a>
                                        <?php endif; ?>

                                        <button class="btn-status ended" style="background-color: var(--psm-border); color: var(--psm-text-subtle); border: none;" disabled>Ended</button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="color: var(--text-muted); font-style: italic;">No completed exams yet.</p>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const activeExamsContainer = document.getElementById('liveActiveExamsContainer');
            let trackedExams = {}; 

            function showSystemStatusPopup(message, type = 'error') {
                const popup = document.createElement('div');
                const bgColor = type === 'error' ? '#fef2f2' : '#dcfce7';
                const borderColor = type === 'error' ? '#fecaca' : '#bbf7d0';
                const textColor = type === 'error' ? '#dc2626' : '#166534';
                
                popup.style.cssText = `
                    position: fixed;
                    top: 20px;
                    right: 20px;
                    background-color: ${bgColor};
                    color: ${textColor};
                    border: 1px solid ${borderColor};
                    padding: 1rem 1.5rem;
                    border-radius: 0.5rem;
                    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
                    font-weight: 600;
                    z-index: 9999;
                    transition: opacity 0.5s ease;
                    max-width: 350px;
                `;
                const popupText = document.createElement('div');
                popupText.textContent = message;
                popup.appendChild(popupText);
                document.body.appendChild(popup);

                setTimeout(() => {
                    popup.style.opacity = '0';
                    setTimeout(() => popup.remove(), 500);
                }, 6000);
            }

            function fetchActiveExams() {
                fetch('api/api-active-exams.php')
                    .then(response => response.json())
                    .then(data => {
                        if (data.status === 'success') {
                            const currentIds = data.data.map(exam => exam.session_id);

                            for (const id in trackedExams) {
                                const prevExam = trackedExams[id];
                                const currentExam = data.data.find(e => e.session_id === prevExam.session_id);

                                if (prevExam.status === 'starting') {
                                    if (!currentIds.includes(prevExam.session_id)) {
                                        showSystemStatusPopup(`⚠️ <strong>Camera Error:</strong> ${prevExam.course_code} failed to initialize. Please check the webcam connection and python logs.`, 'error');

                                        setTimeout(() => {
                                            window.location.reload();
                                        }, 4000);
                                    } else if (currentExam && currentExam.status === 'active') {
                                        showSystemStatusPopup(`✅ <strong>System Live:</strong> The camera feed for ${prevExam.course_code} is now actively tracking faces!`, 'success');
                                    }
                                }
                            }

                            trackedExams = {};
                            data.data.forEach(exam => {
                                trackedExams[exam.session_id] = exam;
                            });

                            if (data.data.length > 0) {
                                renderActiveExams(data.data);
                            } else {
                                activeExamsContainer.style.display = 'none';
                                activeExamsContainer.innerHTML = '';
                            }
                        }
                    })
                    .catch(error => console.error('Error fetching active exams:', error));
            }

            function renderActiveExams(exams) {
                activeExamsContainer.style.display = 'flex';
                let htmlContent = '<h2 style="font-size: 1.125rem; font-weight: 700; color: var(--psm-danger); margin: 0; display: flex; align-items: center; gap: 0.5rem;"><span style="display: inline-block; width: 10px; height: 10px; background-color: var(--psm-danger); border-radius: 50%; animation: pulse 2s infinite;"></span> Live Exam Sessions</h2>';

                exams.forEach(exam => {
                    const isStarting = exam.status.toLowerCase() === 'starting';
                    
                    let statusUI = '';
                    if (isStarting) {
                        statusUI = `
                            <div style="text-align: center; background-color: var(--psm-warning-soft); padding: 0.75rem 1.5rem; border-radius: 0.5rem; border: 1px solid #fde68a;">
                                <span style="display: block; font-size: 0.8rem; color: var(--psm-warning-text); text-transform: uppercase; font-weight: 600;">Camera Initializing...</span>
                                <strong style="font-size: 1rem; color: var(--psm-warning-text);">Please Wait</strong>
                            </div>
                        `;
                    } else {
                        statusUI = `
                            <div style="text-align: center; background-color: var(--psm-surface-3); padding: 0.75rem 1.5rem; border-radius: 0.5rem;">
                                <span style="display: block; font-size: 0.8rem; color: var(--text-muted); text-transform: uppercase; font-weight: 600;">Live Attendance</span>
                                <strong style="font-size: 1.25rem; color: var(--primary-blue);">${exam.stats.present} / ${exam.stats.total}</strong>
                            </div>
                        `;
                    }

                    htmlContent += `
                    <div class="card" style="border-left: 4px solid ${isStarting ? '#f59e0b' : '#dc2626'}; padding: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                        <div>
                            <h3 style="margin: 0 0 0.25rem 0; font-size: 1.25rem; color: var(--text-dark);">${exam.course_code} - ${exam.course_name}</h3>
                            <p style="margin: 0; color: var(--text-muted); font-size: 0.9rem;">
                                <strong>Location:</strong> ${exam.location} &nbsp;|&nbsp; 
                                <strong>Time:</strong> ${exam.start_time_formatted} - ${exam.end_time_formatted}
                            </p>
                        </div>
                        
                        ${statusUI}

                        <div style="display: flex; gap: 0.75rem; align-items: center;">
                            <a href="view-exam-student.php?id=${exam.session_id}" class="btn-status view-btn" style="background-color: var(--psm-surface-3); color: var(--psm-text-muted); border: 1px solid var(--psm-border-strong); text-decoration: none; padding: 0.5rem 1rem; border-radius: 0.5rem;">View Students</a>
                            
                            <form action="update-session.php" method="POST" style="margin: 0;" onsubmit="return PSM.ask(event,{title:'End this exam session?',message:'Are you sure you want to end this exam session? The camera feed will be terminated immediately.',confirmText:'End session',tone:'danger',submit:this})">
                                <input type="hidden" name="session_id" value="${exam.session_id}">
                                <input type="hidden" name="action" value="end">
                                <button type="submit" class="btn-status end-btn" style="background-color: var(--psm-danger-soft); color: var(--psm-danger-text); border: 1px solid var(--psm-danger-border); padding: 0.5rem 1rem; border-radius: 0.5rem; cursor: pointer; font-weight: 600;">End Session</button>
                            </form>
                        </div>
                    </div>`;
                });

                activeExamsContainer.innerHTML = htmlContent;
            }

            const style = document.createElement('style');
            style.innerHTML = `@keyframes pulse { 0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); } 70% { transform: scale(1); box-shadow: 0 0 0 10px rgba(220, 38, 38, 0); } 100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); } }`;
            document.head.appendChild(style);

            fetchActiveExams();
            setInterval(fetchActiveExams, 2000);

            // Background timer to unlock exams exactly 30 minutes before they start
            setInterval(function() {
                let needsRefresh = false;
                
                document.querySelectorAll('.too-early-btn').forEach(btn => {
                    let secondsLeft = parseInt(btn.getAttribute('data-seconds-left'));
                    secondsLeft -= 1; // Count down 1 second
                    
                    if (secondsLeft <= 0) {
                        needsRefresh = true; // The time has arrived!
                    } else {
                        btn.setAttribute('data-seconds-left', secondsLeft);
                    }
                });

                // Automatically reload the page to render the PHP "Start Session" button
                if (needsRefresh) {
                    window.location.reload();
                }
            }, 1000); // Runs every 1 second
        });

        // Handle Auto-Start Toggle
        document.querySelectorAll('.autostart-toggle').forEach(toggle => {
            toggle.addEventListener('change', function() {
                const sessionId = this.getAttribute('data-session-id');
                const isAuto = this.checked ? 1 : 0;
                
                this.disabled = true; // prevent spam clicking
                
                fetch('api/api-toggle-autostart.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `session_id=${sessionId}&is_auto_start=${isAuto}`
                })
                .then(response => response.json())
                .then(data => {
                    if (!data.success) {
                        PSM.alert("Failed to update auto-start setting.");
                        this.checked = !this.checked; // revert
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    this.checked = !this.checked; // revert
                })
                .finally(() => {
                    this.disabled = false;
                });
            });
        });

        document.addEventListener('DOMContentLoaded', function() {
            // 1. Capture the exact status of all exams the moment PHP renders the page
            const initialStatuses = <?php 
                $init_statuses = [];
                foreach(array_merge($active_upcoming_exams, $ended_exams) as $ex) {
                    $init_statuses[$ex['session_id']] = strtolower($ex['status']);
                }
                echo json_encode($init_statuses);
            ?>;

            // 2. Poll the sync API every 2 seconds
            setInterval(() => {
                fetch('api/api-exam-status-sync.php')
                .then(res => res.json())
                .then(liveStatuses => {
                    let needsReload = false;
                    for (let id in initialStatuses) {
                        // If the live database status differs from what the page currently shows
                        if (liveStatuses[id] && liveStatuses[id] !== initialStatuses[id]) {
                            needsReload = true;
                            break;
                        }
                    }
                    if (needsReload) {
                        // Check if the change was specifically a failure
                        let isErrorChange = false;
                        for (let id in initialStatuses) {
                            if (liveStatuses[id] === 'error' && initialStatuses[id] !== 'error') {
                                isErrorChange = true;
                            }
                        }
                        
                        if (isErrorChange) {
                            // Delay the refresh so the user can read the popup!
                            setTimeout(() => { window.location.reload(); }, 4500);
                        } else {
                            // Normal start/end, refresh instantly
                            window.location.reload();
                        }
                    }
                })
                .catch(err => console.error('Sync Error:', err));
            }, 2000);
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>