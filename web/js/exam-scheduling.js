// --- 2. HALL MANAGEMENT & INTERACTIVE 2-TYPE SQUARE GRID EDITOR ---
let editorNonSeats = new Set();
let editorDragMode = null; // 'add' (make non-seat) | 'remove' (make seat) | null

document.addEventListener('mouseup', () => { editorDragMode = null; });

function openHallModal(mode, hallId = null, location = '', capacity = '', rows = '', cols = '') {
    document.getElementById('hallIdInput').value = hallId || '';
    document.getElementById('hallLocation').value = location || '';
    document.getElementById('hallModeInput').value = mode;

    // Load saved layout_grid from window.HALL_LAYOUT_GRIDS, or fall back to UTHM preset / rows x cols
    const savedRaw = (hallId && window.HALL_LAYOUT_GRIDS) ? window.HALL_LAYOUT_GRIDS[hallId] : null;
    let initCfg = null;
    if (savedRaw) {
        try {
            initCfg = typeof savedRaw === 'string' ? JSON.parse(savedRaw) : savedRaw;
        } catch (e) { initCfg = null; }
    }
    if (!initCfg && window.PSMHallLayouts) {
        const presetType = window.PSMHallLayouts.detectHallLayoutType(location);
        initCfg = window.PSMHallLayouts.getPresetConfig(presetType, rows || 10, cols || 15);
    }
    if (!initCfg) {
        initCfg = { rows: rows || 10, cols: cols || 15, numbering: 'col_ltr_ttb', front_position: 'top', non_seats: [] };
    }

    document.getElementById('hallRows').value = initCfg.rows || rows || 10;
    document.getElementById('hallCols').value = initCfg.cols || cols || 15;
    const numEl = document.getElementById('hallNumbering');
    if (numEl) numEl.value = initCfg.numbering || 'col_ltr_ttb';
    const frontEl = document.getElementById('hallFrontPos');
    if (frontEl) frontEl.value = initCfg.front_position === 'bottom' ? 'bottom' : 'top';

    editorNonSeats = new Set(Array.isArray(initCfg.non_seats) ? initCfg.non_seats.map(String) : []);

    const infoSec = document.getElementById('hallInfoSection');
    const layoutSec = document.getElementById('hallLayoutSection');
    const title = document.getElementById('hallModalTitle');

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

    document.getElementById('hallModal').classList.remove('hidden');
    generateGridPreview();
}

function closeHallModal() {
    editorDragMode = null;
    document.getElementById('hallModal').classList.add('hidden');
}

function openHallEditor(hallId, isLocked, location, capacity, rows, cols) {
    if (isLocked) {
        PSM.alert("STRICT LOCK ACTIVE: You cannot edit this hall's physical grid layout because it is currently assigned to upcoming exams. You can still edit its basic info.");
        return;
    }
    openHallModal('edit_layout', hallId, location, capacity, rows, cols);
}

function applyHallPreset(presetKey) {
    if (!window.PSMHallLayouts) return;
    const cfg = window.PSMHallLayouts.getPresetConfig(presetKey, 10, 15);
    document.getElementById('hallRows').value = cfg.rows;
    document.getElementById('hallCols').value = cfg.cols;
    const numEl = document.getElementById('hallNumbering');
    if (numEl) numEl.value = cfg.numbering || 'col_ltr_ttb';
    const frontEl = document.getElementById('hallFrontPos');
    if (frontEl) frontEl.value = cfg.front_position === 'bottom' ? 'bottom' : 'top';
    editorNonSeats = new Set(cfg.non_seats || []);
    generateGridPreview();
}

function clearAllNonSeats() {
    editorNonSeats.clear();
    generateGridPreview();
}

function onGridDimensionsChange() {
    const rows = Math.max(1, Math.min(60, parseInt(document.getElementById('hallRows').value) || 1));
    const cols = Math.max(1, Math.min(60, parseInt(document.getElementById('hallCols').value) || 1));
    document.getElementById('hallRows').value = rows;
    document.getElementById('hallCols').value = cols;
    // Prune out-of-bounds non_seats
    const pruned = new Set();
    editorNonSeats.forEach(k => {
        const [r, c] = k.split('_').map(Number);
        if (r >= 1 && r <= rows && c >= 1 && c <= cols) pruned.add(k);
    });
    editorNonSeats = pruned;
    generateGridPreview();
}

