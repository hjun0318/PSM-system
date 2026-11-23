<?php
    require_once "db.php";
    include "auth.php";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Face Registration</title>
    <!-- Inter Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    
    <script src="js/sidebar.js"></script>
    <script src="js/face-registration.js"></script>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>

    <!-- Backdrop Overlay -->
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>

    <?php include "sidebar.php"; ?>

    <!-- Main Application Wrapper -->
    <div class="main-wrapper">
        
        <?php 
            $page_title = "Student Management";
            include "topbar.php"; 
        ?>

        <!-- Main Content Area -->
        <main class="content-area">
            
            <div class="page-header">
                <a href="student-management.php" class="back-btn">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                </a>
                <span class="page-badge">Student Registration & Face Capture</span>
            </div>

            <!-- Error Message Display for Duplicate Matric ID -->
            <?php if (isset($_GET['error']) && $_GET['error'] == 'duplicate_matric'): ?>
                <div style="background-color: var(--psm-danger-soft); color: var(--psm-danger); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-danger-border); text-align: center; font-weight: 500;">
                    Error: The Matric Number entered is already registered in the system.
                </div>
            <?php endif; ?>

            <!-- Registration Form -->
            <form action="add-student.php" method="post" enctype="multipart/form-data">
                <div class="registration-grid">
                    
                    <!-- Left Column: Basic Information Card -->
                    <div class="card info-card">
                        
                        <div class="form-group">
                            <label>Full Name (as Identity Card)</label>
                            <input type="text" name="name" required placeholder="e.g., LEE HONG JUN">
                        </div>

                        <div class="form-group">
                            <label>Email</label>
                            <!-- Regex Pattern enforces the specific UTHM domains -->
                            <input type="email" name="email" required 
                                   pattern="^[a-zA-Z0-9._%+-]+@(student\.uthm\.edu\.my|uthm\.edu\.my)$" 
                                   title="Please use a valid UTHM email address ending in @student.uthm.edu.my or @uthm.edu.my"
                                   placeholder="e.g., ai240126@student.uthm.edu.my">
                        </div>

                        <div class="form-group">
                            <label>Password</label>
                            <input type="password" name="password" required placeholder="••••••••">
                        </div>

                        <div class="form-group">
                            <label>Matric Number</label>
                            <input type="text" name="matric" required placeholder="e.g., ai240126">
                        </div>

                        <div class="form-group">
                            <label>Faculty</label>
                            <select name="faculty" id="faculty" required>
                                <option value="">Select a Faculty</option>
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
                            <input type="text" name="programme-code" required placeholder="e.g., BIT">
                        </div>

                    </div>

                    <!-- Right Column: Camera & Upload Card -->
                    <div class="media-column">
                        
                        <!-- Webcam Capture Box -->
                        <div class="card camera-card">
                            <div class="video-container">
                                <video id="webcamVideo" autoplay playsinline class="hidden"></video>
                                <div id="cameraPlaceholder" class="camera-placeholder">
                                    <svg fill="currentColor" viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                                    <p>Webcam Feed</p>
                                </div>
                            </div>

                            <div class="camera-controls">
                                <button type="button" onclick="startCameraUI()" class="btn btn-outline-blue">Start Camera</button>
                                <button type="button" onclick="capturePicture()" class="btn btn-blue">Capture Photo</button>
                                <button type="button" onclick="endCameraUI()" class="btn btn-outline-gray">End Camera</button>
                            </div>

                            <canvas id="captureCanvas" class="hidden"></canvas>
                            <div id="photoGallery" class="photo-gallery"></div>
                        </div>

                        <!-- OR Divider -->
                        <div class="divider">
                            <span>OR</span>
                        </div>

                        <!-- Manual Upload Box -->
                        <div class="card upload-card">
                            <label for="photos" class="upload-label">
                                <div class="upload-icon">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                                </div>
                                <span class="upload-title">Upload Existing Photos</span>
                                <span class="upload-subtitle">Select multiple images</span>
                                <input type="file" name="photos[]" id="photos" multiple accept="image/*" class="hidden">
                            </label>
                            
                            <!-- New Container for Uploaded Previews -->
                            <div id="uploadGallery" style="display: flex; gap: 0.5rem; flex-wrap: wrap; justify-content: center; margin-top: 1rem;"></div>
                        </div>

                    </div>
                </div>

                <!-- Sticky Footer Submit Button -->
                <div class="form-footer">
                    <button type="submit" class="btn btn-submit-large">Register Student & Upload Photos</button>
                </div>

            </form>
        </main>
    </div>

    <script>
        document.getElementById('photos').addEventListener('change', function(event) {
            const gallery = document.getElementById('uploadGallery');
            gallery.innerHTML = ''; // Clear previous previews
            const files = event.target.files;
            
            if (files) {
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    if (file.type.startsWith('image/')) {
                        const reader = new FileReader();
                        reader.onload = function(e) {
                            const img = document.createElement('img');
                            img.src = e.target.result;
                            // Adding inline styles to perfectly match the UI cards
                            img.style.width = '80px';
                            img.style.height = '80px';
                            img.style.objectFit = 'cover';
                            img.style.borderRadius = '0.5rem';
                            img.style.border = '1px solid #e5e7eb';
                            img.style.boxShadow = '0 1px 2px rgba(0,0,0,0.05)';
                            gallery.appendChild(img);
                        }
                        reader.readAsDataURL(file);
                    }
                }
            }
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>