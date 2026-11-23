// UI State Toggles for the Camera Box
// function startCameraUI() {
//     const placeholder = document.getElementById('cameraPlaceholder');
//     const videoElem = document.getElementById('webcamVideo');

//     if (placeholder && videoElem) {
//         placeholder.classList.add('hidden');
//         videoElem.classList.remove('hidden');
//     }

//     // Call your existing camera script logic if it exists globally
//     if (typeof startCamera === 'function') {
//         startCamera(); 
//     }
// }

// function endCameraUI() {
//     const placeholder = document.getElementById('cameraPlaceholder');
//     const videoElem = document.getElementById('webcamVideo');

//     if (placeholder && videoElem) {
//         videoElem.classList.add('hidden');
//         placeholder.classList.remove('hidden');
//     }

//     // Call your existing camera script logic if it exists globally
//     if (typeof endCamera === 'function') {
//         endCamera(); 
//     }
// }

// document.getElementById('photos').addEventListener('change', function(event) {
//     const gallery = document.getElementById('uploadGallery');
//     gallery.innerHTML = ''; // Clear previous previews
//     const files = event.target.files;
    
//     if (files) {
//         for (let i = 0; i < files.length; i++) {
//             const file = files[i];
//             if (file.type.startsWith('image/')) {
//                 const reader = new FileReader();
//                 reader.onload = function(e) {
//                     const img = document.createElement('img');
//                     img.src = e.target.result;
//                     // Adding inline styles to perfectly match the UI cards
//                     img.style.width = '80px';
//                     img.style.height = '80px';
//                     img.style.objectFit = 'cover';
//                     img.style.borderRadius = '0.5rem';
//                     img.style.border = '1px solid #e5e7eb';
//                     img.style.boxShadow = '0 1px 2px rgba(0,0,0,0.05)';
//                     gallery.appendChild(img);
//                 }
//                 reader.readAsDataURL(file);
//             }
//         }
//     }
// });

// Global variable to hold the active camera stream
let videoStream = null;

// 1. Turn on the Camera
function startCameraUI() {
    // --- NEW FIX: Prevent orphaned streams ---
    // If the videoStream already exists, the camera is already on. Do nothing!
    if (videoStream) {
        console.log("Camera is already running.");
        return; 
    }
    // -----------------------------------------

    const video = document.getElementById('webcamVideo');
    const placeholder = document.getElementById('cameraPlaceholder');

    // SECURITY CHECK: Browsers block camera if not on localhost or HTTPS
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        PSM.alert("CAMERA BLOCKED: Your browser is blocking camera access. \n\nYou MUST run this site on 'http://localhost' or use a secure 'https://' connection.");
        return;
    }

    // Request video (webcam) permissions
    navigator.mediaDevices.getUserMedia({ video: true })
        .then(function(stream) {
            // Success: Connect stream to the video tag
            videoStream = stream;
            video.srcObject = stream;
            
            // Hide placeholder, show live video
            video.classList.remove('hidden');
            if(placeholder) placeholder.classList.add('hidden');
        })
        .catch(function(error) {
            console.error("Camera access error:", error);
            if (error.name === 'NotAllowedError') {
                PSM.alert("Permission Denied: Please change your site settings to allow the camera.");
            } else if (error.name === 'NotFoundError') {
                PSM.alert("No camera found on this device.");
            } else {
                PSM.alert("Error starting camera: " + error.message);
            }
        });
}

// 2. Capture a Photo from the Live Stream
function capturePicture() {
    const video = document.getElementById('webcamVideo');
    const canvas = document.getElementById('captureCanvas');
    const gallery = document.getElementById('photoGallery');

    if (!videoStream) {
        PSM.alert("Please start the camera first!");
        return;
    }

    // Set canvas dimensions to exactly match the video resolution
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;

    // Draw the current video frame onto the hidden canvas
    const context = canvas.getContext('2d');
    context.drawImage(video, 0, 0, canvas.width, canvas.height);

    // Convert the canvas drawing into a Base64 image string (JPEG format)
    const imageData = canvas.toDataURL('image/jpeg');

    // --- Create Visual Preview for the User ---
    const imgElement = document.createElement('img');
    imgElement.src = imageData;
    imgElement.style.width = '80px';
    imgElement.style.height = '80px';
    imgElement.style.objectFit = 'cover';
    imgElement.style.borderRadius = '0.5rem';
    imgElement.style.border = '1px solid #e5e7eb';
    imgElement.style.boxShadow = '0 1px 2px rgba(0,0,0,0.05)';

    // --- Create Hidden Input for PHP Submission ---
    const hiddenInput = document.createElement('input');
    hiddenInput.type = 'hidden';
    hiddenInput.name = 'captured_faces[]';
    hiddenInput.value = imageData;

    // Wrap them together
    const container = document.createElement('div');
    container.style.display = 'inline-block';
    container.style.margin = '5px';
    container.style.position = 'relative';
    
    // Add delete 'x' button
    const deleteBtn = document.createElement('button');
    deleteBtn.innerHTML = '&times;';
    deleteBtn.type = 'button'; // Prevent form submission when clicking 'X'
    deleteBtn.style.position = 'absolute';
    deleteBtn.style.top = '-5px';
    deleteBtn.style.right = '-5px';
    deleteBtn.style.background = '#dc2626';
    deleteBtn.style.color = 'white';
    deleteBtn.style.border = 'none';
    deleteBtn.style.borderRadius = '50%';
    deleteBtn.style.width = '20px';
    deleteBtn.style.height = '20px';
    deleteBtn.style.cursor = 'pointer';
    deleteBtn.style.fontSize = '14px';
    deleteBtn.style.lineHeight = '1';
    deleteBtn.onclick = function() {
        gallery.removeChild(container);
    };

    container.appendChild(imgElement);
    container.appendChild(hiddenInput);
    container.appendChild(deleteBtn);

    gallery.appendChild(container);
}

// 3. Turn off the Camera
function endCameraUI() {
    const video = document.getElementById('webcamVideo');
    const placeholder = document.getElementById('cameraPlaceholder');

    // If a stream is running, stop all active media tracks
    if (videoStream) {
        const tracks = videoStream.getTracks();
        tracks.forEach(track => track.stop());
        videoStream = null;
        
        // Hide live video, show placeholder
        video.classList.add('hidden');
        if(placeholder) placeholder.classList.remove('hidden');
    }
}