function getEditorConfig() {
    const rows = Math.max(1, Math.min(60, parseInt(document.getElementById('hallRows').value) || 1));
    const cols = Math.max(1, Math.min(60, parseInt(document.getElementById('hallCols').value) || 1));
    const numbering = document.getElementById('hallNumbering')?.value || 'col_ltr_ttb';
    const front_position = document.getElementById('hallFrontPos')?.value === 'bottom' ? 'bottom' : 'top';
    return {
        rows,
        cols,
        numbering,
        front_position,
        front_label: 'MEJA PENGAWAS / FRONT',
        non_seats: Array.from(editorNonSeats)
    };
}

// INTERACTIVE 2-TYPE SQUARE GRID EDITOR (Seat vs Non-Seat, Auto-Calculated Capacity)
function generateGridPreview() {
    const previewContainer = document.getElementById('miniGridPreview');
    const titleEl = document.getElementById('miniPreviewTitle');
    const topBox = document.getElementById('miniTopLandmarks');
    const doorBox = document.getElementById('miniDoorStrip');
    const botBox = document.getElementById('miniBottomLandmarks');
    const capInput = document.getElementById('hallCapacity');
    const capBadge = document.getElementById('editorCapacityBadge');

    if (!previewContainer || !window.PSMHallLayouts) return;

    const cfg = getEditorConfig();
    const layout = window.PSMHallLayouts.buildFromConfig(cfg);

    // Auto-update Total Capacity from active Seat count
    if (capInput) capInput.value = layout.capacity;
    if (capBadge) capBadge.textContent = `${layout.capacity} Seats (${editorNonSeats.size} Non-Seats)`;
    if (titleEl) titleEl.textContent = `${layout.rows} × ${layout.cols} Grid — ${layout.capacity} Active Seats`;

    if (topBox) {
        topBox.innerHTML = (layout.topLandmarks || []).map(lbl => `<div class="hall-landmark-bar hall-landmark-bar--desk">${lbl}</div>`).join('');
    }
    if (doorBox) {
        doorBox.style.display = 'none';
        doorBox.innerHTML = '';
    }
    if (botBox) {
        botBox.innerHTML = (layout.bottomLandmarks || []).map(lbl => `<div class="hall-landmark-bar hall-landmark-bar--desk">${lbl}</div>`).join('');
    }

    previewContainer.className = 'seat-grid-arch';
    previewContainer.style.gridTemplateColumns = `repeat(${layout.cols}, auto)`;
    previewContainer.innerHTML = '';

    for (let r = 1; r <= layout.rows; r++) {
        for (let c = 1; c <= layout.cols; c++) {
            const k = `${r}_${c}`;
            const cell = layout.cells[k];
            const el = document.createElement('div');
            const isNonSeat = !cell || cell.kind !== 'seat';
            el.className = 'seat-editor-cell ' + (isNonSeat ? 'seat-editor-cell--non-seat' : 'seat-editor-cell--seat');
            el.textContent = isNonSeat ? '' : String(cell.seat);
            el.title = isNonSeat ? `Row ${r}, Col ${c}: Non-Seat (click to make Seat)` : `Seat ${cell.seat} (Row ${r}, Col ${c}) — click to mark Non-Seat`;

            el.addEventListener('mousedown', (ev) => {
                ev.preventDefault();
                if (editorNonSeats.has(k)) {
                    editorDragMode = 'remove';
                    editorNonSeats.delete(k);
                } else {
                    editorDragMode = 'add';
                    editorNonSeats.add(k);
                }
                generateGridPreview();
            });
            el.addEventListener('mouseenter', () => {
                if (!editorDragMode) return;
                if (editorDragMode === 'add' && !editorNonSeats.has(k)) {
                    editorNonSeats.add(k);
                    generateGridPreview();
                } else if (editorDragMode === 'remove' && editorNonSeats.has(k)) {
                    editorNonSeats.delete(k);
                    generateGridPreview();
                }
            });
            previewContainer.appendChild(el);
        }
    }
}

