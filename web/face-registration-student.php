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

    $query = "SELECT u.name, u.email, s.faculty, s.programme_code, s.has_face
               FROM users u
               JOIN student s ON u.user_id = s.user_id
               WHERE s.matric_id = ?";
    $stmt = mysqli_prepare($conn, $query);
    mysqli_stmt_bind_param($stmt, "s", $matric_id);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $student = mysqli_fetch_assoc($result);
    mysqli_stmt_close($stmt);

    // --- NEW: Fetch currently verified photos ---
    $existing_photos = [];
    if ($student['has_face'] == 1) {
        $face_dir = '/app/shared/user_face/' . $user_id;
        if (is_dir($face_dir)) {
            foreach (scandir($face_dir) as $f) {
                if ($f !== '.' && $f !== '..' && preg_match('/\.(jpg|jpeg|png)$/i', $f)) {
                    $existing_photos[] = $f;
                }
            }
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Face Registration - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/face-registration.css">
    <script defer src="js/face-api.min.js"></script>
    <style>
        .instruction-box {
            background: #1f2937;
            color: #fff;
            padding: 0.75rem 1.5rem;
            border-radius: 0.5rem;
            font-weight: 600;
            text-align: center;
            margin-bottom: 1rem;
            transition: background 0.3s;
            width: 100%;
        }
        .instruction-box.success { background: #16a34a; }
        .instruction-box.warning { background: #ea580c; }
        
        .video-wrapper { 
            position: relative; 
            display: flex; 
            justify-content: center; 
            align-items: center; 
            width: 100%; 
            min-height: 240px; 
            background: #f3f4f6; 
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
            color: #9ca3af;
            text-align: center;
        }
        .camera-placeholder svg { width: 3rem; height: 3rem; margin-bottom: 0.5rem; }
    </style>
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
                <h2 style="font-size: 1.5rem; font-weight: 700; color: var(--text-dark);">Update Face Embeddings</h2>
                <p style="color: var(--text-muted); margin-top: 0.5rem;">Follow the camera prompts to capture all 10 required angles, or upload 10 valid photos (Max 5MB each).</p>
            </div>

            <?php if ($success_msg): ?>
                <div style="background-color: #dcfce7; color: #166534; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bbf7d0; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($success_msg) ?>
                </div>
            <?php endif; ?>
            <?php if ($error_msg): ?>
                <div style="background-color: #fef2f2; color: #dc2626; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #fecaca; text-align: center; font-weight: 500;">
                    <?= htmlspecialchars($error_msg) ?>
                </div>
            <?php endif; ?>

            <!-- NEW: Dynamic Display of Active Embeddings & Images -->
            <?php if ($student['has_face'] == 1): ?>
                <div style="background-color: #eff6ff; color: #1e3a8a; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; border: 1px solid #bfdbfe; font-weight: 500; display: flex; align-items: center; gap: 0.75rem;">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.5rem; height: 1.5rem; flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span><strong>Face Embeddings Active!</strong> Your verified biometric data is displayed below. Submitting new photos will securely overwrite these records.</span>
                </div>

                <?php if (!empty($existing_photos)): ?>
                    <div class="card" style="margin-bottom: 2rem;">
                        <h3 style="margin-bottom: 1rem; font-size: 1.125rem; font-weight: 600; color: var(--text-dark); border-bottom: 1px solid var(--border-light); padding-bottom: 0.5rem;">Your Verified Photos</h3>
                        <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                            <?php foreach ($existing_photos as $photo): ?>
                                <div style="border: 2px solid #e5e7eb; border-radius: 0.5rem; overflow: hidden; width: 80px; height: 80px;">
                                    <!-- Using secure route without URL IDs -->
                                    <img src="serve-image.php?file=<?= urlencode($photo) ?>" alt="Verified Face" style="width: 100%; height: 100%; object-fit: cover;">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <form id="studentFaceForm" action="process-student-face.php" method="post" enctype="multipart/form-data">
                <div class="registration-grid">
                    
                    <div class="card info-card" style="height: fit-content;">
                        <h3 style="margin-bottom: 1.5rem; font-size: 1.125rem; font-weight: 600; color: var(--text-dark); border-bottom: 1px solid var(--border-light); padding-bottom: 0.75rem;">Your Profile Data</h3>
                        <div class="form-group">
                            <label>Full Name</label>
                            <input type="text" value="<?= htmlspecialchars($student['name'] ?? '') ?>" disabled style="background-color: #f3f4f6;">
                        </div>
                        <div class="form-group">
                            <label>Matric Number</label>
                            <input type="text" value="<?= htmlspecialchars($matric_id) ?>" disabled style="background-color: #f3f4f6;">
                        </div>
                    </div>

                    <div class="media-column">
                        <div class="card camera-card">
                            
                            <div id="captureInstruction" class="instruction-box hidden">Loading AI Models...</div>
                            
                            <div class="video-container video-wrapper">
                                <video id="webcamVideo" autoplay playsinline class="hidden"></video>
                                <canvas id="overlayCanvas" class="hidden"></canvas>
                                
                                <div id="cameraPlaceholder" class="camera-placeholder">
                                    <svg fill="currentColor" viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
                                    <p>Webcam Feed</p>
                                </div>
                            </div>
                            
                            <div class="camera-controls" style="margin-top: 1rem; display: flex; gap: 0.5rem; justify-content: center; flex-wrap: wrap;">
                                <button type="button" id="startCameraBtn" class="btn btn-outline-blue">Start Guided Capture</button>
                                <button type="button" id="manualCaptureBtn" class="btn hidden" style="background-color: #2563eb; color: white; border: none;">Capture Now</button>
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
                                <span class="upload-subtitle">Requires exactly 10 photos (JPG/PNG, Max 5MB)</span>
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
    <script src="js/face-registration-guided.js"></script>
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
                        alert("Switching to File Upload. Your webcam captures have been cleared.");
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
                        alert("Switching to Webcam. Your file uploads have been cleared.");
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
                    errorMsg = "Validation Error: Please provide exactly 10 photos using either the webcam or file upload before submitting.";
                } else if (capturedFaces.length > 0 && capturedFaces.length !== 10) {
                    hasError = true;
                    errorMsg = `You currently have ${capturedFaces.length} webcam photos. You must capture exactly 10.`;
                } else if (uploadedFilesArray.length > 0 && uploadedFilesArray.length !== 10) {
                    hasError = true;
                    errorMsg = `You currently have ${uploadedFilesArray.length} uploaded photos. You must upload exactly 10.`;
                }
                
                if (hasError) {
                    alert(errorMsg);
                    setTimeout(() => { submitBtn.disabled = false; }, 300);
                    return false;
                }

                // --- DOUBLE-CONFIRMATION FOR EXISTING USERS ---
                if (userHasFace === 1) {
                    const confirmOverwrite = confirm(
                        "⚠️ WARNING: You already have face data registered.\n\n" +
                        "Submitting these new photos will permanently delete and overwrite your existing biometric records.\n\n" +
                        "Are you sure you want to proceed?"
                    );
                    
                    if (!confirmOverwrite) {
                        setTimeout(() => { submitBtn.disabled = false; }, 300);
                        return false; 
                    }
                }
                // ----------------------------------------------
                
                HTMLFormElement.prototype.submit.call(form);
            });
        });
    </script>
</body>
</html>