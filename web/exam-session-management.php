<?php
    require_once "db.php";
    include "auth.php";

    // 1. Fetch the active semester context
    $sem_query = "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC LIMIT 1";
    $sem_result = mysqli_query($conn, $sem_query);
    $active_sem = mysqli_fetch_assoc($sem_result);
    $active_sem_id = $active_sem ? $active_sem['semester_id'] : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    // 2. Fetch data filtered by active semester courses, including Section list and Student Count
    $query = "
        SELECT 
            es.*, 
            c.course_name, 
            eh.location,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count,
            (SELECT GROUP_CONCAT(DISTINCT section_code ORDER BY section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = c.course_code AND cs.semester_id = '$active_sem_id') as sections
        FROM exam_session es
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        WHERE c.course_code IN (SELECT course_code FROM course_section WHERE semester_id = '$active_sem_id')
        ORDER BY es.exam_date ASC, es.start_time ASC
    ";
         
    $result = mysqli_query($conn, $query);
    
    $all_sessions = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $all_sessions[] = $row;
        }
    }

    // 3. Helper function to format time exactly like "9:00a.m."
    function formatMockupTime($timeString) {
        if (!$timeString) return '';
        return str_replace(['am', 'pm'], ['a.m.', 'p.m.'], date('g:ia', strtotime($timeString)));
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Session Management</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    
    <style>
        /* --- SEARCH & FILTERS --- */
        .controls-container { margin-bottom: 2rem; }
        .search-wrapper {
            background: #ffffff; border: 1px solid #d1d5db; border-radius: 9999px;
            padding: 0.6rem 1.25rem; display: flex; align-items: center; gap: 0.75rem;
            max-width: 500px; margin-bottom: 1.5rem;
        }
        .search-wrapper input {
            border: none; outline: none; width: 100%; font-size: 1rem; color: #111827;
        }
        .filter-pills { display: flex; gap: 1rem; flex-wrap: wrap; }
        .filter-pill {
            background: #ffffff; border: 1px solid #d1d5db; color: #111827;
            padding: 0.5rem 1.25rem; border-radius: 9999px; font-weight: 600;
            font-size: 0.9rem; cursor: pointer; transition: all 0.2s;
        }
        .filter-pill.active {
            border-color: #2563eb; color: #2563eb; background: #eff6ff;
        }

        /* --- SESSION CARDS GRID --- */
        .session-grid {
            display: grid; grid-template-columns: repeat(auto-fill, minmax(400px, 1fr)); gap: 1.5rem;
        }
        .session-card {
            background: #ffffff; border: 1px solid #e5e7eb; border-radius: 1rem; padding: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05); display: flex; flex-direction: column; gap: 1rem;
        }
        .session-header {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem;
        }
        .session-title {
            font-size: 1.15rem; font-weight: 700; color: #111827; margin: 0; line-height: 1.3;
        }
        
        /* Status Pills */
        .status-badge {
            padding: 0.25rem 0.75rem; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; white-space: nowrap; height: fit-content;
        }
        .status-active { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .status-upcoming { background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; }
        .status-completed { background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; }

        /* Card Body (Gray Box) */
        .session-details {
            background: #f9fafb; border-radius: 0.75rem; padding: 1.25rem; display: flex; flex-direction: column; gap: 0.75rem;
        }
        .detail-row {
            display: flex; align-items: center; gap: 0.75rem; color: #111827; font-size: 0.95rem; font-weight: 400;
        }
        .detail-icon { color: #6b7280; width: 18px; height: 18px; flex-shrink: 0; }

        /* Action Button */
        .session-action { display: flex; justify-content: flex-end; margin-top: 0.5rem; }
        .btn-enter {
            background: #2563eb; color: #ffffff; border: none; padding: 0.6rem 1.5rem;
            border-radius: 9999px; font-weight: 600; font-size: 0.9rem; cursor: pointer;
            text-decoration: none; display: inline-block; transition: background 0.2s;
        }
        .btn-enter:hover { background: #1d4ed8; }
        .btn-enter.completed { background: #d1d5db; color: #4b5563; cursor: not-allowed; }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Exam Session Management";
            include "topbar.php"; 
        ?>

        <main class="content-area">
            
            <div class="controls-container">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                    <div class="search-wrapper" style="margin: 0; flex-grow: 1;">
                        <svg fill="none" stroke="#6b7280" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="searchInput" placeholder="Search courses...">
                    </div>
                    
                    <div style="background: #ffffff; padding: 0.5rem 1rem; border-radius: 0.5rem; border: 1px solid #d1d5db; font-weight: 600; color: #4b5563; font-size: 0.9rem;">
                        Active Context: <span style="color: #2563eb;"><?= htmlspecialchars($academic_context_str) ?></span>
                    </div>
                </div>

                <div class="filter-pills" style="margin-top: 1.5rem;">
                    <button class="filter-pill active" data-filter="all">All</button>
                    <button class="filter-pill" data-filter="active">Active</button>
                    <button class="filter-pill" data-filter="upcoming">Upcoming</button>
                    <button class="filter-pill" data-filter="completed">Completed</button>
                </div>
            </div>

            <div class="session-grid" id="sessionGrid">
                <?php if (count($all_sessions) > 0): ?>
                    <?php foreach($all_sessions as $exam): 
                        $db_status = strtolower($exam['status']);
                        if ($db_status === 'ended') {
                            $display_status = 'Completed';
                            $status_class = 'status-completed';
                        } elseif ($db_status === 'active' || $db_status === 'starting') {
                            $display_status = 'Active';
                            $status_class = 'status-active';
                        } else {
                            $display_status = 'Upcoming';
                            $status_class = 'status-upcoming';
                        }
                    ?>
                    <div class="session-card" data-status="<?= strtolower($display_status) ?>">
                        <div class="session-header">
                            <div>
                                <h2 class="session-title"><?= htmlspecialchars($exam['course_code']) ?></h2>
                                <div style="font-size: 0.95rem; color: #4b5563; font-weight: 500; margin-top: 0.25rem;"><?= htmlspecialchars($exam['course_name']) ?></div>
                                <div style="font-size: 0.8rem; color: #2563eb; font-weight: 700; margin-top: 0.5rem; text-transform: uppercase;">
                                    Sec <?= htmlspecialchars($exam['sections'] ?: 'None') ?>
                                </div>
                            </div>
                            <span class="status-badge <?= $status_class ?>"><?= $display_status ?></span>
                        </div>
                        
                        <div class="session-details">
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                <span><?= date('j F Y', strtotime($exam['exam_date'])) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                <span><?= formatMockupTime($exam['start_time']) ?>-<?= formatMockupTime($exam['end_time']) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span><?= $exam['student_count'] ?> students</span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                <span><?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?></span>
                            </div>
                        </div>
                        
                        <div class="session-action">
                            <a href="view-exam-session.php?id=<?= $exam['session_id'] ?>" class="btn-enter <?= $display_status === 'Completed' ? 'completed' : '' ?>">
                                <?= $display_status === 'Completed' ? 'View Report' : 'Enter Session' ?>
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="grid-column: 1 / -1; padding: 3rem; background: #ffffff; border-radius: 1rem; border: 1px dashed #d1d5db; text-align: center;">
                        <p style="color: #6b7280; font-size: 1.1rem; font-weight: 500;">No exam sessions scheduled for <?= htmlspecialchars($academic_context_str) ?>.</p>
                    </div>
                <?php endif; ?>
            </div>

            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    const searchInput = document.getElementById('searchInput');
                    const filterBtns = document.querySelectorAll('.filter-pill');
                    const cards = document.querySelectorAll('.session-card');

                    function filterCards() {
                        const searchTerm = searchInput.value.toLowerCase();
                        const activeFilter = document.querySelector('.filter-pill.active').dataset.filter;
                        
                        cards.forEach(card => {
                            const titleText = card.querySelector('.session-header').innerText.toLowerCase();
                            const status = card.dataset.status;
                            
                            const matchesSearch = titleText.includes(searchTerm);
                            const matchesFilter = activeFilter === 'all' || status === activeFilter;
                            
                            if (matchesSearch && matchesFilter) {
                                card.style.display = 'flex';
                            } else {
                                card.style.display = 'none';
                            }
                        });
                    }

                    // --- TAB MEMORY: Restore the saved filter on load ---
                    const savedFilter = localStorage.getItem('examSessionFilter') || 'all';
                    filterBtns.forEach(btn => {
                        if (btn.dataset.filter === savedFilter) {
                            filterBtns.forEach(b => b.classList.remove('active')); // clear others
                            btn.classList.add('active'); // set saved as active
                        }
                    });
                    
                    // Run the filter immediately on page load
                    filterCards();

                    // --- EVENT LISTENERS ---
                    searchInput.addEventListener('input', filterCards);

                    filterBtns.forEach(btn => {
                        btn.addEventListener('click', function() {
                            filterBtns.forEach(b => b.classList.remove('active'));
                            this.classList.add('active');
                            
                            // Save the newly selected filter to memory
                            localStorage.setItem('examSessionFilter', this.dataset.filter);
                            
                            filterCards();
                        });
                    });
                });
            </script>
        </main>
    </div>
</body>
</html>