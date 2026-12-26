<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: exam-timetable.php");
        exit();
    }
    $session_id = intval($_GET['id']);

    // 1. Fetch Exam Details for the Header
    $exam_query = "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, c.course_name, eh.location
                    FROM exam_session es
                   JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                   JOIN course c ON es.course_code = c.course_code
                   LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
                   WHERE es.session_id = ?";
    $stmt = mysqli_prepare($conn, $exam_query);
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $exam_result = mysqli_stmt_get_result($stmt);
    $exam = mysqli_fetch_assoc($exam_result);

    // --- AUTO-HEAL MISSING RECORDS ---
    // If an admin accidentally deleted an attendance record, this automatically recreates it
    // based on the permanent course enrollment list before the page loads.
    $heal_query = "
        INSERT INTO attendance_record (session_id, matric_id, status)
        SELECT ?, rc.matric_id, 'Absent'
        FROM registered_course rc
        WHERE rc.course_code = ? 
        AND rc.matric_id NOT IN (SELECT matric_id FROM attendance_record WHERE session_id = ?)
    ";
    $heal_stmt = mysqli_prepare($conn, $heal_query);
    mysqli_stmt_bind_param($heal_stmt, "isi", $session_id, $exam['course_code'], $session_id);
    mysqli_stmt_execute($heal_stmt);
    mysqli_stmt_close($heal_stmt);
    
    if (!$exam) {
        die("Exam session not found.");
    }

    // 2. Fetch Active Cameras for this Exam Hall (Only if the session is active)
    $active_cameras = [];
    if (strtolower($exam['status']) === 'active' && !empty($exam['exam_hall_id'])) {
        $cam_query = "SELECT camera_id, rtsp FROM camera WHERE exam_hall_id = ? AND LOWER(operational_status) = 'active'";
        $cam_stmt = mysqli_prepare($conn, $cam_query);
        mysqli_stmt_bind_param($cam_stmt, "i", $exam['exam_hall_id']);
        mysqli_stmt_execute($cam_stmt);
        $cam_result = mysqli_stmt_get_result($cam_stmt);
        while ($c = mysqli_fetch_assoc($cam_result)) {
            $active_cameras[] = $c;
        }
        mysqli_stmt_close($cam_stmt);
    }

    // 3. Fetch Students Registered for this Exam (ADDED u.user_id)
    $student_query = "SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id, s.faculty_code, s.programme
                       FROM attendance_record ar
                      JOIN student s ON ar.matric_id = s.matric_id
                      JOIN users u ON s.user_id = u.user_id
                      WHERE ar.session_id = ?
                      ORDER BY u.name ASC";
    $student_stmt = mysqli_prepare($conn, $student_query);
    mysqli_stmt_bind_param($student_stmt, "i", $session_id);
    mysqli_stmt_execute($student_stmt);
    $student_result = mysqli_stmt_get_result($student_stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Exam Students - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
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
            
            <div class="psm-page-header">
                <div class="psm-u-stack">
                    <div>
                        <a href="exam-timetable.php" class="psm-btn psm-btn--ghost psm-btn--sm">
                            <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                            Back to Timetable
                        </a>
                    </div>
                    <div>
                        <h1 class="psm-page-header__title">
                            <?= htmlspecialchars($exam['course_code']) ?> - <?= htmlspecialchars($exam['course_name']) ?>
                        </h1>
                        <p class="psm-page-header__desc">
                            <?= date("d M Y", strtotime($exam['exam_date'])) ?> | <?= date("g:i A", strtotime($exam['start_time'])) ?> | Location: <?= htmlspecialchars($exam['location']) ?>
                        </p>
                    </div>
                </div>

                <!-- SESSION CONTROLS: PAUSE / RESUME / END -->
                <div class="psm-page-header__actions" style="display: flex; gap: 0.5rem; align-items: center;">
                    <?php if (strtolower($exam['status']) === 'active'): ?>
                        <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'Pause exam session?',message:'Pause this exam session? Biometric verification will be suspended until resumed.',confirmText:'Pause session',tone:'warning',submit:this})">
                            <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                            <input type="hidden" name="action" value="pause">
                            <button type="submit" class="psm-btn psm-btn--warning">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                Pause
                            </button>
                        </form>
                    <?php elseif (strtolower($exam['status']) === 'paused'): ?>
                        <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'Resume exam session?',message:'Resume this exam session? Biometric monitoring will be reactivated.',confirmText:'Resume session',tone:'success',submit:this})">
                            <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                            <input type="hidden" name="action" value="resume">
                            <button type="submit" class="psm-btn psm-btn--primary">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                Resume
                            </button>
                        </form>
                    <?php endif; ?>

                    <?php if (strtolower($exam['status']) === 'active' || strtolower($exam['status']) === 'paused'): ?>
                        <form action="update-session.php" method="POST" onsubmit="return PSM.ask(event,{title:'End this exam session?',message:'Are you sure you want to end this exam session? The camera feed will be terminated immediately.',confirmText:'End session',tone:'danger',submit:this})">
                            <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                            <input type="hidden" name="action" value="end">
                            <button type="submit" class="psm-btn psm-btn--danger">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                End Session
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- LIVE CAMERA MONITOR -->
            <?php if (strtolower($exam['status']) === 'active'): ?>
                <div class="psm-panel">
                    <div class="psm-panel__header">
                        <h3 class="psm-panel__title">Live Exam Monitor</h3>
                        <span class="psm-status psm-status--live psm-status--danger"><span class="psm-status__dot"></span>Live</span>
                    </div>
                    <div class="psm-panel__body psm-camera-grid">
                        <?php if (count($active_cameras) > 0): ?>
                            <?php foreach ($active_cameras as $index => $cam): ?>
                                <div class="psm-camera">
                                    <!-- FIX: Pass the real camera_id to stream-proxy.php using snapshot mode (no Cloudflare MJPEG lag) -->
                                    <img class="psm-camera__feed" src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>&mode=snapshot" data-stream-src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>&mode=snapshot" alt="Camera Feed <?= $index + 1 ?>" onerror="this.onerror=null; this.src='img/placeholder.jpg';">
                                    <div class="psm-camera__bar">
                                        <span class="psm-status psm-status--live psm-status--danger"><span class="psm-status__dot"></span>Camera <?= $index + 1 ?> (CAM-<?= htmlspecialchars($cam['camera_id']) ?>)</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p class="psm-u-muted psm-u-center">No active cameras linked to this exam hall.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search by student name or matric&hellip;" aria-label="Search students">
                </div>
                <span class="psm-status psm-status--brand">
                    Total Registered: <?= mysqli_num_rows($student_result) ?>
                </span>
            </div>

            <!-- NEW: Security Alerts UI -->
            <div class="psm-panel psm-panel--danger" id="securityAlertsContainer" style="display: none;">
                <div class="psm-panel__header">
                    <h3 class="psm-panel__title psm-u-row">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                        Security Alerts: Unauthorized Activity
                    </h3>
                </div>
                <div id="securityAlertsScroll" class="psm-alert-strip">
                    <!-- Images injected here by JS -->
                </div>
            </div>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Student Name</th>
                                <th>Matric Number</th>
                                <th>Status</th>
                                <th>Time Entry</th>
                                <th class="psm-u-center">Live Capture</th>
                                <?php if (strtolower($exam['status']) === 'active'): ?>
                                    <th class="psm-u-center">Manual Tick</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody id="studentTableBody">
                            <?php if(mysqli_num_rows($student_result) > 0): ?>
                                <?php while($student = mysqli_fetch_assoc($student_result)): ?>
                                <?php $is_present = (strtolower($student['status']) == 'attend' || strtolower($student['status']) == 'present'); ?>
                                <tr class="student-row">
                                    <td class="student-name"><?= htmlspecialchars($student['name']) ?></td>
                                    <td class="student-matric psm-u-nums"><?= htmlspecialchars($student['matric_id']) ?></td>
                                    <td class="status-cell">
                                        <?php if($is_present): ?>
                                            <span class="psm-status psm-status--success">Attend</span>
                                        <?php else: ?>
                                            <span class="psm-status psm-status--warning"><?= htmlspecialchars($student['status']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="time-cell psm-u-nums">
                                        <?= $student['timestamp'] ? date("g:i:s A", strtotime($student['timestamp'])) : "-" ?>
                                    </td>
                                    <td class="psm-u-center">
                                        <button type="button" class="psm-btn psm-btn--icon psm-btn--ghost btn-view-photo" data-uid="<?= $student['user_id'] ?>" data-name="<?= htmlspecialchars($student['name']) ?>" title="View Live Capture" aria-label="View live capture for <?= htmlspecialchars($student['name']) ?>">
                                            <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                        </button>
                                    </td>
                                    <?php if (strtolower($exam['status']) === 'active'): ?>
                                    <td class="psm-u-center">
                                        <input type="checkbox"
                                                class="manual-tick-checkbox psm-check-input"
                                                data-record-id="<?= $student['record_id'] ?>"
                                                aria-label="Mark attendance for <?= htmlspecialchars($student['name']) ?>"
                                                <?= $is_present ? 'checked' : '' ?> >
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr id="noDataRow"><td colspan="6" class="psm-u-center psm-u-muted">No students are registered for this exam yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="psm-empty psm-u-hidden">
                    <p>No students found matching your search.</p>
                </div>
            </div>

        </main>
    </div>

    <!-- Live Photo Modal -->
    <div id="photoModal" class="psm-modal">
        <div class="psm-modal__panel" role="dialog" aria-modal="true" aria-labelledby="modalStudentName">
            <h3 id="modalStudentName" class="psm-dialog__title">Student Name</h3>
            <button type="button" class="psm-dialog__close psm-modal__close" id="closeModal" aria-label="Close">&times;</button>
            
            <div class="psm-modal__media">
                <img id="modalStudentImage" class="psm-modal__img" src="" alt="Live Capture">
                <div id="modalLoading" class="psm-u-subtle">Loading capture...</div>
                <div id="modalErrorMsg" class="psm-modal__error">No face captured yet.</div>
            </div>
        </div>
    </div>

    <script>
        const SESSION_ID = <?= $session_id ?>;

        document.addEventListener('DOMContentLoaded', function() {
            let isUpdatingAttendance = false; 

            // --- Photo Modal Logic ---
            const modal = document.getElementById('photoModal');
            const closeModal = document.getElementById('closeModal');
            const modalImg = document.getElementById('modalStudentImage');
            const modalName = document.getElementById('modalStudentName');
            const modalError = document.getElementById('modalErrorMsg');
            const modalLoading = document.getElementById('modalLoading');

            // Event Delegation for View Photo buttons (Survives Auto-Refresh)
            document.getElementById('studentTableBody').addEventListener('click', function(e) {
                const btn = e.target.closest('.btn-view-photo');
                if (!btn) return;
                
                const uid = btn.getAttribute('data-uid');
                modalName.textContent = btn.getAttribute('data-name');
                
                // Reset UI
                modalImg.style.display = 'none';
                modalError.style.display = 'none';
                modalLoading.style.display = 'block';
                
                // Add timestamp to bypass browser cache
                modalImg.src = `serve-exam-image.php?sid=${SESSION_ID}&file=${uid}.jpg&t=${new Date().getTime()}`;
                modal.style.display = 'flex';
            });

            modalImg.onload = function() {
                modalLoading.style.display = 'none';
                modalImg.style.display = 'block';
            };

            modalImg.onerror = function() {
                modalLoading.style.display = 'none';
                modalError.style.display = 'block';
            };

            closeModal.addEventListener('click', () => modal.style.display = 'none');
            window.addEventListener('click', (e) => { if (e.target === modal) modal.style.display = 'none'; });

            // --- Local Search Functionality ---
            const searchInput = document.getElementById('searchInput');
            function filterRows() {
                if(document.getElementById('noDataRow')) return;
                const filter = searchInput.value.toLowerCase();
                let visibleCount = 0;
                document.querySelectorAll('.student-row').forEach(row => {
                    const name = row.querySelector('.student-name').textContent.toLowerCase();
                    const matric = row.querySelector('.student-matric').textContent.toLowerCase();
                    if (name.includes(filter) || matric.includes(filter)) {
                        row.style.display = '';
                        visibleCount++;
                    } else {
                        row.style.display = 'none';
                    }
                });
                document.getElementById('studentTable').style.display = visibleCount === 0 ? 'none' : 'table';
                document.getElementById('noResults').classList.toggle('psm-u-hidden', visibleCount > 0);
            }
            if(searchInput) searchInput.addEventListener('keyup', filterRows);

            // --- Manual Tick Functionality ---
            function attachCheckboxListeners() {
                document.querySelectorAll('.manual-tick-checkbox').forEach(checkbox => {
                    if (checkbox.dataset.bound) return;
                    checkbox.dataset.bound = true;

                    checkbox.addEventListener('change', function() {
                        isUpdatingAttendance = true; 
                        this.disabled = true; 

                        const recordId = this.getAttribute('data-record-id');
                        const isChecked = this.checked ? 1 : 0;
                        const tr = this.closest('tr');
                        const statusCell = tr.querySelector('.status-cell');
                        const timeCell = tr.querySelector('.time-cell');

                        fetch('update-attendance-ajax.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `record_id=${recordId}&is_checked=${isChecked}`
                        })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                if (isChecked) {
                                    statusCell.innerHTML = '<span class="psm-status psm-status--success">Attend</span>';
                                    timeCell.textContent = data.timestamp_display;
                                } else {
                                    statusCell.innerHTML = '<span class="psm-status psm-status--warning">Absent</span>';
                                    timeCell.textContent = '-';
                                }
                            } else {
                                PSM.alert("Failed to update attendance: " + data.error);
                                this.checked = !isChecked; 
                            }
                        })
                        .catch(error => {
                            console.error('Error:', error);
                            this.checked = !isChecked; 
                        })
                        .finally(() => {
                            this.disabled = false;
                            isUpdatingAttendance = false; 
                        });
                    });
                });
            }
            attachCheckboxListeners();

            // --- Seamless Background Auto-Refresh ---
            <?php if (strtolower($exam['status']) === 'active'): ?>
            setInterval(function() {
                if (isUpdatingAttendance) return; 

                fetch(window.location.href)
                    .then(response => response.text())
                    .then(html => {
                        const parser = new DOMParser();
                        const doc = parser.parseFromString(html, 'text/html');
                        const newTableBody = doc.getElementById('studentTableBody');
                        
                        if (newTableBody) {
                            document.getElementById('studentTableBody').innerHTML = newTableBody.innerHTML;
                            attachCheckboxListeners(); 
                            filterRows(); 
                        }
                    })
                    .catch(error => console.error("Auto-refresh failed:", error));
            }, 3000); 
            <?php endif; ?>
        });

        document.addEventListener('DOMContentLoaded', function() {
            if (SESSION_ID) {
                let initialStatus = null; 

                // --- SECURITY ALERTS LOGIC ---
            function fetchSecurityAlerts() {
                fetch(`api/api-security-alerts.php?id=${SESSION_ID}`)
                    .then(res => res.json())
                    .then(data => {
                        if (data.status === 'success') {
                            const container = document.getElementById('securityAlertsContainer');
                            const scroll = document.getElementById('securityAlertsScroll');
                            
                            if (data.alerts.length === 0) {
                                container.style.display = 'none';
                                scroll.innerHTML = '';
                                return;
                            }
                            
                            container.style.display = 'block';
                            let newHTML = '';
                            
                            data.alerts.forEach(alert => {
                                const imgSrc = `serve-exam-image.php?sid=${SESSION_ID}&file=${alert.file}&t=${alert.time}`;
                                const badgeClass = alert.type === 'Wrong Hall' ? 'psm-alert-card__badge--warning' : 'psm-alert-card__badge--danger';
                                
                                newHTML += `
                                    <div class="psm-alert-card">
                                        <span class="psm-alert-card__badge ${badgeClass}">${alert.type}</span>
                                        <img class="psm-alert-card__img" src="${imgSrc}" alt="${alert.type}" onclick="openAlertModal('${imgSrc}', '${alert.type}')">
                                        <button type="button" class="psm-alert-card__dismiss" onclick="dismissAlert('${alert.file}')">Dismiss</button>
                                    </div>
                                `;
                            });
                            
                            // Prevent DOM flickering by only updating if the alerts changed
                            if (scroll.dataset.lastState !== JSON.stringify(data.alerts)) {
                                scroll.innerHTML = newHTML;
                                scroll.dataset.lastState = JSON.stringify(data.alerts);
                            }
                        }
                    })
                    .catch(err => console.error("Error fetching alerts:", err));
            }
            
            // Make dismiss and modal functions accessible globally
            window.dismissAlert = function(filename) {
                fetch(`api/api-security-alerts.php?id=${SESSION_ID}&action=delete`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ file: filename })
                })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') fetchSecurityAlerts();
                });
            };
            
            window.openAlertModal = function(src, title) {
                const modal = document.getElementById('photoModal');
                document.getElementById('modalStudentName').textContent = 'Alert: ' + title;
                const img = document.getElementById('modalStudentImage');
                img.src = src;
                img.style.display = 'block';
                document.getElementById('modalLoading').style.display = 'none';
                document.getElementById('modalErrorMsg').style.display = 'none';
                modal.style.display = 'flex';
            };

            // Piggyback on your existing background loop
            setInterval(fetchSecurityAlerts, 3000);
            fetchSecurityAlerts();

                setInterval(() => {
                    fetch('api/api-exam-status-sync.php')
                    .then(res => res.json())
                    .then(statuses => {
                        const liveStatus = statuses[SESSION_ID];

                        if (initialStatus === null) {
                            initialStatus = liveStatus;
                        }
                        
                        if (initialStatus !== 'ended' && liveStatus === 'ended') {
                            // Mark handled first: this poller re-runs every 3s and must not queue
                            // a second dialog. The native alert() used to block, so exactly one
                            // alert + one redirect was the observable behaviour.
                            initialStatus = 'ended';
                            PSM.alert("This exam session has officially ended. Redirecting to timetable.").then(() => {
                                window.location.href = "exam-timetable.php";
                            });
                        }
                    })
                    .catch(err => console.error('Sync Error:', err));
                }, 3000);
            }

            // Self-paced single-frame JPEG snapshot loop (zero Cloudflare MJPEG lag, zero persistent Apache worker lockup)
            const studentStreamTimers = new Map();
            let studentStreamsRunning = !document.hidden;

            function pumpStudentSnapshot(img) {
                if (!studentStreamsRunning || document.hidden) return;
                const base = img.getAttribute('data-stream-src');
                if (!base) return;
                const loader = new Image();
                const started = Date.now();
                const scheduleNext = (delayMs) => {
                    if (!studentStreamsRunning || document.hidden) return;
                    const wait = Math.max(delayMs, 150 - (Date.now() - started));
                    studentStreamTimers.set(img, setTimeout(() => pumpStudentSnapshot(img), wait));
                };
                loader.onload = () => {
                    if (!studentStreamsRunning || document.hidden) return;
                    img.src = loader.src;
                    scheduleNext(0);
                };
                loader.onerror = () => scheduleNext(600);
                loader.src = base + (base.includes('?') ? '&' : '?') + '_t=' + started;
            }

            function setStudentStreamsActive(active) {
                if (active) {
                    if (studentStreamsRunning) return;
                    studentStreamsRunning = true;
                    document.querySelectorAll('img.psm-camera__feed[data-stream-src]').forEach(pumpStudentSnapshot);
                } else {
                    studentStreamsRunning = false;
                    studentStreamTimers.forEach(t => clearTimeout(t));
                    studentStreamTimers.clear();
                }
            }

            if (!document.hidden) {
                document.querySelectorAll('img.psm-camera__feed[data-stream-src]').forEach(pumpStudentSnapshot);
            }
            document.addEventListener('visibilitychange', () => setStudentStreamsActive(!document.hidden));
            window.addEventListener('pagehide', () => setStudentStreamsActive(false));
            window.addEventListener('beforeunload', () => setStudentStreamsActive(false));
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>
<?php 
    mysqli_stmt_close($stmt);
    mysqli_stmt_close($student_stmt);
    mysqli_close($conn); 
?>
