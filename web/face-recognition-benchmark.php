<?php
    // Face Recognition Benchmark: ground-truth accuracy, latency and throughput of the unchanged
    // central_ai_engine recognition pipeline on hosted videos (python/video_stream_host.py +
    // python/recognition_benchmark.py). Companion of face-accuracy-test.php. Read-only on the DB.
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        header("Location: index.php");
        exit();
    }
    $bm_role = strtolower(trim($_SESSION['role']));
    if (!in_array($bm_role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
        header("Location: homepage.php?error=access_denied");
        exit();
    }
    require_once "db.php";
    date_default_timezone_set('Asia/Kuala_Lumpur');

    $system_dbs = ['information_schema', 'mysql', 'performance_schema', 'sys', 'phpmyadmin'];
    $available_dbs = [];
    $q = @mysqli_query($conn, "SHOW DATABASES");
    if ($q) {
        while ($r = mysqli_fetch_row($q)) {
            if (!in_array(strtolower($r[0]), $system_dbs, true) && preg_match('/^[a-zA-Z0-9_]+$/', $r[0])) {
                $available_dbs[] = $r[0];
            }
        }
    }
    if (!in_array($dbname, $available_dbs, true)) {
        array_unshift($available_dbs, $dbname);
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Face Recognition Benchmark</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/psm/psm.css">
    <script src="js/sidebar.js"></script>
    <style>
        .bm-grid { display: grid; grid-template-columns: minmax(320px, 380px) minmax(0, 1fr); gap: 1.5rem; align-items: start; }
        @media (max-width: 1100px) { .bm-grid { grid-template-columns: 1fr; } }
        .bm-card { background: var(--psm-surface); border: 1px solid var(--psm-border); border-radius: 0.9rem; padding: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,0.04); margin-bottom: 1.25rem; }
        .bm-card h2 { font-size: 0.98rem; font-weight: 700; color: var(--psm-text); margin: 0 0 1rem 0; display: flex; justify-content: space-between; align-items: center; gap: .5rem; }
        .bm-label { display: block; font-size: 0.76rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--psm-text-muted); margin-bottom: .35rem; }
        .bm-field { margin-bottom: .95rem; }
        .bm-input, .bm-select { width: 100%; padding: .5rem .7rem; border: 1px solid var(--psm-border-strong); border-radius: .55rem; background: var(--psm-surface); color: var(--psm-text); font-size: .87rem; font-family: inherit; }
        .bm-row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: .55rem; }
        .bm-seg { display: grid; grid-template-columns: 1fr 1fr; background: var(--psm-surface-2); border: 1px solid var(--psm-border); border-radius: .65rem; padding: .2rem; gap: .2rem; }
        .bm-seg button { border: none; background: transparent; color: var(--psm-text-muted); font-weight: 600; font-size: .82rem; padding: .45rem .6rem; border-radius: .48rem; cursor: pointer; }
        .bm-seg button.active { background: var(--psm-surface); color: var(--psm-primary); box-shadow: 0 1px 2px rgba(0,0,0,.08); }
        .bm-btn { border: 1px solid var(--psm-border-strong); background: var(--psm-surface); color: var(--psm-text); padding: .55rem 1rem; border-radius: .55rem; font-weight: 600; font-size: .86rem; cursor: pointer; }
        .bm-btn--primary { background: var(--psm-primary); border-color: var(--psm-primary); color: #fff; }
        .bm-btn--danger { background: #dc2626; border-color: #dc2626; color: #fff; }
        .bm-btn:disabled { opacity: .5; cursor: not-allowed; }
        .bm-hint { font-size: .76rem; color: var(--psm-text-muted); margin-top: .3rem; line-height: 1.4; }
        .bm-view { background: #0f172a; border-radius: .7rem; min-height: 300px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
        .bm-view img { width: 100%; display: block; }
        .bm-view span { color: #94a3b8; font-size: .9rem; }
        .bm-kpis { display: grid; grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); gap: .65rem; margin-bottom: 1rem; }
        .bm-kpi { border: 1px solid var(--psm-border); border-radius: .7rem; padding: .7rem .8rem; background: var(--psm-surface-2); }
        .bm-kpi b { display: block; font-size: 1.25rem; color: var(--psm-text); }
        .bm-kpi small { font-size: .72rem; color: var(--psm-text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
        .bm-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
        .bm-table th, .bm-table td { padding: .42rem .5rem; border-bottom: 1px solid var(--psm-border); text-align: left; color: var(--psm-text); }
        .bm-table th { font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: var(--psm-text-muted); background: var(--psm-surface-2); }
        .bm-table tr.hl td { background: var(--psm-primary-soft); font-weight: 700; }
        .bm-wrap { overflow-x: auto; }
        .bm-pill { display: inline-block; padding: .1rem .45rem; border-radius: 999px; font-size: .7rem; font-weight: 700; }
        .ok { background: #dcfce7; color: #166534; } .bad { background: #fee2e2; color: #991b1b; } .warn { background: #fef3c7; color: #92400e; } .neu { background: #e2e8f0; color: #334155; }
        .bm-crop { width: 46px; height: 56px; object-fit: cover; border-radius: .35rem; border: 1px solid var(--psm-border); }
        .bm-progress { height: 8px; background: var(--psm-surface-2); border-radius: 999px; overflow: hidden; margin: .6rem 0; }
        .bm-progress div { height: 100%; width: 0; background: var(--psm-primary); transition: width .3s; }
        #bmAlert { display: none; margin-bottom: 1rem; padding: .7rem 1rem; border-radius: .6rem; font-size: .85rem; font-weight: 600; }
        .bm-tabs { display: flex; gap: .35rem; flex-wrap: wrap; margin-bottom: .9rem; }
        .bm-tabs button { border: 1px solid var(--psm-border); background: var(--psm-surface-2); color: var(--psm-text-muted); padding: .35rem .75rem; border-radius: .5rem; font-size: .8rem; font-weight: 600; cursor: pointer; }
        .bm-tabs button.active { background: var(--psm-primary); color: #fff; border-color: var(--psm-primary); }
        .bm-pane { display: none; } .bm-pane.active { display: block; }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>
    <div class="main-wrapper">
        <?php $page_title = "Face Recognition Benchmark"; include "topbar.php"; ?>
        <main class="content-area">
            <div style="margin-bottom: 1.25rem;">
                <h1 style="margin:0; font-size:1.35rem; font-weight:800; color:var(--psm-text);">Face Recognition Benchmark</h1>
                <p style="margin:.25rem 0 0 0; font-size:.88rem; color:var(--psm-text-muted);">
                    Streams a hosted video like an IP camera into the unchanged recognition engine code and scores every face against ground truth
                    (accuracy, FAR/FRR, identification rate, per-person results, unknown alerts, latency and throughput).
                    Use <a href="face-accuracy-test.php">Face Accuracy Lab</a> for quick single-target trials.
                </p>
            </div>
            <div id="bmAlert"></div>

            <div class="bm-grid">
                <div>
                    <div class="bm-card">
                        <h2>1. Benchmark Configuration <span id="svcBadge" class="bm-pill neu">checking service…</span></h2>
                        <div class="bm-field">
                            <label class="bm-label" for="videoSel">Hosted Video</label>
                            <select id="videoSel" class="bm-select"></select>
                            <div class="bm-hint" id="videoInfo">Loading hosted videos…</div>
                        </div>
                        <div class="bm-field">
                            <label class="bm-label" for="dbSel">Face Embedding Database (gallery)</label>
                            <select id="dbSel" class="bm-select">
                                <?php foreach ($available_dbs as $d): ?>
                                    <option value="<?= htmlspecialchars($d) ?>" <?= $d === $dbname ? 'selected' : '' ?>><?= htmlspecialchars($d) ?><?= $d === $dbname ? ' (Primary)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="bm-hint">ChokePoint videos use the <code>test</code> gallery (CP0001–CP0030); classroom videos use <code>psm_db</code>.</div>
                        </div>
                        <div class="bm-field">
                            <label class="bm-label">Stream Mode</label>
                            <div class="bm-seg">
                                <button type="button" id="modeEvery" class="active" onclick="setMode('every_frame')">Every frame (accuracy)</button>
                                <button type="button" id="modeLive" onclick="setMode('realtime')">Real-time camera (latency)</button>
                            </div>
                            <div class="bm-hint" id="modeHint">Every frame is delivered and processed, so all ground-truth faces are evaluated.</div>
                        </div>
                        <div class="bm-field bm-row">
                            <div><label class="bm-label" for="thr">Match dist.</label><input id="thr" class="bm-input" type="number" step="0.01" min="0.2" max="0.9" value="0.55"></div>
                            <div><label class="bm-label" for="det">Det. conf.</label><input id="det" class="bm-input" type="number" step="0.01" min="0.3" max="0.95" value="0.55"></div>
                            <div><label class="bm-label" for="sharp">Min sharp.</label><input id="sharp" class="bm-input" type="number" step="1" min="0" max="200" value="15"></div>
                        </div>
                        <div class="bm-hint" style="margin-top:-.4rem; margin-bottom:.9rem;">Defaults are the live engine constants (RECOGNITION_DISTANCE_THRESHOLD, DET_CONF_THRESHOLD, MIN_RECOGNIZE_SHARPNESS).</div>
                        <div style="display:flex; gap:.5rem;">
                            <button class="bm-btn bm-btn--primary" id="startBtn" onclick="startRun()">Start Benchmark</button>
                            <button class="bm-btn bm-btn--danger" id="stopBtn" onclick="stopRun()" disabled>Stop</button>
                        </div>
                    </div>

                    <div class="bm-card">
                        <h2>Saved Benchmark Runs <button class="bm-btn" style="padding:.25rem .6rem; font-size:.75rem;" onclick="loadRuns()">Refresh</button></h2>
                        <div class="bm-wrap"><table class="bm-table" id="runsTbl"><tbody><tr><td>Loading…</td></tr></tbody></table></div>
                    </div>
                </div>

                <div>
                    <div class="bm-card">
                        <h2>2. Live Evaluation View <span id="runBadge" class="bm-pill neu">idle</span></h2>
                        <div class="bm-view" id="viewBox"><span>Start a benchmark to see the annotated stream (green = correct, blue = correctly rejected, amber = missed, red = wrong / false accept).</span></div>
                        <div class="bm-progress"><div id="progBar"></div></div>
                        <div class="bm-hint" id="progTxt"></div>
                    </div>

                    <div class="bm-card" id="resultCard" style="display:none;">
                        <h2><span>3. Results <span id="resTitle" style="font-weight:500; color:var(--psm-text-muted); font-size:.85rem;"></span></span>
                            <span id="dlLinks" style="font-size:.78rem;"></span></h2>
                        <div class="bm-kpis" id="kpis"></div>
                        <div class="bm-tabs">
                            <button class="active" data-pane="paneSweep">Threshold sweep</button>
                            <button data-pane="panePersons">Persons &amp; tracks</button>
                            <button data-pane="paneIds">Per identity (faces)</button>
                            <button data-pane="paneSize">By face size</button>
                            <button data-pane="panePipe">Improved pipeline</button>
                            <button data-pane="panePerf">Latency &amp; performance</button>
                        </div>
                        <div class="bm-pane active bm-wrap" id="paneSweep"></div>
                        <div class="bm-pane bm-wrap" id="panePersons"></div>
                        <div class="bm-pane bm-wrap" id="paneIds"></div>
                        <div class="bm-pane bm-wrap" id="paneSize"></div>
                        <div class="bm-pane bm-wrap" id="panePipe"></div>
                        <div class="bm-pane bm-wrap" id="panePerf"></div>
                    </div>
                </div>
            </div>
        </main>
    </div>

<script>
const API = 'api/api-face-recognition-benchmark.php';
let mode = 'every_frame', runId = null, pollTimer = null, videos = [];

function esc(s) { return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fmt(v, d = 2, suf = '') { return (v === null || v === undefined || Number.isNaN(v)) ? '–' : (typeof v === 'number' ? v.toFixed(d) : v) + suf; }
function showAlert(msg, kind = 'err') {
    const el = document.getElementById('bmAlert');
    el.style.display = msg ? 'block' : 'none';
    el.style.background = kind === 'err' ? '#fef2f2' : '#ecfdf5';
    el.style.color = kind === 'err' ? '#b91c1c' : '#065f46';
    el.style.border = '1px solid ' + (kind === 'err' ? '#fecaca' : '#a7f3d0');
    el.textContent = msg || '';
}
function setMode(m) {
    mode = m;
    document.getElementById('modeEvery').classList.toggle('active', m === 'every_frame');
    document.getElementById('modeLive').classList.toggle('active', m === 'realtime');
    document.getElementById('modeHint').textContent = m === 'realtime'
        ? 'Frames arrive at the camera frame rate; if the pipeline is slower, older frames are dropped (newest frame wins), exactly like a live IP camera.'
        : 'Every frame is delivered and processed, so all ground-truth faces are evaluated.';
}
document.querySelectorAll('.bm-tabs button').forEach(b => b.onclick = () => {
    document.querySelectorAll('.bm-tabs button').forEach(x => x.classList.toggle('active', x === b));
    document.querySelectorAll('.bm-pane').forEach(p => p.classList.toggle('active', p.id === b.dataset.pane));
});

async function api(action, opts = {}) {
    const res = await fetch(`${API}?action=${action}` + (opts.qs || ''), opts.body ? {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(opts.body)} : {});
    return res.json();
}

async function init() {
    const h = await api('health').catch(() => ({ok: false}));
    const badge = document.getElementById('svcBadge');
    if (h.ok) { badge.className = 'bm-pill ok'; badge.textContent = (h.providers || [])[0] === 'CUDAExecutionProvider' ? 'service online · GPU' : 'service online · CPU'; }
    else { badge.className = 'bm-pill bad'; badge.textContent = 'service offline'; showAlert(h.error || 'Benchmark service is offline.'); }
    const v = await api('videos').catch(() => ({ok: false}));
    const sel = document.getElementById('videoSel');
    videos = v.videos || [];
    sel.innerHTML = videos.map(x => `<option value="${esc(x.file)}">${esc(x.file)}${x.ground_truth ? '  ✓ GT' : ''}</option>`).join('') || '<option value="">No hosted videos</option>';
    sel.onchange = updateVideoInfo;
    updateVideoInfo();
    loadRuns();
}
function updateVideoInfo() {
    const f = document.getElementById('videoSel').value;
    const x = videos.find(v => v.file === f);
    document.getElementById('videoInfo').innerHTML = x
        ? `${x.width}×${x.height} · ${x.fps} FPS · ${x.frames} frames (${x.duration_sec}s) · ground truth: ${x.ground_truth ? '<b>' + esc(x.ground_truth) + '</b>' : '<span style="color:#b45309">none (performance only)</span>'}`
        : '';
    if (x && /^chokepoint_/i.test(x.file)) document.getElementById('dbSel').value = 'test';
    else if (x) document.getElementById('dbSel').value = '<?= htmlspecialchars($dbname) ?>';
}

async function startRun() {
    showAlert('');
    const body = {video_file: document.getElementById('videoSel').value, mode, db_name: document.getElementById('dbSel').value,
                  distance_threshold: +document.getElementById('thr').value, det_conf_threshold: +document.getElementById('det').value,
                  min_sharpness: +document.getElementById('sharp').value};
    const r = await api('start', {body});
    if (!r.ok) { showAlert(r.error || 'Failed to start.'); return; }
    runId = r.run_id;
    document.getElementById('startBtn').disabled = true;
    document.getElementById('stopBtn').disabled = false;
    document.getElementById('viewBox').innerHTML = `<img src="${API}?action=stream&run_id=${encodeURIComponent(runId)}&t=${Date.now()}" alt="benchmark stream">`;
    document.getElementById('resultCard').style.display = 'none';
    pollTimer = setInterval(poll, 1000);
}
async function stopRun() { if (runId) await api('stop', {body: {run_id: runId}}); }
async function poll() {
    const s = await api('status', {qs: `&run_id=${encodeURIComponent(runId)}`}).catch(() => null);
    if (!s || !s.ok) return;
    const p = s.progress || {};
    const badge = document.getElementById('runBadge');
    badge.textContent = s.status; badge.className = 'bm-pill ' + ({running: 'warn', completed: 'ok', error: 'bad'}[s.status] || 'neu');
    const pc = p.total_frames ? Math.min(100, 100 * (p.frame + 1) / p.total_frames) : 0;
    document.getElementById('progBar').style.width = pc + '%';
    document.getElementById('progTxt').textContent = p.total_frames
        ? `Frame ${p.frame + 1}/${p.total_frames} · received ${p.received} · processed ${p.processed} · faces recognised ${p.faces_recognised} (labelled ${p.labelled}) · running accuracy ${fmt(p.running_accuracy_pct, 1, '%')} · unknown alerts ${p.alerts} · last frame ${fmt(p.last_total_ms, 0, ' ms')} · end-to-end ${fmt(p.last_e2e_ms, 0, ' ms')}`
        : `Elapsed ${s.elapsed_sec}s`;
    if (!['starting', 'running'].includes(s.status)) {
        clearInterval(pollTimer);
        document.getElementById('startBtn').disabled = false;
        document.getElementById('stopBtn').disabled = true;
        if (s.status === 'error') showAlert(s.error);
        if (s.has_result) { showResult(runId); loadRuns(); }
    }
}

async function loadRuns() {
    const r = await api('results').catch(() => ({results: []}));
    const rows = (r.results || []).map(x => `<tr style="cursor:pointer" onclick="showResult('${esc(x.run_id)}')">
        <td>${esc(x.created_at)}<br><small>${esc(x.run_id)}</small></td><td>${esc(x.video)}<br><small>${esc(x.mode)} · ${esc(x.gallery)} · t=${fmt(x.threshold)}</small></td>
        <td>${fmt(x.accuracy_pct, 1, '%')}</td><td>${fmt(x.far_pct, 1, '%')}</td><td>${fmt(x.frame_ms_mean, 0, ' ms')}</td></tr>`).join('');
    document.getElementById('runsTbl').innerHTML = '<thead><tr><th>Run</th><th>Video</th><th>Acc.</th><th>FAR</th><th>Frame</th></tr></thead><tbody>'
        + (rows || '<tr><td colspan="5">No saved runs yet.</td></tr>') + '</tbody>';
}

function kpi(label, v, suf = '%', d = 2) { return `<div class="bm-kpi"><small>${label}</small><b>${fmt(v, d, suf)}</b></div>`; }
function table(head, rows, hl) {
    return `<table class="bm-table"><thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.map((r, i) => `<tr class="${hl && hl(i) ? 'hl' : ''}">${r.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
}
function statRow(name, s, unit = 'ms') { return [name, s.n ?? 0, fmt(s.mean), fmt(s.p50), fmt(s.p95), fmt(s.p99), fmt(s.max)]; }

async function showResult(id) {
    const r = await api('result', {qs: `&run_id=${encodeURIComponent(id)}`});
    if (!r.ok) { showAlert(r.error || 'Result not found'); return; }
    const d = r.result, pf = d.performance || {}, tl = d.track_level || {};
    // Runs made with the improved engine (flip TTA + quality-weighted track template) are reported with its results
    const qp = (d.pipelines || {}).flip_tta_quality_template;
    if (qp) {
        d.face_level = qp.face_level; d.threshold_sweep = qp.threshold_sweep; d.leave_one_out_sweep = qp.leave_one_out_sweep;
        d.leave_one_out_impostor = qp.leave_one_out_impostor; d.face_level_by_size = qp.face_level_by_size; d.eer = qp.eer;
        d.rank1_closed_set_pct = qp.rank1_closed_set_pct;
        d.per_identity = (d.per_identity || []).map(p => { const c = (qp.per_identity || {})[p.pid] || {}; const n = Object.values(c).reduce((a, b) => a + b, 0);
            return Object.assign({}, p, {faces: n, correct: c.CORRECT || 0, wrong_id: c.WRONG_ID || 0, missed: c.MISSED || 0, impostor_accept: c.IMPOSTOR_ACCEPT || 0,
                correct_reject: c.CORRECT_REJECT || 0, accuracy_pct: n ? 100 * ((c.CORRECT || 0) + (c.CORRECT_REJECT || 0)) / n : null}); });
    }
    const fl = d.face_level || {};
    document.getElementById('resultCard').style.display = 'block';
    document.getElementById('resTitle').textContent = `${qp ? 'improved engine · ' : ''}${d.video.file} · ${d.mode} · gallery ${d.gallery.source} (${d.gallery.identities} ids / ${d.gallery.embeddings} emb.) · GT ${d.ground_truth || 'none'}`;
    document.getElementById('dlLinks').innerHTML = ['result.json', 'faces.csv', 'frames.csv'].map(f => `<a href="${API}?action=download&run_id=${encodeURIComponent(id)}&file=${f}">${f}</a>`).join(' · ');
    const e = d.eer || {};
    document.getElementById('kpis').innerHTML =
        kpi('Accuracy', fl.accuracy_pct) + kpi('Identification rate', fl.identification_rate_pct) + kpi('Precision', fl.precision_pct) +
        kpi('F1 score', fl.f1_pct) + kpi('FAR', fl.far_pct ?? (d.leave_one_out_impostor || {}).far_pct) + kpi('FRR', fl.frr_pct) + kpi('Mis-ID rate', fl.misidentification_pct) +
        kpi('Rank-1 (closed set)', d.rank1_closed_set_pct) + kpi('EER', e.eer_pct) + kpi('Faces evaluated', fl.genuine_faces + fl.impostor_faces, '', 0) +
        kpi('Mean frame time', (pf.frame_total_ms || {}).mean, ' ms', 1) + kpi('Processing FPS', pf.processing_fps, '', 1);

    const thr = fl.threshold;
    document.getElementById('paneSweep').innerHTML = table(['Threshold', 'Accuracy', 'Ident. rate', 'Precision', 'F1', 'FAR', 'FRR', 'Mis-ID', 'Correct', 'Wrong ID', 'Missed', 'Imp. accept', 'Corr. reject'],
        (d.threshold_sweep || []).map(s => [fmt(s.threshold), fmt(s.accuracy_pct), fmt(s.identification_rate_pct), fmt(s.precision_pct), fmt(s.f1_pct), fmt(s.far_pct), fmt(s.frr_pct), fmt(s.misidentification_pct), s.correct, s.wrong_id, s.missed, s.impostor_accept, s.correct_reject]),
        i => Math.abs((d.threshold_sweep[i] || {}).threshold - thr) < 1e-6)
        + ((d.leave_one_out_sweep || []).length ? '<h4 style="margin:1rem 0 .5rem">Leave-one-out open-set test (each enrolled face probed against the gallery without its own identity)</h4>' +
            table(['Threshold', 'Impostor probes', 'False accepts', 'FAR'], d.leave_one_out_sweep.map(s => [fmt(s.threshold), s.probes, s.false_accepts, fmt(s.far_pct)]),
                  i => Math.abs((d.leave_one_out_sweep[i] || {}).threshold - thr) < 1e-6) : '')
        + `<p class="bm-hint">EER ≈ ${fmt(e.eer_pct)}% at distance ${fmt(e.eer_threshold, 3)} · mean genuine distance ${fmt(e.genuine_dist_mean, 4)} vs impostor ${fmt(e.impostor_dist_mean, 4)}. Highlighted row = configured threshold.</p>`;

    const pill = o => `<span class="bm-pill ${/CORRECT/.test(o) && !/WRONG/.test(o) ? 'ok' : (/WRONG|FALSE/.test(o) ? 'bad' : (o === 'NO_GT' ? 'neu' : 'warn'))}">${esc(o)}</span>`;
    const persons = (d.persons || []).map(p => [esc(p.label), esc(p.matric || '—'), p.in_gallery ? 'registered' : 'not in gallery', p.tracks,
        p.in_gallery ? (p.recognised_correctly ? '<span class="bm-pill ok">yes</span>' : '<span class="bm-pill warn">no</span>') : '—',
        p.wrongly_accepted_as.length ? `<span class="bm-pill bad">${esc(p.wrongly_accepted_as.join(', '))}</span>` : '<span class="bm-pill ok">none</span>',
        p.unknown_alert ? (p.in_gallery ? '<span class="bm-pill bad">false alert</span>' : '<span class="bm-pill ok">raised</span>') : (p.in_gallery ? '—' : '<span class="bm-pill warn">not raised</span>'),
        fmt(p.first_recognition_s, 2, ' s')]);
    const tracks = (d.tracks || []).filter(t => t.attempts > 0).map(t => [t.crop ? `<img class="bm-crop" loading="lazy" src="${API}?action=crop&run_id=${encodeURIComponent(id)}&name=${encodeURIComponent(t.crop.split('/').pop())}">` : '',
        esc(t.track), esc(t.gt_label || '—'), `${t.first_frame}–${t.last_frame}`, t.attempts, t.max_face_px, esc(Object.entries(t.accepted).map(([k, v]) => `${k}×${v}`).join(', ') || 'Unknown'),
        fmt(t.time_to_recognise_s, 2, ' s'), t.unknown_alert ? 'yes' : '—', pill(t.outcome)]);
    document.getElementById('panePersons').innerHTML = '<h4 style="margin:.2rem 0 .5rem">Persons (ground truth)</h4>' +
        table(['Person', 'Matric', 'Gallery', 'Tracks', 'Recognised', 'Wrongly accepted as', 'Unknown alert', 'First recognition'], persons) +
        `<h4 style="margin:1rem 0 .5rem">Tracks (live-system behaviour, ${tl.tracks_with_attempts} recognised tracks, ${tl.unknown_alerts_raised} unknown alerts after de-duplication)</h4>` +
        table(['Face', 'Track', 'Ground truth', 'Frames', 'Attempts', 'Max px', 'Accepted as', 'Time to ID', 'Alert', 'Outcome'], tracks);

    document.getElementById('paneIds').innerHTML = table(['Identity', 'Matric', 'Gallery', 'Faces', 'Correct', 'Wrong ID', 'Missed', 'Imp. accept', 'Corr. reject', 'Accuracy', 'Mean dist. to own'],
        (d.per_identity || []).map(p => [esc(p.label), esc(p.matric || '—'), p.in_gallery ? 'yes' : 'no', p.faces, p.correct, p.wrong_id, p.missed, p.impostor_accept, p.correct_reject, fmt(p.accuracy_pct, 1, '%'), fmt(p.mean_dist_to_own, 4)]));

    document.getElementById('paneSize').innerHTML = table(['Face size', 'Genuine', 'Impostor', 'Accuracy', 'Ident. rate', 'FAR', 'Mis-ID'],
        Object.entries(d.face_level_by_size || {}).map(([k, s]) => [k, s.genuine_faces, s.impostor_faces, fmt(s.accuracy_pct), fmt(s.identification_rate_pct), fmt(s.far_pct), fmt(s.misidentification_pct)]));

    const pl = d.pipelines || {};
    const pnames = [['engine', 'Live engine'], ['flip_tta', '+ Flip TTA'], ['flip_tta_track_template', '+ Flip + plain template'], ['flip_tta_quality_template', '+ Flip + quality template (final)']];
    const prow = ([k, n]) => { const p = pl[k]; if (!p) return null; const f = p.face_level || {}, l = p.leave_one_out_impostor || {}, s = p.face_level_by_size || {};
        return [n, fmt(f.accuracy_pct), fmt(f.identification_rate_pct), fmt(f.far_pct), f.correct, f.wrong_id, f.missed,
                `${l.false_accepts ?? '–'}/${l.probes ?? '–'}`, fmt((s['32-63px'] || {}).identification_rate_pct), fmt((p.eer || {}).eer_pct)]; };
    const prows = pnames.map(prow).filter(Boolean);
    document.getElementById('panePipe').innerHTML = (pl.flip_tta_track_template
        ? table(['Pipeline', 'Accuracy', 'Ident.', 'FAR', 'Correct', 'Wrong', 'Missed', 'LOO false acc.', 'Ident. 32–63 px', 'EER'],
                prows, i => i === prows.length - 1) +
          `<p class="bm-hint">All pipelines use the same detector, gallery and distance threshold (${fmt(thr)}). Flip TTA averages the ArcFace embedding of the aligned face and its mirror image. ` +
          `The track templates average the flip-fused embeddings of the same IoU track seen so far (past frames only). The plain template weights every face equally; the final template weights each face by q = min(1, size/112)² and scores every identity with the better of the current frame and the template, so a person keeps being recognised when a single frame is small or blurred. ` +
          `Extra cost: ${fmt((d.flip_ms_per_face || {}).mean, 1)} ms per face on this machine.</p>`
        : '<p class="bm-hint">This run was made before the improved pipeline was added.</p>');

    const det = d.detection || {};
    document.getElementById('panePerf').innerHTML =
        table(['Stage', 'n', 'Mean', 'P50', 'P95', 'P99', 'Max'], [statRow('Face detection / frame (ms)', pf.detect_ms || {}), statRow('ArcFace embedding / face (ms)', pf.embed_ms_per_face || {}),
            statRow('Gallery matching / frame (ms)', pf.match_ms_per_frame || {}), statRow('Total pipeline / frame (ms)', pf.frame_total_ms || {}), statRow('End-to-end, publish → result (ms)', pf.end_to_end_ms || {})]) +
        '<h4 style="margin:1rem 0 .5rem">Frame time vs number of recognised faces</h4>' +
        table(['Faces in frame', 'Frames', 'Mean (ms)', 'P95 (ms)'], Object.entries(pf.frame_total_ms_by_faces || {}).map(([k, s]) => [k === '8' ? '8+' : k, s.n, fmt(s.mean), fmt(s.p95)])) +
        `<p class="bm-hint">Frames: ${pf.frames_in_video} in video · ${pf.frames_received} received · ${pf.frames_processed} processed · dropped ${fmt(pf.drop_pct, 1, '%')} · processing ${fmt(pf.processing_fps, 1)} FPS vs source ${pf.source_fps} FPS (×${fmt(pf.realtime_factor, 2)} real time) · wall ${pf.wall_time_s}s · CPU ${fmt(pf.cpu_util_pct, 0, '%')} of one core (${pf.cpu_cores} cores) · RSS ${pf.rss_mb} MB${pf.gpu ? ` · GPU ${esc(pf.gpu.name)} ${pf.gpu.mem_used_mb}/${pf.gpu.mem_total_mb} MB` : ''} · providers ${esc((pf.onnx_providers || []).join(', '))}</p>
         <p class="bm-hint">Detections ${det.detections} · recognised ${det.recognised_faces} · filtered ${esc(JSON.stringify(det.filtered || {}))} · labelled ${det.labelled_faces} · no ground truth ${det.no_gt_faces}${det.gt_detection_rate_pct != null ? ` · ground-truth faces detected ${det.gt_faces_detected}/${det.gt_faces_in_processed_frames} (${fmt(det.gt_detection_rate_pct)}%)` : ''}</p>`;
    document.getElementById('resultCard').scrollIntoView({behavior: 'smooth', block: 'start'});
}
init();
</script>
</body>
</html>
