<?php
    require_once "db.php";
    include "auth.php";

    // --- REAL DATABASE FETCH ---
    // Invigilators typically need to manage 'active' or recently 'ended' exams
    ensure_attendance_leave_column($conn);

    $all_semesters = [];
    $sem_all_res = mysqli_query($conn, "SELECT semester_id, academic_year, semester_no FROM semester ORDER BY academic_year DESC, semester_no DESC");
    if ($sem_all_res) {
        while ($sr = mysqli_fetch_assoc($sem_all_res)) {
            $all_semesters[] = $sr;
        }
    }
    $selected_sem_id = isset($_GET['sem_id']) ? intval($_GET['sem_id']) : 0;
    $sem_where = ($selected_sem_id > 0)
        ? " AND EXISTS (SELECT 1 FROM course_section cs WHERE cs.course_code = es.course_code AND cs.semester_id = {$selected_sem_id})"
        : "";

    $query = "SELECT 
                ar.record_id, 
                u.name, 
                s.matric_id, 
                es.course_code, 
                ar.timestamp, 
                ar.leave_time,
                ar.status,
                c.course_name
              FROM attendance_record ar
              JOIN student s ON ar.matric_id = s.matric_id
              JOIN users u ON s.user_id = u.user_id
              JOIN exam_session es ON ar.session_id = es.session_id
              JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
              JOIN course c ON es.course_code = c.course_code
              WHERE LOWER(es.status) IN ('active', 'ended'){$sem_where}
              ORDER BY hs.exam_date DESC, hs.start_time DESC, u.name ASC";
              
    $result = mysqli_query($conn, $query);
    $records = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $records[] = $row;
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invigilator Attendance - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">

    <script src="js/sidebar.js"></script>
    <script src="js/attendance-logging.js"></script> <script>
        document.addEventListener('DOMContentLoaded', function() {
            const checkboxes = document.querySelectorAll('.manual-tick-checkbox');

            checkboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const recordId = this.getAttribute('data-record-id');
                    const isChecked = this.checked ? 1 : 0;
                    
                    const tr = this.closest('tr');
                    const statusCell = tr.querySelector('.status-cell');
                    const timeCell = tr.querySelector('.time-cell');

                    // Send AJAX request to update the database silently
                    fetch('update-attendance-ajax.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: `record_id=${recordId}&is_checked=${isChecked}`
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            // Update the UI dynamically
                            if (isChecked) {
                                statusCell.innerHTML = '<span class="psm-status psm-status--success">Attend</span>';
                                timeCell.textContent = data.timestamp_display;
                            } else {
                                statusCell.innerHTML = '<span class="psm-status psm-status--warning">Absent</span>';
                                timeCell.textContent = 'N/A';
                            }
                        } else {
                            PSM.alert("Failed to update attendance: " + data.error);
                            this.checked = !isChecked; // Revert checkbox
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        PSM.alert("A network error occurred.");
                        this.checked = !isChecked; // Revert checkbox
                    });
                });
            });
        });
    </script>

    <style>
        /* Custom styling for the manual tick checkbox */
        .manual-tick-checkbox {
            width: 1.5rem;
            height: 1.5rem;
            cursor: pointer;
            accent-color: var(--psm-primary);
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Attendance Logging";
            include "topbar.php"; 
        ?>

        <main class="content-area">

            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 280px; max-width: 400px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search name, matric, or exam&hellip;" aria-label="Search attendance records by name, matric number or exam">
                </div>
                <select id="semesterFilter" class="psm-select" aria-label="Filter by semester" style="width: auto; min-width: 195px; height: 38px;" onchange="window.location.href = this.value ? ('attendance-logging-invigilator.php?sem_id=' + encodeURIComponent(this.value)) : 'attendance-logging-invigilator.php'">
                    <option value="">All Semesters</option>
                    <?php foreach ($all_semesters as $sem_opt): ?>
                        <option value="<?= intval($sem_opt['semester_id']) ?>" <?= intval($sem_opt['semester_id']) === $selected_sem_id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($sem_opt['academic_year']) ?> &mdash; Sem <?= htmlspecialchars($sem_opt['semester_no']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="psm-toolbar__spacer"></span>
                <span class="psm-u-subtle"><?= count($records) ?> record<?= count($records) === 1 ? '' : 's' ?></span>
            </div>

            <div class="psm-panel">
                <div class="psm-table-wrap">
                    <table class="psm-table" id="attendanceTable">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Matric No</th>
                                <th>Exam</th>
                                <th>Time Entry</th>
                                <th>Time Exit</th>
                                <th>Status</th>
                                <th class="psm-u-center">Manual Tick</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($records as $record): ?>
                            <?php 
                                $is_present = (strtolower($record['status']) == 'attend' || strtolower($record['status']) == 'present'); 
                            ?>
                            <tr class="record-row" data-date="<?= $record['timestamp'] ? date('Y-m-d', strtotime($record['timestamp'])) : '' ?>">
                                <td class="record-name"><?= htmlspecialchars($record['name']) ?></td>
                                <td class="record-matric psm-u-mono"><?= htmlspecialchars($record['matric_id']) ?></td>
                                <td class="record-exam"><?= htmlspecialchars($record['course_code']) ?> <?= htmlspecialchars($record['course_name']) ?></td>
                                <td class="time-cell psm-u-nums">
                                    <?= $record['timestamp'] ? date("g:i:s A", strtotime($record['timestamp'])) : "N/A" ?>
                                </td>
                                <td class="leave-time-cell psm-u-nums">
                                    <?= !empty($record['leave_time']) ? date("g:i:s A", strtotime($record['leave_time'])) : "-" ?>
                                </td>
                                <td class="status-cell">
                                    <?php if($is_present): ?>
                                        <span class="psm-status psm-status--success">Attend</span>
                                    <?php else: ?>
                                        <span class="psm-status psm-status--warning">Absent</span>
                                    <?php endif; ?>
                                </td>
                                <td class="psm-u-center">
                                    <input type="checkbox" 
                                           class="manual-tick-checkbox" 
                                           data-record-id="<?= $record['record_id'] ?>" 
                                           aria-label="Mark attendance manually for <?= htmlspecialchars($record['name']) ?>"
                                           <?= $is_present ? 'checked' : '' ?> >
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="psm-empty hidden">
                    <p class="psm-empty__text">No attendance records found matching your filters.</p>
                </div>
            </div>

        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>
