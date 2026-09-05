<?php
    require_once "db.php";
    include "auth.php";

    $error_msg = null;

    // Fetch all available courses for the searchable datalist
    $courses_query = "SELECT course_code, course_name FROM course ORDER BY course_code ASC";
    $courses_result = mysqli_query($conn, $courses_query);

    // Fetch all exam halls for the dropdown
    $halls_query = "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);

    // --- HANDLE FORM SUBMISSION ---
    if ($_SERVER["REQUEST_METHOD"] == "POST") {
        $course_code = $_POST['course_code']; // Only need course_code since we are picking an existing course
        $exam_date = $_POST['exam_date'];
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        $exam_hall_id = intval($_POST['exam_hall_id']);
        $status = 'off';

        // 1. Validate time
        if (strtotime($start_time) >= strtotime($end_time)) {
            $error_msg = "Start time must be before the end time.";
        } else {
            // 2. Validate that the course actually exists (in case they typed something random)
            $check_stmt = mysqli_prepare($conn, "SELECT course_code FROM course WHERE course_code = ?");
            mysqli_stmt_bind_param($check_stmt, "s", $course_code);
            mysqli_stmt_execute($check_stmt);
            mysqli_stmt_store_result($check_stmt);
            
            if (mysqli_stmt_num_rows($check_stmt) == 0) {
                $error_msg = "Invalid course selected. Please choose an existing course from the list.";
            } else {
                // 3. Insert into the exam_session table using exam_hall_id
                $auto_start = !empty($_POST['auto_start_time']) ? $_POST['auto_start_time'] : null;
                $auto_end = !empty($_POST['auto_end_time']) ? $_POST['auto_end_time'] : null;

                $query_session = "INSERT INTO exam_session (course_code, exam_date, start_time, end_time, auto_start_time, auto_end_time, exam_hall_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt_session = mysqli_prepare($conn, $query_session);
                mysqli_stmt_bind_param($stmt_session, "ssssssis", $course_code, $exam_date, $start_time, $end_time, $auto_start, $auto_end, $exam_hall_id, $status);
                
                if (mysqli_stmt_execute($stmt_session)) {
                    header("Location: exam-scheduling.php?status=created");
                    exit();
                } else {
                    $error_msg = "Error creating exam session: " . mysqli_error($conn);
                }
                mysqli_stmt_close($stmt_session);
            }
            mysqli_stmt_close($check_stmt);
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Exam Session - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/create-exam-session.css">
    <script src="js/sidebar.js"></script>
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Scheduling";
            include "topbar.php";
        ?>

        <main class="content-area">
            
            <div class="create-header">
                <div class="create-header-left">
                    <a href="exam-scheduling.php" class="back-btn">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <span class="page-badge">Creating New Exam Session</span>
                </div>
                
                <button type="submit" form="createExamForm" class="btn-create-submit">Create</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card">
                <form id="createExamForm" action="create-exam-session.php" method="post">
                    
                    <div class="form-grid">
                        
                        <div class="form-column">
                            <!-- Native HTML5 Searchable Datalist for Courses -->
                            <div class="form-group">
                                <label>Course</label>
                                <input list="courseList" name="course_code" id="course_code" required placeholder="Type to search for a course..." style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                                <datalist id="courseList">
                                    <?php while($c = mysqli_fetch_assoc($courses_result)): ?>
                                        <!-- The value is what gets sent to the DB, the label shows up while searching -->
                                        <option value="<?= htmlspecialchars($c['course_code']) ?>"><?= htmlspecialchars($c['course_name']) ?></option>
                                    <?php endwhile; ?>
                                </datalist>
                            </div>

                            <div class="form-group">
                                <label>Date</label>
                                <input type="date" name="exam_date" required>
                            </div>
                        </div>

                        <div class="form-column">
                            <div class="form-group">
                                <label>Time (Start - End)</label>
                                <div class="time-range-group">
                                    <input type="time" name="start_time" required aria-label="Start Time">
                                    <span class="time-separator">-</span>
                                    <input type="time" name="end_time" required aria-label="End Time">
                                </div>
                            </div>

                            <div class="form-group" style="margin-top: 1rem;">
                                <label>Auto-Start & Auto-Stop Schedule (Optional)</label>
                                <div class="time-range-group">
                                    <input type="time" name="auto_start_time" aria-label="Auto Start Time">
                                    <span class="time-separator">-</span>
                                    <input type="time" name="auto_end_time" aria-label="Auto Stop Time">
                                </div>
                                <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Leave blank to default to the official exam time.</small>
                            </div>

                            <!-- Standard Dropdown for Exam Halls -->
                            <div class="form-group">
                                <label>Exam Hall Location</label>
                                <select name="exam_hall_id" required style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                                    <option value="">Select an Exam Hall</option>
                                    <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                        <option value="<?= $hall['exam_hall_id'] ?>"><?= htmlspecialchars($hall['location']) ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                        </div>

                    </div>

                </form>
            </div>

        </main>
    </div>

</body>
</html>