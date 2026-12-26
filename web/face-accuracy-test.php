<?php
    require_once "db.php";
    include "auth.php";

    // Discover available non-system databases (e.g. psm_db, test) for internal developer testing
    $system_dbs = ['information_schema', 'mysql', 'performance_schema', 'sys', 'phpmyadmin'];
    $available_dbs = [];
    $db_list_q = @mysqli_query($conn, "SHOW DATABASES");
    if ($db_list_q) {
        while ($db_row = mysqli_fetch_row($db_list_q)) {
            $d = $db_row[0];
            if (!in_array(strtolower($d), $system_dbs, true) && preg_match('/^[a-zA-Z0-9_]+$/', $d)) {
                $available_dbs[] = $d;
            }
        }
    }
    if (!in_array($dbname, $available_dbs, true)) {
        array_unshift($available_dbs, $dbname);
    }
    $req_db = isset($_GET['db']) ? preg_replace('/[^a-zA-Z0-9_]/', '', trim($_GET['db'])) : '';
    $selected_db = ($req_db !== '' && in_array($req_db, $available_dbs, true)) ? $req_db : $dbname;

    // Fetch cameras for source selector (always from primary app DB so configured cameras stay usable with any test DB)
    $cameras = [];
    $cam_q = mysqli_query($conn, "
        SELECT c.camera_id, c.rtsp, c.type, c.operational_status, eh.location
        FROM camera c
        LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id
        ORDER BY eh.location ASC, c.camera_id ASC
    ");
    if ($cam_q) {
        while ($row = mysqli_fetch_assoc($cam_q)) {
            $cameras[] = $row;
        }
    }

    // Fetch students & facial embedding status from the SELECTED database
    $students = [];
    $registered_face_count = 0;
    $db_load_error = '';
    $stu_q = @mysqli_query($conn, "
        SELECT s.matric_id, u.user_id, u.name,
               (SELECT COUNT(*) FROM `{$selected_db}`.`facial_embedding` fe WHERE fe.user_id = u.user_id) AS has_face
        FROM `{$selected_db}`.`student` s
        JOIN `{$selected_db}`.`users` u ON s.user_id = u.user_id
        ORDER BY has_face DESC, u.name ASC
    ");
    if ($stu_q) {
        while ($row = mysqli_fetch_assoc($stu_q)) {
            $row['has_face'] = intval($row['has_face']) > 0;
            if ($row['has_face']) $registered_face_count++;
            $students[] = $row;
        }
    } else {
        $db_load_error = "Could not load students/facial_embedding tables from database '{$selected_db}': " . mysqli_error($conn);
    }

    // Check existing uploaded videos
    $shared_root = is_dir('/app/shared') ? '/app/shared' : (__DIR__ . '/../shared');
    $video_dir = $shared_root . '/accuracy_tests/videos';
    $uploaded_videos = [];
    if (is_dir($video_dir)) {
        foreach (scandir($video_dir) as $f) {
            if ($f !== '.' && $f !== '..' && preg_match('/\.mp4$/i', $f)) {
                $full = $video_dir . '/' . $f;
                if (is_file($full)) {
                    $uploaded_videos[] = [
                        'filename' => $f,
                        'size_mb' => round(filesize($full) / (1024 * 1024), 2),
                        'modified' => date('Y-m-d H:i', filemtime($full)),
                        'mtime' => filemtime($full)
                    ];
                }
            }
        }
        usort($uploaded_videos, function($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Face Recognition Accuracy Testing</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/psm/psm.css">
    <script src="js/sidebar.js"></script>
    <style>
        .acc-grid {
            display: grid;
            grid-template-columns: minmax(340px, 420px) minmax(0, 1fr);
            gap: 1.5rem;
            align-items: start;
        }
        @media (max-width: 1100px) {
            .acc-grid { grid-template-columns: 1fr; }
        }
        .acc-card {
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-radius: 0.9rem;
            padding: 1.25rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .acc-card__title {
            font-size: 0.98rem;
            font-weight: 700;
            color: var(--psm-text);
            margin: 0 0 1rem 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
        }
        .acc-section-label {
            display: block;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--psm-text-muted);
            margin-bottom: 0.4rem;
        }
        .acc-field { margin-bottom: 1rem; }
        .acc-input, .acc-select {
            width: 100%;
            padding: 0.55rem 0.75rem;
            border: 1px solid var(--psm-border-strong);
            border-radius: 0.55rem;
            background: var(--psm-surface);
            color: var(--psm-text);
            font-size: 0.88rem;
            font-family: inherit;
        }
        .acc-input:focus, .acc-select:focus {
            outline: none;
            border-color: var(--psm-primary);
            box-shadow: 0 0 0 3px var(--psm-primary-soft);
        }

        /* Source Segmented Toggle */
        .seg-tabs {
            display: grid;
            grid-template-columns: 1fr 1fr;
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            border-radius: 0.65rem;
            padding: 0.22rem;
            gap: 0.22rem;
            margin-bottom: 0.85rem;
        }
        .seg-tab {
            border: none;
            background: transparent;
            color: var(--psm-text-muted);
            font-weight: 600;
            font-size: 0.84rem;
            padding: 0.5rem 0.75rem;
            border-radius: 0.48rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            transition: all 0.15s;
        }
        .seg-tab.active {
            background: var(--psm-surface);
            color: var(--psm-primary);
            box-shadow: 0 1px 2px rgba(0,0,0,0.08);
        }

        /* Student Multi-Selector */
        .stu-picker-box {
            border: 1px solid var(--psm-border-strong);
            border-radius: 0.6rem;
            background: var(--psm-surface);
            overflow: hidden;
        }
        .stu-picker-search {
            width: 100%;
            border: none;
            border-bottom: 1px solid var(--psm-border);
            padding: 0.5rem 0.75rem;
            background: var(--psm-surface-2);
            color: var(--psm-text);
            font-size: 0.85rem;
        }
        .stu-picker-search:focus { outline: none; }
        .stu-picker-list {
            max-height: 175px;
            overflow-y: auto;
        }
        .stu-picker-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding: 0.45rem 0.75rem;
            border-bottom: 1px solid var(--psm-surface-3);
            cursor: pointer;
            font-size: 0.83rem;
            transition: background 0.12s;
        }
        .stu-picker-row:hover { background: var(--psm-surface-2); }
        .stu-picker-row.selected { background: var(--psm-primary-soft); }
        .stu-picker-row input[type="checkbox"] { accent-color: var(--psm-primary); }
        .selected-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            margin-top: 0.5rem;
        }
        .target-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.22rem 0.6rem;
            border-radius: 9999px;
            background: var(--psm-primary-soft);
            color: var(--psm-primary);
            border: 1px solid var(--psm-primary-ring);
            font-size: 0.76rem;
            font-weight: 600;
        }
        .target-chip button {
            border: none;
            background: transparent;
            color: inherit;
            cursor: pointer;
            font-weight: 700;
            padding: 0 2px;
            line-height: 1;
        }

        /* Sliders */
        .param-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 0.75rem;
        }
        .param-item label {
            display: flex;
            justify-content: space-between;
            font-size: 0.76rem;
            font-weight: 600;
            color: var(--psm-text-muted);
            margin-bottom: 0.25rem;
        }
        .param-item label strong { color: var(--psm-primary); }
        .param-item input[type="range"] {
            width: 100%;
            accent-color: var(--psm-primary);
        }

        /* Video Stream Stage */
        .video-stage {
            position: relative;
            background: #0f172a;
            border-radius: 0.75rem;
            overflow: hidden;
            aspect-ratio: 16 / 9;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid var(--psm-border);
        }
        .video-stage img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            display: none;
        }
        .video-stage__placeholder {
            text-align: center;
            color: #94a3b8;
            padding: 1.5rem;
        }
        .video-legend {
            display: flex;
            flex-wrap: wrap;
            gap: 0.75rem;
            margin-top: 0.65rem;
            font-size: 0.76rem;
            color: var(--psm-text-muted);
        }
        .legend-dot {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            margin-right: 0.3rem;
        }

        /* Progress Bar */
        .progress-track {
            width: 100%;
            height: 8px;
            border-radius: 9999px;
            background: var(--psm-surface-3);
            overflow: hidden;
            margin-top: 0.6rem;
        }
        .progress-fill {
            height: 100%;
            width: 0%;
            background: var(--psm-primary);
            transition: width 0.25s ease;
        }

        /* KPI Cards */
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.75rem;
            margin-top: 1rem;
        }
        @media (max-width: 720px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
        }
        .kpi-box {
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            border-radius: 0.7rem;
            padding: 0.8rem 0.9rem;
        }
        .kpi-box--highlight {
            background: var(--psm-primary-soft);
            border-color: var(--psm-primary-ring);
        }
        .kpi-box__label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--psm-text-muted);
        }
        .kpi-box__value {
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--psm-text);
            margin-top: 0.2rem;
            line-height: 1.15;
        }
        .kpi-box--highlight .kpi-box__value { color: var(--psm-primary); }
        .kpi-box__sub {
            font-size: 0.74rem;
            color: var(--psm-text-muted);
            margin-top: 0.2rem;
        }

        /* Confusion Matrix Pills */
        .cm-strip {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 0.55rem;
            margin-top: 0.75rem;
        }
        @media (max-width: 720px) {
            .cm-strip { grid-template-columns: repeat(2, 1fr); }
        }
        .cm-pill {
            padding: 0.55rem 0.7rem;
            border-radius: 0.6rem;
            border: 1px solid var(--psm-border);
            background: var(--psm-surface);
            display: flex;
            flex-direction: column;
            gap: 0.12rem;
        }
        .cm-pill__k { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: var(--psm-text-muted); }
        .cm-pill__v { font-size: 1.15rem; font-weight: 800; }
        .cm-tp { border-left: 3px solid #10b981; } .cm-tp .cm-pill__v { color: #059669; }
        .cm-fp { border-left: 3px solid #ef4444; } .cm-fp .cm-pill__v { color: #dc2626; }
        .cm-fn { border-left: 3px solid #f59e0b; } .cm-fn .cm-pill__v { color: #d97706; }
        .cm-tn { border-left: 3px solid #3b82f6; } .cm-tn .cm-pill__v { color: #2563eb; }
        .cm-fl { border-left: 3px solid #64748b; } .cm-fl .cm-pill__v { color: var(--psm-text-muted); }

        /* Outcome Badges */
        .out-badge {
            display: inline-block;
            padding: 0.14rem 0.5rem;
            border-radius: 9999px;
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.03em;
        }
        .out-TP { background: #dcfce7; color: #166534; }
        .out-FP { background: #fee2e2; color: #991b1b; }
        .out-FN { background: #fef3c7; color: #92400e; }
        .out-TN { background: #dbeafe; color: #1e40af; }
        .out-FILTERED { background: var(--psm-surface-3); color: var(--psm-text-muted); }

        /* Action Buttons */
        .btn-row {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .acc-btn {
            border: 1px solid var(--psm-border-strong);
            background: var(--psm-surface);
            color: var(--psm-text);
            padding: 0.55rem 1rem;
            border-radius: 0.55rem;
            font-weight: 600;
            font-size: 0.85rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            transition: all 0.15s;
            text-decoration: none;
        }
        .acc-btn:hover:not(:disabled) { background: var(--psm-surface-2); }
        .acc-btn:disabled { opacity: 0.45; cursor: not-allowed; }
        .acc-btn--primary { background: var(--psm-primary); color: #fff; border-color: var(--psm-primary); }
        .acc-btn--primary:hover:not(:disabled) { background: var(--psm-primary-hover); }
        .acc-btn--danger { background: var(--psm-danger-soft); color: var(--psm-danger); border-color: var(--psm-danger-border); }
        .acc-btn--success { background: #10b981; color: #fff; border-color: #10b981; }
        .acc-btn--success:hover:not(:disabled) { background: #059669; }

        /* Mini Tabs */
        .sub-tabs {
            display: flex;
            gap: 0.4rem;
            border-bottom: 1px solid var(--psm-border);
            margin-top: 1.1rem;
            margin-bottom: 0.75rem;
        }
        .sub-tab {
            border: none;
            background: transparent;
            color: var(--psm-text-muted);
            font-weight: 600;
            font-size: 0.83rem;
            padding: 0.45rem 0.85rem;
            border-bottom: 2px solid transparent;
            cursor: pointer;
        }
        .sub-tab.active {
            color: var(--psm-primary);
            border-bottom-color: var(--psm-primary);
        }

        .compact-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.82rem;
        }
        .compact-table th {
            text-align: left;
            padding: 0.5rem 0.65rem;
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--psm-text-muted);
            background: var(--psm-surface-2);
            border-bottom: 1px solid var(--psm-border);
            white-space: nowrap;
        }
        .compact-table td {
            padding: 0.52rem 0.65rem;
            border-bottom: 1px solid var(--psm-surface-3);
            color: var(--psm-text);
            vertical-align: middle;
        }
        .compact-table tbody tr:hover { background: var(--psm-surface-2); }

        .agg-strip {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.75rem;
            margin-bottom: 1rem;
        }
        @media (max-width: 720px) {
            .agg-strip { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php
            $page_title = "Face Recognition Accuracy Testing";
            include "topbar.php";
        ?>

        <main class="content-area">
            <!-- Header Bar -->
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1.25rem;">
                <div>
                    <h1 style="margin: 0; font-size: 1.35rem; font-weight: 800; color: var(--psm-text);">Face Recognition Accuracy Lab</h1>
                    <p style="margin: 0.25rem 0 0 0; font-size: 0.88rem; color: var(--psm-text-muted);">
                        Run repeatable accuracy benchmarks using live IP cameras or recorded <code>.mp4</code> videos, tune thresholds, and export trial metrics.
                    </p>
                </div>
                <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <span class="psm-badge psm-badge--brand">Active DB: <strong><?= htmlspecialchars($dbname) ?></strong></span>
                    <span class="psm-badge psm-badge--subtle">Registered Faces: <strong><?= $registered_face_count ?></strong> / <?= count($students) ?> students</span>
                </div>
            </div>

            <div id="alertBanner" style="display:none; margin-bottom: 1rem; padding: 0.75rem 1rem; border-radius: 0.6rem; font-size: 0.86rem; font-weight: 600;"></div>

            <!-- Main 2-Column Workspace -->
            <div class="acc-grid">
                <!-- LEFT: CONFIGURATION PANEL -->
                <div class="acc-card">
                    <div class="acc-card__title">
                        <span>1. Test Configuration</span>
                        <button type="button" class="acc-btn" style="padding: 0.28rem 0.65rem; font-size: 0.76rem;" onclick="resetDefaults()">Reset Defaults</button>
                    </div>

                    <!-- Database Selector (Internal Developer Testing: e.g. psm_db vs test) -->
                    <div class="acc-field">
                        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.35rem;">
                            <label class="acc-section-label" for="dbSelect" style="margin: 0;">Face Embedding Database</label>
                            <span style="font-size: 0.74rem; font-weight: 600; color: var(--psm-primary);">
                                <?= $registered_face_count ?> registered face<?= $registered_face_count === 1 ? '' : 's' ?>
                            </span>
                        </div>
                        <select id="dbSelect" class="acc-select" onchange="window.location.href='face-accuracy-test.php?db=' + encodeURIComponent(this.value)">
                            <?php foreach ($available_dbs as $db_opt): ?>
                                <option value="<?= htmlspecialchars($db_opt) ?>" <?= $db_opt === $selected_db ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($db_opt) ?><?= $db_opt === $dbname ? ' (Primary / Active)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($db_load_error !== ''): ?>
                            <div style="margin-top: 0.4rem; padding: 0.45rem 0.65rem; border-radius: 0.45rem; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: 0.76rem;">
                                <?= htmlspecialchars($db_load_error) ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Trial Label & Notes -->
                    <div class="acc-field" style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.6rem;">
                        <div>
                            <label class="acc-section-label" for="trialLabel">Trial Name</label>
                            <input type="text" id="trialLabel" class="acc-input" value="Trial #1" placeholder="e.g. Trial 1 - Front">
                        </div>
                        <div>
                            <label class="acc-section-label" for="trialNotes">Condition / Notes</label>
                            <input type="text" id="trialNotes" class="acc-input" placeholder="e.g. Good lighting, 2m">
                        </div>
                    </div>

                    <!-- Video Source Selector -->
                    <div class="acc-field">
                        <label class="acc-section-label">Video Source</label>
                        <div class="seg-tabs">
                            <button type="button" class="seg-tab active" id="srcTabCamera" onclick="setSourceType('camera')">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><rect x="3" y="7" width="12" height="10" rx="2" stroke-width="2"/><path d="m15 11 5-3v8l-5-3" stroke-width="2" stroke-linejoin="round"/></svg>
                                Live Camera
                            </button>
                            <button type="button" class="seg-tab" id="srcTabVideo" onclick="setSourceType('video')">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="16" height="16"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 4v16M17 4v16M3 8h4m10 0h4M3 12h18M3 16h4m10 0h4M4 20h16a1 1 0 001-1V5a1 1 0 00-1-1H4a1 1 0 00-1 1v14a1 1 0 001 1z"/></svg>
                                MP4 Video
                            </button>
                        </div>

                        <!-- Camera Panel -->
                        <div id="cameraSourcePanel">
                            <select id="cameraSelect" class="acc-select">
                                <?php if (empty($cameras)): ?>
                                    <option value="">-- No cameras configured in DB --</option>
                                <?php else: ?>
                                    <?php foreach ($cameras as $cam):
                                        $hall_txt = $cam['location'] ?: 'Unassigned Hall';
                                        $type_txt = ucfirst($cam['type'] ?: 'attendance');
                                        $st_txt = $cam['operational_status'] ?: 'Unknown';
                                    ?>
                                        <option value="<?= intval($cam['camera_id']) ?>">
                                            Camera #<?= intval($cam['camera_id']) ?> — <?= htmlspecialchars($hall_txt) ?> (<?= htmlspecialchars($type_txt) ?> | <?= htmlspecialchars($st_txt) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <div style="margin-top: 0.6rem; display: flex; align-items: center; justify-content: space-between; gap: 0.5rem;">
                                <label for="durationSelect" style="font-size: 0.8rem; color: var(--psm-text-muted); font-weight: 600;">Auto-Stop Timer:</label>
                                <select id="durationSelect" class="acc-select" style="width: 165px; padding: 0.35rem 0.55rem; font-size: 0.82rem;">
                                    <option value="0">Manual Stop</option>
                                    <option value="15">15 seconds</option>
                                    <option value="30" selected>30 seconds</option>
                                    <option value="60">60 seconds</option>
                                    <option value="120">2 minutes</option>
                                </select>
                            </div>
                        </div>

                        <!-- MP4 Video Panel -->
                        <div id="videoSourcePanel" style="display: none;">
                            <div style="display: flex; gap: 0.45rem; align-items: center; margin-bottom: 0.6rem;">
                                <input type="file" id="mp4UploadInput" accept=".mp4,video/mp4" class="acc-input" style="padding: 0.38rem; font-size: 0.8rem;">
                                <button type="button" class="acc-btn acc-btn--primary" id="btnUploadMp4" onclick="uploadMp4Video()" style="white-space: nowrap; padding: 0.48rem 0.85rem;">Upload</button>
                            </div>
                            <div style="display: flex; gap: 0.45rem; align-items: center;">
                                <select id="videoSelect" class="acc-select">
                                    <?php if (empty($uploaded_videos)): ?>
                                        <option value="">-- Upload an .mp4 video first --</option>
                                    <?php else: ?>
                                        <?php foreach ($uploaded_videos as $v): ?>
                                            <option value="<?= htmlspecialchars($v['filename']) ?>">
                                                <?= htmlspecialchars($v['filename']) ?> (<?= $v['size_mb'] ?> MB)
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                                <button type="button" class="acc-btn acc-btn--danger" onclick="deleteSelectedVideo()" title="Delete selected video" style="padding: 0.48rem 0.65rem;">
                                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="15" height="15"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                </button>
                            </div>
                            <label style="display: flex; align-items: center; gap: 0.45rem; margin-top: 0.55rem; font-size: 0.8rem; color: var(--psm-text-muted); cursor: pointer;">
                                <input type="checkbox" id="chkRealtimePlayback" checked style="accent-color: var(--psm-primary);">
                                Play video at real-time speed (uncheck for fastest batch processing)
                            </label>
                        </div>
                    </div>

                    <!-- Ground Truth Student Selection -->
                    <div class="acc-field">
                        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.4rem;">
                            <label class="acc-section-label" style="margin: 0;">Ground Truth Student(s)</label>
                            <label style="display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.78rem; font-weight: 600; color: var(--psm-primary); cursor: pointer;" title="Test False Acceptance Rate using an unregistered person">
                                <input type="checkbox" id="chkImpostorMode" onchange="toggleImpostorMode()" style="accent-color: var(--psm-primary);">
                                Impostor / Unauthorized Mode
                            </label>
                        </div>

                        <div id="impostorNotice" style="display: none; padding: 0.65rem 0.8rem; border-radius: 0.55rem; background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; font-size: 0.8rem;">
                            <strong>Impostor / FAR Mode Active:</strong> Expects the person in the video to be rejected as <strong>Unknown</strong> (True Negative). Any match to a registered student is counted as a <strong>False Positive</strong>.
                        </div>

                        <div id="studentPickerWrap">
                            <div style="display: flex; align-items: center; gap: 0.4rem; margin-bottom: 0.45rem; flex-wrap: wrap;">
                                <button type="button" class="acc-btn" style="padding: 0.24rem 0.6rem; font-size: 0.74rem;" onclick="selectAllStudents(false)">Select All</button>
                                <button type="button" class="acc-btn" style="padding: 0.24rem 0.6rem; font-size: 0.74rem;" onclick="selectAllStudents(true)">Select Face OK Only</button>
                                <button type="button" class="acc-btn" style="padding: 0.24rem 0.6rem; font-size: 0.74rem;" onclick="clearAllStudents()">Clear</button>
                            </div>
                            <div class="stu-picker-box">
                                <input type="text" id="studentSearchInput" class="stu-picker-search" placeholder="Search student by name or matric ID..." oninput="filterStudentList()">
                                <div class="stu-picker-list" id="studentPickerList">
                                    <?php foreach ($students as $stu): ?>
                                        <label class="stu-picker-row" data-search="<?= htmlspecialchars(strtolower($stu['matric_id'] . ' ' . $stu['name'])) ?>" data-has-face="<?= $stu['has_face'] ? '1' : '0' ?>">
                                            <span style="display: flex; align-items: center; gap: 0.5rem; min-width: 0;">
                                                <input type="checkbox" class="stu-target-cb" value="<?= htmlspecialchars($stu['matric_id']) ?>" data-name="<?= htmlspecialchars($stu['name']) ?>" data-has-face="<?= $stu['has_face'] ? '1' : '0' ?>" onchange="syncSelectedStudents()">
                                                <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                                    <strong><?= htmlspecialchars($stu['matric_id']) ?></strong> — <?= htmlspecialchars($stu['name']) ?>
                                                </span>
                                            </span>
                                            <?php if ($stu['has_face']): ?>
                                                <span style="font-size: 0.68rem; font-weight: 700; padding: 1px 6px; border-radius: 9999px; background: #dcfce7; color: #166534; flex-shrink: 0;">Face OK</span>
                                            <?php else: ?>
                                                <span style="font-size: 0.68rem; font-weight: 700; padding: 1px 6px; border-radius: 9999px; background: #fef3c7; color: #92400e; flex-shrink: 0;">No Face</span>
                                            <?php endif; ?>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="selected-chips" id="selectedStudentChips"></div>
                        </div>
                    </div>

                    <!-- AI Threshold Parameters -->
                    <div class="acc-field" style="padding-top: 0.75rem; border-top: 1px dashed var(--psm-border);">
                        <label class="acc-section-label">AI Parameters (Tunable for Experiments)</label>
                        <div class="param-grid">
                            <div class="param-item">
                                <label>Distance Threshold <strong id="valDist">0.55</strong></label>
                                <input type="range" id="rngDist" min="0.20" max="0.75" step="0.01" value="0.55" oninput="document.getElementById('valDist').textContent=parseFloat(this.value).toFixed(2)">
                            </div>
                            <div class="param-item">
                                <label>Detector Conf <strong id="valDet">0.55</strong></label>
                                <input type="range" id="rngDet" min="0.30" max="0.90" step="0.01" value="0.55" oninput="document.getElementById('valDet').textContent=parseFloat(this.value).toFixed(2)">
                            </div>
                            <div class="param-item">
                                <label>Min Sharpness <strong id="valSharp">15</strong></label>
                                <input type="range" id="rngSharp" min="0" max="100" step="5" value="15" oninput="document.getElementById('valSharp').textContent=this.value">
                            </div>
                            <div class="param-item">
                                <label>Frame Stride <strong id="valStride">3</strong></label>
                                <input type="range" id="rngStride" min="1" max="10" step="1" value="3" oninput="document.getElementById('valStride').textContent=this.value">
                            </div>
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 0.4rem; margin-top: 0.65rem;">
                            <label style="display: flex; align-items: center; gap: 0.45rem; font-size: 0.8rem; color: var(--psm-text); cursor: pointer;">
                                <input type="checkbox" id="chkGeomFilter" checked style="accent-color: var(--psm-primary);">
                                Enable 5-Point Face Geometry &amp; Edge Filter
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.45rem; font-size: 0.8rem; color: var(--psm-text); cursor: pointer;">
                                <input type="checkbox" id="chkAutoSave" checked style="accent-color: var(--psm-primary);">
                                Auto-save trial to history when test finishes
                            </label>
                        </div>
                    </div>

                    <!-- Run Controls -->
                    <div class="btn-row" style="margin-top: 1rem;">
                        <button type="button" class="acc-btn acc-btn--primary" id="btnStartTest" onclick="startAccuracyTest()" style="flex: 1;">
                            <svg fill="currentColor" viewBox="0 0 20 20" width="16" height="16"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"/></svg>
                            Start Test
                        </button>
                        <button type="button" class="acc-btn" id="btnPauseTest" onclick="pauseAccuracyTest()" disabled>Pause</button>
                        <button type="button" class="acc-btn acc-btn--danger" id="btnStopTest" onclick="stopAccuracyTest()" disabled>Stop</button>
                    </div>
                    <div class="btn-row" style="margin-top: 0.5rem;">
                        <button type="button" class="acc-btn acc-btn--success" id="btnSaveTrial" onclick="saveCurrentTrial(false)" disabled style="flex: 1;">
                            Save Trial to History
                        </button>
                    </div>
                </div>

                <!-- RIGHT: LIVE PREVIEW & REAL-TIME METRICS -->
                <div class="acc-card">
                    <div class="acc-card__title">
                        <span>2. Live Recognition Stream &amp; Metrics</span>
                        <span id="runStatusBadge" class="psm-badge psm-badge--subtle">IDLE</span>
                    </div>

                    <div class="video-stage">
                        <img id="liveTestStream" alt="Accuracy Test Stream">
                        <div class="video-stage__placeholder" id="streamPlaceholder">
                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="44" height="44" style="opacity: 0.5; margin-bottom: 0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                            <div style="font-weight: 600; color: #e2e8f0; margin-bottom: 0.25rem;">Ready to Benchmark</div>
                            <div style="font-size: 0.82rem;">Select a camera or MP4 video, choose target student(s), and click <strong>Start Test</strong>.</div>
                        </div>
                    </div>

                    <div class="progress-track">
                        <div class="progress-fill" id="progressFill"></div>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 0.35rem; font-size: 0.78rem; color: var(--psm-text-muted);">
                        <span id="progressText">Frames processed: 0 | Elapsed: 0.0s</span>
                        <span id="embeddingsMeta">Embeddings loaded: -</span>
                    </div>

                    <div class="video-legend">
                        <span><i class="legend-dot" style="background:#10b981;"></i>TP (Correct Target)</span>
                        <span><i class="legend-dot" style="background:#ef4444;"></i>FP (Wrong Student / Impostor Accepted)</span>
                        <span><i class="legend-dot" style="background:#f59e0b;"></i>FN (Missed / Unknown)</span>
                        <span><i class="legend-dot" style="background:#3b82f6;"></i>TN (Impostor Rejected)</span>
                        <span><i class="legend-dot" style="background:#94a3b8;"></i>Filtered (Blurry/Edge/Pose)</span>
                    </div>

                    <!-- Primary KPIs -->
                    <div class="kpi-grid">
                        <div class="kpi-box kpi-box--highlight">
                            <div class="kpi-box__label">Accuracy</div>
                            <div class="kpi-box__value" id="kpiAccuracy">0.0%</div>
                            <div class="kpi-box__sub" id="kpiEvalSub">0 evaluated faces</div>
                        </div>
                        <div class="kpi-box">
                            <div class="kpi-box__label">Precision / Recall</div>
                            <div class="kpi-box__value" id="kpiPrecRec">0% / 0%</div>
                            <div class="kpi-box__sub" id="kpiF1">F1-Score: 0.0%</div>
                        </div>
                        <div class="kpi-box">
                            <div class="kpi-box__label">FAR / FRR</div>
                            <div class="kpi-box__value" id="kpiFarFrr">0% / 0%</div>
                            <div class="kpi-box__sub">False Accept / Reject</div>
                        </div>
                        <div class="kpi-box">
                            <div class="kpi-box__label">Avg Distance</div>
                            <div class="kpi-box__value" id="kpiAvgDist">-</div>
                            <div class="kpi-box__sub" id="kpiLatency">Latency: 0 ms | Sharp: -</div>
                        </div>
                    </div>

                    <!-- Confusion Counts -->
                    <div class="cm-strip">
                        <div class="cm-pill cm-tp"><span class="cm-pill__k">True Positive</span><span class="cm-pill__v" id="cntTP">0</span></div>
                        <div class="cm-pill cm-fp"><span class="cm-pill__k">False Positive</span><span class="cm-pill__v" id="cntFP">0</span></div>
                        <div class="cm-pill cm-fn"><span class="cm-pill__k">False Negative</span><span class="cm-pill__v" id="cntFN">0</span></div>
                        <div class="cm-pill cm-tn"><span class="cm-pill__k">True Negative</span><span class="cm-pill__v" id="cntTN">0</span></div>
                        <div class="cm-pill cm-fl"><span class="cm-pill__k">Filtered</span><span class="cm-pill__v" id="cntFiltered">0</span></div>
                    </div>
                    <div id="filteredReasonsBar" style="margin-top: 0.45rem; font-size: 0.76rem; color: var(--psm-text-muted); display: none;"></div>

                    <!-- Live Details Sub-Tabs -->
                    <div class="sub-tabs">
                        <button type="button" class="sub-tab active" onclick="switchLiveSubTab('breakdown', this)">Predicted Identities</button>
                        <button type="button" class="sub-tab" onclick="switchLiveSubTab('events', this)">Recent Frame Log</button>
                    </div>

                    <div id="subTabBreakdown" style="max-height: 230px; overflow-y: auto;">
                        <table class="compact-table">
                            <thead>
                                <tr>
                                    <th>Predicted Identity</th>
                                    <th>Outcome</th>
                                    <th>Detections</th>
                                    <th>Avg Distance</th>
                                </tr>
                            </thead>
                            <tbody id="breakdownBody">
                                <tr><td colspan="4" style="text-align:center; color:var(--psm-text-muted); padding: 1.25rem;">No evaluated detections yet.</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <div id="subTabEvents" style="display: none; max-height: 230px; overflow-y: auto;">
                        <table class="compact-table">
                            <thead>
                                <tr>
                                    <th>Frame</th>
                                    <th>Time</th>
                                    <th>Predicted</th>
                                    <th>Outcome</th>
                                    <th>Dist / Sim</th>
                                    <th>Conf / Sharp</th>
                                </tr>
                            </thead>
                            <tbody id="eventsBody">
                                <tr><td colspan="6" style="text-align:center; color:var(--psm-text-muted); padding: 1.25rem;">No events logged yet.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- BOTTOM: REPEATED TRIAL HISTORY & COMPARISON -->
            <div class="acc-card" style="margin-top: 1.5rem;">
                <div class="acc-card__title" style="flex-wrap: wrap;">
                    <span>3. Repeated Trial History &amp; Benchmark Comparison</span>
                    <div class="btn-row">
                        <a href="api/api-face-accuracy-test.php?action=export_csv" class="acc-btn acc-btn--primary" style="padding: 0.42rem 0.85rem; font-size: 0.8rem;">
                            Export CSV
                        </a>
                        <button type="button" class="acc-btn acc-btn--danger" onclick="clearAllTrials()" style="padding: 0.42rem 0.85rem; font-size: 0.8rem;">
                            Clear History
                        </button>
                    </div>
                </div>

                <div class="agg-strip">
                    <div class="kpi-box">
                        <div class="kpi-box__label">Saved Trials</div>
                        <div class="kpi-box__value" id="aggCount">0</div>
                    </div>
                    <div class="kpi-box kpi-box--highlight">
                        <div class="kpi-box__label">Mean Accuracy</div>
                        <div class="kpi-box__value" id="aggMeanAcc">-</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-box__label">Best / Worst Trial</div>
                        <div class="kpi-box__value" id="aggBestWorst" style="font-size: 1.15rem;">-</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-box__label">Total Faces Evaluated</div>
                        <div class="kpi-box__value" id="aggTotalEval">0</div>
                    </div>
                </div>

                <div style="overflow-x: auto;">
                    <table class="compact-table">
                        <thead>
                            <tr>
                                <th>Trial</th>
                                <th>Source</th>
                                <th>Ground Truth</th>
                                <th>Thresholds</th>
                                <th>Eval</th>
                                <th>TP / FP / FN / TN</th>
                                <th>Accuracy</th>
                                <th>Prec / Rec / F1</th>
                                <th>Avg Dist</th>
                                <th>Latency</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="historyTableBody">
                            <tr><td colspan="11" style="text-align:center; color:var(--psm-text-muted); padding: 1.5rem;">Loading saved trials...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>

    <script>
        const API_URL = 'api/api-face-accuracy-test.php';
        let currentSourceType = 'camera';
        let currentTestId = null;
        let pollTimer = null;
        let lastSnapshot = null;
        let lastRunMeta = null;
        let currentTrialSaved = false;
        let savedTrialsCache = [];

        function showBanner(msg, type = 'info') {
            const el = document.getElementById('alertBanner');
            el.style.display = 'block';
            if (type === 'error') {
                el.style.background = 'var(--psm-danger-soft)';
                el.style.color = 'var(--psm-danger)';
                el.style.border = '1px solid var(--psm-danger-border)';
            } else if (type === 'success') {
                el.style.background = 'var(--psm-success-soft)';
                el.style.color = 'var(--psm-success-text)';
                el.style.border = '1px solid var(--psm-success-border)';
            } else {
                el.style.background = 'var(--psm-primary-soft)';
                el.style.color = 'var(--psm-primary)';
                el.style.border = '1px solid var(--psm-primary-ring)';
            }
            el.textContent = msg;
        }

        function hideBanner() {
            document.getElementById('alertBanner').style.display = 'none';
        }

        function setSourceType(type) {
            currentSourceType = type;
            document.getElementById('srcTabCamera').classList.toggle('active', type === 'camera');
            document.getElementById('srcTabVideo').classList.toggle('active', type === 'video');
            document.getElementById('cameraSourcePanel').style.display = type === 'camera' ? 'block' : 'none';
            document.getElementById('videoSourcePanel').style.display = type === 'video' ? 'block' : 'none';
        }

        function toggleImpostorMode() {
            const isImp = document.getElementById('chkImpostorMode').checked;
            document.getElementById('impostorNotice').style.display = isImp ? 'block' : 'none';
            document.getElementById('studentPickerWrap').style.display = isImp ? 'none' : 'block';
        }

        function filterStudentList() {
            const q = document.getElementById('studentSearchInput').value.trim().toLowerCase();
            document.querySelectorAll('#studentPickerList .stu-picker-row').forEach(row => {
                row.style.display = row.dataset.search.includes(q) ? 'flex' : 'none';
            });
        }

        function getSelectedStudents() {
            const list = [];
            document.querySelectorAll('.stu-target-cb:checked').forEach(cb => {
                list.push({ matric: cb.value, name: cb.dataset.name });
            });
            return list;
        }

        function selectAllStudents(faceOnly = false) {
            document.querySelectorAll('#studentPickerList .stu-picker-row').forEach(row => {
                if (row.style.display === 'none') return;
                const cb = row.querySelector('.stu-target-cb');
                if (!cb) return;
                if (faceOnly) {
                    cb.checked = (cb.dataset.hasFace === '1');
                } else {
                    cb.checked = true;
                }
            });
            syncSelectedStudents();
        }

        function clearAllStudents() {
            document.querySelectorAll('.stu-target-cb').forEach(cb => { cb.checked = false; });
            syncSelectedStudents();
        }

        function syncSelectedStudents() {
            const chipsEl = document.getElementById('selectedStudentChips');
            chipsEl.innerHTML = '';
            document.querySelectorAll('.stu-target-cb').forEach(cb => {
                cb.closest('.stu-picker-row').classList.toggle('selected', cb.checked);
            });
            const sel = getSelectedStudents();
            const maxVisibleChips = 8;
            sel.slice(0, maxVisibleChips).forEach(s => {
                const span = document.createElement('span');
                span.className = 'target-chip';
                span.innerHTML = `<span>${escapeHtml(s.matric)} — ${escapeHtml(s.name)}</span><button type="button" title="Remove">&times;</button>`;
                span.querySelector('button').onclick = () => {
                    const cb = document.querySelector(`.stu-target-cb[value="${CSS.escape(s.matric)}"]`);
                    if (cb) { cb.checked = false; syncSelectedStudents(); }
                };
                chipsEl.appendChild(span);
            });
            if (sel.length > maxVisibleChips) {
                const more = document.createElement('span');
                more.className = 'target-chip';
                more.style.background = 'var(--psm-surface-2)';
                more.style.color = 'var(--psm-text)';
                more.style.borderColor = 'var(--psm-border-strong)';
                more.textContent = `+${sel.length - maxVisibleChips} more (${sel.length} selected)`;
                chipsEl.appendChild(more);
            }
        }

        function resetDefaults() {
            document.getElementById('rngDist').value = '0.55';
            document.getElementById('valDist').textContent = '0.55';
            document.getElementById('rngDet').value = '0.55';
            document.getElementById('valDet').textContent = '0.55';
            document.getElementById('rngSharp').value = '15';
            document.getElementById('valSharp').textContent = '15';
            document.getElementById('rngStride').value = '3';
            document.getElementById('valStride').textContent = '3';
            document.getElementById('chkGeomFilter').checked = true;
        }

        function switchLiveSubTab(tab, btn) {
            document.querySelectorAll('.sub-tab').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById('subTabBreakdown').style.display = tab === 'breakdown' ? 'block' : 'none';
            document.getElementById('subTabEvents').style.display = tab === 'events' ? 'block' : 'none';
        }

        async function uploadMp4Video() {
            const inp = document.getElementById('mp4UploadInput');
            if (!inp.files || !inp.files[0]) {
                showBanner('Please choose an .mp4 file to upload.', 'error');
                return;
            }
            const btn = document.getElementById('btnUploadMp4');
            btn.disabled = true;
            btn.textContent = 'Uploading...';
            hideBanner();
            try {
                const fd = new FormData();
                fd.append('action', 'upload_video');
                fd.append('video_file', inp.files[0]);
                const res = await fetch(`${API_URL}?action=upload_video`, { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.ok) {
                    showBanner(data.error || 'Upload failed.', 'error');
                } else {
                    refreshVideoDropdown(data.videos || [], data.filename);
                    inp.value = '';
                    showBanner(`Uploaded "${data.filename}" successfully.`, 'success');
                }
            } catch (e) {
                showBanner('Upload error: ' + e.message, 'error');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Upload';
            }
        }

        function refreshVideoDropdown(videos, selectFilename = null) {
            const sel = document.getElementById('videoSelect');
            sel.innerHTML = '';
            if (!videos.length) {
                sel.innerHTML = '<option value="">-- Upload an .mp4 video first --</option>';
                return;
            }
            videos.forEach(v => {
                const opt = document.createElement('option');
                opt.value = v.filename;
                opt.textContent = `${v.filename} (${v.size_mb} MB)`;
                if (selectFilename && v.filename === selectFilename) opt.selected = true;
                sel.appendChild(opt);
            });
        }

        async function deleteSelectedVideo() {
            const sel = document.getElementById('videoSelect');
            const fname = sel.value;
            if (!fname) return;
            if (!confirm(`Delete uploaded test video "${fname}"?`)) return;
            const res = await fetch(`${API_URL}?action=delete_video`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ filename: fname })
            });
            const data = await res.json();
            if (data.ok) {
                refreshVideoDropdown(data.videos || []);
                showBanner(`Deleted video "${fname}".`, 'info');
            }
        }

        async function startAccuracyTest() {
            hideBanner();
            const isImpostor = document.getElementById('chkImpostorMode').checked;
            const selected = getSelectedStudents();
            if (!isImpostor && selected.length === 0) {
                showBanner('Please select at least one target student (or enable Impostor Mode).', 'error');
                return;
            }

            const camSel = document.getElementById('cameraSelect');
            const vidSel = document.getElementById('videoSelect');
            if (currentSourceType === 'camera' && !camSel.value) {
                showBanner('Please select a camera.', 'error');
                return;
            }
            if (currentSourceType === 'video' && !vidSel.value) {
                showBanner('Please upload or select an .mp4 video file.', 'error');
                return;
            }

            const selectedDbEl = document.getElementById('dbSelect');
            const selectedDbName = selectedDbEl ? selectedDbEl.value : '<?= htmlspecialchars($selected_db, ENT_QUOTES) ?>';

            const payload = {
                source_type: currentSourceType,
                db_name: selectedDbName,
                camera_id: currentSourceType === 'camera' ? parseInt(camSel.value, 10) : 0,
                video_file: currentSourceType === 'video' ? vidSel.value : '',
                impostor_mode: isImpostor,
                target_matrics: selected.map(s => s.matric),
                distance_threshold: parseFloat(document.getElementById('rngDist').value),
                det_conf_threshold: parseFloat(document.getElementById('rngDet').value),
                min_sharpness: parseFloat(document.getElementById('rngSharp').value),
                frame_stride: parseInt(document.getElementById('rngStride').value, 10),
                use_geometry_filter: document.getElementById('chkGeomFilter').checked,
                max_duration_sec: currentSourceType === 'camera' ? parseFloat(document.getElementById('durationSelect').value) : 0,
                playback_realtime: document.getElementById('chkRealtimePlayback').checked
            };

            lastRunMeta = {
                label: document.getElementById('trialLabel').value.trim() || `Trial #${savedTrialsCache.length + 1}`,
                notes: document.getElementById('trialNotes').value.trim(),
                source_type: currentSourceType,
                source_label: currentSourceType === 'camera'
                    ? (camSel.options[camSel.selectedIndex]?.text || `Camera #${camSel.value}`)
                    : vidSel.value,
                impostor_mode: isImpostor,
                target_label: isImpostor ? 'Unauthorized / Impostor' : selected.map(s => `${s.matric} (${s.name})`).join(', ')
            };
            currentTrialSaved = false;

            document.getElementById('btnStartTest').disabled = true;
            try {
                const res = await fetch(`${API_URL}?action=start`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (!data.ok) {
                    showBanner(data.error || 'Failed to start test.', 'error');
                    document.getElementById('btnStartTest').disabled = false;
                    return;
                }

                currentTestId = data.test_id;
                const img = document.getElementById('liveTestStream');
                img.src = `${API_URL}?action=stream&test_id=${encodeURIComponent(currentTestId)}&t=${Date.now()}`;
                img.style.display = 'block';
                document.getElementById('streamPlaceholder').style.display = 'none';

                document.getElementById('btnPauseTest').disabled = false;
                document.getElementById('btnPauseTest').textContent = 'Pause';
                document.getElementById('btnStopTest').disabled = false;
                document.getElementById('btnSaveTrial').disabled = true;

                if (pollTimer) clearInterval(pollTimer);
                pollTimer = setInterval(pollStatus, 650);
                pollStatus();
            } catch (e) {
                showBanner('Error starting test: ' + e.message, 'error');
                document.getElementById('btnStartTest').disabled = false;
            }
        }

        async function pauseAccuracyTest() {
            if (!currentTestId) return;
            const res = await fetch(`${API_URL}?action=pause`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ test_id: currentTestId })
            });
            const data = await res.json();
            if (data.ok && data.data) {
                renderSnapshot(data.data);
            }
        }

        async function stopAccuracyTest() {
            if (!currentTestId) return;
            document.getElementById('btnStopTest').disabled = true;
            const res = await fetch(`${API_URL}?action=stop`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ test_id: currentTestId })
            });
            const data = await res.json();
            if (data.ok && data.data) {
                renderSnapshot(data.data);
                handleTestFinished(data.data);
            }
        }

        async function pollStatus() {
            if (!currentTestId) return;
            try {
                const res = await fetch(`${API_URL}?action=status&test_id=${encodeURIComponent(currentTestId)}`);
                const json = await res.json();
                if (!json.ok || !json.data) return;
                renderSnapshot(json.data);
                if (['completed', 'stopped', 'error'].includes(json.data.status)) {
                    handleTestFinished(json.data);
                }
            } catch (e) {
                // Ignore transient polling errors
            }
        }

        function handleTestFinished(snap) {
            if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
            document.getElementById('btnStartTest').disabled = false;
            document.getElementById('btnPauseTest').disabled = true;
            document.getElementById('btnStopTest').disabled = true;
            document.getElementById('btnSaveTrial').disabled = false;

            if (snap.status === 'error') {
                showBanner('Test Error: ' + (snap.error || 'Unknown error'), 'error');
                return;
            }
            if (document.getElementById('chkAutoSave').checked && !currentTrialSaved && snap.evaluated_faces > 0) {
                saveCurrentTrial(true);
            }
        }

        function renderSnapshot(d) {
            lastSnapshot = d;
            const badge = document.getElementById('runStatusBadge');
            const st = (d.status || 'idle').toUpperCase();
            badge.textContent = st;
            badge.className = 'psm-badge ' + (
                d.status === 'running' ? 'psm-badge--success' :
                d.status === 'paused' ? 'psm-badge--warning' :
                d.status === 'error' ? 'psm-badge--danger' :
                d.status === 'completed' ? 'psm-badge--brand' : 'psm-badge--subtle'
            );
            document.getElementById('btnPauseTest').textContent = d.status === 'paused' ? 'Resume' : 'Pause';

            const pct = d.progress_pct !== null && d.progress_pct !== undefined ? d.progress_pct : (d.status === 'running' ? 100 : 0);
            document.getElementById('progressFill').style.width = `${pct}%`;
            const frameTxt = d.total_frames > 0 ? `${d.frames_read} / ${d.total_frames} frames (${pct}%)` : `${d.frames_processed} processed frames`;
            document.getElementById('progressText').textContent = `${frameTxt} | Elapsed: ${d.elapsed_sec}s`;
            document.getElementById('embeddingsMeta').textContent = `Embeddings loaded: ${d.embeddings_loaded}`;

            document.getElementById('kpiAccuracy').textContent = `${Number(d.accuracy_pct || 0).toFixed(1)}%`;
            document.getElementById('kpiEvalSub').textContent = `${d.evaluated_faces} evaluated (${d.total_detections} detected)`;
            document.getElementById('kpiPrecRec').textContent = `${Number(d.precision_pct || 0).toFixed(0)}% / ${Number(d.recall_pct || 0).toFixed(0)}%`;
            document.getElementById('kpiF1').textContent = `F1-Score: ${Number(d.f1_pct || 0).toFixed(1)}%`;
            document.getElementById('kpiFarFrr').textContent = `${Number(d.far_pct || 0).toFixed(1)}% / ${Number(d.frr_pct || 0).toFixed(1)}%`;
            document.getElementById('kpiAvgDist').textContent = d.avg_distance !== null ? `${d.avg_distance.toFixed(3)} (${d.avg_similarity_pct}%)` : '-';
            document.getElementById('kpiLatency').textContent = `Latency: ${d.avg_latency_ms} ms | Sharp: ${d.avg_sharpness !== null ? d.avg_sharpness : '-'}`;

            document.getElementById('cntTP').textContent = d.tp;
            document.getElementById('cntFP').textContent = d.fp;
            document.getElementById('cntFN').textContent = d.fn;
            document.getElementById('cntTN').textContent = d.tn;
            document.getElementById('cntFiltered').textContent = d.filtered_count;

            const reasonsBar = document.getElementById('filteredReasonsBar');
            const rKeys = Object.keys(d.filtered_reasons || {});
            if (rKeys.length > 0) {
                reasonsBar.style.display = 'block';
                reasonsBar.textContent = 'Filtered breakdown: ' + rKeys.map(k => `${k} (${d.filtered_reasons[k]})`).join(' • ');
            } else {
                reasonsBar.style.display = 'none';
            }

            // Breakdown table
            const bBody = document.getElementById('breakdownBody');
            if (!d.breakdown || d.breakdown.length === 0) {
                bBody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:var(--psm-text-muted); padding:1.1rem;">No evaluated detections yet.</td></tr>';
            } else {
                bBody.innerHTML = d.breakdown.map(row => `
                    <tr>
                        <td><strong>${escapeHtml(row.label)}</strong></td>
                        <td><span class="out-badge out-${escapeHtml(row.outcome)}">${escapeHtml(row.outcome)}</span></td>
                        <td>${row.count}</td>
                        <td>${row.avg_distance !== null ? row.avg_distance.toFixed(4) : '-'}</td>
                    </tr>
                `).join('');
            }

            // Recent events
            const eBody = document.getElementById('eventsBody');
            if (!d.recent_events || d.recent_events.length === 0) {
                eBody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--psm-text-muted); padding:1.1rem;">No events logged yet.</td></tr>';
            } else {
                eBody.innerHTML = d.recent_events.map(ev => `
                    <tr>
                        <td>#${ev.frame}</td>
                        <td>${ev.time_sec}s</td>
                        <td>${escapeHtml(ev.predicted_matric ? `${ev.predicted_name} (${ev.predicted_matric})` : ev.predicted_name)}${ev.reason ? ` <span style="color:var(--psm-text-muted);">(${escapeHtml(ev.reason)})</span>` : ''}</td>
                        <td><span class="out-badge out-${escapeHtml(ev.outcome)}">${escapeHtml(ev.outcome)}</span></td>
                        <td>${ev.distance !== null ? `${ev.distance.toFixed(3)} / ${ev.similarity_pct}%` : '-'}</td>
                        <td>${ev.det_conf} / ${ev.sharpness}</td>
                    </tr>
                `).join('');
            }
        }

        async function saveCurrentTrial(isAuto = false) {
            if (!lastSnapshot || !lastRunMeta) return;
            currentTrialSaved = true;
            document.getElementById('btnSaveTrial').disabled = true;

            const cfg = lastSnapshot.config || {};
            const payload = {
                ...lastRunMeta,
                distance_threshold: cfg.distance_threshold ?? 0.40,
                det_conf_threshold: cfg.det_conf_threshold ?? 0.68,
                min_sharpness: cfg.min_sharpness ?? 30,
                use_geometry_filter: cfg.use_geometry_filter ?? true,
                frame_stride: cfg.frame_stride ?? 2,
                elapsed_sec: lastSnapshot.elapsed_sec,
                frames_processed: lastSnapshot.frames_processed,
                total_detections: lastSnapshot.total_detections,
                filtered_count: lastSnapshot.filtered_count,
                evaluated_faces: lastSnapshot.evaluated_faces,
                tp: lastSnapshot.tp,
                fp: lastSnapshot.fp,
                fn: lastSnapshot.fn,
                tn: lastSnapshot.tn,
                accuracy_pct: lastSnapshot.accuracy_pct,
                precision_pct: lastSnapshot.precision_pct,
                recall_pct: lastSnapshot.recall_pct,
                f1_pct: lastSnapshot.f1_pct,
                far_pct: lastSnapshot.far_pct,
                frr_pct: lastSnapshot.frr_pct,
                avg_distance: lastSnapshot.avg_distance,
                avg_similarity_pct: lastSnapshot.avg_similarity_pct,
                avg_sharpness: lastSnapshot.avg_sharpness,
                avg_latency_ms: lastSnapshot.avg_latency_ms
            };

            const res = await fetch(`${API_URL}?action=save_trial`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.ok) {
                renderHistory(data.trials || []);
                // Auto-increment next trial label for fast repeated testing
                document.getElementById('trialLabel').value = `Trial #${(data.trials || []).length + 1}`;
                showBanner(`${isAuto ? 'Auto-saved' : 'Saved'} "${payload.label}" (${payload.accuracy_pct}% accuracy) to trial history.`, 'success');
            }
        }

        async function loadHistory() {
            try {
                const res = await fetch(`${API_URL}?action=list_trials`);
                const data = await res.json();
                if (data.ok) {
                    renderHistory(data.trials || []);
                    if ((data.trials || []).length > 0 && document.getElementById('trialLabel').value === 'Trial #1') {
                        document.getElementById('trialLabel').value = `Trial #${data.trials.length + 1}`;
                    }
                }
            } catch (e) {}
        }

        function renderHistory(trials) {
            savedTrialsCache = trials;
            document.getElementById('aggCount').textContent = trials.length;
            if (trials.length === 0) {
                document.getElementById('aggMeanAcc').textContent = '-';
                document.getElementById('aggBestWorst').textContent = '-';
                document.getElementById('aggTotalEval').textContent = '0';
                document.getElementById('historyTableBody').innerHTML =
                    '<tr><td colspan="11" style="text-align:center; color:var(--psm-text-muted); padding:1.5rem;">No trials saved yet. Run a test to record benchmark results.</td></tr>';
                return;
            }

            const accs = trials.map(t => Number(t.accuracy_pct || 0));
            const meanAcc = accs.reduce((a, b) => a + b, 0) / accs.length;
            const bestAcc = Math.max(...accs);
            const worstAcc = Math.min(...accs);
            const totalEval = trials.reduce((s, t) => s + Number(t.evaluated_faces || 0), 0);

            document.getElementById('aggMeanAcc').textContent = `${meanAcc.toFixed(1)}%`;
            document.getElementById('aggBestWorst').textContent = `${bestAcc.toFixed(1)}% / ${worstAcc.toFixed(1)}%`;
            document.getElementById('aggTotalEval').textContent = totalEval;

            document.getElementById('historyTableBody').innerHTML = trials.map(t => `
                <tr>
                    <td>
                        <strong>${escapeHtml(t.label)}</strong>
                        <div style="font-size:0.72rem; color:var(--psm-text-muted);">${escapeHtml(t.saved_at || '')}${t.notes ? ' • ' + escapeHtml(t.notes) : ''}</div>
                    </td>
                    <td>
                        <span class="psm-badge psm-badge--subtle" style="font-size:0.68rem;">${t.source_type === 'video' ? 'MP4' : 'CAM'}</span>
                        <div style="font-size:0.76rem; margin-top:2px; max-width:170px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(t.source_label)}">${escapeHtml(t.source_label)}</div>
                    </td>
                    <td style="max-width:170px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${escapeHtml(t.target_label)}">${escapeHtml(t.target_label)}</td>
                    <td style="font-size:0.75rem; white-space:nowrap;">d&lt;${t.distance_threshold} | c&ge;${t.det_conf_threshold} | s&ge;${t.min_sharpness}</td>
                    <td><strong>${t.evaluated_faces}</strong> <span style="font-size:0.72rem; color:var(--psm-text-muted);">(${t.filtered_count} skip)</span></td>
                    <td style="white-space:nowrap; font-size:0.76rem;">
                        <span style="color:#059669; font-weight:700;">${t.tp}</span> /
                        <span style="color:#dc2626; font-weight:700;">${t.fp}</span> /
                        <span style="color:#d97706; font-weight:700;">${t.fn}</span> /
                        <span style="color:#2563eb; font-weight:700;">${t.tn}</span>
                    </td>
                    <td><strong style="color:var(--psm-primary); font-size:0.92rem;">${Number(t.accuracy_pct || 0).toFixed(1)}%</strong></td>
                    <td style="font-size:0.76rem; white-space:nowrap;">${Number(t.precision_pct || 0).toFixed(0)}% / ${Number(t.recall_pct || 0).toFixed(0)}% / ${Number(t.f1_pct || 0).toFixed(0)}%</td>
                    <td>${t.avg_distance !== null && t.avg_distance !== undefined ? Number(t.avg_distance).toFixed(3) : '-'}</td>
                    <td>${t.avg_latency_ms} ms</td>
                    <td>
                        <button type="button" class="acc-btn acc-btn--danger" style="padding:0.25rem 0.45rem; font-size:0.72rem;" onclick="deleteTrial('${escapeHtml(t.trial_id)}')">Del</button>
                    </td>
                </tr>
            `).join('');
        }

        async function deleteTrial(tid) {
            const res = await fetch(`${API_URL}?action=delete_trial`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ trial_id: tid })
            });
            const data = await res.json();
            if (data.ok) renderHistory(data.trials || []);
        }

        async function clearAllTrials() {
            if (!confirm('Clear all saved face recognition accuracy trials?')) return;
            await deleteTrial('ALL');
        }

        function escapeHtml(str) {
            return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
        }

        document.addEventListener('DOMContentLoaded', loadHistory);
    </script>
</body>
</html>
