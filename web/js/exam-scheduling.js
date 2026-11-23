// --- 2. HALL MANAGEMENT ---
function openHallModal(mode, hallId = null, location = '', capacity = '', rows = '', cols = '') {
    // Populate the inputs
    document.getElementById('hallIdInput').value = hallId || '';
    document.getElementById('hallLocation').value = location;
    document.getElementById('hallCapacity').value = capacity;
    document.getElementById('hallRows').value = rows;
    document.getElementById('hallCols').value = cols;
    document.getElementById('hallModeInput').value = mode;
    
    // Get the sections
    const infoSec = document.getElementById('hallInfoSection');
    const layoutSec = document.getElementById('hallLayoutSection');
    const title = document.getElementById('hallModalTitle');

    // Toggle visibility based on mode
    if (mode === 'add') {
        title.innerText = 'Add New Exam Hall';
        infoSec.style.display = 'block';
        layoutSec.style.display = 'block';
    } else if (mode === 'edit_info') {
        title.innerText = 'Edit Hall Info';
        infoSec.style.display = 'block';
        layoutSec.style.display = 'none';
    } else if (mode === 'edit_layout') {
        title.innerText = 'Edit Hall Grid';
        infoSec.style.display = 'none';
        layoutSec.style.display = 'block';
    }
    
    // Unhide the modal and render the grid
    document.getElementById('hallModal').classList.remove('hidden');
    generateGridPreview(); 
}

function closeHallModal() {
    document.getElementById('hallModal').classList.add('hidden');
}

function openHallEditor(hallId, isLocked, location, capacity, rows, cols) {
    if (isLocked) {
        PSM.alert("STRICT LOCK ACTIVE: You cannot edit this hall's physical grid layout because it is currently assigned to upcoming exams. You can still edit its basic info.");
        return;
    }
    openHallModal('edit_layout', hallId, location, capacity, rows, cols);
}

// LIVE GRID PREVIEW GENERATOR
function generateGridPreview() {
    const rows = parseInt(document.getElementById('hallRows').value) || 0;
    const cols = parseInt(document.getElementById('hallCols').value) || 0;
    const capacity = parseInt(document.getElementById('hallCapacity').value) || 0;
    const previewContainer = document.getElementById('miniGridPreview');
    
    if (!previewContainer) return; // Failsafe
    
    if (rows < 1 || cols < 1) {
        previewContainer.innerHTML = '<span style="color: var(--psm-text-subtle); font-size:0.85rem;">Enter rows and columns to see preview</span>';
        return;
    }
    
    if ((rows * cols) > capacity) {
        const err = document.createElement('span');
        err.style.cssText = 'color: var(--psm-danger); font-size:0.85rem; font-weight:600;';
        err.textContent = `Error: Grid size (${rows * cols}) exceeds Hall Capacity (${capacity})`;
        previewContainer.replaceChildren(err);
        return;
    }

    previewContainer.style.gridTemplateColumns = `repeat(${cols}, 1fr)`;
    previewContainer.innerHTML = '';
    
    for (let r = 1; r <= rows; r++) {
        for (let c = 1; c <= cols; c++) {
            let seatNum = (c - 1) * rows + r;
            let seat = document.createElement('div');
            seat.className = 'seat available';
            seat.style.width = '30px'; 
            seat.style.height = '30px';
            seat.style.fontSize = '0.7rem';
            seat.style.cursor = 'default';
            seat.innerText = seatNum;
            previewContainer.appendChild(seat);
        }
    }
}

