<?php
    require_once "db.php";
    include "auth.php";

    // Fetch all exam sessions from the database
    $query = "SELECT * FROM exam_session es
              LEFT JOIN course ON es.course_code = course.course_code
              LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id";
    $query_run = mysqli_query($conn, $query);

    $exams = [];
    if($query_run && mysqli_num_rows($query_run) > 0) {
        while($row = mysqli_fetch_assoc($query_run)) {
            $exams[] = $row;
        }
    }
    
    // Encode the PHP array to JSON so JavaScript can use it to populate the calendar
    $exams_json = json_encode($exams);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Scheduling - Face Recognition Attendance</title>
    <!-- Inter Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Shared Global Layout CSS -->
    <link rel="stylesheet" href="css/layout.css">
    <!-- Page Specific CSS -->
    <link rel="stylesheet" href="css/exam-timetable.css">

    <!-- Pass the PHP exam data to JavaScript -->
    <script>
        const examsData = <?php echo $exams_json; ?>;
    </script>

    <!-- Shared Layout Scripts -->
    <script src="js/sidebar.js"></script>
    <script src="js/exam-scheduling-old.js"></script>
</head>
<body>

    <!-- Backdrop Overlay -->
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <!-- Main Application Wrapper -->
    <div class="main-wrapper">
        
        <!-- Top Navigation Bar -->
        <?php 
            $page_title = "Exam Scheduling";
            include "topbar.php"; 
        ?>

        <!-- Main Content Area -->
        <main class="content-area">
            
            <!-- Calendar Controls & Actions -->
            <div class="calendar-controls-wrapper">
                
                <div class="month-navigation">
                    <button id="prevMonthBtn" class="nav-month-btn">&lt;</button>
                    <button id="nextMonthBtn" class="nav-month-btn">&gt;</button>
                </div>

                <div id="currentMonthDisplay" class="current-month-indicator">
                    <!-- JavaScript will inject "June 2026" here -->
                </div>

                <div>
                    <a href="create-exam-session.php" class="btn-create-exam">Create New Exam Session</a>
                </div>
            </div>

            <!-- Calendar Grid Container -->
            <div class="calendar-container">
                
                <!-- Days of the week header -->
                <div class="calendar-days-header">
                    <div class="day-name">Sun</div>
                    <div class="day-name">Mon</div>
                    <div class="day-name">Tue</div>
                    <div class="day-name">Wed</div>
                    <div class="day-name">Thu</div>
                    <div class="day-name">Fri</div>
                    <div class="day-name">Sat</div>
                </div>

                <!-- Calendar grid body (injected by JS) -->
                <div id="calendarGrid" class="calendar-grid">
                    <!-- JS will generate the cells here -->
                </div>

            </div>
        </main>
    </div>

</body>
</html>