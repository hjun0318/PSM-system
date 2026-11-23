document.addEventListener('DOMContentLoaded', function() {
    // Shared implementation (js/psm/ui.js) — searches Name, Matric and Exam.
    // Also loaded by attendance-history.php, which exposes the same row classes.
    PSM.filterTable(
        document.getElementById('searchInput'),
        document.getElementById('attendanceTable'),
        {
            columns: ['.record-name', '.record-matric', '.record-exam'],
            emptySelector: '#noResults',
            hideTable: true
        }
    );
});

// Delete Confirmation & Redirect
function deleteRecord(recordId) {
    PSM.confirm({
        title: 'Delete this attendance record?',
        message: "Are you sure you want to delete this attendance record? This action cannot be undone.",
        confirmText: 'Delete',
        tone: 'danger'
    }).then(function (ok) {
        if (!ok) { return; }
        window.location.href = `delete-attendance.php?id=${recordId}`;
    });
}