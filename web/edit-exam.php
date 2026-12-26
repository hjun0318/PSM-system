<?php
    require_once "db.php";
    include "auth.php";

    $error_msg = null;
    $success_msg = null;

    // 1. VERIFY AND FETCH EXISTING EXAM RECORD
    if (!isset($_GET['id']) || empty($_GET['id'])) {
        header("Location: exam-scheduling.php");
        exit();
    }
    
    $session_id = intval($_GET['id']);
    
    // Fetch the current exam session data joined with parent hall_sitting
    $fetch_query = "SELECT es.*, hs.exam_hall_id, hs.exam_date, hs.start_time, hs.is_auto_start, hs.auto_start_time
                    FROM exam_session es
                    JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                    WHERE es.session_id = ?";
    $stmt = mysqli_prepare($conn, $fetch_query);
    mysqli_stmt_bind_param($stmt, "i", $session_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $exam = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    if (!$exam) {
        header("Location: exam-scheduling.php");
        exit();
    }

    // Fetch all available courses for the dropdown
    $courses_query = "SELECT course_code, course_name FROM course ORDER BY course_code ASC";
    $courses_result = mysqli_query($conn, $courses_query);

    // Fetch all exam halls for the dropdown
    $halls_query = "SELECT exam_hall_id, location FROM exam_hall ORDER BY location ASC";
    $halls_result = mysqli_query($conn, $halls_query);

    // 2. HANDLE FORM SUBMISSION (UPDATE)
    if ($_SERVER["REQUEST_METHOD"] == "POST") {
        $course_code = $_POST['course_code']; // Capture the selected course code
        $exam_date = $_POST['exam_date'];
        $start_time = $_POST['start_time'];
        $end_time = $_POST['end_time'];
        $exam_hall_id = intval($_POST['exam_hall_id']); // Capture the selected exam hall ID
        $status = $_POST['status']; 

        $return_page = isset($_POST['return_page']) ? $_POST['return_page'] : 'exam-scheduling.php';

        if (strtotime($start_time) >= strtotime($end_time)) {
            $error_msg = "Start time must be before the end time.";
        } else {
            // Update parent hall_sitting & child exam_session
            $auto_start = !empty($_POST['auto_start_time']) ? $_POST['auto_start_time'] : null;
            $auto_end = !empty($_POST['auto_end_time']) ? $_POST['auto_end_time'] : null;
            $sit_id = intval($exam['sitting_id']);

            $upd_sit = mysqli_prepare($conn, "UPDATE hall_sitting SET exam_hall_id = ?, exam_date = ?, start_time = ?, end_time = GREATEST(end_time, CAST(? AS TIME)), auto_start_time = ? WHERE sitting_id = ?");
            mysqli_stmt_bind_param($upd_sit, "issssi", $exam_hall_id, $exam_date, $start_time, $end_time, $auto_start, $sit_id);
            mysqli_stmt_execute($upd_sit);
            mysqli_stmt_close($upd_sit);

            $update_query = "UPDATE exam_session 
                            SET course_code = ?, end_time = ?, auto_end_time = ?, status = ? 
                            WHERE session_id = ?";
            $update_stmt = mysqli_prepare($conn, $update_query);
            mysqli_stmt_bind_param($update_stmt, "ssssi", $course_code, $end_time, $auto_end, $status, $session_id);
            
            if (mysqli_stmt_execute($update_stmt)) {
                header("Location: $return_page?status=updated");
                exit();
            } else {
                $error_msg = "Error updating exam session: " . mysqli_error($conn);
            }
            mysqli_stmt_close($update_stmt);
        }
    }

    $return_page = isset($_GET['return_page']) ? $_GET['return_page'] : 'exam-scheduling.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Exam Session - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">

    <!-- Select2 CSS for Searchable Dropdowns -->
    <link href="assets/vendor/select2.min.css" rel="stylesheet" />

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
                    <a href="<?= htmlspecialchars($return_page) ?>" class="psm-btn psm-btn--icon psm-btn--ghost" title="Back" aria-label="Back">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <h1 class="psm-page-header__title">Edit Exam Session</h1>
                </div>

                <div class="psm-page-header__actions">
                    <button type="submit" form="editExamForm" class="psm-btn psm-btn--primary">Save Changes</button>
                </div>
            </div>

            <?php if ($error_msg): ?>
                <div class="psm-alert psm-alert--danger" role="alert">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="psm-panel psm-panel--pad">
                <form id="editExamForm" action="edit-exam.php?id=<?= $session_id ?>" method="post">
                    <input type="hidden" name="return_page" value="<?= htmlspecialchars($return_page) ?>">

                    <div class="psm-form-grid psm-form-grid--2">

                        <div class="psm-field">
                            <label class="psm-label" for="course_code">Course</label>
                            <!-- The 'value' attribute remembers the current course -->
                            <input class="psm-input" list="courseList" name="course_code" id="course_code" required
                                value="<?= htmlspecialchars($exam['course_code']) ?>"
                                placeholder="Type to search for a course...">

                            <datalist id="courseList">
                                <?php
                                // Reset the pointer in case you run this loop multiple times
                                mysqli_data_seek($courses_result, 0);
                                while($c = mysqli_fetch_assoc($courses_result)):
                                ?>
                                    <option value="<?= htmlspecialchars($c['course_code']) ?>"><?= htmlspecialchars($c['course_name']) ?></option>
                                <?php endwhile; ?>
                            </datalist>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="exam_date">Date</label>
                            <input class="psm-input" type="date" id="exam_date" name="exam_date" required value="<?= htmlspecialchars($exam['exam_date']) ?>">
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="status">Session Status</label>
                            <select class="psm-select" id="status" name="status" required>
                                <option value="off" <?= strtolower($exam['status']) == 'off' ? 'selected' : '' ?>>Off</option>
                                <option value="ended" <?= strtolower($exam['status']) == 'ended' ? 'selected' : '' ?>>Ended</option>
                            </select>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="start_time">Time (Start - End)</label>
                            <div class="psm-u-row psm-u-row-nowrap">
                                <input class="psm-input psm-u-grow" type="time" id="start_time" name="start_time" required value="<?= date('H:i', strtotime($exam['start_time'])) ?>" aria-label="Start Time">
                                <span class="psm-u-subtle" aria-hidden="true">–</span>
                                <input class="psm-input psm-u-grow" type="time" id="end_time" name="end_time" required value="<?= date('H:i', strtotime($exam['end_time'])) ?>" aria-label="End Time">
                            </div>
                        </div>

                        <div class="psm-field">
                            <label class="psm-label" for="auto_start_time">Auto-Start &amp; Auto-Stop Schedule (Optional)</label>
                            <div class="psm-u-row psm-u-row-nowrap">
                                <input class="psm-input psm-u-grow" type="time" id="auto_start_time" name="auto_start_time" value="<?= $exam['auto_start_time'] ? date('H:i', strtotime($exam['auto_start_time'])) : '' ?>" aria-label="Auto Start Time">
                                <span class="psm-u-subtle" aria-hidden="true">–</span>
                                <input class="psm-input psm-u-grow" type="time" id="auto_end_time" name="auto_end_time" value="<?= $exam['auto_end_time'] ? date('H:i', strtotime($exam['auto_end_time'])) : '' ?>" aria-label="Auto Stop Time">
                            </div>
                            <small class="psm-help">Leave blank to default to the official exam time.</small>
                        </div>

                        <!-- Updated Exam Hall Dropdown -->
                        <div class="psm-field">
                            <label class="psm-label" for="exam_hall_id">Exam Hall Location</label>
                            <select class="psm-select" id="exam_hall_id" name="exam_hall_id" required>
                                <option value="">Select an Exam Hall</option>
                                <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                    <option value="<?= $hall['exam_hall_id'] ?>" <?= ($exam['exam_hall_id'] == $hall['exam_hall_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($hall['location']) ?>
                                    </option>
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