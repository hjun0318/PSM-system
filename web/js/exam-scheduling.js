// Simple UI Tab Switcher
function switchTab(tabId, btnElement) {
    document.querySelectorAll('.tab-content').forEach(tab => tab.classList.remove('active'));
    document.querySelectorAll('.pill-btn').forEach(btn => btn.classList.remove('active'));
    
    document.getElementById(tabId).classList.add('active');
    btnElement.classList.add('active');
}

function openScheduleModal(courseCode, sessionId) {
    alert("Modal logic for " + courseCode + " coming in the next step!");
    // We will build the 3-step scheduling wizard here next
}

// ================= MODAL LOGIC =================
let currentStep = 1;
let selectedCourseCode = null;
let selectedCourseName = null;
let selectedStudentCount = 0;

let selectedHallId = null;
let selectedHallName = null;
let selectedHallCapacity = 0;
let selectedHallRows = 0;
let selectedHallCols = 0;

// Seat tracking variables
let finalSeatAllocation = [];
let allStudents = [];
let unassignedStudents = [];
let currentlySelectedSeatDiv = null;
let currentSessionId = null;

document.getElementById('examDate').addEventListener('change', fetchAvailableHalls);
document.getElementById('examStartTime').addEventListener('change', fetchAvailableHalls);
document.getElementById('examEndTime').addEventListener('change', fetchAvailableHalls);

async function openScheduleModal(courseCode, courseName, studentCount, sessionId, examDate, startTime, endTime, hallId) {
    selectedCourseCode = courseCode;
    selectedCourseName = courseName;
    selectedStudentCount = studentCount;
    currentSessionId = sessionId;

    document.getElementById('modalCourseCode').innerText = courseCode;
    document.getElementById('modalCourseName').innerText = courseName;
    document.getElementById('modalStudentCount').innerText = studentCount;
    
    document.getElementById('scheduleModal').classList.remove('hidden');
    
    if (sessionId) {
        // EDIT MODE: Pre-fill data
        document.getElementById('examDate').value = examDate;
        document.getElementById('examStartTime').value = startTime;
        document.getElementById('examEndTime').value = endTime;
        
        await fetchAvailableHalls(); // Fetch halls based on pre-filled time
        
        // Auto-select the previously saved hall
        const cards = document.querySelectorAll('.hall-card');
        cards.forEach(c => {
            if (c.dataset.hallId == hallId && !c.classList.contains('disabled')) {
                c.click();
            }
        });
    } else {
        // CREATE MODE: Reset state
        selectedHallId = null;
        document.getElementById('examDate').value = '';
        document.getElementById('examStartTime').value = '';
        document.getElementById('examEndTime').value = '';
        document.getElementById('hallGridList').innerHTML = '<p style="color: #6b7280; font-size: 0.9rem; grid-column: span 2;">Please select date and time to view available halls.</p>';
    }
    
    currentStep = 1;
    updateStepperUI();
}

function closeScheduleModal() {
    document.getElementById('scheduleModal').classList.add('hidden');
}

// 3. Next/Prev Step Logic
async function nextStep() {
    if (currentStep === 1) {
        if (!document.getElementById('examDate').value || !document.getElementById('examStartTime').value || !document.getElementById('examEndTime').value) {
            alert("Please complete the Date and Time fields.");
            return;
        }
        if (!selectedHallId) {
            alert("Please select an Exam Hall.");
            return;
        }

        document.getElementById('modalNextBtn').innerText = "Generating Map...";
        document.getElementById('modalNextBtn').disabled = true;

        try {
            const response = await fetch('api-get-course-students.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'include',
                body: JSON.stringify({ 
                    course_code: selectedCourseCode,
                    session_id: currentSessionId 
                })
            });
            
            const data = await response.json();
            if (data.status === 'success') {
                allStudents = data.students;
                let existingAllocations = data.existing_allocations || [];
                
                // Set the dimension inputs
                document.getElementById('editHallCapacity').value = selectedHallCapacity;
                document.getElementById('editGridRows').value = selectedHallRows;
                document.getElementById('editGridCols').value = selectedHallCols;
                
                initializeSeatState(selectedHallRows, selectedHallCols, allStudents, existingAllocations);
                renderGridFromState();
                currentStep = 2;
            } else {
                alert("Failed to load students: " + data.message);
            }
        } catch (err) {
            alert("Network error fetching students.");
        }

        document.getElementById('modalNextBtn').disabled = false;
        
    } else if (currentStep === 2) {
        if (unassignedStudents.length > 0) {
            alert(`Action Required: You have ${unassignedStudents.length} student(s) who are not assigned to a seat. Please assign them before confirming.`);
            return;
        }
        populateSummary();
        currentStep = 3;
        
    } else if (currentStep === 3) {
        submitFinalSchedule();
        return;
    }
    updateStepperUI();
}

