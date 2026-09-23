<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: exam-session-management.php");
        exit();
    }
    $session_id = intval($_GET['id']);

    // Fetch active semester context
    $sem_query = "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_result = mysqli_query($conn, $sem_query);
    $active_sem = mysqli_fetch_assoc($sem_result);
    $active_sem_id = $active_sem ? $active_sem['semester_id'] : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    // 1. Fetch Exam Details, Automation Settings & Hall Layout (Including Sections)
    $exam_query = "
        SELECT es.*, c.course_name, eh.location, eh.layout_rows, eh.layout_cols,
        (SELECT GROUP_CONCAT(DISTINCT cs.section_code ORDER BY cs.section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = es.course_code AND cs.semester_id = ?) as sections
        FROM exam_session es
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        WHERE es.session_id = ?
    ";
    $stmt = mysqli_prepare($conn, $exam_query);
    mysqli_stmt_bind_param($stmt, "ii", $active_sem_id, $session_id);
    mysqli_stmt_execute($stmt);
    $exam_result = mysqli_stmt_get_result($stmt);
    $exam = mysqli_fetch_assoc($exam_result);
    
    if (!$exam) {
        die("Exam session not found.");
    }

    // --- FETCH ASSIGNED INVIGILATORS ---
    $inv_query = "SELECT u.name, si.role FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id JOIN users u ON i.user_id = u.user_id WHERE si.session_id = ?";
    $inv_stmt = mysqli_prepare($conn, $inv_query);
    mysqli_stmt_bind_param($inv_stmt, "i", $session_id);
    mysqli_stmt_execute($inv_stmt);
    $inv_res = mysqli_stmt_get_result($inv_stmt);
    $invigilators = [];
    while($row = mysqli_fetch_assoc($inv_res)){
        $invigilators[] = $row['name'] . ' (' . $row['role'] . ')';
    }
    $invigilator_str = count($invigilators) > 0 ? implode(' • ', $invigilators) : 'No Invigilators Assigned';
    mysqli_stmt_close($inv_stmt);

    // --- AUTO-HEAL MISSING RECORDS ---
    $heal_query = "
        INSERT INTO attendance_record (session_id, matric_id, status)
        SELECT ?, rc.matric_id, 'Absent'
        FROM registered_course rc
        WHERE rc.course_code = ? 
        AND rc.matric_id NOT IN (SELECT matric_id FROM attendance_record WHERE session_id = ?)
    ";
    $heal_stmt = mysqli_prepare($conn, $heal_query);
    mysqli_stmt_bind_param($heal_stmt, "isi", $session_id, $exam['course_code'], $session_id);
    mysqli_stmt_execute($heal_stmt);
    mysqli_stmt_close($heal_stmt);

    // 2. Fetch All Cameras & Detect Offline Status
    $all_cameras = [];
    $total_cameras = 0;
    $online_cameras = 0;
    
    if (!empty($exam['exam_hall_id'])) {
        $cam_query = "SELECT camera_id, rtsp, operational_status FROM camera WHERE exam_hall_id = ?";
        $cam_stmt = mysqli_prepare($conn, $cam_query);
        mysqli_stmt_bind_param($cam_stmt, "i", $exam['exam_hall_id']);
        mysqli_stmt_execute($cam_stmt);
        $cam_result = mysqli_stmt_get_result($cam_stmt);
        while ($c = mysqli_fetch_assoc($cam_result)) {
            $all_cameras[] = $c;
            $total_cameras++;
            if (strtolower($c['operational_status']) === 'active') {
                $online_cameras++;
            }
        }
        mysqli_stmt_close($cam_stmt);
    }

    // 3. Fetch Students Registered + Grid Positions + Sections (Safe column check)
    $column_check = mysqli_query($conn, "SHOW COLUMNS FROM registered_course LIKE 'section_id'");
    $has_section_col = mysqli_num_rows($column_check) > 0;

    if ($has_section_col) {
        $student_query = "
            SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number, cs.section_code
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            LEFT JOIN registered_course rc ON ar.matric_id = rc.matric_id AND rc.course_code = ?
            LEFT JOIN course_section cs ON rc.section_id = cs.section_id
            WHERE ar.session_id = ?
            ORDER BY cs.section_code ASC, u.name ASC
        ";
        $student_stmt = mysqli_prepare($conn, $student_query);
        mysqli_stmt_bind_param($student_stmt, "si", $exam['course_code'], $session_id);
    } else {
         $student_query = "
            SELECT ar.record_id, ar.status, ar.timestamp, u.name, u.user_id, s.matric_id,
                   esat.grid_row, esat.grid_col, esat.seat_number, NULL as section_code
            FROM attendance_record ar
            JOIN student s ON ar.matric_id = s.matric_id
            JOIN users u ON s.user_id = u.user_id
            LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
            WHERE ar.session_id = ?
            ORDER BY u.name ASC
        ";
        $student_stmt = mysqli_prepare($conn, $student_query);
        mysqli_stmt_bind_param($student_stmt, "i", $session_id);
    }
    mysqli_stmt_execute($student_stmt);
    $student_result = mysqli_stmt_get_result($student_stmt);
    
    $total_students = mysqli_num_rows($student_result);

    // 3.5 Fetch Overlapping Seats (Other Sessions)
    $other_seats_map = [];
    $overlap_query = "
        SELECT seat.grid_row, seat.grid_col, c.course_code 
        FROM exam_seat seat
        JOIN exam_session es ON seat.session_id = es.session_id
        JOIN course c ON es.course_code = c.course_code
        WHERE es.exam_hall_id = ? AND es.exam_date = ? 
        AND (es.start_time < ? AND es.end_time > ?) AND es.session_id != ?
    ";
    $overlap_stmt = mysqli_prepare($conn, $overlap_query);
    mysqli_stmt_bind_param($overlap_stmt, "isssi", $exam['exam_hall_id'], $exam['exam_date'], $exam['end_time'], $exam['start_time'], $session_id);
    mysqli_stmt_execute($overlap_stmt);
    $overlap_result = mysqli_stmt_get_result($overlap_stmt);
    while ($row = mysqli_fetch_assoc($overlap_result)) {
        $other_seats_map[$row['grid_row'] . '_' . $row['grid_col']] = $row['course_code'];
    }
    mysqli_stmt_close($overlap_stmt);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Exam Session</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    <style>
        /* --- HEADER & NAVIGATION --- */
        .page-header { display: flex; align-items: flex-start; gap: 1rem; margin-bottom: 1.5rem; }
        .back-btn { 
            display: flex; align-items: center; gap: 0.5rem; background: #ffffff; 
            border: 1px solid #d1d5db; padding: 0.5rem 1rem; border-radius: 9999px; 
            color: #111827; font-weight: 600; text-decoration: none; font-size: 0.95rem;
            transition: background 0.2s;
        }
        .back-btn:hover { background: #f3f4f6; }
        .exam-title { font-size: 1.75rem; font-weight: 700; color: #111827; margin: 0 0 0.5rem 0; line-height: 1.2; }
        .exam-meta { display: flex; align-items: center; gap: 1.5rem; color: #4b5563; font-size: 0.95rem; flex-wrap: wrap; }
        .meta-item { display: flex; align-items: center; gap: 0.4rem; }

        /* --- AUTOMATION SETTINGS --- */
        .automation-section { margin-bottom: 2rem; }
        .section-title { font-size: 1.1rem; font-weight: 700; color: #111827; margin-bottom: 1rem; }
        .automation-controls { display: flex; gap: 1rem; flex-wrap: wrap; }
        .control-pill {
            display: flex; align-items: center; gap: 1rem; background: #ffffff;
            border: 1px solid #d1d5db; padding: 0.5rem 1rem; border-radius: 9999px;
        }
        
        /* Toggle Switch CSS */
        .toggle-switch { position: relative; display: inline-block; width: 44px; height: 24px; }
        .toggle-switch input { opacity: 0; width: 0; height: 0; }
        .slider { 
            position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; 
            background-color: #d1d5db; transition: .3s; border-radius: 24px; 
        }
        .slider:before { 
            position: absolute; content: ""; height: 18px; width: 18px; 
            left: 3px; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%; 
        }
        .toggle-switch input:checked + .slider { background-color: #2563eb; }
        .toggle-switch input:checked + .slider:before { transform: translateX(20px); }
        
        .time-input {
            border: 1px solid #d1d5db; border-radius: 0.375rem; padding: 0.25rem 0.5rem;
            font-family: inherit; font-size: 0.9rem; color: #111827; outline: none;
        }

        /* --- LIVE MONITOR & BUTTONS --- */
        .monitor-card { background: #ffffff; border-radius: 1rem; border: 1px solid #e5e7eb; overflow: hidden; margin-bottom: 2rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .monitor-screen { background: #000000; width: 100%; min-height: 400px; display: flex; justify-content: center; align-items: center; }
        .monitor-controls { display: flex; justify-content: space-between; padding: 1rem 1.5rem; background: #ffffff; border-top: 1px solid #e5e7eb; }
        .btn-start {
            background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe;
            padding: 0.5rem 1.25rem; border-radius: 9999px; font-weight: 600; cursor: pointer;
            display: flex; align-items: center; gap: 0.4rem; transition: all 0.2s;
        }
        .btn-end {
            background: #ffffff; color: #dc2626; border: 1px solid #fecaca;
            padding: 0.5rem 1.25rem; border-radius: 9999px; font-weight: 600; cursor: pointer;
            display: flex; align-items: center; gap: 0.4rem; transition: all 0.2s;
        }

        /* --- STATS GRID --- */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 2rem; }
        .stat-card {
            border-radius: 0.75rem; padding: 1.25rem; text-align: center; display: flex; flex-direction: column; gap: 0.25rem;
        }
        .stat-card.gray { background: #f9fafb; border: 1px solid #e5e7eb; }
        .stat-card.green { background: #dcfce7; border: 1px solid #bbf7d0; color: #166534; }
        .stat-card.red { background: #fef2f2; border: 1px solid #fecaca; color: #dc2626; }
        .stat-num { font-size: 1.75rem; font-weight: 700; }
        .stat-label { font-size: 0.9rem; font-weight: 500; }

        /* --- LOGS & ATTENTION --- */
        .log-box { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 0.75rem; padding: 1rem; margin-bottom: 2rem; max-height: 150px; overflow-y: auto; }
        .log-item { display: flex; align-items: center; gap: 0.5rem; font-size: 0.9rem; margin-bottom: 0.5rem; }
        .log-success { color: #16a34a; }
        .log-danger { color: #dc2626; }

        .attention-panel { background: #fef2f2; border: 2px solid #fca5a5; border-radius: 1rem; padding: 1.5rem; margin-bottom: 2rem; }
        .attention-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; }
        .attention-actions { display: flex; gap: 0.75rem; width: 100%; max-width: 400px; }
        .btn-verify { flex: 1; background: #dcfce7; color: #166534; border: none; padding: 0.6rem; border-radius: 9999px; font-weight: 600; cursor: pointer; }
        .btn-remove { flex: 1; background: #fee2e2; color: #dc2626; border: none; padding: 0.6rem; border-radius: 9999px; font-weight: 600; cursor: pointer; }

        /* --- TABLE --- */
        .custom-table { width: 100%; border-collapse: collapse; background: #ffffff; border-radius: 0.75rem; overflow: hidden; border: 1px solid #e5e7eb; }
        .custom-table th, .custom-table td { padding: 1rem; text-align: left; border-bottom: 1px solid #e5e7eb; }
        .custom-table th { background: #f9fafb; font-weight: 700; color: #111827; }
        .student-img-placeholder { width: 60px; height: 60px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; }

        /* --- LIVE SEAT MAP --- */
        .seat { width: 40px; height: 40px; border-radius: 0.35rem; display: flex; align-items: center; justify-content: center; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: transform 0.1s, opacity 0.2s; }
        .seat:hover { transform: scale(1.05); }
        .seat-verified { background: #dcfce7; border: 2px solid #22c55e; color: #166534; }
        .seat-absent { background: #fef2f2; border: 2px solid #ef4444; color: #b91c1c; }
        .seat-empty { background: #f3f4f6; border: 2px solid #d1d5db; color: #9ca3af; cursor: not-allowed; opacity: 0.6; }
        .seat.selected { box-shadow: 0 0 0 4px #bfdbfe; border-color: #3b82f6; }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Session Management";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            <!-- 1. Header & Meta Information -->
            <div class="page-header">
                <a href="exam-session-management.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    Back
                </a>
                <div>
                    <h1 class="exam-title">
                        <?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?>
                        <span style="font-size: 1.1rem; color: #2563eb; font-weight: 600; margin-left: 0.5rem; text-transform: uppercase;">
                            (<?= htmlspecialchars($academic_context_str) ?> | Sec <?= htmlspecialchars($exam['sections'] ?: 'None') ?>)
                        </span>
                    </h1>
                    <div class="exam-meta">
                        <div class="meta-item">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                            <?= date('j F Y', strtotime($exam['exam_date'])) ?>
                        </div>
                        <div class="meta-item">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($exam['start_time']))) ?> - <?= str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($exam['end_time']))) ?>
                        </div>
                        <div class="meta-item">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                            <?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?>
                        </div>
                        <div class="meta-item" title="Assigned Invigilators">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                            <?= htmlspecialchars($invigilator_str) ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. Automation Settings -->
            <div class="automation-section">
                <h3 class="section-title">Automation Settings</h3>
                <div class="automation-controls">
                    <!-- Auto-Start Toggle -->
                    <div class="control-pill">
                        <label class="toggle-switch">
                            <input type="checkbox" id="toggleAutoStart" class="auto-setting-trigger" <?= !empty($exam['is_auto_start']) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                        <span style="font-weight: 500; color: #374151;">Auto-Start</span>
                        <div style="display: flex; align-items: center; gap: 0.25rem; border: 1px solid #d1d5db; border-radius: 0.375rem; padding: 0.15rem 0.5rem; background: #fff;">
                            <input type="time" id="timeAutoStart" class="time-input auto-setting-trigger" value="<?= $exam['auto_start_time'] ?? date('H:i', strtotime($exam['start_time'] . ' - 15 minutes')) ?>" style="border: none; padding: 0;">
                        </div>
                    </div>

                    <!-- Auto-End Toggle -->
                    <div class="control-pill">
                        <label class="toggle-switch">
                            <!-- Assuming you might add is_auto_end in the DB, using a safe fallback here -->
                            <input type="checkbox" id="toggleAutoEnd" class="auto-setting-trigger" <?= !empty($exam['is_auto_end']) ? 'checked' : '' ?>>
                            <span class="slider"></span>
                        </label>
                        <span style="font-weight: 500; color: #374151;">Auto-End</span>
                        <div style="display: flex; align-items: center; gap: 0.25rem; border: 1px solid #d1d5db; border-radius: 0.375rem; padding: 0.15rem 0.5rem; background: #fff;">
                            <input type="time" id="timeAutoEnd" class="time-input auto-setting-trigger" value="<?= $exam['auto_end_time'] ?? date('H:i', strtotime($exam['end_time'])) ?>" style="border: none; padding: 0;">
                        </div>
                    </div>
                </div>
            </div>

            <!-- 3. Live Exam Monitor & Controls -->
            <div class="automation-section">
                <h3 class="section-title">Live Exam Monitor</h3>
                <div class="monitor-card" style="display: flex; flex-direction: column;">
                    
                    <!-- Black Screen Camera Container -->
                    <div class="monitor-screen" id="cameraFeedContainer" style="max-height: 500px; overflow-y: auto; padding: 0.25rem;">
                        <?php if (strtolower($exam['status']) === 'active' && count($all_cameras) > 0): ?>
                            <div style="display: flex; flex-wrap: wrap; justify-content: center; width: 100%; height: 100%; gap: 0.25rem;">
                                <?php foreach ($all_cameras as $cam): ?>
                                    <div style="flex: 1 1 calc(50% - 0.25rem); max-width: 100%; min-height: 300px; background: #111; position: relative; display: flex; align-items: center; justify-content: center; border-radius: 0.5rem; overflow: hidden;">
                                        
                                        <!-- Camera Label -->
                                        <div style="position: absolute; top: 10px; left: 10px; background: rgba(0,0,0,0.6); color: white; padding: 4px 8px; border-radius: 4px; font-size: 0.75rem; font-weight: 600; font-family: monospace; z-index: 10;">
                                            CAM-<?= htmlspecialchars($cam['camera_id']) ?>
                                        </div>

                                        <?php if (strtolower($cam['operational_status']) === 'active'): ?>
                                            <img src="stream-proxy.php?cam=<?= $cam['camera_id'] ?>" style="width: 100%; height: 100%; object-fit: contain;" alt="Camera Stream" onerror="this.onerror=null; this.src='img/placeholder.jpg';">
                                        <?php else: ?>
                                            <!-- NO SIGNAL PLACEHOLDER -->
                                            <div style="color: #ef4444; text-align: center; font-family: monospace;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 0.5rem auto; opacity: 0.8;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 5.636a9 9 0 010 12.728m-2.828-9.9a5 5 0 010 7.072m-2.828-4.244a1 1 0 010-1.414m-2.828-4.244a5 5 0 000 7.072m-2.828-9.9a9 9 0 000 12.728"></path></svg>
                                                <div style="font-size: 1.1rem; font-weight: 700;">NO SIGNAL</div>
                                            </div>
                                        <?php endif; ?>

                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div style="color: #6b7280; font-weight: 500; text-align: center;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 1rem auto; opacity: 0.5;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg>
                                <p>Camera feed offline.</p>
                                <p style="font-size: 0.85rem;">Session is not active or no cameras are linked.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Action Buttons -->
                    <div class="monitor-controls" style="display: flex; justify-content: space-between; align-items: center; gap: 1rem;">
                        
                        <!-- Start Button -->
                        <?php if (strtolower($exam['status']) !== 'active' && strtolower($exam['status']) !== 'ended'): ?>
                            <form action="update-session.php" method="POST" style="margin: 0;" onsubmit="return confirmStart(<?= $total_cameras ?>, <?= $online_cameras ?>);">
                                <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                                <input type="hidden" name="action" value="start">
                                <button type="submit" class="btn-start">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    Start Session
                                </button>
                            </form>
                        <?php else: ?>
                            <button class="btn-start" disabled style="background: #f3f4f6; color: #9ca3af; border-color: #e5e7eb; cursor: not-allowed;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                Start Session
                            </button>
                        <?php endif; ?>

                        <!-- End Button -->
                        <form action="update-session.php" method="POST" style="margin: 0;" onsubmit="return confirm('Are you sure you want to end this exam session? The camera feed will be terminated immediately.');">
                            <input type="hidden" name="session_id" value="<?= $exam['session_id'] ?>">
                            <input type="hidden" name="action" value="end">
                            <?php if (strtolower($exam['status']) === 'active'): ?>
                                <button type="submit" class="btn-end">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                    End Session
                                </button>
                            <?php else: ?>
                                <button type="button" class="btn-end" disabled style="background: #f9fafb; color: #fca5a5; border-color: #fee2e2; cursor: not-allowed;">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 10a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1h-4a1 1 0 01-1-1v-4z"></path></svg>
                                    End Session
                                </button>
                            <?php endif; ?>
                        </form>

                    </div>

                    <!-- Camera Validation Logic -->
                    <script>
                        function confirmStart(totalCameras, onlineCameras) {
                            if (totalCameras > 0 && onlineCameras === 0) {
                                alert("Error: All cameras in this exam hall are currently offline.\n\nYou cannot start a session without at least one active camera.");
                                return false; // Blocks the form submission
                            }
                            if (totalCameras > 0 && onlineCameras < totalCameras) {
                                return confirm("Warning: " + (totalCameras - onlineCameras) + " camera(s) in this hall are currently OFFLINE.\n\nDo you want to ignore this and start the session anyway?");
                            }
                            return true; // Starts normally
                        }
                    </script>
                </div>
            </div>
            
            <?php
                $students_data = [];
                $grid_map = []; // Map for O(1) grid coordinate lookups
                $verified_count = 0;
                
                while($s = mysqli_fetch_assoc($student_result)){
                    $students_data[] = $s;
                    if(in_array(strtolower($s['status']), ['attend', 'present'])) {
                        $verified_count++;
                    }
                    if ($s['grid_row'] && $s['grid_col']) {
                        $grid_map[$s['grid_row'] . '_' . $s['grid_col']] = $s;
                    }
                }
                $not_detected_count = $total_students - $verified_count;
            ?>

            <!-- 4. Real-time Stats Grid -->
            <div class="stats-grid">
                <div class="stat-card gray">
                    <span class="stat-num"><?= $total_students ?></span>
                    <span class="stat-label">Total Students</span>
                </div>
                <div class="stat-card green">
                    <span class="stat-num" id="statVerified"><?= $verified_count ?></span>
                    <span class="stat-label">Verified</span>
                </div>
                <div class="stat-card gray">
                    <span class="stat-num" id="statNotDetected"><?= $not_detected_count ?></span>
                    <span class="stat-label">Not Detected</span>
                </div>
                <div class="stat-card red" id="statAttentionCard" style="display: none;">
                    <span class="stat-num" id="statAttentionCount">0</span>
                    <span class="stat-label">Attention</span>
                </div>
            </div>
            
            <!-- Recognition Event Log -->
            <div id="recognitionEventSection" style="margin-bottom: 2rem;">
                <h3 class="section-title">Recognition Event</h3>
                <div class="log-box" id="recognitionLogBox" style="background: #f8fafc; border: 1px solid #e2e8f0; max-height: 200px; overflow-y: auto; display: flex; flex-direction: column; gap: 0.75rem; padding: 1.25rem;">
                    <!-- Logs will be injected here by JS -->
                    <div style="color: #94a3b8; font-style: italic; text-align: center; font-size: 0.9rem;" id="emptyLogMsg">Waiting for camera recognition events...</div>
                </div>
            </div>

            <!-- 5. Security Alerts / Attention Panel -->
            <div id="attentionSection" style="display: none;">
                <h3 class="section-title" style="color: #dc2626;">Attention</h3>
                <div id="attentionContainer">
                    <!-- Javascript will inject unauthorized face cards here -->
                </div>
            </div>

            <!-- 5.5 LIVE SEAT MAP (NEW) -->
            <h3 class="section-title" style="margin-top: 1rem;">Live Seat Map</h3>
            <div class="seat-map-layout" style="display: flex; gap: 1.5rem; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 0.75rem; padding: 1.5rem; margin-bottom: 2rem; flex-wrap: wrap;">
                
                <div class="seat-map-main" id="liveSeatMapContainer" style="flex: 1; overflow-x: auto; min-width: 300px; padding-bottom: 1rem;">
                    
                    <!-- Color Legend -->
                    <div style="display: flex; gap: 1rem; margin-bottom: 1.5rem; padding: 0.75rem; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 0.5rem; flex-wrap: wrap; font-size: 0.85rem; font-weight: 500; color: #4b5563;">
                        <div style="display: flex; align-items: center; gap: 0.4rem;"><div style="width:16px; height:16px; border-radius:4px; background:#dcfce7; border:2px solid #22c55e;"></div> Verified</div>
                        <div style="display: flex; align-items: center; gap: 0.4rem;"><div style="width:16px; height:16px; border-radius:4px; background:#fef2f2; border:2px solid #ef4444;"></div> Absent</div>
                        <div style="display: flex; align-items: center; gap: 0.4rem;"><div style="width:16px; height:16px; border-radius:4px; background:#f3f4f6; border:2px dashed #9ca3af;"></div> Other Session</div>
                        <div style="display: flex; align-items: center; gap: 0.4rem;"><div style="width:16px; height:16px; border-radius:4px; background:#ffffff; border:2px solid #d1d5db;"></div> Empty</div>
                    </div>

                    <div style="display: grid; gap: 0.5rem; width: max-content; margin: 0 auto; grid-template-columns: repeat(<?= $exam['layout_cols'] ?? 0 ?>, 1fr);">
                        <?php 
                        $seatNum = 1;
                        $rows = $exam['layout_rows'] ?? 0;
                        $cols = $exam['layout_cols'] ?? 0;
                        for ($r = 1; $r <= $rows; $r++): 
                            for ($c = 1; $c <= $cols; $c++): 
                                $key = $r . '_' . $c;
                                
                                // State 1: Seat belongs to the current session
                                if (isset($grid_map[$key])): 
                                    $st = $grid_map[$key];
                                    $is_present = (strtolower($st['status']) == 'attend' || strtolower($st['status']) == 'present');
                                    $seat_class = $is_present ? 'seat-verified' : 'seat-absent';
                                    
                                    $json_data = htmlspecialchars(json_encode([
                                        'type' => 'current',
                                        'name' => $st['name'],
                                        'matric' => $st['matric_id'],
                                        'uid_token' => base64_encode($st['user_id']),
                                        'uid' => $st['user_id'],
                                        'seat' => $st['seat_number'],
                                        'course' => $exam['course_code'],
                                        'section' => $st['section_code'] ?? 'N/A'
                                    ]), ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <div class="seat <?= $seat_class ?>" onclick="showStudentInfo(this, <?= $json_data ?>)"><?= $seatNum ?></div>
                                
                                <?php 
                                // State 2: Seat belongs to another overlapping exam
                                elseif (isset($other_seats_map[$key])): 
                                    $course_code = $other_seats_map[$key];
                                    $json_data = htmlspecialchars(json_encode([
                                        'type' => 'other',
                                        'course' => $course_code
                                    ]), ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <div class="seat" style="background: #f3f4f6; border: 2px dashed #9ca3af; color: #6b7280;" onclick="showStudentInfo(this, <?= $json_data ?>)">-</div>
                                
                                <?php 
                                // State 3: Seat is completely empty
                                else: ?>
                                    <div class="seat" style="background: #ffffff; border: 2px solid #e5e7eb; color: #d1d5db; cursor: default;">-</div>
                                <?php endif; 
                                
                                $seatNum++;
                            endfor; 
                        endfor; ?>
                    </div>
                </div>

                <!-- Seat Map Sidebar Panel -->
                <div class="seat-sidebar" style="width: 250px; background: #ffffff; border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 1.25rem;">
                    <h3 id="infoSeatNumber" style="margin-top:0; color:#111827;">Select a seat</h3>
                    
                    <div id="infoProfileContainer" style="display: none;">
                        <div style="width: 120px; height: 120px; border-radius: 0.5rem; overflow: hidden; margin: 1rem auto; background: #f3f4f6; border: 1px solid #d1d5db; display: flex; align-items: center; justify-content: center;">
                            <img id="infoStudentPhoto" src="" style="width: 100%; height: 100%; object-fit: cover; display: none;" alt="Student">
                            <svg id="infoPhotoPlaceholder" fill="none" stroke="#9ca3af" viewBox="0 0 24 24" width="40" height="40"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                        </div>

                        <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Name:</p>
                        <p id="infoStudentName" style="color: #111827; font-weight: 500;">-</p>
                        
                        <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Matric Number:</p>
                        <p id="infoStudentMatric" style="color: #111827; font-weight: 500;">-</p>
                        
                        <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Section:</p>
                        <p id="infoStudentSection" style="color: #111827; font-weight: 500;">-</p>
                    </div>

                    <p style="color: #6b7280; font-size: 0.85rem; font-weight: 600; margin-top: 1rem; text-transform: uppercase;">Course Assigned:</p>
                    <p id="infoStudentCourse" style="color: #111827; font-weight: 500;">-</p>
                </div>
            </div>

            <!-- 6. Attendance List Table -->
            <h3 class="section-title">Attendance List</h3>
            <table class="custom-table" id="studentTable">
                <thead>
                    <tr>
                        <th>Reference Image</th>
                        <th>Capture Image</th>
                        <th>Name</th>
                        <th>Matric No</th>
                        <?php if($has_section_col): ?><th>Section</th><?php endif; ?>
                        <th>Time Entry</th>
                        <th>Status</th>
                        <th></th> <!-- Manual Tick Column -->
                    </tr>
                </thead>
                <tbody id="studentTableBody">
                    <?php if (count($students_data) > 0): ?>
                        <?php foreach($students_data as $student): ?>
                            <?php $is_present = (strtolower($student['status']) == 'attend' || strtolower($student['status']) == 'present'); ?>
                            <tr>
                                <td>
                                    <!-- Reference Image -->
                                    <div class="student-img-placeholder" style="overflow: hidden; padding: 0;">
                                        <img src="serve-image.php?t=<?= base64_encode($student['user_id']) ?>&file=reference/<?= $student['user_id'] ?>_reference.jpg" 
                                             onerror='this.onerror=null; this.parentElement.innerHTML="<svg fill=\"none\" stroke=\"#9ca3af\" viewBox=\"0 0 24 24\" width=\"24\" height=\"24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z\"></path></svg>";' 
                                             style="width: 100%; height: 100%; object-fit: cover;" alt="Reference">
                                    </div>
                                </td>
                                <td>
                                    <!-- Captured Image -->
                                    <div class="student-img-placeholder" style="overflow: hidden; padding: 0; <?= $is_present ? 'border-color: #2563eb;' : '' ?>">
                                        <?php if ($is_present): ?>
                                            <img src="serve-exam-image.php?sid=<?= $session_id ?>&file=<?= $student['user_id'] ?>.jpg&t=<?= time() ?>" 
                                                 style="width: 100%; height: 100%; object-fit: cover;" alt="Captured">
                                        <?php else: ?>
                                            <svg fill="none" stroke="#9ca3af" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td style="font-weight: 500;"><?= htmlspecialchars($student['name']) ?></td>
                                <td><?= htmlspecialchars($student['matric_id']) ?></td>
                                
                                <?php if($has_section_col): ?>
                                    <td><?= !empty($student['section_code']) ? 'Sec ' . htmlspecialchars($student['section_code']) : 'N/A' ?></td>
                                <?php endif; ?>

                                <td class="time-cell"><?= $student['timestamp'] ? date("g:i a.", strtotime($student['timestamp'])) : "N/A" ?></td>
                                <td class="status-cell"><?= $is_present ? 'Attend' : 'Absent' ?></td>
                                <td>
                                    <?php if (strtolower($exam['status']) === 'active'): ?>
                                        <input type="checkbox" 
                                               class="manual-tick-checkbox" 
                                               data-record-id="<?= $student['record_id'] ?>" 
                                               style="width: 1.5rem; height: 1.5rem; cursor: pointer;"
                                               <?= $is_present ? 'checked' : '' ?>>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="<?= $has_section_col ? '8' : '7' ?>" style="text-align: center; padding: 2rem; color: #6b7280;">No students registered for this course.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- JavaScript Engine -->
            <script>
                const SESSION_ID = <?= $session_id ?>;
                let currentStatus = '<?= strtolower($exam['status']) ?>';
                let selectedSeatEl = null;

                function showStudentInfo(seatEl, seatData) {
                    if (selectedSeatEl) selectedSeatEl.classList.remove('selected');
                    seatEl.classList.add('selected');
                    selectedSeatEl = seatEl;

                    const profileContainer = document.getElementById('infoProfileContainer');
                    const photoEl = document.getElementById('infoStudentPhoto');
                    const placeholder = document.getElementById('infoPhotoPlaceholder');
                    const seatNumLabel = document.getElementById('infoSeatNumber');

                    if (seatData.type === 'current') {
                        // Display student info for the current session
                        seatNumLabel.innerText = "Seat " + seatData.seat;
                        document.getElementById('infoStudentName').innerText = seatData.name;
                        document.getElementById('infoStudentMatric').innerText = seatData.matric;
                        document.getElementById('infoStudentCourse').innerText = seatData.course;
                        document.getElementById('infoStudentSection').innerText = seatData.section !== 'N/A' ? 'Sec ' + seatData.section : 'N/A';
                        
                        profileContainer.style.display = 'block';
                        
                        // --- DYNAMIC URL BUILDING ---
                        photoEl.src = `serve-image.php?t=${seatData.uid_token}&file=reference/${seatData.uid}_reference.jpg`;
                        
                        photoEl.style.display = 'block';
                        placeholder.style.display = 'none';
                        
                        photoEl.onerror = function() {
                            this.style.display = 'none';
                            placeholder.style.display = 'block';
                        };
                    } else if (seatData.type === 'other') {
                        // Hide student profile, show course occupation
                        seatNumLabel.innerText = "Occupied";
                        profileContainer.style.display = 'none';
                        document.getElementById('infoStudentCourse').innerText = seatData.course + " (Other Session)";
                    }
                }

                document.addEventListener('DOMContentLoaded', function() {
                    
                    // --- 1. Handle Automation Toggles ---
                    document.querySelectorAll('.auto-setting-trigger').forEach(el => {
                        el.addEventListener('change', function() {
                            const isAutoStart = document.getElementById('toggleAutoStart').checked ? 1 : 0;
                            const timeAutoStart = document.getElementById('timeAutoStart').value;
                            const isAutoEnd = document.getElementById('toggleAutoEnd').checked ? 1 : 0;
                            const timeAutoEnd = document.getElementById('timeAutoEnd').value;
                            
                            this.disabled = true;
                            
                            fetch('api-update-automation.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                body: `session_id=${SESSION_ID}&is_auto_start=${isAutoStart}&auto_start_time=${timeAutoStart}&is_auto_end=${isAutoEnd}&auto_end_time=${timeAutoEnd}`
                            })
                            .then(res => res.json())
                            .then(data => {
                                if (!data.success) alert("Failed to update automation settings.");
                            })
                            .catch(err => console.error("Error updating settings:", err))
                            .finally(() => { this.disabled = false; });
                        });
                    });

                    // --- 2. Handle Manual Checkbox Ticks ---
                    function attachCheckboxes() {
                        document.querySelectorAll('.manual-tick-checkbox').forEach(box => {
                            if (box.dataset.bound) return;
                            box.dataset.bound = true;

                            box.addEventListener('change', function() {
                                this.disabled = true;
                                const recordId = this.getAttribute('data-record-id');
                                const isChecked = this.checked ? 1 : 0;
                                const row = this.closest('tr');
                                
                                fetch('update-attendance-ajax.php', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                    body: `record_id=${recordId}&is_checked=${isChecked}`
                                })
                                .then(res => res.json())
                                .then(data => {
                                    if(data.success) {
                                        row.querySelector('.status-cell').textContent = isChecked ? 'Attend' : 'Absent';
                                        row.querySelector('.time-cell').textContent = isChecked ? data.timestamp_display : 'N/A';
                                        
                                        const imgBox = row.querySelectorAll('.student-img-placeholder')[1];
                                        if(isChecked) {
                                            imgBox.style.borderColor = '#2563eb';
                                            imgBox.style.background = '#eff6ff';
                                            imgBox.innerHTML = '<svg fill="none" stroke="#2563eb" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
                                        } else {
                                            imgBox.style.borderColor = '#d1d5db';
                                            imgBox.style.background = '#f3f4f6';
                                            imgBox.innerHTML = '<svg fill="none" stroke="#9ca3af" viewBox="0 0 24 24" width="24" height="24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>';
                                        }
                                        
                                        let currentVerified = parseInt(document.getElementById('statVerified').textContent);
                                        let currentNotDetected = parseInt(document.getElementById('statNotDetected').textContent);
                                        
                                        document.getElementById('statVerified').textContent = isChecked ? currentVerified + 1 : currentVerified - 1;
                                        document.getElementById('statNotDetected').textContent = isChecked ? currentNotDetected - 1 : currentNotDetected + 1;
                                    } else {
                                        this.checked = !isChecked;
                                        alert("Failed: " + data.error);
                                    }
                                })
                                .finally(() => { this.disabled = false; });
                            });
                        });
                    }
                    attachCheckboxes();

                    // --- 3. GLOBAL STATUS SYNC (Fix for Problem 2) ---
                    setInterval(() => {
                        fetch('api-exam-status-sync.php')
                        .then(res => res.json())
                        .then(statuses => {
                            const liveStatus = statuses[SESSION_ID];
                            if (liveStatus && liveStatus !== currentStatus) {
                                window.location.reload();
                            }
                        })
                        .catch(err => console.error('Status Sync Error:', err));
                    }, 3000);

                    // --- 4. Security Alerts Fetcher ---
                    function fetchAlerts() {
                        fetch(`api-security-alerts.php?id=${SESSION_ID}`)
                        .then(res => res.json())
                        .then(data => {
                            if(data.status === 'success') {
                                const section = document.getElementById('attentionSection');
                                const container = document.getElementById('attentionContainer');
                                const statCard = document.getElementById('statAttentionCard');
                                const statCount = document.getElementById('statAttentionCount');
                                
                                if (data.alerts.length > 0) {
                                    section.style.display = 'block';
                                    statCard.style.display = 'flex';
                                    statCount.textContent = data.alerts.length;
                                    
                                    let html = '';
                                    data.alerts.forEach(alert => {
                                        const timeDisplay = new Date(parseInt(alert.time) * 1000).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', second:'2-digit'}).toLowerCase().replace(' ', '');
                                        const imgSrc = `serve-exam-image.php?sid=${SESSION_ID}&file=${encodeURIComponent(alert.file)}&t=${alert.time}`;
                                        
                                        html += `
                                            <div class="attention-panel">
                                                <div class="attention-row">
                                                    <div style="display: flex; gap: 1rem; align-items: center;">
                                                        <div class="student-img-placeholder" style="width: 80px; height: 80px; background: #fff; border-color: #fca5a5; overflow: hidden;">
                                                            <img src="${imgSrc}" style="width: 100%; height: 100%; object-fit: cover;" alt="Alert Image">
                                                        </div>
                                                        <div>
                                                            <div style="color: #dc2626; font-weight: 600; font-size: 1.05rem;">${alert.type} Detected. ${alert.file}</div>
                                                        </div>
                                                    </div>
                                                    <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 0.5rem; width: 100%; max-width: 400px;">
                                                        <span style="color: #dc2626; font-size: 0.95rem;">${timeDisplay}</span>
                                                        <div class="attention-actions">
                                                            <button class="btn-remove" onclick="dismissAlert('${alert.file}')">Remove</button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        `;
                                    });
                                    if(container.dataset.raw !== JSON.stringify(data.alerts)) {
                                        container.innerHTML = html;
                                        container.dataset.raw = JSON.stringify(data.alerts);
                                    }
                                } else {
                                    section.style.display = 'none';
                                    statCard.style.display = 'none';
                                }
                            }
                        });
                    }

                    // --- 6. Recognition Event Logger ---
                    function fetchRecognitionLogs() {
                        fetch(`api-recognition-events.php?id=${SESSION_ID}`)
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === 'success' && data.events.length > 0) {
                                const logBox = document.getElementById('recognitionLogBox');
                                const emptyMsg = document.getElementById('emptyLogMsg');
                                
                                if (emptyMsg) emptyMsg.style.display = 'none';
                                
                                let newLogsHTML = '';
                                data.events.forEach(event => {
                                    if (event.type === 'success') {
                                        newLogsHTML += `
                                            <div class="log-item log-success" style="color: #16a34a; display: flex; align-items: flex-start; gap: 0.5rem; font-weight: 500;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="margin-top: 2px; flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                                <span>Matric no: ${event.matric} | Name: ${event.name} | Seat: ${event.seat} | Time: ${event.time} | Dist: ${event.distance}</span>
                                            </div>
                                        `;
                                    } else if (event.type === 'unknown') {
                                        newLogsHTML += `
                                            <div class="log-item log-danger" style="color: #dc2626; display: flex; align-items: flex-start; gap: 0.5rem; font-weight: 500;">
                                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" style="margin-top: 2px; flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                                <span>Unknown | Time: ${event.time}</span>
                                            </div>
                                        `;
                                    }
                                });
                                
                                if(logBox.dataset.lastLog !== data.latest_hash) {
                                    logBox.innerHTML = newLogsHTML;
                                    logBox.dataset.lastLog = data.latest_hash;
                                }
                            }
                        })
                        .catch(err => console.error("Event Log Error:", err));
                    }

                    if (currentStatus === 'active' || 'ended') {
                        setInterval(fetchRecognitionLogs, 2000);
                    }

                    window.dismissAlert = function(filename) {
                        fetch(`api-security-alerts.php?id=${SESSION_ID}&action=delete`, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ file: filename })
                        }).then(() => fetchAlerts());
                    };

                    // --- 5. LIVE DATA SYNC (Table & Alerts) ---
                    
                    // Fetch immediately on load
                    fetchAlerts();

                    // FIX: Poll for new security alerts every 3 seconds
                    setInterval(fetchAlerts, 3000);

                    // Sync the Attendance Table and Live Grid every 5 seconds
                    setInterval(() => {
                        fetch(window.location.href)
                        .then(res => res.text())
                        .then(html => {
                            const parser = new DOMParser();
                            const doc = parser.parseFromString(html, 'text/html');
                            
                            // Sync Table and Stats
                            document.getElementById('studentTableBody').innerHTML = doc.getElementById('studentTableBody').innerHTML;
                            document.getElementById('statVerified').textContent = doc.getElementById('statVerified').textContent;
                            document.getElementById('statNotDetected').textContent = doc.getElementById('statNotDetected').textContent;
                            
                            // Sync Live Grid Container
                            const newGrid = doc.getElementById('liveSeatMapContainer');
                            if (newGrid) {
                                document.getElementById('liveSeatMapContainer').innerHTML = newGrid.innerHTML;
                                selectedSeatEl = null; 
                            }
                            
                            attachCheckboxes();
                        });
                    }, 5000);
                });
            </script>
        </main>
    </div>
</body>
</html>