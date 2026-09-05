function confirmDeleteExam(sessionId, courseCode) {
    if (confirm(`Are you absolutely sure you want to delete the exam session for ${courseCode}?\n\nThis will also permanently delete all associated attendance records for this session.`)) {
        window.location.href = `delete-exam.php?id=${sessionId}`;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const monthYearDisplay = document.getElementById('currentMonthDisplay');
    const calendarGrid = document.getElementById('calendarGrid');
    const prevButton = document.getElementById('prevMonthBtn');
    const nextButton = document.getElementById('nextMonthBtn');
    
    const months = [
        'January', 'February', 'March', 'April', 'May', 'June', 
        'July', 'August', 'September', 'October', 'November', 'December'
    ];
    
    // Start tracking the current date shown on the calendar
    let currentDate = new Date();

    function renderCalendar(date) {
        const year = date.getFullYear();
        const month = date.getMonth();
        
        // Update Header
        monthYearDisplay.textContent = `${months[month]} ${year}`;
        
        // Clear previous grid
        calendarGrid.innerHTML = '';
        
        // Get day of week the month starts on (0=Sun, 1=Mon, etc)
        const firstDayOfMonth = new Date(year, month, 1).getDay();
        
        // Get total days in the current month
        const lastDateOfMonth = new Date(year, month + 1, 0).getDate();
        
        // Get total days in previous month (for fading overflow days)
        const lastDateOfPrevMonth = new Date(year, month, 0).getDate();

        // 1. Fill in blank/faded cells from the previous month
        for (let i = firstDayOfMonth; i > 0; i--) {
            const cell = document.createElement('div');
            cell.className = 'calendar-cell fade';
            
            const dayNum = document.createElement('span');
            dayNum.className = 'day-number';
            dayNum.textContent = lastDateOfPrevMonth - i + 1;
            
            cell.appendChild(dayNum);
            calendarGrid.appendChild(cell);
        }

        // 2. Fill in the days of the current month
        for (let i = 1; i <= lastDateOfMonth; i++) {
            const cell = document.createElement('div');
            cell.className = 'calendar-cell';
            
            const dayNum = document.createElement('span');
            dayNum.className = 'day-number';
            dayNum.textContent = i;
            cell.appendChild(dayNum);

            // Format date to match MySQL standard: YYYY-MM-DD
            // Using padStart ensures months/days like "5" become "05"
            const formattedDate = `${year}-${String(month + 1).padStart(2, '0')}-${String(i).padStart(2, '0')}`;

            // Check if examsData (imported from PHP) has any exams on this exact date
            const dayExams = examsData.filter(exam => exam.exam_date === formattedDate);

            // If an exam exists, append its information to the cell
            // If an exam exists, append its information to the cell
            dayExams.forEach(exam => {
                const examDiv = document.createElement('div');
                examDiv.className = 'exam-event';
                
                // Bulletproof Flexbox Layout
                examDiv.innerHTML = `
                    <div style="display: flex; flex-direction: column; gap: 6px;">
                        
                        <div style="line-height: 1.3;">
                            <strong>${exam.course_code}</strong><br>
                            <span style="font-size: 0.85em;">${exam.course_name}</span><br>
                            <span style="font-size: 0.85em; color: #6b7280;">${exam.location}</span>
                        </div>
                        
                        <div style="display: flex; justify-content: flex-end; gap: 8px; border-top: 1px solid #e5e7eb; padding-top: 6px; position: relative;">
                            
                            <a href="edit-exam.php?id=${exam.session_id}" class="action-btn edit-btn" title="Edit Session">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                                </svg>
                            </a>
                            
                            <button type="button" onclick="confirmDeleteExam(${exam.session_id}, '${exam.course_code}')" class="action-btn delete-btn" title="Delete Session">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                </svg>
                            </button>
                            
                        </div>
                    </div>
                `;
                cell.appendChild(examDiv);
            });

            calendarGrid.appendChild(cell);
        }

        // 3. Fill in the remaining grid space for the next month to maintain 7 columns
        const totalCellsFilled = firstDayOfMonth + lastDateOfMonth;
        const remainingCells = 42 - totalCellsFilled; // Ensure a 6-row grid (7x6 = 42) to keep height consistent
        
        for (let i = 1; i <= remainingCells; i++) {
            const cell = document.createElement('div');
            cell.className = 'calendar-cell fade';
            
            const dayNum = document.createElement('span');
            dayNum.className = 'day-number';
            dayNum.textContent = i;
            
            cell.appendChild(dayNum);
            calendarGrid.appendChild(cell);
        }
    }

    // Event Listeners for Month Navigation
    prevButton.addEventListener('click', function () {
        currentDate.setMonth(currentDate.getMonth() - 1);
        renderCalendar(currentDate);
    });

    nextButton.addEventListener('click', function () {
        currentDate.setMonth(currentDate.getMonth() + 1);
        renderCalendar(currentDate);
    });

    // Initial render
    renderCalendar(currentDate);
});