async function saveHall() {
    const payload = {
        hall_id: document.getElementById('hallIdInput').value,
        location: document.getElementById('hallLocation').value,
        capacity: document.getElementById('hallCapacity').value,
        layout_rows: document.getElementById('hallRows').value,
        layout_cols: document.getElementById('hallCols').value
    };

    if (!payload.location || !payload.capacity || !payload.layout_rows || !payload.layout_cols) {
        return void PSM.alert("All fields are required.");
    }
    if ((payload.layout_rows * payload.layout_cols) > payload.capacity) {
        return void PSM.alert("Grid size cannot exceed total capacity.");
    }

    try {
        const res = await fetch('api/api-save-hall.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (data.status === 'success') window.location.reload();
        else PSM.alert("Error: " + data.message);
    } catch (e) {
        PSM.alert("Failed to save hall.");
    }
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
let globalOtherAllocations = [];

// NEW: Tracking array for Invigilators
let assignedInvigilators = [];
let availableInvigilators = [];

async function openScheduleModal(courseCode, courseName, studentCount, sessionId, examDate, startTime, endTime, hallId, academicContext, invigilatorsJSON) {
    if (!sessionId && (!studentCount || parseInt(studentCount, 10) <= 0)) {
        PSM.alert('Cannot schedule exam: There are no students registered for course ' + courseCode + '. Please ensure students are enrolled before scheduling an exam.');
        return;
    }

    selectedCourseCode = courseCode;
    selectedCourseName = courseName;
    selectedStudentCount = studentCount;
    currentSessionId = sessionId;

    document.getElementById('modalCourseCode').innerText = courseCode;
    document.getElementById('modalCourseName').innerText = courseName;
    document.getElementById('modalStudentCount').innerText = studentCount;
    document.getElementById('modalAcademicContext').innerText = academicContext;
    
    document.getElementById('scheduleModal').classList.remove('hidden');
    
    // Parse existing invigilators from the DB if they exist
    assignedInvigilators = JSON.parse(invigilatorsJSON || '[]');
    availableInvigilators = [];
    renderInvigilators();
    
    const selectEl = document.getElementById('invigilatorSelect');
    if (selectEl) {
        selectEl.innerHTML = '<option value="">-- Select Hall First --</option>';
    }

    if (sessionId) {
        document.getElementById('examDate').value = examDate;
        document.getElementById('examStartTime').value = startTime;
        document.getElementById('examEndTime').value = endTime;
        
        await fetchAvailableHalls(); 
        
        const cards = document.querySelectorAll('.hall-card');
        cards.forEach(c => {
            if (c.dataset.hallId == hallId && !c.classList.contains('disabled')) c.click();
        });
    } else {
        selectedHallId = null;
        assignedInvigilators = [];
        availableInvigilators = [];
        renderInvigilators();
        document.getElementById('examDate').value = '';
        document.getElementById('examStartTime').value = '';
        document.getElementById('examEndTime').value = '';
        document.getElementById('hallGridList').innerHTML = '<p style="color: var(--psm-text-muted); font-size: 0.9rem; grid-column: span 2;">Please select date and time to view available halls.</p>';
    }
    
    currentStep = 1;
    updateStepperUI();
}

function closeScheduleModal() {
    document.getElementById('scheduleModal').classList.add('hidden');
    selectedHallId = null;
    currentSessionId = null;
    assignedInvigilators = [];
    availableInvigilators = [];
    renderInvigilators();
    const selectEl = document.getElementById('invigilatorSelect');
    if (selectEl) {
        selectEl.innerHTML = '<option value="">-- Select Hall First --</option>';
    }
}

// --- NEW: Invigilator UI Handlers ---
async function fetchAvailableInvigilators() {
    const date = document.getElementById('examDate').value;
    const start = document.getElementById('examStartTime').value;
    const end = document.getElementById('examEndTime').value;
    const selectEl = document.getElementById('invigilatorSelect');
    
    if (!date || !start || !end || !selectedHallId) {
        selectEl.innerHTML = '<option value="">-- Select Hall First --</option>';
        return;
    }

    selectEl.innerHTML = '<option value="">Loading...</option>';

    try {
        const response = await fetch('api/api-get-invigilators.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                date: date,
                start_time: start,
                end_time: end,
                hall_id: selectedHallId,
                session_id: currentSessionId // Crucial for Edit mode
            })
        });
        const data = await response.json();
        
        if (data.status === 'success') {
            availableInvigilators = data.invigilators || [];
            const alreadyInHall = data.already_in_hall || [];
            
            // Shared invigilators must only persist if they are STILL in alreadyInHall (exact same hall and overlapping time).
            // Non-shared (manually assigned) invigilators must still be present in availableInvigilators.
            assignedInvigilators = assignedInvigilators.filter(assigned => {
                if (assigned.is_shared) {
                    return alreadyInHall.some(inv => String(inv.invigilator_id) === String(assigned.invigilator_id));
                }
                return availableInvigilators.some(inv => String(inv.invigilator_id) === String(assigned.invigilator_id));
            });
            
            // AUTO-ASSIGN LOGIC: Add existing staff for shared halls ONLY when overlapping
            if (alreadyInHall.length > 0) {
                alreadyInHall.forEach(in_hall => {
                    const existing = assignedInvigilators.find(i => String(i.invigilator_id) === String(in_hall.invigilator_id));
                    if (!existing) {
                        assignedInvigilators.push({
                            invigilator_id: in_hall.invigilator_id,
                            name: in_hall.name,
                            role: in_hall.role,
                            is_shared: true,
                            shared_course: in_hall.course_code
                        });
                    } else {
                        existing.is_shared = true;
                        existing.shared_course = in_hall.course_code;
                    }
                });
            }
            
            renderInvigilators(); 
            populateInvigilatorDropdown();
        } else {
            selectEl.innerHTML = `<option value="">Error loading</option>`;
        }
    } catch (err) {
        selectEl.innerHTML = `<option value="">Fetch failed</option>`;
    }
}

