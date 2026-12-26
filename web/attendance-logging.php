<?php
    require_once "db.php";
    include "auth.php";

    // --- REAL DATABASE FETCH (Filtered by 'ended' sessions + optional semester) ---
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
              JOIN course c ON es.course_code = c.course_code
              WHERE LOWER(es.status) = 'ended'{$sem_where}
              ORDER BY ar.timestamp DESC";
              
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
    <title>Attendance Logging - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">
    <script src="js/sidebar.js"></script>
    <script src="js/attendance-logging.js"></script>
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

            <?php if (isset($_GET['status']) && $_GET['status'] == 'deleted'): ?>
                <div class="psm-alert psm-alert--success" role="status">
                    Attendance record successfully deleted.
                </div>
            <?php endif; ?>
            
            <?php if (isset($_GET['status']) && $_GET['status'] == 'updated'): ?>
                <div class="psm-alert psm-alert--success" role="status">
                    Attendance record successfully updated.
                </div>
            <?php endif; ?>

            <!-- Filters & Search Bar -->
            <div class="psm-toolbar">
                <div class="psm-search" style="min-width: 280px; max-width: 400px; width: 100%;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="psm-input" placeholder="Search name, matric, or exam&hellip;" aria-label="Search attendance records by name, matric number or exam">
                </div>
                <select id="semesterFilter" class="psm-select" aria-label="Filter by semester" style="width: auto; min-width: 195px; height: 38px;" onchange="window.location.href = this.value ? ('attendance-logging.php?sem_id=' + encodeURIComponent(this.value)) : 'attendance-logging.php'">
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

            <!-- Attendance Data Table -->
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
                                <th class="psm-table__actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($records as $record): ?>
                            <!-- Attach data-date for JS filtering -->
                            <tr class="record-row" data-date="<?= $record['timestamp'] ? date('Y-m-d', strtotime($record['timestamp'])) : '' ?>">
                                <td class="record-name"><?= htmlspecialchars($record['name']) ?></td>
                                <td class="record-matric"><?= strtoupper(htmlspecialchars($record['matric_id'])) ?></td>
                                <td class="record-exam">
                                    <span class="record-exam-code"><?= htmlspecialchars($record['course_code']) ?></span>
                                    <span class="record-exam-name"><?= htmlspecialchars($record['course_name']) ?></span>
                                </td>
                                <td class="record-time psm-u-nums">
                                    <?php 
                                        if ($record['timestamp']) {
                                            echo date("g:i:s A", strtotime($record['timestamp']));
                                        } else {
                                            echo "-";
                                        }
                                    ?>
                                </td>
                                <td class="record-leave-time psm-u-nums">
                                    <?= !empty($record['leave_time']) ? date("g:i:s A", strtotime($record['leave_time'])) : "-" ?>
                                </td>
                                <td>
                                    <?php if(strtolower($record['status']) == 'attend' || strtolower($record['status']) == 'present'): ?>
                                        <span class="psm-status psm-status--success">Attend</span>
                                    <?php else: ?>
                                        <span class="psm-status psm-status--warning"><?= htmlspecialchars($record['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="psm-table__actions">
                                    <div class="action-buttons">
                                        <!-- Edit Icon -->
                                        <a href="edit-attendance.php?id=<?= $record['record_id'] ?>" class="psm-btn psm-btn--icon psm-btn--ghost-brand" title="Edit record" aria-label="Edit attendance record for <?= htmlspecialchars($record['name']) ?>">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                        </a>
                                        <!-- Delete Icon -->
                                        <button type="button" onclick="deleteRecord(<?= $record['record_id'] ?>)" class="psm-btn psm-btn--icon psm-btn--ghost-danger" title="Delete record" aria-label="Delete attendance record for <?= htmlspecialchars($record['name']) ?>">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </div>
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
