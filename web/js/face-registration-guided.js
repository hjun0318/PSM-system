document.addEventListener('DOMContentLoaded', async function() {
    const video = document.getElementById('webcamVideo');
    const overlayCanvas = document.getElementById('overlayCanvas');
    const instructionBox = document.getElementById('captureInstruction');
    const manualCaptureBtn = document.getElementById('manualCaptureBtn');
    const placeholder = document.getElementById('cameraPlaceholder');
    const gallery = document.getElementById('photoGallery');
    const startBtn = document.getElementById('startCameraBtn');
    const endBtn = document.getElementById('endCameraBtn');
    const form = document.getElementById('studentFaceForm');
    const fileInput = document.getElementById('photos');
    const uploadGallery = document.getElementById('uploadGallery');
    const poseCard = document.getElementById('guidedPoseCard');
    const poseIconEl = document.getElementById('guidedPoseIcon');
    const poseStepEl = document.getElementById('guidedPoseStep');
    const poseTitleEl = document.getElementById('guidedPoseTitle');
    const poseDescEl = document.getElementById('guidedPoseDesc');
    const progressFillEl = document.getElementById('guidedProgressFill');
    const camOverlay = document.getElementById('cameraPoseOverlay');
    const camOverlayIcon = document.getElementById('overlayPoseIcon');
    const camOverlayText = document.getElementById('overlayPoseText');
    const faceOval = document.getElementById('faceOvalGuide');

    let videoStream = null;
    let captureState = 0; 
    let modelsLoaded = false;
    let isDetecting = false; 
    let holdCounter = 0;
    const REQUIRED_HOLDS = 5; 

    // --- 11-STEP SEQUENCE LOGIC WITH VISUAL ICONS & SHORT HUD CUES ---
    const CAPTURE_STEPS = [
        { title: "1. Straight Front", icon: "🙂", short: "LOOK STRAIGHT", msg: "Center your face inside the oval and look straight at the camera", check: (y, p) => y > 0.35 && y < 0.65 },
        { title: "2. Slight Left", icon: "⬅️", short: "TURN LEFT ~15°", msg: "Turn your head SLIGHTLY to the left (~15°)", check: (y, p) => y >= 0.55 && y <= 0.75 },
        { title: "3. Slight Right", icon: "➡️", short: "TURN RIGHT ~15°", msg: "Turn your head SLIGHTLY to the right (~15°)", check: (y, p) => y >= 0.25 && y <= 0.45 },
        { title: "4. Full Left", icon: "⏪", short: "TURN FURTHER LEFT ~30°", msg: "Turn your head FURTHER left (~30°)", check: (y, p) => y > 0.75 },
        { title: "5. Full Right", icon: "⏩", short: "TURN FURTHER RIGHT ~30°", msg: "Turn your head FURTHER right (~30°)", check: (y, p) => y < 0.25 },
        { title: "6. Look Down", icon: "⬇️", short: "TILT HEAD DOWN", msg: "Tilt your chin slightly DOWN while keeping eyes visible", check: (y, p) => p > 0.37 },
        { title: "7. Look Up", icon: "⬆️", short: "TILT HEAD UP", msg: "Tilt your chin slightly UP toward the top of the screen", check: (y, p) => p < 0.25 },
        { title: "8. Dim Light", icon: "🌙", short: "DIM LIGHT • CLICK CAPTURE", msg: "Dim room lights or move to softer lighting, then click Capture Now.", manual: true },
        { title: "9. Bright Light", icon: "☀️", short: "BRIGHT LIGHT • CLICK CAPTURE", msg: "Screen is bright white to illuminate your face. Look straight and click Capture Now.", manual: true },
        { title: "10. Glasses On", icon: "👓", short: "GLASSES ON • CLICK CAPTURE", msg: "Put on your glasses (if you wear them), look straight, and click Capture Now.", manual: true },
        { title: "11. Face with Mask", icon: "😷", short: "WEAR MASK • CLICK CAPTURE", msg: "Wear your face mask (covering nose & mouth), look straight, and click Capture Face with Mask.", manual: true }
    ];

    function updateVisualGuide(stepIdx, isMatched, holdNow) {
        if (!poseCard || stepIdx >= CAPTURE_STEPS.length) return;
        const step = CAPTURE_STEPS[stepIdx];
        poseCard.classList.add('active');
        if (camOverlay) camOverlay.classList.add('active');
        if (faceOval) faceOval.classList.add('active');

        if (poseIconEl) poseIconEl.textContent = step.icon || '🙂';
        if (poseStepEl) poseStepEl.textContent = `Step ${stepIdx + 1} of ${CAPTURE_STEPS.length}`;
        if (poseTitleEl) poseTitleEl.textContent = step.title.replace(/^\d+\.\s*/, '');
        if (poseDescEl) poseDescEl.textContent = step.msg;
        if (progressFillEl) progressFillEl.style.width = `${Math.round((stepIdx / CAPTURE_STEPS.length) * 100)}%`;

        if (camOverlay) camOverlay.classList.toggle('matched', Boolean(isMatched));
        if (faceOval) faceOval.classList.toggle('matched', Boolean(isMatched));
        if (camOverlayIcon) camOverlayIcon.textContent = isMatched ? '✅' : (step.icon || '🙂');
        if (camOverlayText) {
            camOverlayText.textContent = isMatched
                ? `HOLD STEADY (${holdNow}/${REQUIRED_HOLDS})`
                : step.short;
        }
    }

    // --- STRICT UPLOAD VALIDATION ---
    fileInput.addEventListener('change', function(event) {
        uploadGallery.innerHTML = ''; 
        const files = event.target.files;
        
        if (files.length < 10 || files.length > 11) {
            PSM.alert("Please upload 10 or 11 photos (including face with mask).");
            fileInput.value = ''; 
            return;
        }

        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            if (!['image/jpeg', 'image/png', 'image/jpg'].includes(file.type) || file.size > 5242880) {
                PSM.alert(`File "${file.name}" is invalid or exceeds 5MB.`);
                fileInput.value = '';
                uploadGallery.innerHTML = '';
                return;
            }

            const reader = new FileReader();
            reader.onload = function(e) {
                const img = document.createElement('img');
                img.src = e.target.result;
                img.style.width = '60px'; img.style.height = '60px';
                img.style.objectFit = 'cover'; img.style.borderRadius = '0.5rem';
                uploadGallery.appendChild(img);
            }
            reader.readAsDataURL(file);
        }
    });

    // --- PRE-CAPTURE INSTRUCTION MODAL ---
    function showPreCaptureInstructions(onConfirm) {
        const modalOverlay = document.createElement('div');
        modalOverlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:var(--psm-overlay, rgba(0,0,0,0.6));z-index:9999;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(6px);animation: psm-fade-in 0.25s ease;';
        
        const modalBox = document.createElement('div');
        modalBox.style.cssText = 'background:var(--psm-surface-solid, #ffffff);border:1px solid var(--psm-border);color:var(--psm-text);padding:2rem;border-radius:1rem;max-width:500px;width:90%;box-shadow:var(--psm-shadow-xl);text-align:center;animation: psm-modal-pop 0.3s cubic-bezier(0.16, 1, 0.3, 1);';
        
        modalBox.innerHTML = `
            <h3 style="font-size:1.5rem;font-weight:700;margin-bottom:0.5rem;color:var(--psm-text);">Preparation Guide</h3>
            <p style="color:var(--psm-text-muted);margin-bottom:1.5rem;font-size:0.95rem;">Please follow these steps for highly accurate exam face recognition.</p>
            
            <div style="display:flex;justify-content:space-around;margin-bottom:1.5rem;background:var(--psm-surface-2);border:1px solid var(--psm-border);padding:1rem;border-radius:0.75rem;">
                <div style="text-align:center; flex: 1;">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">👤✨</div>
                    <p style="font-size:0.8rem;font-weight:700;color:var(--psm-text);">Clear Face<br><span style="font-weight:400;font-size:0.7rem;color:var(--psm-text-muted);">(Steps 1-9)</span></p>
                </div>
                <div style="text-align:center; flex: 1; border-left:1px solid var(--psm-border); border-right:1px solid var(--psm-border);">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">👓</div>
                    <p style="font-size:0.8rem;font-weight:700;color:var(--psm-text);">With Glasses<br><span style="font-weight:400;font-size:0.7rem;color:var(--psm-text-muted);">(Step 10)</span></p>
                </div>
                <div style="text-align:center; flex: 1;">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">😷</div>
                    <p style="font-size:0.8rem;font-weight:700;color:var(--psm-text);">With Mask<br><span style="font-weight:400;font-size:0.7rem;color:var(--psm-text-muted);">(Step 11)</span></p>
                </div>
            </div>
            
            <ul style="text-align:left;color:var(--psm-text);font-size:0.95rem;line-height:1.6;margin-bottom:1.5rem;padding-left:1.5rem;">
                <li>Ensure you are in a <strong>well-lit environment</strong>.</li>
                <li>Keep your face unobstructed for the initial angle captures (Steps 1-9).</li>
                <li>You will be prompted to wear glasses for Step 10 (if you wear them).</li>
                <li>For <strong>Step 11</strong>, put on your face mask or cover your nose and mouth like standard exam hall conditions.</li>
            </ul>
            
            <div style="display:flex;flex-direction:column;gap:0.5rem;">
                <button id="confirmInstructionBtn" class="psm-btn psm-btn--primary" style="width:100%;padding:0.75rem;font-size:1rem;font-weight:600;cursor:pointer;">
                    I Understand, Start Camera
                </button>
                <button id="cancelInstructionBtn" type="button" class="psm-btn psm-btn--secondary" style="width:100%;padding:0.75rem;font-size:1rem;font-weight:600;cursor:pointer;">
                    Cancel
                </button>
            </div>
        `;
        
        modalOverlay.appendChild(modalBox);
        document.body.appendChild(modalOverlay);
        
        document.getElementById('confirmInstructionBtn').addEventListener('click', () => {
            document.body.removeChild(modalOverlay);
            onConfirm();
        });

        document.getElementById('cancelInstructionBtn').addEventListener('click', () => {
            document.body.removeChild(modalOverlay);
        });
    }

    // --- LOAD MODELS ---
    async function loadModels() {
        if (modelsLoaded) return;
        instructionBox.classList.remove('hidden');
        instructionBox.textContent = "Loading AI Models...";
        try {
            await faceapi.nets.tinyFaceDetector.loadFromUri('models');
            await faceapi.nets.faceLandmark68Net.loadFromUri('models');
            modelsLoaded = true;
            instructionBox.textContent = "Models Loaded. Click Start.";
        } catch (e) {
            console.error(e);
            instructionBox.textContent = "Error loading AI models. Check models folder.";
        }
    }
    loadModels();

    // --- GUIDED CAMERA CAPTURE ---
    startBtn.addEventListener('click', async () => {
        if (!modelsLoaded) return;
        
        showPreCaptureInstructions(async () => {
            captureState = 0;
            holdCounter = 0;
            gallery.innerHTML = ''; 

            try {
                videoStream = await navigator.mediaDevices.getUserMedia({ video: true });
                video.srcObject = videoStream;
                video.classList.remove('hidden');
                overlayCanvas.classList.remove('hidden');
                placeholder.classList.add('hidden');
                startBtn.classList.add('hidden');
                endBtn.classList.remove('hidden');
                
                video.onplay = () => {
                    faceapi.matchDimensions(overlayCanvas, { width: video.videoWidth, height: video.videoHeight });
                    detectLoop(); 
                };
            } catch (err) {
                PSM.alert("Camera access denied.");
            }
        });
    });

    async function detectLoop() {
        if (captureState >= 11 || !videoStream) return;
        
        if (isDetecting) {
            requestAnimationFrame(detectLoop);
            return;
        }

        isDetecting = true;
        const currentStep = CAPTURE_STEPS[captureState];

        // --- STEP 9 BRIGHT SCREEN ILLUMINATION (SOFTBOX LIGHT) ---
        if (currentStep.title.includes("9. Bright Light")) {
            document.documentElement.classList.add('psm-softbox-active');
            document.body.classList.add('psm-softbox-active');
        } else {
            document.documentElement.classList.remove('psm-softbox-active');
            document.body.classList.remove('psm-softbox-active');
        }

        const options = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.5 });
        const detections = await faceapi.detectSingleFace(video, options).withFaceLandmarks();
        
        if (captureState >= 11 || !videoStream) {
            isDetecting = false;
            return;
        }

        const ctx = overlayCanvas.getContext('2d');
        ctx.clearRect(0, 0, overlayCanvas.width, overlayCanvas.height);

        if (detections) {
            const resized = faceapi.resizeResults(detections, { width: video.videoWidth, height: video.videoHeight });
            faceapi.draw.drawFaceLandmarks(overlayCanvas, resized);
        }

        // --- MANUAL STEP LOGIC (Bright light, glasses, face with mask) ---
        if (currentStep.manual) {
            updateVisualGuide(captureState, false, 0);
            instructionBox.textContent = `Step ${captureState + 1}/11: ${currentStep.msg}`;
            instructionBox.className = "instruction-box warning";
            manualCaptureBtn.classList.remove('hidden');
            
            // Allow manual capture if face detected, OR for mask/bright light steps where contrast/lower landmarks may be occluded
            if (detections || currentStep.title.includes("Mask") || currentStep.title.includes("Bright Light")) {
                manualCaptureBtn.disabled = false;
                manualCaptureBtn.style.opacity = '1';
                manualCaptureBtn.style.cursor = 'pointer';
                manualCaptureBtn.textContent = currentStep.title.includes("Mask") ? "Capture Face with Mask" : "Capture Now";
            } else {
                manualCaptureBtn.disabled = true;
                manualCaptureBtn.style.opacity = '0.5';
                manualCaptureBtn.style.cursor = 'not-allowed';
                manualCaptureBtn.textContent = "Face Not Detected";
            }
            
            isDetecting = false;
            requestAnimationFrame(detectLoop);
            return;
        }

        // --- AUTO STEP LOGIC ---
        if (detections) {
            const landmarks = detections.landmarks;
            const noseTip = landmarks.getNose()[3]; 
            const bridge = landmarks.getNose()[0];
            const jawLeft = landmarks.getJawOutline()[0];
            const jawRight = landmarks.getJawOutline()[16];
            const chin = landmarks.getJawOutline()[8];

            const yaw = (noseTip.x - jawLeft.x) / (jawRight.x - jawLeft.x);
            const pitch = (noseTip.y - bridge.y) / (chin.y - bridge.y);

            if (currentStep.check(yaw, pitch)) {
                holdCounter++;
                updateVisualGuide(captureState, true, holdCounter);
                instructionBox.className = "instruction-box success";
                instructionBox.textContent = `Perfect! Hold steady... ${holdCounter}/${REQUIRED_HOLDS}`;
                
                if (holdCounter >= REQUIRED_HOLDS) {
                    autoCapture(currentStep.title);
                    holdCounter = 0; 
                }
            } else {
                holdCounter = 0;
                updateVisualGuide(captureState, false, 0);
                instructionBox.className = "instruction-box";
                instructionBox.textContent = `Step ${captureState + 1}/11: ${currentStep.msg}`;
            }
        } else {
            holdCounter = 0;
            updateVisualGuide(captureState, false, 0);
            instructionBox.className = "instruction-box warning";
            instructionBox.textContent = "No face detected. Step into frame.";
        }

        isDetecting = false;
        requestAnimationFrame(detectLoop);
    }

    manualCaptureBtn.addEventListener('click', () => {
        if (!manualCaptureBtn.disabled) {
            manualCaptureBtn.classList.add('hidden');
            autoCapture(CAPTURE_STEPS[captureState].title);
        }
    });

    function autoCapture(angleName) {
        instructionBox.textContent = "Capturing...";
        instructionBox.className = "instruction-box success";
        
        const captureCanvas = document.getElementById('captureCanvas');
        captureCanvas.width = video.videoWidth;
        captureCanvas.height = video.videoHeight;
        captureCanvas.getContext('2d').drawImage(video, 0, 0);
        
        const imageData = captureCanvas.toDataURL('image/jpeg', 0.9);
        
        const img = document.createElement('img');
        img.src = imageData;
        img.style.width = '60px'; img.style.height = '60px';
        img.style.objectFit = 'cover'; img.style.borderRadius = '0.5rem';

        const hiddenInput = document.createElement('input');
        hiddenInput.type = 'hidden';
        hiddenInput.name = 'captured_faces[]';
        hiddenInput.value = imageData;

        const container = document.createElement('div');
        container.style.display = 'inline-block';
        container.style.margin = '3px';
        container.style.position = 'relative';

        const label = document.createElement('span');
        label.textContent = angleName.split('.')[0]; 
        label.style.position = 'absolute'; label.style.bottom = '2px'; label.style.left = '5px';
        label.style.fontSize = '12px'; label.style.color = '#fff';
        label.style.background = 'rgba(0,0,0,0.7)'; label.style.padding = '2px 4px';
        
        container.appendChild(img);
        container.appendChild(hiddenInput);
        container.appendChild(label);
        gallery.appendChild(container);

        captureState++;
        
        if (captureState >= 11) {
            endCamera();
        }
    }

    function endCamera() {
        if (videoStream) {
            videoStream.getTracks().forEach(track => track.stop());
            videoStream = null;
        }
        
        document.documentElement.classList.remove('psm-softbox-active');
        document.body.classList.remove('psm-softbox-active');

        if (poseCard) poseCard.classList.remove('active');
        if (camOverlay) camOverlay.classList.remove('active', 'matched');
        if (faceOval) faceOval.classList.remove('active', 'matched');
        if (progressFillEl && captureState >= 11) progressFillEl.style.width = '100%';
        
        video.classList.add('hidden');
        overlayCanvas.classList.add('hidden');
        manualCaptureBtn.classList.add('hidden');
        placeholder.classList.remove('hidden');
        startBtn.classList.remove('hidden');
        endBtn.classList.add('hidden');
        
        if (captureState >= 11) {
            instructionBox.textContent = "All 11 photos captured (including face with mask)! Ready to submit.";
            instructionBox.className = "instruction-box success";
        } else {
            instructionBox.classList.add('hidden');
        }
    }

    endBtn.addEventListener('click', endCamera);
});