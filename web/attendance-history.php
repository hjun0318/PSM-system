<?php
    require_once "db.php";
    include "auth.php";
    $matric_id = $_SESSION['matric_id'];

    // --- REAL DATABASE FETCH (Filtered by 'ended' sessions) ---
    $query = "SELECT 
                ar.record_id,
                u.name, 
                s.matric_id AS s_matric_id,
                es.course_code, 
                ar.timestamp, 
                ar.status,
                c.course_name
              FROM attendance_record ar
              JOIN student s ON ar.matric_id = s.matric_id
              JOIN users u ON s.user_id = u.user_id
              JOIN exam_session es ON ar.session_id = es.session_id
              JOIN course c ON es.course_code = c.course_code
              WHERE LOWER(es.status) = 'ended' AND s.matric_id = '$matric_id'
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Attendance Logging - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/attendance-logging.css">

    <script src="js/sidebar.js"></script>
    <script src="js/attendance-logging.js"></script>
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Attendance History";
            include "topbar.php"; 
        ?>

        <main class="content-area">

            <!-- Filters & Search Bar -->
            <div class="filter-bar">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <!-- Integrated Exam Search -->
                    <input type="text" id="searchInput" class="search-input" placeholder="Search name, matric, or exam...">
                </div>
            </div>

            <!-- Attendance Data Table -->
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
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($records as $record): ?>
                                <!-- Attach data-date for JS filtering -->
                                <tr class="record-row" data-date="<?= $record['timestamp'] ? date('Y-m-d', strtotime($record['timestamp'])) : '' ?>">
                                    <td class="record-name"><?= htmlspecialchars($record['name']) ?></td>
                                    <td class="record-matric"><?= strtoupper(htmlspecialchars($record['s_matric_id'])) ?></td>
                                    <td class="record-exam"><?= htmlspecialchars($record['course_code']) ?> <?= htmlspecialchars($record['course_name']) ?></td>
                                    <td>
                                        <?php 
                                            if ($record['timestamp']) {
                                                echo date("g:i:s A", strtotime($record['timestamp']));
                                            } else {
                                                echo "N/A";
                                            }
                                        ?>
                                    </td>
                                    <td>
                                        <?php if(strtolower($record['status']) == 'attend' || strtolower($record['status']) == 'present'): ?>
                                            <span class="status-pill status-success"><?= htmlspecialchars($record['status']) ?></span>
                                        <?php else: ?>
                                            <span class="status-pill status-warning"><?= htmlspecialchars($record['status']) ?></span>
                                        <?php endif; ?>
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