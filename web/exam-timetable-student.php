<?php
    require_once "db.php";
    include "auth.php";

    $matric_id = $_SESSION['matric_id'];

    // Fetch real data from the database using registered_course instead of attendance_record
    $query = "SELECT es.*, c.course_name, s.matric_id, eh.location
              FROM exam_session es 
              JOIN course c ON es.course_code = c.course_code
              JOIN registered_course rc ON c.course_code = rc.course_code
              JOIN student s ON s.matric_id = rc.matric_id
              LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
              WHERE s.matric_id = '$matric_id'
              ORDER BY es.exam_date ASC, es.start_time ASC";
    
    $result = mysqli_query($conn, $query);
    $exams = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $exams[] = $row;
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Timetable - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/invigilator-timetable.css">

    <script src="js/sidebar.js"></script>
</head>
<body>

    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Timetable";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div class="exam-cards-grid">
                <?php foreach($exams as $exam): ?>
                    <div class="exam-card">
                        <div class="exam-card-header">
                            <h2><?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?></h2>
                        </div>
                        
                        <div class="exam-card-body">
                            <p><strong>Date:</strong> <?= htmlspecialchars($exam['exam_date']) ?></p>
                            <p><strong>Time:</strong> <?= date("g:i A", strtotime($exam['start_time'])) ?> - <?= date("g:i A", strtotime($exam['end_time'])) ?></p>
                            <p><strong>Location:</strong> <?= htmlspecialchars($exam['location']) ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </main>
    </div>
</body>
</html>