async function saveHall() {
    const mode = document.getElementById('hallModeInput').value;
    const hallId = document.getElementById('hallIdInput').value;
    const location = document.getElementById('hallLocation').value.trim();

    if (!location) {
        return void PSM.alert("Hall Name / Location is required.");
    }

    let payload = { mode, hall_id: hallId, location };
    if (mode !== 'edit_info') {
        const cfg = getEditorConfig();
        const activeSeats = (cfg.rows * cfg.cols) - cfg.non_seats.length;
        if (activeSeats <= 0) {
            return void PSM.alert("The hall must have at least 1 active Seat square.");
        }
        payload.layout_rows = cfg.rows;
        payload.layout_cols = cfg.cols;
        payload.capacity = activeSeats;
        payload.layout_grid = cfg;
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
let selectedHallLayoutGrid = null;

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
    window.step1StudentConflictMessage = '';
    const cfBannerInit = document.getElementById('step1ConflictBanner');
    if (cfBannerInit) {
        cfBannerInit.textContent = '';
        cfBannerInit.style.display = 'none';
    }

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
    const wideBox = document.querySelector('#scheduleModal .modal-container');
    if (wideBox) wideBox.classList.remove('modal-container--wide');
    seatMapSetZoom(1);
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
    const searchEl = document.getElementById('invigilatorSearch');
    const term = (searchEl ? searchEl.value : '').toLowerCase().trim();
    const prevSelected = selectEl.value;
    selectEl.innerHTML = '';

    const assignedIds = assignedInvigilators.map(i => String(i.invigilator_id));
    const matches = availableInvigilators.filter(inv => {
        if (assignedIds.includes(String(inv.invigilator_id))) return false;
        if (!term) return true;
        return `${inv.name} ${inv.invigilator_id}`.toLowerCase().includes(term);
    });

    const placeholderOpt = document.createElement('option');
    placeholderOpt.value = '';
    placeholderOpt.textContent = matches.length > 0
        ? (term ? `-- ${matches.length} match${matches.length === 1 ? '' : 'es'} found --` : '-- Select Invigilator --')
        : (term ? '-- No matching invigilator --' : '-- No available invigilators --');
    selectEl.appendChild(placeholderOpt);

    matches.forEach(inv => {
        const sharedTag = inv.is_shared_hall ? ` [Shared: ${inv.shared_course || 'Same Hall'}]` : '';
        const opt = document.createElement('option');
        opt.value = inv.invigilator_id;
        opt.textContent = `${inv.name} (${inv.invigilator_id})${sharedTag}`;
        if (String(inv.invigilator_id) === String(prevSelected) || (term && matches.length === 1)) {
            opt.selected = true;
        }
        selectEl.appendChild(opt);
    });
}

function addInvigilatorFromUI() {
    const selectEl = document.getElementById('invigilatorSelect');
    const searchEl = document.getElementById('invigilatorSearch');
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
        if (searchEl) searchEl.value = '';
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
        value: current.role || 'Invigilator',
        options: [
            { value: 'Chief', label: 'Chief' },
            { value: 'Assistant Chief', label: 'Assistant Chief' },
            { value: 'Invigilator', label: 'Invigilator' }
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
        if (window.step1StudentConflictMessage) {
            return void PSM.alert(window.step1StudentConflictMessage);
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
                window._psmSeatMapJustOpened = true;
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
    psmApplySeatMapMode();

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
                session_id: currentSessionId,
                course_code: selectedCourseCode
            })
        });
        
        const data = await response.json();
        const cfBanner = document.getElementById('step1ConflictBanner');
        if (data.status === 'success') {
            if (data.student_conflict && data.student_conflict.message) {
                window.step1StudentConflictMessage = data.student_conflict.message;
                if (cfBanner) {
                    cfBanner.textContent = data.student_conflict.message;
                    cfBanner.style.display = 'block';
                }
            } else {
                window.step1StudentConflictMessage = '';
                if (cfBanner) {
                    cfBanner.textContent = '';
                    cfBanner.style.display = 'none';
                }
            }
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
                selectedHallLayoutGrid = hall.layout_grid || null;
                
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
    const photoWrap = document.getElementById('sideStudentPhotoWrap');
    const photoImg = document.getElementById('sideStudentPhoto');
    const photoPlaceholder = document.getElementById('sidePhotoPlaceholder');
    const secEl = document.getElementById('sideStudentSection');
    
    if (isAssigned) {
        document.getElementById('sideStudentName').innerText = currentlySelectedSeatDiv.dataset.studentName || '-';
        document.getElementById('sideStudentMatric').innerText = currentlySelectedSeatDiv.dataset.matricId || '-';
        const secVal = (currentlySelectedSeatDiv.dataset.sectionCode || '').trim();
        if (secEl) secEl.innerText = secVal ? (`Sec ${secVal}`) : 'N/A';

        const uidToken = (currentlySelectedSeatDiv.dataset.uidToken || '').trim();
        if (photoWrap && photoImg && photoPlaceholder) {
            photoWrap.style.display = 'flex';
            if (uidToken) {
                photoImg.src = `serve-image.php?t=${encodeURIComponent(uidToken)}&type=reference`;
                photoImg.style.display = 'block';
                photoPlaceholder.style.display = 'none';
                photoImg.onerror = function() {
                    this.style.display = 'none';
                    photoPlaceholder.style.display = 'block';
                };
            } else {
                photoImg.style.display = 'none';
                photoPlaceholder.style.display = 'block';
            }
        }

        btnClear.classList.remove('hidden');
        btnChange.classList.remove('hidden');
        assignControls.classList.add('hidden');
    } else {
        document.getElementById('sideStudentName').innerText = "-";
        document.getElementById('sideStudentMatric').innerText = "-";
        if (secEl) secEl.innerText = "-";
        if (photoWrap) photoWrap.style.display = 'none';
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

    // Build customizable 2-type square layout (saved layout_grid or UTHM preset)
    const archLayout = (window.PSMHallLayouts)
        ? window.PSMHallLayouts.buildHallLayout(selectedHallName, rows, cols, selectedHallLayoutGrid)
        : null;

    const orderedSeats = archLayout
        ? archLayout.seatOrder
        : (() => {
            const list = [];
            for (let c = 1; c <= cols; c++) {
                for (let r = 1; r <= rows; r++) {
                    list.push({ r, c, seat: (c - 1) * rows + r });
                }
            }
            return list;
        })();

    // Also allow matching existing allocations by seat_number when layout coordinates changed
    let allocBySeatNum = {};
    if (isEditing) {
        existingAllocations.forEach(a => {
            if (a.seat_number) allocBySeatNum[String(a.seat_number)] = a;
        });
    }
    let blockedBySeatNum = {};
    if (otherAllocations) {
        otherAllocations.forEach(a => {
            if (a.seat_number) blockedBySeatNum[String(a.seat_number)] = true;
        });
    }

    orderedSeats.forEach(({ r, c, seat: seatNum }) => {
        let isBlocked = blockedMap[`${r}_${c}`] || blockedBySeatNum[String(seatNum)] || false;

        if (isBlocked) {
            finalSeatAllocation.push({ seat_number: seatNum, grid_row: r, grid_col: c, is_blocked: true });
        } else {
            let assignedStudent = null;
            if (isEditing) {
                let existing = allocMap[`${r}_${c}`] || allocBySeatNum[String(seatNum)];
                if (existing) {
                    let st = students.find(s => String(s.matric_id || '').toUpperCase() === String(existing.matric_id || '').toUpperCase());
                    assignedStudent = st ? st : {
                        matric_id: existing.matric_id,
                        name: existing.name || "Unknown",
                        uid_token: existing.uid_token || '',
                        section_code: existing.section_code || ''
                    };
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
                    matric_id: assignedStudent.matric_id,
                    name: assignedStudent.name,
                    uid_token: assignedStudent.uid_token || '',
                    section_code: assignedStudent.section_code || '',
                    is_blocked: false
                });
            }
        }
    });

    if (!isEditing) {
        while (autoStudentIndex < students.length) {
            unassignedStudents.push(students[autoStudentIndex]);
            autoStudentIndex++;
        }
    }
}

