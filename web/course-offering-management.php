<?php
    require_once "db.php";
    include "auth.php";

    // 1. Ensure at least one semester exists to prevent empty states
    $sem_check = mysqli_query($conn, "SELECT COUNT(*) as c FROM semester");
    if (mysqli_fetch_assoc($sem_check)['c'] == 0) {
        mysqli_query($conn, "INSERT INTO semester (academic_year, semester_no) VALUES ('2026/2027', 1)");
    }

    // 2. Handle Form Submissions (Add, Edit, Delete, Save Courses)
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action =$_POST['action'] ?? '';
        $sem_id = intval($_POST['semester_id']);

        if ($action === 'save_offerings') {
            $selected_courses =$_POST['courses'] ?? [];
            
            // Get currently offered courses for this semester
            $curr_query = mysqli_query($conn, "SELECT DISTINCT course_code FROM course_section WHERE semester_id = $sem_id");
            $curr_courses = [];
            while($row = mysqli_fetch_assoc($curr_query)) {
                $curr_courses[] =$row['course_code'];
            }

            // Figure out what was added and what was removed
            $to_add = array_diff($selected_courses, $curr_courses);$to_remove = array_diff($curr_courses,$selected_courses);

            // Add new courses (Defaulting to Section 1)
            foreach($to_add as $c) {$c = mysqli_real_escape_string($conn,$c);
                mysqli_query($conn, "INSERT INTO course_section (course_code, section_code, semester_id) VALUES ('$c', 1,$sem_id)");
            }
            
            // Remove unchecked courses (Deletes all sections for that course in this semester)
            foreach($to_remove as $c) {$c = mysqli_real_escape_string($conn,$c);
                mysqli_query($conn, "DELETE FROM course_section WHERE course_code = '$c' AND semester_id =$sem_id");
            }
            
            header("Location: course-offering-management.php?sem_id=$sem_id&msg=saved");
            exit();
        } 
        elseif ($action === 'add_section') {$course_code = mysqli_real_escape_string($conn,$_POST['course_code']);
            $section_code = intval($_POST['section_code']);
            mysqli_query($conn, "INSERT INTO course_section (course_code, section_code, semester_id) VALUES ('$course_code', $section_code,$sem_id)");
            header("Location: course-offering-management.php?sem_id=$sem_id");
            exit();
        } 
        elseif ($action === 'edit_section') {
            $sec_id = intval($_POST['section_id']);
            $section_code = intval($_POST['section_code']);
            mysqli_query($conn, "UPDATE course_section SET section_code = $section_code WHERE section_id =$sec_id");
            header("Location: course-offering-management.php?sem_id=$sem_id");
            exit();
        } 
        elseif ($action === 'delete_section') {
            $sec_id = intval($_POST['section_id']);
            mysqli_query($conn, "DELETE FROM course_section WHERE section_id = $sec_id");
            header("Location: course-offering-management.php?sem_id=$sem_id");
            exit();
        }
    }

    // 3. Fetch Data for the UI
    $semesters = [];
    $sem_res = mysqli_query($conn, "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC");
    while($row = mysqli_fetch_assoc($sem_res)) {
        $semesters[] =$row;
    }

    $active_sem_id = isset($_GET['sem_id']) ? intval($_GET['sem_id']) : $semesters[0]['semester_id'];$active_sem = null;
    foreach($semesters as$s) { 
        if($s['semester_id'] ==$active_sem_id) $active_sem =$s; 
    }

    // Fetch all catalog courses
    $all_courses = [];
    $course_res = mysqli_query($conn, "SELECT * FROM course ORDER BY course_code ASC");
    while($row = mysqli_fetch_assoc($course_res)) {
        $all_courses[] =$row;
    }

    // Fetch offered sections grouped by course
    $offered_courses = [];
    $sec_res = mysqli_query($conn, "
        SELECT cs.*, c.course_name 
        FROM course_section cs 
        JOIN course c ON cs.course_code = c.course_code 
        WHERE cs.semester_id = $active_sem_id 
        ORDER BY cs.course_code ASC, cs.section_code ASC
    ");
    while($row = mysqli_fetch_assoc($sec_res)) {
        $offered_courses[$row['course_code']]['course_name'] = $row['course_name'];$offered_courses[$row['course_code']]['sections'][] =$row;
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Offering Management</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    <style>
        .page-header { display: flex; align-items: center; gap: 1rem; margin-bottom: 2rem; }
        .page-title { font-size: 1.5rem; font-weight: 700; margin: 0; color: var(--psm-text); }
        
        .card { background: var(--psm-surface); border-radius: 1rem; border: 1px solid var(--psm-border); padding: 2rem; margin-bottom: 2rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .card-title { font-size: 1.1rem; font-weight: 700; margin: 0 0 1.5rem 0; border-bottom: 1px solid var(--psm-surface-3); padding-bottom: 1rem; display: flex; justify-content: space-between; align-items: center;}
        
        .filter-row { display: flex; gap: 1.5rem; align-items: flex-end; flex-wrap: wrap; }
        .form-group { display: flex; flex-direction: column; gap: 0.5rem; min-width: 250px; }
        .form-group label { font-size: 0.85rem; font-weight: 600; color: var(--psm-text-muted); text-transform: uppercase; }
        .form-control { padding: 0.75rem; border: 1px solid var(--psm-border-strong); border-radius: 0.5rem; font-family: inherit; font-size: 0.95rem; background: var(--psm-surface);}
        
        .search-container { position: relative; width: 100%; max-width: 400px; margin-bottom: 1.5rem; }
        .search-input { width: 100%; padding: 0.6rem 1rem 0.6rem 2.5rem; border: 1px solid var(--psm-border-strong); border-radius: 0.5rem; font-size: 0.95rem; box-sizing: border-box; }
        .search-icon { position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: var(--psm-text-subtle); }

        .btn { padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; border: none; font-size: 0.95rem; transition: all var(--psm-dur-fast) var(--psm-ease); display: inline-flex; align-items: center; gap: 0.5rem; }
        .btn-blue { background: var(--psm-primary); color: #ffffff; }
        .btn-blue:hover { background: var(--psm-primary-hover); transform: translateY(-1px); }
        .btn-outline { background: var(--psm-surface); border: 1px solid var(--psm-border-strong); color: var(--psm-text); }
        .btn-outline:hover { background: var(--psm-surface-2); transform: translateY(-1px); }
        
        .btn-icon { padding: 0.4rem; border-radius: 0.3rem; border: none; cursor: pointer; transition: all 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-edit { color: var(--psm-primary); background: var(--psm-primary-soft); }
        .btn-edit:hover { background: var(--psm-primary-ring); transform: scale(1.05); }
        .btn-delete { color: var(--psm-danger); background: var(--psm-danger-soft); }
        .btn-delete:hover { background: var(--psm-danger-border); transform: scale(1.05); }
        
        .course-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; max-height: 400px; overflow-y: auto; padding-right: 0.5rem; }
        .course-checkbox-item { display: flex; align-items: center; gap: 0.75rem; padding: 1rem; border: 1px solid var(--psm-border); border-radius: 0.75rem; transition: all 0.2s; cursor: pointer; background: var(--psm-surface); }
        .course-checkbox-item:hover { background: var(--psm-surface-2); transform: translateY(-2px); }
        .course-checkbox-item.checked { border-color: var(--psm-primary); box-shadow: 0 0 0 1px var(--psm-primary); background: var(--psm-primary-soft); }
        .course-checkbox-item input[type="checkbox"] { width: 1.2rem; height: 1.2rem; cursor: pointer; }
        .course-code { font-weight: 700; color: var(--psm-text); }
        .course-name { color: var(--psm-text-muted); font-size: 0.9rem; }

        .offered-course-card { border: 1px solid var(--psm-border); border-radius: 0.75rem; margin-bottom: 1.5rem; overflow: hidden; background: var(--psm-surface); transition: transform 0.2s, box-shadow 0.2s; }
        .offered-course-card:hover { box-shadow: var(--psm-shadow-md); }
        .offered-course-header { background: var(--psm-surface-2); padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--psm-border); display: flex; justify-content: space-between; align-items: center; }
        .section-list { list-style: none; padding: 0; margin: 0; }
        .section-item { display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; border-bottom: 1px solid var(--psm-surface-3); }
        .section-item:last-child { border-bottom: none; }
        .section-badge { background: var(--psm-primary-soft); color: var(--psm-primary-soft-text); border: 1px solid var(--psm-primary-ring); padding: 0.35rem 0.85rem; border-radius: 9999px; font-weight: 600; font-size: 0.85rem; }
        .add-section-row { padding: 1rem 1.5rem; background: var(--psm-surface); text-align: center; }
    </style>
<link rel="stylesheet" href="css/psm/psm.css">
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php 
            $page_title = "Course Offerings Management";
            include "topbar.php"; 
        ?>
        <main class="content-area">
            
            <!-- <div class="page-header">
                <h1 class="page-title">Course Offering Management</h1>
            </div> -->

            <!-- Top Filter / Selector -->
            <div class="card">
                <div class="filter-row">
                    <div class="form-group">
                        <label>Active Semester Context</label>
                        <select class="form-control" onchange="window.location.href='?sem_id='+this.value">
                            <?php foreach($semesters as$s): ?>
                                <option value="<?= $s['semester_id'] ?>" <?= $s['semester_id'] ==$active_sem_id ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['academic_year']) ?> — Semester <?= htmlspecialchars($s['semester_no']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <button type="button" class="btn btn-outline" onclick="toggleCoursePanel()" style="margin-bottom: 2px;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                        Manage Available Courses
                    </button>
                </div>
            </div>

            <!-- Manage Available Courses Form -->
            <form action="course-offering-management.php" method="POST" class="card" id="managePanel" style="display: none; border: 2px solid var(--psm-primary-soft); background: var(--psm-surface-2);">
                <input type="hidden" name="action" value="save_offerings">
                <input type="hidden" name="semester_id" value="<?= $active_sem_id ?>">

                <div class="card-title" style="border-bottom-color: var(--psm-border);">
                    <span>Available Courses for <?= htmlspecialchars($active_sem['academic_year']) ?> — Semester <?= htmlspecialchars($active_sem['semester_no']) ?></span>
                </div>
                
                <div class="psm-search" style="max-width: 420px; width: 100%; margin-bottom: 1.5rem;">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="courseSearch" class="psm-input" placeholder="Search by course code or name..." aria-label="Search by course code or name">
                </div>

                <div class="course-grid">
                    <?php foreach($all_courses as $c):$is_offered = isset($offered_courses[$c['course_code']]);
                    ?>
                    <label class="course-checkbox-item <?= $is_offered ? 'checked' : '' ?>">
                        <input type="checkbox" name="courses[]" value="<?= htmlspecialchars($c['course_code']) ?>" <?= $is_offered ? 'checked' : '' ?> onchange="this.parentElement.classList.toggle('checked', this.checked)">
                        <div>
                            <div class="course-code"><?= htmlspecialchars($c['course_code']) ?></div>
                            <div class="course-name"><?= htmlspecialchars($c['course_name']) ?></div>
                        </div>
                    </label>
                    <?php endforeach; ?>
                </div>

                <div style="text-align: right; border-top: 1px solid var(--psm-border); padding-top: 1rem;">
                    <button type="submit" class="btn btn-blue">Save Course Selection</button>
                </div>
            </form>

            <!-- Sections Management -->
            <h2 style="font-size: 1.25rem; font-weight: 700; margin-bottom: 1.5rem; color: var(--psm-text);">
                Courses Offered in <?= htmlspecialchars($active_sem['academic_year']) ?> — Semester <?= htmlspecialchars($active_sem['semester_no']) ?>
            </h2>

            <!-- Search Offered Courses & Sections -->
            <?php if(!empty($offered_courses)): ?>
            <div class="psm-search" style="max-width: 440px; width: 100%; margin-bottom: 1.5rem;">
                <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                <input type="text" id="offeredCourseSearch" class="psm-input" placeholder="Search offered courses or section numbers..." aria-label="Search offered courses or section numbers">
            </div>
            <div id="noOfferedMatch" style="display: none; padding: 2.5rem; text-align: center; background: var(--psm-surface); border-radius: 1rem; border: 1px dashed var(--psm-border-strong); color: var(--psm-text-muted); margin-bottom: 1.5rem;">
                <p style="font-size: 1rem; font-weight: 500; color: var(--psm-text); margin: 0;">No offered courses or sections match your search.</p>
            </div>
            <?php endif; ?>

            <?php if(empty($offered_courses)): ?>
                <div style="padding: 3rem; text-align: center; background: var(--psm-surface); border-radius: 1rem; border: 1px dashed var(--psm-border-strong); color: var(--psm-text-muted);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 1rem auto; opacity: 0.5;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>
                    <p style="font-size: 1.1rem; font-weight: 500; color: var(--psm-text);">No courses have been added to this semester yet.</p>
                    <p style="margin-top: 0.5rem; font-size: 0.95rem;">Click "Manage Available Courses" above to select which courses are running this semester.</p>
                </div>
            <?php else: ?>
                <?php foreach($offered_courses as $code =>$data): ?>
                <div class="offered-course-card">
                    <div class="offered-course-header">
                        <div>
                            <span style="font-weight: 800; color: var(--psm-text); margin-right: 0.5rem; font-size: 1.1rem;"><?= htmlspecialchars($code) ?></span>
                            <span style="color: var(--psm-neutral-text); font-weight: 600;"><?= htmlspecialchars($data['course_name']) ?></span>
                        </div>
                    </div>
                    <ul class="section-list">
                        <?php foreach($data['sections'] as$sec): ?>
                        <li class="section-item">
                            <span class="section-badge">Section <?= $sec['section_code'] ?></span>
                            <div style="display: flex; gap: 0.5rem;">
                                <button type="button" class="btn-icon btn-edit" title="Edit Section" onclick="editSection(<?= $sec['section_id'] ?>, <?=$sec['section_code'] ?>)">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.15rem; height: 1.15rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                </button>
                                <button type="button" class="btn-icon btn-delete" title="Delete Section" onclick="deleteSection(<?= $sec['section_id'] ?>)">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 1.15rem; height: 1.15rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </button>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="add-section-row">
                        <button type="button" class="btn btn-outline" onclick="addSection('<?= htmlspecialchars($code) ?>')" style="border-style: dashed; width: 100%; justify-content: center; color: var(--psm-text-muted);">+ Add Section</button>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <!-- Hidden Form for JS Actions -->
            <form id="actionForm" method="POST" action="course-offering-management.php" style="display:none;">
                <input type="hidden" name="action" id="actionType">
                <input type="hidden" name="semester_id" value="<?= $active_sem_id ?>">
                <input type="hidden" name="course_code" id="actionCourseCode">
                <input type="hidden" name="section_id" id="actionSectionId">
                <input type="hidden" name="section_code" id="actionSectionCode">
            </form>

        </main>
    </div>

    <script>
        // Toggle the 'Manage Courses' panel
        function toggleCoursePanel() {
            const panel = document.getElementById('managePanel');
            panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
        }

        // Live Search Filter for Courses in Catalog
        const catalogSearch = document.getElementById('courseSearch');
        if (catalogSearch) {
            catalogSearch.addEventListener('input', function(e) {
                const term = e.target.value.toLowerCase().trim();
                document.querySelectorAll('.course-checkbox-item').forEach(item => {
                    const text = item.textContent.toLowerCase();
                    item.style.display = (!term || text.includes(term)) ? 'flex' : 'none';
                });
            });
        }

        // Live Search Filter for Offered Courses & Sections
        const offeredSearch = document.getElementById('offeredCourseSearch');
        if (offeredSearch) {
            offeredSearch.addEventListener('input', function(e) {
                const term = e.target.value.toLowerCase().trim();
                let matchCount = 0;
                document.querySelectorAll('.offered-course-card').forEach(card => {
                    const text = card.textContent.toLowerCase();
                    const matches = !term || text.includes(term);
                    card.style.display = matches ? 'block' : 'none';
                    if (matches) matchCount++;
                });
                const noMatch = document.getElementById('noOfferedMatch');
                if (noMatch) {
                    noMatch.style.display = (matchCount === 0 && term !== '') ? 'block' : 'none';
                }
            });
        }

        // Form Action Handlers using the design-system prompt/confirm dialogs
        function addSection(courseCode) {
            PSM.prompt({
                title: 'Add section',
                label: 'New section number',
                message: `Enter new section number for ${courseCode}:`,
                confirmText: 'Add section'
            }).then(function (num) {
                if (num === null || num.trim() === '') { return; }
                document.getElementById('actionType').value = 'add_section';
                document.getElementById('actionCourseCode').value = courseCode;
                document.getElementById('actionSectionCode').value = parseInt(num);
                document.getElementById('actionForm').submit();
            });
        }

        function editSection(sectionId, currentNum) {
            PSM.prompt({
                title: 'Edit section',
                label: 'Section number',
                message: 'Edit section number:',
                value: currentNum,
                confirmText: 'Save section'
            }).then(function (num) {
                if (num === null || num.trim() === '' || num == currentNum) { return; }
                document.getElementById('actionType').value = 'edit_section';
                document.getElementById('actionSectionId').value = sectionId;
                document.getElementById('actionSectionCode').value = parseInt(num);
                document.getElementById('actionForm').submit();
            });
        }

        function deleteSection(sectionId) {
            PSM.confirm({
                title: 'Delete this section?',
                message: "Are you sure you want to delete this section? This cannot be undone.",
                confirmText: 'Delete',
                tone: 'danger'
            }).then(function (ok) {
                if (!ok) { return; }
                document.getElementById('actionType').value = 'delete_section';
                document.getElementById('actionSectionId').value = sectionId;
                document.getElementById('actionForm').submit();
            });
        }
    </script>
<script src="js/psm/ui.js"></script>
</body>
</html>