<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        header("Location: dashboard.php");
        exit();
    }

    ensure_registered_course_section_column($conn);

    $semesters = [];
    $sem_res = mysqli_query($conn, "SELECT semester_id, academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC");
    if ($sem_res) {
        while ($srow = mysqli_fetch_assoc($sem_res)) {
            $semesters[] = $srow;
        }
    }

    $sessions_query = "SELECT es.session_id, es.course_code, c.course_name, c.faculty_code, hs.exam_date,
                              COALESCE(
                                  NULLIF(GROUP_CONCAT(DISTINCT cs_reg.semester_id), ''),
                                  (SELECT GROUP_CONCAT(DISTINCT cs_all.semester_id) FROM course_section cs_all WHERE cs_all.course_code = es.course_code)
                              ) AS semester_ids
                       FROM exam_session es
                       JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                       JOIN course c ON es.course_code = c.course_code
                       LEFT JOIN attendance_record ar ON ar.session_id = es.session_id
                       LEFT JOIN registered_course rc ON rc.matric_id = ar.matric_id AND rc.course_code = es.course_code
                       LEFT JOIN course_section cs_reg ON rc.section_id = cs_reg.section_id
                       WHERE LOWER(es.status) IN ('ended', 'completed') OR hs.exam_date < CURDATE()
                       GROUP BY es.session_id, es.course_code, c.course_name, c.faculty_code, hs.exam_date
                       ORDER BY hs.exam_date DESC";
    $sessions_result = mysqli_query($conn, $sessions_query);

    $courses_query = "SELECT c.course_code, c.course_name, c.faculty_code, f.faculty_name,
                             GROUP_CONCAT(DISTINCT cs.semester_id) AS semester_ids
                      FROM course c
                      LEFT JOIN faculty f ON c.faculty_code = f.faculty_code
                      LEFT JOIN course_section cs ON cs.course_code = c.course_code
                      GROUP BY c.course_code, c.course_name, c.faculty_code, f.faculty_name
                      ORDER BY c.course_code ASC";
    $courses_result = mysqli_query($conn, $courses_query);

    $students_query = "SELECT s.matric_id, s.faculty_code, u.name,
                              GROUP_CONCAT(DISTINCT cs.semester_id) AS semester_ids
                       FROM student s
                       JOIN users u ON s.user_id = u.user_id
                       LEFT JOIN registered_course rc ON s.matric_id = rc.matric_id
                       LEFT JOIN course_section cs ON rc.section_id = cs.section_id
                       GROUP BY s.matric_id, s.faculty_code, u.name
                       ORDER BY u.name ASC";
    $students_result = mysqli_query($conn, $students_query);

    $faculties = ["ALL" => "All Faculties (Master Overview)"];
    $fac_res = mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_code ASC");
    if ($fac_res) {
        while ($frow = mysqli_fetch_assoc($fac_res)) {
            $faculties[$frow['faculty_code']] = $frow['faculty_name'];
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
    <style>
        .report-filter-grid {
            display: grid;
            gap: 0.75rem;
            margin-bottom: 1rem;
            align-items: end;
        }
        .report-filter-grid > * { min-width: 0; }
        .report-filter-grid .psm-label {
            display: block !important;
            font-size: 0.75rem !important;
            margin: 0 0 0.3rem 0 !important;
            line-height: 1.2 !important;
        }
        .report-filter-grid .psm-input,
        .report-filter-grid .psm-select {
            height: 40px !important;
            min-height: 40px !important;
            line-height: 1.25 !important;
            box-sizing: border-box !important;
            width: 100% !important;
            margin: 0 !important;
        }
        .report-filter-grid .psm-search,
        .report-filter-grid .psm-search--block {
            margin: 0 !important;
            margin-bottom: 0 !important;
            min-width: 0 !important;
            max-width: 100% !important;
            width: 100% !important;
            position: relative !important;
            display: flex !important;
            align-items: center !important;
        }
        .report-filter-grid .psm-search .psm-icon {
            top: 50% !important;
            transform: translateY(-50%) !important;
        }
        .report-filter-grid--5 { grid-template-columns: 2fr 1.15fr 1fr 1fr 1fr; }
        .report-filter-grid--4 { grid-template-columns: 2fr 1.15fr 1fr 1fr; }
        .report-filter-grid--3 { grid-template-columns: 2fr 1.15fr 1fr; }
        .report-filter-grid--2 { grid-template-columns: 2fr 1fr; }
        @media (max-width: 1024px) {
            .report-filter-grid--5,
            .report-filter-grid--4 { grid-template-columns: 1fr 1fr; }
            .report-filter-grid--3 { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 640px) {
            .report-filter-grid--5,
            .report-filter-grid--4,
            .report-filter-grid--3,
            .report-filter-grid--2 { grid-template-columns: 1fr; }
            .report-filter-grid .psm-input,
            .report-filter-grid .psm-select { width: 100%; max-width: 100%; box-sizing: border-box; }
        }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Reports & Analytics";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div class="psm-page-header">
                <div><h1 class="psm-page-header__title">Generate Official Reports</h1>
                <!-- <p class="psm-page-header__desc">Select a report format and configure the parameters to generate a downloadable PDF. You may select multiple items to combine into a single report.</p> -->
            </div>
            </div>

            <div class="psm-choice-grid">
                <div class="psm-choice-card" onclick="selectReportType('session', this)">
                    <div class="psm-choice-card__icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    </div>
                    <h3 class="psm-choice-card__title">Single Session</h3>
                    <p class="psm-choice-card__text">Attendance list & security alerts for one or more specific exam sessions.</p>
                </div>

                <div class="psm-choice-card" onclick="selectReportType('course', this)">
                    <div class="psm-choice-card__icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                    </div>
                    <h3 class="psm-choice-card__title">Course Summary</h3>
                    <p class="psm-choice-card__text">Attendance statistics across all sections for one or multiple courses.</p>
                </div>

                <div class="psm-choice-card" onclick="selectReportType('student', this)">
                    <div class="psm-choice-card__icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                    </div>
                    <h3 class="psm-choice-card__title">Student Audit</h3>
                    <p class="psm-choice-card__text">Detailed attendance history and recognition logs for selected students.</p>
                </div>

                <div class="psm-choice-card" onclick="selectReportType('faculty', this)">
                    <div class="psm-choice-card__icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                    </div>
                    <h3 class="psm-choice-card__title">Faculty / Master</h3>
                    <p class="psm-choice-card__text">Overview of course attendance rates grouped by selected faculties.</p>
                </div>
            </div>

            <form id="reportForm" action="process-report.php" method="POST" target="_blank">
                <input type="hidden" name="report_type" id="selectedReportType" value="">
                
                <!-- Hidden inputs store comma-separated lists of selected IDs -->
                <input type="hidden" name="session_ids" id="val_session" value="">
                <input type="hidden" name="course_codes" id="val_course" value="">
                <input type="hidden" name="matric_ids" id="val_student" value="">
                <input type="hidden" name="faculties" id="val_faculty" value="">
                <input type="hidden" name="selected_semester_id" id="val_semester_id" value="">

                <!-- Parameters for Exam Session -->
                <div id="param-session" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Completed Session(s)</h3>
                    <div class="report-filter-grid report-filter-grid--5">
                        <div>
                            <label class="psm-label" for="search-session">Search</label>
                            <div class="psm-search psm-search--block">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input type="text" id="search-session" class="psm-input" oninput="applyReportFilters('session')" placeholder="Search course code, name, or date&hellip;">
                            </div>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-session-semester">Semester</label>
                            <select id="filter-session-semester" class="psm-select" onchange="applyReportFilters('session')">
                                <option value="">All Semesters</option>
                                <?php foreach($semesters as $sem): ?>
                                    <option value="<?= intval($sem['semester_id']) ?>">Sem <?= htmlspecialchars($sem['semester_no']) ?> (<?= htmlspecialchars($sem['academic_year']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-session-faculty">Faculty</label>
                            <select id="filter-session-faculty" class="psm-select" onchange="applyReportFilters('session')">
                                <option value="">All Faculties</option>
                                <?php foreach($faculties as $code => $name): if ($code === 'ALL') continue; ?>
                                    <option value="<?= htmlspecialchars($code) ?>"><?= htmlspecialchars($code) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-session-from">Date From</label>
                            <input type="date" id="filter-session-from" class="psm-input" onchange="applyReportFilters('session')">
                        </div>
                        <div>
                            <label class="psm-label" for="filter-session-to">Date To</label>
                            <input type="date" id="filter-session-to" class="psm-input" onchange="applyReportFilters('session')">
                        </div>
                    </div>
                    <div class="psm-select-list" id="list-session">
                        <?php while($row = mysqli_fetch_assoc($sessions_result)): ?>
                            <div class="psm-select-list__item"
                                 data-faculty="<?= htmlspecialchars($row['faculty_code'] ?? '') ?>"
                                 data-semesters="<?= htmlspecialchars($row['semester_ids'] ?? '') ?>"
                                 data-date="<?= htmlspecialchars($row['exam_date'] ?? '') ?>"
                                 onclick="toggleItem('session', '<?= $row['session_id'] ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['course_code']) ?> - <?= htmlspecialchars($row['course_name']) ?></div>
                                <div class="psm-select-list__sub">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                    <?= date('d F Y', strtotime($row['exam_date'])) ?> &bull; <?= htmlspecialchars($row['faculty_code'] ?? 'N/A') ?>
                                </div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No sessions found matching your filter criteria.</div>
                    </div>
                </div>

                <!-- Parameters for Course Summary -->
                <div id="param-course" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Course(s)</h3>
                    <div class="report-filter-grid report-filter-grid--3">
                        <div>
                            <label class="psm-label" for="search-course">Search</label>
                            <div class="psm-search psm-search--block">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input type="text" id="search-course" class="psm-input" oninput="applyReportFilters('course')" placeholder="Search course code or name&hellip;">
                            </div>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-course-semester">Semester</label>
                            <select id="filter-course-semester" class="psm-select" onchange="applyReportFilters('course')">
                                <option value="">All Semesters</option>
                                <?php foreach($semesters as $sem): ?>
                                    <option value="<?= intval($sem['semester_id']) ?>">Sem <?= htmlspecialchars($sem['semester_no']) ?> (<?= htmlspecialchars($sem['academic_year']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-course-faculty">Faculty</label>
                            <select id="filter-course-faculty" class="psm-select" onchange="applyReportFilters('course')">
                                <option value="">All Faculties</option>
                                <?php foreach($faculties as $code => $name): if ($code === 'ALL') continue; ?>
                                    <option value="<?= htmlspecialchars($code) ?>"><?= htmlspecialchars($code) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="psm-select-list" id="list-course">
                        <?php while($row = mysqli_fetch_assoc($courses_result)): ?>
                            <div class="psm-select-list__item"
                                 data-faculty="<?= htmlspecialchars($row['faculty_code'] ?? '') ?>"
                                 data-semesters="<?= htmlspecialchars($row['semester_ids'] ?? '') ?>"
                                 onclick="toggleItem('course', '<?= htmlspecialchars($row['course_code'], ENT_QUOTES) ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['course_code']) ?></div>
                                <div class="psm-select-list__sub"><?= htmlspecialchars($row['course_name']) ?> &bull; <?= htmlspecialchars($row['faculty_code'] ?? 'N/A') ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No courses found matching your filter criteria.</div>
                    </div>
                </div>

                <!-- Parameters for Student Audit -->
                <div id="param-student" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Student(s)</h3>
                    <div class="report-filter-grid report-filter-grid--3">
                        <div>
                            <label class="psm-label" for="search-student">Search</label>
                            <div class="psm-search psm-search--block">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input type="text" id="search-student" class="psm-input" oninput="applyReportFilters('student')" placeholder="Search matric number or name&hellip;">
                            </div>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-student-semester">Semester</label>
                            <select id="filter-student-semester" class="psm-select" onchange="applyReportFilters('student')">
                                <option value="">All Semesters</option>
                                <?php foreach($semesters as $sem): ?>
                                    <option value="<?= intval($sem['semester_id']) ?>">Sem <?= htmlspecialchars($sem['semester_no']) ?> (<?= htmlspecialchars($sem['academic_year']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="psm-label" for="filter-student-faculty">Faculty</label>
                            <select id="filter-student-faculty" class="psm-select" onchange="applyReportFilters('student')">
                                <option value="">All Faculties</option>
                                <?php foreach($faculties as $code => $name): if ($code === 'ALL') continue; ?>
                                    <option value="<?= htmlspecialchars($code) ?>"><?= htmlspecialchars($code) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="psm-select-list" id="list-student">
                        <?php while($row = mysqli_fetch_assoc($students_result)): ?>
                            <div class="psm-select-list__item"
                                 data-faculty="<?= htmlspecialchars($row['faculty_code'] ?? '') ?>"
                                 data-semesters="<?= htmlspecialchars($row['semester_ids'] ?? '') ?>"
                                 onclick="toggleItem('student', '<?= htmlspecialchars($row['matric_id'], ENT_QUOTES) ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['matric_id']) ?></div>
                                <div class="psm-select-list__sub"><?= htmlspecialchars($row['name']) ?> &bull; <?= htmlspecialchars($row['faculty_code'] ?? 'N/A') ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No students found matching your filter criteria.</div>
                    </div>
                </div>

                <!-- Parameters for Faculty / Master Overview -->
                <div id="param-faculty" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Faculty Scope</h3>
                    <div class="report-filter-grid report-filter-grid--4">
                        <div>
                            <label class="psm-label" for="search-faculty">Search</label>
                            <div class="psm-search psm-search--block">
                                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                <input type="text" id="search-faculty" class="psm-input" onkeyup="filterList(this, 'list-faculty')" placeholder="Search faculty name&hellip;">
                            </div>
                        </div>
                        <div>
                            <label class="psm-label" for="filter_semester_id">Semester (Optional)</label>
                            <select id="filter_semester_id" name="filter_semester_id" class="psm-select">
                                <option value="">All Semesters</option>
                                <?php foreach($semesters as $sem): ?>
                                    <option value="<?= intval($sem['semester_id']) ?>">Sem <?= htmlspecialchars($sem['semester_no']) ?> (<?= htmlspecialchars($sem['academic_year']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="psm-label" for="filter_date_from">Exam Date From</label>
                            <input type="date" id="filter_date_from" name="filter_date_from" class="psm-input">
                        </div>
                        <div>
                            <label class="psm-label" for="filter_date_to">Exam Date To</label>
                            <input type="date" id="filter_date_to" name="filter_date_to" class="psm-input">
                        </div>
                    </div>
                    <div class="psm-select-list" id="list-faculty">
                        <?php foreach($faculties as $code => $name): ?>
                            <div class="psm-select-list__item" onclick="toggleItem('faculty', '<?= htmlspecialchars($code, ENT_QUOTES) ?>', this)">
                                <div class="psm-select-list__title"><?= $code === 'ALL' ? 'Entire University' : htmlspecialchars($code) ?></div>
                                <div class="psm-select-list__sub"><?= htmlspecialchars($name) ?></div>
                            </div>
                        <?php endforeach; ?>
                        <div class="psm-select-list__empty" style="display: none;">No faculties found matching your search.</div>
                    </div>
                </div>

                <div id="actionFooter" class="psm-form-footer" style="display: none;">
                    <button type="submit" class="psm-btn psm-btn--primary psm-btn--lg" id="btnGenerate">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        View PDF Report (<span id="selectionCount">0</span>)
                    </button>
                </div>
            </form>

        </main>
    </div>

    <script>
        // Track multi-selections for each category
        const selections = {
            session: new Set(),
            course: new Set(),
            student: new Set(),
            faculty: new Set()
        };

        function selectReportType(type, cardElement) {
            document.querySelectorAll('.psm-choice-card').forEach(card => card.classList.remove('active'));
            document.querySelectorAll('.psm-reveal').forEach(container => container.classList.remove('active'));
            
            cardElement.classList.add('active');
            document.getElementById('param-' + type).classList.add('active');
            document.getElementById('selectedReportType').value = type;
            document.getElementById('actionFooter').style.display = 'flex';
            
            updateSelectionCount(type);
        }

        function toggleItem(type, value, itemElement) {
            if (selections[type].has(value)) {
                selections[type].delete(value);
                itemElement.classList.remove('selected');
            } else {
                selections[type].add(value);
                itemElement.classList.add('selected');
            }
            
            // Convert Set to comma-separated string for PHP POST submission
            document.getElementById('val_' + type).value = Array.from(selections[type]).join(',');
            updateSelectionCount(type);
        }

        function updateSelectionCount(type) {
            const count = (selections[type] && selections[type].size) ? selections[type].size : 0;
            const countEl = document.getElementById('selectionCount');
            if (countEl) countEl.textContent = count;
            const btn = document.getElementById('btnGenerate');
            if (btn && !btn.disabled) {
                btn.innerHTML = `<svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg> View PDF Report (<span id="selectionCount">${count}</span>)`;
            }
        }

        function applyReportFilters(type) {
            const listContainer = document.getElementById('list-' + type);
            if (!listContainer) return;
            const searchEl = document.getElementById('search-' + type);
            const semEl = document.getElementById('filter-' + type + '-semester');
            const facEl = document.getElementById('filter-' + type + '-faculty');
            const fromEl = document.getElementById('filter-' + type + '-from');
            const toEl = document.getElementById('filter-' + type + '-to');

            const query = searchEl ? searchEl.value.toLowerCase().trim() : '';
            const semFilter = semEl ? semEl.value.trim() : '';
            const facFilter = facEl ? facEl.value.trim().toUpperCase() : '';
            const dateFrom = fromEl ? fromEl.value.trim() : '';
            const dateTo = toEl ? toEl.value.trim() : '';

            const items = listContainer.querySelectorAll('.psm-select-list__item');
            const emptyState = listContainer.querySelector('.psm-select-list__empty');
            let visibleCount = 0;

            items.forEach(item => {
                const text = item.textContent.toLowerCase();
                const itemFac = (item.getAttribute('data-faculty') || '').toUpperCase();
                const itemSems = (item.getAttribute('data-semesters') || '').split(',').map(s => s.trim()).filter(Boolean);
                const itemDate = (item.getAttribute('data-date') || '');

                let ok = true;
                if (query && !text.includes(query)) ok = false;
                if (semFilter && !itemSems.includes(semFilter)) ok = false;
                if (facFilter && itemFac !== facFilter) ok = false;
                if (dateFrom && itemDate && itemDate < dateFrom) ok = false;
                if (dateTo && itemDate && itemDate > dateTo) ok = false;

                item.style.display = ok ? 'flex' : 'none';
                if (ok) visibleCount++;
            });

            if (emptyState) {
                emptyState.style.display = (visibleCount === 0) ? 'block' : 'none';
            }
        }

        function filterList(inputElement, listId) {
            const filter = inputElement.value.toLowerCase().trim();
            const listContainer = document.getElementById(listId);
            const items = listContainer.querySelectorAll('.psm-select-list__item');
            const emptyState = listContainer.querySelector('.psm-select-list__empty');
            let visibleCount = 0;

            items.forEach(item => {
                const text = item.textContent.toLowerCase();
                if (text.includes(filter)) {
                    item.style.display = 'flex';
                    visibleCount++;
                } else {
                    item.style.display = 'none';
                }
            });

            if (emptyState) {
                emptyState.style.display = (visibleCount === 0) ? 'block' : 'none';
            }
        }

        document.getElementById('reportForm').addEventListener('submit', function(e) {
            const type = document.getElementById('selectedReportType').value;
            if (!type) {
                e.preventDefault();
                PSM.alert("Please choose a report format first.");
                return;
            }
            const valInput = document.getElementById('val_' + type);
            const requiredValue = valInput ? valInput.value : '';

            if (!requiredValue) {
                e.preventDefault();
                PSM.alert("Please select at least one item before viewing the report.");
                return;
            }

            // Sync selected semester filter into hidden input so PDF generation & top-right header use it
            const semSelectorMap = {
                session: 'filter-session-semester',
                course: 'filter-course-semester',
                student: 'filter-student-semester',
                faculty: 'filter_semester_id'
            };
            const activeSemEl = document.getElementById(semSelectorMap[type] || '');
            const selectedSemId = activeSemEl ? activeSemEl.value.trim() : '';
            const valSemInput = document.getElementById('val_semester_id');
            if (valSemInput) valSemInput.value = selectedSemId;

            // When viewing a single session report, route straight to generate-report.php?session_id=...&view=1 in a new tab (matching notification.php & dashboard.php)
            const selectedItems = requiredValue.split(',').filter(Boolean);
            if (type === 'session' && selectedItems.length === 1) {
                e.preventDefault();
                const sid = encodeURIComponent(selectedItems[0]);
                const semQuery = selectedSemId ? `&sem_id=${encodeURIComponent(selectedSemId)}` : '';
                window.open(`generate-report.php?session_id=${sid}&view=1${semQuery}`, '_blank', 'noopener');
                return;
            }

            // Multi-session, course, student, or faculty reports stream directly into a new tab via process-report.php
            this.action = 'process-report.php';
            this.method = 'POST';
            this.target = '_blank';
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>