function renderGridFromState() {
    const grid = document.getElementById('seatGrid');
    const archLayout = (window.PSMHallLayouts)
        ? window.PSMHallLayouts.buildHallLayout(selectedHallName, selectedHallRows, selectedHallCols, selectedHallLayoutGrid)
        : null;

    const rows = archLayout ? archLayout.rows : selectedHallRows;
    const cols = archLayout ? archLayout.cols : selectedHallCols;
    const isArch = Boolean(archLayout);

    // Render architectural landmarks (Papan Putih, Meja Pengawas, Pentas, Pintu Masuk)
    const topBox = document.getElementById('hallTopLandmarks');
    const doorBox = document.getElementById('hallDoorStripTop');
    const botBox = document.getElementById('hallBottomLandmarks');
    if (topBox && archLayout) {
        topBox.innerHTML = (archLayout.topLandmarks || []).map(lbl => {
            const cls = lbl.includes('MEJA') ? 'hall-landmark-bar hall-landmark-bar--desk' : 'hall-landmark-bar';
            return `<div class="${cls}">${lbl}</div>`;
        }).join('');
    }
    if (doorBox && archLayout) {
        const allDoors = [...(archLayout.leftDoors || []), ...(archLayout.rightDoors || [])];
        if (allDoors.length > 0) {
            doorBox.style.display = 'flex';
            doorBox.innerHTML = allDoors.map(d => `<span class="hall-door-pill">${d}</span>`).join('');
        } else {
            doorBox.style.display = 'none';
            doorBox.innerHTML = '';
        }
    }
    if (botBox && archLayout) {
        botBox.innerHTML = (archLayout.bottomLandmarks || []).map(lbl => {
            const cls = lbl.includes('MEJA') ? 'hall-landmark-bar hall-landmark-bar--desk' : 'hall-landmark-bar';
            return `<div class="${cls}">${lbl}</div>`;
        }).join('');
    }

    grid.className = isArch ? 'seat-grid-arch' : 'seat-grid';
    grid.style.gridTemplateColumns = isArch ? `repeat(${cols}, auto)` : `repeat(${cols}, 1fr)`;
    grid.innerHTML = '';
    currentlySelectedSeatDiv = null;
    document.getElementById('sidebarActionButtons').classList.add('hidden');

    for (let r = 1; r <= rows; r++) {
        for (let c = 1; c <= cols; c++) {
            const cell = archLayout ? archLayout.cells[`${r}_${c}`] : { kind: 'seat', seat: (c - 1) * rows + r };
            if (!cell || cell.kind !== 'seat') {
                const el = document.createElement('div');
                if (cell && cell.kind === 'non_seat') {
                    el.className = 'seat-cell--non-seat';
                    el.title = 'Non-Seat (Wall / Lift / Hallway / Pillar)';
                } else if (cell && cell.kind === 'aisle') {
                    el.className = 'seat-cell--aisle';
                } else if (cell && cell.kind === 'pillar') {
                    el.className = 'seat-cell--pillar';
                    el.title = 'Structural Pillar';
                    el.textContent = '●';
                } else if (cell && cell.kind === 'room') {
                    el.className = 'seat-cell--room';
                    el.textContent = cell.label || '';
                } else {
                    el.className = 'seat-cell--void';
                }
                grid.appendChild(el);
                continue;
            }

            let seatNum = cell.seat;
            let seat = document.createElement('div');
            let allocation = finalSeatAllocation.find(a => a.grid_row === r && a.grid_col === c);

            seat.innerText = seatNum;
            seat.dataset.seatNum = seatNum;
            seat.dataset.r = r;
            seat.dataset.c = c;

            if (allocation && allocation.is_blocked) {
                seat.className = 'seat blocked';
                seat.dataset.originalState = 'blocked';
                seat.title = "Seat taken by another exam";
            } else if (allocation) {
                seat.className = 'seat assigned';
                seat.dataset.originalState = 'assigned';
                seat.dataset.studentName = allocation.name;
                seat.dataset.matricId = allocation.matric_id;
                seat.dataset.uidToken = allocation.uid_token || '';
                seat.dataset.sectionCode = allocation.section_code || '';
                seat.title = `Seat ${seatNum} — ${allocation.name} (${allocation.matric_id}) • Drag to move/swap`;
                seat.draggable = true;
                allocation.seat_number = seatNum;
                seat.onclick = handleSeatClick;
            } else {
                seat.className = 'seat available';
                seat.dataset.originalState = 'available';
                seat.title = `Seat ${seatNum} (Available)`;
                seat.draggable = false;
                seat.onclick = handleSeatClick;
            }

            // Drag-and-Drop Move / Swap support
            seat.ondragstart = function(e) {
                if (this.dataset.originalState !== 'assigned') { e.preventDefault(); return; }
                window._draggedSeatDiv = this;
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', this.dataset.seatNum || '');
            };
            seat.ondragover = function(e) {
                if (!window._draggedSeatDiv || window._draggedSeatDiv === this) return;
                if (this.classList.contains('blocked')) return;
                e.preventDefault();
                this.classList.add('seat-drag-over');
            };
            seat.ondragleave = function() {
                this.classList.remove('seat-drag-over');
            };
            seat.ondrop = function(e) {
                e.preventDefault();
                this.classList.remove('seat-drag-over');
                const src = window._draggedSeatDiv;
                window._draggedSeatDiv = null;
                if (src && src !== this && !this.classList.contains('blocked')) {
                    executeMoveOrSwap(src, this);
                }
            };

            grid.appendChild(seat);
        }
    }
    updateUnassignedWarning();
}