function populateInvigilatorDropdown() {
    const selectEl = document.getElementById('invigilatorSelect');
    selectEl.innerHTML = '<option value="">-- Select Invigilator --</option>';
    
    const assignedIds = assignedInvigilators.map(i => String(i.invigilator_id));
    
    availableInvigilators.forEach(inv => {
        if (!assignedIds.includes(String(inv.invigilator_id))) {
            const sharedTag = inv.is_shared_hall ? ` [Shared: ${inv.shared_course || 'Same Hall'}]` : '';
            selectEl.innerHTML += `<option value="${inv.invigilator_id}">${inv.name} (${inv.invigilator_id})${sharedTag}</option>`;
        }
    });
}

function addInvigilatorFromUI() {
    const selectEl = document.getElementById('invigilatorSelect');
    const roleEl = document.getElementById('invigilatorRole');
    const invId = selectEl.value;
    const role = roleEl.value;
    
    if (!invId) return void PSM.alert("Please select an invigilator from the dropdown.");
    
    const invObj = availableInvigilators.find(i => String(i.invigilator_id) === String(invId));
    if (invObj) {
        assignedInvigilators.push({
            invigilator_id: invObj.invigilator_id,
            name: invObj.name,
            role: role,
            is_shared: !!invObj.is_shared_hall,
            shared_course: invObj.shared_course || null
        });
        renderInvigilators();
        populateInvigilatorDropdown(); // Remove them from dropdown
    }
}

async function editInvigilator(index) {
    const current = assignedInvigilators[index];
    const newRole = await PSM.select({
        title: 'Edit Invigilator Role',
        label: `Role for ${current.name}`,
        message: 'Select the role for this invigilator:',
        value: current.role || 'Assistant',
        options: [
            { value: 'Assistant', label: 'Assistant' },
            { value: 'Chief', label: 'Chief' }
        ],
        confirmText: 'Save Role'
    });
    if (newRole) {
        assignedInvigilators[index].role = newRole;
        renderInvigilators();
    }
}

async function deleteInvigilator(index) {
    const ok = await PSM.confirm({
        title: 'Remove this invigilator?',
        message: "Are you sure you want to remove this invigilator from the session?",
        confirmText: 'Remove',
        tone: 'danger'
    });
    if (ok) {
        assignedInvigilators.splice(index, 1);
        renderInvigilators();
        populateInvigilatorDropdown(); // Put them back in dropdown
    }
}

function renderInvigilators() {
    const list = document.getElementById('invigilatorList');
    list.innerHTML = '';
    if(assignedInvigilators.length === 0) {
        list.innerHTML = '<li class="section-item" style="color: var(--psm-text-muted); justify-content: center; font-size: 0.9rem;">No invigilators assigned yet.</li>';
        return;
    }
    assignedInvigilators.forEach((inv, index) => {
        const sharedBadge = inv.is_shared 
            ? `<span style="font-size: 0.7rem; background: var(--psm-primary-soft); color: var(--psm-primary-soft-text); padding: 1px 6px; border-radius: 99px; font-weight: 600;">Shared Hall${inv.shared_course ? ' (' + inv.shared_course + ')' : ''}</span>` 
            : '';
        list.innerHTML += `
            <li class="section-item">
                <div style="display: flex; flex-direction: column; gap: 0.1rem;">
                    <div style="display: flex; align-items: center; gap: 0.4rem;">
                        <span style="font-weight: 600; color: var(--psm-text); font-size: 0.95rem;">${inv.name}</span>
                        ${sharedBadge}
                    </div>
                    <span style="font-size: 0.8rem; color: var(--psm-text-muted); text-transform: uppercase; font-weight: 500;">ID: ${inv.invigilator_id} • Role: ${inv.role}</span>
                </div>
                <div style="display: flex; gap: 0.5rem;">
                    <button type="button" class="btn-icon btn-edit" title="Edit Role" onclick="editInvigilator(${index})">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.15rem; height: 1.15rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                    </button>
                    <button type="button" class="btn-icon btn-delete" title="Remove" onclick="deleteInvigilator(${index})">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.15rem; height: 1.15rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                    </button>
                </div>
            </li>
        `;
    });
}