// --- NEW: Handle Back vs Cancel ---
function prevOrCancelStep() {
    if (currentStep === 1) {
        closeScheduleModal();
    } else {
        currentStep--;
        updateStepperUI();
    }
}

// 4. Update UI Stepper state
function updateStepperUI() {
    document.querySelectorAll('.step-content').forEach(el => el.classList.remove('active'));
    document.getElementById('step' + currentStep).classList.add('active');

    for (let i = 1; i <= 3; i++) {
        let indicator = document.getElementById('stepIndicator' + i);
        indicator.classList.remove('active', 'completed');
        if (i < currentStep) indicator.classList.add('completed');
        if (i === currentStep) indicator.classList.add('active');
    }

    // FIX: Toggle the Back/Cancel button text
    let backBtn = document.getElementById('modalBackBtn');
    backBtn.innerHTML = currentStep === 1 ? 'Cancel' : 'Back';

    let nextBtn = document.getElementById('modalNextBtn');
    nextBtn.innerHTML = currentStep === 3 ? 'Confirm Schedule &check;' : 'Continue &rarr;';
    if(currentStep === 3) {
        nextBtn.classList.add('success');
    } else {
        nextBtn.classList.remove('success');
    }
}

async function fetchAvailableHalls() {
    const date = document.getElementById('examDate').value;
    const start = document.getElementById('examStartTime').value;
    const end = document.getElementById('examEndTime').value;
    const hallList = document.getElementById('hallGridList');

    if (!date || !start || !end) return;

    hallList.innerHTML = '<p style="color: #6b7280; font-size: 0.9rem; grid-column: span 2;">Checking availability...</p>';

    try {
        const response = await fetch('api-get-halls.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'include',
            body: JSON.stringify({
                date: date,
                start_time: start,
                end_time: end,
                students: selectedStudentCount,
                session_id: currentSessionId // Pass this to ignore self-conflicts
            })
        });
        
        const data = await response.json();
        if (data.status === 'success') {
            renderHalls(data.halls);
        } else {
            hallList.innerHTML = `<p style="color: #ef4444; font-size: 0.9rem; grid-column: span 2;">Error: ${data.message}</p>`;
        }
    } catch (err) {
        hallList.innerHTML = `<p style="color: #ef4444; font-size: 0.9rem; grid-column: span 2;">Failed to fetch halls.</p>`;
    }
}

function renderHalls(halls) {
    const hallList = document.getElementById('hallGridList');
    hallList.innerHTML = '';
    selectedHallId = null; 

    if (halls.length === 0) {
        hallList.innerHTML = '<p style="color: #6b7280; font-size: 0.9rem; grid-column: span 2;">No halls exist.</p>';
        return;
    }

    halls.forEach(hall => {
        const isAvailable = hall.is_available;
        const card = document.createElement('div');
        card.className = `hall-card ${isAvailable ? '' : 'disabled'}`;
        card.dataset.hallId = hall.exam_hall_id; // Store ID for auto-selection
        
        let statusHtml = isAvailable 
            ? `<div style="color:#16a34a; font-size:0.85rem; font-weight:500; display:flex; align-items:center; gap:0.25rem;"><svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg> Available</div>`
            : `<div style="color:#ef4444; font-size:0.85rem; font-weight:500; display:flex; align-items:center; gap:0.25rem;"><svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg> ${hall.reason}</div>`;

        card.innerHTML = `
            <div style="display:flex; justify-content:space-between; margin-bottom:0.5rem;">
                <strong style="font-size:1.1rem; color:#111827;">${hall.location}</strong>
                <span style="background:#e0e7ff; color:#3730a3; padding:0.1rem 0.6rem; border-radius:99px; font-size:0.75rem; font-weight:600;">${hall.capacity} seats</span>
            </div>
            ${statusHtml}
        `;

        if (isAvailable) {
            card.onclick = function() {
                document.querySelectorAll('.hall-card').forEach(c => c.classList.remove('selected'));
                this.classList.add('selected');
                selectedHallId = hall.exam_hall_id;
                selectedHallName = hall.location;
                selectedHallCapacity = hall.capacity;
                selectedHallRows = hall.layout_rows;
                selectedHallCols = hall.layout_cols;
            };
        }
        hallList.appendChild(card);
    });
}

