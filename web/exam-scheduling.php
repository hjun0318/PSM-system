<?php
    require_once "db.php";
    include "auth.php";

    $all_semesters = [];
    $sem_all_res = mysqli_query($conn, "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC");
    if ($sem_all_res) {
        while ($sr = mysqli_fetch_assoc($sem_all_res)) {
            $all_semesters[] = $sr;
        }
    }
    $requested_sem_id = isset($_GET['sem_id']) ? intval($_GET['sem_id']) : 0;
    $active_sem = null;
    foreach ($all_semesters as $sr) {
        if ($requested_sem_id > 0 && intval($sr['semester_id']) === $requested_sem_id) {
            $active_sem = $sr;
            break;
        }
    }
    if (!$active_sem && count($all_semesters) > 0) {
        $active_sem = $all_semesters[0];
    }
    $active_sem_id = $active_sem ? intval($active_sem['semester_id']) : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    $query = "
        SELECT 
            c.course_code, 
            c.course_name,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count,
            (SELECT COUNT(*) FROM exam_seat esat WHERE esat.session_id = es.session_id) as allocated_seats,
            (SELECT GROUP_CONCAT(section_code ORDER BY section_code ASC SEPARATOR ', ') FROM course_section WHERE course_code = c.course_code AND semester_id = '$active_sem_id') as sections,
            es.session_id,
            hs.exam_date,
            hs.start_time,
            es.end_time,
            es.status,
            hs.exam_hall_id,
            eh.location as hall_name
        FROM course c
        JOIN course_section cs ON c.course_code = cs.course_code
        LEFT JOIN exam_session es ON c.course_code = es.course_code
        LEFT JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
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
                // NEW: JOIN users table to grab the real name of pre-assigned invigilators (Chief -> Assistant Chief -> Invigilator)
                $inv_q = mysqli_query($conn, "
                    SELECT i.invigilator_id, u.name, si.role 
                    FROM session_invigilator si 
                    JOIN invigilator i ON si.invigilator_id = i.invigilator_id 
                    JOIN users u ON i.user_id = u.user_id 
                    WHERE si.session_id = " . intval($row['session_id']) . "
                    ORDER BY CASE WHEN LOWER(COALESCE(si.role, '')) = 'chief' THEN 0 WHEN LOWER(COALESCE(si.role, '')) = 'assistant chief' THEN 1 ELSE 2 END, u.name ASC
                ");
                if ($inv_q) {
                    while($i = mysqli_fetch_assoc($inv_q)) {
                        $invigilators[] = $i;
                    }
                }
            }
            $row['invigilators_json'] = json_encode($invigilators);
            $row['invigilators'] = $invigilators;
            $courses[] = $row;
        }
    }

    $today_date = date('Y-m-d');
    $current_time = date('H:i:s');
    $calendar_events = [];
    foreach ($courses as $c) {
        if (!empty($c['session_id'])) {
            $c_st = strtolower($c['status'] ?? '');
            $is_c_completed = in_array($c_st, ['ended', 'completed']) || ($c['exam_date'] < $today_date) || ($c['exam_date'] === $today_date && !empty($c['end_time']) && $c['end_time'] < $current_time);

            $inv_names = array_map(function($inv) { return $inv['name'] ?? ''; }, $c['invigilators'] ?? []);
            $calendar_events[] = [
                'id' => $c['session_id'],
                'title' => $c['course_code'],
                'start' => $c['exam_date'] . 'T' . $c['start_time'],
                'end' => $c['exam_date'] . 'T' . $c['end_time'],
                'backgroundColor' => $is_c_completed ? '#f3f4f6' : '#eff6ff', 
                'borderColor' => $is_c_completed ? '#e5e7eb' : '#bfdbfe',
                'textColor' => $is_c_completed ? '#6b7280' : '#1e3a8a',
                'extendedProps' => [
                    'course_code' => $c['course_code'],
                    'course_name' => $c['course_name'],
                    'hall' => $c['hall_name'],
                    'invigilators' => implode(' ', $inv_names),
                    'is_completed' => $is_c_completed ? 1 : 0
                ]
            ];
        }
    }
    $calendar_events_json = json_encode($calendar_events);

    ensure_exam_hall_layout_grid_column($conn);
    $halls_query = "
        SELECT 
            eh.exam_hall_id, eh.location, eh.capacity, eh.layout_rows, eh.layout_cols, eh.layout_grid,
            es.session_id, hs.exam_date, hs.start_time, es.end_time, es.status,
            c.course_code, c.course_name,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as enrolled_students,
            (SELECT GROUP_CONCAT(CONCAT(u.name, '|||', COALESCE(si.role, 'Invigilator')) ORDER BY CASE WHEN LOWER(COALESCE(si.role, '')) = 'chief' THEN 0 WHEN LOWER(COALESCE(si.role, '')) = 'assistant chief' THEN 1 ELSE 2 END, u.name ASC SEPARATOR ';;') 
             FROM session_invigilator si 
             JOIN invigilator i ON si.invigilator_id = i.invigilator_id 
             JOIN users u ON i.user_id = u.user_id 
             WHERE si.session_id = es.session_id) as invigilator_entries
        FROM exam_hall eh
        LEFT JOIN hall_sitting hs ON eh.exam_hall_id = hs.exam_hall_id
        LEFT JOIN exam_session es ON hs.sitting_id = es.sitting_id
            AND es.course_code IN (SELECT course_code FROM course_section WHERE semester_id = '$active_sem_id')
        LEFT JOIN course c ON es.course_code = c.course_code
        ORDER BY eh.location ASC, hs.exam_date ASC, hs.start_time ASC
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
                    'layout_grid' => $row['layout_grid'] ?? null,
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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Scheduling - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/exam-scheduling.css">
    <script src="js/sidebar.js"></script>
    <script src="js/hall-seat-layouts.js?v=<?= @filemtime(__DIR__ . '/js/hall-seat-layouts.js') ?: time() ?>"></script>
    <script src="js/exam-scheduling.js?v=<?= @filemtime(__DIR__ . '/js/exam-scheduling.js') ?: time() ?>"></script>
    <script src="assets/vendor/fullcalendar.min.js"></script>
    <style>
        .offered-course-card { border: 1px solid var(--psm-border); border-radius: 0.75rem; overflow: hidden; }
        .section-list { list-style: none; padding: 0; margin: 0; }
        .section-item { display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; border-bottom: 1px solid var(--psm-surface-3); }
        .section-item:last-child { border-bottom: none; }
        .add-section-row { padding: 1rem 1.5rem; background: var(--psm-surface); text-align: center; }
        
        .btn-icon { padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; transition: all 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-edit { color: var(--psm-primary); background: var(--psm-primary-soft); }
        .btn-edit:hover { background: var(--psm-primary-ring); transform: scale(1.05); }
        .btn-delete { color: var(--psm-danger); background: var(--psm-danger-soft); }
        .btn-delete:hover { background: var(--psm-danger-border); transform: scale(1.05); }

        /* Enhanced Invigilator Chips */
        .inv-chip-list {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            margin-top: 0.4rem;
            align-items: center;
        }
        .inv-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.18rem 0.55rem;
            border-radius: 9999px;
            font-size: 0.74rem;
            font-weight: 500;
            line-height: 1.3;
            background: var(--psm-surface-2);
            color: var(--psm-text);
            border: 1px solid var(--psm-border);
            max-width: 240px;
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .inv-chip:hover {
            border-color: var(--psm-primary-ring);
        }
        .inv-chip__name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .inv-chip.is-expanded {
            max-width: none;
            border-radius: 0.65rem;
            white-space: normal;
        }
        .inv-chip.is-expanded .inv-chip__name {
            overflow: visible;
            text-overflow: unset;
            white-space: normal;
            word-break: break-word;
        }
        .inv-chip--chief {
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border-color: var(--psm-primary-ring);
            font-weight: 600;
        }
        .inv-chip--asst-chief {
            background: rgba(13, 148, 136, 0.12);
            color: #0f766e;
            border-color: rgba(13, 148, 136, 0.35);
            font-weight: 600;
        }
        .inv-chip--asst-chief .inv-chip__role {
            background: #0d9488;
            color: #ffffff;
        }
        .inv-chip__role {
            font-size: 0.64rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            padding: 0.05rem 0.35rem;
            border-radius: 9999px;
            background: var(--psm-primary);
            color: #ffffff;
            flex-shrink: 0;
        }
        .inv-chip--more {
            cursor: pointer;
            background: var(--psm-surface);
            color: var(--psm-primary);
            border-style: dashed;
            border-color: var(--psm-primary-ring);
            font-weight: 600;
        }
        .inv-chip--more:hover {
            background: var(--psm-primary-soft);
        }
        .inv-hall-block {
            display: flex;
            align-items: flex-start;
            gap: 0.45rem;
            margin-top: 0.35rem;
            padding-top: 0.45rem;
            border-top: 1px dashed var(--psm-border);
        }
        .inv-hall-block svg {
            width: 15px;
            height: 15px;
            color: var(--psm-primary);
            flex-shrink: 0;
            margin-top: 0.22rem;
        }

        /* Mobile Responsive Fixes for Scheduling & Calendar */
        @media (max-width: 768px) {
            .nav-pills { flex-wrap: wrap; gap: 0.45rem; }
            .pill-btn { padding: 0.45rem 0.9rem; font-size: 0.84rem; }
            .psm-search { min-width: 0 !important; max-width: 100% !important; width: 100%; }
            #examCalendar { min-width: 0 !important; min-height: 480px !important; }
            .fc .fc-toolbar { flex-direction: column; gap: 0.5rem; align-items: stretch; }
            .fc .fc-toolbar-chunk { display: flex; justify-content: center; flex-wrap: wrap; gap: 0.25rem; }
            .fc .fc-toolbar-title { font-size: 1.05rem !important; }
            .fc .fc-button { padding: 0.3rem 0.55rem !important; font-size: 0.8rem !important; }
            .modal-content, .modal-box {
                width: 96vw !important;
                max-width: 96vw !important;
                max-height: 92vh !important;
                padding: 1rem !important;
                margin: 0.5rem auto !important;
            }
            .form-row, .time-row, .datetime-grid {
                display: flex !important;
                flex-direction: column !important;
                gap: 0.75rem !important;
            }
            .seat-map-layout {
                display: flex !important;
                flex-direction: column !important;
                gap: 1rem !important;
            }
            .seat-sidebar {
                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;
            }
            .seat-grid-container {
                overflow-x: auto !important;
                -webkit-overflow-scrolling: touch;
            }
            .add-section-row {
                flex-direction: column !important;
                align-items: stretch !important;
            }
            .add-section-row select, .add-section-row button {
                width: 100% !important;
                min-width: 0 !important;
            }
        }

        /* Official UTHM Architectural Seat Map Styles */
        .hall-landmark-stack {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            margin-bottom: 0.6rem;
        }
        .hall-landmark-bar {
            background: #1e293b;
            color: #f8fafc;
            text-align: center;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            padding: 0.35rem 0.75rem;
            border-radius: 0.4rem;
            text-transform: uppercase;
        }
        .hall-landmark-bar--desk {
            background: var(--psm-warning-soft);
            color: var(--psm-warning-text);
            border: 1px solid var(--psm-warning-border);
        }
        .hall-door-strip {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 0.45rem;
            margin: 0.45rem 0;
        }
        .hall-door-pill {
            font-size: 0.68rem;
            font-weight: 700;
            padding: 0.2rem 0.6rem;
            border-radius: 9999px;
            background: var(--psm-surface-2);
            color: var(--psm-text-muted);
            border: 1px dashed var(--psm-border-strong);
        }
        .seat-grid-arch {
            display: grid;
            gap: 3px;
            width: max-content;
            margin: 0 auto;
        }
        .seat-grid-arch .seat {
            min-width: 28px;
            height: 28px;
            font-size: 0.66rem;
            padding: 0;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .seat-cell--aisle {
            width: 18px;
            height: 28px;
            background: transparent;
        }
        .seat-cell--void {
            width: 28px;
            height: 28px;
            background: transparent;
        }
        .seat-cell--non-seat {
            width: 28px;
            height: 28px;
            border-radius: 0.35rem;
            background: var(--psm-surface-3);
            border: 1px dashed var(--psm-border-strong);
            opacity: 0.55;
            user-select: none;
        }
        .seat-editor-cell {
            width: 28px;
            height: 28px;
            border-radius: 0.35rem;
            font-size: 0.65rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            user-select: none;
            transition: transform 0.08s ease, background 0.1s ease;
        }
        .seat-editor-cell:hover { transform: scale(1.08); z-index: 2; }
        .seat-editor-cell--seat {
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border: 1px solid var(--psm-primary-ring);
        }
        .seat-editor-cell--non-seat {
            background: var(--psm-surface-3);
            color: var(--psm-text-subtle);
            border: 1px dashed var(--psm-border-strong);
        }
        .preset-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
            align-items: center;
            margin-bottom: 1rem;
        }
        .preset-btn {
            padding: 0.3rem 0.65rem;
            border-radius: 9999px;
            border: 1px solid var(--psm-border-strong);
            background: var(--psm-surface);
            color: var(--psm-text);
            font-size: 0.76rem;
            font-weight: 600;
            cursor: pointer;
        }
        .preset-btn:hover {
            border-color: var(--psm-primary);
            color: var(--psm-primary);
            background: var(--psm-primary-soft);
        }
        .seat-cell--pillar {
            width: 28px;
            height: 28px;
            border-radius: 9999px;
            background: var(--psm-surface-3);
            border: 2px solid var(--psm-border-strong);
            color: var(--psm-text-muted);
            font-size: 0.62rem;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .seat-cell--room {
            width: 28px;
            height: 28px;
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            color: var(--psm-text-muted);
            font-size: 0.55rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            white-space: nowrap;
            overflow: visible;
            z-index: 1;
        }
        @keyframes schedSeatPulse {
            0%, 100% { box-shadow: 0 0 0 3px #f59e0b, 0 0 12px rgba(245, 158, 11, 0.85); transform: scale(1.12); }
            50% { box-shadow: 0 0 0 5px #fbbf24, 0 0 18px rgba(245, 158, 11, 0.95); transform: scale(1.18); }
        }
        .seat.seat-search-match {
            position: relative;
            z-index: 8;
            border: 2px solid #d97706 !important;
            animation: schedSeatPulse 1.1s ease-in-out infinite;
        }
        .seat.seat-search-dim {
            opacity: 0.3;
        }
        .seat.seat-move-source {
            box-shadow: 0 0 0 3px #10b981, 0 0 14px rgba(16, 185, 129, 0.75) !important;
            transform: scale(1.12);
            z-index: 9;
        }
        .seat.seat-drag-over {
            box-shadow: 0 0 0 3px var(--psm-primary) !important;
            transform: scale(1.1);
        }

        /* ---- Large hall seat map (e.g. F2 Upper 41 x 21): wide modal, taller panel, zoom ---- */
        #scheduleModal .seat-map-main { max-height: 60vh; }
        #scheduleModal .modal-container.modal-container--wide { max-width: min(1500px, 96vw); max-height: 94vh; }
        #scheduleModal .modal-container--wide .seat-map-main { max-height: max(330px, calc(94vh - 350px)); }
        #scheduleModal .modal-container--wide #step2 { padding: 0.85rem 1.5rem; }
        #scheduleModal .modal-container--wide .seat-map-layout { padding: 0.75rem; gap: 0.9rem; }
        #scheduleModal .modal-container--wide .modal-header { padding-top: 0.85rem; padding-bottom: 0.85rem; }
        .seat-zoom-bar { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.15rem 0.35rem; border: 1px solid var(--psm-border); border-radius: 0.5rem; background: var(--psm-surface); }
        .seat-zoom-bar button { border: 1px solid var(--psm-border); background: var(--psm-surface-2); color: var(--psm-text); border-radius: 0.35rem; font-size: 0.78rem; font-weight: 600; padding: 0.2rem 0.5rem; cursor: pointer; line-height: 1.2; }
        .seat-zoom-bar button:hover { border-color: var(--psm-primary); color: var(--psm-primary); }
        .psm-seat-flash { outline: 3px solid var(--psm-warning, #f59e0b); outline-offset: 1px; }
        .seat-zoom-bar .seat-zoom-label { min-width: 2.8rem; text-align: center; font-size: 0.78rem; font-weight: 700; color: var(--psm-text-muted); }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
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
                    <div style="background-color: var(--psm-success-soft); color: var(--psm-success-text); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-success-border); font-weight: 600; display: flex; align-items: center; gap: 0.5rem;">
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
                <div style="display: flex; align-items: center; gap: 0.75rem; flex: 1; flex-wrap: wrap;">
                    <div class="psm-search" style="min-width: 280px; max-width: 400px; flex: 1;">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="globalSearch" class="psm-input" placeholder="Search courses or halls&hellip;" aria-label="Search courses or halls">
                    </div>

                    <select id="semesterFilter" class="psm-select" aria-label="Filter by semester" style="width: auto; min-width: 195px; height: 38px;" onchange="window.location.href='exam-scheduling.php?sem_id=' + encodeURIComponent(this.value)">
                        <?php foreach ($all_semesters as $sem_opt): ?>
                            <option value="<?= intval($sem_opt['semester_id']) ?>" <?= intval($sem_opt['semester_id']) === $active_sem_id ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sem_opt['academic_year']) ?> &mdash; Sem <?= htmlspecialchars($sem_opt['semester_no']) ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if (empty($all_semesters)): ?>
                            <option value="0">No Semesters Available</option>
                        <?php endif; ?>
                    </select>
                    
                    <button type="button" id="btnToggleCompleted" class="psm-btn psm-btn--secondary" onclick="toggleCompletedSessions()" style="display: inline-flex; align-items: center; gap: 0.4rem; height: 38px; font-size: 0.85rem;" title="Toggle completed and past exam sessions">
                        <svg id="toggleCompletedIcon" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        <span id="toggleCompletedText">Show Completed</span>
                        <span id="completedCountBadge" class="psm-badge psm-badge--subtle" style="font-size: 0.72rem; padding: 2px 6px;">0</span>
                    </button>
                </div>
                
                <div id="calendarViewToggles" style="display: none; background: var(--psm-surface); border: 1px solid var(--psm-border-strong); border-radius: 0.5rem; overflow: hidden;">
                    <button class="cal-toggle-btn active" id="btnGrid" onclick="changeCalView('dayGridMonth', this)" style="border-right: 1px solid var(--psm-border-strong);">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </button>
                    <button class="cal-toggle-btn" id="btnList" onclick="changeCalView('listMonth', this)">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path></svg>
                    </button>
                </div>
            </div>

            <!-- TAB 1: COURSES -->
            <div id="coursesTab" class="tab-content">
                <div class="psm-table-wrap">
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
                        <?php 
                        $today_date = date('Y-m-d');
                        $current_time = date('H:i:s');
                        foreach ($courses as $course): 
                            $academic_str = $academic_context_str . " | Sec " . ($course['sections'] ?: "None");
                            $encoded_name = htmlspecialchars(addslashes($course['course_name']), ENT_QUOTES);
                            $encoded_inv = htmlspecialchars($course['invigilators_json'], ENT_QUOTES);

                            $is_completed = false;
                            if ($course['session_id']) {
                                $st = strtolower($course['status'] ?? '');
                                if (in_array($st, ['ended', 'completed']) || ($course['exam_date'] < $today_date) || ($course['exam_date'] === $today_date && !empty($course['end_time']) && $course['end_time'] < $current_time)) {
                                    $is_completed = true;
                                }
                            }
                        ?>
                            <tr class="course-row <?= $is_completed ? 'completed-session-row' : '' ?>" data-completed="<?= $is_completed ? '1' : '0' ?>" style="<?= $is_completed ? 'display: none;' : '' ?>">
                                <td>
                                    <strong><?= htmlspecialchars($course['course_code']) ?></strong><br>
                                    <span style="color: var(--psm-text-muted); font-size: 0.85rem; display: block; margin-bottom: 0.2rem;"><?= htmlspecialchars($course['course_name']) ?></span>
                                    <span style="color: var(--psm-primary); font-size: 0.75rem; font-weight: 600; text-transform: uppercase;"><?= $academic_str ?></span>
                                </td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 0.4rem; color: var(--psm-text-muted);">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                        <?= $course['student_count'] ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($course['session_id']): ?>
                                        <?= date('j F Y', strtotime($course['exam_date'])) ?><br>
                                        <span style="color: var(--psm-text-muted); font-size: 0.85rem;">
                                            <?= date('g:ia', strtotime($course['start_time'])) ?> - <?= date('g:ia', strtotime($course['end_time'])) ?>
                                        </span>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-weight: 600; color: var(--psm-text);">
                                        <?= $course['hall_name'] ? htmlspecialchars($course['hall_name']) : '-' ?>
                                    </div>
                                    <?php if (!empty($course['invigilators'])): 
                                        $inv_total = count($course['invigilators']);
                                        $inv_max_show = 2;
                                    ?>
                                        <div class="inv-chip-list">
                                            <?php foreach ($course['invigilators'] as $inv_idx => $inv_item):
                                                $role_l = strtolower(trim($inv_item['role'] ?? ''));
                                                $is_chief = ($role_l === 'chief');
                                                $is_asst_chief = ($role_l === 'assistant chief');
                                                $chip_cls = $is_chief ? 'inv-chip--chief' : ($is_asst_chief ? 'inv-chip--asst-chief' : '');
                                                $is_hidden = $inv_idx >= $inv_max_show;
                                            ?>
                                                <span class="inv-chip <?= $chip_cls ?> <?= $is_hidden ? 'inv-chip--extra' : '' ?>"
                                                      style="<?= $is_hidden ? 'display:none;' : '' ?>"
                                                      title="<?= htmlspecialchars($inv_item['name'] . ' (' . ($inv_item['role'] ?: 'Invigilator') . ')') ?>">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="11" height="11" style="flex-shrink:0; opacity:0.75;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                                    <span class="inv-chip__name"><?= htmlspecialchars($inv_item['name']) ?></span>
                                                    <?php if ($is_chief): ?>
                                                        <span class="inv-chip__role">Chief</span>
                                                    <?php elseif ($is_asst_chief): ?>
                                                        <span class="inv-chip__role">Asst. Chief</span>
                                                    <?php endif; ?>
                                                </span>
                                            <?php endforeach; ?>
                                            <?php if ($inv_total > $inv_max_show): 
                                                $extra_count = $inv_total - $inv_max_show;
                                                $all_inv_titles = implode(', ', array_map(function($x){ return $x['name'] . ' (' . ($x['role'] ?: 'Assistant') . ')'; }, $course['invigilators']));
                                            ?>
                                                <button type="button" class="inv-chip inv-chip--more" title="<?= htmlspecialchars($all_inv_titles) ?>"
                                                    onclick="(function(btn){ const box = btn.closest('.inv-chip-list'); const extras = box.querySelectorAll('.inv-chip--extra'); const expanded = btn.dataset.expanded === '1'; extras.forEach(el => el.style.display = expanded ? 'none' : 'inline-flex'); btn.dataset.expanded = expanded ? '0' : '1'; btn.textContent = expanded ? '+<?= $extra_count ?> more' : 'Show less'; })(this)">
                                                    +<?= $extra_count ?> more
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($course['session_id']): ?>
                                        <?php if ($is_completed): ?>
                                            <span class="status-tag status-completed">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                                Completed
                                            </span>
                                        <?php else: ?>
                                            <span class="status-tag status-scheduled">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                Scheduled
                                            </span>
                                            <?php if ((int)$course['student_count'] > (int)$course['allocated_seats']): ?>
                                                <div style="margin-top: 0.35rem;">
                                                    <span class="psm-badge psm-badge--warning" style="font-size: 0.72rem; padding: 2px 8px;" title="New student(s) enrolled after scheduling. Click Edit to reallocate seats.">
                                                        Reallocate Seats (<?= (int)$course['allocated_seats'] ?>/<?= (int)$course['student_count'] ?>)
                                                    </span>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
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
                                            <?php if ($is_completed): ?>
                                                <!-- Completed sessions are locked from editing to preserve attendance & report integrity -->
                                                <a href="generate-report.php?session_id=<?= intval($course['session_id']) ?>&view=1"
                                                   target="_blank" rel="noopener"
                                                   class="btn-action"
                                                   style="text-decoration: none; display: inline-flex; align-items: center; justify-content: center;"
                                                   title="Completed sessions are locked from editing. Click to view official PDF report.">
                                                   View Report
                                                </a>
                                            <?php else: ?>
                                                <button type="button" class="btn-action" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= $encoded_name ?>', <?= (int)$course['student_count'] ?>, <?= $course['session_id'] ?>, '<?= $course['exam_date'] ?>', '<?= $course['start_time'] ?>', '<?= $course['end_time'] ?>', <?= (int)$course['exam_hall_id'] ?>, '<?= $academic_str ?>', '<?= $encoded_inv ?>')">Edit</button>
                                            <?php endif; ?>
                                            
                                            <a href="delete-exam.php?id=<?= $course['session_id'] ?>" 
                                            class="btn-action" 
                                            style="background-color: var(--psm-danger-soft); color: var(--psm-danger); border: 1px solid var(--psm-danger-border); text-decoration: none; display: inline-flex; align-items: center; justify-content: center;" 
                                            onclick="return PSM.ask(event,{title:'Delete this exam session?',message:'Are you sure you want to permanently delete this scheduled exam session? All seat assignments and attendance data will be lost.',confirmText:'Delete',tone:'danger',href:this.href})">
                                            Delete
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <?php if ((int)$course['student_count'] <= 0): ?>
                                            <button type="button" class="btn-action primary" style="opacity: 0.5; cursor: not-allowed;" onclick="PSM.alert('Cannot schedule exam: There are no students registered for course <?= htmlspecialchars($course['course_code']) ?>. Please register students before scheduling.'); return false;" title="Cannot schedule: No registered students">Schedule</button>
                                        <?php else: ?>
                                            <button type="button" class="btn-action primary" onclick="openScheduleModal('<?= htmlspecialchars($course['course_code']) ?>', '<?= $encoded_name ?>', <?= (int)$course['student_count'] ?>, null, null, null, null, null, '<?= $academic_str ?>', '[]')">Schedule</button>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="noCoursesFound" style="display: none;">
                            <td colspan="6" style="text-align: center; padding: 2.5rem; color: var(--psm-text-muted); font-size: 0.95rem;">
                                No courses found matching your search.
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>

            <!-- TAB 2: CALENDAR -->
            <div id="calendarTab" class="tab-content">
                <div style="overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 0.75rem;">
                    <div id="examCalendar" style="min-height: 600px; min-width: 650px;"></div>
                </div>
            </div>

            <!-- TAB 3: EXAM HALLS -->
            <div id="hallsTab" class="tab-content">
                <div style="display: flex; justify-content: flex-end; margin-bottom: 1rem;">
                    <button class="btn-continue" onclick="openHallModal('add')">+ Add New Hall</button>
                </div>
                <div class="halls-display-grid">
                    <?php foreach ($grouped_halls as $hall): 
                        $has_exams = count($hall['sessions']) > 0;
                        $has_active_exams = false;
                        if ($has_exams) {
                            foreach ($hall['sessions'] as $s_check) {
                                $s_st = strtolower($s_check['status'] ?? '');
                                $is_s_done = in_array($s_st, ['ended', 'completed']) || ($s_check['exam_date'] < $today_date) || ($s_check['exam_date'] === $today_date && !empty($s_check['end_time']) && $s_check['end_time'] < $current_time);
                                if (!$is_s_done) {
                                    $has_active_exams = true;
                                    break;
                                }
                            }
                        }
                        $lock_status = $has_active_exams ? 'true' : 'false';
                    ?>
                        <div class="hall-display-card">
                            <div class="hall-header-flex">
                                <div style="display: flex; align-items: center; gap: 0.5rem; min-width: 0; flex: 1;">
                                    <svg fill="currentColor" viewBox="0 0 20 20" width="24" height="24" style="flex-shrink: 0;"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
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
                                        
                                        $is_h_completed = false;
                                        $s_st = strtolower($session['status'] ?? '');
                                        if (in_array($s_st, ['ended', 'completed']) || ($session['exam_date'] < $today_date) || ($session['exam_date'] === $today_date && !empty($session['end_time']) && $session['end_time'] < $current_time)) {
                                            $is_h_completed = true;
                                        }
                                    ?>
                                        <div class="session-inner-card <?= $is_h_completed ? 'completed-hall-session' : '' ?>" data-completed="<?= $is_h_completed ? '1' : '0' ?>" style="<?= $is_h_completed ? 'display: none;' : '' ?>">
                                            <div class="session-course-title" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem;">
                                                <span><?= htmlspecialchars($session['course_code'] . ' ' . $session['course_name']) ?></span>
                                                <?php if ($is_h_completed): ?>
                                                    <span class="status-tag status-completed" style="font-size: 0.68rem; padding: 1px 6px; flex-shrink: 0;">Completed</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="session-detail-row">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                                <?= date('j F Y', strtotime($session['exam_date'])) ?>
                                            </div>
                                            <div class="session-detail-row">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                <?= $start_format ?>-<?= $end_format ?>
                                            </div>
                                            <?php
                                                $hall_inv_list = [];
                                                if (!empty($session['invigilator_entries'])) {
                                                    foreach (explode(';;', $session['invigilator_entries']) as $entry_raw) {
                                                        $parts = explode('|||', $entry_raw, 2);
                                                        $iname = trim($parts[0] ?? '');
                                                        $irole = trim($parts[1] ?? 'Assistant');
                                                        if ($iname !== '') {
                                                            $hall_inv_list[] = ['name' => $iname, 'role' => $irole];
                                                        }
                                                    }
                                                }
                                            ?>
                                            <?php if (!empty($hall_inv_list)): ?>
                                                <div class="inv-hall-block">
                                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                                    <div class="inv-chip-list" style="margin-top: 0;">
                                                        <?php foreach ($hall_inv_list as $h_inv):
                                                            $h_role_l = strtolower(trim($h_inv['role'] ?? ''));
                                                            $is_h_chief = ($h_role_l === 'chief');
                                                            $is_h_asst_chief = ($h_role_l === 'assistant chief');
                                                            $h_chip_cls = $is_h_chief ? 'inv-chip--chief' : ($is_h_asst_chief ? 'inv-chip--asst-chief' : '');
                                                        ?>
                                                            <span class="inv-chip <?= $h_chip_cls ?>" title="<?= htmlspecialchars($h_inv['name'] . ' (' . $h_inv['role'] . ')') ?>">
                                                                <span class="inv-chip__name"><?= htmlspecialchars($h_inv['name']) ?></span>
                                                                <?php if ($is_h_chief): ?>
                                                                    <span class="inv-chip__role">Chief</span>
                                                                <?php elseif ($is_h_asst_chief): ?>
                                                                    <span class="inv-chip__role">Asst. Chief</span>
                                                                <?php endif; ?>
                                                            </span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                    <div class="session-inner-card hall-no-upcoming" style="background: transparent; border: 1px dashed var(--psm-border-strong); text-align: center; color: var(--psm-text-muted); padding: 1.5rem; <?= $has_active_exams ? 'display: none;' : '' ?>">
                                        No upcoming exams scheduled. Layout is unlocked.
                                    </div>

                                <div style="display: flex; gap: 0.5rem; margin-top: auto; align-items: stretch;">
                                    <button type="button" class="btn-edit-hall" style="flex: 1; width: auto; padding: 0.55rem 0.65rem; font-size: 0.84rem;" 
                                        onclick="openHallModal('edit_info', <?= $hall['exam_hall_id'] ?>, '<?= htmlspecialchars(addslashes($hall['location']), ENT_QUOTES) ?>', <?= $hall['capacity'] ?>, <?= $hall['layout_rows'] ?>, <?= $hall['layout_cols'] ?>)">
                                        Edit Info
                                    </button>
                                    <button type="button" class="btn-edit-hall <?= $has_active_exams ? 'locked' : '' ?>" style="flex: 1; width: auto; padding: 0.55rem 0.65rem; font-size: 0.84rem;" 
                                        onclick="openHallEditor(<?= $hall['exam_hall_id'] ?>, <?= $lock_status ?>, '<?= htmlspecialchars(addslashes($hall['location']), ENT_QUOTES) ?>', <?= $hall['capacity'] ?>, <?= $hall['layout_rows'] ?>, <?= $hall['layout_cols'] ?>)">
                                        <?= $has_active_exams ? 'Grid Locked' : 'Edit Grid' ?>
                                    </button>
                                    <button type="button" class="btn-edit-hall"
                                        style="flex: 0 0 auto; width: auto; padding: 0.55rem 0.65rem; font-size: 0.82rem; display: inline-flex; align-items: center; justify-content: center; background: var(--psm-danger-soft); color: var(--psm-danger); border-color: var(--psm-danger-border);"
                                        onclick="deleteExamHall(<?= intval($hall['exam_hall_id']) ?>, '<?= htmlspecialchars(addslashes($hall['location']), ENT_QUOTES) ?>')"
                                        title="Delete this exam hall" aria-label="Delete <?= htmlspecialchars($hall['location'], ENT_QUOTES) ?>">
                                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div id="noHallsFound" style="display: none; padding: 2.5rem; text-align: center; color: var(--psm-text-muted); grid-column: 1 / -1; background: var(--psm-surface); border-radius: 0.75rem; border: 1px dashed var(--psm-border-strong); font-size: 0.95rem;">
                        No exam halls found matching your search.
                    </div>
                </div>
            </div>
        </main>
    </div>

            <!-- ================= SCHEDULING MODAL ================= -->
            <div id="scheduleModal" class="modal-overlay hidden">
                <div class="modal-container">
                    
                    <div class="modal-header">
                        <h2>Schedule Exam</h2>
                        <div class="modal-subtitle">
                            <span id="modalCourseCode" style="color: var(--psm-primary); font-weight: 600;"></span> • 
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
                        
                        <!-- Early Step 1 Student Scheduling Conflict Warning -->
                        <div id="step1ConflictBanner" style="display: none; margin: 1rem 0; padding: 0.85rem 1rem; border-radius: 0.6rem; background: var(--psm-danger-soft); border: 1px solid var(--psm-danger-border); color: var(--psm-danger-text, #b91c1c); font-size: 0.86rem; font-weight: 600; line-height: 1.45;"></div>

                        <label style="font-weight: 600; color: var(--psm-text); margin: 1.5rem 0 1rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <svg fill="currentColor" viewBox="0 0 20 20" width="18" height="18"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
                            Select Exam Hall
                        </label>
                        <div class="hall-grid" id="hallGridList">
                            <!-- JS will populate hall cards here based on capacity -->
                        </div>

                        <!-- NEW: Invigilators Dropdown Module -->
                        <label style="font-weight: 600; color: var(--psm-text); margin: 2rem 0 1rem 0; display: flex; align-items: center; gap: 0.5rem;">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                            Assign Invigilators
                        </label>
                        <div class="offered-course-card" style="margin-bottom: 0.5rem; background: var(--psm-surface);">
                            <ul class="section-list" id="invigilatorList">
                                <!-- JS Populated -->
                            </ul>
                            <div class="add-section-row" style="background: var(--psm-surface-2); display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                                <input type="text" id="invigilatorSearch" class="form-input" placeholder="Search invigilator name or ID..." oninput="populateInvigilatorDropdown()" style="flex: 1 1 100%; padding: 0.48rem 0.7rem; font-size: 0.88rem;">
                                <select id="invigilatorSelect" class="form-input" style="flex: 1; min-width: 180px; padding: 0.5rem; font-size: 0.9rem;">
                                    <option value="">-- Select Hall First --</option>
                                </select>
                                <select id="invigilatorRole" class="form-input" style="width: 155px; min-width: 130px; padding: 0.5rem; font-size: 0.9rem;">
                                    <option value="Invigilator">Invigilator</option>
                                    <option value="Assistant Chief">Assistant Chief</option>
                                    <option value="Chief">Chief</option>
                                </select>
                                <button type="button" class="btn-continue" style="padding: 0.55rem 1.5rem; font-size: 0.9rem; border-radius: 9999px;" onclick="addInvigilatorFromUI()">Add</button>
                            </div>
                        </div>
                    </div>

                    <!-- STEP 2: Seat Map -->
                    <div id="step2" class="step-content">
                        <!-- Step 2 Quick Reassignment Controls -->
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.65rem; flex-wrap: wrap; margin-bottom: 0.85rem; padding: 0.65rem 0.85rem; background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.65rem;">
                            <div style="display: flex; align-items: center; gap: 0.5rem; flex: 1; min-width: 220px;">
                                <input type="text" id="step2SeatSearch" class="form-input" style="max-width: 300px; padding: 0.4rem 0.65rem; font-size: 0.85rem; margin: 0;" placeholder="Search student name, matric, or seat #..." oninput="filterStep2SeatMap(false)" onkeydown="if(event.key==='Enter'){event.preventDefault(); filterStep2SeatMap(true);}">
                                <span id="step2SearchStatus" style="font-size: 0.78rem; font-weight: 600; color: var(--psm-text-muted); white-space: nowrap;"></span>
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
                                <span class="seat-zoom-bar" title="Zoom the seat map">
                                    <button type="button" onclick="seatMapZoomBy(-0.1)" aria-label="Zoom out">&minus;</button>
                                    <span class="seat-zoom-label" id="seatZoomLabel">100%</span>
                                    <button type="button" onclick="seatMapZoomBy(0.1)" aria-label="Zoom in">+</button>
                                    <button type="button" onclick="seatMapFit('width')" title="Show all columns">Fit width</button>
                                    <button type="button" onclick="seatMapFit('all')" title="Show the whole hall">Whole hall</button>
                                    <button type="button" onclick="seatMapScrollToSeat(1)" title="Scroll to seat 1">Seat 1</button>
                                </span>
                                <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost-brand" onclick="autoFillUnassignedSeats()" title="Automatically place all unassigned students into the next available seats">
                                    Auto-Fill Unassigned
                                </button>
                                <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost" onclick="resetAllSeatsAuto()" title="Re-assign all students sequentially from Seat 1">
                                    Reset Auto-Assign
                                </button>
                            </div>
                        </div>
                        <div id="moveSwapBanner" style="display: none; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap; margin-bottom: 0.85rem; padding: 0.65rem 0.9rem; background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(16, 185, 129, 0.4); border-radius: 0.6rem; color: #065f46; font-size: 0.84rem; font-weight: 600;">
                            <span id="moveSwapBannerText">Move / Swap Mode active — click any available seat to move, or another student's seat to swap.</span>
                            <button type="button" class="psm-btn psm-btn--sm psm-btn--ghost" onclick="cancelMoveSwapMode()">Cancel</button>
                        </div>

                        <div class="seat-map-layout">
                            <div class="seat-map-main">
                                <div class="seat-legend">
                                    <div class="legend-item"><div class="seat-box seat-assigned"></div> Assigned</div>
                                    <div class="legend-item"><div class="seat-box seat-available"></div> Available</div>
                                    <div class="legend-item"><div class="seat-box seat-selected"></div> Selected</div>
                                    <div class="legend-item"><div class="seat-box seat-blocked"></div> Taken (Other Exam)</div>
                                </div>
                                <div id="hallTopLandmarks" class="hall-landmark-stack">
                                    <div class="lecturer-desk">Lecturer Desk</div>
                                </div>
                                <div id="hallDoorStripTop" class="hall-door-strip" style="display:none;"></div>
                                <div class="seat-grid-container">
                                    <div id="seatGrid" class="seat-grid"></div>
                                </div>
                                <div id="hallBottomLandmarks" class="hall-landmark-stack" style="margin-top: 0.6rem; margin-bottom: 0;"></div>
                            </div>
                            
                            <div class="seat-sidebar">
                                <h3 id="sideSeatNumber">Seat --</h3>
                                <div id="sideStudentPhotoWrap" style="width: 88px; height: 88px; border-radius: 0.75rem; overflow: hidden; margin: 0.85rem auto 0.25rem auto; border: 2px solid var(--psm-border); background: var(--psm-surface-2); display: none; align-items: center; justify-content: center;">
                                    <img id="sideStudentPhoto" src="" alt="Student Face" style="width: 100%; height: 100%; object-fit: cover; display: none;">
                                    <svg id="sidePhotoPlaceholder" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="36" height="36" style="color: var(--psm-text-subtle);"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                </div>
                                <p style="color: var(--psm-text-muted); font-size: 0.82rem; font-weight: 600; margin-top: 0.85rem; text-transform: uppercase;">Name:</p>
                                <p id="sideStudentName" style="color: var(--psm-text); font-weight: 600;">-</p>
                                
                                <p style="color: var(--psm-text-muted); font-size: 0.82rem; font-weight: 600; margin-top: 0.75rem; text-transform: uppercase;">Matric Number:</p>
                                <p id="sideStudentMatric" style="color: var(--psm-text); font-weight: 500;">-</p>

                                <p style="color: var(--psm-text-muted); font-size: 0.82rem; font-weight: 600; margin-top: 0.75rem; text-transform: uppercase;">Section:</p>
                                <p id="sideStudentSection" style="color: var(--psm-primary); font-weight: 600;">-</p>
                                
                                <div id="sidebarActionButtons" class="hidden" style="margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--psm-border);">
                                    <button type="button" id="btnChangeStudent" class="btn-side btn-side-outline" onclick="startMoveSwapMode()">Move / Swap Seat</button>
                                    <button type="button" id="btnClearSeat" class="btn-side btn-side-danger" onclick="clearSelectedSeat()">Clear Seat</button>
                                    <p style="font-size: 0.73rem; color: var(--psm-text-muted); margin-top: 0.5rem; line-height: 1.35;">Tip: You can also <strong>drag &amp; drop</strong> any assigned seat directly onto another seat to move or swap.</p>
                                    
                                    <div id="assignControls" class="hidden">
                                        <select id="unassignedSelect" class="form-input" style="margin-bottom: 0.5rem; font-size: 0.85rem; padding: 0.4rem;"></select>
                                        <button id="btnAssignSeat" class="btn-side btn-side-outline" onclick="assignSelectedSeat()">Assign Student</button>
                                    </div>
                                </div>

                                <div id="unassignedWarning" class="hidden" style="margin-top: 1rem; padding: 0.75rem; background: var(--psm-danger-soft); border: 1px solid var(--psm-danger-border); border-radius: 0.5rem; color: var(--psm-danger); font-size: 0.85rem; font-weight: 600; display: flex; align-items: flex-start; gap: 0.5rem;">
                                    <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16" style="margin-top: 0.1rem; flex-shrink: 0;"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
                                    <span><span id="unassignedCount">0</span> student(s) unassigned!</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- STEP 3: Confirm -->
                    <div id="step3" class="step-content text-center">
                        <div style="display: flex; justify-content: center; margin-bottom: 1rem;">
                            <div style="background: var(--psm-success); color: white; width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="40" height="40"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg>
                            </div>
                        </div>
                        <h2 style="font-size: 1.5rem; margin-bottom: 0.5rem; color: var(--psm-text);">Ready to Schedule</h2>
                        <p style="color: var(--psm-text-muted); margin-bottom: 2rem;">Please review the details below before confirming</p>
                        
                        <div style="background: var(--psm-surface-2); padding: 1.5rem; border-radius: 0.75rem; text-align: left; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem;">
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Course</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryCourse">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Students</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryStudents">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Date</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryDate">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Time</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryTime">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Hall</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryHall">-</div></div>
                            <div><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Seats</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summarySeats">-</div></div>
                            <div style="grid-column: 1 / -1;"><span style="font-weight: 600; font-size: 0.9rem; color: var(--psm-text);">Staff</span><div style="color: var(--psm-text-muted); margin-top: 0.25rem;" id="summaryInvigilators">-</div></div>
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
                    <div class="step-content active" style="padding: 1.5rem;">
                        <input type="hidden" id="hallIdInput">
                        <input type="hidden" id="hallModeInput">

                        <!-- SECTION 1: Basic Info -->
                        <div id="hallInfoSection">
                            <div class="form-group" style="margin-bottom: 1rem;">
                                <label>Hall Name / Location</label>
                                <input type="text" id="hallLocation" class="form-input" placeholder="e.g. DSI">
                            </div>
                            <div class="form-group" style="margin-bottom: 1rem;">
                                <label style="display: flex; align-items: center; justify-content: space-between;">
                                    <span>Total Capacity (Auto-Calculated)</span>
                                    <span class="psm-badge psm-badge--brand" style="font-size: 0.7rem; padding: 1px 7px;">From Grid Seats</span>
                                </label>
                                <input type="number" id="hallCapacity" class="form-input" readonly style="background: var(--psm-surface-2); cursor: not-allowed; font-weight: 700; color: var(--psm-primary);">
                            </div>
                        </div>

                        <!-- SECTION 2: Interactive 2-Type Square Grid Editor -->
                        <div id="hallLayoutSection">
                            <div style="background: var(--psm-primary-soft); border: 1px solid var(--psm-primary-ring); padding: 0.7rem 0.85rem; border-radius: 0.5rem; margin-bottom: 1rem; font-size: 0.82rem; color: var(--psm-text); display: flex; gap: 0.5rem; align-items: center; justify-content: space-between; flex-wrap: wrap;">
                                <span><strong>Click or drag</strong> squares below to toggle between <strong>Seat</strong> (blue) and <strong>Non-Seat</strong> (gray — wall, lift, aisle, pillar). Capacity updates automatically.</span>
                                <div style="display: flex; align-items: center; gap: 0.5rem;">
                                    <span id="editorCapacityBadge" class="psm-badge psm-badge--brand" style="font-size: 0.78rem; padding: 2px 9px;">0 Seats</span>
                                    <button type="button" class="preset-btn" onclick="clearAllNonSeats()">Reset All to Seats</button>
                                </div>
                            </div>

                            <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem 1rem; align-items: end; margin-bottom: 1rem;">
                                <div class="form-group" style="margin-bottom: 0;">
                                    <label style="white-space: nowrap;">Grid Rows (1–60)</label>
                                    <input type="number" id="hallRows" min="1" max="60" class="form-input" onchange="onGridDimensionsChange()">
                                </div>
                                <div class="form-group" style="margin-bottom: 0;">
                                    <label style="white-space: nowrap;">Grid Columns (1–60)</label>
                                    <input type="number" id="hallCols" min="1" max="60" class="form-input" onchange="onGridDimensionsChange()">
                                </div>
                                <div class="form-group" style="margin-bottom: 0;">
                                    <label style="white-space: nowrap;">Seat Numbering</label>
                                    <select id="hallNumbering" class="form-input" onchange="generateGridPreview()">
                                        <option value="col_ltr_ttb">Top → Down, Left → Right</option>
                                        <option value="col_rtl_ttb">Top → Down, Right → Left</option>
                                        <option value="col_rtl_btt">Bottom → Up, Right → Left</option>
                                        <option value="row_ltr_ttb">Left → Right, Top → Down</option>
                                    </select>
                                </div>
                                <div class="form-group" style="margin-bottom: 0;">
                                    <label style="white-space: nowrap;">Front Desk</label>
                                    <select id="hallFrontPos" class="form-input" onchange="generateGridPreview()">
                                        <option value="top">Top (Front)</option>
                                        <option value="bottom">Bottom (Front)</option>
                                    </select>
                                </div>
                            </div>

                            <!-- LIVE INTERACTIVE 2-TYPE SQUARE GRID EDITOR -->
                            <div style="background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.5rem; padding: 1.1rem; text-align: center; overflow-x: auto;">
                                <div style="display: flex; justify-content: center; gap: 1rem; margin-bottom: 0.65rem; font-size: 0.76rem; color: var(--psm-text-muted);">
                                    <span style="display:inline-flex;align-items:center;gap:0.35rem;"><span class="seat-editor-cell seat-editor-cell--seat" style="width:16px;height:16px;font-size:0.55rem;cursor:default;">1</span> Seat</span>
                                    <span style="display:inline-flex;align-items:center;gap:0.35rem;"><span class="seat-editor-cell seat-editor-cell--non-seat" style="width:16px;height:16px;cursor:default;"></span> Non-Seat (Wall / Lift / Hallway)</span>
                                </div>
                                <h4 id="miniPreviewTitle" style="margin: 0 0 0.65rem 0; font-size: 0.86rem; color: var(--psm-text-muted);">Layout Preview</h4>
                                <div id="miniTopLandmarks" class="hall-landmark-stack"></div>
                                <div id="miniDoorStrip" class="hall-door-strip" style="display:none;"></div>
                                <div class="seat-grid-container">
                                    <div id="miniGridPreview" class="seat-grid-arch">
                                        <!-- JS will dynamically inject the interactive 2-type square cells here -->
                                    </div>
                                </div>
                                <div id="miniBottomLandmarks" class="hall-landmark-stack" style="margin-top: 0.6rem; margin-bottom: 0;"></div>
                            </div>
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn-cancel" onclick="closeHallModal()">Cancel</button>
                        <button type="button" class="btn-continue success" onclick="saveHall()">Save Changes</button>
                    </div>
                </div>
            </div>
    
    <script>
        window.HALL_LAYOUT_GRIDS = <?= json_encode(array_map(function($h) { return $h['layout_grid'] ?? null; }, $grouped_halls)) ?>;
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
                                   style="border: none; font-size: 1.25rem; font-weight: 700; color: var(--psm-text); background: transparent; cursor: pointer; outline: none; text-align: center; font-family: inherit;">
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
                                    <strong style="font-size: 1.05rem; color: var(--psm-text);">${props.course_code} ${props.course_name}</strong>
                                    <div style="color: var(--psm-text-muted); font-size: 0.85rem; margin-top: 0.25rem; display: flex; align-items: center; gap: 0.25rem;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        ${timeString}
                                    </div>
                                </div>
                                <div style="font-weight: 600; color: var(--psm-text); display: flex; align-items: center; gap: 0.25rem; background: var(--psm-surface-3); padding: 0.4rem 0.8rem; border-radius: 99px;">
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
                                <strong style="color: var(--psm-text);">${props.course_code}</strong>
                                <span style="font-weight: 600; color: var(--psm-primary);">${timeString}</span>
                                <span style="font-weight: 500; color: var(--psm-text-muted);">${props.hall}</span>
                            </div>
                        `;
                        return { html: html };
                    }
                }
            });
            calendar.render();
            if (typeof window.filterCalendarEvents === 'function') {
                window.filterCalendarEvents();
            }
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

            function onScheduleDateTimeChange() {
                // Instantly purge any previously auto-assigned shared invigilators when date/time changes
                if (typeof assignedInvigilators !== 'undefined' && Array.isArray(assignedInvigilators)) {
                    assignedInvigilators = assignedInvigilators.filter(i => !i.is_shared);
                    if (typeof renderInvigilators === 'function') renderInvigilators();
                }
                const selectEl = document.getElementById('invigilatorSelect');
                if (selectEl) {
                    selectEl.innerHTML = '<option value="">-- Select Hall First --</option>';
                }
                fetchAvailableHalls();
            }

            if (examDate) {
                examDate.addEventListener('change', onScheduleDateTimeChange);
            }
            if (examStart) {
                examStart.addEventListener('change', onScheduleDateTimeChange);
            }
            if (examEnd) {
                examEnd.addEventListener('change', onScheduleDateTimeChange);
            }

            // ================= COMPLETED EXAMS FILTER & GLOBAL SEARCH =================
            const searchInput = document.getElementById('globalSearch');
            window.showCompletedSessions = (localStorage.getItem('psm_show_completed_exams') === 'true');
            window.allCalendarEvents = <?php echo $calendar_events_json; ?>;

            window.filterCalendarEvents = function() {
                if (typeof calendar === 'undefined' || !calendar) return;
                const searchTerm = searchInput ? (searchInput.value || '').trim().toLowerCase() : '';
                calendar.removeAllEvents();
                const filtered = (window.allCalendarEvents || []).filter(function(evt) {
                    const props = evt.extendedProps || {};
                    if (!window.showCompletedSessions && props.is_completed) {
                        return false;
                    }
                    if (searchTerm) {
                        const haystack = [
                            evt.title || '',
                            props.course_code || '',
                            props.course_name || '',
                            props.hall || '',
                            props.invigilators || '',
                            evt.start || ''
                        ].join(' ').toLowerCase();
                        if (!haystack.includes(searchTerm)) {
                            return false;
                        }
                    }
                    return true;
                });
                filtered.forEach(function(evt) {
                    calendar.addEvent(evt);
                });
            };

            window.updateCompletedFilterUI = function() {
                const count = document.querySelectorAll('#coursesTab tbody tr.course-row[data-completed="1"]').length;
                const badge = document.getElementById('completedCountBadge');
                if (badge) badge.textContent = count;
                
                const textSpan = document.getElementById('toggleCompletedText');
                const btn = document.getElementById('btnToggleCompleted');
                const icon = document.getElementById('toggleCompletedIcon');
                
                if (window.showCompletedSessions) {
                    if (textSpan) textSpan.textContent = 'Hide Completed';
                    if (btn) {
                        btn.style.borderColor = 'var(--psm-primary)';
                        btn.style.color = 'var(--psm-primary)';
                        btn.style.background = 'var(--psm-primary-soft)';
                    }
                    if (icon) {
                        icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path>';
                    }
                } else {
                    if (textSpan) textSpan.textContent = 'Show Completed';
                    if (btn) {
                        btn.style.borderColor = '';
                        btn.style.color = '';
                        btn.style.background = '';
                    }
                    if (icon) {
                        icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path>';
                    }
                }
            };

            window.toggleCompletedSessions = function() {
                window.showCompletedSessions = !window.showCompletedSessions;
                localStorage.setItem('psm_show_completed_exams', window.showCompletedSessions ? 'true' : 'false');
                window.updateCompletedFilterUI();
                window.applyGlobalSearch();
            };

            window.applyGlobalSearch = function() {
                const searchTerm = searchInput ? (searchInput.value || '').trim().toLowerCase() : '';

                // Filter Courses Table
                let visibleCourses = 0;
                document.querySelectorAll('#coursesTab tbody tr.course-row').forEach(row => {
                    const isCompleted = (row.dataset.completed === '1');
                    if (!window.showCompletedSessions && isCompleted) {
                        row.style.display = 'none';
                        return;
                    }
                    const text = (row.textContent || '').toLowerCase();
                    const matches = !searchTerm || text.includes(searchTerm);
                    row.style.display = matches ? '' : 'none';
                    if (matches) visibleCourses++;
                });
                const noCoursesRow = document.getElementById('noCoursesFound');
                if (noCoursesRow) {
                    noCoursesRow.style.display = (visibleCourses === 0) ? '' : 'none';
                }

                // Filter Hall Sessions & dynamic "No upcoming exams" state
                document.querySelectorAll('.hall-display-card').forEach(card => {
                    const container = card.querySelector('.scheduled-exams-container');
                    if (container) {
                        container.querySelectorAll('.session-inner-card[data-completed="1"]').forEach(sessCard => {
                            sessCard.style.display = window.showCompletedSessions ? '' : 'none';
                        });
                        const visibleSess = container.querySelectorAll('.session-inner-card:not(.hall-no-upcoming):not([style*="display: none"])').length;
                        const noUpcoming = container.querySelector('.hall-no-upcoming');
                        if (noUpcoming) {
                            noUpcoming.style.display = (visibleSess === 0) ? 'block' : 'none';
                        }
                    }
                });

                // Filter Halls Cards
                let visibleHalls = 0;
                document.querySelectorAll('.hall-display-card').forEach(card => {
                    const text = (card.textContent || '').toLowerCase();
                    const matches = !searchTerm || text.includes(searchTerm);
                    card.style.display = matches ? '' : 'none';
                    if (matches) visibleHalls++;
                });
                const noHallsDiv = document.getElementById('noHallsFound');
                if (noHallsDiv) {
                    noHallsDiv.style.display = (visibleHalls === 0) ? 'block' : 'none';
                }

                // Filter Calendar Events
                if (typeof window.filterCalendarEvents === 'function') {
                    window.filterCalendarEvents();
                }
            };

            if (searchInput) {
                searchInput.addEventListener('input', window.applyGlobalSearch);
                searchInput.addEventListener('search', window.applyGlobalSearch);
                searchInput.addEventListener('keyup', window.applyGlobalSearch);
            }

            window.updateCompletedFilterUI();
            window.applyGlobalSearch();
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

            // Re-apply search filter for current tab
            if (typeof window.applyGlobalSearch === 'function') {
                window.applyGlobalSearch();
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
                        if (typeof window.filterCalendarEvents === 'function') {
                            window.filterCalendarEvents();
                        }
                    }
                }, 50);

            } else {
                if (toggles) {
                    toggles.style.display = 'none';
                }
            }
        }

        async function deleteExamHall(hallId, hallName) {
            const confirmed = await PSM.confirm({
                title: `Delete "${hallName}"?`,
                message: 'Are you sure you want to permanently delete this exam hall? Halls linked to existing exam sessions, cameras, or alert devices cannot be deleted until reassigned.',
                confirmText: 'Delete Hall',
                tone: 'danger'
            });
            if (!confirmed) return;

            try {
                const res = await fetch('api/api-delete-hall.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ exam_hall_id: hallId })
                });
                const data = await res.json();
                if (data.status === 'success') {
                    window.location.reload();
                } else {
                    PSM.alert(data.message || 'Failed to delete exam hall.');
                }
            } catch (err) {
                console.error(err);
                PSM.alert('Network error while deleting exam hall.');
            }
        }
        document.addEventListener('click', function(e) {
            const chip = e.target.closest('.inv-chip:not(.inv-chip--more):not(.inv-chip--empty)');
            if (chip) chip.classList.toggle('is-expanded');
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>