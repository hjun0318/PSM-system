<?php
    require_once "db.php";
    include "auth.php";

    $sem_query = "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_result = mysqli_query($conn, $sem_query);
    $active_sem = mysqli_fetch_assoc($sem_result);
    $active_sem_id = $active_sem ? $active_sem['semester_id'] : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    $query = "
        SELECT 
            c.course_code, 
            c.course_name,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count,
            (SELECT GROUP_CONCAT(section_code ORDER BY section_code ASC SEPARATOR ', ') FROM course_section WHERE course_code = c.course_code AND semester_id = '$active_sem_id') as sections,
            es.session_id,
            es.exam_date,
            es.start_time,
            es.end_time,
            es.status,
            es.exam_hall_id,
            eh.location as hall_name
        FROM course c
        JOIN course_section cs ON c.course_code = cs.course_code
        LEFT JOIN exam_session es ON c.course_code = es.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        WHERE cs.semester_id = '$active_sem_id'
        GROUP BY c.course_code
        ORDER BY c.course_code ASC
    ";
    
    $result = mysqli_query($conn, $query);
    $courses = [];
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $invigilators = [];
            if ($row['session_id']) {
                // NEW: JOIN users table to grab the real name of pre-assigned invigilators
                $inv_q = mysqli_query($conn, "
                    SELECT i.invigilator_id, u.name, si.role 
                    FROM session_invigilator si 
                    JOIN invigilator i ON si.invigilator_id = i.invigilator_id 
                    JOIN users u ON i.user_id = u.user_id 
                    WHERE si.session_id = " . $row['session_id']
                );
                if ($inv_q) {
                    while($i = mysqli_fetch_assoc($inv_q)) {
                        $invigilators[] = $i;
                    }
                }
            }
            $row['invigilators_json'] = json_encode($invigilators);
            $courses[] = $row;
        }
    }

    $calendar_events = [];
    foreach ($courses as $c) {
        if (!empty($c['session_id'])) {
            $calendar_events[] = [
                'id' => $c['session_id'],
                'title' => $c['course_code'],
                'start' => $c['exam_date'] . 'T' . $c['start_time'],
                'end' => $c['exam_date'] . 'T' . $c['end_time'],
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

    $halls_query = "
        SELECT 
            eh.exam_hall_id, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols,
            es.session_id, es.exam_date, es.start_time, es.end_time, es.status,
            c.course_code, c.course_name,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as enrolled_students
        FROM exam_hall eh
        LEFT JOIN exam_session es ON eh.exam_hall_id = es.exam_hall_id AND LOWER(es.status) NOT IN ('ended', 'completed')
        LEFT JOIN course c ON es.course_code = c.course_code
        ORDER BY eh.location ASC, es.exam_date ASC, es.start_time ASC
    ";
    
    $halls_result = mysqli_query($conn, $halls_query);
    $grouped_halls = [];
    if ($halls_result) {
        while ($row = mysqli_fetch_assoc($halls_result)) {
            $hid = $row['exam_hall_id'];
            if (!isset($grouped_halls[$hid])) {
                $grouped_halls[$hid] = [
                    'exam_hall_id' => $row['exam_hall_id'],
                    'location' => $row['location'],
                    'capacity' => $row['capacity'],
                    'layout_rows' => $row['layout_rows'],
                    'layout_cols' => $row['layout_cols'],
                    'sessions' => []
                ];
            }
            if ($row['session_id']) {
                $grouped_halls[$hid]['sessions'][] = $row;
            }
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
    <link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.css" rel="stylesheet" />
    <script src="js/sidebar.js"></script>
    <script src="js/exam-scheduling.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.11/index.global.min.js"></script>
    <style>
        .offered-course-card { border: 1px solid #e5e7eb; border-radius: 0.75rem; overflow: hidden; }
        .section-list { list-style: none; padding: 0; margin: 0; }
        .section-item { display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; border-bottom: 1px solid #f3f4f6; }
        .section-item:last-child { border-bottom: none; }
        .add-section-row { padding: 1rem 1.5rem; background: #ffffff; text-align: center; }
        
        .btn-icon { padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; transition: opacity 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-edit { color: #2563eb; background: #eff6ff; }
        .btn-edit:hover { background: #dbeafe; }
        .btn-delete { color: #dc2626; background: #fef2f2; }
        .btn-delete:hover { background: #fee2e2; }
    </style>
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
            <?php if (isset($_GET['status'])): ?>
                <?php 
                    $msg = '';
                    if ($_GET['status'] == 'deleted') $msg = "Exam session successfully deleted.";
                    if ($_GET['status'] == 'created') $msg = "Exam session successfully scheduled.";
                    if ($_GET['status'] == 'updated') $msg = "Exam session successfully updated.";
                ?>
                <?php if ($msg): ?>
                    <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; font-weight: 600; display: flex; align-items: center; gap: 0.5rem;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                        <?= $msg ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            
            <div class="nav-pills">
                <button class="pill-btn" onclick="switchTab('coursesTab', this)">Courses</button>
                <button class="pill-btn" onclick="switchTab('calendarTab', this)">Calendar</button>
                <button class="pill-btn" onclick="switchTab('hallsTab', this)">Exam Halls</button>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; flex-wrap: wrap; gap: 1rem;">
                <div class="search-wrapper" style="margin-bottom: 0;">
                    <svg fill="none" stroke="#6b7280" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="globalSearch" placeholder="Search courses or halls...">
                </div>
                
                <div id="calendarViewToggles" style="display: none; background: #ffffff; border: 1px solid #d1d5db; border-radius: 0.5rem; overflow: hidden;">
                    <button class="cal-toggle-btn active" id="btnGrid" onclick="changeCalView('dayGridMonth', this)" style="border-right: 1px solid #d1d5db;">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </button>
                    <button class="cal-toggle-btn" id="btnList" onclick="changeCalView('listMonth', this)">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path></svg>
                    </button>
                </div>
            </div>

            <!-- TAB 1: COURSES -->
            <div id="coursesTab" class="tab-content">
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
                        <?php foreach ($courses as $course): 
                            $academic_str = $academic_context_str . " | Sec " . ($course['sections'] ?: "None");
                            $encoded_name = htmlspecialchars(addslashes($course['course_name']), ENT_QUOTES);
                            $encoded_inv = htmlspecialchars($course['invigilators_json'], ENT_QUOTES);
                        ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($course['course_code']) ?></strong><br>
                                    <span style="color: #4b5563; font-size: 0.85rem; display: block; margin-bottom: 0.2rem;"><?= htmlspecialchars($course['course_name']) ?></span>
                                    <span style="color: #2563eb; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;"><?= $academic_str ?></span>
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
                                        <div style="display: flex; gap: 0.5rem; align-items: center;">
                                            <!-- Existing Edit Button -->
                                            <button type="button" class="btn-action" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= $encoded_name ?>', <?= $course['student_count'] ?>, <?= $course['session_id'] ?>, '<?= $course['exam_date'] ?>', '<?= $course['start_time'] ?>', '<?= $course['end_time'] ?>', <?= $course['exam_hall_id'] ?>, '<?= $academic_str ?>', '<?= $encoded_inv ?>')">Edit</button>
                                            
                                            <!-- NEW Delete Button -->
                                            <a href="delete-exam.php?id=<?= $course['session_id'] ?>" 
                                            class="btn-action" 
                                            style="background-color: #fef2f2; color: #dc2626; border: 1px solid #fecaca; text-decoration: none; display: inline-flex; align-items: center; justify-content: center;" 
                                            onclick="return confirm('Are you sure you want to permanently delete this scheduled exam session? All seat assignments and attendance data will be lost.');">
                                            Delete
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <button type="button" class="btn-action primary" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= $encoded_name ?>', <?= $course['student_count'] ?>, null, null, null, null, null, '<?= $academic_str ?>', '[]')">Schedule</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- TAB 2: CALENDAR -->
            <div id="calendarTab" class="tab-content">
                <div id="examCalendar" style="min-height: 600px;"></div>
            </div>

            <!-- TAB 3: EXAM HALLS -->
            <div id="hallsTab" class="tab-content">
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1rem;">
                    <button class="btn-continue" onclick="openHallModal('add')">+ Add New Hall</button>
                </div>
                <div class="halls-display-grid">
                    <?php foreach ($grouped_halls as $hall): 
                        $has_exams = count($hall['sessions']) > 0;
                        $lock_status = $has_exams ? 'true' : 'false';
                    ?>
                        <div class="hall-display-card">
                            <div class="hall-header-flex">
                                <div style="display: flex; align-items: center; gap: 0.5rem;">
                                    <svg fill="currentColor" viewBox="0 0 20 20" width="24" height="24"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
                                    <h3 class="hall-title-main"><?= htmlspecialchars($hall['location']) ?></h3>
                                </div>
                                <span class="capacity-pill"><?= $hall['capacity'] ?> seats</span>
                            </div>

                            <p class="scheduled-label">Scheduled Exams</p>
                            
                            <div class="scheduled-exams-container">
                                <?php if ($has_exams): ?>
                                    <?php foreach ($hall['sessions'] as $session): 
                                        $start_format = str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($session['start_time'])));
                                        $end_format = str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($session['end_time'])));
                                    ?>
                                        <div class="session-inner-card">
                                            <div class="session-course-title"><?= htmlspecialchars($session['course_code'] . ' ' . $session['course_name']) ?></div>
                                            <div class="session-detail-row">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                                <?= date('j F Y', strtotime($session['exam_date'])) ?>
                                            </div>
                                            <div class="session-detail-row">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                <?= $start_format ?>-<?= $end_format ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="session-inner-card" style="background: transparent; border: 1px dashed #d1d5db; text-align: center; color: #6b7280; padding: 1.5rem;">
                                        No upcoming exams scheduled. Layout is unlocked.
                                    </div>
                                <?php endif; ?>

                                <div style="display: flex; gap: 0.5rem; margin-top: auto;">
                                    <button type="button" class="btn-edit-hall" style="flex: 1; padding: 0.6rem; font-size: 0.85rem;" 
                                        onclick="openHallModal('edit_info', <?= $hall['exam_hall_id'] ?>, '<?= htmlspecialchars(addslashes($hall['location']), ENT_QUOTES) ?>', <?= $hall['capacity'] ?>, <?= $hall['layout_rows'] ?>, <?= $hall['layout_cols'] ?>)">
                                        Edit Info
                                    </button>
                                    <button type="button" class="btn-edit-hall <?= $has_exams ? 'locked' : '' ?>" style="flex: 1; padding: 0.6rem; font-size: 0.85rem;" 
                                        onclick="openHallEditor(<?= $hall['exam_hall_id'] ?>, <?= $lock_status ?>, '<?= htmlspecialchars(addslashes($hall['location']), ENT_QUOTES) ?>', <?= $hall['capacity'] ?>, <?= $hall['layout_rows'] ?>, <?= $hall['layout_cols'] ?>)">
                                        <?= $has_exams ? 'Grid Locked' : 'Edit Grid' ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ================= SCHEDULING MODAL ================= -->
            <div id="scheduleModal" class="modal-overlay hidden">
                <div class="modal-container">
                    
                    <div class="modal-header">
                        <h2>Schedule Exam</h2>
                        <div class="modal-subtitle">
                            <span id="modalCourseCode" style="color: #2563eb; font-weight: 600;"></span> • 
                            <span id="modalCourseName"></span> • 
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                            <span id="modalStudentCount"></span> students •
                            <span id="modalAcademicContext" style="font-weight: 600;"></span>
                        </div>
                    </div>

                    <div class="stepper">
                        <div class="step active" id="stepIndicator1">
                            <div class="step-circle">1</div> <span>Details & Staff</span>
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

                    <!-- STEP 1: Details, Hall & Invigilators -->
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

                        <!-- NEW: Invigilators Dropdown Module -->
                        <label style="font-weight: 600; color: #111827; margin: 2rem 0 1rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                            Assign Invigilators
                        </label>
                        <div class="offered-course-card" style="margin-bottom: 0.5rem; background: #ffffff;">
                            <ul class="section-list" id="invigilatorList">
                                <!-- JS Populated -->
                            </ul>
                            <div class="add-section-row" style="background: #f8fafc; display: flex; gap: 0.5rem; align-items: center;">
                                <select id="invigilatorSelect" class="form-input" style="flex: 1; padding: 0.5rem; font-size: 0.9rem;">
                                    <option value="">-- Select Hall First --</option>
                                </select>
                                <select id="invigilatorRole" class="form-input" style="width: 130px; padding: 0.5rem; font-size: 0.9rem;">
                                    <option value="Assistant">Assistant</option>
                                    <option value="Chief">Chief</option>
                                </select>
                                <button type="button" class="btn-continue" style="padding: 0.5rem 1.25rem; font-size: 0.9rem; border-radius: 0.5rem;" onclick="addInvigilatorFromUI()">Add</button>
                            </div>
                        </div>
                    </div>

                    <!-- STEP 2: Seat Map -->
                    <div id="step2" class="step-content">
                        <!-- Seat map untouched -->
                        <div class="seat-map-layout">
                            <div class="seat-map-main">
                                <div class="seat-legend">
                                    <div class="legend-item"><div class="seat-box seat-assigned"></div> Assigned</div>
                                    <div class="legend-item"><div class="seat-box seat-available"></div> Available</div>
                                    <div class="legend-item"><div class="seat-box seat-selected"></div> Selected</div>
                                    <div class="legend-item"><div class="seat-box seat-blocked"></div> Taken (Other Exam)</div>
                                </div>
                                <div class="lecturer-desk">Lecturer Desk</div>
                                <div id="seatGrid" class="seat-grid"></div>
                            </div>
                            
                            <div class="seat-sidebar">
                                <h3 id="sideSeatNumber">Seat --</h3>
                                <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Name:</p>
                                <p id="sideStudentName" style="color: #111827; font-weight: 500;">-</p>
                                
                                <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Matric Number:</p>
                                <p id="sideStudentMatric" style="color: #111827; font-weight: 500;">-</p>
                                
                                <div id="sidebarActionButtons" class="hidden" style="margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid #e5e7eb;">
                                    <button id="btnChangeStudent" class="btn-side btn-side-outline" onclick="clearSelectedSeat()">Change Student</button>
                                    <button id="btnClearSeat" class="btn-side btn-side-danger" onclick="clearSelectedSeat()">Clear Seat</button>
                                    
                                    <div id="assignControls" class="hidden">
                                        <select id="unassignedSelect" class="form-input" style="margin-bottom: 0.5rem; font-size: 0.85rem; padding: 0.4rem;"></select>
                                        <button id="btnAssignSeat" class="btn-side btn-side-outline" onclick="assignSelectedSeat()">Assign Student</button>
                                    </div>
                                </div>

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
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Course</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryCourse">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Students</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryStudents">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Date</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryDate">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Time</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryTime">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Hall</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryHall">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Seats</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summarySeats">-</div></div>
                            <div style="grid-column: 1 / -1;"><span style="font-weight: 600; font-size: 0.9rem; color: #111827;">Staff</span><div style="color: #4b5563; margin-top: 0.25rem;" id="summaryInvigilators">-</div></div>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button class="btn-cancel" id="modalBackBtn" onclick="prevOrCancelStep()">Cancel</button>
                        <button class="btn-continue" id="modalNextBtn" onclick="nextStep()">Continue &rarr;</button>
                    </div>
                </div>
            </div>

                <!-- ================= HALL MANAGEMENT MODAL ================= -->
            <div id="hallModal" class="modal-overlay hidden">
                <div class="modal-container" style="max-width: 650px;">
                    <div class="modal-header">
                        <h2 id="hallModalTitle">Manage Exam Hall</h2>
                    </div>
                    <div class="step-content active" style="padding: 1.5rem; display: block; max-height: 75vh; overflow-y: auto;">
                        <input type="hidden" id="hallIdInput">
                        <input type="hidden" id="hallModeInput">

                        <!-- SECTION 1: Basic Info -->
                        <div id="hallInfoSection">
                            <div class="form-group" style="margin-bottom: 1rem;">
                                <label>Hall Name / Location</label>
                                <input type="text" id="hallLocation" class="form-input" placeholder="e.g. DSI">
                            </div>
                            <div class="form-group" style="margin-bottom: 1rem;">
                                <label>Total Capacity</label>
                                <input type="number" id="hallCapacity" class="form-input" placeholder="e.g. 200" onkeyup="generateGridPreview()" onchange="generateGridPreview()">
                            </div>
                        </div>

                        <!-- SECTION 2: Grid Layout & Preview -->
                        <div id="hallLayoutSection">
                            <div style="background: #fffbeb; border: 1px solid #fde68a; padding: 0.75rem; border-radius: 0.5rem; margin-bottom: 1.5rem; font-size: 0.85rem; color: #92400e; display: flex; gap: 0.5rem; align-items: flex-start;">
                                <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16" style="margin-top: 2px;"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
                                Changing grid dimensions will immediately affect how future seating arrangements are mapped.
                            </div>
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.5rem;">
                                <div class="form-group">
                                    <label>Grid Rows</label>
                                    <input type="number" id="hallRows" class="form-input" onkeyup="generateGridPreview()" onchange="generateGridPreview()">
                                </div>
                                <div class="form-group">
                                    <label>Grid Columns</label>
                                    <input type="number" id="hallCols" class="form-input" onkeyup="generateGridPreview()" onchange="generateGridPreview()">
                                </div>
                            </div>

                            <!-- LIVE PREVIEW AREA -->
                            <div style="background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 1.5rem; text-align: center; overflow-x: auto;">
                                <h4 style="margin: 0 0 1rem 0; font-size: 0.9rem; color: #4b5563;">Layout Preview</h4>
                                <div id="miniGridPreview" class="seat-grid" style="justify-content: center; margin: 0 auto;">
                                    <!-- JS will dynamically inject the visual seats here -->
                                </div>
                            </div>
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn-cancel" onclick="closeHallModal()">Cancel</button>
                        <button type="button" class="btn-continue success" onclick="saveHall()">Save Changes</button>
                    </div>
                </div>
            </div>

        </main>
    </div>
    
    <script>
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

        // ================= INITIALIZATION =================
        document.addEventListener('DOMContentLoaded', function () {
            // ================= TAB MEMORY =================
            const savedTab = localStorage.getItem('activeExamTab') || 'coursesTab';
            const tabButton = document.querySelector(
                `.pill-btn[onclick*="'${savedTab}'"]`
            );

            if (tabButton && document.getElementById(savedTab)) {
                switchTab(savedTab, tabButton);
            } else {
                // If saved tab doesn't exist, fall back to Courses
                const coursesButton = document.querySelector(
                    `.pill-btn[onclick*="'coursesTab'"]`
                );

                if (coursesButton) {
                    switchTab('coursesTab', coursesButton);
                }
            }

            // ================= MODAL LISTENERS =================
            const examDate = document.getElementById('examDate');
            const examStart = document.getElementById('examStartTime');
            const examEnd = document.getElementById('examEndTime');

            if (examDate) {
                examDate.addEventListener('change', fetchAvailableHalls);
            }
            if (examStart) {
                examStart.addEventListener('change', fetchAvailableHalls);
            }
            if (examEnd) {
                examEnd.addEventListener('change', fetchAvailableHalls);
            }

            // ================= GLOBAL SEARCH =================
            const searchInput = document.getElementById('globalSearch');

            if (searchInput) {
                searchInput.addEventListener('input', function (e) {

                    const searchTerm = e.target.value.toLowerCase();

                    document.querySelectorAll('#coursesTab tbody tr').forEach(row => {
                        row.style.display =
                            row.innerText.toLowerCase().includes(searchTerm)
                                ? ''
                                : 'none';
                    });

                    document.querySelectorAll('.hall-display-card').forEach(card => {
                        card.style.display =
                            card.innerText.toLowerCase().includes(searchTerm)
                                ? ''
                                : 'none';
                    });
                });
            }
        });


        function switchTab(tabId, btnElement) {
            // Remove active from ALL tabs
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });

            // Remove active from ALL buttons
            document.querySelectorAll('.pill-btn').forEach(btn => {
                btn.classList.remove('active');
            });

            // Activate selected tab
            const selectedTab = document.getElementById(tabId);
            if (selectedTab) {
                selectedTab.classList.add('active');
            }
            // Activate selected button
            if (btnElement) {
                btnElement.classList.add('active');
            }

            // SAVE MEMORY
            localStorage.setItem('activeExamTab', tabId);

            // Calendar-specific logic
            const toggles = document.getElementById('calendarViewToggles');

            if (tabId === 'calendarTab') {
                if (toggles) {
                    toggles.style.display = 'flex';
                }

                setTimeout(() => {
                    if (typeof calendar !== 'undefined' && calendar) {
                        calendar.updateSize();
                    }
                }, 50);

            } else {
                if (toggles) {
                    toggles.style.display = 'none';
                }
            }
        }
    </script>
</body>
</html>