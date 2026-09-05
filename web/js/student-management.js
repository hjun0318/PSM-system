document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('searchInput');
    const tableRows = document.querySelectorAll('.student-row');
    const noResultsDiv = document.getElementById('noResults');
    const tableElement = document.getElementById('studentTable');

    searchInput.addEventListener('keyup', function() {
        const filter = searchInput.value.toLowerCase();
        let visibleCount = 0;

        tableRows.forEach(row => {
            // Get the text from the Name and Matric No columns
            const name = row.querySelector('.student-name').textContent.toLowerCase();
            const matric = row.querySelector('.student-matric').textContent.toLowerCase();

            // Check if the search string is in either name or matric number
            if (name.includes(filter) || matric.includes(filter)) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        // Toggle Empty State Message
        if (visibleCount === 0) {
            tableElement.style.display = 'none';
            noResultsDiv.classList.remove('hidden');
        } else {
            tableElement.style.display = 'table';
            noResultsDiv.classList.add('hidden');
        }
    });
});

// Simple placeholder for delete confirmation
function confirmDelete(userId) {
    if(confirm("Are you sure you want to delete this student? This will remove their user account and student records entirely.")) {
        // Redirect to the backend delete script
        window.location.href = `delete-student.php?id=${userId}`;
    }
}