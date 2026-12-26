<?php
    require_once "db.php";
    include "auth.php";

    $role = strtolower(trim($_SESSION['role'] ?? ''));
    if (!in_array($role, ['admin', 'administrator', 'invigilator', 'exam invigilator'], true)) {
        header("Location: homepage.php");
        exit();
    }

    ensure_camera_source_type_column($conn);
    $preselect_cam = intval($_GET['cam'] ?? 0);

    // Fetch all hardware cameras (plus allow selecting any camera if admin wants to test)
    $hw_cameras = [];
    $q = mysqli_query($conn, "
        SELECT c.camera_id, c.type, c.source_type, c.rtsp, c.operational_status, eh.location
        FROM camera c
        LEFT JOIN exam_hall eh ON c.exam_hall_id = eh.exam_hall_id
        WHERE LOWER(COALESCE(c.source_type, 'rtsp')) = 'hardware' OR c.rtsp LIKE 'hardware://%'
        ORDER BY eh.location ASC, c.camera_id ASC
    ");
    if ($q) {
        while ($row = mysqli_fetch_assoc($q)) {
            $hw_cameras[] = $row;
        }
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script src="js/psm/theme.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hardware Camera Node - Face Recognition Attendance</title>
    <link rel="stylesheet" href="css/layout.css">
    <link rel="stylesheet" href="css/psm/psm.css">
    <script src="js/sidebar.js"></script>
    <style>
        .node-grid {
            display: grid;
            grid-template-columns: minmax(320px, 400px) minmax(0, 1fr);
            gap: 1.5rem;
            align-items: start;
        }
        @media (max-width: 960px) {
            .node-grid { grid-template-columns: 1fr; }
        }
        .node-card {
            background: var(--psm-surface);
            border: 1px solid var(--psm-border);
            border-radius: 0.9rem;
            padding: 1.25rem;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .node-stage {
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
        .node-stage video {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: none;
        }
        .node-hud {
            position: absolute;
            top: 12px;
            left: 12px;
            display: flex;
            gap: 0.45rem;
            flex-wrap: wrap;
            z-index: 5;
        }
        .hud-pill {
            background: rgba(15, 23, 42, 0.82);
            color: #f8fafc;
            padding: 0.28rem 0.65rem;
            border-radius: 9999px;
            font-size: 0.74rem;
            font-weight: 700;
            backdrop-filter: blur(4px);
        }
        .hud-pill--live { background: rgba(16, 185, 129, 0.9); color: #ffffff; }
        .stats-strip {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 0.65rem;
            margin-top: 1rem;
        }
        .stat-mini {
            background: var(--psm-surface-2);
            border: 1px solid var(--psm-border);
            border-radius: 0.6rem;
            padding: 0.65rem 0.75rem;
            text-align: center;
        }
        .stat-mini__k { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: var(--psm-text-muted); }
        .stat-mini__v { font-size: 1.2rem; font-weight: 800; color: var(--psm-text); margin-top: 0.15rem; }
    </style>
</head>
<body>
    <div id="sidebarBackdrop" class="backdrop" onclick="closeNav()"></div>
    <?php include "sidebar.php"; ?>

    <div class="main-wrapper">
        <?php
            $page_title = "Hardware Camera Node";
            include "topbar.php";
        ?>
        <main class="content-area">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1.25rem;">
                <div>
                    <h1 style="margin: 0; font-size: 1.35rem; font-weight: 800; color: var(--psm-text);">Device Hardware Camera Node</h1>
                    <!-- <p style="margin: 0.25rem 0 0 0; font-size: 0.88rem; color: var(--psm-text-muted);">
                        Use your laptop webcam, USB webcam, or phone camera as a live exam hall camera over HTTPS (bypasses university WiFi RTSP blocks).
                    </p> -->
                </div>
                <?php if (in_array($role, ['admin', 'administrator'], true)): ?>
                    <a href="add-camera.php" class="psm-btn psm-btn--secondary">+ Add Hardware Camera Slot</a>
                <?php endif; ?>
            </div>

            <div id="nodeAlert" style="display: none; margin-bottom: 1rem;" class="psm-alert psm-alert--danger"></div>

            <?php if (empty($hw_cameras)): ?>
                <div class="node-card" style="text-align: center; padding: 2.5rem;">
                    <h3 style="margin: 0 0 0.5rem 0; color: var(--psm-text);">No Hardware Camera Slots Configured</h3>
                    <p style="color: var(--psm-text-muted); margin-bottom: 1.25rem;">
                        First add a camera with Source Type = <strong>Device Hardware Camera</strong> in Camera Management and assign it to an exam hall.
                    </p>
                    <?php if (in_array($role, ['admin', 'administrator'], true)): ?>
                        <a href="add-camera.php" class="psm-btn psm-btn--primary">Add Hardware Camera</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="node-grid">
                    <!-- LEFT: HARDWARE DETECTION & CONTROLS -->
                    <div class="node-card">
                        <h3 style="margin: 0 0 1rem 0; font-size: 1rem; font-weight: 700; color: var(--psm-text);">1. Camera Node Setup</h3>

                        <div class="psm-field">
                            <label class="psm-label" for="slotSelect">Registered Camera Slot</label>
                            <select id="slotSelect" class="psm-select">
                                <?php foreach ($hw_cameras as $c):
                                    $cid = intval($c['camera_id']);
                                    $hall = $c['location'] ?: 'Unassigned Hall';
                                    $rtype = ucfirst($c['type'] ?: 'attendance');
                                ?>
                                    <option value="<?= $cid ?>" <?= ($preselect_cam === $cid) ? 'selected' : '' ?>>
                                        CAM-<?= $cid ?> — <?= htmlspecialchars($hall) ?> (<?= htmlspecialchars($rtype) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="psm-field">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
                                <label class="psm-label" for="deviceSelect" style="margin: 0;">Detected Hardware Camera</label>
                                <button type="button" class="psm-btn psm-btn--ghost psm-btn--sm" onclick="detectCameras()" style="padding: 0.2rem 0.5rem; font-size: 0.76rem;">Rescan</button>
                            </div>
                            <select id="deviceSelect" class="psm-select">
                                <option value="">Click "Detect Hardware Cameras" below...</option>
                            </select>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; margin-bottom: 1rem;">
                            <div class="psm-field" style="margin: 0;">
                                <label class="psm-label" for="fpsSelect">Target FPS</label>
                                <select id="fpsSelect" class="psm-select">
                                    <option value="4">4 FPS (Slow WiFi)</option>
                                    <option value="6" selected>6 FPS (Low Latency)</option>
                                    <option value="15">10 FPS (Fast WiFi)</option>
                                </select>
                            </div>
                            <div class="psm-field" style="margin: 0;">
                                <label class="psm-label" for="resSelect">Resolution</label>
                                <select id="resSelect" class="psm-select">
                                    <option value="640x360" selected>640 × 360 (Fastest)</option>
                                    <option value="640x480">640 × 480 (Standard)</option>
                                    <option value="854x480">854 × 480 (Wide)</option>
                                </select>
                            </div>
                        </div>

                        <div style="display: flex; flex-direction: column; gap: 0.55rem;">
                            <button type="button" class="psm-btn psm-btn--secondary" id="btnDetect" onclick="detectCameras()" style="width: 100%; justify-content: center;">
                                Detect Hardware Cameras
                            </button>
                            <button type="button" class="psm-btn psm-btn--primary" id="btnStart" onclick="startStreaming()" style="width: 100%; justify-content: center;">
                                Start Streaming to AI Engine
                            </button>
                            <button type="button" class="psm-btn psm-btn--danger" id="btnStop" onclick="stopStreaming()" disabled style="width: 100%; justify-content: center;">
                                Stop Streaming
                            </button>
                        </div>

                        <p style="margin: 0.9rem 0 0 0; font-size: 0.78rem; color: var(--psm-text-muted); line-height: 1.45;">
                            Keep this tab open and visible while the exam session is active. 
                            <!-- Frames are streamed over HTTPS directly into the AI engine and appear live in <strong>View Exam Session</strong>. -->
                        </p>
                    </div>

                    <!-- RIGHT: LIVE PREVIEW & TELEMETRY -->
                    <div class="node-card">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.85rem;">
                            <h3 style="margin: 0; font-size: 1rem; font-weight: 700; color: var(--psm-text);">2. Live Camera Broadcast</h3>
                            <div style="display: flex; align-items: center; gap: 0.4rem;">
                                <button type="button" class="psm-btn psm-btn--ghost psm-btn--sm" id="btnPopout" onclick="openPopoutWindow()" title="Keep streaming at full FPS in a separate mini window while using other tabs" style="font-size: 0.74rem; padding: 0.25rem 0.55rem;">Pop-out Window</button>
                                <button type="button" class="psm-btn psm-btn--ghost psm-btn--sm" id="btnPip" onclick="togglePiP()" disabled title="Keep video decoding active in background tabs via Picture-in-Picture" style="font-size: 0.74rem; padding: 0.25rem 0.55rem;">PiP</button>
                                <span id="streamStatusBadge" class="psm-badge psm-badge--subtle">OFFLINE</span>
                            </div>
                        </div>

                        <div class="node-stage">
                            <div class="node-hud">
                                <span id="hudLivePill" class="hud-pill">IDLE</span>
                                <span id="hudResPill" class="hud-pill" style="display: none;">-</span>
                            </div>
                            <video id="localVideo" autoplay playsinline muted></video>
                            <div id="stagePlaceholder" style="text-align: center; color: #94a3b8; padding: 1.5rem;">
                                <svg fill="none" stroke="currentColor" viewBox="0 0 24 24" width="44" height="44" style="opacity: 0.5; margin-bottom: 0.5rem;"><rect x="3" y="7" width="12" height="10" rx="2" stroke-width="1.6"/><path d="m15 11 5-3v8l-5-3" stroke-width="1.6" stroke-linejoin="round"/></svg>
                                <div style="font-weight: 600; color: #e2e8f0;">Hardware Camera Idle</div>
                                <div style="font-size: 0.82rem; margin-top: 0.2rem;">Detect your camera and click <strong>Start Streaming</strong>.</div>
                            </div>
                        </div>

                        <div class="stats-strip">
                            <div class="stat-mini">
                                <div class="stat-mini__k">Actual FPS</div>
                                <div class="stat-mini__v" id="statFps">0.0</div>
                            </div>
                            <div class="stat-mini">
                                <div class="stat-mini__k">Upload Latency</div>
                                <div class="stat-mini__v" id="statLatency">-</div>
                            </div>
                            <div class="stat-mini">
                                <div class="stat-mini__k">Frames Sent</div>
                                <div class="stat-mini__v" id="statFrames">0</div>
                            </div>
                        </div>

                        <canvas id="captureCanvas" style="display: none;"></canvas>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script src="js/psm/ui.js"></script>
    <script>
        let mediaStream = null;
        let isStreaming = false;
        let activeCamId = 0;
        let framesSent = 0;
        let fpsWindowCount = 0;
        let fpsWindowStart = performance.now();
        let wakeLock = null;
        let tickerWorker = null;
        let inFlight = 0;
        const MAX_IN_FLIGHT = 2;

        function openPopoutWindow() {
            const camId = document.getElementById('slotSelect')?.value || '';
            const url = `hardware-camera-node.php${camId ? '?cam=' + encodeURIComponent(camId) : ''}`;
            window.open(url, 'psmHardwareCameraNode_' + camId, 'width=440,height=700,resizable=yes,scrollbars=yes');
        }

        async function togglePiP() {
            const video = document.getElementById('localVideo');
            if (!video || !document.pictureInPictureEnabled) return;
            try {
                if (document.pictureInPictureElement) {
                    await document.exitPictureInPicture();
                } else {
                    await video.requestPictureInPicture();
                }
            } catch (e) {}
        }

        function startWorkerTicker(intervalMs) {
            stopWorkerTicker();
            // Web Worker timers are NOT throttled to 1 FPS when the browser tab goes to the background
            const workerCode = `
                let timer = null;
                self.onmessage = function(e) {
                    if (e.data && e.data.cmd === 'start') {
                        if (timer) clearInterval(timer);
                        timer = setInterval(() => self.postMessage('tick'), e.data.intervalMs);
                    } else if (e.data && e.data.cmd === 'stop') {
                        if (timer) clearInterval(timer);
                        timer = null;
                    }
                };
            `;
            const blobUrl = URL.createObjectURL(new Blob([workerCode], { type: 'application/javascript' }));
            tickerWorker = new Worker(blobUrl);
            tickerWorker.onmessage = () => captureAndSendFrame();
            tickerWorker.postMessage({ cmd: 'start', intervalMs });
            tickerWorker._blobUrl = blobUrl;
        }

        function stopWorkerTicker() {
            if (tickerWorker) {
                try {
                    tickerWorker.postMessage({ cmd: 'stop' });
                    tickerWorker.terminate();
                    if (tickerWorker._blobUrl) URL.revokeObjectURL(tickerWorker._blobUrl);
                } catch (e) {}
                tickerWorker = null;
            }
        }

        function showNodeError(msg, isHtml = false) {
            const el = document.getElementById('nodeAlert');
            if (!el) return;
            if (!msg) { el.style.display = 'none'; return; }
            if (isHtml) {
                el.innerHTML = msg;
            } else {
                el.textContent = msg;
            }
            el.style.display = 'block';
        }

        function copyCurrentOrigin(btn) {
            const origin = window.location.origin;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(origin).then(() => {
                    btn.textContent = 'Copied!';
                    setTimeout(() => btn.textContent = 'Copy URL', 1500);
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = origin;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                btn.textContent = 'Copied!';
                setTimeout(() => btn.textContent = 'Copy URL', 1500);
            }
        }

        async function detectCameras() {
            showNodeError('');
            const sel = document.getElementById('deviceSelect');
            if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
                const origin = window.location.origin;
                showNodeError(
                    `<div style="line-height: 1.55;">
                        <strong>Browser blocked camera access on non-HTTPS URL (<code>${origin}</code>).</strong><br>
                            
                        </div>`,
                        true
                            // Browsers disable <code>navigator.mediaDevices</code> on plain HTTP LAN/hotspot IPs.<br>
                            // <div style="margin-top: 0.5rem; padding: 0.6rem 0.75rem; background: rgba(255,255,255,0.65); border-radius: 0.45rem; font-size: 0.84rem; color: #111827;">
                            //     <strong>Quick Fix (Chrome on Laptop / Android):</strong><br>
                            //     1. Open a new tab and go to: <code>chrome://flags/#unsafely-treat-insecure-origin-as-secure</code><br>
                            //     2. Set it to <strong>Enabled</strong> and paste: <code>${origin}</code>
                            //     <button type="button" onclick="copyCurrentOrigin(this)" style="margin-left: 6px; padding: 2px 8px; font-size: 0.75rem; border-radius: 4px; border: 1px solid #cbd5e1; background: #fff; cursor: pointer;">Copy URL</button><br>
                            //     3. Click <strong>Relaunch</strong>, then return to this page.<br>
                            //     <span style="color: #4b5563;">(Or access via <code>https://www.uthm-psm.com</code> / <code>http://localhost:8888</code> on the host PC.)</span>
                            // </div>
                );
                return;
            }
            sel.innerHTML = '<option value="">Scanning hardware cameras...</option>';
            try {
                // Briefly request permission so browser reveals real hardware labels
                if (!mediaStream) {
                    const tmp = await navigator.mediaDevices.getUserMedia({ video: true });
                    tmp.getTracks().forEach(t => t.stop());
                }
                const devices = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
                sel.innerHTML = '';
                if (!devices.length) {
                    sel.innerHTML = '<option value="">No hardware cameras detected</option>';
                    showNodeError('No camera hardware detected on this device.');
                    return;
                }
                devices.forEach((d, idx) => {
                    const opt = document.createElement('option');
                    opt.value = d.deviceId;
                    opt.textContent = d.label || `Camera Device #${idx + 1}`;
                    sel.appendChild(opt);
                });
            } catch (err) {
                sel.innerHTML = '<option value="">Camera permission denied</option>';
                showNodeError('Camera permission denied or camera is in use: ' + err.message);
            }
        }

        async function startStreaming() {
            showNodeError('');
            const slotSel = document.getElementById('slotSelect');
            const devSel = document.getElementById('deviceSelect');
            if (!slotSel || !slotSel.value) return;

            if (!devSel.value) {
                await detectCameras();
                if (!devSel.value) return;
            }

            const [reqW, reqH] = (document.getElementById('resSelect').value || '640x360').split('x').map(Number);
            activeCamId = parseInt(slotSel.value, 10);

            try {
                mediaStream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        deviceId: { exact: devSel.value },
                        width: { ideal: reqW },
                        height: { ideal: reqH },
                        frameRate: { ideal: 15, max: 24 }
                    },
                    audio: false
                });
            } catch (err) {
                showNodeError('Could not open selected hardware camera: ' + err.message);
                return;
            }

            const video = document.getElementById('localVideo');
            video.srcObject = mediaStream;
            video.style.display = 'block';
            document.getElementById('stagePlaceholder').style.display = 'none';
            await video.play();

            isStreaming = true;
            framesSent = 0;
            fpsWindowCount = 0;
            fpsWindowStart = performance.now();

            document.getElementById('btnStart').disabled = true;
            document.getElementById('btnStop').disabled = false;
            const btnPip = document.getElementById('btnPip');
            if (btnPip && document.pictureInPictureEnabled) btnPip.disabled = false;
            slotSel.disabled = true;
            devSel.disabled = true;

            const badge = document.getElementById('streamStatusBadge');
            badge.textContent = 'STREAMING LIVE';
            badge.className = 'psm-badge psm-badge--success';

            const hudLive = document.getElementById('hudLivePill');
            hudLive.textContent = `LIVE • CAM-${activeCamId}`;
            hudLive.classList.add('hud-pill--live');

            const hudRes = document.getElementById('hudResPill');
            hudRes.style.display = 'inline-block';
            hudRes.textContent = `${video.videoWidth}×${video.videoHeight}`;

            if ('wakeLock' in navigator) {
                try { wakeLock = await navigator.wakeLock.request('screen'); } catch (e) {}
            }

            const targetFps = parseInt(document.getElementById('fpsSelect').value, 10) || 6;
            startWorkerTicker(Math.max(60, Math.round(1000 / targetFps)));
        }

        async function captureAndSendFrame() {
            if (!isStreaming || inFlight >= MAX_IN_FLIGHT) return;
            const video = document.getElementById('localVideo');
            const canvas = document.getElementById('captureCanvas');
            const ctx = canvas.getContext('2d', { alpha: false });
            const [maxW, maxH] = (document.getElementById('resSelect').value || '640x360').split('x').map(Number);

            if (video.videoWidth <= 0 || video.videoHeight <= 0) return;

            const scale = Math.min(1, maxW / video.videoWidth, maxH / video.videoHeight);
            const outW = Math.max(320, Math.round(video.videoWidth * scale));
            const outH = Math.max(240, Math.round(video.videoHeight * scale));
            if (canvas.width !== outW || canvas.height !== outH) {
                canvas.width = outW;
                canvas.height = outH;
            }
            ctx.drawImage(video, 0, 0, outW, outH);

            inFlight++;
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.60));
            if (!blob || !isStreaming) {
                inFlight = Math.max(0, inFlight - 1);
                return;
            }

            const sendStart = performance.now();
            const ctrl = new AbortController();
            const abortTimer = setTimeout(() => ctrl.abort(), 1400);

            fetch(`api/api-camera-ingest.php?action=frame&cam_id=${activeCamId}`, {
                method: 'POST',
                headers: { 'Content-Type': 'image/jpeg' },
                body: blob,
                signal: ctrl.signal
            }).then(async (res) => {
                clearTimeout(abortTimer);
                const latency = Math.round(performance.now() - sendStart);
                if (res.ok) {
                    framesSent++;
                    fpsWindowCount++;
                    const kb = Math.round(blob.size / 1024);
                    document.getElementById('statFrames').textContent = `${framesSent} (${kb}KB)`;
                    document.getElementById('statLatency').textContent = `${latency} ms`;
                    const elapsed = (performance.now() - fpsWindowStart) / 1000;
                    if (elapsed >= 1.0) {
                        document.getElementById('statFps').textContent = (fpsWindowCount / elapsed).toFixed(1);
                        fpsWindowCount = 0;
                        fpsWindowStart = performance.now();
                    }
                    showNodeError('');
                } else {
                    const errJson = await res.json().catch(() => ({}));
                    showNodeError(errJson.error || `Server error HTTP ${res.status}`);
                }
            }).catch((e) => {
                clearTimeout(abortTimer);
                if (e.name !== 'AbortError') {
                    showNodeError('Network error sending frame: ' + e.message);
                }
            }).finally(() => {
                inFlight = Math.max(0, inFlight - 1);
            });
        }

        document.addEventListener('change', (ev) => {
            if (ev.target && ev.target.id === 'fpsSelect' && isStreaming) {
                const targetFps = parseInt(ev.target.value, 10) || 6;
                startWorkerTicker(Math.max(60, Math.round(1000 / targetFps)));
            }
        });

        async function stopStreaming() {
            isStreaming = false;
            stopWorkerTicker();
            inFlight = 0;
            if (document.pictureInPictureElement) {
                try { await document.exitPictureInPicture(); } catch (e) {}
            }
            const btnPip = document.getElementById('btnPip');
            if (btnPip) btnPip.disabled = true;
            if (mediaStream) {
                mediaStream.getTracks().forEach(t => t.stop());
                mediaStream = null;
            }
            if (wakeLock) {
                try { await wakeLock.release(); } catch (e) {}
                wakeLock = null;
            }

            const video = document.getElementById('localVideo');
            video.srcObject = null;
            video.style.display = 'none';
            document.getElementById('stagePlaceholder').style.display = 'block';

            document.getElementById('btnStart').disabled = false;
            document.getElementById('btnStop').disabled = true;
            document.getElementById('slotSelect').disabled = false;
            document.getElementById('deviceSelect').disabled = false;

            const badge = document.getElementById('streamStatusBadge');
            badge.textContent = 'OFFLINE';
            badge.className = 'psm-badge psm-badge--subtle';

            const hudLive = document.getElementById('hudLivePill');
            hudLive.textContent = 'IDLE';
            hudLive.classList.remove('hud-pill--live');
            document.getElementById('hudResPill').style.display = 'none';
            document.getElementById('statFps').textContent = '0.0';

            if (activeCamId > 0) {
                fetch(`api/api-camera-ingest.php?action=stop&cam_id=${activeCamId}`, { method: 'POST' }).catch(() => {});
            }
        }

        window.addEventListener('beforeunload', () => {
            if (isStreaming && activeCamId > 0 && navigator.sendBeacon) {
                navigator.sendBeacon(`api/api-camera-ingest.php?action=stop&cam_id=${activeCamId}`);
            }
        });

        document.addEventListener('DOMContentLoaded', () => {
            if (document.getElementById('deviceSelect')) {
                detectCameras();
            }
        });
    </script>
</body>
</html>
