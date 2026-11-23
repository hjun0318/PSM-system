<?php
    require_once "db.php";
    include "auth.php";

    $role = strtolower($_SESSION['role'] ?? '');
    if (!in_array($role, ['admin', 'administrator'], true)) {
        header("Location: homepage.php?error=access_denied");
        exit();
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Testing &amp; Database Reset - Face Recognition Attendance</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/layout.css">
    <script src="js/sidebar.js"></script>
    <link rel="stylesheet" href="css/psm/psm.css">
    <style>
        .tst-kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: var(--psm-sp-4);
            margin-bottom: var(--psm-sp-5);
        }
        .tst-split-grid {
            display: grid;
            grid-template-columns: 1.15fr 1fr;
            gap: var(--psm-sp-5);
            margin-bottom: var(--psm-sp-5);
        }
        @media (max-width: 1100px) {
            .tst-split-grid { grid-template-columns: 1fr; }
        }
        .tst-actions-row {
            display: flex;
            flex-wrap: wrap;
            gap: var(--psm-sp-2);
            align-items: center;
        }
        .tst-suite-pills {
            display: flex;
            flex-wrap: wrap;
            gap: var(--psm-sp-2);
            margin-bottom: var(--psm-sp-4);
        }
        .tst-suite-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 12px;
            border-radius: var(--psm-r-pill);
            border: 1px solid var(--psm-border);
            background: var(--psm-surface-2);
            font-size: var(--psm-fs-sm);
            font-weight: 550;
            color: var(--psm-text);
            cursor: pointer;
            user-select: none;
        }
        .tst-suite-pill input { accent-color: var(--psm-primary); cursor: pointer; }
        .tst-mono { font-family: var(--psm-font-mono); font-size: var(--psm-fs-sm); }
        .tst-code-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: var(--psm-sp-3);
            flex-wrap: wrap;
            padding: var(--psm-sp-3) var(--psm-sp-4);
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            border-radius: var(--psm-r-md);
            margin-top: var(--psm-sp-4);
        }
        .tst-inv-scroll {
            max-height: 360px;
            overflow-y: auto;
        }
        .tst-svc-list {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 4px;
        }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php
            $page_title = "Testing & Database Reset";
            include "topbar.php";
        ?>

        <main class="content-area">
            <div class="psm-page-header">
                <div>
                    <h2 class="psm-page-header__title">Automated Testing &amp; Database Reset</h2>
                    <p class="psm-page-header__desc">Snapshot and restore <code class="tst-mono">psm_db</code>, clean test artifacts, and run end-to-end verification checks with automatic post-test rollback.</p>
                </div>
                <div class="psm-page-header__actions">
                    <button type="button" id="btnRefreshStatus" class="psm-btn" onclick="refreshDbStatus()">
                        Refresh Status
                    </button>
                    <button type="button" id="btnRunAllTests" class="psm-btn psm-btn--primary" onclick="runDiagnostics()">
                        Run All Automated Tests
                    </button>
                </div>
            </div>

            <!-- KPI Strip -->
            <div class="tst-kpi-grid">
                <div class="psm-stat">
                    <span class="psm-stat__label">Database Inventory</span>
                    <span class="psm-stat__value" id="kpiTotalRows">--</span>
                    <span class="psm-stat__meta" id="kpiTableCount">Loading tables...</span>
                </div>
                <div class="psm-stat psm-stat--info">
                    <span class="psm-stat__label">Saved Snapshots</span>
                    <span class="psm-stat__value" id="kpiSnapshotCount">--</span>
                    <span class="psm-stat__meta" id="kpiBaselineState">Checking baseline...</span>
                </div>
                <div class="psm-stat psm-stat--success" id="kpiTestCard">
                    <span class="psm-stat__label">Automated Test Run</span>
                    <span class="psm-stat__value" id="kpiTestScore">Ready</span>
                    <span class="psm-stat__meta" id="kpiTestMeta">Select suites or run all</span>
                </div>
                <div class="psm-stat">
                    <span class="psm-stat__label">Live Services</span>
                    <div class="tst-svc-list" id="kpiServices">
                        <span class="psm-status"><span class="psm-status__dot"></span>Checking...</span>
                    </div>
                    <span class="psm-stat__meta">Backend container health</span>
                </div>
            </div>

            <!-- Snapshot & DB Reset Console -->
            <div class="tst-split-grid">
                <section class="psm-panel">
                    <header class="psm-panel__header">
                        <div>
                            <h3 class="psm-panel__title">Database Snapshots &amp; Reset</h3>
                            <p class="psm-panel__subtitle">Instant rollback preserves <code class="tst-mono">VECTOR(512)</code> embeddings, exact IDs, and reports.</p>
                        </div>
                    </header>
                    <div class="psm-panel__body">
                        <div class="psm-field">
                            <label class="psm-label" for="snapNameInput">Save Current State as Snapshot</label>
                            <div class="tst-actions-row">
                                <input type="text" id="snapNameInput" class="psm-input" value="baseline" pattern="[A-Za-z0-9_-]{1,64}" placeholder="e.g. baseline or before_demo" style="max-width: 240px;">
                                <button type="button" class="psm-btn psm-btn--primary" onclick="createSnapshot()">Save Snapshot</button>
                                <label style="display:inline-flex;align-items:center;gap:6px;font-size:var(--psm-fs-sm);color:var(--psm-text-muted);cursor:pointer;">
                                    <input type="checkbox" id="chkCleanFiles" checked>
                                    Clean new test PDFs/temp on restore
                                </label>
                            </div>
                        </div>

                        <div style="border-top: 1px solid var(--psm-divider); margin: var(--psm-sp-4) 0; padding-top: var(--psm-sp-4);">
                            <span class="psm-label" style="display:block; margin-bottom: var(--psm-sp-2);">One-Click Reset Actions</span>
                            <div class="tst-actions-row">
                                <button type="button" id="btnRestoreBaseline" class="psm-btn psm-btn--subtle" onclick="confirmRestoreSnapshot('baseline')">
                                    Restore Baseline Snapshot
                                </button>
                                <button type="button" class="psm-btn" onclick="confirmPartialReset('reset_transient')">
                                    Clear Logs, Alerts &amp; Reports
                                </button>
                                <button type="button" class="psm-btn psm-btn--danger" onclick="confirmPartialReset('reset_exam_activity')">
                                    Clean Exam Activity Slate
                                </button>
                            </div>
                            <p class="psm-help" style="margin-top: var(--psm-sp-2);">
                                <strong>Restore Baseline</strong> reverts all 18 tables exactly to the saved <code class="tst-mono">baseline</code> snapshot.
                                <strong>Clear Logs</strong> wipes notifications, recognition events, short leaves &amp; generated PDFs.
                                <strong>Clean Exam Activity</strong> clears all exam sessions, seats &amp; attendance while keeping students, face embeddings, courses, halls &amp; cameras.
                            </p>
                        </div>

                        <div class="psm-table-wrap" style="margin-top: var(--psm-sp-3);">
                            <table class="psm-table">
                                <thead>
                                    <tr>
                                        <th>Snapshot</th>
                                        <th>Saved At</th>
                                        <th>Rows</th>
                                        <th>Size</th>
                                        <th class="psm-table__actions">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="snapshotTableBody">
                                    <tr><td colspan="5" style="text-align:center;color:var(--psm-text-muted);">Loading snapshots...</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- Table Inventory Panel -->
                <section class="psm-panel">
                    <header class="psm-panel__header">
                        <div>
                            <h3 class="psm-panel__title">Live Table Inventory</h3>
                            <p class="psm-panel__subtitle">Real-time row counts and <code class="tst-mono">AUTO_INCREMENT</code> state.</p>
                        </div>
                        <div class="psm-search" style="max-width: 210px;">
                            <svg class="psm-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            <input type="text" id="invSearchInput" class="psm-input" placeholder="Filter table...">
                        </div>
                    </header>
                    <div class="psm-panel__body psm-panel__body--flush tst-inv-scroll">
                        <table class="psm-table">
                            <thead>
                                <tr>
                                    <th>Table</th>
                                    <th>Rows</th>
                                    <th>Auto Inc</th>
                                </tr>
                            </thead>
                            <tbody id="inventoryTableBody">
                                <tr><td colspan="3" style="text-align:center;color:var(--psm-text-muted);">Loading inventory...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <!-- Automated System Test Runner -->
            <section class="psm-panel">
                <header class="psm-panel__header">
                    <div>
                        <h3 class="psm-panel__title">Automated Functional Test Runner</h3>
                        <p class="psm-panel__subtitle">Automatically creates <code class="tst-mono">auto_pre_diag</code> snapshot, executes live workflows, and restores DB state when done.</p>
                    </div>
                    <div class="tst-actions-row">
                        <button type="button" class="psm-btn psm-btn--primary" id="btnRunSelected" onclick="runDiagnostics()">Run Selected Suites</button>
                    </div>
                </header>
                <div class="psm-panel__body">
                    <div class="tst-suite-pills" id="suiteSelector">
                        <label class="tst-suite-pill"><input type="checkbox" value="schema" checked> Schema &amp; RBAC</label>
                        <label class="tst-suite-pill"><input type="checkbox" value="services" checked> Services &amp; Storage</label>
                        <label class="tst-suite-pill"><input type="checkbox" value="academic" checked> Course, Offering &amp; Scheduling</label>
                        <label class="tst-suite-pill"><input type="checkbox" value="session_leave" checked> Session, Attendance &amp; Short Leave</label>
                        <label class="tst-suite-pill"><input type="checkbox" value="reports_alerts" checked> Notifications &amp; PDF Reports</label>
                    </div>

                    <div class="psm-progress" style="margin-bottom: var(--psm-sp-3);">
                        <div class="psm-progress__bar" id="diagProgressBar" style="width: 0%;"></div>
                    </div>

                    <div id="diagBanner" class="psm-alert psm-alert--info" style="display:none; margin-bottom: var(--psm-sp-4);"></div>

                    <div class="psm-table-wrap">
                        <table class="psm-table">
                            <thead>
                                <tr>
                                    <th>Suite</th>
                                    <th>Test Case</th>
                                    <th>Result</th>
                                    <th>Time</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody id="diagResultsBody">
                                <tr>
                                    <td colspan="5" style="text-align:center; color: var(--psm-text-muted); padding: var(--psm-sp-6);">
                                        Click <strong>Run All Automated Tests</strong> to verify all modules and automatically roll back test mutations.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="tst-code-bar">
                        <div>
                            <strong style="font-size: var(--psm-fs-sm);">Full CLI &amp; Headless Chromium UI Runner</strong>
                            <div style="font-size: var(--psm-fs-xs); color: var(--psm-text-muted);">Also tests Admin/Invigilator/Student RBAC, Chromium DOM/zero-JS errors across pages, and Python AI endpoints.</div>
                        </div>
                        <code class="tst-mono">/lsiopy/bin/python3 tests/run_tests.py</code>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <script src="js/psm/ui.js"></script>
    <script>
        const API_URL = 'api/api-test-db-tools.php';
        let currentInventory = {};

        function esc(v) {
            return String(v == null ? '' : v)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function formatBytes(bytes) {
            const b = Number(bytes || 0);
            if (b < 1024) return b + ' B';
            if (b < 1024 * 1024) return (b / 1024).toFixed(1) + ' KB';
            return (b / (1024 * 1024)).toFixed(2) + ' MB';
        }

        async function apiCall(action, payload = null, method = 'POST') {
            const url = method === 'GET' ? `${API_URL}?action=${encodeURIComponent(action)}` : API_URL;
            const opts = { method, headers: {} };
            if (method !== 'GET') {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(Object.assign({ action }, payload || {}));
            }
            const res = await fetch(url, opts);
            const data = await res.json();
            if (!res.ok || data.status !== 'success') {
                throw new Error(data.message || `HTTP ${res.status}`);
            }
            return data;
        }

        function renderServiceBadges(services) {
            const container = document.getElementById('kpiServices');
            const items = [
                { key: 'mariadb', label: 'MariaDB' },
                { key: 'python_ai', label: 'AI Engine' },
                { key: 'camera_preview', label: 'Cam Preview' }
            ];
            container.innerHTML = items.map(it => {
                const up = !!(services && services[it.key]);
                return `<span class="psm-status ${up ? 'psm-status--success' : 'psm-status--danger'}"><span class="psm-status__dot"></span>${esc(it.label)}</span>`;
            }).join('');
        }

        function renderSnapshots(snapshots) {
            const tbody = document.getElementById('snapshotTableBody');
            const list = snapshots || [];
            const hasBaseline = list.some(s => s.name === 'baseline');
            document.getElementById('kpiSnapshotCount').textContent = String(list.length);
            document.getElementById('kpiBaselineState').textContent = hasBaseline ? 'Baseline snapshot ready' : 'No baseline saved yet';
            document.getElementById('btnRestoreBaseline').disabled = !hasBaseline;

            if (!list.length) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--psm-text-muted);">No saved snapshots yet. Click Save Snapshot above.</td></tr>';
                return;
            }
            tbody.innerHTML = list.map(s => {
                const tag = s.is_baseline
                    ? ' <span class="psm-badge psm-badge--brand">baseline</span>'
                    : (s.is_auto ? ' <span class="psm-badge psm-badge--info">auto</span>' : '');
                return `<tr>
                    <td><strong class="tst-mono">${esc(s.name)}</strong>${tag}</td>
                    <td>${esc(s.created_at)}</td>
                    <td class="tst-mono">${esc(s.total_rows)}</td>
                    <td class="tst-mono">${formatBytes(s.size_bytes)}</td>
                    <td class="psm-table__actions">
                        <div class="tst-actions-row" style="justify-content:flex-end;">
                            <button type="button" class="psm-btn psm-btn--sm" onclick="confirmRestoreSnapshot('${esc(s.name)}')">Restore</button>
                            <button type="button" class="psm-btn psm-btn--ghost-danger psm-btn--sm" onclick="confirmDeleteSnapshot('${esc(s.name)}')">Delete</button>
                        </div>
                    </td>
                </tr>`;
            }).join('');
        }

        function renderInventory(tables) {
            currentInventory = tables || {};
            const filter = (document.getElementById('invSearchInput').value || '').trim().toLowerCase();
            const tbody = document.getElementById('inventoryTableBody');
            const keys = Object.keys(currentInventory).sort().filter(k => !filter || k.toLowerCase().includes(filter));
            if (!keys.length) {
                tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--psm-text-muted);">No matching tables.</td></tr>';
                return;
            }
            tbody.innerHTML = keys.map(name => {
                const m = currentInventory[name];
                const ai = m.auto_increment != null ? m.auto_increment : '-';
                return `<tr>
                    <td class="tst-mono">${esc(name)}</td>
                    <td class="tst-mono"><strong>${esc(m.row_count)}</strong></td>
                    <td class="tst-mono" style="color:var(--psm-text-muted);">${esc(ai)}</td>
                </tr>`;
            }).join('');
        }

        async function refreshDbStatus() {
            try {
                const res = await apiCall('status', null, 'GET');
                const d = res.data;
                document.getElementById('kpiTotalRows').textContent = String(d.total_rows);
                document.getElementById('kpiTableCount').textContent = `Across ${d.table_count} tables in psm_db`;
                renderServiceBadges(d.services);
                renderSnapshots(d.snapshots);
                renderInventory(d.tables);
            } catch (err) {
                PSM.toast('Failed to load DB status: ' + err.message, { type: 'danger' });
            }
        }

        async function createSnapshot() {
            const name = (document.getElementById('snapNameInput').value || '').trim();
            if (!/^[A-Za-z0-9_-]{1,64}$/.test(name)) {
                PSM.toast('Use 1-64 letters, numbers, underscores or hyphens.', { type: 'warning' });
                return;
            }
            try {
                const res = await apiCall('create_snapshot', { name, overwrite: true });
                PSM.toast(res.message, { type: 'success' });
                await refreshDbStatus();
            } catch (err) {
                PSM.toast('Snapshot failed: ' + err.message, { type: 'danger' });
            }
        }

        async function confirmRestoreSnapshot(name) {
            const cleanFiles = document.getElementById('chkCleanFiles').checked;
            const ok = await PSM.confirm({
                title: `Restore snapshot "${name}"?`,
                message: `This will replace all current psm_db rows and counters with snapshot "${name}"` + (cleanFiles ? ' and remove newly created PDFs/temp artifacts.' : '.'),
                confirmText: 'Restore Database',
                tone: 'warning'
            });
            if (!ok) return;
            try {
                const res = await apiCall('restore_snapshot', { name, clean_new_files: cleanFiles });
                PSM.toast(res.message, { type: 'success' });
                await refreshDbStatus();
            } catch (err) {
                PSM.toast('Restore failed: ' + err.message, { type: 'danger' });
            }
        }

        async function confirmDeleteSnapshot(name) {
            const ok = await PSM.confirm({
                title: `Delete snapshot "${name}"?`,
                message: 'This only removes the saved snapshot file; the live database will not be modified.',
                confirmText: 'Delete Snapshot',
                tone: 'danger'
            });
            if (!ok) return;
            try {
                const res = await apiCall('delete_snapshot', { name });
                PSM.toast(res.message, { type: 'info' });
                await refreshDbStatus();
            } catch (err) {
                PSM.toast(res.message, { type: 'danger' });
            }
        }

        async function confirmPartialReset(action) {
            const isActivity = action === 'reset_exam_activity';
            const ok = await PSM.confirm({
                title: isActivity ? 'Clean Exam Activity Slate?' : 'Clear Logs, Alerts & Reports?',
                message: isActivity
                    ? 'Deletes all exam sessions, seats, attendance, short leaves, notifications, recognition events, reports, and generated session files. Keeps users, students, embeddings, courses, halls, and cameras.'
                    : 'Deletes short_leave, recognition_event, notification, report rows and cleans cached PDFs/temp uploads. Keeps exam schedules and master data.',
                confirmText: isActivity ? 'Clean Exam Activity' : 'Clear Logs & Reports',
                tone: isActivity ? 'danger' : 'warning'
            });
            if (!ok) return;
            try {
                const res = await apiCall(action, {});
                PSM.toast(res.message, { type: 'success' });
                await refreshDbStatus();
            } catch (err) {
                PSM.toast('Reset failed: ' + err.message, { type: 'danger' });
            }
        }

        async function runDiagnostics() {
            const checks = Array.from(document.querySelectorAll('#suiteSelector input[type="checkbox"]:checked'));
            const suites = checks.map(c => c.value);
            if (!suites.length) {
                PSM.toast('Select at least one test suite to run.', { type: 'warning' });
                return;
            }

            const btnAll = document.getElementById('btnRunAllTests');
            const btnSel = document.getElementById('btnRunSelected');
            const bar = document.getElementById('diagProgressBar');
            const banner = document.getElementById('diagBanner');
            const tbody = document.getElementById('diagResultsBody');

            btnAll.disabled = true;
            btnSel.disabled = true;
            btnAll.textContent = 'Running Tests...';
            bar.className = 'psm-progress__bar';
            bar.style.width = '35%';
            banner.style.display = 'flex';
            banner.className = 'psm-alert psm-alert--info';
            banner.textContent = 'Saving safety snapshot auto_pre_diag and executing automated checks...';
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--psm-text-muted);padding:var(--psm-sp-5);">Running diagnostic checks and PDF build...</td></tr>';

            try {
                const res = await apiCall('run_diagnostics', { suites });
                const d = res.data;
                const s = d.summary;
                bar.style.width = '100%';
                const allPass = s.failed === 0;
                bar.className = 'psm-progress__bar ' + (allPass ? 'psm-progress__bar--success' : 'psm-progress__bar--danger');

                document.getElementById('kpiTestScore').textContent = `${s.passed} / ${s.total}`;
                document.getElementById('kpiTestMeta').textContent = allPass ? 'All selected checks passed' : `${s.failed} check(s) failed`;
                document.getElementById('kpiTestCard').className = 'psm-stat ' + (allPass ? 'psm-stat--success' : 'psm-stat--danger');

                banner.className = 'psm-alert ' + (allPass ? 'psm-alert--success' : 'psm-alert--danger');
                banner.textContent = `${s.passed}/${s.total} test cases passed.` + (s.snapshot_restored ? ' Database & artifacts automatically restored to pre-test snapshot.' : '');

                tbody.innerHTML = d.results.map(r => {
                    const badge = r.passed
                        ? '<span class="psm-badge psm-badge--success">PASS</span>'
                        : '<span class="psm-badge psm-badge--danger">FAIL</span>';
                    return `<tr>
                        <td><span class="psm-badge psm-badge--brand tst-mono">${esc(r.suite)}</span></td>
                        <td><strong>${esc(r.name)}</strong></td>
                        <td>${badge}</td>
                        <td class="tst-mono">${esc(r.duration_ms)} ms</td>
                        <td>${esc(r.detail)}</td>
                    </tr>`;
                }).join('');

                PSM.toast(allPass ? `All ${s.total} tests passed cleanly!` : `${s.failed} of ${s.total} tests failed.`, { type: allPass ? 'success' : 'danger' });
                await refreshDbStatus();
            } catch (err) {
                bar.style.width = '100%';
                bar.className = 'psm-progress__bar psm-progress__bar--danger';
                banner.className = 'psm-alert psm-alert--danger';
                banner.textContent = 'Test execution error: ' + err.message;
                PSM.toast('Diagnostics failed: ' + err.message, { type: 'danger' });
            } finally {
                btnAll.disabled = false;
                btnSel.disabled = false;
                btnAll.textContent = 'Run All Automated Tests';
            }
        }

        document.getElementById('invSearchInput').addEventListener('input', () => renderInventory(currentInventory));
        document.addEventListener('DOMContentLoaded', refreshDbStatus);
    </script>
</body>
</html>
