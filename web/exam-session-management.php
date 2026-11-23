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
            (SELECT GROUP_CONCAT(DISTINCT section_code ORDER BY section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = c.course_code AND cs.semester_id = '$active_sem_id') as sections,
            (SELECT GROUP_CONCAT(u.name SEPARATOR ', ') FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id JOIN users u ON i.user_id = u.user_id WHERE si.session_id = es.session_id) as invigilator_names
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
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Session Management</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    
    <style>
        /* --- SEARCH & FILTERS --- */
        .controls-container { margin-bottom: 2rem; }
        /* Search box, toolbar and active-context chip now use
           .psm-search / .psm-toolbar / .psm-badge from the design system. */
        .filter-pills { display: flex; gap: 1rem; flex-wrap: wrap; }
        .filter-pill {
            background: var(--psm-surface); border: 1px solid var(--psm-border-strong); color: var(--psm-text);
            padding: 0.5rem 1.25rem; border-radius: 9999px; font-weight: 600;
            font-size: 0.9rem; cursor: pointer; transition: all 0.2s;
        }
        .filter-pill.active {
            border-color: var(--psm-primary); color: var(--psm-primary); background: var(--psm-primary-soft);
        }

        /* --- SESSION CARDS GRID --- */
        .session-grid {
            display: grid; grid-template-columns: repeat(auto-fill, minmax(min(380px, 100%), 1fr)); gap: 1.5rem;
        }
        .session-card {
            background: var(--psm-surface); border: 1px solid var(--psm-border); border-radius: 1rem; padding: 1.5rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05); display: flex; flex-direction: column; gap: 1rem;
        }
        .session-header {
            display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem;
        }
        .session-title {
            font-size: 1.15rem; font-weight: 700; color: var(--psm-text); margin: 0; line-height: 1.3;
        }

        /* Single Unified Details Box */
        .session-details {
            background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.75rem; padding: 1.25rem;
            display: flex; flex-direction: column; gap: 0.75rem;
        }
        .detail-row {
            display: flex; align-items: center; gap: 0.75rem; color: var(--psm-text); font-size: 0.95rem; font-weight: 400;
        }
        .detail-icon { color: var(--psm-text-muted); width: 18px; height: 18px; flex-shrink: 0; }

        /* Action Button */
        .session-action { display: flex; justify-content: flex-end; margin-top: auto; padding-top: 0.25rem; }
        .btn-enter {
            background: var(--psm-primary);
            color: #ffffff !important;
            border: none;
            padding: 0.6rem 1.5rem;
            border-radius: 9999px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            text-decoration: none !important;
            display: inline-block;
            transition: background 0.2s, transform 0.15s;
        }
        .btn-enter:hover {
            background: var(--psm-primary-hover) !important;
            color: #ffffff !important;
        }
        .btn-enter.completed {
            background: var(--psm-surface-3) !important;
            color: var(--psm-text-muted) !important;
            border: 1px solid var(--psm-border-strong);
            cursor: pointer;
        }
        .btn-enter.completed:hover {
            background: var(--psm-surface-hover) !important;
            color: var(--psm-text) !important;
        }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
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
                <div class="psm-toolbar">
                    <div class="psm-search" style="min-width: 320px; max-width: 440px; width: 100%;">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="searchInput" class="psm-input" placeholder="Search by course code or name&hellip;" aria-label="Search courses">
                    </div>
                    <span class="psm-toolbar__spacer"></span>
                    <span class="psm-badge psm-badge--brand">
                        Active Context: <strong><?= htmlspecialchars($academic_context_str) ?></strong>
                    </span>
                </div>

                <div class="filter-pills" style="margin-top: 1rem;">
                    <button class="filter-pill active" data-filter="all">All</button>
                    <button class="filter-pill" data-filter="active">Active</button>
                    <button class="filter-pill" data-filter="upcoming">Upcoming</button>
                    <button class="filter-pill" data-filter="completed">Completed</button>
                </div>
            </div>

            <div class="session-grid" id="sessionGrid">
                <?php if (count($all_sessions) > 0): ?>
                    <?php foreach($all_sessions as $exam): 
                        $db_status = strtolower($exam['status'] ?? 'scheduled');
                        $today = date('Y-m-d');
                        $now_time = date('H:i:s');
                        $is_passed = ($exam['exam_date'] < $today) || ($exam['exam_date'] === $today && !empty($exam['end_time']) && $exam['end_time'] < $now_time);

                        if ($db_status === 'ended' || ($is_passed && $db_status !== 'active' && $db_status !== 'starting' && $db_status !== 'paused')) {
                            $display_status = 'Completed';
                            $status_class = '';
                        } elseif ($db_status === 'active' || $db_status === 'starting') {
                            $display_status = 'Active';
                            $status_class = 'psm-status--success';
                        } elseif ($db_status === 'paused') {
                            $display_status = 'Paused';
                            $status_class = 'psm-status--warning';
                        } else {
                            $display_status = 'Upcoming';
                            $status_class = 'psm-status--info';
                        }
                    ?>
                    <div class="session-card" data-status="<?= strtolower($display_status) ?>">
                        <div class="session-header">
                            <div>
                                <h2 class="session-title"><?= htmlspecialchars($exam['course_code']) ?></h2>
                                <div style="font-size: 0.95rem; color: var(--psm-text-muted); font-weight: 500; margin-top: 0.25rem;"><?= htmlspecialchars($exam['course_name']) ?></div>
                                <div style="font-size: 0.8rem; color: var(--psm-primary); font-weight: 700; margin-top: 0.5rem; text-transform: uppercase;">
                                    Sec <?= htmlspecialchars($exam['sections'] ?: 'None') ?>
                                </div>
                            </div>
                            <span class="psm-status <?= $status_class ?>"><?= $display_status ?></span>
                        </div>

                        <div class="session-details">
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                <span><?= date('j F Y', strtotime($exam['exam_date'])) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                <span><?= formatMockupTime($exam['start_time']) ?> - <?= formatMockupTime($exam['end_time']) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span><?= $exam['student_count'] ?> students</span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                <span><?= htmlspecialchars($exam['location'] ?? 'Unassigned') ?></span>
                            </div>
                            <?php if (!empty($exam['invigilator_names'])): ?>
                                <div class="detail-row">
                                    <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                                    <span><?= htmlspecialchars($exam['invigilator_names']) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="session-action">
                            <a href="view-exam-session.php?id=<?= $exam['session_id'] ?>" class="btn-enter <?= $display_status === 'Completed' ? 'completed' : '' ?>">
                                <?= $display_status === 'Completed' ? 'View Report' : 'Enter Session' ?>
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="psm-empty" style="grid-column: 1 / -1;">
                        <div class="psm-empty__icon">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="28" height="28"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        </div>
                        <p class="psm-empty__title">No exam sessions scheduled</p>
                        <p class="psm-empty__text">Nothing is scheduled for <?= htmlspecialchars($academic_context_str) ?> yet.</p>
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
                            const cardText = card.innerText.toLowerCase();
                            const status = card.dataset.status;
                            
                            const matchesSearch = cardText.includes(searchTerm);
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
<script src="js/psm/ui.js"></script>
</body>
</html>