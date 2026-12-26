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
                // 3. Create parent hall_sitting, then insert into exam_session
                $auto_start = !empty($_POST['auto_start_time']) ? $_POST['auto_start_time'] : null;
                $auto_end = !empty($_POST['auto_end_time']) ? $_POST['auto_end_time'] : null;
                $is_auto_start = $auto_start ? 1 : 0;
                $is_auto_end = $auto_end ? 1 : 0;

                $stmt_sit = mysqli_prepare($conn, "INSERT INTO hall_sitting (exam_hall_id, exam_date, start_time, end_time, is_auto_start, auto_start_time) VALUES (?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param($stmt_sit, "isssis", $exam_hall_id, $exam_date, $start_time, $end_time, $is_auto_start, $auto_start);
                if (mysqli_stmt_execute($stmt_sit)) {
                    $new_sitting_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmt_sit);
                    $query_session = "INSERT INTO exam_session (sitting_id, course_code, end_time, is_auto_end, auto_end_time, status) VALUES (?, ?, ?, ?, ?, ?)";
                    $stmt_session = mysqli_prepare($conn, $query_session);
                    mysqli_stmt_bind_param($stmt_session, "ississ", $new_sitting_id, $course_code, $end_time, $is_auto_end, $auto_end, $status);
                } else {
                    $stmt_session = false;
                }
                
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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Exam Session - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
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
            
            <div class="psm-page-header">
                <div class="psm-u-row">
                    <a href="exam-scheduling.php" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back to Exam Scheduling" aria-label="Back to Exam Scheduling">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Creating New Exam Session</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="createExamForm" class="psm-btn psm-btn--primary">Create</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad">
                <form id="createExamForm" action="create-exam-session.php" method="post">

                    <div class="psm-form-grid psm-form-grid--2">

                        <!-- Native HTML5 Searchable Datalist for Courses -->
                        <div class="psm-field">
                            <label class="psm-label" for="course_code">Course</label>
                            <input class="psm-input" list="courseList" name="course_code" id="course_code" required placeholder="Type to search for a course...">
                            <datalist id="courseList">
                                <?php while($c = mysqli_fetch_assoc($courses_result)): ?>
                                    <!-- The value is what gets sent to the DB, the label shows up while searching -->
                                    <option value="<?= htmlspecialchars($c['course_code']) ?>"><?= htmlspecialchars($c['course_name']) ?></option>
                                <?php endwhile; ?>
                            </datalist>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="exam_date">Date</label>
                            <input class="psm-input" type="date" id="exam_date" name="exam_date" required>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="start_time">Time (Start - End)</label>
                            <div class="psm-u-row psm-u-row-nowrap">
                                <input class="psm-input psm-u-grow" type="time" id="start_time" name="start_time" required aria-label="Start Time">
                                <span class="psm-u-subtle" aria-hidden="true">–</span>
                                <input class="psm-input psm-u-grow" type="time" id="end_time" name="end_time" required aria-label="End Time">
                            </div>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="auto_start_time">Auto-Start &amp; Auto-Stop Schedule (Optional)</label>
                            <div class="psm-u-row psm-u-row-nowrap">
                                <input class="psm-input psm-u-grow" type="time" id="auto_start_time" name="auto_start_time" aria-label="Auto Start Time">
                                <span class="psm-u-subtle" aria-hidden="true">–</span>
                                <input class="psm-input psm-u-grow" type="time" id="auto_end_time" name="auto_end_time" aria-label="Auto Stop Time">
                            </div>
                            <small class="psm-help">Leave blank to default to the official exam time.</small>
                        </div>

                        <!-- Standard Dropdown for Exam Halls -->
                        <div class="psm-field">
                            <label class="psm-label" for="exam_hall_id">Exam Hall Location</label>
                            <select class="psm-select" id="exam_hall_id" name="exam_hall_id" required>
                                <option value="">Select an Exam Hall</option>
                                <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                    <option value="<?= $hall['exam_hall_id'] ?>"><?= htmlspecialchars($hall['location']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                    </div>

                </form>
            </div>

        </main>
    </div>

<script src="js/psm/ui.js"></script>
</body>
</html>