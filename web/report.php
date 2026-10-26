<?php
    require_once "db.php";
    include "auth.php";

    if (!in_array(strtolower($_SESSION['role']), ['admin', 'administrator'])) {
        header("Location: dashboard.php");
        exit();
    }

    $sessions_query = "SELECT es.session_id, es.course_code, c.course_name, es.exam_date 
                       FROM exam_session es 
                       JOIN course c ON es.course_code = c.course_code 
                       WHERE LOWER(es.status) = 'ended' 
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports & Analytics - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>

    <style>
        .page-header { margin-bottom: 2rem; }
        .page-title { font-size: 1.5rem; font-weight: 700; color: #111827; margin: 0; }
        .page-subtitle { color: #6b7280; font-size: 0.95rem; margin-top: 0.25rem; }

        .report-types-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 1.5rem;
            margin-bottom: 2rem;
        }
        .report-card {
            background: #ffffff; border: 2px solid #e5e7eb; border-radius: 1rem;
            padding: 1.5rem; cursor: pointer; transition: all 0.2s ease; position: relative; overflow: hidden;
        }
        .report-card:hover { border-color: #93c5fd; background: #f8fafc; transform: translateY(-2px); }
        .report-card.active { border-color: #2563eb; background: #eff6ff; box-shadow: 0 4px 6px -1px rgba(37, 99, 235, 0.1); }
        .report-card.active::before { content: ''; position: absolute; top: 0; left: 0; right: 0; height: 4px; background: #2563eb; }
        
        .report-icon {
            width: 48px; height: 48px; background: #f3f4f6; color: #4b5563; border-radius: 0.75rem;
            display: flex; align-items: center; justify-content: center; margin-bottom: 1rem; transition: all 0.2s;
        }
        .report-card.active .report-icon { background: #bfdbfe; color: #1e40af; }
        .report-title { font-size: 1.05rem; font-weight: 700; color: #111827; margin: 0 0 0.5rem 0; }
        .report-desc { font-size: 0.85rem; color: #6b7280; margin: 0; line-height: 1.4; }

        .parameters-container {
            background: #ffffff; border: 1px solid #e5e7eb; border-radius: 1rem;
            padding: 2rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); display: none;
        }
        .parameters-container.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

        .search-bar-wrapper {
            position: relative; margin-bottom: 1rem; max-width: 100%;
        }
        .search-bar-wrapper input {
            width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid #d1d5db;
            border-radius: 0.5rem; font-size: 0.95rem; outline: none; box-sizing: border-box;
        }
        .search-bar-wrapper input:focus { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,0.1); }
        .search-bar-wrapper svg {
            position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: #9ca3af;
        }

        .selection-list {
            border: 1px solid #e5e7eb; border-radius: 0.5rem; max-height: 350px; overflow-y: auto; background: #fafafa;
        }
        .list-item {
            padding: 1rem; border-bottom: 1px solid #e5e7eb; cursor: pointer; display: flex; flex-direction: column; transition: all 0.1s; background: #ffffff; position: relative;
        }
        .list-item:last-child { border-bottom: none; }
        .list-item:hover { background: #f3f4f6; }
        
        /* Multi-Select Styling */
        .list-item.selected { background: #eff6ff; border-left: 4px solid #2563eb; padding-left: calc(1rem - 4px); }
        .list-item.selected::after {
            content: '✓';
            position: absolute;
            right: 1.5rem;
            top: 50%;
            transform: translateY(-50%);
            color: #2563eb;
            font-size: 1.25rem;
            font-weight: 700;
        }
        
        .list-item-title { font-weight: 700; color: #111827; font-size: 0.95rem; margin-bottom: 0.2rem; padding-right: 2rem; }
        .list-item-sub { font-size: 0.85rem; color: #6b7280; display: flex; align-items: center; gap: 0.35rem; }

        .empty-results { padding: 2rem; text-align: center; color: #6b7280; display: none; }

        .action-footer {
            margin-top: 2rem; padding-top: 1.5rem; border-top: 1px solid #e5e7eb; display: flex; justify-content: flex-end;
        }
        .btn-generate {
            background: #2563eb; color: #ffffff; border: none; padding: 0.75rem 2rem;
            border-radius: 0.5rem; font-weight: 600; font-size: 1rem; cursor: pointer;
            display: flex; align-items: center; gap: 0.5rem; transition: background 0.2s;
        }
        .btn-generate:hover { background: #1d4ed8; }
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
            <div class="page-header">
                <h1 class="page-title">Generate Official Reports</h1>
                <p class="page-subtitle">Select a report format and configure the parameters to generate a downloadable PDF. You may select multiple items to combine into a single report.</p>
            </div>

            <div class="report-types-grid">
                <div class="report-card" onclick="selectReportType('session', this)">
                    <div class="report-icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    </div>
                    <h3 class="report-title">Single Session</h3>
                    <p class="report-desc">Attendance list & security alerts for one or more specific exam sessions.</p>
                </div>

                <div class="report-card" onclick="selectReportType('course', this)">
                    <div class="report-icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                    </div>
                    <h3 class="report-title">Course Summary</h3>
                    <p class="report-desc">Attendance statistics across all sections for one or multiple courses.</p>
                </div>

                <div class="report-card" onclick="selectReportType('student', this)">
                    <div class="report-icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                    </div>
                    <h3 class="report-title">Student Audit</h3>
                    <p class="report-desc">Detailed attendance history and recognition logs for selected students.</p>
                </div>

                <div class="report-card" onclick="selectReportType('faculty', this)">
                    <div class="report-icon">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                    </div>
                    <h3 class="report-title">Faculty / Master</h3>
                    <p class="report-desc">Overview of course attendance rates grouped by selected faculties.</p>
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
                <div id="param-session" class="parameters-container">
                    <h3 style="margin: 0 0 1rem 0; font-size: 1.1rem; color: #111827;">Select Completed Session(s)</h3>
                    <div class="search-bar-wrapper">
                        <svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" onkeyup="filterList(this, 'list-session')" placeholder="Search by course code, name, or date...">
                    </div>
                    <div class="selection-list" id="list-session">
                        <?php while($row = mysqli_fetch_assoc($sessions_result)): ?>
                            <div class="list-item" onclick="toggleItem('session', '<?= $row['session_id'] ?>', this)">
                                <div class="list-item-title"><?= htmlspecialchars($row['course_code']) ?> - <?= htmlspecialchars($row['course_name']) ?></div>
                                <div class="list-item-sub">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="14" height="14"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                    <?= date('d F Y', strtotime($row['exam_date'])) ?>
                                </div>
                            </div>
                        <?php endwhile; ?>
                        <div class="empty-results">No sessions found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Course Summary -->
                <div id="param-course" class="parameters-container">
                    <h3 style="margin: 0 0 1rem 0; font-size: 1.1rem; color: #111827;">Select Course(s)</h3>
                    <div class="search-bar-wrapper">
                        <svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" onkeyup="filterList(this, 'list-course')" placeholder="Search course code or name...">
                    </div>
                    <div class="selection-list" id="list-course">
                        <?php while($row = mysqli_fetch_assoc($courses_result)): ?>
                            <div class="list-item" onclick="toggleItem('course', '<?= $row['course_code'] ?>', this)">
                                <div class="list-item-title"><?= htmlspecialchars($row['course_code']) ?></div>
                                <div class="list-item-sub"><?= htmlspecialchars($row['course_name']) ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="empty-results">No courses found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Student Audit -->
                <div id="param-student" class="parameters-container">
                    <h3 style="margin: 0 0 1rem 0; font-size: 1.1rem; color: #111827;">Select Student(s)</h3>
                    <div class="search-bar-wrapper">
                        <svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" onkeyup="filterList(this, 'list-student')" placeholder="Search matric number or name...">
                    </div>
                    <div class="selection-list" id="list-student">
                        <?php while($row = mysqli_fetch_assoc($students_result)): ?>
                            <div class="list-item" onclick="toggleItem('student', '<?= $row['matric_id'] ?>', this)">
                                <div class="list-item-title"><?= htmlspecialchars($row['matric_id']) ?></div>
                                <div class="list-item-sub"><?= htmlspecialchars($row['name']) ?></div>
                            </div>
                        <?php endwhile; ?>
                        <div class="empty-results">No students found matching your search.</div>
                    </div>
                </div>

                <!-- Parameters for Faculty / Master Overview -->
                <div id="param-faculty" class="parameters-container">
                    <h3 style="margin: 0 0 1rem 0; font-size: 1.1rem; color: #111827;">Select Faculty Scope</h3>
                    <div class="search-bar-wrapper">
                        <svg viewBox="0 0 24 24" width="18" height="18"><path fill="currentColor" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" onkeyup="filterList(this, 'list-faculty')" placeholder="Search faculty name...">
                    </div>
                    <div class="selection-list" id="list-faculty">
                        <?php foreach($faculties as $code => $name): ?>
                            <div class="list-item" onclick="toggleItem('faculty', '<?= $code ?>', this)">
                                <div class="list-item-title"><?= $code === 'ALL' ? 'Entire University' : $code ?></div>
                                <div class="list-item-sub"><?= $name ?></div>
                            </div>
                        <?php endforeach; ?>
                        <div class="empty-results">No faculties found matching your search.</div>
                    </div>
                </div>

                <div id="actionFooter" class="action-footer" style="display: none;">
                    <button type="submit" class="btn-generate" id="btnGenerate">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        Generate PDF Report (<span id="selectionCount">0</span>)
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
            document.querySelectorAll('.report-card').forEach(card => card.classList.remove('active'));
            document.querySelectorAll('.parameters-container').forEach(container => container.classList.remove('active'));
            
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
            document.getElementById('selectionCount').textContent = selections[type].size;
        }

        function filterList(inputElement, listId) {
            const filter = inputElement.value.toLowerCase();
            const listContainer = document.getElementById(listId);
            const items = listContainer.querySelectorAll('.list-item');
            const emptyState = listContainer.querySelector('.empty-results');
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

            if (visibleCount === 0) {
                emptyState.style.display = 'block';
            } else {
                emptyState.style.display = 'none';
            }
        }

        document.getElementById('reportForm').addEventListener('submit', function(e) {
            const type = document.getElementById('selectedReportType').value;
            const requiredValue = document.getElementById('val_' + type).value;

            if (!requiredValue) {
                e.preventDefault();
                alert("Please select at least one item before generating the report.");
            }
        });
    </script>
</body>
</html>