let moveSwapSourceDiv = null;

function startMoveSwapMode() {
    if (!currentlySelectedSeatDiv || currentlySelectedSeatDiv.dataset.originalState !== 'assigned') return;
    moveSwapSourceDiv = currentlySelectedSeatDiv;
    document.querySelectorAll('.seat').forEach(s => s.classList.remove('seat-move-source'));
    moveSwapSourceDiv.classList.add('seat-move-source');
    const banner = document.getElementById('moveSwapBanner');
    const txt = document.getElementById('moveSwapBannerText');
    if (txt) {
        txt.textContent = `Move / Swap "${moveSwapSourceDiv.dataset.studentName}" (Seat ${moveSwapSourceDiv.dataset.seatNum}) — Click any Available seat to MOVE, or another Student's seat to SWAP.`;
    }
    if (banner) banner.style.display = 'flex';
}

function cancelMoveSwapMode() {
    moveSwapSourceDiv = null;
    document.querySelectorAll('.seat').forEach(s => s.classList.remove('seat-move-source'));
    const banner = document.getElementById('moveSwapBanner');
    if (banner) banner.style.display = 'none';
}

function executeMoveOrSwap(srcDiv, dstDiv) {
    if (!srcDiv || !dstDiv || srcDiv === dstDiv) return;
    if (srcDiv.dataset.originalState !== 'assigned') return;
    if (dstDiv.classList.contains('blocked')) return;

    const srcAlloc = finalSeatAllocation.find(a => a.matric_id === srcDiv.dataset.matricId);
    if (!srcAlloc) return;

    const dstIsAssigned = dstDiv.dataset.originalState === 'assigned';
    const dstAlloc = dstIsAssigned ? finalSeatAllocation.find(a => a.matric_id === dstDiv.dataset.matricId) : null;

    const dstRow = parseInt(dstDiv.dataset.r, 10);
    const dstCol = parseInt(dstDiv.dataset.c, 10);
    const dstNum = dstDiv.dataset.seatNum;

    if (dstAlloc) {
        // SWAP both students cleanly
        const oldRow = srcAlloc.grid_row;
        const oldCol = srcAlloc.grid_col;
        const oldNum = srcAlloc.seat_number;

        srcAlloc.grid_row = dstRow;
        srcAlloc.grid_col = dstCol;
        srcAlloc.seat_number = dstNum;

        dstAlloc.grid_row = oldRow;
        dstAlloc.grid_col = oldCol;
        dstAlloc.seat_number = oldNum;
    } else {
        // MOVE to empty seat
        srcAlloc.grid_row = dstRow;
        srcAlloc.grid_col = dstCol;
        srcAlloc.seat_number = dstNum;
    }

    cancelMoveSwapMode();
    renderGridFromState();

    // Select the destination seat so user sees the moved student immediately
    const newDst = document.querySelector(`#seatGrid .seat[data-r="${dstRow}"][data-c="${dstCol}"]`);
    if (newDst) {
        handleSeatClick.call(newDst);
    }
    filterStep2SeatMap(false);
}