function updateSidebarUI() {
    if (!currentlySelectedSeatDiv) return;
    
    document.getElementById('sideSeatNumber').innerText = "Seat " + currentlySelectedSeatDiv.dataset.seatNum;
    document.getElementById('sidebarActionButtons').classList.remove('hidden');
    
    const isAssigned = currentlySelectedSeatDiv.dataset.originalState === 'assigned';
    const btnClear = document.getElementById('btnClearSeat');
    const btnChange = document.getElementById('btnChangeStudent');
    const assignControls = document.getElementById('assignControls');
    
    if (isAssigned) {
        document.getElementById('sideStudentName').innerText = currentlySelectedSeatDiv.dataset.studentName;
        document.getElementById('sideStudentMatric').innerText = currentlySelectedSeatDiv.dataset.matricId;
        btnClear.classList.remove('hidden');
        btnChange.classList.remove('hidden');
        assignControls.classList.add('hidden');
    } else {
        document.getElementById('sideStudentName').innerText = "-";
        document.getElementById('sideStudentMatric').innerText = "-";
        btnClear.classList.add('hidden');
        btnChange.classList.add('hidden');
        assignControls.classList.remove('hidden');
        
        const sel = document.getElementById('unassignedSelect');
        sel.innerHTML = '<option value="">-- Select a Student --</option>';
        unassignedStudents.forEach(st => {
            sel.innerHTML += `<option value="${st.matric_id}">${st.name} (${st.matric_id})</option>`;
        });
    }
}

// --- NEW RE-RENDER ENGINE ---
function applyNewGridDimensions() {
    const newCap = parseInt(document.getElementById('editHallCapacity').value);
    const newRows = parseInt(document.getElementById('editGridRows').value);
    const newCols = parseInt(document.getElementById('editGridCols').value);
    
    if (newRows < 1 || newCols < 1 || newCap < 1) {
        alert("Values must be greater than 0.");
        return;
    }

    if ((newRows * newCols) > newCap) {
        alert(`Validation Error: Grid size (${newRows * newCols} seats) cannot be greater than the Hall Capacity (${newCap}).`);
        return;
    }
    
    selectedHallCapacity = newCap;
    selectedHallRows = newRows;
    selectedHallCols = newCols;
    
    // 1. Keep students who are still within the new grid bounds
    let validAllocations = [];
    finalSeatAllocation.forEach(alloc => {
        if (alloc.grid_row <= newRows && alloc.grid_col <= newCols) {
            validAllocations.push(alloc);
        }
    });

    // 2. Re-initialize the state. This maps valid students, and automatically fills any remaining unassigned students into new blank seats.
    initializeSeatState(newRows, newCols, allStudents, validAllocations);
    renderGridFromState();
}

function initializeSeatState(rows, cols, students, existingAllocations) {
    finalSeatAllocation = []; 
    unassignedStudents = [];
    
    let isEditing = existingAllocations && existingAllocations.length > 0;
    let allocMap = {};
    
    if (isEditing) {
        existingAllocations.forEach(a => { allocMap[`${a.grid_row}_${a.grid_col}`] = a; });
        let assignedMatrics = existingAllocations.map(a => a.matric_id);
        students.forEach(st => {
            if (!assignedMatrics.includes(st.matric_id)) unassignedStudents.push(st);
        });
    }
    
    let seatNum = 1;
    let autoStudentIndex = 0;

    for (let r = 1; r <= rows; r++) {
        for (let c = 1; c <= cols; c++) {
            let assignedStudent = null;
            if (isEditing) {
                let existing = allocMap[`${r}_${c}`];
                if (existing) {
                    let st = students.find(s => s.matric_id === existing.matric_id);
                    assignedStudent = st ? st : { matric_id: existing.matric_id, name: existing.name || "Unknown" };
                } else if (unassignedStudents.length > 0) {
                    // SMART FEATURE: If there are empty seats and unassigned students, auto-fill them!
                    assignedStudent = unassignedStudents.shift();
                }
            } else {
                if (autoStudentIndex < students.length) {
                    assignedStudent = students[autoStudentIndex];
                    autoStudentIndex++;
                }
            }

            if (assignedStudent) {
                finalSeatAllocation.push({
                    seat_number: seatNum,
                    grid_row: r,
                    grid_col: c,
                    matric_id: assignedStudent.matric_id,
                    name: assignedStudent.name
                });
            }
            seatNum++;
        }
    }

    if (!isEditing) {
        while (autoStudentIndex < students.length) {
            unassignedStudents.push(students[autoStudentIndex]);
            autoStudentIndex++;
        }
    }
}

