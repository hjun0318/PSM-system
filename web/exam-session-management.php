<?php
    require_once "db.php";
    include "auth.php";

    // 1. Fetch all semesters and resolve selected semester (default: latest)
    $all_semesters = [];
    $sem_all_res = mysqli_query($conn, "SELECT * FROM semester ORDER BY academic_year DESC, semester_no DESC");
    if ($sem_all_res) {
        while ($sr = mysqli_fetch_assoc($sem_all_res)) {
            $all_semesters[] = $sr;
        }
    }
    $requested_sem_id = isset($_GET['sem_id']) ? intval($_GET['sem_id']) : 0;
    $active_sem = null;
    foreach ($all_semesters as $sr) {
        if ($requested_sem_id > 0 && intval($sr['semester_id']) === $requested_sem_id) {
            $active_sem = $sr;
            break;
        }
    }
    if (!$active_sem && count($all_semesters) > 0) {
        $active_sem = $all_semesters[0];
    }
    $active_sem_id = $active_sem ? intval($active_sem['semester_id']) : 0;
    $academic_context_str = $active_sem ? $active_sem['academic_year'] . " Sem " . $active_sem['semester_no'] : "No Active Semester";

    // 1.5 If logged-in user is an invigilator, restrict to ONLY sessions / sittings assigned to them
    $current_role_lower = strtolower(trim($_SESSION['role'] ?? ''));
    $is_invigilator_user = in_array($current_role_lower, ['invigilator', 'exam invigilator'], true);
    $invigilator_filter_sql = "";
    if ($is_invigilator_user) {
        $uid_now = intval($_SESSION['user_id'] ?? 0);
        $inv_id_stmt = mysqli_prepare($conn, "SELECT invigilator_id FROM invigilator WHERE user_id = ? LIMIT 1");
        $my_inv_id = '';
        if ($inv_id_stmt) {
            mysqli_stmt_bind_param($inv_id_stmt, "i", $uid_now);
            mysqli_stmt_execute($inv_id_stmt);
            $inv_id_row = mysqli_fetch_assoc(mysqli_stmt_get_result($inv_id_stmt));
            mysqli_stmt_close($inv_id_stmt);
            if ($inv_id_row && !empty($inv_id_row['invigilator_id'])) {
                $my_inv_id = mysqli_real_escape_string($conn, $inv_id_row['invigilator_id']);
            }
        }
        if ($my_inv_id !== '') {
            $invigilator_filter_sql = " AND (
                es.session_id IN (SELECT session_id FROM session_invigilator WHERE invigilator_id = '$my_inv_id')
                OR (es.sitting_id IS NOT NULL AND es.sitting_id IN (
                    SELECT es2.sitting_id FROM exam_session es2
                    JOIN session_invigilator si2 ON es2.session_id = si2.session_id
                    WHERE si2.invigilator_id = '$my_inv_id' AND es2.sitting_id IS NOT NULL
                ))
            )";
        } else {
            $invigilator_filter_sql = " AND 1 = 0";
        }
    }

    // 2. Fetch data filtered by active semester courses, joined with normalized parent hall_sitting
    $query = "
        SELECT 
            es.*, 
            hs.exam_hall_id,
            hs.exam_date,
            hs.start_time,
            hs.is_auto_start,
            hs.auto_start_time,
            c.course_name, 
            eh.location,
            hs.start_time as sitting_start_time,
            hs.end_time as sitting_end_time,
            (SELECT COUNT(*) FROM registered_course rc WHERE rc.course_code = c.course_code) as student_count,
            (SELECT GROUP_CONCAT(DISTINCT section_code ORDER BY section_code ASC SEPARATOR ', ') FROM course_section cs WHERE cs.course_code = c.course_code AND cs.semester_id = '$active_sem_id') as sections,
            (SELECT GROUP_CONCAT(CONCAT(u.name, '|||', COALESCE(si.role, 'Invigilator')) ORDER BY CASE WHEN LOWER(COALESCE(si.role, '')) = 'chief' THEN 0 WHEN LOWER(COALESCE(si.role, '')) = 'assistant chief' THEN 1 ELSE 2 END, u.name ASC SEPARATOR ';;') FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id JOIN users u ON i.user_id = u.user_id WHERE si.session_id = es.session_id) as invigilator_entries
        FROM exam_session es
        JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
        JOIN course c ON es.course_code = c.course_code
        LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
        WHERE c.course_code IN (SELECT course_code FROM course_section WHERE semester_id = '$active_sem_id')
        $invigilator_filter_sql
        ORDER BY hs.exam_date ASC, hs.start_time ASC, es.session_id ASC
    ";
         
    $result = mysqli_query($conn, $query);
    
    // Group sessions by hall_sitting (Option A) so concurrent courses in the same hall appear as 1 unified sitting card
    $grouped_sittings = [];
    if($result && mysqli_num_rows($result) > 0) {
        while($row = mysqli_fetch_assoc($result)) {
            $group_key = !empty($row['sitting_id']) ? ('sitting_' . $row['sitting_id']) : ('single_' . $row['session_id']);
            if (!isset($grouped_sittings[$group_key])) {
                $grouped_sittings[$group_key] = [
                    'sitting_id' => $row['sitting_id'],
                    'primary_session_id' => $row['session_id'],
                    'exam_date' => $row['exam_date'],
                    'start_time' => $row['sitting_start_time'] ?: $row['start_time'],
                    'end_time' => $row['end_time'] ?: $row['sitting_end_time'],
                    'location' => $row['location'],
                    'total_students' => 0,
                    'invigilators' => [],
                    'courses' => []
                ];
            } elseif (!empty($row['end_time']) && (empty($grouped_sittings[$group_key]['end_time']) || $row['end_time'] > $grouped_sittings[$group_key]['end_time'])) {
                $grouped_sittings[$group_key]['end_time'] = $row['end_time'];
            }
            $grouped_sittings[$group_key]['courses'][] = $row;
            $grouped_sittings[$group_key]['total_students'] += intval($row['student_count']);
            if (!empty($row['invigilator_entries'])) {
                foreach (explode(';;', $row['invigilator_entries']) as $entry_raw) {
                    $parts = explode('|||', $entry_raw, 2);
                    $inv_n = trim($parts[0] ?? '');
                    $inv_r = trim($parts[1] ?? 'Assistant');
                    if ($inv_n === '') continue;
                    $inv_key = strtolower($inv_n);
                    $rank_new = (strtolower($inv_r) === 'chief') ? 0 : ((strtolower($inv_r) === 'assistant chief') ? 1 : 2);
                    if (!isset($grouped_sittings[$group_key]['invigilators'][$inv_key])) {
                        $grouped_sittings[$group_key]['invigilators'][$inv_key] = [
                            'name' => $inv_n,
                            'role' => $inv_r
                        ];
                    } else {
                        $cur_r = strtolower($grouped_sittings[$group_key]['invigilators'][$inv_key]['role'] ?? '');
                        $rank_cur = ($cur_r === 'chief') ? 0 : (($cur_r === 'assistant chief') ? 1 : 2);
                        if ($rank_new < $rank_cur) {
                            $grouped_sittings[$group_key]['invigilators'][$inv_key]['role'] = $inv_r;
                        }
                    }
                }
            }
        }
    }
    $all_sittings = array_values($grouped_sittings);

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
            display: flex; justify-content: space-between; align-items: flex-start; gap: 0.75rem;
        }
        .session-header > div { min-width: 0; flex: 1; }
        .session-header .psm-status { flex-shrink: 0; white-space: nowrap; }
        .session-title {
            font-size: 1.15rem; font-weight: 700; color: var(--psm-text); margin: 0; line-height: 1.3; word-break: break-word;
        }
        @media (max-width: 640px) {
            .controls-container .psm-toolbar { flex-direction: column; align-items: stretch; gap: 0.75rem; }
            .controls-container .psm-search { min-width: 0 !important; max-width: 100% !important; width: 100%; }
            .controls-container .psm-toolbar__spacer { display: none; }
            .filter-pills { gap: 0.5rem; }
            .filter-pill { padding: 0.42rem 0.9rem; font-size: 0.82rem; }
            .session-card { padding: 1.1rem; }
            .session-header { flex-wrap: wrap; }
        }

        /* Single Unified Details Box */
        .session-details {
            background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: 0.75rem; padding: 1.25rem;
            display: flex; flex-direction: column; gap: 0.75rem;
        }
        .detail-row {
            display: flex; align-items: center; gap: 0.75rem; color: var(--psm-text); font-size: 0.95rem; font-weight: 400;
        }
        .detail-row--invigilators {
            align-items: flex-start;
            padding-top: 0.65rem;
            border-top: 1px dashed var(--psm-border);
        }
        .detail-row--invigilators .detail-icon {
            margin-top: 0.2rem;
            color: var(--psm-primary);
        }
        .inv-meta-wrap {
            display: flex;
            flex-direction: column;
            gap: 0.4rem;
            min-width: 0;
            flex: 1;
        }
        .inv-meta-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--psm-text-muted);
        }
        .inv-chip-list {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            align-items: center;
        }
        .inv-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.2rem 0.6rem;
            border-radius: 9999px;
            font-size: 0.78rem;
            font-weight: 500;
            line-height: 1.3;
            background: var(--psm-surface);
            color: var(--psm-text);
            border: 1px solid var(--psm-border);
            max-width: 100%;
            cursor: pointer;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .inv-chip:hover {
            border-color: var(--psm-primary-ring);
        }
        .inv-chip__name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .inv-chip.is-expanded {
            max-width: none;
            border-radius: 0.65rem;
            white-space: normal;
        }
        .inv-chip.is-expanded .inv-chip__name {
            overflow: visible;
            text-overflow: unset;
            white-space: normal;
            word-break: break-word;
        }
        .inv-chip--chief {
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border-color: var(--psm-primary-ring);
            font-weight: 600;
        }
        .inv-chip--asst-chief {
            background: rgba(13, 148, 136, 0.12);
            color: #0f766e;
            border-color: rgba(13, 148, 136, 0.35);
            font-weight: 600;
        }
        .inv-chip--asst-chief .inv-chip__role {
            background: #0d9488;
            color: #ffffff;
        }
        .inv-chip__role {
            font-size: 0.64rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            padding: 0.05rem 0.38rem;
            border-radius: 9999px;
            background: var(--psm-primary);
            color: #ffffff;
            flex-shrink: 0;
        }
        .inv-chip--more {
            cursor: pointer;
            background: var(--psm-surface);
            color: var(--psm-primary);
            border-style: dashed;
            border-color: var(--psm-primary-ring);
            font-weight: 600;
        }
        .inv-chip--more:hover { background: var(--psm-primary-soft); }
        .inv-chip--empty {
            color: var(--psm-text-muted);
            font-style: italic;
            border-style: dashed;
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
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <label for="semesterFilter" style="font-size: 0.82rem; font-weight: 600; color: var(--psm-text-muted); white-space: nowrap;">Semester:</label>
                        <select id="semesterFilter" class="psm-select" style="width: auto; min-width: 195px; height: 38px;" onchange="window.location.href='exam-session-management.php?sem_id=' + encodeURIComponent(this.value)">
                            <?php foreach ($all_semesters as $sem_opt): ?>
                                <option value="<?= intval($sem_opt['semester_id']) ?>" <?= intval($sem_opt['semester_id']) === $active_sem_id ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sem_opt['academic_year']) ?> &mdash; Sem <?= htmlspecialchars($sem_opt['semester_no']) ?>
                                </option>
                            <?php endforeach; ?>
                            <?php if (empty($all_semesters)): ?>
                                <option value="0">No Active Semester</option>
                            <?php endif; ?>
                        </select>
                    </div>
                </div>

                <div class="filter-pills" style="margin-top: 1rem;">
                    <button class="filter-pill active" data-filter="all">All</button>
                    <button class="filter-pill" data-filter="active">Active</button>
                    <button class="filter-pill" data-filter="upcoming">Upcoming</button>
                    <button class="filter-pill" data-filter="completed">Completed</button>
                </div>
            </div>

            <div class="session-grid" id="sessionGrid">
                <?php if (count($all_sittings) > 0): ?>
                    <?php foreach($all_sittings as $sitting): 
                        $courses = $sitting['courses'];
                        $is_shared = count($courses) > 1;
                        $first_course = $courses[0];
                        $today = date('Y-m-d');
                        $now_time = date('H:i:s');

                        $has_active = false;
                        $has_paused = false;
                        $all_ended = true;
                        foreach ($courses as $c_item) {
                            $st_l = strtolower($c_item['status'] ?? 'scheduled');
                            if ($st_l === 'active' || $st_l === 'starting') $has_active = true;
                            if ($st_l === 'paused') $has_paused = true;
                            if ($st_l !== 'ended') $all_ended = false;
                        }
                        $is_passed = ($sitting['exam_date'] < $today) || ($sitting['exam_date'] === $today && !empty($sitting['end_time']) && $sitting['end_time'] < $now_time);

                        if ($has_active) {
                            $display_status = 'Active';
                            $status_class = 'psm-status--success';
                        } elseif ($has_paused) {
                            $display_status = 'Paused';
                            $status_class = 'psm-status--warning';
                        } elseif ($all_ended || $is_passed) {
                            $display_status = 'Completed';
                            $status_class = '';
                        } else {
                            $display_status = 'Upcoming';
                            $status_class = 'psm-status--info';
                        }
                        $inv_list = array_values($sitting['invigilators']);
                        usort($inv_list, function($a, $b) {
                            $ar = strtolower(trim($a['role'] ?? ''));
                            $br = strtolower(trim($b['role'] ?? ''));
                            $ac = ($ar === 'chief') ? 0 : (($ar === 'assistant chief') ? 1 : 2);
                            $bc = ($br === 'chief') ? 0 : (($br === 'assistant chief') ? 1 : 2);
                            if ($ac !== $bc) return $ac <=> $bc;
                            return strcasecmp($a['name'], $b['name']);
                        });
                    ?>
                    <div class="session-card" data-status="<?= strtolower($display_status) ?>">
                        <div class="session-header">
                            <div>
                                <?php if ($is_shared): ?>
                                    <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap; margin-bottom: 0.35rem;">
                                        <span class="psm-badge psm-badge--brand" style="font-size: 0.72rem; padding: 2px 8px;">Shared Sitting &bull; <?= count($courses) ?> Courses</span>
                                    </div>
                                    <h2 class="session-title"><?= htmlspecialchars($sitting['location'] ?? 'Exam Hall') ?></h2>
                                    <div style="display: flex; flex-direction: column; gap: 0.3rem; margin-top: 0.5rem;">
                                        <?php foreach ($courses as $c_item): 
                                            $c_end = $c_item['end_time'];
                                        ?>
                                            <div style="font-size: 0.84rem; color: var(--psm-text); display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; padding: 0.25rem 0.5rem; background: var(--psm-surface-2); border-radius: 0.4rem;">
                                                <span><strong><?= htmlspecialchars($c_item['course_code']) ?></strong> &mdash; <?= htmlspecialchars($c_item['course_name']) ?></span>
                                                <span style="font-size: 0.76rem; color: var(--psm-text-muted); white-space: nowrap;">Ends <?= formatMockupTime($c_end) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <h2 class="session-title"><?= htmlspecialchars($first_course['course_code']) ?></h2>
                                    <div style="font-size: 0.95rem; color: var(--psm-text-muted); font-weight: 500; margin-top: 0.25rem;"><?= htmlspecialchars($first_course['course_name']) ?></div>
                                    <div style="font-size: 0.8rem; color: var(--psm-primary); font-weight: 700; margin-top: 0.5rem; text-transform: uppercase;">
                                        Sec <?= htmlspecialchars($first_course['sections'] ?: 'None') ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <span class="psm-status <?= $status_class ?>"><?= $display_status ?></span>
                        </div>

                        <div class="session-details">
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                <span><?= date('j F Y', strtotime($sitting['exam_date'])) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                <span><?= formatMockupTime($sitting['start_time']) ?> - <?= formatMockupTime($sitting['end_time']) ?></span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                <span><?= $sitting['total_students'] ?> students</span>
                            </div>
                            <div class="detail-row">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                <span><?= htmlspecialchars($sitting['location'] ?? 'Unassigned') ?></span>
                            </div>
                            <div class="detail-row detail-row--invigilators">
                                <svg class="detail-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                                <div class="inv-meta-wrap">
                                    <span class="inv-meta-label">Invigilators (<?= count($inv_list) ?>)</span>
                                    <?php if (!empty($inv_list)):
                                        $inv_max_card = 3;
                                        $inv_total_card = count($inv_list);
                                    ?>
                                        <div class="inv-chip-list">
                                            <?php foreach ($inv_list as $inv_i => $inv_item):
                                                $role_l = strtolower(trim($inv_item['role'] ?? ''));
                                                $is_chief = ($role_l === 'chief');
                                                $is_asst_chief = ($role_l === 'assistant chief');
                                                $chip_cls = $is_chief ? 'inv-chip--chief' : ($is_asst_chief ? 'inv-chip--asst-chief' : '');
                                                $is_hidden = $inv_i >= $inv_max_card;
                                            ?>
                                                <span class="inv-chip <?= $chip_cls ?> <?= $is_hidden ? 'inv-chip--extra' : '' ?>"
                                                      style="<?= $is_hidden ? 'display:none;' : '' ?>"
                                                      title="<?= htmlspecialchars($inv_item['name'] . ' (' . ($inv_item['role'] ?: 'Invigilator') . ')') ?>">
                                                    <span class="inv-chip__name"><?= htmlspecialchars($inv_item['name']) ?></span>
                                                    <?php if ($is_chief): ?>
                                                        <span class="inv-chip__role">Chief</span>
                                                    <?php elseif ($is_asst_chief): ?>
                                                        <span class="inv-chip__role">Asst. Chief</span>
                                                    <?php endif; ?>
                                                </span>
                                            <?php endforeach; ?>
                                            <?php if ($inv_total_card > $inv_max_card):
                                                $extra_c = $inv_total_card - $inv_max_card;
                                                $all_titles = implode(', ', array_map(function($x){ return $x['name'] . ' (' . ($x['role'] ?: 'Assistant') . ')'; }, $inv_list));
                                            ?>
                                                <button type="button" class="inv-chip inv-chip--more" title="<?= htmlspecialchars($all_titles) ?>"
                                                    onclick="(function(btn){ const box = btn.closest('.inv-chip-list'); const extras = box.querySelectorAll('.inv-chip--extra'); const expanded = btn.dataset.expanded === '1'; extras.forEach(el => el.style.display = expanded ? 'none' : 'inline-flex'); btn.dataset.expanded = expanded ? '0' : '1'; btn.textContent = expanded ? '+<?= $extra_c ?> more' : 'Show less'; })(this)">
                                                    +<?= $extra_c ?> more
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="inv-chip-list">
                                            <span class="inv-chip inv-chip--empty">No invigilators assigned</span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="session-action">
                            <a href="view-exam-session.php?id=<?= $sitting['primary_session_id'] ?>" class="btn-enter <?= $display_status === 'Completed' ? 'completed' : '' ?>">
                                <?= $display_status === 'Completed' ? 'View Report' : ($is_shared ? 'Enter Sitting' : 'Enter Session') ?>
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
                    document.addEventListener('click', function(e) {
                        const chip = e.target.closest('.inv-chip:not(.inv-chip--more):not(.inv-chip--empty)');
                        if (chip) chip.classList.toggle('is-expanded');
                    });
                });
            </script>
        </main>
    </div>
<script src="js/psm/ui.js"></script>
</body>
</html>