function filterStep2SeatMap(focusFirst = false) {
    const input = document.getElementById('step2SeatSearch');
    const statusEl = document.getElementById('step2SearchStatus');
    const q = (input ? input.value : '').toLowerCase().trim();
    const seats = document.querySelectorAll('#seatGrid .seat');

    seats.forEach(s => s.classList.remove('seat-search-match', 'seat-search-dim'));
    if (!q) {
        if (statusEl) statusEl.textContent = '';
        return;
    }

    const matches = [];
    seats.forEach(s => {
        const sName = (s.dataset.studentName || '').toLowerCase();
        const sMatric = (s.dataset.matricId || '').toLowerCase();
        const sNum = (s.dataset.seatNum || '').toLowerCase();
        const isMatch = (sName && sName.includes(q)) || (sMatric && sMatric.includes(q)) || (sNum && (sNum === q || ('seat ' + sNum).includes(q)));
        if (isMatch) {
            s.classList.add('seat-search-match');
            matches.push(s);
        } else {
            s.classList.add('seat-search-dim');
        }
    });

    if (statusEl) {
        statusEl.textContent = matches.length > 0 ? `${matches.length} found` : 'No match';
        statusEl.style.color = matches.length > 0 ? 'var(--psm-primary)' : 'var(--psm-danger)';
    }

    if (matches.length === 1 || (focusFirst && matches.length > 0)) {
        matches[0].scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
        handleSeatClick.call(matches[0]);
    }
}

