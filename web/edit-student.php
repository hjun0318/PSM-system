<?php
    require_once "db.php";
    include "auth.php";

    // --- HANDLE FORM SUBMISSION (UPDATE) ---
    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['user_id'])) {
        $user_id = intval($_POST['user_id']);
        $name = $_POST['name'];
        $email = $_POST['email'];
        $faculty = $_POST['faculty'];
        $programme_code = $_POST['programme_code'];

        // Update Users Table
        $stmt1 = mysqli_prepare($conn, "UPDATE users SET name=?, email=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt1, "ssi", $name, $email, $user_id);
        mysqli_stmt_execute($stmt1);

        // Update Student Table
        $stmt2 = mysqli_prepare($conn, "UPDATE student SET faculty=?, programme_code=? WHERE user_id=?");
        mysqli_stmt_bind_param($stmt2, "ssi", $faculty, $programme_code, $user_id);
        mysqli_stmt_execute($stmt2);

        header("Location: student-management.php?status=updated");
        exit();
    }

    // --- FETCH CURRENT DATA FOR THE FORM ---
    $user_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.faculty, s.programme_code 
              FROM users u JOIN student s ON u.user_id = s.user_id 
              WHERE u.user_id = ?";
              
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "i", $user_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $student = mysqli_fetch_assoc($result);

    if(!$student) {
        die("Student not found.");
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Edit Student - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    
    <script src="js/sidebar.js"></script>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Student Management";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            <div class="page-header">
                <a href="student-management.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <span class="page-badge">Editing: <?= htmlspecialchars($student['matric_id']) ?></span>
            </div>

            <form action="edit-student.php" method="post">
                <input type="hidden" name="user_id" value="<?= $student['user_id'] ?>">
                
                <div class="card info-card" style="max-width: 600px; margin: 0 auto;">
                    <div class="form-group">
                        <label>Matric Number (Read-only)</label>
                        <input type="text" value="<?= htmlspecialchars($student['matric_id']) ?>" disabled style="background-color: #f3f4f6; cursor: not-allowed;">
                    </div>

                    <div class="form-group">
                        <label>Full Name</label>
                        <input type="text" name="name" required value="<?= htmlspecialchars($student['name']) ?>">
                    </div>

                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" required value="<?= htmlspecialchars($student['email']) ?>">
                    </div>

                    <div class="form-group">
                        <label>Faculty</label>
                        <select name="faculty" id="faculty" required>
                            <option value="<?= htmlspecialchars($student['faculty']) ?>" selected><?= htmlspecialchars($student['faculty']) ?></option>
                            <option value="FKAAB">FKAAB (Faculty of Civil Engineering and Built Environment)</option>
                            <option value="FKEE">FKEE (Faculty of Electric and Electronic Engineering)</option>
                            <option value="FKMP">FKMP (Faculty of Mechanical and Manufacturing Engineering)</option>
                            <option value="FPTV">FPTV (Faculty of Technical and Vocational Education)</option>
                            <option value="FPTP">FPTP (Faculty of Technology Management and Business)</option>
                            <option value="FAST">FAST (Faculty of Applied Science and Technology)</option>
                            <option value="FSKTM">FSKTM (Faculty of Science Computer and Information Technology)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Programme Code</label>
                        <input type="text" name="programme_code" required value="<?= htmlspecialchars($student['programme_code']) ?>">
                    </div>
                    
                    <div class="form-footer" style="margin-top: 1rem; padding-bottom: 0;">
                        <button type="submit" class="btn btn-submit-large">Save Changes</button>
                    </div>
                </div>
            </form>
        </main>
    </div>

</body>
</html>