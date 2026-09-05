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

    let videoStream = null;
    let captureState = 0; 
    let modelsLoaded = false;
    let isDetecting = false; 
    let holdCounter = 0;
    // Lowered from 8 to 5. You only need to hold the pose for ~0.5 seconds now.
    const REQUIRED_HOLDS = 5; 

    // --- 10-STEP SEQUENCE LOGIC (UPDATED) ---
    // Yaw > 0.55 is Left. Yaw < 0.45 is Right. Pitch > 0.55 is Down. Pitch < 0.45 is Up.
    const CAPTURE_STEPS = [
        // Removed the "p" (pitch) requirement from Step 1 so it doesn't fail based on camera height
        { title: "1. Straight Front", msg: "Look straight at the camera", check: (y, p) => y > 0.35 && y < 0.65 },
        
        // Left/Right AI Tracking (Yaw is very reliable)
        { title: "2. Slight Left", msg: "Turn head SLIGHTLY left (~15°)", check: (y, p) => y >= 0.55 && y <= 0.75 },
        { title: "3. Slight Right", msg: "Turn head SLIGHTLY right (~15°)", check: (y, p) => y >= 0.25 && y <= 0.45 },
        { title: "4. Full Left", msg: "Turn head further LEFT (~30°)", check: (y, p) => y > 0.75 },
        { title: "5. Full Right", msg: "Turn head further RIGHT (~30°)", check: (y, p) => y < 0.25 },
        
        // MANUAL STEPS: Bypassing AI for Up/Down and Lighting
        { title: "6. Look Down", msg: "Tilt head slightly DOWN", manual: true },
        { title: "7. Look Up", msg: "Tilt head slightly UP", manual: true },
        { title: "8. Dim Light", msg: "Dim room lights. Look straight.", manual: true },
        { title: "9. Bright Light", msg: "Brighten lights. Look straight.", manual: true },
        { title: "10. Angle Lighting", msg: "Free style.", manual: true }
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

    // --- GUIDED CAMERA CAPTURE (Optimized Loop) ---
    startBtn.addEventListener('click', async () => {
        if (!modelsLoaded) return;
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
                detectLoop(); // Start optimized animation frame loop
            };
        } catch (err) {
            alert("Camera access denied.");
        }
    });

    async function detectLoop() {
        if (captureState >= 10 || !videoStream) return;
        
        // Prevent overlapping requests that cause the 5-second freeze
        if (isDetecting) {
            requestAnimationFrame(detectLoop);
            return;
        }

        isDetecting = true;
        const currentStep = CAPTURE_STEPS[captureState];

        // Manual steps (8, 9, 10) do not need AI detection processing
        if (currentStep.manual) {
            instructionBox.textContent = `Step ${captureState + 1}/10: ${currentStep.msg}`;
            instructionBox.className = "instruction-box warning";
            manualCaptureBtn.classList.remove('hidden');
            
            // Clear overlay canvas
            const ctx = overlayCanvas.getContext('2d');
            ctx.clearRect(0, 0, overlayCanvas.width, overlayCanvas.height);
            
            isDetecting = false;
            requestAnimationFrame(detectLoop);
            return;
        }

        // SPEED FIX: Lower inputSize from 416 to 224 for massive speedup
        const options = new faceapi.TinyFaceDetectorOptions({ inputSize: 224, scoreThreshold: 0.5 });
        const detections = await faceapi.detectSingleFace(video, options).withFaceLandmarks();
        
        const ctx = overlayCanvas.getContext('2d');
        ctx.clearRect(0, 0, overlayCanvas.width, overlayCanvas.height);

        if (detections) {
            const resized = faceapi.resizeResults(detections, { width: video.videoWidth, height: video.videoHeight });
            faceapi.draw.drawFaceLandmarks(overlayCanvas, resized);

            // Calculate Pose Ratios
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
        manualCaptureBtn.classList.add('hidden');
        autoCapture(CAPTURE_STEPS[captureState].title);
    });

    function autoCapture(angleName) {
        // Pause briefly to display "Capturing" state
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
        label.textContent = angleName.split('.')[0]; // Shows just "1", "2" etc.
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

    // --- FORM SUBMISSION GATEKEEPER ---
    form.addEventListener('submit', function(e) {
        const hasUploaded = fileInput.files.length === 10;
        const hasCaptured = document.querySelectorAll('#photoGallery img').length === 10;

        if (!hasUploaded && !hasCaptured) {
            e.preventDefault();
            alert("Validation Error: You must provide exactly 10 images to register your profile.");
        }
    });
});