function autoFillUnassignedSeats() {
    if (!unassignedStudents.length) {
        PSM.alert('All students are already assigned to seats.');
        return;
    }
    const availableDivs = Array.from(document.querySelectorAll('#seatGrid .seat.available'))
        .sort((a, b) => parseInt(a.dataset.seatNum || '0', 10) - parseInt(b.dataset.seatNum || '0', 10));

    let placed = 0;
    while (unassignedStudents.length > 0 && availableDivs.length > 0) {
        const stu = unassignedStudents.shift();
        const div = availableDivs.shift();
        finalSeatAllocation.push({
            seat_number: div.dataset.seatNum,
            grid_row: parseInt(div.dataset.r, 10),
            grid_col: parseInt(div.dataset.c, 10),
            matric_id: stu.matric_id,
            name: stu.name,
            uid_token: stu.uid_token || '',
            section_code: stu.section_code || ''
        });
        placed++;
    }
    cancelMoveSwapMode();
    renderGridFromState();
    PSM.alert(`Auto-assigned ${placed} student(s) into the next available seat(s).`);
}

function resetAllSeatsAuto() {
    if (!Array.isArray(allStudents) || allStudents.length === 0) return;

    // Sort cleanly by matric_id and reuse initializeSeatState with empty existingAllocations
    // so blocked seats from other overlapping sessions are preserved with zero duplicates or undefined entries.
    const sortedStudents = [...allStudents].sort((a, b) =>
        String(a.matric_id || '').localeCompare(String(b.matric_id || ''))
    );

    cancelMoveSwapMode();
    currentlySelectedSeatDiv = null;
    initializeSeatState(selectedHallRows, selectedHallCols, sortedStudents, [], globalOtherAllocations);
    renderGridFromState();
}

// Helper for seat clicking to keep renderGridFromState clean
function handleSeatClick() {
    if (moveSwapSourceDiv) {
        if (this === moveSwapSourceDiv) {
            cancelMoveSwapMode();
            return;
        }
        executeMoveOrSwap(moveSwapSourceDiv, this);
        return;
    }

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
    const uidTokenToClear = currentlySelectedSeatDiv.dataset.uidToken || '';
    const sectionToClear = currentlySelectedSeatDiv.dataset.sectionCode || '';
    
    if (!unassignedStudents.find(s => s.matric_id === matricToClear)) {
        unassignedStudents.push({
            matric_id: matricToClear,
            name: nameToClear,
            uid_token: uidTokenToClear,
            section_code: sectionToClear
        });
    }
    
    finalSeatAllocation = finalSeatAllocation.filter(s => s.matric_id !== matricToClear);
    
    currentlySelectedSeatDiv.dataset.originalState = 'available';
    currentlySelectedSeatDiv.dataset.matricId = '';
    currentlySelectedSeatDiv.dataset.studentName = '';
    currentlySelectedSeatDiv.dataset.uidToken = '';
    currentlySelectedSeatDiv.dataset.sectionCode = '';
    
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
        name: student.name,
        uid_token: student.uid_token || '',
        section_code: student.section_code || ''
    });
    
    currentlySelectedSeatDiv.dataset.originalState = 'assigned';
    currentlySelectedSeatDiv.dataset.matricId = student.matric_id;
    currentlySelectedSeatDiv.dataset.studentName = student.name;
    currentlySelectedSeatDiv.dataset.uidToken = student.uid_token || '';
    currentlySelectedSeatDiv.dataset.sectionCode = student.section_code || '';
    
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
        course_end_time: document.getElementById('examEndTime').value,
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

