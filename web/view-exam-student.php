<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: exam-timetable.php");
        exit();
    }
    $session_id = intval($_GET['id']);

    // 1. Fetch Exam Details for the Header
    $exam_query = "SELECT es.*, c.course_name, eh.location
                    FROM exam_session es
                   JOIN course c ON es.course_code = c.course_code
                   LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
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
    $student_query = "SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id, s.faculty, s.programme_code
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Exam Students - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">
    <script src="js/sidebar.js"></script>
    <style>
        /* UPDATED: Flexbox prevents a single camera from stretching infinitely */
        .live-monitor-grid {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 1.5rem;
            padding: 1.5rem;
        }
        .camera-feed {
            flex: 1 1 350px;
            max-width: 600px; /* Caps the size if there is only 1 camera */
            border: 2px solid var(--border-light);
            border-radius: 0.5rem;
            overflow: hidden;
            background: #000;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        .camera-feed img {
            width: 100%;
            height: auto;
            display: block;
            aspect-ratio: 4/3;
            object-fit: cover;
        }
        .camera-label {
            padding: 0.5rem;
            background: #1f2937;
            color: #fff;
            text-align: center;
            font-size: 0.85rem;
            font-weight: 600;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 0.5rem;
        }
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.4; } 100% { opacity: 1; } }
        .recording-dot {
            width: 8px; height: 8px; background-color: #ef4444; border-radius: 50%; animation: pulse 1.5s infinite;
        }
        
        /* Modal Styles */
        .modal-backdrop {
            display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; 
            background-color: rgba(0,0,0,0.6); align-items: center; justify-content: center; backdrop-filter: blur(2px);
        }
        .modal-content {
            background-color: #fff; padding: 2rem; border-radius: 0.75rem; width: 90%; max-width: 450px; 
            text-align: center; position: relative; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1);
        }
        .close-modal {
            position: absolute; top: 15px; right: 20px; color: #9ca3af; font-size: 24px; font-weight: bold; cursor: pointer; transition: color 0.2s;
        }
        .close-modal:hover { color: #374151; }
    </style>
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
            
            <div style="margin-bottom: 2rem; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <a href="exam-timetable.php" style="display: inline-flex; align-items: center; gap: 0.5rem; color: var(--text-muted); text-decoration: none; margin-bottom: 1rem; font-weight: 500;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                        Back to Timetable
                    </a>
                    <h2 style="font-size: 1.5rem; font-weight: 700; color: var(--text-dark);">
                        <?= htmlspecialchars($exam['course_code']) ?> - <?= htmlspecialchars($exam['course_name']) ?>
                    </h2>
                    <p style="color: var(--text-muted); margin-top: 0.25rem;">
                        <?= date("d M Y", strtotime($exam['exam_date'])) ?> | <?= date("g:i A", strtotime($exam['start_time'])) ?> | Location: <?= htmlspecialchars($exam['location']) ?>
                    </p>
                </div>

                <!-- END SESSION BUTTON -->
                <?php if (strtolower($exam['status']) === 'active'): ?>
                    <form action="update-session.php" method="POST" style="margin: 0;" onsubmit="return confirm('Are you sure you want to end this exam session? The camera feed will be terminated immediately.');">
                        <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                        <input type="hidden" name="action" value="end">
                        <button type="submit" style="background-color: #fef2f2; color: #dc2626; border: 1px solid #fecaca; padding: 0.625rem 1.25rem; border-radius: 0.5rem; cursor: pointer; font-weight: 600; display: flex; align-items: center; gap: 0.5rem; transition: background-color 0.2s;">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                            End Session
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <!-- LIVE CAMERA MONITOR -->
            <?php if (strtolower($exam['status']) === 'active'): ?>
                <div class="table-card" style="margin-bottom: 2rem;">
                    <div style="padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-light); background-color: #fafafa; border-radius: 1rem 1rem 0 0;">
                        <h3 style="font-size: 1.125rem; font-weight: 700; color: var(--text-dark); margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                            <span class="recording-dot"></span>
                            Live Exam Monitor
                        </h3>
                    </div>
                    <div class="live-monitor-grid">
                        <?php if (count($active_cameras) > 0): ?>
                            <?php foreach ($active_cameras as $index => $cam): ?>
                                <div class="camera-feed">
                                    <!-- FIX: Pass the real camera_id to stream-proxy.php instead of the array index -->
                                    <img src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>" alt="Camera Feed <?= $index + 1 ?>" onerror="this.onerror=null; this.src='img/placeholder.jpg';">
                                    <div class="camera-label">
                                        <span class="recording-dot"></span>
                                        Camera <?= $index + 1 ?> (CAM-<?= htmlspecialchars($cam['camera_id']) ?>)
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <p style="color: var(--text-muted); text-align: center; width: 100%;">No active cameras linked to this exam hall.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="filter-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search by student name or matric...">
                </div>
                <div class="dropdown-filters">
                    <span class="pill role-pill" style="background-color: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe;">
                        Total Registered: <?= mysqli_num_rows($student_result) ?>
                    </span>
                </div>
            </div>

            <!-- NEW: Security Alerts UI -->
            <div class="table-card" id="securityAlertsContainer" style="display: none; margin-bottom: 2rem; border: 2px solid #fecaca; box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.1);">
                <div style="padding: 1rem 1.5rem; border-bottom: 1px solid #fecaca; background-color: #fef2f2; border-radius: 0.75rem 0.75rem 0 0; display: flex; justify-content: space-between; align-items: center;">
                    <h3 style="font-size: 1.125rem; font-weight: 700; color: #b91c1c; margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                        Security Alerts: Unauthorized Activity
                    </h3>
                </div>
                <div id="securityAlertsScroll" style="display: flex; gap: 1.25rem; padding: 1.5rem; overflow-x: auto; scroll-behavior: smooth; background: #fff; border-radius: 0 0 0.75rem 0.75rem;">
                    <!-- Images injected here by JS -->
                </div>
            </div>

            <div class="table-card">
                <div class="table-responsive">
                    <table class="data-table" id="studentTable">
                        <thead>
                            <tr>
                                <th>Student Name</th>
                                <th>Matric Number</th>
                                <th>Status</th>
                                <th>Time Entry</th>
                                <th class="text-center">Live Capture</th>
                                <?php if (strtolower($exam['status']) === 'active'): ?>
                                    <th class="text-center">Manual Tick</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody id="studentTableBody">
                            <?php if(mysqli_num_rows($student_result) > 0): ?>
                                <?php while($student = mysqli_fetch_assoc($student_result)): ?>
                                <?php $is_present = (strtolower($student['status']) == 'attend' || strtolower($student['status']) == 'present'); ?>
                                <tr class="student-row">
                                    <td class="student-name font-medium"><?= htmlspecialchars($student['name']) ?></td>
                                    <td class="student-matric"><?= htmlspecialchars($student['matric_id']) ?></td>
                                    <td class="status-cell">
                                        <?php if($is_present): ?>
                                            <span class="status-pill status-success">Attend</span>
                                        <?php else: ?>
                                            <span class="status-pill status-warning"><?= htmlspecialchars($student['status']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="time-cell">
                                        <?= $student['timestamp'] ? date("g:i:s A", strtotime($student['timestamp'])) : "-" ?>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn-icon btn-view-photo" data-uid="<?= $student['user_id'] ?>" data-name="<?= htmlspecialchars($student['name']) ?>" style="color: var(--primary-blue); background: #eff6ff; padding: 0.4rem; border-radius: 0.25rem; border: none; cursor: pointer;" title="View Live Capture">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                                        </button>
                                    </td>
                                    <?php if (strtolower($exam['status']) === 'active'): ?>
                                    <td class="text-center">
                                        <input type="checkbox"
                                                style="width: 1.5rem; height: 1.5rem; cursor: pointer;"
                                                class="manual-tick-checkbox"
                                                data-record-id="<?= $student['record_id'] ?>"
                                                <?= $is_present ? 'checked' : '' ?> >
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr id="noDataRow"><td colspan="6" class="text-center" style="padding: 2rem; color: #6b7280;">No students are registered for this exam yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="empty-state hidden">
                    <p>No students found matching your search.</p>
                </div>
            </div>

        </main>
    </div>

    <!-- Live Photo Modal -->
    <div id="photoModal" class="modal-backdrop">
        <div class="modal-content">
            <span class="close-modal" id="closeModal">&times;</span>
            <h3 id="modalStudentName" style="margin-top: 0; margin-bottom: 1.5rem; color: var(--text-dark); font-size: 1.25rem;">Student Name</h3>
            
            <div style="min-height: 200px; display: flex; align-items: center; justify-content: center; background: #f3f4f6; border-radius: 0.5rem; overflow: hidden; border: 1px solid #e5e7eb;">
                <img id="modalStudentImage" src="" alt="Live Capture" style="width: 100%; height: auto; max-height: 300px; object-fit: contain; display: none;">
                <div id="modalLoading" style="color: #6b7280; font-weight: 500;">Loading capture...</div>
                <div id="modalErrorMsg" style="color: #ef4444; font-weight: 500; display: none; padding: 1rem;">No face captured yet.</div>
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
                document.getElementById('noResults').classList.toggle('hidden', visibleCount > 0);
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
                                    statusCell.innerHTML = '<span class="status-pill status-success">Attend</span>';
                                    timeCell.textContent = data.timestamp_display;
                                } else {
                                    statusCell.innerHTML = '<span class="status-pill status-warning">Absent</span>';
                                    timeCell.textContent = '-';
                                }
                            } else {
                                alert("Failed to update attendance: " + data.error);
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
                fetch(`api-security-alerts.php?id=${SESSION_ID}`)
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
                                const badgeColor = alert.type === 'Wrong Hall' ? 'background: #f59e0b;' : 'background: #ef4444;';
                                
                                newHTML += `
                                    <div style="flex: 0 0 160px; border: 1px solid #e5e7eb; border-radius: 0.5rem; overflow: hidden; background: #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.05); position: relative;">
                                        <span style="position: absolute; top: 0; left: 0; width: 100%; ${badgeColor} color: #fff; font-size: 0.75rem; font-weight: bold; text-align: center; padding: 0.25rem 0; z-index: 10;">${alert.type}</span>
                                        <img src="${imgSrc}" alt="${alert.type}" style="width: 100%; height: 160px; object-fit: cover; cursor: pointer; margin-top: 1.5rem;" onclick="openAlertModal('${imgSrc}', '${alert.type}')">
                                        <button onclick="dismissAlert('${alert.file}')" style="width: 100%; padding: 0.6rem; background: #f9fafb; color: #4b5563; border: none; border-top: 1px solid #e5e7eb; font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: background 0.2s;">Dismiss</button>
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
                fetch(`api-security-alerts.php?id=${SESSION_ID}&action=delete`, {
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
                    fetch('api-exam-status-sync.php')
                    .then(res => res.json())
                    .then(statuses => {
                        const liveStatus = statuses[SESSION_ID];

                        if (initialStatus === null) {
                            initialStatus = liveStatus;
                        }
                        
                        if (initialStatus !== 'ended' && liveStatus === 'ended') {
                            alert("This exam session has officially ended. Redirecting to timetable.");
                            window.location.href = "exam-timetable.php";
                        }
                    })
                    .catch(err => console.error('Sync Error:', err));
                }, 3000);
            }
        });
    </script>
</body>
</html>
<?php 
    mysqli_stmt_close($stmt);
    mysqli_stmt_close($student_stmt);
    mysqli_close($conn); 
?>