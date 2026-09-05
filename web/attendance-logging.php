<?php
    require_once "db.php";
    include "auth.php";

    // --- REAL DATABASE FETCH (Filtered by 'ended' sessions) ---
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
              WHERE LOWER(es.status) = 'ended'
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
            $page_title = "Attendance Logging";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <?php if (isset($_GET['status']) && $_GET['status'] == 'deleted'): ?>
                <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;">
                    Attendance record successfully deleted.
                </div>
            <?php endif; ?>
            
            <?php if (isset($_GET['status']) && $_GET['status'] == 'updated'): ?>
                <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;">
                    Attendance record successfully updated.
                </div>
            <?php endif; ?>

            <!-- Filters & Search Bar -->
            <div class="filter-bar" style="margin-bottom: 1.5rem;">
                <div class="search-container">
                    <svg class="search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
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
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($records as $record): ?>
                            <!-- Attach data-date for JS filtering -->
                            <tr class="record-row" data-date="<?= $record['timestamp'] ? date('Y-m-d', strtotime($record['timestamp'])) : '' ?>">
                                <td class="record-name font-medium"><?= htmlspecialchars($record['name']) ?></td>
                                <td class="record-matric" style="color: var(--text-muted);"><?= strtoupper(htmlspecialchars($record['matric_id'])) ?></td>
                                <td class="record-exam">
                                    <strong style="color: var(--primary-blue);"><?= htmlspecialchars($record['course_code']) ?></strong><br>
                                    <span style="font-size: 0.85rem; color: var(--text-muted);"><?= htmlspecialchars($record['course_name']) ?></span>
                                </td>
                                <td>
                                    <?php 
                                        if ($record['timestamp']) {
                                            echo date("g:i:s A", strtotime($record['timestamp']));
                                        } else {
                                            echo "-";
                                        }
                                    ?>
                                </td>
                                <td>
                                    <?php if(strtolower($record['status']) == 'attend' || strtolower($record['status']) == 'present'): ?>
                                        <span class="status-pill status-success">Attend</span>
                                    <?php else: ?>
                                        <span class="status-pill status-warning"><?= htmlspecialchars($record['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right">
                                    <div class="action-buttons" style="display: flex; gap: 0.5rem; justify-content: flex-end;">
                                        <!-- Edit Icon -->
                                        <a href="edit-attendance.php?id=<?= $record['record_id'] ?>" class="btn-icon btn-edit" title="Edit Record" style="color: #2563eb; background: #eff6ff; padding: 0.4rem; border-radius: 0.3rem; display: inline-flex; text-decoration: none;">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                        </a>
                                        <!-- Delete Icon -->
                                        <button onclick="deleteRecord(<?= $record['record_id'] ?>)" class="btn-icon btn-delete" title="Delete Record" style="color: #dc2626; background: #fef2f2; padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; display: inline-flex;">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    </div>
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