// ==========================================================================
// Large hall seat map helpers (wide modal, zoom, fit, scroll to seat 1)
// ==========================================================================
function psmIsLargeHall() {
    const layout = (window.PSMHallLayouts && selectedHallName)
        ? window.PSMHallLayouts.buildHallLayout(selectedHallName, selectedHallRows, selectedHallCols, selectedHallLayoutGrid)
        : null;
    const rows = layout ? layout.rows : selectedHallRows;
    const cols = layout ? layout.cols : selectedHallCols;
    return rows > 20 || cols > 15 || rows * cols > 300;
}

function psmApplySeatMapMode() {
    const box = document.querySelector('#scheduleModal .modal-container');
    if (!box) return;
    box.classList.toggle('modal-container--wide', currentStep === 2 && psmIsLargeHall());
    if (currentStep === 2 && window._psmSeatMapJustOpened) {
        window._psmSeatMapJustOpened = false;
        // wait until the step is visible so sizes can be measured
        requestAnimationFrame(() => requestAnimationFrame(psmSeatMapOnOpen));
    }
}

function psmSeatMapOnOpen() {
    seatMapSetZoom(1);
    const main = document.querySelector('#step2 .seat-map-main');
    const nat = psmSeatGridNaturalSize();
    if (main && nat.w > 0 && nat.w > main.clientWidth - 32) {
        seatMapFit('width');          // show every column when the hall is wider than the panel
    }
    seatMapScrollToSeat(1);
}

function psmSeatGridNaturalSize() {
    const wrap = document.querySelector('#step2 .seat-grid-container');
    const grid = document.getElementById('seatGrid');
    if (!wrap || !grid) return { w: 0, h: 0 };
    const prev = wrap.style.zoom;
    wrap.style.zoom = 1;
    const size = { w: grid.scrollWidth, h: grid.scrollHeight };
    wrap.style.zoom = prev;
    return size;
}

function seatMapSetZoom(z) {
    z = Math.max(0.2, Math.min(1.5, Math.floor(z * 100) / 100));
    window._psmSeatZoom = z;
    const wrap = document.querySelector('#step2 .seat-grid-container');
    if (wrap) wrap.style.zoom = z;
    const lbl = document.getElementById('seatZoomLabel');
    if (lbl) lbl.textContent = Math.round(z * 100) + '%';
}

function seatMapZoomBy(delta) {
    seatMapSetZoom((window._psmSeatZoom || 1) + delta);
}

function seatMapFit(mode) {
    const main = document.querySelector('#step2 .seat-map-main');
    if (!main) return;
    const nat = psmSeatGridNaturalSize();
    if (!nat.w || !nat.h) return;
    const availW = main.clientWidth - 40;
    let z = availW / nat.w;
    if (mode === 'all') {
        let used = 0;
        main.querySelectorAll('.seat-legend, #hallTopLandmarks, #hallDoorStripTop, #hallBottomLandmarks').forEach(el => {
            if (el.offsetParent !== null) used += el.offsetHeight + 16;
        });
        z = Math.min(z, (main.clientHeight - used - 40) / nat.h);
    }
    seatMapSetZoom(Math.min(1, z));
    if (mode === 'all') { main.scrollTop = 0; main.scrollLeft = 0; }
}

function seatMapScrollToSeat(num) {
    const main = document.querySelector('#step2 .seat-map-main');
    const seat = document.querySelector('#seatGrid .seat[data-seat-num="' + num + '"]');
    if (!main || !seat) return;
    const mr = main.getBoundingClientRect();
    const sr = seat.getBoundingClientRect();
    main.scrollTop += (sr.top - mr.top) - (main.clientHeight / 2) + (sr.height / 2);
    main.scrollLeft += (sr.left - mr.left) - (main.clientWidth / 2) + (sr.width / 2);
    seat.classList.add('psm-seat-flash');
    setTimeout(() => seat.classList.remove('psm-seat-flash'), 1600);
}
