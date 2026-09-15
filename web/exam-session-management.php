<?php
    require_once "db.php";
    include "auth.php";

    // 1. Fetch data including the Student Count via a subquery
    $query = "
        SELECT 
            es.*, 
            c.course_name, 
            eh.location,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count
        FROM exam_session es
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON es.exam_hall_id = eh.exam_hall_id
        ORDER BY es.exam_date ASC, es.start_time ASC
    ";
         
    $result = mysqli_query($conn, $query);
    
    $all_sessions = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $all_sessions[] = $row;
        }
    }

    // 2. Helper function to format time exactly like "9:00a.m."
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
            padding: 0.25rem 0.75rem; border-radius: 9999px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase;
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
            <!-- Part 2: Search Bar & Filters -->
            <div class="controls-container">
                <div class="search-wrapper">
                    <svg fill="none" stroke="#6b7280" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="searchInput" placeholder="Search courses...">
                </div>

                <div class="filter-pills">
                    <button class="filter-pill active" data-filter="all">All</button>
                    <button class="filter-pill" data-filter="active">Active</button>
                    <button class="filter-pill" data-filter="upcoming">Upcoming</button>
                    <button class="filter-pill" data-filter="completed">Completed</button>
                </div>
            </div>

            <!-- Part 3: Session Cards Grid -->
            <div class="session-grid" id="sessionGrid">
                <?php if (count($all_sessions) > 0): ?>
                    <?php foreach($all_sessions as $exam): 
                        // Determine Dynamic Display Status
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
                            <h2 class="session-title"><?= htmlspecialchars($exam['course_code']) ?> <?= htmlspecialchars($exam['course_name']) ?></h2>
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
                    <p style="color: #6b7280; font-style: italic;">No exam sessions scheduled yet.</p>
                <?php endif; ?>
            </div>

            <!-- Part 4: Interactive Filter Logic -->
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    const searchInput = document.getElementById('searchInput');
                    const filterBtns = document.querySelectorAll('.filter-pill');
                    const cards = document.querySelectorAll('.session-card');

                    function filterCards() {
                        const searchTerm = searchInput.value.toLowerCase();
                        const activeFilter = document.querySelector('.filter-pill.active').dataset.filter;

                        cards.forEach(card => {
                            const title = card.querySelector('.session-title').innerText.toLowerCase();
                            const status = card.dataset.status; 
                            
                            const matchesSearch = title.includes(searchTerm);
                            const matchesFilter = activeFilter === 'all' || status === activeFilter;

                            if (matchesSearch && matchesFilter) {
                                card.style.display = 'flex';
                            } else {
                                card.style.display = 'none';
                            }
                        });
                    }

                    // Fire filter when typing in search
                    searchInput.addEventListener('input', filterCards);

                    // Fire filter when clicking pills
                    filterBtns.forEach(btn => {
                        btn.addEventListener('click', function() {
                            filterBtns.forEach(b => b.classList.remove('active'));
                            this.classList.add('active');
                            filterCards();
                        });
                    });
                });
            </script>
        </main>
    </div>
</body>
</html>