<?php
    require_once "db.php";
    include "auth.php";

    // Fetch Course & Scheduling Status Data
    // We group by course to see if an exam session exists.
    // If it exists, we fetch the hall and time. If not, status is "Unscheduled".
    $query = "
        SELECT 
            c.course_code, 
            c.course_name,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count,
            es.session_id,
            es.exam_date,
            es.start_time,
            es.end_time,
            es.status,
            es.exam_hall_id,
            eh.location as hall_name
        FROM course c
        LEFT JOIN exam_session es ON c.course_code = es.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        ORDER BY c.course_code ASC
    ";
    
    $result = mysqli_query($conn, $query);
    $courses = [];
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $courses[] = $row;
        }
    }

    // --- NEW: Format data for FullCalendar ---
    $calendar_events = [];
    foreach ($courses as $c) {
        if (!empty($c['session_id'])) {
            $calendar_events[] = [
                'id' => $c['session_id'],
                'title' => $c['course_code'],
                'start' => $c['exam_date'] . 'T' . $c['start_time'],
                'end' => $c['exam_date'] . 'T' . $c['end_time'],
                // Apply styling to match your mockup UI
                'backgroundColor' => '#f3f4f6', 
                'borderColor' => '#e5e7eb',
                'textColor' => '#111827',
                'extendedProps' => [
                    'course_code' => $c['course_code'],
                    'course_name' => $c['course_name'],
                    'hall' => $c['hall_name']
                ]
            ];
        }
    }
    $calendar_events_json = json_encode($calendar_events);

    // --- NEW: Fetch All Exam Halls for Tab 3 ---
    $halls_query = "SELECT exam_hall_id, location, capacity, layout_rows, layout_cols FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);
    $all_exam_halls = [];
    if ($halls_result) {
        while ($row = mysqli_fetch_assoc($halls_result)) {
            $all_exam_halls[] = $row;
        }
    }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Scheduling - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/exam-scheduling.css">
    <!-- FullCalendar CSS for the Calendar Tab -->
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.css" rel="stylesheet" />
    <script src="js/sidebar.js"></script>
    <script src="js/exam-scheduling.js"></script>
    <!-- FullCalendar CSS & JS -->
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.js"></script>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Scheduling";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            
            <!-- 1. Top Navigation Pills -->
            <div class="nav-pills">
                <button class="pill-btn active" onclick="switchTab('coursesTab', this)">Courses</button>
                <button class="pill-btn" onclick="switchTab('calendarTab', this)">Calendar</button>
                <button class="pill-btn" onclick="switchTab('hallsTab', this)">Exam Halls</button>
            </div>

            <!-- 2. Global Search Bar & View Toggles -->
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; flex-wrap: wrap; gap: 1rem;">
                <div class="search-wrapper" style="margin-bottom: 0;">
                    <svg fill="none" stroke="#6b7280" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="globalSearch" placeholder="Search courses or halls...">
                </div>
                
                <!-- NEW: Calendar View Toggles (Hidden by default, shown when Calendar tab is active) -->
                <div id="calendarViewToggles" style="display: none; background: #ffffff; border: 1px solid #d1d5db; border-radius: 0.5rem; overflow: hidden;">
                    <button class="cal-toggle-btn active" id="btnGrid" onclick="changeCalView('dayGridMonth', this)" style="border-right: 1px solid #d1d5db;">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </button>
                    <button class="cal-toggle-btn" id="btnList" onclick="changeCalView('listMonth', this)">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path></svg>
                    </button>
                </div>
            </div>

            <!-- TAB 1: COURSES (12.png) -->
            <div id="coursesTab" class="tab-content active">
                <table class="scheduling-table">
                    <thead>
                        <tr>
                            <th>Course</th>
                            <th>Students</th>
                            <th>Date & Time</th>
                            <th>Hall</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courses as $course): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($course['course_code']) ?></strong><br>
                                    <span style="color: #6b7280; font-size: 0.85rem;"><?= htmlspecialchars($course['course_name']) ?></span>
                                </td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 0.4rem; color: #4b5563;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                        <?= $course['student_count'] ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($course['session_id']): ?>
                                        <?= date('j F Y', strtotime($course['exam_date'])) ?><br>
                                        <span style="color: #6b7280; font-size: 0.85rem;">
                                            <?= date('g:ia', strtotime($course['start_time'])) ?> - <?= date('g:ia', strtotime($course['end_time'])) ?>
                                        </span>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= $course['hall_name'] ? htmlspecialchars($course['hall_name']) : '-' ?></td>
                                <td>
                                    <?php if ($course['session_id']): ?>
                                        <span class="status-tag status-scheduled">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                            Scheduled
                                        </span>
                                    <?php else: ?>
                                        <span class="status-tag status-unscheduled">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                            Unscheduled
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($course['session_id']): ?>
                                        <button class="btn-action" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= htmlspecialchars(addslashes($course['course_name'])) ?>', <?= $course['student_count'] ?>, <?= $course['session_id'] ?>, '<?= $course['exam_date'] ?>', '<?= $course['start_time'] ?>', '<?= $course['end_time'] ?>', <?= $course['exam_hall_id'] ?>)">Edit</button>
                                    <?php else: ?>
                                        <button class="btn-action primary" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= htmlspecialchars(addslashes($course['course_name'])) ?>', <?= $course['student_count'] ?>, null, null, null, null, null)">Schedule</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- TAB 2: CALENDAR (16.png / 17.png) -->
            <div id="calendarTab" class="tab-content">
                <div id="examCalendar" style="min-height: 600px;"></div>
            </div>

            <!-- TAB 3: EXAM HALLS (18.png) -->
            <div id="hallsTab" class="tab-content">
                <div class="halls-display-grid">
                    <?php foreach ($all_exam_halls as $hall): ?>
                        <div class="hall-display-card">
                            <div class="hall-header">
                                <div class="hall-icon">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                                </div>
                                <div class="hall-title"><?= htmlspecialchars($hall['location']) ?></div>
                            </div>
                            
                            <div class="hall-stats-grid">
                                <div class="hall-stat-box">
                                    <span class="stat-label">Capacity</span>
                                    <span class="stat-value"><?= $hall['capacity'] ?> <span style="font-size:0.85rem; color:#6b7280; font-weight:500;">seats</span></span>
                                </div>
                                <div class="hall-stat-box">
                                    <span class="stat-label">Layout Grid</span>
                                    <span class="stat-value"><?= $hall['layout_rows'] ?> <span style="font-size:0.85rem; color:#6b7280; font-weight:500;">x</span> <?= $hall['layout_cols'] ?></span>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ================= SCHEDULING MODAL ================= -->
            <div id="scheduleModal" class="modal-overlay hidden">
                <div class="modal-container">
                    
                    <!-- Header -->
                    <div class="modal-header">
                        <h2>Schedule Exam</h2>
                        <div class="modal-subtitle">
                            <span id="modalCourseCode" style="color: #2563eb; font-weight: 600;">BIT34103</span> • 
                            <span id="modalCourseName">Mobile Application Development</span> • 
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                            <span id="modalStudentCount">90</span> students
                        </div>
                    </div>

                    <!-- Stepper -->
                    <div class="stepper">
                        <div class="step active" id="stepIndicator1">
                            <div class="step-circle">1</div> <span>Details & Hall</span>
                        </div>
                        <div class="step-line"></div>
                        <div class="step" id="stepIndicator2">
                            <div class="step-circle">2</div> <span>Seat Map</span>
                        </div>
                        <div class="step-line"></div>
                        <div class="step" id="stepIndicator3">
                            <div class="step-circle">3</div> <span>Confirm</span>
                        </div>
                    </div>

                    <!-- STEP 1: Details & Hall -->
                    <div id="step1" class="step-content active">
                        <div class="form-grid">
                            <div class="form-group">
                                <label><svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg> Date</label>
                                <input type="date" id="examDate" class="form-input">
                            </div>
                            <div class="form-group">
                                <label><svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg> Start Time</label>
                                <input type="time" id="examStartTime" class="form-input">
                            </div>
                            <div class="form-group">
                                <label><svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg> End Time</label>
                                <input type="time" id="examEndTime" class="form-input">
                            </div>
                        </div>
                        
                        <label style="font-weight: 600; color: #111827; margin: 1.5rem 0 1rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <svg fill="currentColor" viewBox="0 0 20 20" width="18" height="18"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
                            Select Exam Hall
                        </label>
                        
                        <div class="hall-grid" id="hallGridList">
                            <!-- JS will populate hall cards here based on capacity -->
                        </div>
                    </div>

                    <!-- STEP 2: Seat Map -->
                    <div id="step2" class="step-content">
                        
                        <!-- NEW: Grid Dimension Editor -->
                        <!-- NEW: Grid Dimension & Capacity Editor -->
                        <div style="display: flex; gap: 1.5rem; margin-bottom: 1.5rem; align-items: center; background: #f9fafb; padding: 1rem; border-radius: 0.75rem; border: 1px solid #e5e7eb; flex-wrap: wrap;">
                            <label style="font-weight: 600; font-size: 0.95rem; color: #111827;">Hall Layout:</label>
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <span style="font-size: 0.85rem; color: #4b5563; font-weight: 500;">Capacity</span>
                                <input type="number" id="editHallCapacity" min="1" class="form-input" style="width: 80px; padding: 0.4rem;">
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <span style="font-size: 0.85rem; color: #4b5563; font-weight: 500;">Rows</span>
                                <input type="number" id="editGridRows" min="1" max="100" class="form-input" style="width: 80px; padding: 0.4rem;">
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <span style="font-size: 0.85rem; color: #4b5563; font-weight: 500;">Columns</span>
                                <input type="number" id="editGridCols" min="1" max="100" class="form-input" style="width: 80px; padding: 0.4rem;">
                            </div>
                            <button class="btn-action primary" onclick="applyNewGridDimensions()">Update Layout</button>
                        </div>

                        <div class="seat-map-layout">
                            <div class="seat-map-main">
                                <div class="seat-legend">
                                    <div class="legend-item"><div class="seat-box seat-assigned"></div> Assigned</div>
                                    <div class="legend-item"><div class="seat-box seat-available"></div> Available</div>
                                    <div class="legend-item"><div class="seat-box seat-selected"></div> Selected</div>
                                </div>
                                <div class="lecturer-desk">Lecturer Desk</div>
                                
                                <div id="seatGrid" class="seat-grid">
                                    <!-- JS will inject the interactive grid here -->
                                </div>
                            </div>
                            
                            <div class="seat-sidebar">
                                <h3 id="sideSeatNumber">Seat --</h3>
                                <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Name:</p>
                                <p id="sideStudentName" style="color: #111827; font-weight: 500;">-</p>
                                
                                <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Matric Number:</p>
                                <p id="sideStudentMatric" style="color: #111827; font-weight: 500;">-</p>
                                
                                <!-- Dynamic Action Area -->
                                <div id="sidebarActionButtons" class="hidden" style="margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid #e5e7eb;">
                                    
                                    <!-- NEW: Change Student Button -->
                                    <button id="btnChangeStudent" class="btn-side btn-side-outline" onclick="clearSelectedSeat()">Change Student</button>
                                    
                                    <!-- Clear Seat Button -->
                                    <button id="btnClearSeat" class="btn-side btn-side-danger" onclick="clearSelectedSeat()">Clear Seat</button>
                                    
                                    <!-- Assign Seat Controls -->
                                    <div id="assignControls" class="hidden">
                                        <select id="unassignedSelect" class="form-input" style="margin-bottom: 0.5rem; font-size: 0.85rem; padding: 0.4rem;"></select>
                                        <button id="btnAssignSeat" class="btn-side btn-side-outline" onclick="assignSelectedSeat()">Assign Student</button>
                                    </div>
                                </div>

                                <!-- Validation Warning -->
                                <div id="unassignedWarning" class="hidden" style="margin-top: 1rem; padding: 0.75rem; background: #fef2f2; border: 1px solid #fecaca; border-radius: 0.5rem; color: #dc2626; font-size: 0.85rem; font-weight: 600; display: flex; align-items: flex-start; gap: 0.5rem;">
                                    <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16" style="margin-top: 0.1rem; flex-shrink: 0;"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
                                    <span><span id="unassignedCount">0</span> student(s) unassigned!</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- STEP 3: Confirm -->
                    <div id="step3" class="step-content text-center">
                        <div style="display: flex; justify-content: center; margin-bottom: 1rem;">
                            <div style="background: #22c55e; color: white; width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="40" height="40"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg>
                            </div>
                        </div>
                        <h2 style="font-size: 1.5rem; margin-bottom: 0.5rem; color: #111827;">Ready to Schedule</h2>
                        <p style="color: #6b7280; margin-bottom: 2rem;">Please review the details below before confirming</p>
                        
                        <div style="background: #f9fafb; padding: 1.5rem; border-radius: 0.75rem; text-align: left; display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Course</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summaryCourse">-</div>
                            </div>
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Students</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summaryStudents">-</div>
                            </div>
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Date</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summaryDate">-</div>
                            </div>
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Time</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summaryTime">-</div>
                            </div>
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Hall</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summaryHall">-</div>
                            </div>
                            <div>
                                <span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Seats</span>
                                <div style="color: #4b5563; margin-top: 0.25rem;" id="summarySeats">-</div>
                            </div>
                        </div>
                    </div>

                    <!-- Footer Controls -->
                    <div class="modal-footer">
                        <!-- FIX: Added ID and changed onclick to handle both Back and Cancel -->
                        <button class="btn-cancel" id="modalBackBtn" onclick="prevOrCancelStep()">Cancel</button>
                        <button class="btn-continue" id="modalNextBtn" onclick="nextStep()">Continue &rarr;</button>
                    </div>
                </div>
            </div>

        </main>
    </div>

    <script>
        // ================= CALENDAR LOGIC =================
        let calendar;

        document.addEventListener('DOMContentLoaded', function() {
            const calendarEl = document.getElementById('examCalendar');
            
            calendar = new FullCalendar.Calendar(calendarEl, {
                initialView: 'dayGridMonth',
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: '' // We use our custom external toggle buttons
                },
                events: <?php echo $calendar_events_json; ?>,
                height: 'auto',
                
                // NEW: Inject interactive month/year picker into the title
                datesSet: function(info) {
                    let titleEl = document.querySelector('.fc-toolbar-title');
                    if (titleEl) {
                        let d = calendar.getDate();
                        let month = String(d.getMonth() + 1).padStart(2, '0');
                        let year = d.getFullYear();
                        
                        // Creates a clickable, native dropdown disguised as text
                        titleEl.innerHTML = `
                            <input type="month" 
                                   value="${year}-${month}" 
                                   onchange="calendar.gotoDate(this.value)" 
                                   style="border: none; font-size: 1.25rem; font-weight: 700; color: #111827; background: transparent; cursor: pointer; outline: none; text-align: center; font-family: inherit;">
                        `;
                    }
                },
                
                // Update rendering to include the new time format
                eventContent: function(arg) {
                    const props = arg.event.extendedProps;
                    const timeString = formatCalTime(arg.event.start) + '-' + formatCalTime(arg.event.end);
                    
                    if (arg.view.type === 'listMonth') {
                        // Card Layout (17.png)
                        const html = `
                            <div style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                                <div>
                                    <strong style="font-size: 1.05rem; color: #111827;">${props.course_code} ${props.course_name}</strong>
                                    <div style="color: #6b7280; font-size: 0.85rem; margin-top: 0.25rem; display: flex; align-items: center; gap: 0.25rem;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        ${timeString}
                                    </div>
                                </div>
                                <div style="font-weight: 600; color: #374151; display: flex; align-items: center; gap: 0.25rem; background: #f3f4f6; padding: 0.4rem 0.8rem; border-radius: 99px;">
                                    <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
                                    ${props.hall}
                                </div>
                            </div>
                        `;
                        return { html: html };
                    } else {
                        // Grid Layout (16.png)
                        const html = `
                            <div style="font-size: 0.8rem; display: flex; flex-direction: column; gap: 2px;">
                                <strong style="color: #111827;">${props.course_code}</strong>
                                <span style="font-weight: 600; color: #2563eb;">${timeString}</span>
                                <span style="font-weight: 500; color: #4b5563;">${props.hall}</span>
                            </div>
                        `;
                        return { html: html };
                    }
                }
            });
            calendar.render();
        });
    </script>
</body>
</html>