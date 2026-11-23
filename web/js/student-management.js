document.addEventListener('DOMContentLoaded', function() {
    // Shared implementation (js/psm/ui.js) — searches the Name and Matric columns.
    PSM.filterTable(
        document.getElementById('searchInput'),
        document.getElementById('studentTable'),
        {
            columns: ['.student-name', '.student-matric'],
            emptySelector: '#noResults',
            hideTable: true
        }
    );
});

// Simple placeholder for delete confirmation
function confirmDelete(userId) {
    PSM.confirm({
        title: 'Delete this student?',
        message: "Are you sure you want to delete this student? This will remove their user account and student records entirely.",
        confirmText: 'Delete',
        tone: 'danger'
    }).then(function (ok) {
        if (!ok) { return; }
        // Redirect to the backend delete script
        window.location.href = `delete-student.php?id=${userId}`;
    });
}