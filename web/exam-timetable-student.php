<?php
    require_once "db.php";
    include "auth.php";

    $matric_id =$_SESSION['matric_id'];

    // Safely ensure & check section_id exists in registered_course
    ensure_registered_course_section_column($conn);
    $column_check = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    $has_section_col = mysqli_num_rows($column_check) > 0;

    $all_semesters = [];
    $sem_all_res = mysqli_query($conn, "SELECT semester_id, academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC");
    if ($sem_all_res) {
        while ($sr = mysqli_fetch_assoc($sem_all_res)) {
            $all_semesters[] = $sr;
        }
    }
    $selected_sem_id = isset($_GET['sem_id']) ? intval($_GET['sem_id']) : 0;
    $sem_where = ($selected_sem_id > 0)
        ? " AND EXISTS (SELECT 1 FROM course_section cs_f WHERE cs_f.course_code = es.course_code AND cs_f.semester_id = {$selected_sem_id})"
        : "";

    // Fetch real data from the database, including the seat number and course section
    if ($has_section_col) {
        $query = "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, c.course_name, s.matric_id, eh.location, 
                         COALESCE(cs.section_code, (SELECT cs2.section_code FROM course_section cs2 WHERE cs2.course_code = es.course_code LIMIT 1), '01') as section_code, 
                         seat.seat_number
                  FROM exam_session es 
                  JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                  JOIN course c ON es.course_code = c.course_code
                  JOIN registered_course rc ON c.course_code = rc.course_code AND rc.matric_id = '$matric_id'
                  JOIN student s ON s.matric_id = rc.matric_id
                  LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
                  LEFT JOIN course_section cs ON rc.section_id = cs.section_id
                  LEFT JOIN exam_seat seat ON es.session_id = seat.session_id AND seat.matric_id = s.matric_id
                  WHERE s.matric_id = '$matric_id'{$sem_where}
                  ORDER BY hs.exam_date ASC, hs.start_time ASC";
    } else {
        $query = "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, c.course_name, s.matric_id, eh.location, 
                         (SELECT cs2.section_code FROM course_section cs2 WHERE cs2.course_code = es.course_code LIMIT 1) as section_code, 
                         seat.seat_number
                  FROM exam_session es 
                  JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                  JOIN course c ON es.course_code = c.course_code
                  JOIN registered_course rc ON c.course_code = rc.course_code AND rc.matric_id = '$matric_id'
                  JOIN student s ON s.matric_id = rc.matric_id
                  LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
                  LEFT JOIN exam_seat seat ON es.session_id = seat.session_id AND seat.matric_id = s.matric_id
                  WHERE s.matric_id = '$matric_id'{$sem_where}
                  ORDER BY hs.exam_date ASC, hs.start_time ASC";
    }
              
    $result = mysqli_query($conn,$query);

    $exams = [];$calendar_events = []; // Array to hold formatted events for FullCalendar

    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $exams[] =$row;
            
            // Format for FullCalendar
            if (!empty($row['session_id'])) {
                $sec_label = !empty($row['section_code']) ? 'Sec ' . str_pad($row['section_code'], 2, '0', STR_PAD_LEFT) : 'Sec 01';
                $calendar_events[] = [
                    'id' => $row['session_id'],
                    'title' => $row['course_code'],
                    'start' => $row['exam_date'] . 'T' .$row['start_time'],
                    'end' => $row['exam_date'] . 'T' .$row['end_time'],
                    'backgroundColor' => '#eff6ff',
                    'borderColor' => '#bfdbfe',
                    'textColor' => '#1e3a8a',
                    'extendedProps' => [
                        'course_code' => $row['course_code'],
                        'course_name' => $row['course_name'],
                        'hall' => $row['location'] ?$row['location'] : 'Unassigned',
                        'section' => $sec_label,
                        'seat' => $row['seat_number'] ?$row['seat_number'] : 'Unassigned'
                    ]
                ];
            }
        }
    }
    
    $calendar_events_json = json_encode($calendar_events);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Timetable - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    
    <!-- FullCalendar Integration -->
    <script src="assets/vendor/fullcalendar.min.js"></script>
    <script src="js/sidebar.js"></script>

    <style>
        /* Tabs & Toggles Styling */
        .nav-pills {
            display: flex; gap: 0.5rem; margin-bottom: 1.5rem; border-bottom: 1px solid var(--border-light); padding-bottom: 1rem;
        }
        .pill-btn {
            background: var(--psm-surface-3); color: var(--psm-text-muted); border: 1px solid var(--psm-border-strong); padding: 0.5rem 1.25rem; border-radius: 9999px; font-weight: 600; font-size: 0.9rem; cursor: pointer; transition: all 0.2s;
        }
        .pill-btn:hover { background: var(--psm-border); }
        .pill-btn.active { background: var(--psm-primary); color: #ffffff; border-color: var(--psm-primary); }

        .tab-content { display: none; }
        .tab-content.active { display: block; animation: fadeIn 0.3s ease; }

        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        .cal-toggle-btn {
            background: transparent; border: none; padding: 0.5rem 0.75rem; color: var(--psm-text-muted); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; transition: all 0.2s;
        }
        .cal-toggle-btn:hover { background: var(--psm-surface-3); color: var(--psm-text); }
        .cal-toggle-btn.active { background: var(--psm-surface-3); color: var(--psm-primary); }

        /* Modern Exam Card Layout */
        .exam-cards-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(330px, 100%), 1fr));
            gap: 1.25rem;
        }
        .exam-card-modern {
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-radius: 1rem;
            padding: 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 1rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            min-width: 0;
        }
        .exam-card-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 0.75rem;
            flex-wrap: wrap;
        }
        .exam-course-info {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            min-width: 0;
            flex: 1;
        }
        .exam-status-badge { flex-shrink: 0; }
        .cal-wrap-card {
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-radius: 1rem;
            padding: 1.25rem;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        @media (max-width: 640px) {
            .nav-pills { flex-wrap: wrap; }
            .pill-btn { padding: 0.45rem 0.95rem; font-size: 0.84rem; }
            .exam-card-modern { padding: 1rem; }
            .exam-details-box { padding: 0.9rem; }
            .exam-detail-row { font-size: 0.88rem; }
            .cal-wrap-card { padding: 0.75rem; }
            .fc .fc-toolbar { flex-direction: column; gap: 0.5rem; align-items: stretch; }
            .fc .fc-toolbar-chunk { display: flex; justify-content: center; }
            .fc .fc-toolbar-title { font-size: 1.05rem !important; }
            .fc .fc-button { padding: 0.3rem 0.55rem !important; font-size: 0.8rem !important; }
            .fc-daygrid-event { font-size: 0.72rem !important; }
        }
        .exam-course-code {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--psm-text);
            margin: 0;
        }
        .exam-course-name {
            font-size: 1rem;
            color: var(--psm-text-muted);
            margin: 0;
        }
        .exam-course-section {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--psm-primary);
            text-transform: uppercase;
            margin-top: 0.25rem;
        }
        .exam-status-badge {
            padding: 0.35rem 0.85rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            border: 1px solid transparent;
        }
        .badge-gray { background-color: var(--psm-surface-3); color: var(--psm-text-muted); border-color: var(--psm-border-strong); }
        .badge-green { background-color: var(--psm-success-soft); color: var(--psm-success-text); border-color: var(--psm-success-border); }
        .badge-blue { background-color: var(--psm-primary-soft); color: var(--psm-primary-soft-text); border-color: var(--psm-primary-ring); }

        .exam-details-box {
            background-color: var(--psm-surface-2);
            border-radius: 0.75rem;
            padding: 1.25rem;
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }
        .exam-detail-row {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            color: var(--psm-text);
            font-size: 0.95rem;
        }
        .exam-detail-icon {
            color: var(--psm-text-muted);
            width: 1.15rem;
            height: 1.15rem;
            flex-shrink: 0;
        }
        .exam-card-footer {
            display: flex;
            justify-content: flex-end;
        }
        .btn-action-pill {
            background-color: var(--psm-border-strong);
            color: var(--psm-text);
            padding: 0.5rem 1.25rem;
            border-radius: 9999px;
            font-weight: 600;
            font-size: 0.9rem;
            border: none;
            cursor: pointer;
            transition: background 0.2s;
            text-decoration: none;
            display: inline-block;
        }
        .btn-action-pill.active-btn:hover { background-color: var(--psm-text-subtle); }
        .btn-action-pill.disabled-btn { opacity: 0.5; cursor: not-allowed; }
    </style>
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
            
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.5rem;">
                
                <!-- View Tabs -->
                <div class="nav-pills" style="margin-bottom: 0; border: none; padding: 0;">
                    <button class="pill-btn active" onclick="switchTab('cardsTab', this)">Cards View</button>
                    <button class="pill-btn" onclick="switchTab('calendarTab', this)">Calendar View</button>
                </div>

                <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
                    <select id="semesterFilter" class="psm-select" aria-label="Filter by semester" style="width: auto; min-width: 195px; height: 38px;" onchange="window.location.href = this.value ? ('exam-timetable-student.php?sem_id=' + encodeURIComponent(this.value)) : 'exam-timetable-student.php'">
                        <option value="">All Semesters</option>
                        <?php foreach ($all_semesters as $sem_opt): ?>
                            <option value="<?= intval($sem_opt['semester_id']) ?>" <?= intval($sem_opt['semester_id']) === $selected_sem_id ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sem_opt['academic_year']) ?> &mdash; Sem <?= htmlspecialchars($sem_opt['semester_no']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                <!-- Calendar View Toggles -->
                <div id="calendarViewToggles" style="display: none; background: var(--psm-surface); border: 1px solid var(--psm-border-strong); border-radius: 0.5rem; overflow: hidden;">
                    <button class="cal-toggle-btn active" id="btnGrid" onclick="changeCalView('dayGridMonth', this)" title="Grid View" style="border-right: 1px solid var(--psm-border-strong);">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </button>
                    <button class="cal-toggle-btn" id="btnList" onclick="changeCalView('listMonth', this)" title="List View">
                        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"></path></svg>
                    </button>
                </div>
                </div>
            </div>

            <!-- TAB 1: CARDS VIEW -->
            <div id="cardsTab" class="tab-content active">
                <?php if (count($exams) > 0): ?>
                    <div class="exam-cards-grid">
                        <?php foreach($exams as$exam): 
                            $status_lower = strtolower($exam['status']);
                            if ($status_lower == 'ended' || $status_lower == 'completed') {$badge_text = 'COMPLETED';
                                $badge_class = 'badge-gray';$btn_text = 'View History';
                                $btn_link = 'attendance-history.php';$btn_class = 'active-btn';
                            } else if ($status_lower == 'active' || $status_lower == 'starting') {
                                $badge_text = 'ACTIVE';$badge_class = 'badge-green';
                                $btn_text = 'Active Now';$btn_link = '#'; 
                                $btn_class = 'disabled-btn';
                            } else {
                                $badge_text = 'UPCOMING';$badge_class = 'badge-blue';
                                $btn_text = 'Scheduled';$btn_link = '#';
                                $btn_class = 'disabled-btn';
                            }

                            // Format Time String e.g., 3:30p.m.-5:00p.m.
                            $start_time_fmt = str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date("g:ia", strtotime($exam['start_time'])));$end_time_fmt = str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date("g:ia", strtotime($exam['end_time'])));$time_string = $start_time_fmt . '-' .$end_time_fmt;
                        ?>
                            <div class="exam-card-modern">
                                <div class="exam-card-header">
                                    <div class="exam-course-info">
                                        <h2 class="exam-course-code"><?= htmlspecialchars($exam['course_code']) ?></h2>
                                        <p class="exam-course-name"><?= htmlspecialchars($exam['course_name']) ?></p>
                                        <span class="exam-course-section" style="display: inline-block; background: var(--psm-primary-soft); color: var(--psm-primary); padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 0.78rem; border: 1px solid var(--psm-primary-ring); margin-top: 0.4rem;">
                                            Section <?= htmlspecialchars(!empty($exam['section_code']) ? str_pad($exam['section_code'], 2, '0', STR_PAD_LEFT) : '01') ?>
                                        </span>
                                    </div>
                                    <span class="exam-status-badge <?= $badge_class ?>"><?= $badge_text ?></span>
                                </div>
                                
                                <div class="exam-details-box">
                                    <div class="exam-detail-row">
                                        <svg class="exam-detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                        <span><?= date("d F Y", strtotime($exam['exam_date'])) ?></span>
                                    </div>
                                    <div class="exam-detail-row">
                                        <svg class="exam-detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        <span><?= $time_string ?></span>
                                    </div>
                                    <div class="exam-detail-row">
                                        <svg class="exam-detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                        <span>Seat: <?= $exam['seat_number'] ? htmlspecialchars($exam['seat_number']) : 'Unassigned' ?></span>
                                    </div>
                                    <div class="exam-detail-row">
                                        <svg class="exam-detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                        <span><?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?></span>
                                    </div>
                                </div>
                                
                                <!-- <div class="exam-card-footer">
                                    <?php if ($btn_class === 'active-btn'): ?>
                                        <a href="<?= $btn_link ?>" class="btn-action-pill <?= $btn_class ?>"><?= $btn_text ?></a>
                                    <?php else: ?>
                                        <button class="btn-action-pill <?= $btn_class ?>" disabled><?= $btn_text ?></button>
                                    <?php endif; ?>
                                </div> -->
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="padding: 3rem; text-align: center; background: var(--psm-surface); border-radius: 1rem; border: 1px dashed var(--psm-border-strong); color: var(--psm-text-muted);">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 1rem auto; opacity: 0.5;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        <p style="font-size: 1.1rem; font-weight: 500;">No exams scheduled yet.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- TAB 2: CALENDAR VIEW -->
            <div id="calendarTab" class="tab-content">
                <div class="cal-wrap-card">
                    <div id="examCalendar" style="min-height: 520px;"></div>
                </div>
            </div>

        </main>
    </div>

    <script>
        let calendar;

        function formatCalTime(dateObj) {
            if (!dateObj) return '';
            let h = dateObj.getHours();
            let m = dateObj.getMinutes();
            let ampm = h >= 12 ? 'p.m.' : 'a.m.';
            h = h % 12;
            h = h ? h : 12; 
            m = m < 10 ? '0' + m : m;
            return h + ':' + m + ' ' + ampm;
        }

        document.addEventListener('DOMContentLoaded', function() {
            const calendarEl = document.getElementById('examCalendar');
            
            calendar = new FullCalendar.Calendar(calendarEl, {
                initialView: 'dayGridMonth',
                headerToolbar: {
                    left: 'prev,next today',
                    center: 'title',
                    right: '' 
                },
                events: <?= $calendar_events_json ?>,
                height: 'auto',
                
                datesSet: function(info) {
                    let titleEl = document.querySelector('.fc-toolbar-title');
                    if (titleEl) {
                        let d = calendar.getDate();
                        let month = String(d.getMonth() + 1).padStart(2, '0');
                        let year = d.getFullYear();
                        
                        titleEl.innerHTML = `
                            <input type="month" 
                                   value="${year}-${month}" 
                                   onchange="calendar.gotoDate(this.value)" 
                                   style="border: none; font-size: 1.25rem; font-weight: 700; color: var(--psm-text); background: transparent; cursor: pointer; outline: none; text-align: center; font-family: inherit;">
                        `;
                    }
                },
                
                eventContent: function(arg) {
                    const props = arg.event.extendedProps;
                    const timeString = formatCalTime(arg.event.start) + ' - ' + formatCalTime(arg.event.end);
                    
                    if (arg.view.type === 'listMonth') {
                        const html = `
                            <div style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
                                <div>
                                    <strong style="font-size: 1.05rem; color: var(--psm-text);">
                                        ${props.course_code} ${props.course_name}
                                        <span style="font-size: 0.75rem; color: var(--psm-primary); background: var(--psm-primary-soft); padding: 2px 6px; border-radius: 4px; margin-left: 6px; border: 1px solid var(--psm-primary-soft); vertical-align: middle;">${props.section}</span>
                                    </strong>
                                    <div style="color: var(--psm-text-muted); font-size: 0.85rem; margin-top: 0.25rem; display: flex; align-items: center; gap: 0.25rem;">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                        ${timeString}
                                    </div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-weight: 600; color: var(--psm-primary-active); display: flex; align-items: center; gap: 0.25rem; background: var(--psm-primary-soft); padding: 0.4rem 0.8rem; border-radius: 99px; border: 1px solid var(--psm-primary-soft); margin-bottom: 0.35rem; width: max-content; margin-left: auto;">
                                        <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16"><path fill-rule="evenodd" d="M5.05 4.05a7 7 0 119.9 9.9L10 18.9l-4.95-4.95a7 7 0 010-9.9zM10 11a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"></path></svg>
                                        ${props.hall}
                                    </div>
                                    <div style="font-size: 0.8rem; color: var(--psm-text-muted); font-weight: 600;">
                                        Seat: <span style="color: var(--psm-text);">${props.seat}</span>
                                    </div>
                                </div>
                            </div>
                        `;
                        return { html: html };
                    } else {
                        const html = `
                            <div style="font-size: 0.8rem; display: flex; flex-direction: column; gap: 2px; padding: 2px;">
                                <strong style="color: var(--psm-text);">${props.course_code} (${props.section})</strong>
                                <span style="font-weight: 600; color: var(--psm-primary);">${timeString}</span>
                                <span style="font-weight: 500; color: var(--psm-text-muted);">${props.hall} | Seat: ${props.seat}</span>
                            </div>
                        `;
                        return { html: html };
                    }
                }
            });
            calendar.render();
            
            const savedTab = localStorage.getItem('studentTimetableTab') || 'cardsTab';
            const tabButton = document.querySelector(`.pill-btn[onclick*="'${savedTab}'"]`);
            if (tabButton && document.getElementById(savedTab)) {
                switchTab(savedTab, tabButton);
            }
        });

        function switchTab(tabId, btnElement) {
            document.querySelectorAll('.tab-content').forEach(tab => tab.classList.remove('active'));
            document.querySelectorAll('.pill-btn').forEach(btn => btn.classList.remove('active'));
            
            document.getElementById(tabId).classList.add('active');
            if (btnElement) btnElement.classList.add('active');
            
            localStorage.setItem('studentTimetableTab', tabId);
            
            const toggles = document.getElementById('calendarViewToggles');
            if (tabId === 'calendarTab') {
                toggles.style.display = 'flex';
                setTimeout(() => { if (calendar) calendar.updateSize(); }, 50);
            } else {
                toggles.style.display = 'none';
            }
        }

        function changeCalView(viewName, btnElement) {
            if (calendar) {
                calendar.changeView(viewName);
                document.querySelectorAll('.cal-toggle-btn').forEach(btn => btn.classList.remove('active'));
                btnElement.classList.add('active');
            }
        }
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>