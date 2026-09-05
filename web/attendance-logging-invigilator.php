<?php
    require_once "db.php";
    include "auth.php";

    // --- REAL DATABASE FETCH ---
    // Invigilators typically need to manage 'active' or recently 'ended' exams
    $query = "SELECT 
                ar.record_id, 
                u.name, 
                s.matric_id, 
                es.course_code, 
                ar.timestamp, 
                ar.status,
                c.course_name
              FROM attendance_record ar
              JOIN student s ON ar.matric_id = s.matric_id
              JOIN users u ON s.user_id = u.user_id
              JOIN exam_session es ON ar.session_id = es.session_id
              JOIN course c ON es.course_code = c.course_code
              WHERE LOWER(es.status) IN ('active', 'ended')
              ORDER BY es.exam_date DESC, es.start_time DESC, u.name ASC";
              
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invigilator Attendance - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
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
                                statusCell.innerHTML = '<span class="status-pill status-success">Attend</span>';
                                timeCell.textContent = data.timestamp_display;
                            } else {
                                statusCell.innerHTML = '<span class="status-pill status-warning">Absent</span>';
                                timeCell.textContent = 'N/A';
                            }
                        } else {
                            alert("Failed to update attendance: " + data.error);
                            this.checked = !isChecked; // Revert checkbox
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert("A network error occurred.");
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
            accent-color: var(--primary-blue);
        }
        .text-center { text-align: center !important; }
    </style>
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

            <div class="filter-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" class="search-input" placeholder="Search name, matric, or exam...">
                </div>
            </div>

            <div class="table-card">
                <div class="table-responsive">
                    <table class="data-table" id="attendanceTable">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Matric No</th>
                                <th>Exam</th>
                                <th>Time Entry</th>
                                <th>Status</th>
                                <th class="text-center">Manual Tick</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($records as $record): ?>
                            <?php 
                                $is_present = (strtolower($record['status']) == 'attend' || strtolower($record['status']) == 'present'); 
                            ?>
                            <tr class="record-row" data-date="<?= $record['timestamp'] ? date('Y-m-d', strtotime($record['timestamp'])) : '' ?>">
                                <td class="record-name"><?= htmlspecialchars($record['name']) ?></td>
                                <td class="record-matric"><?= htmlspecialchars($record['matric_id']) ?></td>
                                <td class="record-exam"><?= htmlspecialchars($record['course_code']) ?> <?= htmlspecialchars($record['course_name']) ?></td>
                                <td class="time-cell">
                                    <?= $record['timestamp'] ? date("g:i:s A", strtotime($record['timestamp'])) : "N/A" ?>
                                </td>
                                <td class="status-cell">
                                    <?php if($is_present): ?>
                                        <span class="status-pill status-success">Attend</span>
                                    <?php else: ?>
                                        <span class="status-pill status-warning">Absent</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <input type="checkbox" 
                                           class="manual-tick-checkbox" 
                                           data-record-id="<?= $record['record_id'] ?>" 
                                           <?= $is_present ? 'checked' : '' ?> >
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <div id="noResults" class="empty-state hidden">
                    <p>No attendance records found matching your filters.</p>
                </div>
            </div>

        </main>
    </div>

</body>
</html>