function renderGridFromState() {
    const rows = selectedHallRows;
    const cols = selectedHallCols;
    
    const grid = document.getElementById('seatGrid');
    grid.style.gridTemplateColumns = `repeat(${cols}, 1fr)`;
    grid.innerHTML = '';
    
    currentlySelectedSeatDiv = null;
    document.getElementById('sidebarActionButtons').classList.add('hidden');
    document.getElementById('sideStudentName').innerText = '-';
    document.getElementById('sideStudentMatric').innerText = '-';
    document.getElementById('sideSeatNumber').innerText = 'Seat --';
    
    let seatNum = 1;
    for (let r = 1; r <= rows; r++) {
        for (let c = 1; c <= cols; c++) {
            let seat = document.createElement('div');
            let allocation = finalSeatAllocation.find(a => a.grid_row === r && a.grid_col === c);
            
            if (allocation) {
                seat.className = 'seat assigned';
                seat.dataset.originalState = 'assigned';
                seat.dataset.studentName = allocation.name;
                seat.dataset.matricId = allocation.matric_id;
                allocation.seat_number = seatNum; // Ensure logical numbering updates if grid shape changes
            } else {
                seat.className = 'seat available';
                seat.dataset.originalState = 'available';
            }
            
            seat.innerText = seatNum;
            seat.dataset.seatNum = seatNum;
            seat.dataset.r = r;
            seat.dataset.c = c;
            
            seat.onclick = function() {
                document.querySelectorAll('.seat').forEach(s => {
                    if(s.classList.contains('selected')) {
                        s.classList.remove('selected');
                        s.classList.add(s.dataset.originalState);
                    }
                });
                this.className = 'seat selected';
                currentlySelectedSeatDiv = this;
                updateSidebarUI();
            };
            
            grid.appendChild(seat);
            seatNum++;
        }
    }
    updateUnassignedWarning();
}

// --- UPDATE SIDEBAR ACTIONS TO PRESERVE NAMES ---
function clearSelectedSeat() {
    if (!currentlySelectedSeatDiv) return;
    
    const matricToClear = currentlySelectedSeatDiv.dataset.matricId;
    const nameToClear = currentlySelectedSeatDiv.dataset.studentName;
    
    if (!unassignedStudents.find(s => s.matric_id === matricToClear)) {
        unassignedStudents.push({ matric_id: matricToClear, name: nameToClear });
    }
    
    finalSeatAllocation = finalSeatAllocation.filter(s => s.matric_id !== matricToClear);
    
    currentlySelectedSeatDiv.dataset.originalState = 'available';
    currentlySelectedSeatDiv.dataset.matricId = '';
    currentlySelectedSeatDiv.dataset.studentName = '';
    
    updateSidebarUI();
    updateUnassignedWarning();
}

function assignSelectedSeat() {
    if (!currentlySelectedSeatDiv) return;
    const sel = document.getElementById('unassignedSelect');
    const matric = sel.value;
    
    if (!matric) {
        alert("Please select a student from the dropdown.");
        return;
    }
    
    const student = unassignedStudents.find(s => s.matric_id === matric);
    unassignedStudents = unassignedStudents.filter(s => s.matric_id !== matric);
    
    finalSeatAllocation.push({
        seat_number: currentlySelectedSeatDiv.dataset.seatNum,
        grid_row: parseInt(currentlySelectedSeatDiv.dataset.r),
        grid_col: parseInt(currentlySelectedSeatDiv.dataset.c),
        matric_id: student.matric_id,
        name: student.name
    });
    
    currentlySelectedSeatDiv.dataset.originalState = 'assigned';
    currentlySelectedSeatDiv.dataset.matricId = student.matric_id;
    currentlySelectedSeatDiv.dataset.studentName = student.name;
    
    updateSidebarUI();
    updateUnassignedWarning();
}

function updateUnassignedWarning() {
    const warningBox = document.getElementById('unassignedWarning');
    if (unassignedStudents.length > 0) {
        document.getElementById('unassignedCount').innerText = unassignedStudents.length;
        warningBox.classList.remove('hidden');
    } else {
        warningBox.classList.add('hidden');
    }
}

// --- NEW: Helper to convert 24-hour time to a.m./p.m. ---
function formatTimeAMPM(time24) {
    if (!time24) return "-";
    let [hours, minutes] = time24.split(':');
    hours = parseInt(hours, 10);
    let ampm = hours >= 12 ? 'p.m.' : 'a.m.';
    hours = hours % 12;
    hours = hours ? hours : 12; // the hour '0' should be '12'
    return `${hours}:${minutes} ${ampm}`;
}

