document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('courseSearch');
    const tableRows = Array.from(document.querySelectorAll('.course-row')); // Convert NodeList to Array
    const noResultsDiv = document.getElementById('noCourses');
    const tableElement = document.getElementById('courseTable');
    
    // Pagination Elements
    const prevBtn = document.getElementById('prevPageBtn');
    const nextBtn = document.getElementById('nextPageBtn');
    const pageIndicator = document.getElementById('pageIndicator');
    const paginationControls = document.getElementById('paginationControls');

    let currentPage = 1;
    const rowsPerPage = 10;
    let matchedRows = []; // Holds the rows that currently match the search

    function updateView() {
        const searchText = searchInput.value.toLowerCase();

        // 1. Filter all rows based on the search input
        matchedRows = tableRows.filter(row => {
            const code = row.querySelector('.course-code').textContent.toLowerCase();
            const name = row.querySelector('.course-name').textContent.toLowerCase();
            return code.includes(searchText) || name.includes(searchText);
        });

        // 2. Handle the "No Results" state
        if (matchedRows.length === 0) {
            tableElement.style.display = 'none';
            paginationControls.style.display = 'none';
            noResultsDiv.classList.remove('hidden');
            
            // Hide all rows visually just to be safe
            tableRows.forEach(row => row.style.display = 'none');
            return;
        } else {
            tableElement.style.display = 'table';
            paginationControls.style.display = 'flex';
            noResultsDiv.classList.add('hidden');
        }

        // 3. Calculate Pagination boundaries
        const totalPages = Math.ceil(matchedRows.length / rowsPerPage);
        
        // Safety check if searching reduces total pages below current page
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIndex = (currentPage - 1) * rowsPerPage;
        const endIndex = startIndex + rowsPerPage;

        // 4. Hide EVERYTHING first
        tableRows.forEach(row => row.style.display = 'none');
        
        // 5. Show ONLY the rows that belong on the current page
        for (let i = startIndex; i < endIndex && i < matchedRows.length; i++) {
            matchedRows[i].style.display = '';
        }

        // 6. Update Button States and Text
        pageIndicator.textContent = `Page ${currentPage} of ${totalPages}`;
        
        // Disable/Enable Previous Button
        if (currentPage === 1) {
            prevBtn.disabled = true;
            prevBtn.style.opacity = '0.5';
            prevBtn.style.cursor = 'not-allowed';
        } else {
            prevBtn.disabled = false;
            prevBtn.style.opacity = '1';
            prevBtn.style.cursor = 'pointer';
        }

        // Disable/Enable Next Button
        if (currentPage === totalPages) {
            nextBtn.disabled = true;
            nextBtn.style.opacity = '0.5';
            nextBtn.style.cursor = 'not-allowed';
        } else {
            nextBtn.disabled = false;
            nextBtn.style.opacity = '1';
            nextBtn.style.cursor = 'pointer';
        }
    }

    // --- EVENT LISTENERS ---

    // Typing in the search bar
    searchInput.addEventListener('keyup', () => {
        currentPage = 1; // Always reset to page 1 when searching
        updateView();
    });

    // Clicking Previous
    prevBtn.addEventListener('click', (e) => {
        e.preventDefault();
        if (currentPage > 1) {
            currentPage--;
            updateView();
        }
    });

    // Clicking Next
    nextBtn.addEventListener('click', (e) => {
        e.preventDefault();
        const totalPages = Math.ceil(matchedRows.length / rowsPerPage);
        if (currentPage < totalPages) {
            currentPage++;
            updateView();
        }
    });

    // Run immediately on page load to set up the first 10 items
    updateView();
});