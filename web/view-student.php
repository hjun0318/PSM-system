<?php
    require_once "db.php";
    include "auth.php";

    if (!isset($_GET['id'])) {
        header("Location: student-management.php");
        exit();
    }

    $matric = mysqli_real_escape_string($conn, $_GET['id']);

    $query = "SELECT u.user_id, u.name, u.email, s.matric_id, s.faculty_code, f.faculty_name, s.programme, 
                     (SELECT COUNT(*) FROM facial_embedding fe WHERE fe.user_id = u.user_id) as embedding_count
              FROM users u 
              JOIN student s ON u.user_id = s.user_id 
              LEFT JOIN faculty f ON s.faculty_code = f.faculty_code
              WHERE s.matric_id = '$matric'";
    $result = mysqli_query($conn, $query);
    $student = mysqli_fetch_assoc($result);

    if (!$student) {
        die("Student not found.");
    }

    $student_user_id = $student['user_id'];
    $is_verified = intval($student['embedding_count']) > 9;
    
    // Define the new strict directory structure
    $base_dir = "/app/shared/user_face/" . $student_user_id . "/";
    $reference_dir = $base_dir . "reference/";
    $trained_dir = $base_dir . "trained/";
    
    $reference_image_path = null;
    $training_images = [];

    // 1. Fetch Reference Image strictly from the reference/ folder
    if (is_dir($reference_dir)) {
        $files = scandir($reference_dir);
        foreach ($files as $file) {
            if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'bmp'])) {
                $reference_image_path = 'reference/' . $file;
                break; 
            }
        }
    } 

    // 2. Fetch all training images strictly from the trained/ folder
    if (is_dir($trained_dir)) {
        $files = scandir($trained_dir);
        foreach ($files as $file) {
            if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'bmp'])) {
                $training_images[] = 'trained/' . $file;
            }
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View Student Profile - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    <style>
        .profile-wrapper {
            background: var(--psm-surface);
            border-radius: 1.5rem;
            border: 1px solid var(--psm-border);
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05);
            overflow: hidden;
            display: flex;
            flex-wrap: wrap; 
            box-sizing: border-box;
        }
        
        .biometric-panel {
            background: var(--psm-surface-2);
            padding: 3rem 2rem;
            flex: 0 0 320px; 
            border-right: 1px solid var(--psm-border);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            box-sizing: border-box;
        }
        .biometric-frame {
            width: 200px;
            height: 200px;
            border-radius: 1rem;
            padding: 0.5rem;
            background: var(--psm-surface);
            border: 2px dashed var(--psm-border-strong);
            position: relative;
            margin-bottom: 1.5rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
        }
        .biometric-frame.active {
            border-color: var(--psm-primary);
            border-style: solid;
            background: var(--psm-primary-soft);
        }
        .biometric-frame img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 0.5rem;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.5rem 1rem;
            border-radius: 9999px;
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .status-active { background: var(--psm-success-soft); color: var(--psm-success-text); border: 1px solid var(--psm-success-border); }
        .status-missing { background: var(--psm-danger-soft); color: var(--psm-danger); border: 1px solid var(--psm-danger-border); }

        .info-panel {
            padding: 3rem;
            flex: 1; 
            min-width: 0; 
            box-sizing: border-box;
        }
        .info-header {
            border-bottom: 2px solid var(--psm-surface-3);
            padding-bottom: 1.5rem;
            margin-bottom: 2rem;
        }
        .student-name {
            font-size: 2rem;
            font-weight: 800;
            color: var(--psm-text);
            margin: 0 0 0.5rem 0;
            letter-spacing: -0.025em;
            word-wrap: break-word;
        }
        .student-matric {
            font-size: 1.25rem;
            font-weight: 600;
            color: var(--psm-primary);
            margin: 0;
        }
        .data-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 2rem;
        }
        .data-block {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
        }
        .data-label {
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--psm-text-muted);
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .data-value {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--psm-text);
            word-wrap: break-word;
        }
        .data-value.email {
            color: var(--psm-neutral-text);
            font-weight: 500;
        }

        @media (max-width: 800px) {
            .biometric-panel {
                flex: 1 1 100%;
                border-right: none;
                border-bottom: 1px solid var(--psm-border);
            }
            .info-panel {
                padding: 2rem;
            }
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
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
                <a href="student-management.php" style="display: inline-flex; align-items: center; color: var(--psm-text-muted); text-decoration: none; font-weight: 600; transition: color 0.2s;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.25rem; height: 1.25rem; margin-right: 0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    Back to Directory
                </a>
            </div>

            <div class="profile-wrapper">
                
                <div class="biometric-panel">
                    <h3 style="margin: 0 0 1.5rem 0; color: var(--psm-text); font-size: 1rem; text-transform: uppercase; letter-spacing: 0.05em;">Biometric Reference</h3>
                    
                    <div class="biometric-frame <?= $reference_image_path ? 'active' : '' ?>">
                        <?php if ($reference_image_path): ?>
                            <?php $encoded_uid = base64_encode($student_user_id); ?>
                            <img src="serve-image.php?t=<?= $encoded_uid ?>&file=<?= urlencode($reference_image_path) ?>" alt="Reference Image">
                        <?php else: ?>
                            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; color: var(--psm-text-subtle);">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin-bottom: 0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span style="font-size: 0.85rem; font-weight: 600;">NO IMAGE FOUND</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($is_verified): ?>
                        <span class="status-pill status-active">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            Verified
                        </span>
                        <p style="margin: 1rem 0 0 0; font-size: 0.8rem; color: var(--psm-text-muted); font-weight: 500;">Face Recognition is active (<?= $student['embedding_count'] ?> images)</p>
                    <?php else: ?>
                        <span class="status-pill status-missing">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                            Action Required
                        </span>
                        <p style="margin: 1rem 0 0 0; font-size: 0.8rem; color: var(--psm-text-muted); font-weight: 500;">Student training incomplete (<?= $student['embedding_count'] ?>/10+ images)</p>
                    <?php endif; ?>
                </div>

                <div class="info-panel">
                    <div class="info-header">
                        <h1 class="student-name"><?= htmlspecialchars(strtoupper($student['name'])) ?></h1>
                        <p class="student-matric"><?= htmlspecialchars(strtoupper($student['matric_id'])) ?></p>
                    </div>

                    <div class="data-grid">
                        <div class="data-block">
                            <span class="data-label">Email Address</span>
                            <span class="data-value email"><?= htmlspecialchars(strtolower($student['email'])) ?></span>
                        </div>
                        
                        <div class="data-block">
                            <span class="data-label">System Role</span>
                            <span class="data-value">Student</span>
                        </div>

                        <div class="data-block" style="grid-column: 1 / -1;">
                            <span class="data-label">Academic Faculty</span>
                            <span class="data-value"><?= htmlspecialchars($student['faculty_code'] . (!empty($student['faculty_name']) ? ' - ' . $student['faculty_name'] : '')) ?></span>
                        </div>

                        <div class="data-block" style="grid-column: 1 / -1;">
                            <span class="data-label">Enrolled Programme</span>
                            <span class="data-value"><?= htmlspecialchars($student['programme']) ?></span>
                        </div>
                    </div>

                    <div style="margin-top: 3rem; border-top: 2px solid var(--psm-surface-3); padding-top: 2rem;">
                        <h3 style="margin: 0 0 1.5rem 0; color: var(--psm-text); font-size: 1.1rem; text-transform: uppercase; letter-spacing: 0.05em;">Saved Training Images</h3>
                        
                        <?php if (count($training_images) > 0): ?>
                            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 1rem;">
                                <?php 
                                $encoded_uid = base64_encode($student_user_id); 
                                foreach ($training_images as $img): 
                                ?>
                                    <div style="border-radius: 0.75rem; overflow: hidden; border: 1px solid var(--psm-border); aspect-ratio: 1; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                                        <img src="serve-image.php?t=<?= $encoded_uid ?>&file=<?= urlencode($img) ?>" style="width: 100%; height: 100%; object-fit: cover;" alt="Training Face">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div style="padding: 2rem; background: var(--psm-surface-2); border-radius: 0.75rem; border: 1px dashed var(--psm-border-strong); text-align: center; color: var(--psm-text-muted);">
                                No facial training images found in the trained directory.
                            </div>
                        <?php endif; ?>
                    </div>

                </div>

            </div>
        </main>
    </div>
<script src="js/psm/ui.js"></script>
</body>
</html>