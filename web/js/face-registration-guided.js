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

    // --- Softbox Screen Light Element ---
    const softboxLight = document.createElement('div');
    softboxLight.id = "softboxLight";
    softboxLight.style.cssText = "position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background-color: #ffffff; z-index: 900; display: none; opacity: 0.95;";
    document.body.appendChild(softboxLight);

    let videoStream = null;
    let captureState = 0; 
    let modelsLoaded = false;
    let isDetecting = false; 
    let holdCounter = 0;
    const REQUIRED_HOLDS = 5; 

    // --- 10-STEP SEQUENCE LOGIC ---
    const CAPTURE_STEPS = [
        { title: "1. Straight Front", msg: "Look straight at the camera", check: (y, p) => y > 0.35 && y < 0.65 },
        { title: "2. Slight Left", msg: "Turn head SLIGHTLY left (~15°)", check: (y, p) => y >= 0.55 && y <= 0.75 },
        { title: "3. Slight Right", msg: "Turn head SLIGHTLY right (~15°)", check: (y, p) => y >= 0.25 && y <= 0.45 },
        { title: "4. Full Left", msg: "Turn head further LEFT (~30°)", check: (y, p) => y > 0.75 },
        { title: "5. Full Right", msg: "Turn head further RIGHT (~30°)", check: (y, p) => y < 0.25 },
        { title: "6. Look Down", msg: "Tilt head slightly DOWN", check: (y, p) => p > 0.37 },
        { title: "7. Look Up", msg: "Tilt head slightly UP", check: (y, p) => p < 0.25 },
        { title: "8. Dim Light", msg: "Dim room lights. Look straight.", manual: true },
        { title: "9. Bright Light", msg: "Look straight. Screen will flash bright white.", manual: true },
        { title: "10. Glasses On", msg: "Put on your glasses (if any) and look straight.", manual: true } 
    ];

    // --- STRICT UPLOAD VALIDATION ---
    fileInput.addEventListener('change', function(event) {
        uploadGallery.innerHTML = ''; 
        const files = event.target.files;
        
        if (files.length > 10) {
            alert("Please upload exactly 10 photos.");
            fileInput.value = ''; 
            return;
        }

        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            if (!['image/jpeg', 'image/png', 'image/jpg'].includes(file.type) || file.size > 5242880) {
                alert(`File "${file.name}" is invalid or exceeds 5MB.`);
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
        modalOverlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.7);z-index:9999;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);';
        
        const modalBox = document.createElement('div');
        modalBox.style.cssText = 'background:#ffffff;padding:2rem;border-radius:1rem;max-width:500px;width:90%;box-shadow:0 10px 25px rgba(0,0,0,0.2);text-align:center;';
        
        modalBox.innerHTML = `
            <h3 style="font-size:1.5rem;font-weight:700;margin-bottom:0.5rem;color:#111827;">Preparation Guide</h3>
            <p style="color:#6b7280;margin-bottom:1.5rem;font-size:0.95rem;">Please follow these rules for highly accurate face recognition.</p>
            
            <div style="display:flex;justify-content:space-around;margin-bottom:1.5rem;background:#f3f4f6;padding:1rem;border-radius:0.75rem;">
                <div style="text-align:center; flex: 1;">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">😷❌</div>
                    <p style="font-size:0.8rem;font-weight:700;color:#374151;">No Masks</p>
                </div>
                <div style="text-align:center; flex: 1; border-left:1px solid #d1d5db; border-right:1px solid #d1d5db;">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">🧢❌</div>
                    <p style="font-size:0.8rem;font-weight:700;color:#374151;">No Hats</p>
                </div>
                <div style="text-align:center; flex: 1;">
                    <div style="font-size:2.5rem; margin-bottom:0.25rem;">👓❌</div>
                    <p style="font-size:0.8rem;font-weight:700;color:#374151;">No Glasses<br><span style="font-weight:400;font-size:0.7rem;">(Steps 1-9)</span></p>
                </div>
            </div>
            
            <ul style="text-align:left;color:#4b5563;font-size:0.95rem;line-height:1.6;margin-bottom:1.5rem;padding-left:1.5rem;">
                <li>Ensure you are in a <strong>well-lit environment</strong>.</li>
                <li>Remove your glasses for the first 9 steps to allow the AI to map your eyes.</li>
                <li>You will be prompted to wear your glasses again for Step 10.</li>
            </ul>
            
            <button id="confirmInstructionBtn" style="background:#2563eb;color:#ffffff;width:100%;padding:0.75rem;border-radius:0.5rem;border:none;font-size:1.05rem;font-weight:600;cursor:pointer;transition:background 0.2s;">
                I Understand, Start Camera
            </button>
        `;
        
        modalOverlay.appendChild(modalBox);
        document.body.appendChild(modalOverlay);
        
        document.getElementById('confirmInstructionBtn').addEventListener('click', () => {
            document.body.removeChild(modalOverlay);
            onConfirm();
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
                alert("Camera access denied.");
            }
        });
    });

    async function detectLoop() {
        if (captureState >= 10 || !videoStream) return;
        
        if (isDetecting) {
            requestAnimationFrame(detectLoop);
            return;
        }

        isDetecting = true;
        const currentStep = CAPTURE_STEPS[captureState];

        // --- DYNAMIC Z-INDEX TOGGLING ---
        if (currentStep.title === "9. Bright Light") {
            softboxLight.style.display = 'block';
            document.querySelector('.video-wrapper').style.position = 'relative';
            document.querySelector('.video-wrapper').style.zIndex = '901';
            document.querySelector('.camera-controls').style.position = 'relative';
            document.querySelector('.camera-controls').style.zIndex = '901';
            instructionBox.style.position = 'relative';
            instructionBox.style.zIndex = '901';
        } else {
            softboxLight.style.display = 'none';
            // Instantly clear the inline styles so the UI falls back to normal CSS stacking
            document.querySelector('.video-wrapper').style.zIndex = '';
            document.querySelector('.camera-controls').style.zIndex = '';
            instructionBox.style.zIndex = '';
        }

        const options = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.5 });
        const detections = await faceapi.detectSingleFace(video, options).withFaceLandmarks();
        
        if (captureState >= 10 || !videoStream) {
            isDetecting = false;
            return;
        }

        const ctx = overlayCanvas.getContext('2d');
        ctx.clearRect(0, 0, overlayCanvas.width, overlayCanvas.height);

        if (detections) {
            const resized = faceapi.resizeResults(detections, { width: video.videoWidth, height: video.videoHeight });
            faceapi.draw.drawFaceLandmarks(overlayCanvas, resized);
        }

        // --- MANUAL STEP LOGIC ---
        if (currentStep.manual) {
            instructionBox.textContent = `Step ${captureState + 1}/10: ${currentStep.msg}`;
            instructionBox.className = "instruction-box warning";
            manualCaptureBtn.classList.remove('hidden');
            
            if (detections) {
                manualCaptureBtn.disabled = false;
                manualCaptureBtn.style.opacity = '1';
                manualCaptureBtn.style.cursor = 'pointer';
                manualCaptureBtn.textContent = "Capture Now";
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

            console.log(
                "Step:", captureState + 1,
                "Yaw:", yaw.toFixed(3),
                "Pitch:", pitch.toFixed(3)
            );

            if (currentStep.check(yaw, pitch)) {
                holdCounter++;
                instructionBox.className = "instruction-box success";
                instructionBox.textContent = `Perfect! Hold steady... ${holdCounter}/${REQUIRED_HOLDS}`;
                
                if (holdCounter >= REQUIRED_HOLDS) {
                    autoCapture(currentStep.title);
                    holdCounter = 0; 
                }
            } else {
                holdCounter = 0;
                instructionBox.className = "instruction-box";
                instructionBox.textContent = `Step ${captureState + 1}/10: ${currentStep.msg}`;
            }
        } else {
            holdCounter = 0;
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
        
        if (captureState >= 10) {
            endCamera();
        }
    }

    function endCamera() {
        if (videoStream) {
            videoStream.getTracks().forEach(track => track.stop());
            videoStream = null;
        }
        
        softboxLight.style.display = 'none'; 
        // Reset z-indexes on completion
        document.querySelector('.video-wrapper').style.zIndex = '';
        document.querySelector('.camera-controls').style.zIndex = '';
        instructionBox.style.zIndex = '';
        
        video.classList.add('hidden');
        overlayCanvas.classList.add('hidden');
        manualCaptureBtn.classList.add('hidden');
        placeholder.classList.remove('hidden');
        startBtn.classList.remove('hidden');
        endBtn.classList.add('hidden');
        
        if (captureState >= 10) {
            instructionBox.textContent = "All 10 photos captured! Ready to submit.";
            instructionBox.className = "instruction-box success";
        } else {
            instructionBox.classList.add('hidden');
        }
    }

    endBtn.addEventListener('click', endCamera);
});