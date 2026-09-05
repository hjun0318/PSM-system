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
    
    // Fetch the current exam session data
    $fetch_query = "SELECT * FROM exam_session WHERE session_id = ?";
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
            // Update the exam_session table directly with the new foreign keys
            $auto_start = !empty($_POST['auto_start_time']) ? $_POST['auto_start_time'] : null;
            $auto_end = !empty($_POST['auto_end_time']) ? $_POST['auto_end_time'] : null;

            $update_query = "UPDATE exam_session 
                            SET course_code = ?, exam_date = ?, start_time = ?, end_time = ?, auto_start_time = ?, auto_end_time = ?, exam_hall_id = ?, status = ? 
                            WHERE session_id = ?";
            $update_stmt = mysqli_prepare($conn, $update_query);
            mysqli_stmt_bind_param($update_stmt, "ssssssisi", $course_code, $exam_date, $start_time, $end_time, $auto_start, $auto_end, $exam_hall_id, $status, $session_id);
            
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Exam Session - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/create-exam-session.css">
    
    <!-- Select2 CSS for Searchable Dropdowns -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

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
                    <a href="<?= htmlspecialchars($return_page) ?>" class="back-btn">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    </a>
                    <span class="page-badge">Edit Exam Session</span>
                </div>
                
                <button type="submit" form="editExamForm" class="btn-create-submit">Save Changes</button>
            </div>

            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <div class="form-card">
                <form id="editExamForm" action="edit-exam.php?id=<?= $session_id ?>" method="post">
                    <input type="hidden" name="return_page" value="<?= htmlspecialchars($return_page) ?>">
                    
                    <div class="form-grid">
                        
                        <div class="form-column">
                            <div class="form-group">
                                <label>Course</label>
                                <!-- We added the 'value' attribute here so it remembers the current course -->
                                <input list="courseList" name="course_code" id="course_code" required 
                                    value="<?= htmlspecialchars($exam['course_code']) ?>" 
                                    placeholder="Type to search for a course..." 
                                    style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                                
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

                            <div class="form-group">
                                <label>Date</label>
                                <input type="date" name="exam_date" required value="<?= htmlspecialchars($exam['exam_date']) ?>">
                            </div>

                            <div class="form-group">
                                <label>Session Status</label>
                                <select name="status" required>
                                    <option value="off" <?= strtolower($exam['status']) == 'off' ? 'selected' : '' ?>>Off</option>
                                    <option value="ended" <?= strtolower($exam['status']) == 'ended' ? 'selected' : '' ?>>Ended</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-column">
                            <div class="form-group">
                                <label>Time (Start - End)</label>
                                <div class="time-range-group">
                                    <input type="time" name="start_time" required value="<?= date('H:i', strtotime($exam['start_time'])) ?>">
                                    <span class="time-separator">-</span>
                                    <input type="time" name="end_time" required value="<?= date('H:i', strtotime($exam['end_time'])) ?>">
                                </div>
                            </div>

                            <div class="form-group" style="margin-top: 1rem;">
                                <label>Auto-Start & Auto-Stop Schedule (Optional)</label>
                                <div class="time-range-group">
                                    <input type="time" name="auto_start_time" value="<?= $exam['auto_start_time'] ? date('H:i', strtotime($exam['auto_start_time'])) : '' ?>">
                                    <span class="time-separator">-</span>
                                    <input type="time" name="auto_end_time" value="<?= $exam['auto_end_time'] ? date('H:i', strtotime($exam['auto_end_time'])) : '' ?>">
                                </div>
                                <small style="color: var(--text-muted); display: block; margin-top: 0.25rem;">Leave blank to default to the official exam time.</small>
                            </div>

                            <!-- Updated Exam Hall Dropdown -->
                            <div class="form-group">
                                <label>Exam Hall Location</label>
                                <select name="exam_hall_id" required style="width: 100%; padding: 0.625rem; border-radius: 0.5rem; border: 1px solid var(--border-light);">
                                    <option value="">Select an Exam Hall</option>
                                    <?php while($hall = mysqli_fetch_assoc($halls_result)): ?>
                                        <option value="<?= $hall['exam_hall_id'] ?>" <?= ($exam['exam_hall_id'] == $hall['exam_hall_id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($hall['location']) ?>
                                        </option>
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