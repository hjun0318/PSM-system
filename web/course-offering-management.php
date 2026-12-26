<?php
    require_once "db.php";
    include "auth.php";
    ensure_registered_course_section_column($conn);

    // Helper: check dependencies for a course in a semester (registered students in its sections + scheduled exams)
    function get_course_offering_deps($conn, $course_code, $sem_id) {
        $c_esc = mysqli_real_escape_string($conn, $course_code);
        $sem_id = intval($sem_id);
        $q = mysqli_query($conn, "
            SELECT
                (SELECT COUNT(*) FROM registered_course rc
                 LEFT JOIN course_section cs ON rc.section_id = cs.section_id
                 WHERE rc.course_code = '$c_esc'
                   AND (cs.semester_id = $sem_id OR rc.section_id IS NULL)) AS student_count,
                (SELECT COUNT(*) FROM exam_session WHERE course_code = '$c_esc') AS exam_count
        ");
        $r = $q ? mysqli_fetch_assoc($q) : null;
        return [
            'student_count' => intval($r['student_count'] ?? 0),
            'exam_count' => intval($r['exam_count'] ?? 0)
        ];
    }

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
            
            // Remove unchecked courses ONLY if no student registrations or exam sessions depend on them
            $blocked_unoffer = [];
            foreach($to_remove as $c) {
                $deps = get_course_offering_deps($conn, $c, $sem_id);
                if ($deps['student_count'] > 0 || $deps['exam_count'] > 0) {
                    $reasons = [];
                    if ($deps['student_count'] > 0) $reasons[] = $deps['student_count'] . ' registered student(s)';
                    if ($deps['exam_count'] > 0) $reasons[] = $deps['exam_count'] . ' exam session(s)';
                    $blocked_unoffer[] = $c . ' (' . implode(', ', $reasons) . ')';
                    continue;
                }
                $c_esc = mysqli_real_escape_string($conn, $c);
                mysqli_query($conn, "DELETE FROM course_section WHERE course_code = '$c_esc' AND semester_id = $sem_id");
            }

            if (!empty($blocked_unoffer)) {
                $_SESSION['offering_flash_warning'] = "Cannot un-offer course(s) with existing dependencies: " . implode('; ', $blocked_unoffer) . ".";
            } else {
                $_SESSION['offering_flash_success'] = "Course offerings updated successfully.";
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
            // Block deleting a section if students are registered in it, or if it's the last section of a course with dependencies
            $sec_info_q = mysqli_query($conn, "SELECT course_code, section_code, semester_id FROM course_section WHERE section_id = $sec_id LIMIT 1");
            $sec_info = $sec_info_q ? mysqli_fetch_assoc($sec_info_q) : null;
            if ($sec_info) {
                $sc_code = $sec_info['course_code'];
                $sc_num = $sec_info['section_code'];
                $sc_sem = intval($sec_info['semester_id']);
                $stu_in_sec = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM registered_course WHERE section_id = $sec_id"))['c'] ?? 0);
                $sc_esc = mysqli_real_escape_string($conn, $sc_code);
                $total_secs = intval(mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM course_section WHERE course_code = '$sc_esc' AND semester_id = $sc_sem"))['c'] ?? 0);
                $deps = get_course_offering_deps($conn, $sc_code, $sc_sem);

                if ($stu_in_sec > 0) {
                    $_SESSION['offering_flash_warning'] = "Cannot delete Section {$sc_num} of {$sc_code}: {$stu_in_sec} student(s) are currently registered in this section.";
                } elseif ($total_secs <= 1 && ($deps['student_count'] > 0 || $deps['exam_count'] > 0)) {
                    $_SESSION['offering_flash_warning'] = "Cannot delete the last section of {$sc_code}: existing student registrations or scheduled exam sessions depend on this offering.";
                } else {
                    mysqli_query($conn, "DELETE FROM course_section WHERE section_id = $sec_id");
                }
            }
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

    // Fetch faculties for filtering
    $faculties = [];
    $fac_res = @mysqli_query($conn, "SELECT faculty_code, faculty_name FROM faculty ORDER BY faculty_name ASC");
    if ($fac_res) {
        while ($frow = mysqli_fetch_assoc($fac_res)) {
            $faculties[] = $frow;
        }
    }

    // Fetch all catalog courses with faculty info
    $all_courses = [];
    $course_res = mysqli_query($conn, "
        SELECT c.*, f.faculty_name
        FROM course c
        LEFT JOIN faculty f ON c.faculty_code = f.faculty_code
        ORDER BY c.course_code ASC
    ");
    while($row = mysqli_fetch_assoc($course_res)) {
        $all_courses[] = $row;
    }

    // Fetch offered sections grouped by course with faculty info & dependency counts
    $offered_courses = [];
    $sec_res = mysqli_query($conn, "
        SELECT cs.*, c.course_name, c.faculty_code, f.faculty_name,
               (SELECT COUNT(*) FROM registered_course rc WHERE rc.section_id = cs.section_id) AS sec_student_count
        FROM course_section cs
        JOIN course c ON cs.course_code = c.course_code
        LEFT JOIN faculty f ON c.faculty_code = f.faculty_code
        WHERE cs.semester_id = $active_sem_id
        ORDER BY cs.course_code ASC, cs.section_code ASC
    ");
    while($row = mysqli_fetch_assoc($sec_res)) {
        $cc = $row['course_code'];
        if (!isset($offered_courses[$cc])) {
            $deps = get_course_offering_deps($conn, $cc, $active_sem_id);
            $offered_courses[$cc] = [
                'course_name' => $row['course_name'],
                'faculty_code' => $row['faculty_code'] ?? '',
                'faculty_name' => $row['faculty_name'] ?? '',
                'student_count' => $deps['student_count'],
                'exam_count' => $deps['exam_count'],
                'has_deps' => ($deps['student_count'] > 0 || $deps['exam_count'] > 0),
                'sections' => []
            ];
        }
        $offered_courses[$cc]['sections'][] = $row;
    }

    $flash_warning = $_SESSION['offering_flash_warning'] ?? '';
    $flash_success = $_SESSION['offering_flash_success'] ?? '';
    unset($_SESSION['offering_flash_warning'], $_SESSION['offering_flash_success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Course Offering Management</title>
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
        
        .course-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(270px, 100%), 1fr)); gap: 0.75rem; margin-bottom: 1.25rem; max-height: 380px; overflow-y: auto; padding-right: 0.35rem; }
        .course-checkbox-item { display: flex; align-items: flex-start; gap: 0.65rem; padding: 0.8rem 0.9rem; border: 1px solid var(--psm-border); border-radius: 0.65rem; transition: all 0.15s; cursor: pointer; background: var(--psm-surface); }
        .course-checkbox-item:hover { background: var(--psm-surface-2); border-color: var(--psm-border-strong); }
        .course-checkbox-item.checked { border-color: var(--psm-primary); box-shadow: 0 0 0 1px var(--psm-primary); background: var(--psm-primary-soft); }
        .course-checkbox-item input[type="checkbox"] { width: 1.1rem; height: 1.1rem; cursor: pointer; margin-top: 0.15rem; flex-shrink: 0; }
        .course-code { font-weight: 700; color: var(--psm-text); font-size: 0.9rem; display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap; }
        .course-name { color: var(--psm-text-muted); font-size: 0.82rem; margin-top: 0.15rem; line-height: 1.3; }
        .faculty-pill { display: inline-block; font-size: 0.68rem; font-weight: 700; padding: 0.1rem 0.45rem; border-radius: 9999px; background: var(--psm-surface-3); color: var(--psm-text-muted); letter-spacing: 0.02em; }

        /* Filter Toolbar */
        .offer-toolbar { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; margin-bottom: 1.25rem; }
        .offer-toolbar .psm-search { flex: 1; min-width: 220px; max-width: 380px; }
        .offer-faculty-select { padding: 0.55rem 0.85rem; border: 1px solid var(--psm-border-strong); border-radius: 0.55rem; background: var(--psm-surface); color: var(--psm-text); font-size: 0.88rem; font-family: inherit; min-width: 200px; max-width: 100%; }

        /* Compact Multi-Column Grid for Offered Courses */
        .offered-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(340px, 100%), 1fr));
            gap: 1rem;
            align-items: start;
        }
        .offered-course-card {
            border: 1px solid var(--psm-border);
            border-radius: 0.8rem;
            overflow: hidden;
            background: var(--psm-surface);
            transition: transform 0.15s, box-shadow 0.15s;
            display: flex;
            flex-direction: column;
        }
        .offered-course-card:hover { box-shadow: var(--psm-shadow-md); }
        .offered-course-header {
            background: var(--psm-surface-2);
            padding: 0.85rem 1rem;
            border-bottom: 1px solid var(--psm-border);
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }
        .offered-course-header__top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            flex-wrap: wrap;
        }
        .offered-course-code { font-weight: 800; color: var(--psm-text); font-size: 0.98rem; }
        .offered-course-name { color: var(--psm-text-muted); font-size: 0.83rem; font-weight: 500; line-height: 1.3; }
        .section-chips-body {
            padding: 0.85rem 1rem;
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            align-items: center;
        }
        .section-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            background: var(--psm-primary-soft);
            color: var(--psm-primary-soft-text);
            border: 1px solid var(--psm-primary-ring);
            padding: 0.28rem 0.45rem 0.28rem 0.7rem;
            border-radius: 9999px;
            font-weight: 600;
            font-size: 0.8rem;
        }
        .section-chip .btn-icon {
            padding: 0.22rem;
            border-radius: 9999px;
        }
        .btn-add-sec-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.3rem 0.72rem;
            border-radius: 9999px;
            border: 1px dashed var(--psm-border-strong);
            background: transparent;
            color: var(--psm-text-muted);
            font-size: 0.78rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s;
        }
        .btn-add-sec-chip:hover {
            border-color: var(--psm-primary);
            color: var(--psm-primary);
            background: var(--psm-primary-soft);
        }
        @media (max-width: 640px) {
            .card { padding: 1.15rem; }
            .form-group { min-width: 100%; }
            .offer-toolbar { flex-direction: column; align-items: stretch; }
            .offer-toolbar .psm-search, .offer-faculty-select { max-width: 100%; width: 100%; }
        }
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
            <?php if ($flash_warning !== ''): ?>
                <div class="psm-alert psm-alert--warning" role="alert" style="margin-bottom: 1.25rem;">
                    <?= htmlspecialchars($flash_warning) ?>
                </div>
            <?php endif; ?>
            <?php if ($flash_success !== ''): ?>
                <div class="psm-alert psm-alert--success" role="status" style="margin-bottom: 1.25rem;">
                    <?= htmlspecialchars($flash_success) ?>
                </div>
            <?php endif; ?>
            
            <!-- <div class="page-header">
                <h1 class="page-title">Course Offering Management</h1>
            </div> -->

            <!-- Top Filter / Selector -->
            <div class="card">
                <div class="filter-row">
                    <div class="form-group">
                        <label>Active Semester Context</label>
                        <select id="semesterSelect" class="form-control" onchange="switchSemester(this.value)">
                            <?php foreach($semesters as $s): ?>
                                <option value="<?= $s['semester_id'] ?>" <?= $s['semester_id'] == $active_sem_id ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($s['academic_year']) ?> — Semester <?= htmlspecialchars($s['semester_no']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <button type="button" id="btnManageCourses" class="btn btn-outline" onclick="toggleCoursePanel()" style="margin-bottom: 2px;">
                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                        Manage Available Courses
                    </button>
                </div>
            </div>

            <!-- Manage Available Courses Form -->
            <form action="course-offering-management.php" method="POST" class="card" id="managePanel" style="display: none; border: 2px solid var(--psm-primary-soft); background: var(--psm-surface-2);">
                <input type="hidden" name="action" value="save_offerings">
                <input type="hidden" name="semester_id" value="<?= $active_sem_id ?>">

                <div class="card-title" style="border-bottom-color: var(--psm-border); flex-wrap: wrap; gap: 0.5rem;">
                    <span>Available Courses for <?= htmlspecialchars($active_sem['academic_year']) ?> — Semester <?= htmlspecialchars($active_sem['semester_no']) ?></span>
                    <span class="psm-badge psm-badge--subtle" id="catalogCountBadge"><?= count($all_courses) ?> courses</span>
                </div>
                
                <div class="offer-toolbar">
                    <div class="psm-search">
                        <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        <input type="text" id="courseSearch" class="psm-input" placeholder="Search by course code or name..." aria-label="Search by course code or name">
                    </div>
                    <select id="catalogFacultyFilter" class="offer-faculty-select" aria-label="Filter available courses by faculty">
                        <option value="">All Faculties</option>
                        <?php foreach ($faculties as $fac): ?>
                            <option value="<?= htmlspecialchars($fac['faculty_code']) ?>">
                                <?= htmlspecialchars($fac['faculty_code']) ?> — <?= htmlspecialchars($fac['faculty_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="course-grid">
                    <?php foreach($all_courses as $c):
                        $cc_code = $c['course_code'];
                        $is_offered = isset($offered_courses[$cc_code]);
                        $is_locked = ($is_offered && !empty($offered_courses[$cc_code]['has_deps']));
                        $lock_reasons = [];
                        if ($is_locked) {
                            if ($offered_courses[$cc_code]['student_count'] > 0) $lock_reasons[] = $offered_courses[$cc_code]['student_count'] . ' student(s)';
                            if ($offered_courses[$cc_code]['exam_count'] > 0) $lock_reasons[] = $offered_courses[$cc_code]['exam_count'] . ' exam(s)';
                        }
                        $lock_title = $is_locked ? ('Cannot un-offer: ' . implode(', ', $lock_reasons) . ' linked to this course.') : '';
                        $c_fac = $c['faculty_code'] ?? '';
                    ?>
                    <label class="course-checkbox-item <?= $is_offered ? 'checked' : '' ?>"
                           data-faculty="<?= htmlspecialchars($c_fac) ?>"
                           title="<?= htmlspecialchars($lock_title) ?>"
                           style="<?= $is_locked ? 'cursor: not-allowed; opacity: 0.92;' : '' ?>">
                        <?php if ($is_locked): ?>
                            <input type="hidden" name="courses[]" value="<?= htmlspecialchars($cc_code) ?>">
                            <input type="checkbox" checked disabled style="cursor: not-allowed;">
                        <?php else: ?>
                            <input type="checkbox" name="courses[]" value="<?= htmlspecialchars($cc_code) ?>" <?= $is_offered ? 'checked' : '' ?> onchange="this.parentElement.classList.toggle('checked', this.checked)">
                        <?php endif; ?>
                        <div style="min-width: 0;">
                            <div class="course-code">
                                <span><?= htmlspecialchars($cc_code) ?></span>
                                <?php if ($c_fac !== ''): ?>
                                    <span class="faculty-pill"><?= htmlspecialchars($c_fac) ?></span>
                                <?php endif; ?>
                                <?php if ($is_locked): ?>
                                    <span class="psm-badge psm-badge--warning" style="font-size: 0.65rem; padding: 1px 6px;" title="<?= htmlspecialchars($lock_title) ?>">
                                        Locked (<?= htmlspecialchars(implode(', ', $lock_reasons)) ?>)
                                    </span>
                                <?php endif; ?>
                            </div>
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
            <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
                <h2 style="font-size: 1.2rem; font-weight: 700; margin: 0; color: var(--psm-text);">
                    Courses Offered in <?= htmlspecialchars($active_sem['academic_year']) ?> — Semester <?= htmlspecialchars($active_sem['semester_no']) ?>
                </h2>
                <span class="psm-badge psm-badge--brand" id="offeredCountBadge"><?= count($offered_courses) ?> offered</span>
            </div>

            <!-- Search & Faculty Filter for Offered Courses & Sections -->
            <?php if(!empty($offered_courses)): ?>
            <div class="offer-toolbar">
                <div class="psm-search">
                    <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="offeredCourseSearch" class="psm-input" placeholder="Search offered courses or section numbers..." aria-label="Search offered courses or section numbers">
                </div>
                <select id="offeredFacultyFilter" class="offer-faculty-select" aria-label="Filter offered courses by faculty">
                    <option value="">All Faculties</option>
                    <?php foreach ($faculties as $fac): ?>
                        <option value="<?= htmlspecialchars($fac['faculty_code']) ?>">
                            <?= htmlspecialchars($fac['faculty_code']) ?> — <?= htmlspecialchars($fac['faculty_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="noOfferedMatch" style="display: none; padding: 2.5rem; text-align: center; background: var(--psm-surface); border-radius: 1rem; border: 1px dashed var(--psm-border-strong); color: var(--psm-text-muted); margin-bottom: 1.5rem;">
                <p style="font-size: 1rem; font-weight: 500; color: var(--psm-text); margin: 0;">No offered courses or sections match your filter.</p>
            </div>
            <?php endif; ?>

            <?php if(empty($offered_courses)): ?>
                <div style="padding: 3rem; text-align: center; background: var(--psm-surface); border-radius: 1rem; border: 1px dashed var(--psm-border-strong); color: var(--psm-text-muted);">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="48" height="48" style="margin: 0 auto 1rem auto; opacity: 0.5;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>
                    <p style="font-size: 1.1rem; font-weight: 500; color: var(--psm-text);">No courses have been added to this semester yet.</p>
                    <p style="margin-top: 0.5rem; font-size: 0.95rem;">Click "Manage Available Courses" above to select which courses are running this semester.</p>
                </div>
            <?php else: ?>
                <div class="offered-grid" id="offeredCoursesGrid">
                <?php foreach($offered_courses as $code => $data):
                    $o_fac = $data['faculty_code'] ?? '';
                ?>
                <div class="offered-course-card" data-faculty="<?= htmlspecialchars($o_fac) ?>">
                    <div class="offered-course-header">
                        <div class="offered-course-header__top">
                            <span class="offered-course-code"><?= htmlspecialchars($code) ?></span>
                            <div style="display: flex; align-items: center; gap: 0.35rem;">
                                <?php if ($o_fac !== ''): ?>
                                    <span class="faculty-pill"><?= htmlspecialchars($o_fac) ?></span>
                                <?php endif; ?>
                                <span style="font-size: 0.72rem; color: var(--psm-text-muted); font-weight: 600;">
                                    <?= count($data['sections']) ?> sec
                                </span>
                            </div>
                        </div>
                        <div class="offered-course-name"><?= htmlspecialchars($data['course_name']) ?></div>
                    </div>
                    <div class="section-chips-body">
                        <?php
                            $total_secs_in_course = count($data['sections']);
                            foreach($data['sections'] as $sec):
                                $sec_stu = intval($sec['sec_student_count'] ?? 0);
                                $is_last_with_deps = ($total_secs_in_course <= 1 && !empty($data['has_deps']));
                                $sec_locked = ($sec_stu > 0 || $is_last_with_deps);
                                $sec_lock_tip = $sec_stu > 0
                                    ? "Cannot delete Section {$sec['section_code']}: {$sec_stu} student(s) registered"
                                    : ($is_last_with_deps ? "Cannot delete last section: course has active registrations or exam sessions" : "Delete Section {$sec['section_code']}");
                        ?>
                        <span class="section-chip">
                            <span>Sec <?= htmlspecialchars($sec['section_code']) ?><?= $sec_stu > 0 ? ' (' . $sec_stu . ')' : '' ?></span>
                            <button type="button" class="btn-icon btn-edit" title="Edit Section <?= htmlspecialchars($sec['section_code']) ?>" onclick="editSection(<?= intval($sec['section_id']) ?>, <?= intval($sec['section_code']) ?>)">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 0.85rem; height: 0.85rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                            </button>
                            <?php if ($sec_locked): ?>
                                <button type="button" class="btn-icon" disabled title="<?= htmlspecialchars($sec_lock_tip) ?>" style="opacity: 0.4; cursor: not-allowed; background: var(--psm-surface-3); color: var(--psm-text-muted);">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 0.85rem; height: 0.85rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                                </button>
                            <?php else: ?>
                                <button type="button" class="btn-icon btn-delete" title="<?= htmlspecialchars($sec_lock_tip) ?>" onclick="deleteSection(<?= intval($sec['section_id']) ?>)">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" style="width: 0.85rem; height: 0.85rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </button>
                            <?php endif; ?>
                        </span>
                        <?php endforeach; ?>
                        <button type="button" class="btn-add-sec-chip" onclick="addSection('<?= htmlspecialchars($code, ENT_QUOTES) ?>')">+ Section</button>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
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
        // Switch semester while preserving whether 'Manage Available Courses' is open (or clicked during reload)
        let isSwitchingSemester = false;
        function switchSemester(semId) {
            isSwitchingSemester = true;
            const panel = document.getElementById('managePanel');
            const isOpen = panel && panel.style.display !== 'none';
            if (isOpen) sessionStorage.setItem('psm_open_manage_courses', '1');
            const sel = document.getElementById('semesterSelect');
            if (sel) sel.disabled = true;
            window.location.href = '?sem_id=' + encodeURIComponent(semId) + (isOpen ? '&manage=1' : '');
        }

        // Toggle the 'Manage Courses' panel
        function toggleCoursePanel() {
            if (isSwitchingSemester) {
                // User clicked Manage Courses while semester page is reloading — auto-open as soon as reload finishes!
                sessionStorage.setItem('psm_open_manage_courses', '1');
                return;
            }
            const panel = document.getElementById('managePanel');
            const willOpen = panel.style.display === 'none';
            panel.style.display = willOpen ? 'block' : 'none';
            sessionStorage.setItem('psm_open_manage_courses', willOpen ? '1' : '0');
        }

        // Auto-open Manage Available Courses if requested via URL or clicked while switching semester
        document.addEventListener('DOMContentLoaded', function() {
            const params = new URLSearchParams(window.location.search);
            const shouldOpen = params.get('manage') === '1' || sessionStorage.getItem('psm_open_manage_courses') === '1';
            if (shouldOpen) {
                const panel = document.getElementById('managePanel');
                if (panel) panel.style.display = 'block';
                // Reset flag if msg=saved so after saving it stays cleanly closed
                if (params.get('msg') === 'saved') {
                    if (panel) panel.style.display = 'none';
                    sessionStorage.setItem('psm_open_manage_courses', '0');
                }
            }
        });

        // Combined Search + Faculty Filter for Available Courses Catalog
        const catalogSearch = document.getElementById('courseSearch');
        const catalogFac = document.getElementById('catalogFacultyFilter');
        function filterCatalogCourses() {
            const term = (catalogSearch ? catalogSearch.value : '').toLowerCase().trim();
            const fac = catalogFac ? catalogFac.value : '';
            let visible = 0;
            const items = document.querySelectorAll('.course-checkbox-item');
            items.forEach(item => {
                const text = item.textContent.toLowerCase();
                const itemFac = item.getAttribute('data-faculty') || '';
                const ok = (!term || text.includes(term)) && (!fac || itemFac === fac);
                item.style.display = ok ? 'flex' : 'none';
                if (ok) visible++;
            });
            const badge = document.getElementById('catalogCountBadge');
            if (badge) badge.textContent = `${visible} / ${items.length} courses`;
        }
        if (catalogSearch) catalogSearch.addEventListener('input', filterCatalogCourses);
        if (catalogFac) catalogFac.addEventListener('change', filterCatalogCourses);

        // Combined Search + Faculty Filter for Offered Courses & Sections
        const offeredSearch = document.getElementById('offeredCourseSearch');
        const offeredFac = document.getElementById('offeredFacultyFilter');
        function filterOfferedCourses() {
            const term = (offeredSearch ? offeredSearch.value : '').toLowerCase().trim();
            const fac = offeredFac ? offeredFac.value : '';
            let matchCount = 0;
            const cards = document.querySelectorAll('.offered-course-card');
            cards.forEach(card => {
                const text = card.textContent.toLowerCase();
                const cardFac = card.getAttribute('data-faculty') || '';
                const matches = (!term || text.includes(term)) && (!fac || cardFac === fac);
                card.style.display = matches ? 'flex' : 'none';
                if (matches) matchCount++;
            });
            const badge = document.getElementById('offeredCountBadge');
            if (badge) badge.textContent = `${matchCount} / ${cards.length} offered`;
            const noMatch = document.getElementById('noOfferedMatch');
            if (noMatch) {
                noMatch.style.display = (matchCount === 0 && (term !== '' || fac !== '')) ? 'block' : 'none';
            }
        }
        if (offeredSearch) offeredSearch.addEventListener('input', filterOfferedCourses);
        if (offeredFac) offeredFac.addEventListener('change', filterOfferedCourses);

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