// --- Navigation Logic ---
async function nextStep() {
    if (currentStep === 1) {
        if (!document.getElementById('examDate').value || !document.getElementById('examStartTime').value || !document.getElementById('examEndTime').value) {
            return void PSM.alert("Please complete the Date and Time fields.");
        }
        if (!selectedHallId) return void PSM.alert("Please select an Exam Hall.");
        if (assignedInvigilators.length === 0) {
            const proceed = await PSM.confirm({
                title: 'No invigilators assigned',
                message: "Warning: You haven't assigned any invigilators to this exam. Do you want to proceed without them?",
                confirmText: 'Proceed anyway',
                tone: 'warning'
            });
            if (!proceed) return;
        }

        document.getElementById('modalNextBtn').innerText = "Generating Map...";
        document.getElementById('modalNextBtn').disabled = true;

        try {
            const response = await fetch('api/api-get-course-students.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'include',
                body: JSON.stringify({ 
                    course_code: selectedCourseCode,
                    session_id: currentSessionId,
                    exam_date: document.getElementById('examDate').value,
                    start_time: document.getElementById('examStartTime').value,
                    end_time: document.getElementById('examEndTime').value,
                    hall_id: selectedHallId
                })
            });
            
            const data = await response.json();
            if (data.status === 'success') {
                allStudents = data.students;
                let existingAllocations = data.existing_allocations || [];
                globalOtherAllocations = data.other_allocations || []; 
                
                initializeSeatState(selectedHallRows, selectedHallCols, allStudents, existingAllocations, globalOtherAllocations);
                renderGridFromState();
                currentStep = 2;
            } else PSM.alert("Failed to load students: " + data.message);
        } catch (err) { PSM.alert("Network error fetching students."); console.log(err); }
        document.getElementById('modalNextBtn').disabled = false;
        
    } else if (currentStep === 2) {
        if (unassignedStudents.length > 0) return void PSM.alert(`Action Required: You have ${unassignedStudents.length} student(s) who are not assigned to a seat.`);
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

    document.getElementById('modalBackBtn').innerHTML = currentStep === 1 ? 'Cancel' : '&larr; Back';
    let nextBtn = document.getElementById('modalNextBtn');
    nextBtn.innerHTML = currentStep === 3 ? 'Confirm Schedule &check;' : 'Continue &rarr;';
    currentStep === 3 ? nextBtn.classList.add('success') : nextBtn.classList.remove('success');
}

async function fetchAvailableHalls() {
    const date = document.getElementById('examDate').value;
    const start = document.getElementById('examStartTime').value;
    const end = document.getElementById('examEndTime').value;
    const hallList = document.getElementById('hallGridList');

    if (!date || !start || !end) return;

    hallList.innerHTML = '<p style="color: var(--psm-text-muted); font-size: 0.9rem; grid-column: span 2;">Checking availability...</p>';

    try {
        const response = await fetch('api/api-get-halls.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'include',
            body: JSON.stringify({
                date: date,
                start_time: start,
                end_time: end,
                students: selectedStudentCount,
                session_id: currentSessionId
            })
        });
        
        const data = await response.json();
        if (data.status === 'success') {
            renderHalls(data.halls);
        } else {
            const err = document.createElement('p');
            err.style.cssText = 'color: var(--psm-danger); font-size: 0.9rem; grid-column: span 2;';
            err.textContent = 'Error: ' + data.message;
            hallList.replaceChildren(err);
        }
    } catch (err) {
        hallList.innerHTML = `<p style="color: var(--psm-danger); font-size: 0.9rem; grid-column: span 2;">Failed to fetch halls.</p>`;
    }
}

