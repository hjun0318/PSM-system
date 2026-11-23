<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator', 'invigilator', 'exam invigilator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $sessions_query = "SELECT es.session_id, es.course_code, c.course_name, es.exam_date 
                       FROM exam_session es 
                       JOIN course c ON es.course_code = c.course_code 
                       WHERE LOWER(es.status) IN ('ended', 'completed') OR es.exam_date < CURDATE()
                       ORDER BY es.exam_date DESC";
    $sessions_result = mysqli_query($conn, $sessions_query);

    $courses_query = "SELECT course_code, course_name FROM course ORDER BY course_code ASC";
    $courses_result = mysqli_query($conn, $courses_query);

    $students_query = "SELECT s.matric_id, u.name FROM student s JOIN users u ON s.user_id = u.user_id ORDER BY u.name ASC";
    $students_result = mysqli_query($conn, $students_query);

    $faculties = [
        "ALL" => "All Faculties (Master Overview)",
        "FKAAB" => "Faculty of Civil Engineering and Built Environment",
        "FKEE" => "Faculty of Electric and Electronic Engineering",
        "FKMP" => "Faculty of Mechanical and Manufacturing Engineering",
        "FPTV" => "Faculty of Technical and Vocational Education",
        "FPTP" => "Faculty of Technology Management and Business",
        "FAST" => "Faculty of Applied Science and Technology",
        "FSKTM" => "Faculty of Science Computer and Information Technology"
    ];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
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
                <p class="psm-page-header__desc">Select a report format and configure the parameters to generate a downloadable PDF. You may select multiple items to combine into a single report.</p></div>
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

                <!-- Parameters for Exam Session -->
                <div id="param-session" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Completed Session(s)</h3>
                    <div class="psm-search psm-search--block">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" class="psm-input" onkeyup="filterList(this, 'list-session')" placeholder="Search by course code, name, or date&hellip;">
                    </div>
                    <div class="psm-select-list" id="list-session">
                        <?php while($row = mysqli_fetch_assoc($sessions_result)): ?>
                            <div class="psm-select-list__item" onclick="toggleItem('session', '<?= $row['session_id'] ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['course_code']) ?> - <?= htmlspecialchars($row['course_name']) ?></div>
                                <div class="psm-select-list__sub">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                    <?= date('d F Y', strtotime($row['exam_date'])) ?>
                                </div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No sessions found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Course Summary -->
                <div id="param-course" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Course(s)</h3>
                    <div class="psm-search psm-search--block">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" class="psm-input" onkeyup="filterList(this, 'list-course')" placeholder="Search course code or name&hellip;">
                    </div>
                    <div class="psm-select-list" id="list-course">
                        <?php while($row = mysqli_fetch_assoc($courses_result)): ?>
                            <div class="psm-select-list__item" onclick="toggleItem('course', '<?= htmlspecialchars($row['course_code'], ENT_QUOTES) ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['course_code']) ?></div>
                                <div class="psm-select-list__sub"><?= htmlspecialchars($row['course_name']) ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No courses found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Student Audit -->
                <div id="param-student" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Student(s)</h3>
                    <div class="psm-search psm-search--block">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" class="psm-input" onkeyup="filterList(this, 'list-student')" placeholder="Search matric number or name&hellip;">
                    </div>
                    <div class="psm-select-list" id="list-student">
                        <?php while($row = mysqli_fetch_assoc($students_result)): ?>
                            <div class="psm-select-list__item" onclick="toggleItem('student', '<?= htmlspecialchars($row['matric_id'], ENT_QUOTES) ?>', this)">
                                <div class="psm-select-list__title"><?= htmlspecialchars($row['matric_id']) ?></div>
                                <div class="psm-select-list__sub"><?= htmlspecialchars($row['name']) ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="psm-select-list__empty" style="display: none;">No students found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Faculty / Master Overview -->
                <div id="param-faculty" class="psm-panel psm-panel--pad psm-reveal">
                    <h3 class="psm-panel__title">Select Faculty Scope</h3>
                    <div class="psm-search psm-search--block">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" class="psm-input" onkeyup="filterList(this, 'list-faculty')" placeholder="Search faculty name&hellip;">
                    </div>
                    <div class="psm-select-list" id="list-faculty">
                        <?php foreach($faculties as $code => $name): ?>
                            <div class="psm-select-list__item" onclick="toggleItem('faculty', '<?= $code ?>', this)">
                                <div class="psm-select-list__title"><?= $code === 'ALL' ? 'Entire University' : $code ?></div>
                                <div class="psm-select-list__sub"><?= $name ?></div>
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

            // When viewing a single session report, route straight to generate-report.php?session_id=...&view=1 in a new tab (matching notification.php & dashboard.php)
            const selectedItems = requiredValue.split(',').filter(Boolean);
            if (type === 'session' && selectedItems.length === 1) {
                e.preventDefault();
                const sid = encodeURIComponent(selectedItems[0]);
                window.open(`generate-report.php?session_id=${sid}&view=1`, '_blank', 'noopener');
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