function populateSummary() {
    document.getElementById('summaryCourse').innerText = selectedCourseCode;
    
    const rawDate = document.getElementById('examDate').value;
    const dateObj = new Date(rawDate);
    document.getElementById('summaryDate').innerText = dateObj.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
    
    const startTimeFormatted = formatTimeAMPM(document.getElementById('examStartTime').value);
    const endTimeFormatted = formatTimeAMPM(document.getElementById('examEndTime').value);
    document.getElementById('summaryTime').innerText = startTimeFormatted + " - " + endTimeFormatted;
    
    document.getElementById('summaryHall').innerText = selectedHallName;
    document.getElementById('summaryStudents').innerText = selectedStudentCount + " Enrolled";
    // Uses the dynamic selectedHallCapacity
    document.getElementById('summarySeats').innerText = finalSeatAllocation.length + " / " + selectedHallCapacity + " Assigned";
}

// --- FINAL SUBMIT API ---
async function submitFinalSchedule() {
    const btn = document.getElementById('modalNextBtn');
    btn.innerText = "Saving...";
    btn.disabled = true;

    const payload = {
        session_id: currentSessionId, 
        course_code: selectedCourseCode,
        exam_date: document.getElementById('examDate').value,
        start_time: document.getElementById('examStartTime').value,
        end_time: document.getElementById('examEndTime').value,
        exam_hall_id: selectedHallId,
        hall_capacity: selectedHallCapacity,
        hall_rows: selectedHallRows,
        hall_cols: selectedHallCols,
        allocations: finalSeatAllocation
    };

    try {
        const response = await fetch('api-save-schedule.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'include',
            body: JSON.stringify(payload)
        });
        
        const rawText = await response.text();
        try {
            const data = JSON.parse(rawText);
            if (data.status === 'success') {
                window.location.reload();
            } else {
                alert("Database Error: " + data.message);
                btn.innerHTML = 'Confirm Schedule &check;';
                btn.disabled = false;
            }
        } catch (e) {
            alert("Server returned invalid data.");
            btn.disabled = false;
        }
    } catch (err) {
        alert("Network fetch failed.");
        btn.disabled = false;
    }
}

// --- SEARCH FUNCTIONALITY ---
document.getElementById('globalSearch').addEventListener('input', function(e) {
    const searchTerm = e.target.value.toLowerCase();
    
    // 1. Filter Courses Table
    const tableRows = document.querySelectorAll('#coursesTab tbody tr');
    tableRows.forEach(row => {
        const rowText = row.innerText.toLowerCase();
        row.style.display = rowText.includes(searchTerm) ? '' : 'none';
    });
    
    // 2. Filter Exam Halls Grid
    const hallCards = document.querySelectorAll('.hall-display-card');
    hallCards.forEach(card => {
        const cardText = card.innerText.toLowerCase();
        card.style.display = cardText.includes(searchTerm) ? '' : 'none';
    });
});

// --- NEW: Helper for Calendar Time Formatting ---
function formatCalTime(dateObj) {
    if (!dateObj) return '';
    let hours = dateObj.getHours();
    let minutes = dateObj.getMinutes();
    let ampm = hours >= 12 ? 'p.m.' : 'a.m.';
    hours = hours % 12;
    hours = hours ? hours : 12;
    minutes = minutes < 10 ? '0' + minutes : minutes;
    return `${hours}:${minutes}${ampm}`;
}

// ================= CALENDAR LOGIC =================

// Toggle Grid vs List View
function changeCalView(viewName, btnEl) {
    calendar.changeView(viewName);
    document.querySelectorAll('.cal-toggle-btn').forEach(btn => btn.classList.remove('active'));
    btnEl.classList.add('active');
}

// --- UPDATE TAB SWITCHER TO SHOW/HIDE TOGGLES ---
function switchTab(tabId, btnElement) {
    document.querySelectorAll('.tab-content').forEach(tab => tab.classList.remove('active'));
    document.querySelectorAll('.pill-btn').forEach(btn => btn.classList.remove('active'));
    
    document.getElementById(tabId).classList.add('active');
    btnElement.classList.add('active');

    // Show Grid/List toggles ONLY on the calendar tab
    const toggles = document.getElementById('calendarViewToggles');
    if (tabId === 'calendarTab') {
        toggles.style.display = 'flex';
        // Force calendar to redraw to fix width bugs when rendering while hidden
        setTimeout(() => { calendar.updateSize(); }, 50); 
    } else {
        toggles.style.display = 'none';
    }
}