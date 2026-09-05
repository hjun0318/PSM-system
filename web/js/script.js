document.addEventListener("DOMContentLoaded", function() {
    const sidenav = document.getElementById('mySidenav');
    const backdrop = document.getElementById('sidebarBackdrop');

    // Make the functions globally available
    window.openNav = function() {
        if(sidenav && backdrop) {
            sidenav.classList.add('open');
            backdrop.classList.add('show');
        }
    };

    window.closeNav = function() {
        if(sidenav && backdrop) {
            sidenav.classList.remove('open');
            backdrop.classList.remove('show');
        }
    };
});

async function startCamera() {
    const webcamVideo = document.getElementById("webcamVideo");
    // webcamVideo.classList.remove('camera-not-open');
    const constraints = {
        video: {
            width: 512,
            height: 512,
            facingMode: "user",
        }
    };

    navigator.mediaDevices.getUserMedia(constraints).then((stream) => {
        currentStream = stream;
        webcamVideo.srcObject = stream;
    }).catch((error) => {
        console.error(error);
    })
}

function endCamera() {
    const webcamVideo = document.getElementById("webcamVideo");
    // webcamVideo.classList.add('camera-not-open');

    if (currentStream) {
        currentStream.getTracks().forEach(track => track.stop());

        webcamVideo.srcObject = null;
        currentStream = null; 
    } else {
        console.log("No active camera stream to stop.");
    }
}

let currentStream = null;
let capturedImagesArray = []; 

// ... keep your startCamera and endCamera functions exactly as they are ...

function capturePicture() {
    const webcamVideo = document.getElementById("webcamVideo");
    const canvas = document.getElementById("captureCanvas");
    const gallery = document.getElementById("photoGallery");

    // Check if video is streaming
    if (currentStream && webcamVideo.readyState === webcamVideo.HAVE_ENOUGH_DATA) {
        
        canvas.width = webcamVideo.videoWidth;
        canvas.height = webcamVideo.videoHeight;

        const context = canvas.getContext("2d");
        context.drawImage(webcamVideo, 0, 0, canvas.width, canvas.height);

        // Convert to image string
        const imageDataUrl = canvas.toDataURL("image/jpeg");

        // 1. Create a hidden input to hold this image string
        const hiddenInput = document.createElement("input");
        hiddenInput.type = "hidden";
        hiddenInput.name = "webcam_photos[]"; // Use array syntax for multiple photos
        hiddenInput.value = imageDataUrl;
        
        // 2. Append it to the form
        document.querySelector("form").appendChild(hiddenInput);

        // Create the UI image element
        const newImg = document.createElement("img");
        newImg.src = imageDataUrl;
        newImg.style.width = "150px"; 
        newImg.style.height = "auto";
        newImg.style.borderRadius = "5px";
        newImg.style.border = "2px solid #333";

        // Append to gallery
        gallery.appendChild(newImg);
        
    } else {
        console.warn("Camera is not active.");
    }
}

// Helper function to convert Data URL (Base64) to a binary Blob
function dataURLtoBlob(dataurl) {
    let arr = dataurl.split(','), 
        mime = arr[0].match(/:(.*?);/)[1],
        bstr = atob(arr[1]), 
        n = bstr.length, 
        u8arr = new Uint8Array(n);
    while(n--){
        u8arr[n] = bstr.charCodeAt(n);
    }
    return new Blob([u8arr], {type:mime});
}

document.addEventListener('DOMContentLoaded', function() {
    const monthYear = document.getElementById('month-year');
    const daysContainer = document.getElementById('days');
    const prevButton = document.getElementById('prev');
    const nextButton = document.getElementById('next');

    const months = [
        'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'
    ];

    let currentDate = new Date();
    let today = new Date();

    function renderCalendar(date) {
        const year = date.getFullYear();
        const month = date.getMonth();
        const firstDay = new Date(year, month, 1).getDay();
        const lastDay = new Date(year, month + 1, 0).getDate();

        monthYear.textContent = `${months[month]} ${year}`;

        daysContainer.innerHTML = '';

        const prevMonthLastDay = new Date(year, month, 0).getDate();
        for (let i = firstDay;i > 0;i--) {
            const dayDiv = document.createElement('div');
            dayDiv.textContent = prevMonthLastDay - i + 1;
            dayDiv.classList.add('fade');
            daysContainer.appendChild(dayDiv);
        }

        for (let i = 1;i <= lastDay;i++) {
            const dayDiv = document.createElement('div');
            dayDiv.textContent = i;
            if (i === today.getDate() && month === today.getMonth() && year === today.getFullYear()) {
                dayDiv.classList.add('today');
            }
            daysContainer.appendChild(dayDiv);
        }

        const nextMonthStartDay = 7 - new Date(year, month + 1, 0).getDay() - 1;
            for (let i = 1; i <= nextMonthStartDay; i++) {
                const dayDiv = document.createElement('div');
                dayDiv.textContent = i;
                dayDiv.classList.add('fade');
                daysContainer.appendChild(dayDiv);
            }
        }

        prevButton.addEventListener('click', function () {
            currentDate.setMonth(currentDate.getMonth() - 1);
            renderCalendar(currentDate);
        });

        nextButton.addEventListener('click', function () {
            currentDate.setMonth(currentDate.getMonth() + 1);
            renderCalendar(currentDate);
        });
    renderCalendar(currentDate);
});