<?php
    require_once "db.php";
    include "auth.php";

    $matric_id = isset($_SESSION['matric_id']) ? $_SESSION['matric_id'] : null;
    $user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;

    if (!$matric_id) {
        die("Access Denied: Only registered students can access this page.");
    }

    $error_msg = null;
    $success_msg = null;

    if (isset($_SESSION['success_msg'])) {
        $success_msg = $_SESSION['success_msg'];
        unset($_SESSION['success_msg']);
    }
    if (isset($_SESSION['error_msg'])) {
        $error_msg = $_SESSION['error_msg'];
        unset($_SESSION['error_msg']);
    }

    $query = "SELECT u.name, u.email, s.faculty_code, f.faculty_name, s.programme, s.has_face
               FROM users u
               JOIN student s ON u.user_id = s.user_id
               LEFT JOIN faculty f ON s.faculty_code = f.faculty_code
               WHERE s.matric_id = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "s", $matric_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $student = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    // Fetch currently verified reference & trained angle photos
    $existing_photos = [];
    $has_reference_img = false;
    $ref_filename = null;
    $ref_mtime = time();
    $uid_token = base64_encode((string)$user_id);
    if ($student && $student['has_face'] == 1) {
        $face_base = is_dir('/app/shared/user_face') ? '/app/shared/user_face' : (__DIR__ . '/../shared/user_face');
        $ref_dir = $face_base . '/' . $user_id . '/reference';
        if (is_dir($ref_dir)) {
            foreach (scandir($ref_dir) as $f) {
                if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png|webp|JPG|PNG)$/i', $f)) {
                    $has_reference_img = true;
                    $ref_filename = 'reference/' . $f;
                    $ref_mtime = @filemtime($ref_dir . '/' . $f) ?: time();
                    break;
                }
            }
        }
        $trained_dir = $face_base . '/' . $user_id . '/trained';
        if (is_dir($trained_dir)) {
            foreach (scandir($trained_dir) as $f) {
                if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png|webp|JPG|PNG)$/i', $f)) {
                    $existing_photos[] = [
                        'path' => 'trained/' . $f,
                        'mtime' => @filemtime($trained_dir . '/' . $f) ?: time()
                    ];
                }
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
    <title>Face Registration - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    <script defer src="js/face-api.min.js"></script>
    <style>
        .instruction-box {
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            color: var(--psm-text);
            padding: 0.75rem 1.5rem;
            border-radius: 0.5rem;
            font-weight: 600;
            text-align: center;
            margin-bottom: 1rem;
            transition: all 0.3s;
            width: 100%;
        }
        .instruction-box.success { background: var(--psm-success-soft); color: var(--psm-success-text); border-color: var(--psm-success-border); }
        .instruction-box.warning { background: var(--psm-warning-soft); color: var(--psm-warning-text); border-color: var(--psm-warning-border); }

        /* Visual Guided Capture HUD & Pose Card */
        .guided-pose-card {
            display: none;
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            border-radius: 0.75rem;
            padding: 0.9rem 1rem;
            margin-bottom: 0.85rem;
            gap: 0.85rem;
            align-items: center;
        }
        .guided-pose-card.active { display: flex; }
        .guided-pose-icon {
            width: 56px;
            height: 56px;
            border-radius: 0.75rem;
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border: 1px solid var(--psm-primary-ring);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.75rem;
            flex-shrink: 0;
            animation: posePulse 1.4s ease-in-out infinite;
        }
        @keyframes posePulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.07); }
        }
        .guided-pose-meta { flex: 1; min-width: 0; }
        .guided-pose-step { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--psm-primary); }
        .guided-pose-title { font-size: 1rem; font-weight: 700; color: var(--psm-text); margin: 0.1rem 0; }
        .guided-pose-desc { font-size: 0.82rem; color: var(--psm-text-muted); margin: 0; }
        .guided-progress-track { width: 100%; height: 6px; border-radius: 9999px; background: var(--psm-surface-3); overflow: hidden; margin-top: 0.45rem; }
        .guided-progress-fill { height: 100%; width: 0%; background: var(--psm-primary); transition: width 0.25s ease; }

        .camera-pose-overlay {
            position: absolute;
            top: 12px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 12;
            background: rgba(15, 23, 42, 0.82);
            color: #ffffff;
            padding: 0.45rem 1rem;
            border-radius: 9999px;
            font-size: 0.9rem;
            font-weight: 700;
            display: none;
            align-items: center;
            gap: 0.45rem;
            white-space: nowrap;
            backdrop-filter: blur(4px);
            border: 1px solid rgba(255,255,255,0.2);
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
        }
        .camera-pose-overlay.active { display: inline-flex; }
        .camera-pose-overlay.matched { background: rgba(5, 150, 105, 0.92); border-color: #6ee7b7; }
        .face-oval-guide {
            position: absolute;
            width: 52%;
            max-width: 230px;
            aspect-ratio: 3 / 4;
            border: 2.5px dashed rgba(255, 255, 255, 0.65);
            border-radius: 50%;
            pointer-events: none;
            z-index: 10;
            display: none;
            box-shadow: 0 0 0 9999px rgba(15, 23, 42, 0.18);
            transition: border-color 0.2s ease;
        }
        .face-oval-guide.active { display: block; }
        .face-oval-guide.matched { border-color: #10b981; border-style: solid; }
        
        .video-wrapper { 
            position: relative; 
            display: flex; 
            justify-content: center; 
            align-items: center; 
            width: 100%; 
            min-height: 240px; 
            background: var(--psm-surface-3); 
            border-radius: 0.5rem; 
            overflow: hidden; 
        }
        #webcamVideo { width: 100%; border-radius: 0.5rem; }
        #overlayCanvas { position: absolute; top: 0; left: 0; pointer-events: none; }
        
        .camera-placeholder {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: var(--psm-text-subtle);
            text-align: center;
        }
        .camera-placeholder svg { width: 3rem; height: 3rem; margin-bottom: 0.5rem; }

        /* --- Step 9 Bright Screen Illumination (Softbox Light) --- */
        html.psm-softbox-active,
        body.psm-softbox-active {
            background: #ffffff !important;
            background-color: #ffffff !important;
            transition: background-color 0.3s ease;
        }
        body.psm-softbox-active .main-wrapper,
        body.psm-softbox-active .content-area {
            background: #ffffff !important;
            background-color: #ffffff !important;
            transition: background-color 0.3s ease;
        }
        /* Keep layout geometry intact (opacity/visibility only, NO display:none) so .camera-card stays in its original right column */
        body.psm-softbox-active .topbar,
        body.psm-softbox-active .sidebar,
        body.psm-softbox-active .psm-sidebar,
        body.psm-softbox-active .page-header,
        body.psm-softbox-active .info-card,
        body.psm-softbox-active .upload-card,
        body.psm-softbox-active .active-biometrics-card,
        body.psm-softbox-active .divider,
        body.psm-softbox-active .form-footer {
            opacity: 0 !important;
            visibility: hidden !important;
            pointer-events: none !important;
            transition: opacity 0.3s ease;
        }
        body.psm-softbox-active .camera-card {
            background-color: #ffffff !important;
            border: 2px solid var(--psm-primary) !important;
            box-shadow: 0 0 80px 20px rgba(255, 255, 255, 0.95), 0 10px 40px rgba(0, 0, 0, 0.15) !important;
            position: relative;
            z-index: 50;
            transition: all 0.3s ease;
        }
        body.psm-softbox-active .video-wrapper {
            box-shadow: 0 0 0 4px #ffffff, 0 0 25px rgba(37, 99, 235, 0.25);
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php 
            $page_title = "Face Registration";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            <div class="page-header">
                <h2 style="font-size: 1.5rem; font-weight: 700; color: var(--text-dark);">Biometric Face Registration</h2>
                <p style="color: var(--text-muted); margin-top: 0.5rem;">Follow the camera prompts to capture all 11 required angles (including face with mask), or upload valid photos (Max 5MB each).</p>
            </div>

            <?php if ($success_msg): ?>
                <div style="background-color: var(--psm-success-soft); color: var(--psm-success-text); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-success-border); text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($success_msg) ?>
                </div>
            <?php endif; ?>
            <?php if ($error_msg): ?>
                <div style="background-color: var(--psm-danger-soft); color: var(--psm-danger); padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid var(--psm-danger-border); text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <!-- Display Registered Biometric Profile (has_face == 1) -->
            <?php if ($student && $student['has_face'] == 1): ?>
                <div class="card active-biometrics-card" style="margin-bottom: 2rem; border-left: 4px solid var(--psm-success); background: var(--psm-surface); box-shadow: var(--psm-shadow-sm); padding: 1.5rem;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1.5rem; margin-bottom: 1.5rem; border-bottom: 1px solid var(--psm-border); padding-bottom: 1.25rem;">
                        <div style="display: flex; gap: 1.25rem; align-items: center; flex-wrap: wrap;">
                            <div style="width: 100px; height: 100px; border-radius: 0.75rem; overflow: hidden; border: 2px solid var(--psm-success); box-shadow: var(--psm-shadow-sm); flex-shrink: 0; background: var(--psm-surface-2);">
                                <img src="serve-image.php?t=<?= urlencode($uid_token) ?>&type=reference&v=<?= $ref_mtime ?>" alt="Registered Reference Face" style="width: 100%; height: 100%; object-fit: cover;">
                            </div>
                            <div>
                                <div style="display: flex; align-items: center; gap: 0.6rem; margin-bottom: 0.35rem;">
                                    <h3 style="font-size: 1.25rem; font-weight: 700; color: var(--psm-text); margin: 0;"><?= htmlspecialchars($student['name'] ?? 'Student') ?></h3>
                                    <span class="psm-badge psm-badge--success" style="font-size: 0.75rem; padding: 2px 8px; display: inline-flex; align-items: center; gap: 0.25rem;">
                                        <svg fill="currentColor" viewBox="0 0 20 20" width="12" height="12"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"></path></svg>
                                        Active Biometrics
                                    </span>
                                </div>
                                <p style="margin: 0 0 0.35rem 0; color: var(--psm-text-muted); font-size: 0.9rem;">
                                    <strong>Matric ID:</strong> <?= htmlspecialchars($matric_id) ?> &nbsp;&bull;&nbsp; <strong>Faculty:</strong> <?= htmlspecialchars($student['faculty_code'] ?? 'N/A') ?>
                                </p>
                                <p style="margin: 0; color: var(--psm-text-subtle); font-size: 0.82rem;">
                                    Biometric anchor active and recognized for automated exam hall attendance. Submitting new photos below will overwrite these records.
                                </p>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($existing_photos)): ?>
                        <div>
                            <h4 style="font-size: 0.95rem; font-weight: 600; color: var(--psm-text); margin: 0 0 0.75rem 0; display: flex; align-items: center; gap: 0.5rem;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                Trained Biometric Angles (<?= count($existing_photos) ?> verified)
                            </h4>
                            <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
                                <?php foreach ($existing_photos as $photo): ?>
                                    <div style="border: 1px solid var(--psm-border-strong); border-radius: 0.5rem; overflow: hidden; width: 72px; height: 72px; box-shadow: 0 1px 2px rgba(0,0,0,0.05); background: var(--psm-surface-2);" title="<?= htmlspecialchars(basename($photo['path'])) ?>">
                                        <img src="serve-image.php?t=<?= urlencode($uid_token) ?>&file=<?= urlencode($photo['path']) ?>&v=<?= $photo['mtime'] ?>" alt="Trained Angle" style="width: 100%; height: 100%; object-fit: cover;">
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form id="studentFaceForm" action="process-student-face.php" method="post" enctype="multipart/form-data">
                <div class="registration-grid">
                    
                    <div class="card info-card" style="height: fit-content;">
                        <h3 style="margin-bottom: 1.5rem; font-size: 1.125rem; font-weight: 600; color: var(--text-dark); border-bottom: 1px solid var(--border-light); padding-bottom: 0.75rem;">Your Profile Data</h3>
                        <div class="form-group">
                            <label>Full Name</label>
                            <input type="text" value="<?= htmlspecialchars($student['name'] ?? '') ?>" disabled style="background-color: var(--psm-surface-3);">
                        </div>
                        <div class="form-group">
                            <label>Matric Number</label>
                            <input type="text" value="<?= htmlspecialchars($matric_id) ?>" disabled style="background-color: var(--psm-surface-3);">
                        </div>
                    </div>

                    <div class="media-column">
                        <div class="card camera-card">
                            
                            <div id="guidedPoseCard" class="guided-pose-card">
                                <div id="guidedPoseIcon" class="guided-pose-icon">🙂</div>
                                <div class="guided-pose-meta">
                                    <div id="guidedPoseStep" class="guided-pose-step">Step 1 of 11</div>
                                    <div id="guidedPoseTitle" class="guided-pose-title">Straight Front</div>
                                    <p id="guidedPoseDesc" class="guided-pose-desc">Center your face inside the oval and look straight at the camera.</p>
                                    <div class="guided-progress-track">
                                        <div id="guidedProgressFill" class="guided-progress-fill"></div>
                                    </div>
                                </div>
                            </div>

                            <div id="captureInstruction" class="instruction-box hidden">Loading AI Models...</div>
                            
                            <div class="video-container video-wrapper">
                                <div id="cameraPoseOverlay" class="camera-pose-overlay">
                                    <span id="overlayPoseIcon">🙂</span>
                                    <span id="overlayPoseText">Look Straight</span>
                                </div>
                                <div id="faceOvalGuide" class="face-oval-guide"></div>
                                <video id="webcamVideo" autoplay playsinline class="hidden"></video>
                                <canvas id="overlayCanvas" class="hidden"></canvas>
                                
                                <div id="cameraPlaceholder" class="camera-placeholder">
                                    <svg fill="currentColor" viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                                    <p>Webcam Feed</p>
                                </div>
                            </div>
                            
                            <div class="camera-controls" style="margin-top: 1rem; display: flex; gap: 0.5rem; justify-content: center; flex-wrap: wrap;">
                                <button type="button" id="startCameraBtn" class="btn btn-outline-blue">Start Guided Capture</button>
                                <button type="button" id="manualCaptureBtn" class="btn hidden" style="background-color: var(--psm-primary); color: white; border: none;">Capture Now</button>
                                <button type="button" id="endCameraBtn" class="btn btn-outline-gray hidden">End Camera</button>
                            </div>
                            
                            <canvas id="captureCanvas" class="hidden"></canvas>
                            <div id="photoGallery" class="photo-gallery" style="margin-top: 1rem;"></div>
                        </div>

                        <div class="divider"><span>OR</span></div>

                        <div class="card upload-card">
                            <label for="photos" class="upload-label">
                                <div class="upload-icon">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                                </div>
                                <span class="upload-title">Upload Existing Photos</span>
                                <span class="upload-subtitle">Requires 10 or 11 photos (JPG/PNG, Max 5MB)</span>
                                <input type="file" name="photos[]" id="photos" multiple accept="image/jpeg, image/png, image/jpg" class="hidden">
                            </label>
                            <div id="uploadGallery" style="display: flex; gap: 0.5rem; flex-wrap: wrap; justify-content: center; margin-top: 1rem;"></div>
                        </div>
                    </div>
                </div>
                <div class="form-footer" style="background: transparent; border: none; padding: 0; margin-top: 2rem;">
                    <button type="submit" class="btn btn-submit-large">Submit Biometric Data</button>
                </div>
            </form>
        </main>
    </div>
    <script src="js/sidebar.js"></script>
    <script src="js/face-registration-guided.js?v=<?= @filemtime(__DIR__ . '/js/face-registration-guided.js') ?: time() ?>"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Pull the biometric status directly from PHP
            const userHasFace = <?= $student['has_face'] ?? 0 ?>;
            
            const form = document.getElementById('studentFaceForm');
            const fileInput = document.getElementById('photos');
            const uploadGallery = document.getElementById('uploadGallery');
            const photoGallery = document.getElementById('photoGallery');
            const captureBtn = document.getElementById('captureBtn'); 

            let uploadedFilesArray = [];

            if (fileInput) {
                fileInput.addEventListener('change', function(e) {
                    const hiddenInputs = document.querySelectorAll('input[name="captured_faces[]"]');
                    if (hiddenInputs.length > 0 && this.files.length > 0) {
                        PSM.alert("Switching to File Upload. Your webcam captures have been cleared.");
                        if (photoGallery) photoGallery.innerHTML = '';
                        hiddenInputs.forEach(input => input.remove());
                    }

                    Array.from(this.files).forEach(file => {
                        uploadedFilesArray.push(file);
                    });
                    
                    updateFileInput();
                    renderUploadPreviews();
                });
            }

            function updateFileInput() {
                const dt = new DataTransfer();
                uploadedFilesArray.forEach(file => dt.items.add(file));
                fileInput.files = dt.files;
            }

            function renderUploadPreviews() {
                if (!uploadGallery) return;
                
                uploadGallery.innerHTML = '';
                
                uploadedFilesArray.forEach((file, index) => {
                    const wrapper = document.createElement('div');
                    wrapper.style.cssText = 'position: relative; display: inline-block; margin: 5px;';
                    wrapper.className = 'custom-upload-preview'; 
                    
                    const img = document.createElement('img');
                    img.src = URL.createObjectURL(file); 
                    img.style.cssText = 'width: 120px; height: 120px; object-fit: cover; border-radius: 0.5rem; border: 2px solid #e5e7eb;';
                    
                    const delBtn = document.createElement('button');
                    delBtn.innerHTML = 'x';
                    delBtn.style.cssText = 'position: absolute; top: -5px; right: -5px; background: #dc2626; color: white; border: none; border-radius: 50%; width: 24px; height: 24px; cursor: pointer; font-weight: bold; font-size: 14px; display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 4px rgba(0,0,0,0.2); z-index: 10;';
                    
                    delBtn.onclick = function(ev) {
                        ev.preventDefault();
                        uploadedFilesArray.splice(index, 1); 
                        updateFileInput(); 
                        renderUploadPreviews(); 
                    };
                    
                    wrapper.appendChild(img);
                    wrapper.appendChild(delBtn);
                    uploadGallery.appendChild(wrapper);
                });
            }

            if (uploadGallery) {
                const uploadObserver = new MutationObserver(function(mutations) {
                    mutations.forEach(function(mutation) {
                        mutation.addedNodes.forEach(function(node) {
                            if (node.tagName === 'IMG' || (node.tagName === 'DIV' && !node.classList.contains('custom-upload-preview'))) {
                                node.remove();
                            }
                        });
                    });
                });
                uploadObserver.observe(uploadGallery, { childList: true });
            }

            if (captureBtn) {
                captureBtn.addEventListener('click', function() {
                    if (uploadedFilesArray.length > 0) {
                        PSM.alert("Switching to Webcam. Your file uploads have been cleared.");
                        uploadedFilesArray = [];
                        updateFileInput();
                        if (uploadGallery) uploadGallery.innerHTML = '';
                    }
                });
            }

            if (photoGallery) {
                const observer = new MutationObserver(function(mutations) {
                    mutations.forEach(function(mutation) {
                        mutation.addedNodes.forEach(function(node) {
                            if (node.tagName === 'DIV' || node.tagName === 'IMG') {
                                if (node.classList.contains('has-delete-btn')) return;
                                
                                let wrapper = node;
                                if (node.tagName === 'IMG') {
                                    wrapper = document.createElement('div');
                                    wrapper.style.cssText = 'position: relative; display: inline-block; margin: 5px;';
                                    node.style.cssText = 'width: 120px; height: 120px; object-fit: cover; border-radius: 0.5rem; border: 2px solid #e5e7eb;';
                                    wrapper.classList.add('has-delete-btn');
                                    node.parentNode.insertBefore(wrapper, node);
                                    wrapper.appendChild(node);
                                } else {
                                    wrapper.style.position = 'relative';
                                    wrapper.classList.add('has-delete-btn');
                                }

                                const delBtn = document.createElement('button');
                                delBtn.innerHTML = '×';
                                delBtn.style.cssText = 'position: absolute; top: -5px; right: -5px; background: #dc2626; color: white; border: none; border-radius: 50%; width: 24px; height: 24px; cursor: pointer; font-weight: bold; font-size: 14px; display: flex; align-items: center; justify-content: center; box-shadow: 0 2px 4px rgba(0,0,0,0.2); z-index: 10;';
                                
                                delBtn.onclick = function(ev) {
                                    ev.preventDefault();
                                    const index = Array.from(photoGallery.children).indexOf(wrapper);
                                    wrapper.remove();
                                    
                                    const hiddenInputs = document.querySelectorAll('input[name="captured_faces[]"]');
                                    if (hiddenInputs[index]) {
                                        hiddenInputs[index].remove();
                                    }
                                };
                                wrapper.appendChild(delBtn);
                            }
                        });
                    });
                });
                observer.observe(photoGallery, { childList: true });
            }

            const submitBtn = document.querySelector('.btn-submit-large');

            form.addEventListener('submit', function(e) {
                e.preventDefault();
                e.stopImmediatePropagation();
                
                submitBtn.disabled = true;
                
                const capturedFaces = document.querySelectorAll('input[name="captured_faces[]"]');
                let hasError = false;
                let errorMsg = "";
                
                if (capturedFaces.length > 0 && uploadedFilesArray.length > 0) {
                    hasError = true;
                    errorMsg = "Validation Error: You cannot submit both webcam captures and uploaded files.";
                } else if (capturedFaces.length === 0 && uploadedFilesArray.length === 0) {
                    hasError = true;
                    errorMsg = "Validation Error: Please capture all 11 required angles (including face with mask) or upload valid photos before submitting.";
                } else if (capturedFaces.length > 0 && (capturedFaces.length < 10 || capturedFaces.length > 11)) {
                    hasError = true;
                    errorMsg = `You currently have ${capturedFaces.length} webcam photos. You must capture all 11 angles (including face with mask).`;
                } else if (uploadedFilesArray.length > 0 && (uploadedFilesArray.length < 10 || uploadedFilesArray.length > 11)) {
                    hasError = true;
                    errorMsg = `You currently have ${uploadedFilesArray.length} uploaded photos. You must upload 10 or 11 photos.`;
                }
                
                if (hasError) {
                    PSM.alert(errorMsg);
                    setTimeout(() => { submitBtn.disabled = false; }, 300);
                    return false;
                }

                // --- DOUBLE-CONFIRMATION FOR EXISTING USERS ---
                if (userHasFace === 1) {
                    PSM.confirm({
                        title: 'Overwrite existing face data?',
                        message: "⚠️ WARNING: You already have face data registered.\n\n" +
                            "Submitting these new photos will permanently delete and overwrite your existing biometric records.\n\n" +
                            "Are you sure you want to proceed?",
                        confirmText: 'Overwrite and submit',
                        tone: 'danger'
                    }).then(function (confirmOverwrite) {
                        if (!confirmOverwrite) {
                            setTimeout(() => { submitBtn.disabled = false; }, 300);
                            return;
                        }
                        HTMLFormElement.prototype.submit.call(form);
                    });
                    return false;
                }
                // ----------------------------------------------
                
                HTMLFormElement.prototype.submit.call(form);
            });
        });
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>