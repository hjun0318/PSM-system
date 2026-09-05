<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id'])) {
        header("Location: student-management.php");
        exit();
    }

    $matric = mysqli_real_escape_string($conn, $_GET['id']);

    // Fetch Student Info
    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.faculty, s.programme_code, s.has_face 
              FROM users u 
              JOIN student s ON u.user_id = s.user_id 
              WHERE s.matric_id = '$matric'";
    $result = mysqli_query($conn, $query);
    $student = mysqli_fetch_assoc($result);

    if (!$student) {
        die("Student not found.");
    }

    $student_user_id = $student['user_id'];
    $image_dir = "/app/shared/user_face/" . $student_user_id . "/";
    $images = [];

    // Scan the folder for images if it exists
    if (is_dir($image_dir)) {
        $files = scandir($image_dir);
        foreach ($files as $file) {
            if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png'])) {
                $images[] = $file;
            }
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Student - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/dashboard.css">
    <script src="js/sidebar.js"></script>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Student Details"; 
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <div style="margin-bottom: 2rem;">
                <a href="student-management.php" style="display: inline-flex; align-items: center; color: var(--text-muted); text-decoration: none; font-weight: 500; transition: color 0.2s;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem; margin-right: 0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    Back to Student Management
                </a>
            </div>

            <div class="card" style="margin-bottom: 2rem; padding: 2rem;">
                <h2 style="margin-top: 0; font-size: 1.5rem; color: var(--text-dark); border-bottom: 1px solid var(--border-light); padding-bottom: 1rem;">Profile Information</h2>
                
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; margin-top: 1.5rem;">
                    <div style="min-width: 0;">
                        <span style="color: var(--text-muted); font-size: 0.85rem; text-transform: uppercase; font-weight: 600;">Full Name</span>
                        <div style="font-size: 1.1rem; font-weight: 500; color: var(--text-dark); overflow-wrap: anywhere;"><?= htmlspecialchars($student['name']) ?></div>
                    </div>
                    <div style="min-width: 0;">
                        <span style="color: var(--text-muted); font-size: 0.85rem; text-transform: uppercase; font-weight: 600;">Matric ID</span>
                        <div style="font-size: 1.1rem; font-weight: 500; color: var(--text-dark);"><?= strtoupper(htmlspecialchars($student['matric_id'])) ?></div>
                    </div>
                    <div style="min-width: 0;">
                        <span style="color: var(--text-muted); font-size: 0.85rem; text-transform: uppercase; font-weight: 600;">Email</span>
                        <div style="font-size: 1.1rem; font-weight: 500; color: var(--text-dark); word-break: break-all;"><?= htmlspecialchars($student['email']) ?></div>
                    </div>
                    <div style="min-width: 0;">
                        <span style="color: var(--text-muted); font-size: 0.85rem; text-transform: uppercase; font-weight: 600;">Faculty & Programme</span>
                        <div style="font-size: 1.1rem; font-weight: 500; color: var(--text-dark); overflow-wrap: anywhere;"><?= htmlspecialchars($student['faculty']) ?> - <?= htmlspecialchars($student['programme_code']) ?></div>
                    </div>
                    <div style="min-width: 0;">
                        <span style="color: var(--text-muted); font-size: 0.85rem; text-transform: uppercase; font-weight: 600;">Biometric Status</span>
                        <div style="margin-top: 0.25rem;">
                            <?php if ($student['has_face'] == 1): ?>
                                <span style="background-color: #dcfce7; color: #166534; padding: 0.25rem 0.75rem; border-radius: 1rem; font-size: 0.85rem; font-weight: 600;">Registered</span>
                            <?php else: ?>
                                <span style="background-color: #fef2f2; color: #dc2626; padding: 0.25rem 0.75rem; border-radius: 1rem; font-size: 0.85rem; font-weight: 600;">Missing</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card" style="padding: 2rem;">
                <h2 style="margin-top: 0; font-size: 1.5rem; color: var(--text-dark); border-bottom: 1px solid var(--border-light); padding-bottom: 1rem;">Saved Facial Images</h2>
                
                <?php if ($student['has_face'] == 1 && count($images) > 0): ?>
                    <div style="display: flex; flex-wrap: wrap; gap: 1rem; margin-top: 1.5rem;">
                        <?php foreach ($images as $img): ?>
                            <!-- Fetching image securely via a proxy script -->
                            <img src="serve-image.php?uid=<?= $student_user_id ?>&file=<?= urlencode($img) ?>" alt="Face Data" style="width: 150px; height: 150px; object-fit: cover; border-radius: 0.5rem; border: 2px solid #e5e7eb; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="padding: 2rem; text-align: center; color: var(--text-muted); background-color: #f9fafb; border-radius: 0.5rem; margin-top: 1.5rem;">
                        No biometric images found on the server for this student.
                    </div>
                <?php endif; ?>
            </div>

        </main>
    </div>
</body>
</html>