function renderHalls(halls) {
    const hallList = document.getElementById('hallGridList');
    hallList.innerHTML = '';
    selectedHallId = null; 

    if (halls.length === 0) {
        hallList.innerHTML = '<p style="color: var(--psm-text-muted); font-size: 0.9rem; grid-column: span 2;">No halls exist.</p>';
        return;
    }

    halls.forEach(hall => {
        const isAvailable = hall.is_available;
        const card = document.createElement('div');
        card.className = `hall-card ${isAvailable ? '' : 'disabled'}`;
        card.dataset.hallId = hall.exam_hall_id; 
        
        let capacityColor = (hall.remaining_capacity < 20) 
            ? 'background: var(--psm-danger-soft); color: var(--psm-danger-text); border: 1px solid var(--psm-danger-border);' 
            : 'background: var(--psm-primary-soft); color: var(--psm-primary-soft-text); border: 1px solid var(--psm-primary-ring);';
        
        let statusHtml = isAvailable 
            ? `<div style="color: var(--psm-success); font-size:0.85rem; font-weight:500; display:flex; align-items:center; gap:0.25rem;"><svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg> Available</div>`
            : `<div style="color: var(--psm-danger); font-size:0.85rem; font-weight:500; display:flex; align-items:center; gap:0.25rem;"><svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg> ${hall.reason}</div>`;

        card.innerHTML = `
            <div style="display:flex; justify-content:space-between; margin-bottom:0.5rem; align-items:flex-start; gap: 0.5rem;">
                <strong style="font-size:1.1rem; color: var(--psm-text); flex: 1; min-width: 0; word-break: break-word;">${hall.location}</strong>
                <div style="display:flex; flex-direction:column; align-items:flex-end; gap:0.25rem; flex-shrink: 0;">
                    <span style="${capacityColor} padding:0.15rem 0.65rem; border-radius:99px; font-size:0.75rem; font-weight:600; white-space:nowrap; display:inline-flex; align-items:center;">
                        ${hall.remaining_capacity} left
                    </span>
                    <span style="font-size:0.7rem; color: var(--psm-text-muted); font-weight:500; white-space:nowrap;">
                        Total: ${hall.total_capacity}
                    </span>
                </div>
            </div>
            ${statusHtml}
        `;

        if (isAvailable) {
            card.onclick = function() {
                document.querySelectorAll('.hall-card').forEach(c => c.classList.remove('selected'));
                this.classList.add('selected');
                selectedHallId = hall.exam_hall_id;
                selectedHallName = hall.location;
                selectedHallCapacity = hall.total_capacity; 
                selectedHallRows = hall.layout_rows;
                selectedHallCols = hall.layout_cols;
                
                // NEW: Trigger fetching the invigilators once the hall is confirmed
                fetchAvailableInvigilators();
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
    
    if (newRows < 1 || newCols < 1 || newCap < 1) return void PSM.alert("Values must be greater than 0.");
    if ((newRows * newCols) > newCap) return void PSM.alert(`Grid size (${newRows * newCols}) cannot exceed Hall Capacity (${newCap}).`);
    
    selectedHallCapacity = newCap;
    selectedHallRows = newRows;
    selectedHallCols = newCols;
    
    let validAllocations = [];
    finalSeatAllocation.forEach(alloc => {
        if (!alloc.is_blocked && alloc.grid_row <= newRows && alloc.grid_col <= newCols) validAllocations.push(alloc);
    });

    // Pass globalOtherAllocations to maintain blocked seats when resizing
    initializeSeatState(newRows, newCols, allStudents, validAllocations, globalOtherAllocations);
    renderGridFromState();
}

function initializeSeatState(rows, cols, students, existingAllocations, otherAllocations) {
    finalSeatAllocation = []; 
    unassignedStudents = [];
    
    let isEditing = existingAllocations && existingAllocations.length > 0;
    let allocMap = {};
    let blockedMap = {}; // NEW
    
    if (isEditing) {
        existingAllocations.forEach(a => { allocMap[`${a.grid_row}_${a.grid_col}`] = a; });
        let assignedMatrics = existingAllocations.map(a => a.matric_id);
        students.forEach(st => {
            if (!assignedMatrics.includes(st.matric_id)) unassignedStudents.push(st);
        });
    }
    
    // Map blocked seats
    if (otherAllocations) {
        otherAllocations.forEach(a => { blockedMap[`${a.grid_row}_${a.grid_col}`] = true; });
    }
    
    let autoStudentIndex = 0;

    // Top to down (r = 1..rows), left to right (c = 1..cols)
    for (let c = 1; c <= cols; c++) {
        for (let r = 1; r <= rows; r++) {
            let seatNum = (c - 1) * rows + r;
            let isBlocked = blockedMap[`${r}_${c}`] || false;

            if (isBlocked) {
                // Mark as blocked, do not assign a student here
                finalSeatAllocation.push({ seat_number: seatNum, grid_row: r, grid_col: c, is_blocked: true });
            } else {
                let assignedStudent = null;
                if (isEditing) {
                    let existing = allocMap[`${r}_${c}`];
                    if (existing) {
                        let st = students.find(s => s.matric_id === existing.matric_id);
                        assignedStudent = st ? st : { matric_id: existing.matric_id, name: existing.name || "Unknown" };
                    } else if (unassignedStudents.length > 0) {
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
                        seat_number: seatNum, grid_row: r, grid_col: c, 
                        matric_id: assignedStudent.matric_id, name: assignedStudent.name, is_blocked: false
                    });
                }
            }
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
    
    for (let r = 1; r <= rows; r++) {
        for (let c = 1; c <= cols; c++) {
            let seatNum = (c - 1) * rows + r;
            let seat = document.createElement('div');
            let allocation = finalSeatAllocation.find(a => a.grid_row === r && a.grid_col === c);
            
            seat.innerText = seatNum;
            seat.dataset.seatNum = seatNum;
            seat.dataset.r = r;
            seat.dataset.c = c;
            
            if (allocation && allocation.is_blocked) {
                // NEW: Render blocked seat
                seat.className = 'seat blocked';
                seat.dataset.originalState = 'blocked';
                seat.title = "Seat taken by another exam";
                // Intentionally no onclick event so it cannot be selected
            } else if (allocation) {
                seat.className = 'seat assigned';
                seat.dataset.originalState = 'assigned';
                seat.dataset.studentName = allocation.name;
                seat.dataset.matricId = allocation.matric_id;
                allocation.seat_number = seatNum; 
                
                seat.onclick = handleSeatClick;
            } else {
                seat.className = 'seat available';
                seat.dataset.originalState = 'available';
                seat.onclick = handleSeatClick;
            }
            
            grid.appendChild(seat);
        }
    }
    updateUnassignedWarning();
}

// Helper for seat clicking to keep renderGridFromState clean
function handleSeatClick() {
    document.querySelectorAll('.seat').forEach(s => {
        if(s.classList.contains('selected')) {
            s.classList.remove('selected');
            s.classList.add(s.dataset.originalState);
        }
    });
    this.className = 'seat selected';
    currentlySelectedSeatDiv = this;
    updateSidebarUI();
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
        PSM.alert("Please select a student from the dropdown.");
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
    hours = hours ? hours : 12; 
    return `${hours}:${minutes} ${ampm}`;
}

function populateSummary() {
    document.getElementById('summaryCourse').innerText = selectedCourseCode;
    const dateObj = new Date(document.getElementById('examDate').value);
    document.getElementById('summaryDate').innerText = dateObj.toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' });
    document.getElementById('summaryTime').innerText = formatTimeAMPM(document.getElementById('examStartTime').value) + " - " + formatTimeAMPM(document.getElementById('examEndTime').value);
    document.getElementById('summaryHall').innerText = selectedHallName;
    document.getElementById('summaryStudents').innerText = selectedStudentCount + " Enrolled";
    const assignedCount = finalSeatAllocation.filter(a => !a.is_blocked).length;
    document.getElementById('summarySeats').innerText = assignedCount + " / " + selectedHallCapacity + " Assigned";
    
    // Render Summary Invigilators
    document.getElementById('summaryInvigilators').innerText = assignedInvigilators.length > 0 
        ? assignedInvigilators.map(i => `${i.name} (${i.role})`).join(', ') 
        : "None Assigned";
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
        allocations: finalSeatAllocation.filter(a => !a.is_blocked),
        invigilators: assignedInvigilators 
    };

    try {
        const response = await fetch('api/api-save-schedule.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const data = await response.json();
        if (data.status === 'success') window.location.reload();
        else PSM.alert("Error: " + data.message);
    } catch (err) { PSM.alert("Network fetch failed."); }
    btn.innerHTML = 'Confirm Schedule &check;';
    btn.disabled = false;
}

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

// Strict Lock Implementation for Hall Editing
function openHallEditor(hallId, isLocked, location, capacity, rows, cols) {
    if (isLocked) {
        PSM.alert("STRICT LOCK ACTIVE: You cannot edit this hall's physical grid layout because it is currently assigned to upcoming exams. You can still edit its basic info.");
        return;
    }
    
    // Hall is unlocked! Open the modal in layout edit mode with the hall's current data
    openHallModal('edit_layout', hallId, location, capacity, rows, cols);
}