document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('searchInput');
    const tableRows = document.querySelectorAll('.record-row');
    const noResultsDiv = document.getElementById('noResults');
    const tableElement = document.getElementById('attendanceTable');

    function filterTable() {
        const searchText = searchInput.value.toLowerCase();
        let visibleCount = 0;

        tableRows.forEach(row => {
            const name = row.querySelector('.record-name').textContent.toLowerCase();
            const matric = row.querySelector('.record-matric').textContent.toLowerCase();
            const exam = row.querySelector('.record-exam').textContent.toLowerCase();

            // Check Search Match (Name OR Matric OR Exam)
            const matchesSearch = name.includes(searchText) || matric.includes(searchText) || exam.includes(searchText);
            
            // If matches, display row
            if (matchesSearch) {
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
    }

    // Attach event listener only to the search input
    searchInput.addEventListener('keyup', filterTable);
});

// Delete Confirmation & Redirect
function deleteRecord(recordId) {
    if(confirm("Are you sure you want to delete this attendance record? This action cannot be undone.")) {
        window.location.href = `delete-attendance.php?id=${recordId}`;
    }
}