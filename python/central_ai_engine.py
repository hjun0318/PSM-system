import os
# Force TCP transport for RTSP cameras (e.g. Tapo C225) inside Docker bridge networks
# while keeping low latency and enough probe/analyze window for H.264/H.265 headers.
os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = (
    "rtsp_transport;tcp|"
    "fflags;nobuffer|"
    "flags;low_delay|"
    "analyzeduration;500000|"
    "probesize;500000|"
    "rw_timeout;5000000"
)

import cv2
import numpy as np
import mariadb
import time
import threading
import sys
import json
import ast
import uuid
from queue import Queue, Empty
from insightface.app import FaceAnalysis
from insightface.app.common import Face
from flask import Flask, Response, request, jsonify

# ==========================================
# 0. CONSTANTS & GLOBALS
# ==========================================
FLASK_PORT = 5005
TARGET_DETECT_WIDTH = 640
DET_INTERVAL = 1
DET_CONF_THRESHOLD = 0.55
ALERT_DET_CONF_THRESHOLD = 0.70
MIN_FACE_SIZE_PX = 32
ALERT_MIN_FACE_SIZE_PX = 64
FRAME_EDGE_MARGIN_PX = 6
MIN_RECOGNIZE_SHARPNESS = 15.0
BLUR_SHARPNESS_THRESHOLD = 32.0
ALERT_MIN_SHARPNESS = 45.0
MAX_WAIT_BEFORE_PUSH = 0.0
UNKNOWN_CONFIRM_STRIKES = 4
IOU_MATCH_THRESHOLD = 0.45
TRACK_STALE_FRAMES = 2
RECOGNITION_QUEUE_MAXSIZE = 128
RECOGNITION_WORKERS = 4
RECOGNITION_DISTANCE_THRESHOLD = 0.55
STREAM_MAX_WIDTH = 640
STREAM_FRAME_INTERVAL = 0.125

active_cameras = {}          # cam_id -> {"stream": stream_obj, "tracker": tracker_obj, "hall_id": hall_id}
demo_video_overrides = {}    # cam_id -> {"video_file": str, "video_path": str, "loop": bool}
demo_override_lock = threading.Lock()
global_raw_frames = {}       # cam_id -> raw numpy frame
global_frame_seqs = {}       # cam_id -> monotonic int frame sequence
global_tracking_state = {}   # cam_id -> list of (bbox, color, label)
frame_locks = {}             # cam_id -> threading.Lock
state_lock = threading.Lock()
camera_dict_lock = threading.Lock()
stream_jpeg_cache = {}       # cam_id -> {"key": tuple, "bytes": bytes}
stream_cache_lock = threading.Lock()

hall_session_cache = {}      # hall_id -> {"active_sessions": [...], "students": {matric_id: [...]}}
session_cache_lock = threading.Lock()
hall_alert_devices_cache = {}  # hall_id -> list of {"device_id", "ip_address", "port", "api_token"}
alert_device_cache_lock = threading.Lock()
hall_buzzer_last_triggered = {}  # hall_id -> float timestamp
BUZZER_COOLDOWN_SEC = 5.0

recognition_queue = Queue(maxsize=RECOGNITION_QUEUE_MAXSIZE)
identity_cache = {}
unknown_track_strikes = {}   # track_id -> {"count": int, "last_time": float}
cache_lock = threading.Lock()

marked_students = set()
marked_students_lock = threading.Lock()

ENGINE_START_TIME = time.time()
ABSENCE_GAP_FOR_LEAVE_SEC = 10.0
COOLDOWN_AFTER_TRANSITION_SEC = 15.0
MIN_AWAY_FOR_RETURN_SEC = 12
MIN_EXAM_STAY_BEFORE_LEAVE_SEC = 60.0
MIN_ATTENDANCE_LEAVE_GAP_SEC = 10.0
UNKNOWN_DEDUP_COSINE_DIST = 0.48

best_verified_quality = {}       # (s_id, matric_id) -> float (sharpness)
alerted_unauthorized = {}        # (s_id, matric_id) -> float (timestamp)
recent_unknown_alerts = []       # list of {"session_id": int, "emb": vector, "time": timestamp}
unknown_capture_seq = 0
clarity_lock = threading.Lock()

hall_camera_started_at = {}      # hall_id -> float (timestamp when hall camera stream was started)
hall_student_last_seen = {}      # (hall_id, matric_id) -> float (last frame timestamp seen in hall cameras)
student_presence_state = {}      # (s_id, matric_id) -> {"last_seen": float, "last_transition": float}
presence_lock = threading.Lock()
student_locks = {}               # (s_id, matric_id) -> threading.Lock
student_locks_guard = threading.Lock()

def get_student_lock(session_id, matric_id):
    """Return a per-(session, student) lock so DB ops for different students run concurrently."""
    key = (session_id, matric_id)
    with student_locks_guard:
        lock = student_locks.get(key)
        if lock is None:
            lock = threading.Lock()
            student_locks[key] = lock
        return lock

def send_db_notification(cursor, user_id, message, notif_type="Notice"):
    try:
        cursor.execute("INSERT INTO notification (user_id, message, type, created_at, is_read) VALUES (?, ?, ?, NOW(), 0)",
                       (user_id, message, notif_type))
    except Exception as e:
        print(f"[NOTIF ERROR] {e}", flush=True)

def notify_invigilators(cursor, session_id, message, notif_type="Security Alert"):
    notify_hall_invigilators(cursor, [session_id], message, notif_type)

def trigger_hall_alert_devices(hall_id, alert_type="unknown"):
    """Non-blocking LAN HTTP push to all active, unmuted ESP32 alert_device buzzers in hall_id."""
    if not hall_id:
        return
    now = time.time()
    with alert_device_cache_lock:
        last_ts = hall_buzzer_last_triggered.get(hall_id, 0.0)
        if now - last_ts < BUZZER_COOLDOWN_SEC:
            return
        devices = list(hall_alert_devices_cache.get(hall_id, []))
        if not devices:
            return
        hall_buzzer_last_triggered[hall_id] = now

    def _dispatch():
        import urllib.parse
        import urllib.request
        for dev in devices:
            ip = (dev.get("ip_address") or "").strip()
            port = int(dev.get("port") or 80)
            token = dev.get("api_token") or ""
            if not ip:
                continue
            url = f"http://{ip}:{port}/buzz?type={urllib.parse.quote(alert_type)}"
            try:
                req = urllib.request.Request(
                    url,
                    data=b"",
                    headers={"X-Device-Token": token},
                    method="POST"
                )
                with urllib.request.urlopen(req, timeout=2):
                    pass
                print(f"[ALERT DEVICE] Triggered DEV-{dev.get('device_id')} ({ip}:{port}) in Hall {hall_id} ({alert_type})", flush=True)
            except Exception as err:
                print(f"[ALERT DEVICE] Failed DEV-{dev.get('device_id')} ({ip}:{port}) in Hall {hall_id}: {err}", flush=True)

    threading.Thread(target=_dispatch, daemon=True).start()

def notify_hall_invigilators(cursor, session_ids, message, notif_type="Security Alert"):
    """Notify invigilators across one or more concurrent sessions in a hall plus admins, deduplicated per user_id."""
    if not session_ids:
        return
    try:
        notified_uids = set()
        placeholders = ",".join(["?"] * len(session_ids))
        cursor.execute(f"""
            SELECT DISTINCT i.user_id 
            FROM session_invigilator si 
            JOIN invigilator i ON si.invigilator_id = i.invigilator_id 
            WHERE si.session_id IN ({placeholders})
        """, tuple(session_ids))
        for row in cursor.fetchall():
            if row[0] not in notified_uids:
                notified_uids.add(row[0])
                send_db_notification(cursor, row[0], message, notif_type)
        cursor.execute("SELECT user_id FROM users WHERE LOWER(role) IN ('admin', 'administrator')")
        for row in cursor.fetchall():
            if row[0] not in notified_uids:
                notified_uids.add(row[0])
                send_db_notification(cursor, row[0], message, notif_type)
    except Exception as e:
        print(f"[NOTIF INVIG ERROR] {e}", flush=True)

embeddings_matrix = None      
embedding_names = []
embedding_matrics = []
embedding_user_ids = []
embeddings_lock = threading.Lock()

flask_app = Flask(__name__)

# ==========================================
# 1. INITIALIZE ENGINE (Loaded ONCE)
# ==========================================
print("Loading Central AI Engine...", flush=True)
try:
    providers = [
        ('CUDAExecutionProvider', {
            'device_id': 0,
            'arena_extend_strategy': 'kNextPowerOfTwo',
            'cudnn_conv_algo_search': 'HEURISTIC',
            'do_copy_in_default_stream': True,
        }),
        'CPUExecutionProvider'
    ]
    try:
        app = FaceAnalysis(name='buffalo_l', providers=providers)
    except Exception:
        app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider', 'CPUExecutionProvider'])

    app.prepare(ctx_id=0, det_size=(640, 640))
    detector_model = app.models['detection']
    recognition_model = app.models['recognition']
    print("AI Models Loaded Successfully.", flush=True)
except Exception as e:
    print(f"Critical error loading AI: {e}", flush=True)
    sys.exit(1)

# ==========================================
# 2. HELPER FUNCTIONS
# ==========================================
def compute_iou(boxA, boxB):
    xA, yA = max(boxA[0], boxB[0]), max(boxA[1], boxB[1])
    xB, yB = min(boxA[2], boxB[2]), min(boxA[3], boxB[3])
    interArea = max(0, xB - xA) * max(0, yB - yA)
    if interArea == 0: return 0.0
    boxAArea = max(0, (boxA[2] - boxA[0])) * max(0, (boxA[3] - boxA[1]))
    boxBArea = max(0, (boxB[2] - boxB[0])) * max(0, (boxB[3] - boxB[1]))
    denom = float(boxAArea + boxBArea - interArea)
    return interArea / denom if denom > 0 else 0.0

class SimpleIOUTracker:
    def __init__(self, cam_id):
        self.cam_id = cam_id
        self.tracks = {}
        self.next_id = 0

    def update(self, detections, frame_idx):
        assigned = []
        used_track_ids = set()
        for bbox, kps, conf in detections:
            best_iou, best_tid = 0.0, None
            for tid, t in self.tracks.items():
                if tid in used_track_ids: continue
                iou = compute_iou(bbox, t["bbox"])
                if iou > best_iou:
                    best_iou, best_tid = iou, tid
            tid = best_tid if best_iou >= IOU_MATCH_THRESHOLD else f"c{self.cam_id}_t{self.next_id}"
            if best_iou < IOU_MATCH_THRESHOLD: self.next_id += 1
            used_track_ids.add(tid)
            self.tracks[tid] = {"bbox": bbox, "last_frame": frame_idx}
            assigned.append((tid, bbox, kps, conf))
        stale = [tid for tid, t in self.tracks.items() if frame_idx - t["last_frame"] > TRACK_STALE_FRAMES]
        for tid in stale: del self.tracks[tid]
        return assigned

def compute_sharpness(gray_crop):
    if gray_crop is None or gray_crop.size == 0: return 0.0
    return float(cv2.Laplacian(gray_crop, cv2.CV_64F).var())

def is_valid_face_geometry(bbox_raw, kps_raw, frame_w, frame_h):
    """Validate that a detection is a full, unclipped, anatomically plausible face (rejects hands, shirts, partial edge entries)."""
    x1, y1, x2, y2 = bbox_raw
    fw = x2 - x1
    fh = y2 - y1
    if fw < MIN_FACE_SIZE_PX or fh < MIN_FACE_SIZE_PX:
        return False, "Too Far"

    # Reject faces partially cut off at the frame border (just walking into view)
    if x1 < FRAME_EDGE_MARGIN_PX or y1 < FRAME_EDGE_MARGIN_PX or x2 > (frame_w - FRAME_EDGE_MARGIN_PX) or y2 > (frame_h - FRAME_EDGE_MARGIN_PX):
        return False, "Entering Frame"

    # Reject unnatural aspect ratios (hands, arms, shirt folds)
    aspect = fw / float(fh)
    if aspect < 0.50 or aspect > 1.45:
        return False, "Invalid Pose"

    # Validate 5-point landmarks: [left_eye, right_eye, nose, left_mouth, right_mouth]
    if kps_raw is None or len(kps_raw) < 5:
        return False, "Invalid Pose"

    tol_x = fw * 0.18
    tol_y = fh * 0.18
    for kx, ky in kps_raw[:5]:
        if kx < (x1 - tol_x) or kx > (x2 + tol_x) or ky < (y1 - tol_y) or ky > (y2 + tol_y):
            return False, "Invalid Pose"

    le, re, nose, lm, rm = kps_raw[:5]
    avg_eye_y = (float(le[1]) + float(re[1])) * 0.5
    avg_mouth_y = (float(lm[1]) + float(rm[1])) * 0.5
    nose_y = float(nose[1])
    if not (avg_eye_y < nose_y < avg_mouth_y):
        return False, "Invalid Pose"

    eye_dist = float(np.hypot(float(re[0]) - float(le[0]), float(re[1]) - float(le[1])))
    if eye_dist < fw * 0.15:
        return False, "Turn Front"

    return True, "OK"

def parse_stored_vector(raw):
    if raw is None: return None
    if isinstance(raw, (bytes, bytearray)): return np.frombuffer(raw, dtype=np.float32)
    if isinstance(raw, str):
        try: return np.array(json.loads(raw), dtype=np.float32)
        except Exception: return np.array(ast.literal_eval(raw), dtype=np.float32)
    return np.array(raw, dtype=np.float32)

def reload_embeddings():
    global embeddings_matrix, embedding_names, embedding_matrics, embedding_user_ids
    try:
        # FIX: Added autocommit=True to ensure fresh data
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cursor = conn.cursor()
        cursor.execute("SELECT u.name, s.matric_id, u.user_id, fe.face_embedding FROM facial_embedding fe INNER JOIN users u ON fe.user_id = u.user_id INNER JOIN student s ON u.user_id = s.user_id")
        rows = cursor.fetchall()
        conn.close()
    except mariadb.Error: return False

    names, matrics, uids, vectors = [], [], [], []
    for name, matric_id, user_id, emb_raw in rows:
        vec = parse_stored_vector(emb_raw)
        if vec is None or vec.size == 0: continue
        norm = np.linalg.norm(vec)
        if norm == 0: continue
        vectors.append(vec / norm)
        names.append(name), matrics.append(matric_id), uids.append(user_id)

    if vectors:
        with embeddings_lock:
            embeddings_matrix = np.vstack(vectors).astype(np.float32)
            embedding_names, embedding_matrics, embedding_user_ids = names, matrics, uids
    return True

def query_best_match_inmemory(live_vector, distance_threshold):
    with embeddings_lock:
        if embeddings_matrix is None or embeddings_matrix.shape[0] == 0:
            return "Unknown", None, float('inf'), None
        norm = np.linalg.norm(live_vector)
        if norm == 0: return "Unknown", None, float('inf'), None
        sims = embeddings_matrix @ (live_vector / norm)
        best_idx = int(np.argmax(sims))
        distance = 1.0 - float(sims[best_idx])
        if distance <= distance_threshold:
            return embedding_names[best_idx], embedding_matrics[best_idx], distance, embedding_user_ids[best_idx]
        return "Unknown", None, float('inf'), None

# ==========================================
# 3. VIDEO STREAM CLASS
# ==========================================
class WirelessVideoStream:
    def __init__(self, cam_id, src):
        self.cam_id = cam_id
        self.src = src
        self.started = True
        self.stream = None
        frame_locks[cam_id] = threading.Lock()
        global_tracking_state[cam_id] = []

        print(f"[CAMERA {cam_id}] Spawning stream reader thread: {self.src}", flush=True)
        threading.Thread(target=self.update, daemon=True).start()

    def _open_capture(self):
        cap = cv2.VideoCapture(self.src, cv2.CAP_FFMPEG)
        if cap.isOpened():
            cap.set(cv2.CAP_PROP_BUFFERSIZE, 1)
            return cap
        cap.release()
        # Fallback to default backend for non-FFMPEG sources
        cap = cv2.VideoCapture(self.src)
        if cap.isOpened():
            cap.set(cv2.CAP_PROP_BUFFERSIZE, 1)
            return cap
        cap.release()
        return None

    def update(self):
        fail_count = 0
        while self.started:
            try:
                if self.stream is None or not self.stream.isOpened():
                    print(f"[CAMERA {self.cam_id}] Connecting to stream: {self.src}", flush=True)
                    self.stream = self._open_capture()
                    if self.stream is None:
                        print(f"[CAMERA {self.cam_id}] Failed to open stream; retrying in 2s...", flush=True)
                        time.sleep(2.0)
                        continue
                    print(f"[CAMERA {self.cam_id}] Successfully opened stream! Reading frames...", flush=True)
                    fail_count = 0

                ret, frame = self.stream.read()
                if not ret or frame is None:
                    fail_count += 1
                    if fail_count > 30:
                        print(f"[CAMERA {self.cam_id}] Stream read dropped; reconnecting...", flush=True)
                        if self.stream:
                            self.stream.release()
                            self.stream = None
                        time.sleep(1.0)
                        fail_count = 0
                    else:
                        time.sleep(0.05)
                    continue
                fail_count = 0
                h, w = frame.shape[:2]
                if w > 1080:
                    scale = 1080.0 / w
                    frame = cv2.resize(frame, (1080, int(h * scale)), interpolation=cv2.INTER_AREA)
                with frame_locks[self.cam_id]:
                    global_raw_frames[self.cam_id] = frame
                    global_frame_seqs[self.cam_id] = global_frame_seqs.get(self.cam_id, 0) + 1
            except Exception as e:
                print(f"[CAMERA {self.cam_id}] Read error: {e}", flush=True)
                time.sleep(0.2)
                
        # FIX: Safely release the stream inside its own thread to prevent Segfault 139
        if self.stream:
            self.stream.release()
            self.stream = None
            print(f"[CAMERA {self.cam_id}] Stream safely closed.", flush=True)

    def stop(self):
        # FIX: Simply set the flag to false. Do not forcefully call release() here.
        self.started = False


class DemoVideoStream:
    """Temporary Demo Mode: Plays an uploaded .mp4 file into a live camera slot under manual Play/Pause/Replay control
    so full real-time recognition, attendance, security alerts, and ESP32 buzzers fire exactly when you press Play."""
    def __init__(self, cam_id, video_path, loop=False, autoplay=False):
        self.cam_id = cam_id
        self.video_path = video_path
        self.loop = loop
        self.started = True
        self.playing = bool(autoplay)
        self.ended = False
        self.seek_requested = False
        if cam_id not in frame_locks:
            frame_locks[cam_id] = threading.Lock()
        self.t = threading.Thread(target=self.update, daemon=True)
        self.t.start()

    def play(self):
        if self.ended:
            self.seek_requested = True
            self.ended = False
        self.playing = True

    def pause(self):
        self.playing = False

    def replay(self):
        self.seek_requested = True
        self.ended = False
        self.playing = True

    def is_paused(self):
        return (not self.playing) or self.ended

    def _publish_frame(self, frame, overlay_text=None):
        out = frame.copy()
        h, w = out.shape[:2]
        if w > 1080:
            scale = 1080.0 / w
            out = cv2.resize(out, (1080, int(h * scale)), interpolation=cv2.INTER_AREA)
        if overlay_text:
            cv2.rectangle(out, (10, out.shape[0] - 42), (min(out.shape[1] - 10, 440), out.shape[0] - 10), (15, 23, 42), -1)
            cv2.putText(out, overlay_text, (20, out.shape[0] - 20), cv2.FONT_HERSHEY_SIMPLEX, 0.58, (255, 255, 255), 2, cv2.LINE_AA)
        with frame_locks[self.cam_id]:
            global_raw_frames[self.cam_id] = out
            global_frame_seqs[self.cam_id] = global_frame_seqs.get(self.cam_id, 0) + 1

    def update(self):
        cap = cv2.VideoCapture(self.video_path)
        fps = cap.get(cv2.CAP_PROP_FPS)
        if not fps or fps <= 1.0 or fps > 120.0:
            fps = 25.0
        frame_dt = 1.0 / float(fps)
        last_frame = None

        # Pre-load Frame 0 so the preview is immediately visible while waiting for manual Play
        if cap.isOpened():
            ret0, f0 = cap.read()
            if ret0 and f0 is not None:
                last_frame = f0
                cap.set(cv2.CAP_PROP_POS_FRAMES, 0)
                if not self.playing:
                    self._publish_frame(last_frame, "DEMO READY - CLICK PLAY TO START")

        print(f"[DEMO VIDEO CAM {self.cam_id}] Loaded '{os.path.basename(self.video_path)}' @ {fps:.1f} FPS (autoplay={self.playing}, loop={self.loop})", flush=True)

        while self.started:
            t0 = time.time()
            if self.seek_requested:
                self.seek_requested = False
                self.ended = False
                if cap.isOpened():
                    cap.set(cv2.CAP_PROP_POS_FRAMES, 0)
                else:
                    cap = cv2.VideoCapture(self.video_path)
                print(f"[DEMO VIDEO CAM {self.cam_id}] Rewound to frame 0 (playing={self.playing}).", flush=True)

            if not self.playing:
                if last_frame is not None:
                    msg = "DEMO ENDED - CLICK REPLAY" if self.ended else "DEMO PAUSED - CLICK PLAY"
                    self._publish_frame(last_frame, msg)
                time.sleep(0.15)
                continue

            if not cap.isOpened():
                cap = cv2.VideoCapture(self.video_path)
                if not cap.isOpened():
                    time.sleep(1.0)
                    continue

            ret, frame = cap.read()
            if not ret or frame is None:
                if self.loop:
                    cap.set(cv2.CAP_PROP_POS_FRAMES, 0)
                    continue
                else:
                    self.playing = False
                    self.ended = True
                    if last_frame is not None:
                        self._publish_frame(last_frame, "DEMO ENDED - CLICK REPLAY")
                    print(f"[DEMO VIDEO CAM {self.cam_id}] Video ended (waiting for Replay).", flush=True)
                    time.sleep(0.15)
                    continue

            last_frame = frame
            self._publish_frame(frame, None)

            sleep_s = frame_dt - (time.time() - t0)
            if sleep_s > 0.002:
                time.sleep(sleep_s)

        cap.release()
        print(f"[DEMO VIDEO CAM {self.cam_id}] Stopped.", flush=True)

    def stop(self):
        self.started = False

# ==========================================
# 4. THREAD: CENTRAL CAMERA MANAGER
# ==========================================
def camera_manager_thread():
    """Polls the DB to see which halls have active exams and turns cameras on/off dynamically"""
    last_emb_reload = time.time()
    while True:
        try:
            # Auto-reload facial embeddings every 30s so newly registered students are recognized live without restarting
            if (time.time() - last_emb_reload) >= 30.0:
                reload_embeddings()
                last_emb_reload = time.time()

            # FIX: Added autocommit=True to ensure fresh data
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
            cursor = conn.cursor(dictionary=True)
            cursor.execute("SET time_zone = '+08:00'")

            cursor.execute("UPDATE exam_session SET status = 'Active' WHERE LOWER(status) = 'starting'")
            
            with demo_override_lock:
                demo_cam_ids = set(demo_video_overrides.keys())

            cursor.execute("""
                SELECT DISTINCT c.camera_id, c.rtsp, c.type, c.exam_hall_id,
                       COALESCE(c.source_type, 'rtsp') AS source_type,
                       LOWER(COALESCE(c.operational_status, 'offline')) AS op_status
                FROM camera c 
                JOIN hall_sitting hs ON c.exam_hall_id = hs.exam_hall_id
                JOIN exam_session es ON hs.sitting_id = es.sitting_id
                WHERE LOWER(es.status) IN ('active', 'starting', 'paused')
            """)
            required_cams = {}
            for row in cursor.fetchall():
                cid_r = row['camera_id']
                if row['op_status'] == 'active' or cid_r in demo_cam_ids:
                    required_cams[cid_r] = row

            # Auto-seed missing attendance_record rows for today's active/starting/paused/scheduled sessions
            # so auto-started sessions always have complete rosters ready for face recognition.
            try:
                cursor.execute("""
                    INSERT INTO attendance_record (session_id, matric_id, status)
                    SELECT es.session_id, rc.matric_id, 'Absent'
                    FROM exam_session es
                    JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                    JOIN registered_course rc ON rc.course_code = es.course_code
                    WHERE hs.exam_date = CURDATE()
                      AND LOWER(es.status) IN ('active', 'starting', 'paused', 'scheduled')
                      AND NOT EXISTS (
                          SELECT 1 FROM attendance_record ar
                          WHERE ar.session_id = es.session_id AND ar.matric_id = rc.matric_id
                      )
                """)
            except Exception as seed_e:
                print(f"[ENGINE] Attendance auto-seed warning: {seed_e}", flush=True)

            # Refresh in-memory hall session & enrolled student map so recognition workers avoid redundant SQL joins per frame
            now_epoch = time.time()
            new_hall_cache = {}
            cursor.execute("""
                SELECT hs.exam_hall_id, es.session_id, LOWER(es.status) as s_status
                FROM exam_session es
                JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                WHERE hs.exam_date = CURDATE()
                  AND LOWER(es.status) IN ('active', 'starting', 'paused', 'scheduled')
            """)
            for srow in cursor.fetchall():
                hid = srow['exam_hall_id']
                h_entry = new_hall_cache.setdefault(hid, {"active_sessions": [], "students": {}})
                if srow['s_status'] == 'active' and srow['session_id'] not in h_entry["active_sessions"]:
                    h_entry["active_sessions"].append(srow['session_id'])

            cursor.execute("""
                SELECT DISTINCT hs.exam_hall_id, ar.matric_id, es.session_id, LOWER(es.status) as s_status,
                       esat.seat_number, ar.status as a_status,
                       TIMESTAMPDIFF(SECOND, ar.timestamp, NOW()) as present_seconds,
                       (ar.leave_time IS NOT NULL) as has_left
                FROM exam_session es
                JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                JOIN attendance_record ar ON es.session_id = ar.session_id
                LEFT JOIN exam_seat esat ON es.session_id = esat.session_id AND ar.matric_id = esat.matric_id
                WHERE hs.exam_date = CURDATE()
                  AND LOWER(es.status) IN ('active', 'starting', 'paused', 'scheduled')
            """)
            for arow in cursor.fetchall():
                hid = arow['exam_hall_id']
                h_entry = new_hall_cache.setdefault(hid, {"active_sessions": [], "students": {}})
                p_secs = arow['present_seconds']
                present_at = (now_epoch - float(p_secs)) if p_secs is not None else None
                h_entry["students"].setdefault(arow['matric_id'], []).append([
                    arow['session_id'],
                    arow['s_status'],
                    arow['seat_number'],
                    arow['a_status'],
                    present_at,
                    bool(arow.get('has_left', 0))
                ])

            with session_cache_lock:
                hall_session_cache.clear()
                hall_session_cache.update(new_hall_cache)

            # Refresh in-memory hall ESP32 alert_device map (active & unmuted devices per hall)
            new_alert_devices = {}
            try:
                cursor.execute("""
                    SELECT device_id, exam_hall_id, ip_address, port, api_token
                    FROM alert_device
                    WHERE exam_hall_id IS NOT NULL
                      AND is_muted = 0
                      AND ip_address IS NOT NULL
                      AND ip_address != ''
                      AND (LOWER(operational_status) = 'active' OR last_seen >= DATE_SUB(NOW(), INTERVAL 45 SECOND))
                """)
                for drow in cursor.fetchall():
                    new_alert_devices.setdefault(drow['exam_hall_id'], []).append(drow)
            except Exception as ad_e:
                print(f"[ALERT DEVICE CACHE ERROR] {ad_e}", flush=True)

            with alert_device_cache_lock:
                hall_alert_devices_cache.clear()
                hall_alert_devices_cache.update(new_alert_devices)

            conn.close()

            with camera_dict_lock:
                current_cam_ids = list(active_cameras.keys())
                
                # Stop cameras that are no longer needed
                for cid in current_cam_ids:
                    if cid not in required_cams:
                        print(f"[ENGINE] Stopping Camera {cid}", flush=True)
                        if active_cameras[cid].get("stream") is not None:
                            active_cameras[cid]["stream"].stop()
                        del active_cameras[cid]
                        if cid in global_raw_frames: del global_raw_frames[cid]
                        if cid in global_frame_seqs: del global_frame_seqs[cid]
                        if cid in global_tracking_state: del global_tracking_state[cid]
                        with stream_cache_lock:
                            stream_jpeg_cache.pop(cid, None)

                # Clear hall startup timestamps for halls with no active cameras remaining
                active_halls_now = {c["hall_id"] for c in active_cameras.values()}
                for hid in list(hall_camera_started_at.keys()):
                    if hid not in active_halls_now:
                        del hall_camera_started_at[hid]

                # Start new cameras, hot-swap demo MP4 overrides, or refresh cam_type on active cameras
                with demo_override_lock:
                    overrides_snap = dict(demo_video_overrides)

                for cid, cdata in required_cams.items():
                    cam_type = (cdata.get('type') or 'attendance').strip().lower()
                    src_type = (cdata.get('source_type') or 'rtsp').strip().lower()
                    rtsp_val = (cdata.get('rtsp') or '').strip()
                    is_hw = (src_type == 'hardware' or rtsp_val.lower().startswith('hardware://'))
                    hid = cdata['exam_hall_id']
                    demo_cfg = overrides_snap.get(cid)

                    if demo_cfg is not None:
                        desired_file = demo_cfg["video_file"]
                        cur = active_cameras.get(cid)
                        if cur is None or cur.get("source_type") != "demo_video" or cur.get("demo_file") != desired_file:
                            if cur is not None and cur.get("stream") is not None:
                                cur["stream"].stop()
                            hall_camera_started_at.setdefault(hid, time.time())
                            print(f"[ENGINE] Activating Demo MP4 '{desired_file}' on Camera {cid} ({cam_type}) for Hall {hid}", flush=True)
                            active_cameras[cid] = {
                                "stream": DemoVideoStream(cid, demo_cfg["video_path"], loop=demo_cfg.get("loop", False), autoplay=demo_cfg.get("autoplay", False)),
                                "source_type": "demo_video",
                                "demo_file": desired_file,
                                "tracker": SimpleIOUTracker(cid),
                                "hall_id": hid,
                                "cam_type": cam_type
                            }
                        else:
                            cur["cam_type"] = cam_type
                        continue

                    # If previously running a demo video override and now cleared, restore real camera
                    if cid in active_cameras and active_cameras[cid].get("source_type") == "demo_video":
                        if active_cameras[cid].get("stream") is not None:
                            active_cameras[cid]["stream"].stop()
                        del active_cameras[cid]

                    if cid not in active_cameras:
                        hall_camera_started_at.setdefault(hid, time.time())
                        if is_hw:
                            print(f"[ENGINE] Activating Hardware Camera Node {cid} ({cam_type}) for Hall {hid}", flush=True)
                            if cid not in frame_locks:
                                frame_locks[cid] = threading.Lock()
                            active_cameras[cid] = {
                                "stream": None,
                                "source_type": "hardware",
                                "tracker": SimpleIOUTracker(cid),
                                "hall_id": hid,
                                "cam_type": cam_type
                            }
                        else:
                            print(f"[ENGINE] Starting RTSP Camera {cid} ({cam_type}) for Hall {hid}", flush=True)
                            active_cameras[cid] = {
                                "stream": WirelessVideoStream(cid, rtsp_val),
                                "source_type": "rtsp",
                                "tracker": SimpleIOUTracker(cid),
                                "hall_id": hid,
                                "cam_type": cam_type
                            }
                    else:
                        active_cameras[cid]["cam_type"] = cam_type

        except Exception as e:
            print(f"Camera Manager Error: {e}", flush=True)
            
        time.sleep(3) 

# ==========================================
# 5. THREAD: CENTRAL RECOGNITION WORKER
# ==========================================
def background_recognition_worker():
    conn, cursor = None, None
    last_action_time = {}

    def connect_db():
        nonlocal conn, cursor
        try:
            if conn is not None:
                try:
                    conn.close()
                except Exception:
                    pass
            # FIX: Added autocommit=True
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
            cursor = conn.cursor()
            cursor.execute("SET time_zone = '+08:00'") 
        except mariadb.Error as e: 
            print(f"[WORKER] DB Connect Error: {e}", flush=True)
            conn, cursor = None, None

    def ensure_db():
        nonlocal conn, cursor
        if conn is None or cursor is None:
            connect_db()
            return
        try:
            conn.ping()
        except Exception:
            print("[WORKER] MariaDB connection dropped/timed out — reconnecting...", flush=True)
            connect_db()

    connect_db()

    while True:
        try:
            task = recognition_queue.get(timeout=1)
            ensure_db()
            frame_snapshot, face_coords, scaled_kps, track_id, timestamp, cam_id, hall_id, cam_type, det_conf = task
            cam_type = (cam_type or "attendance").strip().lower()
            det_conf = float(det_conf or 0.0)
            is_verifying_unknown = False
            
            if time.time() - timestamp > 4.0:
                with cache_lock:
                    if identity_cache.get(track_id, {}).get("status") == "pending":
                        del identity_cache[track_id]
                continue

            display_name = "Unknown"
            matric_id = None
            is_unregistered = False
            is_on_leave_overlay = False
            is_exam_left_overlay = False

            try:
                embedding = recognition_model.get(frame_snapshot, Face(kps=scaled_kps))
                curr_emb = embedding.flatten() if (embedding is not None and len(embedding) > 0) else None

                if curr_emb is not None:
                    name, matric_id, distance, user_id = query_best_match_inmemory(curr_emb, RECOGNITION_DISTANCE_THRESHOLD)
                    display_name = name
                    
                    registered_session_id = None
                    seat_number = "-"
                    reg_attendance_status = None
                    reg_present_seconds = None
                    reg_has_left = False
                    now_check = time.time()

                    with session_cache_lock:
                        cached_hall = hall_session_cache.get(hall_id)
                        if cached_hall is not None:
                            active_sessions = list(cached_hall.get("active_sessions", []))
                            cached_stu_rows = [list(r) for r in cached_hall.get("students", {}).get(matric_id, [])] if matric_id else []
                        else:
                            active_sessions = None
                            cached_stu_rows = None

                    if active_sessions is None:
                        if cursor:
                            cursor.execute("""
                                SELECT es.session_id
                                FROM exam_session es
                                JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                                WHERE hs.exam_hall_id = ? AND LOWER(es.status) = 'active'
                            """, (hall_id,))
                            active_sessions = [row[0] for row in cursor.fetchall()]
                        else:
                            active_sessions = []

                    # Dual Session Shared Hall Logic:
                    # Check if student belongs to ANY active, starting, paused, or scheduled session in this hall today
                    if matric_id:
                        student_hall_sessions = None
                        if cached_stu_rows is not None:
                            student_hall_sessions = [
                                (r[0], r[1], r[2], r[3], int(now_check - r[4]) if r[4] is not None else None, bool(r[5]) if len(r) > 5 else False)
                                for r in cached_stu_rows
                            ]
                        elif cursor:
                            cursor.execute("""
                                SELECT DISTINCT es.session_id, LOWER(es.status), esat.seat_number, ar.status,
                                       TIMESTAMPDIFF(SECOND, ar.timestamp, NOW()) as present_seconds,
                                       (ar.leave_time IS NOT NULL) as has_left
                                FROM exam_session es
                                JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
                                JOIN attendance_record ar ON es.session_id = ar.session_id
                                LEFT JOIN exam_seat esat ON es.session_id = esat.session_id AND ar.matric_id = esat.matric_id
                                WHERE hs.exam_hall_id = ? AND ar.matric_id = ?
                                  AND hs.exam_date = CURDATE()
                                  AND LOWER(es.status) IN ('active', 'starting', 'paused', 'scheduled')
                            """, (hall_id, matric_id))
                            student_hall_sessions = cursor.fetchall()

                        if student_hall_sessions:
                            # Student belongs to an exam session in this hall!
                            # NO WARNING - DO NOT flag them as wrong hall or unauthorized.
                            is_unregistered = False
                            display_name = name
                            
                            for sess_id, s_status, s_seat, a_status, p_secs, h_left in student_hall_sessions:
                                if s_status in ('active', 'starting'):
                                    registered_session_id = sess_id
                                    seat_number = s_seat if s_seat else "Unassigned"
                                    reg_attendance_status = a_status
                                    reg_present_seconds = p_secs
                                    reg_has_left = bool(h_left)
                                    break
                                elif registered_session_id is None:
                                    registered_session_id = sess_id
                                    seat_number = s_seat if s_seat else "Unassigned"
                                    reg_attendance_status = a_status
                                    reg_present_seconds = p_secs
                                    reg_has_left = bool(h_left)
                        else:
                            # Student does NOT belong to ANY session in this hall today
                            is_unregistered = True
                            display_name = "UNAUTHORIZED"

                    # High Quality Proportional Portrait Crop
                    rx1, ry1, rx2, ry2 = [int(v) for v in face_coords]
                    raw_h, raw_w = frame_snapshot.shape[:2]
                    face_w, face_h = rx2 - rx1, ry2 - ry1

                    pad_top = int(face_h * 0.40)
                    pad_bottom = int(face_h * 0.30)
                    pad_x = int(face_w * 0.30)
                    crop_y1 = max(0, ry1 - pad_top)
                    crop_y2 = min(raw_h, ry2 + pad_bottom)
                    crop_x1 = max(0, rx1 - pad_x)
                    crop_x2 = min(raw_w, rx2 + pad_x)

                    face_crop = frame_snapshot[crop_y1:crop_y2, crop_x1:crop_x2]
                    has_valid_crop = (face_crop is not None and face_crop.size > 0 and face_crop.shape[0] >= 10 and face_crop.shape[1] >= 10)
                    gray_crop = cv2.cvtColor(face_crop, cv2.COLOR_BGR2GRAY) if has_valid_crop else None
                    sharpness = compute_sharpness(gray_crop)

                    current_time = time.time()
                    session_label = ", ".join(f"#{sid}" for sid in sorted(active_sessions))

                    # --- SHARED-HALL CONSISTENT SECURITY ALERTS (Unknown / Unauthorized) ---
                    if active_sessions and matric_id is None:
                        # Asymmetric Gate: Known students can match from far away (>=32px),
                        # but NEVER accuse someone as "Unknown" until they are close, clear, and confirmed over multiple frames.
                        face_w_live = rx2 - rx1
                        face_h_live = ry2 - ry1
                        is_close_enough_for_unknown = (face_w_live >= ALERT_MIN_FACE_SIZE_PX and face_h_live >= ALERT_MIN_FACE_SIZE_PX)
                        if has_valid_crop and is_close_enough_for_unknown and det_conf >= ALERT_DET_CONF_THRESHOLD and sharpness >= ALERT_MIN_SHARPNESS:
                            with cache_lock:
                                st_rec = unknown_track_strikes.get(track_id, {"count": 0, "last_time": 0.0})
                                if current_time - st_rec["last_time"] > 6.0:
                                    st_rec = {"count": 0, "last_time": current_time}
                                st_rec["count"] += 1
                                st_rec["last_time"] = current_time
                                unknown_track_strikes[track_id] = st_rec
                                strike_count = st_rec["count"]

                            if strike_count < UNKNOWN_CONFIRM_STRIKES:
                                is_verifying_unknown = True
                                display_name = "Verifying..."
                            else:
                                alert_filename = None
                                with clarity_lock:
                                    global recent_unknown_alerts, unknown_capture_seq
                                    recent_unknown_alerts = [item for item in recent_unknown_alerts if current_time - item["time"] < 120.0]
                                    is_duplicate_unknown = False
                                    norm_c = np.linalg.norm(curr_emb)
                                    if norm_c > 0:
                                        unit_c = curr_emb / norm_c
                                        for item in recent_unknown_alerts:
                                            if item["hall_id"] == hall_id and (1.0 - float(np.dot(unit_c, item["emb"]))) < UNKNOWN_DEDUP_COSINE_DIST:
                                                is_duplicate_unknown = True
                                                break
                                        if not is_duplicate_unknown:
                                            unknown_capture_seq += 1
                                            ms_part = int((current_time % 1.0) * 1000)
                                            alert_filename = f"unknown_{int(current_time)}_{ms_part:03d}_{unknown_capture_seq}.jpg"
                                            recent_unknown_alerts.append({"hall_id": hall_id, "emb": unit_c, "time": current_time})

                                if alert_filename:
                                    saved_any = False
                                    for s_id in active_sessions:
                                        save_dir = f"/app/shared/exam_session/{s_id}"
                                        os.makedirs(save_dir, exist_ok=True)
                                        file_path = os.path.join(save_dir, alert_filename)
                                        if cv2.imwrite(file_path, face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95]) and os.path.exists(file_path):
                                            saved_any = True
                                            cursor.execute("INSERT INTO recognition_event (session_id, event_type, name) VALUES (?, 'unknown', 'Unknown Person')", (s_id,))
                                    if saved_any:
                                        prefix = f"Sessions {session_label}" if len(active_sessions) > 1 else f"Session {session_label}"
                                        notify_hall_invigilators(cursor, active_sessions, f"Security Alert ({prefix}): Unidentified unknown individual detected ({alert_filename}).")
                                        trigger_hall_alert_devices(hall_id, "unknown")
                        else:
                            # Too blurry or low-confidence to accuse as Unknown — re-verify cleanly without alerting
                            is_verifying_unknown = True
                            display_name = "Verifying..."

                    elif active_sessions and is_unregistered:
                        with cache_lock:
                            unknown_track_strikes.pop(track_id, None)
                        if has_valid_crop and det_conf >= ALERT_DET_CONF_THRESHOLD and sharpness >= ALERT_MIN_SHARPNESS:
                            unauth_filename = None
                            unauth_key = (hall_id, matric_id)
                            with clarity_lock:
                                last_time = alerted_unauthorized.get(unauth_key, 0.0)
                                if (current_time - last_time) > 300.0:
                                    alerted_unauthorized[unauth_key] = current_time
                                    unknown_capture_seq += 1
                                    ms_part = int((current_time % 1.0) * 1000)
                                    unauth_filename = f"unauthorized_{matric_id}_{int(current_time)}_{ms_part:03d}_{unknown_capture_seq}.jpg"

                            if unauth_filename:
                                saved_any = False
                                for s_id in active_sessions:
                                    save_dir = f"/app/shared/exam_session/{s_id}"
                                    os.makedirs(save_dir, exist_ok=True)
                                    file_path = os.path.join(save_dir, unauth_filename)
                                    if cv2.imwrite(file_path, face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95]) and os.path.exists(file_path):
                                        saved_any = True
                                        cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, distance) VALUES (?, 'unknown', ?, ?, ?)",
                                                       (s_id, matric_id, f"Wrong Hall: {name}", float(distance)))
                                if saved_any:
                                    prefix = f"Sessions {session_label}" if len(active_sessions) > 1 else f"Session {session_label}"
                                    notify_hall_invigilators(cursor, active_sessions, f"Security Alert ({prefix}): Wrong hall student {name} ({matric_id}) detected ({unauth_filename}).")
                                    trigger_hall_alert_devices(hall_id, "wrong_hall")

                    elif registered_session_id in active_sessions:
                        s_id = registered_session_id
                        save_dir = f"/app/shared/exam_session/{s_id}"
                        os.makedirs(save_dir, exist_ok=True)
                        is_already_present = bool(reg_attendance_status and reg_attendance_status.lower() in ('attend', 'present'))

                        # Use per-(session, student) lock so MariaDB calls don't block other students/sessions
                        with get_student_lock(s_id, matric_id):
                            st_key = (s_id, matric_id)
                            hall_key = (hall_id, matric_id)
                            with presence_lock:
                                prev_state = student_presence_state.get(st_key)
                                prev_hall_seen = hall_student_last_seen.get(hall_key, 0.0)
                            prev_last_seen = max(prev_hall_seen, prev_state["last_seen"] if prev_state else 0.0)
                            gap_since_last_seen = (current_time - prev_last_seen) if prev_last_seen > 0.0 else 0.0
                            time_since_transition = (current_time - prev_state["last_transition"]) if prev_state else 0.0

                            # ROLE 1: ATTENDANCE CAMERA — records initial check-in, sharpness upgrade, and final exam leave (check-out)
                            if cam_type != 'temp leave':
                                if not is_already_present:
                                    # Atomic guard: only the first worker thread that transitions Absent -> Attend
                                    # logs the recognition_event and notification, preventing duplicate first events.
                                    cursor.execute("""
                                        UPDATE attendance_record
                                        SET status = 'Attend', timestamp = NOW()
                                        WHERE session_id = ? AND matric_id = ?
                                          AND LOWER(COALESCE(status, '')) NOT IN ('attend', 'present')
                                    """, (s_id, matric_id))
                                    did_mark_present = (cursor.rowcount > 0)
                                    with presence_lock:
                                        student_presence_state[st_key] = {"last_seen": current_time, "last_transition": current_time}
                                    with session_cache_lock:
                                        c_hall = hall_session_cache.get(hall_id)
                                        if c_hall and matric_id in c_hall.get("students", {}):
                                            for rec_entry in c_hall["students"][matric_id]:
                                                if rec_entry[0] == s_id:
                                                    rec_entry[3] = 'Attend'
                                                    rec_entry[4] = current_time
                                                    if len(rec_entry) > 5:
                                                        rec_entry[5] = False
                                    is_on_leave_overlay = False
                                    is_exam_left_overlay = False

                                    if did_mark_present:
                                        with marked_students_lock:
                                            key = f"{s_id}_{matric_id}"
                                            if has_valid_crop:
                                                cv2.imwrite(os.path.join(save_dir, f"{user_id}.jpg"), face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95])
                                                best_verified_quality[key] = sharpness
                                            cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance) VALUES (?, 'success', ?, ?, ?, ?)",
                                                           (s_id, matric_id, name, seat_number, float(distance)))
                                            marked_students.add(key)
                                            send_db_notification(cursor, user_id, f"Attendance verified for your exam. Status: Present (Seat {seat_number}).", "Attendance")
                                else:
                                    # Student already checked in — detect if they finished the exam and are leaving via the attendance camera
                                    elapsed_since_checkin = reg_present_seconds
                                    if elapsed_since_checkin is None and prev_state is not None:
                                        elapsed_since_checkin = current_time - prev_state["last_transition"]

                                    should_record_exam_leave = (
                                        not reg_has_left
                                        and elapsed_since_checkin is not None
                                        and float(elapsed_since_checkin) >= MIN_EXAM_STAY_BEFORE_LEAVE_SEC
                                        and (prev_state is None or gap_since_last_seen >= MIN_ATTENDANCE_LEAVE_GAP_SEC)
                                    )

                                    if should_record_exam_leave:
                                        try:
                                            cursor.execute("""
                                                UPDATE attendance_record
                                                SET leave_time = NOW()
                                                WHERE session_id = ? AND matric_id = ? AND leave_time IS NULL
                                            """, (s_id, matric_id))
                                            if cursor.rowcount > 0:
                                                if has_valid_crop:
                                                    cv2.imwrite(os.path.join(save_dir, f"exam_leave_{user_id}.jpg"), face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95])
                                                cursor.execute("""
                                                    INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance)
                                                    VALUES (?, 'exam_leave', ?, ?, ?, ?)
                                                """, (s_id, matric_id, f"{name} (Finished & Left Exam)", seat_number, float(distance)))
                                                notify_invigilators(cursor, s_id, f"Exam Leave (Session #{s_id}): Student {name} ({matric_id}, Seat {seat_number}) finished exam and left the hall.")
                                                send_db_notification(cursor, user_id, "Your exam completion and hall departure have been recorded by the attendance camera.", "Attendance")
                                                reg_has_left = True
                                                with session_cache_lock:
                                                    c_hall = hall_session_cache.get(hall_id)
                                                    if c_hall and matric_id in c_hall.get("students", {}):
                                                        for rec_entry in c_hall["students"][matric_id]:
                                                            if rec_entry[0] == s_id and len(rec_entry) > 5:
                                                                rec_entry[5] = True
                                                with presence_lock:
                                                    student_presence_state[st_key] = {"last_seen": current_time, "last_transition": current_time}
                                            else:
                                                reg_has_left = True
                                        except Exception as leave_e:
                                            print(f"[EXAM LEAVE RECORD ERROR] {leave_e}", flush=True)
                                    else:
                                        with presence_lock:
                                            student_presence_state[st_key] = {
                                                "last_seen": current_time,
                                                "last_transition": prev_state["last_transition"] if prev_state else current_time
                                            }

                                    is_on_leave_overlay = False
                                    is_exam_left_overlay = bool(reg_has_left)
                                    if has_valid_crop and not reg_has_left:
                                        with marked_students_lock:
                                            key = f"{s_id}_{matric_id}"
                                            curr_best = best_verified_quality.get(key, 0.0)
                                            user_img_path = os.path.join(save_dir, f"{user_id}.jpg")
                                            if not os.path.exists(user_img_path) or (sharpness > curr_best + 15.0 and sharpness >= BLUR_SHARPNESS_THRESHOLD):
                                                cv2.imwrite(user_img_path, face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95])
                                                best_verified_quality[key] = max(curr_best, sharpness)
                                                marked_students.add(key)

                            # ROLE 2: TEMP LEAVE CAMERA — only records temporary leave departures & returns for verified students
                            else:
                                if is_already_present:
                                    cursor.execute("""
                                        SELECT leave_id, leave_time, TIMESTAMPDIFF(SECOND, leave_time, NOW()) as away_seconds
                                        FROM temporary_leave 
                                        WHERE session_id = ? AND matric_id = ? AND return_time IS NULL 
                                        ORDER BY leave_time DESC LIMIT 1
                                    """, (s_id, matric_id))
                                    active_leave = cursor.fetchone()

                                    if active_leave:
                                        sl_id, sl_time, away_seconds = active_leave
                                        away_seconds = int(away_seconds or 0)

                                        should_auto_return = (away_seconds >= MIN_AWAY_FOR_RETURN_SEC) and (
                                            gap_since_last_seen >= 6.0 or prev_state is None or away_seconds >= 20
                                        )
                                        if should_auto_return:
                                            try:
                                                cursor.execute("""
                                                    UPDATE temporary_leave 
                                                    SET return_time = NOW(), 
                                                        duration = GREATEST(0, TIMESTAMPDIFF(MINUTE, leave_time, NOW())) 
                                                    WHERE leave_id = ? AND return_time IS NULL
                                                """, (sl_id,))

                                                if has_valid_crop:
                                                    return_crop_file = f"return_{sl_id}_{matric_id}.jpg"
                                                    cv2.imwrite(os.path.join(save_dir, return_crop_file), face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95])

                                                cursor.execute("""
                                                    INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance) 
                                                    VALUES (?, 'leave_return', ?, ?, ?, ?)
                                                """, (s_id, matric_id, f"{name} (Returned from Temporary Leave)", seat_number, float(distance)))

                                                notify_invigilators(cursor, s_id, f"Temporary Leave (Session #{s_id}): Student {name} ({matric_id}) returned to hall and verified.")
                                                send_db_notification(cursor, user_id, "Your return from temporary leave has been verified by the camera system.", "Attendance")

                                                with presence_lock:
                                                    student_presence_state[st_key] = {"last_seen": current_time, "last_transition": current_time}
                                                is_on_leave_overlay = False
                                            except Exception as sl_e:
                                                print(f"[TEMP LEAVE AUTO-RETURN ERROR] {sl_e}", flush=True)
                                                is_on_leave_overlay = True
                                        else:
                                            with presence_lock:
                                                student_presence_state[st_key] = {
                                                    "last_seen": current_time,
                                                    "last_transition": prev_state["last_transition"] if prev_state else current_time
                                                }
                                            is_on_leave_overlay = True
                                    else:
                                        recently_returned = False
                                        cursor.execute("""
                                            SELECT TIMESTAMPDIFF(SECOND, return_time, NOW())
                                            FROM temporary_leave
                                            WHERE session_id = ? AND matric_id = ? AND return_time IS NOT NULL
                                            ORDER BY return_time DESC LIMIT 1
                                        """, (s_id, matric_id))
                                        last_ret = cursor.fetchone()
                                        if last_ret and last_ret[0] is not None and int(last_ret[0]) < int(COOLDOWN_AFTER_TRANSITION_SEC):
                                            recently_returned = True

                                        if not recently_returned and (prev_state is None or time_since_transition >= COOLDOWN_AFTER_TRANSITION_SEC):
                                            try:
                                                cursor.execute("INSERT INTO temporary_leave (session_id, matric_id, leave_time) VALUES (?, ?, NOW())", (s_id, matric_id))
                                                sl_id = cursor.lastrowid

                                                if sl_id and has_valid_crop:
                                                    leave_crop_file = f"leave_{sl_id}_{matric_id}.jpg"
                                                    cv2.imwrite(os.path.join(save_dir, leave_crop_file), face_crop, [int(cv2.IMWRITE_JPEG_QUALITY), 95])

                                                cursor.execute("""
                                                    INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance) 
                                                    VALUES (?, 'leave_depart', ?, ?, ?, ?)
                                                """, (s_id, matric_id, f"{name} (Departed on Temporary Leave)", seat_number, float(distance)))

                                                notify_invigilators(cursor, s_id, f"Temporary Leave (Session #{s_id}): Student {name} ({matric_id}) left the exam hall.")
                                                send_db_notification(cursor, user_id, "Your temporary leave departure has been detected by the camera system.", "Attendance")

                                                with presence_lock:
                                                    student_presence_state[st_key] = {"last_seen": current_time, "last_transition": current_time}
                                                is_on_leave_overlay = True
                                            except Exception as sl_dep_e:
                                                print(f"[TEMP LEAVE AUTO-DEPART ERROR] {sl_dep_e}", flush=True)
                                        else:
                                            with presence_lock:
                                                student_presence_state[st_key] = {
                                                    "last_seen": current_time,
                                                    "last_transition": prev_state["last_transition"] if prev_state else current_time
                                                }
                                            is_on_leave_overlay = False

                            with presence_lock:
                                hall_student_last_seen[hall_key] = current_time

            except Exception as inner_e:
                print(f"[WORKER ERROR] Recognition/DB failed: {inner_e}", flush=True)
                if isinstance(inner_e, mariadb.Error) or "gone away" in str(inner_e).lower() or "lost connection" in str(inner_e).lower():
                    try:
                        if conn is not None:
                            conn.close()
                    except Exception:
                        pass
                    conn, cursor = None, None

            finally:
                with cache_lock:
                    if matric_id is not None:
                        unknown_track_strikes.pop(track_id, None)
                    identity_cache[track_id] = {
                        "status": "verifying" if is_verifying_unknown else "done", 
                        "name": display_name, 
                        "matric_id": matric_id, 
                        "unregistered": is_unregistered,
                        "on_leave": is_on_leave_overlay,
                        "exam_left": is_exam_left_overlay,
                        "timestamp": time.time()
                    }

        except Empty: 
            continue
        except Exception as outer_e: 
            print(f"[CRITICAL WORKER ERROR] Loop crashed: {outer_e}", flush=True)
            time.sleep(0.05)

# ==========================================
# 6. THREAD: DETECTION HARVESTER
# ==========================================
def ai_harvester_loop():
    pending_quality_buffer = {}
    frame_counter = 0

    while True:
        frame_counter += 1
        now = time.time()

        # Keep matched tracks cached (5.0s) so already-recognized walkers don't flood recognition_queue,
        # while TRACK_STALE_FRAMES=2 + IOU=0.45 ensures each new walker gets a fresh track_id immediately.
        with cache_lock:
            for tid in list(identity_cache.keys()):
                entry = identity_cache.get(tid, {})
                st_c = entry.get("status")
                if st_c == "verifying":
                    ttl = 0.12
                elif st_c == "done" and entry.get("matric_id") is not None and not entry.get("on_leave", False) and not entry.get("unregistered", False):
                    ttl = 5.0
                elif st_c == "done":
                    ttl = 0.35
                else:
                    ttl = 4.0
                if now - entry.get("timestamp", 0) > ttl:
                    del identity_cache[tid]
            if frame_counter % 15 == 0:
                for tid in list(unknown_track_strikes.keys()):
                    if now - unknown_track_strikes[tid].get("last_time", 0) > 15.0:
                        del unknown_track_strikes[tid]
        if frame_counter % 15 == 0:
            for tid in list(pending_quality_buffer.keys()):
                if now - pending_quality_buffer[tid].get("first_seen", 0) > 10.0:
                    del pending_quality_buffer[tid]

        with camera_dict_lock:
            current_cameras = list(active_cameras.items())

        for cam_idx, (cam_id, cam_data) in enumerate(current_cameras):
            # If this camera is a Demo MP4 currently paused/ended, skip AI detection until user clicks Play/Replay
            if cam_data.get("source_type") == "demo_video":
                d_stream = cam_data.get("stream")
                if d_stream is not None and d_stream.is_paused():
                    with state_lock:
                        global_tracking_state[cam_id] = []
                    continue

            run_detect = ((frame_counter + cam_idx) % DET_INTERVAL == 0)

            work_frame = None
            h, w, scale_x, scale_y = 0, 0, 1.0, 1.0
            if run_detect:
                with frame_locks.get(cam_id, state_lock):
                    cur_seq = global_frame_seqs.get(cam_id, -1)
                    if cur_seq == cam_data.get("last_det_seq", -1):
                        continue
                    frame = global_raw_frames.get(cam_id)
                    if frame is None: continue
                    cam_data["last_det_seq"] = cur_seq
                    work_frame = frame.copy()

                h, w = work_frame.shape[:2]
                target_h = int(h * (TARGET_DETECT_WIDTH / w))
                small_frame = cv2.resize(work_frame, (TARGET_DETECT_WIDTH, target_h))
                scale_x, scale_y = w / TARGET_DETECT_WIDTH, h / target_h

                bboxes, kpss = detector_model.detect(small_frame, input_size=(640, 640))
                raw_dets = [
                    ((int(b[0]), int(b[1]), int(b[2]), int(b[3])), k, float(b[4]))
                    for b, k in zip(bboxes, kpss)
                    if float(b[4]) >= DET_CONF_THRESHOLD
                ] if bboxes is not None else []
                current_dets = cam_data["tracker"].update(raw_dets, frame_counter)
                cam_data["last_dets"] = current_dets
                cam_data["last_scale"] = (scale_x, scale_y)
                cam_data["last_dims"] = (w, h)
            else:
                current_dets = cam_data.get("last_dets", [])
                scale_x, scale_y = cam_data.get("last_scale", (1.0, 1.0))
                w, h = cam_data.get("last_dims", (0, 0))

            if not current_dets:
                with state_lock: global_tracking_state[cam_id] = []
                continue

            active_boxes = []
            for track_id, bbox, kps, det_conf in current_dets:
                x1, y1, x2, y2 = bbox
                bbox_raw = (x1 * scale_x, y1 * scale_y, x2 * scale_x, y2 * scale_y)
                kps_raw = kps * np.array([scale_x, scale_y], dtype=np.float32)

                with cache_lock: cached = identity_cache.get(track_id)
                status = cached.get("status") if cached else None

                label, color = "Analyzing...", (0, 255, 255)

                if status == "done":
                    name, matric = cached["name"], cached["matric_id"]
                    if name == "Unknown" or matric is None: label, color = "Unknown", (0, 0, 255)
                    elif cached.get("unregistered", False): label, color = f"NOT REG: {name}", (0, 0, 255)
                    else:
                        with presence_lock:
                            hall_student_last_seen[(cam_data["hall_id"], matric)] = time.time()
                        if cached.get("exam_left", False):
                            label, color = f"LEFT HALL: {name}", (255, 190, 0)
                        elif cached.get("on_leave", False):
                            label, color = f"ON LEAVE: {name}", (0, 165, 255)
                        else:
                            label, color = f"{name} ({matric})", (0, 255, 0)
                elif status == "verifying":
                    label, color = "Verifying...", (0, 255, 255)
                elif status != "pending":
                    geom_ok, geom_reason = is_valid_face_geometry(bbox_raw, kps_raw, w, h)
                    if not geom_ok:
                        label, color = geom_reason, (0, 165, 255)
                    elif run_detect and work_frame is not None:
                        crop = work_frame[max(0, int(bbox_raw[1])):min(h, int(bbox_raw[3])), max(0, int(bbox_raw[0])):min(w, int(bbox_raw[2]))]
                        sharpness = compute_sharpness(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY) if crop is not None and crop.size > 0 else None)

                        if sharpness < MIN_RECOGNIZE_SHARPNESS:
                            label, color = "Blurry", (0, 165, 255)
                        else:
                            # Push immediately on first valid sharp frame (matching face-accuracy-test.php responsiveness)
                            if not recognition_queue.full():
                                recognition_queue.put((work_frame, bbox_raw, kps_raw, track_id, time.time(), cam_id, cam_data["hall_id"], cam_data.get("cam_type", "attendance"), det_conf))
                                with cache_lock:
                                    identity_cache[track_id] = {"status": "pending", "timestamp": time.time()}

                active_boxes.append((bbox_raw, color, label))

            with state_lock: global_tracking_state[cam_id] = active_boxes
        time.sleep(0.01)

# ==========================================
# 7. FLASK SERVER
# ==========================================
def generate_stream(cam_id):
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 58]
    
    placeholder = np.zeros((480, 640, 3), dtype=np.uint8)
    cv2.putText(placeholder, "WAITING FOR VIDEO FEED...", (80, 240), cv2.FONT_HERSHEY_SIMPLEX, 0.8, (255, 255, 255), 2)
    ret, placeholder_buffer = cv2.imencode('.jpg', placeholder, encode_param)
    placeholder_bytes = placeholder_buffer.tobytes()
    last_sent_key = None

    try:
        while True:
            frame = None
            frame_seq = 0
            if cam_id in frame_locks:
                with frame_locks[cam_id]:
                    frame = global_raw_frames.get(cam_id)
                    frame_seq = global_frame_seqs.get(cam_id, 0)
                
            if frame is None:
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + placeholder_bytes + b'\r\n')
                time.sleep(0.5)
                continue

            with state_lock:
                boxes_to_draw = list(global_tracking_state.get(cam_id, []))

            overlay_sig = tuple((int(b[0][0]), int(b[0][1]), int(b[0][2]), int(b[0][3]), b[2]) for b in boxes_to_draw)
            cache_key = (frame_seq, overlay_sig)

            if cache_key == last_sent_key:
                time.sleep(STREAM_FRAME_INTERVAL)
                continue

            jpeg_bytes = None
            with stream_cache_lock:
                cached_entry = stream_jpeg_cache.get(cam_id)
                if cached_entry and cached_entry["key"] == cache_key:
                    jpeg_bytes = cached_entry["bytes"]

            if jpeg_bytes is None:
                fh, fw = frame.shape[:2]
                if fw > STREAM_MAX_WIDTH:
                    scale = STREAM_MAX_WIDTH / float(fw)
                    display_frame = cv2.resize(frame, (STREAM_MAX_WIDTH, int(fh * scale)), interpolation=cv2.INTER_AREA)
                else:
                    scale = 1.0
                    display_frame = frame.copy()

                for bbox, color, label in boxes_to_draw:
                    x1, y1, x2, y2 = [int(v * scale) for v in bbox]
                    cv2.rectangle(display_frame, (x1, y1), (x2, y2), color, 2)
                    cv2.putText(display_frame, label, (x1, y1 - 10), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (255, 255, 255), 2)

                ret, buffer = cv2.imencode('.jpg', display_frame, encode_param)
                if ret:
                    jpeg_bytes = buffer.tobytes()
                    with stream_cache_lock:
                        stream_jpeg_cache[cam_id] = {"key": cache_key, "bytes": jpeg_bytes}

            if jpeg_bytes:
                last_sent_key = cache_key
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + jpeg_bytes + b'\r\n')
            time.sleep(STREAM_FRAME_INTERVAL)
            
    except GeneratorExit:
        # Kills the Python thread instantly when PHP disconnects
        print(f"[STREAM] Client viewer disconnected from camera {cam_id}.", flush=True)
    except Exception as e:
        print(f"[STREAM] Connection closed with error: {e}", flush=True)

_STREAM_PLACEHOLDER_BYTES = None

def _get_stream_placeholder():
    global _STREAM_PLACEHOLDER_BYTES
    if _STREAM_PLACEHOLDER_BYTES is None:
        ph = np.zeros((480, 640, 3), dtype=np.uint8)
        cv2.putText(ph, "WAITING FOR VIDEO FEED...", (80, 240), cv2.FONT_HERSHEY_SIMPLEX, 0.8, (255, 255, 255), 2)
        _, buf = cv2.imencode('.jpg', ph, [int(cv2.IMWRITE_JPEG_QUALITY), 55])
        _STREAM_PLACEHOLDER_BYTES = buf.tobytes()
    return _STREAM_PLACEHOLDER_BYTES

def get_latest_annotated_jpeg(cam_id, quality=52):
    """Return the latest cached annotated JPEG bytes for cam_id (shared across all viewers)."""
    frame = None
    frame_seq = 0
    if cam_id in frame_locks:
        with frame_locks[cam_id]:
            frame = global_raw_frames.get(cam_id)
            frame_seq = global_frame_seqs.get(cam_id, 0)
    if frame is None:
        return _get_stream_placeholder(), None

    with state_lock:
        boxes_to_draw = list(global_tracking_state.get(cam_id, []))
    overlay_sig = tuple((int(b[0][0]), int(b[0][1]), int(b[0][2]), int(b[0][3]), b[2]) for b in boxes_to_draw)
    cache_key = (frame_seq, overlay_sig)

    with stream_cache_lock:
        cached_entry = stream_jpeg_cache.get(cam_id)
        if cached_entry and cached_entry["key"] == cache_key:
            return cached_entry["bytes"], cache_key

    fh, fw = frame.shape[:2]
    if fw > STREAM_MAX_WIDTH:
        scale = STREAM_MAX_WIDTH / float(fw)
        display_frame = cv2.resize(frame, (STREAM_MAX_WIDTH, int(fh * scale)), interpolation=cv2.INTER_AREA)
    else:
        scale = 1.0
        display_frame = frame.copy()

    for bbox, color, label in boxes_to_draw:
        x1, y1, x2, y2 = [int(v * scale) for v in bbox]
        cv2.rectangle(display_frame, (x1, y1), (x2, y2), color, 2)
        cv2.putText(display_frame, label, (x1, y1 - 10), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (255, 255, 255), 2)

    ret, buffer = cv2.imencode('.jpg', display_frame, [int(cv2.IMWRITE_JPEG_QUALITY), quality])
    if ret:
        jpeg_bytes = buffer.tobytes()
        with stream_cache_lock:
            stream_jpeg_cache[cam_id] = {"key": cache_key, "bytes": jpeg_bytes}
        return jpeg_bytes, cache_key
    return _get_stream_placeholder(), None

@flask_app.route('/video_feed/<int:cam_id>')
def video_feed(cam_id):
    return Response(generate_stream(cam_id), mimetype='multipart/x-mixed-replace; boundary=frame')

@flask_app.route('/snapshot/<int:cam_id>')
def video_snapshot(cam_id):
    """Single latest annotated JPEG frame — zero proxy buffering over Cloudflare Tunnel and zero persistent Apache workers."""
    jpeg_bytes, _ = get_latest_annotated_jpeg(cam_id)
    resp = Response(jpeg_bytes, mimetype='image/jpeg')
    resp.headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0'
    return resp

@flask_app.route('/hardware_snapshot/<int:cam_id>')
def hardware_snapshot(cam_id):
    frame = None
    if cam_id in frame_locks:
        with frame_locks[cam_id]:
            frame = global_raw_frames.get(cam_id)
    if frame is None:
        jpeg_bytes = _get_stream_placeholder()
    else:
        ok, buf = cv2.imencode('.jpg', frame, [int(cv2.IMWRITE_JPEG_QUALITY), 65])
        jpeg_bytes = buf.tobytes() if ok else _get_stream_placeholder()
    resp = Response(jpeg_bytes, mimetype='image/jpeg')
    resp.headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0'
    return resp


@flask_app.route('/ingest_frame/<int:cam_id>', methods=['POST'])
def ingest_hardware_frame(cam_id):
    """Receive JPEG frames from a Browser Hardware Camera Node and push into global_raw_frames."""
    raw_bytes = request.get_data()
    if not raw_bytes:
        return jsonify({"ok": False, "error": "Empty frame payload"}), 400
    arr = np.frombuffer(raw_bytes, dtype=np.uint8)
    frame = cv2.imdecode(arr, cv2.IMREAD_COLOR)
    if frame is None or frame.size == 0:
        return jsonify({"ok": False, "error": "Invalid JPEG frame"}), 400

    if cam_id not in frame_locks:
        frame_locks[cam_id] = threading.Lock()
    with frame_locks[cam_id]:
        global_raw_frames[cam_id] = frame
        global_frame_seqs[cam_id] = global_frame_seqs.get(cam_id, 0) + 1
    return jsonify({"ok": True, "cam_id": cam_id, "seq": global_frame_seqs[cam_id]})


def generate_hardware_preview_stream(cam_id):
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 70]
    placeholder = np.zeros((360, 640, 3), dtype=np.uint8)
    cv2.putText(placeholder, "WAITING FOR HARDWARE CAMERA NODE...", (75, 185), cv2.FONT_HERSHEY_SIMPLEX, 0.72, (226, 232, 240), 2)
    _, ph_buf = cv2.imencode('.jpg', placeholder, encode_param)
    ph_bytes = ph_buf.tobytes()
    last_seq = -1
    try:
        while True:
            frame = None
            seq = -1
            if cam_id in frame_locks:
                with frame_locks[cam_id]:
                    frame = global_raw_frames.get(cam_id)
                    seq = global_frame_seqs.get(cam_id, -1)
            if frame is None:
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + ph_bytes + b'\r\n')
                time.sleep(0.35)
                continue
            if seq != last_seq:
                last_seq = seq
                ok, buf = cv2.imencode('.jpg', frame, encode_param)
                if ok:
                    yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + buf.tobytes() + b'\r\n')
            time.sleep(0.06)
    except GeneratorExit:
        pass


@flask_app.route('/hardware_preview/<int:cam_id>')
def hardware_preview_feed(cam_id):
    return Response(generate_hardware_preview_stream(cam_id), mimetype='multipart/x-mixed-replace; boundary=frame')

# ==========================================
# 8. FACE RECOGNITION ACCURACY TEST ENGINE
# ==========================================
accuracy_tests_lock = threading.Lock()
accuracy_tests = {}          # test_id -> AccuracyTestRunner
active_accuracy_test_id = None
ACCURACY_VIDEO_DIR = "/app/shared/accuracy_tests/videos"


def load_embeddings_for_db(db_name="psm_db"):
    """Load facial embeddings from a specific database (e.g. 'psm_db' or 'test') for accuracy testing."""
    safe_db = db_name if (isinstance(db_name, str) and db_name.replace("_", "").isalnum()) else "psm_db"
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database=safe_db, autocommit=True)
        cursor = conn.cursor()
        cursor.execute("""
            SELECT u.name, s.matric_id, u.user_id, fe.face_embedding
            FROM facial_embedding fe
            INNER JOIN users u ON fe.user_id = u.user_id
            INNER JOIN student s ON u.user_id = s.user_id
        """)
        rows = cursor.fetchall()
        conn.close()
        vecs, names, matrics, uids = [], [], [], []
        for name, matric, uid, raw in rows:
            v = parse_stored_vector(raw)
            if v is not None and v.size > 0:
                norm = np.linalg.norm(v)
                if norm > 0:
                    vecs.append((v / norm).astype(np.float32))
                    names.append(name)
                    matrics.append(matric)
                    uids.append(uid)
        mat = np.vstack(vecs).astype(np.float32) if vecs else None
        return mat, names, matrics, uids, None
    except Exception as e:
        return None, [], [], [], str(e)


class AccuracyTestRunner:
    def __init__(self, test_id, config):
        self.test_id = test_id
        self.config = config
        self.lock = threading.Lock()
        self.stop_event = threading.Event()
        self.pause_event = threading.Event()

        self.status = "starting"  # starting | running | paused | completed | stopped | error
        self.error_message = None
        self.started_at = time.time()
        self.finished_at = None

        self.frames_read = 0
        self.frames_processed = 0
        self.total_frames = 0
        self.source_fps = 0.0

        self.total_detections = 0
        self.filtered_count = 0
        self.filtered_reasons = {}
        self.evaluated_faces = 0
        self.tp = 0
        self.fp = 0
        self.fn = 0
        self.tn = 0

        self.distance_sum = 0.0
        self.distance_count = 0
        self.min_distance = None
        self.max_distance = None
        self.sharpness_sum = 0.0
        self.sharpness_count = 0
        self.latency_sum_ms = 0.0
        self.latency_count = 0

        self.predictions_breakdown = {}  # key -> {name, matric, count, dist_sum, outcome}
        self.recent_events = []
        self.latest_jpeg = None
        self.latest_frame_seq = 0
        self.embeddings_loaded = 0

        self.thread = threading.Thread(target=self._run, daemon=True)
        self.thread.start()

    def stop(self):
        self.stop_event.set()
        self.pause_event.clear()

    def toggle_pause(self):
        if self.pause_event.is_set():
            self.pause_event.clear()
            with self.lock:
                if self.status == "paused":
                    self.status = "running"
        else:
            self.pause_event.set()
            with self.lock:
                if self.status == "running":
                    self.status = "paused"

    def _encode_frame(self, frame, hud_lines=None):
        fh, fw = frame.shape[:2]
        if fw > STREAM_MAX_WIDTH:
            scale = STREAM_MAX_WIDTH / float(fw)
            disp = cv2.resize(frame, (STREAM_MAX_WIDTH, int(fh * scale)), interpolation=cv2.INTER_AREA)
        else:
            disp = frame.copy()

        if hud_lines:
            overlay = disp.copy()
            box_h = 22 * len(hud_lines) + 14
            cv2.rectangle(overlay, (8, 8), (min(disp.shape[1] - 8, 430), 8 + box_h), (15, 23, 42), -1)
            cv2.addWeighted(overlay, 0.72, disp, 0.28, 0, disp)
            for idx, line in enumerate(hud_lines):
                cv2.putText(disp, line, (18, 28 + idx * 22), cv2.FONT_HERSHEY_SIMPLEX, 0.52, (241, 245, 249), 1, cv2.LINE_AA)

        ok, buf = cv2.imencode('.jpg', disp, [int(cv2.IMWRITE_JPEG_QUALITY), 72])
        if ok:
            with self.lock:
                self.latest_jpeg = buf.tobytes()
                self.latest_frame_seq += 1

    def _match_embedding(self, emb, mat, names, matrics, threshold):
        if mat is None or mat.shape[0] == 0:
            return "Unknown", None, 1.0
        norm = np.linalg.norm(emb)
        if norm == 0:
            return "Unknown", None, 1.0
        unit_v = (emb / norm).astype(np.float32)
        sims = np.dot(mat, unit_v)
        best_idx = int(np.argmax(sims))
        dist = float(1.0 - sims[best_idx])
        if dist < threshold:
            return names[best_idx], matrics[best_idx], dist
        return "Unknown", None, dist

    def _run(self):
        cap = None
        try:
            cfg = self.config
            source_type = cfg.get("source_type", "camera")
            db_name = cfg.get("db_name", "psm_db")
            dist_thresh = float(cfg.get("distance_threshold", RECOGNITION_DISTANCE_THRESHOLD))
            det_thresh = float(cfg.get("det_conf_threshold", DET_CONF_THRESHOLD))
            min_sharpness = float(cfg.get("min_sharpness", MIN_RECOGNIZE_SHARPNESS))
            use_geom_filter = bool(cfg.get("use_geometry_filter", True))
            frame_stride = max(1, int(cfg.get("frame_stride", 2)))
            max_duration_sec = float(cfg.get("max_duration_sec", 0))
            impostor_mode = bool(cfg.get("impostor_mode", False))
            target_matrics = set(m.strip().upper() for m in cfg.get("target_matrics", []) if str(m).strip())
            playback_realtime = bool(cfg.get("playback_realtime", True))

            mat, names, matrics, uids, emb_err = load_embeddings_for_db(db_name)
            if emb_err:
                with self.lock:
                    self.status = "error"
                    self.error_message = f"Failed to load embeddings from DB '{db_name}': {emb_err}"
                    self.finished_at = time.time()
                return

            with self.lock:
                self.embeddings_loaded = len(matrics)

            use_shared_cam_id = None
            if source_type == "video":
                video_filename = os.path.basename(str(cfg.get("video_file", "")))
                video_path = os.path.join(ACCURACY_VIDEO_DIR, video_filename)
                if not video_filename or not os.path.isfile(video_path):
                    with self.lock:
                        self.status = "error"
                        self.error_message = f"Video file not found: {video_filename}"
                        self.finished_at = time.time()
                    return
                cap = cv2.VideoCapture(video_path)
                if not cap.isOpened():
                    with self.lock:
                        self.status = "error"
                        self.error_message = f"Unable to open MP4 video: {video_filename}"
                        self.finished_at = time.time()
                    return
                with self.lock:
                    self.total_frames = int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0)
                    fps_val = float(cap.get(cv2.CAP_PROP_FPS) or 25.0)
                    self.source_fps = fps_val if 1.0 <= fps_val <= 120.0 else 25.0
            else:
                cam_id = int(cfg.get("camera_id", 0) or 0)
                rtsp_url = str(cfg.get("rtsp_url", "")).strip()
                with camera_dict_lock:
                    if cam_id > 0 and (cam_id in active_cameras or cam_id in global_raw_frames):
                        use_shared_cam_id = cam_id
                if use_shared_cam_id is None and rtsp_url.lower().startswith('hardware://'):
                    with self.lock:
                        self.status = "error"
                        self.error_message = "Hardware Camera Node is not streaming yet. Open Hardware Camera Node and click Start Streaming first."
                        self.finished_at = time.time()
                    return
                if use_shared_cam_id is None:
                    if not rtsp_url:
                        with self.lock:
                            self.status = "error"
                            self.error_message = "No RTSP URL configured for the selected camera."
                            self.finished_at = time.time()
                        return
                    cap = cv2.VideoCapture(rtsp_url, cv2.CAP_FFMPEG)
                    cap.set(cv2.CAP_PROP_BUFFERSIZE, 1)
                    if not cap.isOpened():
                        with self.lock:
                            self.status = "error"
                            self.error_message = "Could not connect to camera RTSP stream. Verify camera is online."
                            self.finished_at = time.time()
                        return

            with self.lock:
                self.status = "running"
                self.started_at = time.time()

            last_shared_seq = -1
            read_idx = 0
            failed_reads = 0

            while not self.stop_event.is_set():
                if self.pause_event.is_set():
                    time.sleep(0.1)
                    continue

                elapsed = time.time() - self.started_at
                if max_duration_sec > 0 and elapsed >= max_duration_sec:
                    break

                frame = None
                if use_shared_cam_id is not None:
                    if use_shared_cam_id in frame_locks:
                        with frame_locks[use_shared_cam_id]:
                            seq = global_frame_seqs.get(use_shared_cam_id, -1)
                            if seq != last_shared_seq:
                                raw_f = global_raw_frames.get(use_shared_cam_id)
                                if raw_f is not None:
                                    frame = raw_f.copy()
                                    last_shared_seq = seq
                    if frame is None:
                        time.sleep(0.04)
                        continue
                else:
                    # Fast-forward skipped frames using cap.grab() (avoids full H.264 decode overhead)
                    if source_type == "video":
                        if playback_realtime and self.source_fps > 0:
                            # Sync to real-time wall-clock just like a live camera (25s video finishes in ~25s)
                            target_frame = int((time.time() - self.started_at) * self.source_fps)
                            while read_idx < target_frame:
                                if not cap.grab():
                                    read_idx = -1
                                    break
                                read_idx += 1
                            if read_idx < 0:
                                break
                        elif read_idx > 0 and frame_stride > 1:
                            grab_eof = False
                            for _ in range(frame_stride - 1):
                                if not cap.grab():
                                    grab_eof = True
                                    break
                                read_idx += 1
                            if grab_eof:
                                break

                    ok, frame = cap.read()
                    if not ok or frame is None:
                        if source_type == "video":
                            break
                        failed_reads += 1
                        if failed_reads > 40:
                            with self.lock:
                                self.error_message = "Camera stream disconnected during test."
                            break
                        time.sleep(0.08)
                        continue
                    failed_reads = 0

                read_idx += 1
                with self.lock:
                    self.frames_read = read_idx

                if source_type != "video" and (read_idx - 1) % frame_stride != 0:
                    continue

                t0 = time.time()
                orig_h, orig_w = frame.shape[:2]
                scale = TARGET_DETECT_WIDTH / float(orig_w) if orig_w > TARGET_DETECT_WIDTH else 1.0
                if scale < 1.0:
                    small_frame = cv2.resize(frame, (TARGET_DETECT_WIDTH, int(orig_h * scale)))
                else:
                    small_frame = frame

                bboxes, kpss = detector_model.detect(small_frame, input_size=(640, 640))
                annotated = frame.copy()

                if bboxes is not None and len(bboxes) > 0:
                    inv_scale = 1.0 / scale
                    for i in range(len(bboxes)):
                        det_conf = float(bboxes[i][4])
                        if det_conf < det_thresh:
                            continue

                        x1, y1, x2, y2 = [int(v * inv_scale) for v in bboxes[i][:4]]
                        kps_raw = kpss[i] * inv_scale if (kpss is not None and len(kpss) > i) else None

                        with self.lock:
                            self.total_detections += 1

                        if use_geom_filter:
                            geom_ok, geom_reason = is_valid_face_geometry((x1, y1, x2, y2), kps_raw, orig_w, orig_h)
                        else:
                            geom_ok, geom_reason = True, "OK"

                        fx1, fy1 = max(0, x1), max(0, y1)
                        fx2, fy2 = min(orig_w, x2), min(orig_h, y2)
                        face_crop = frame[fy1:fy2, fx1:fx2]
                        sharpness = compute_sharpness(cv2.cvtColor(face_crop, cv2.COLOR_BGR2GRAY)) if face_crop.size > 0 else 0.0

                        filter_reason = None
                        if not geom_ok:
                            filter_reason = geom_reason
                        elif min_sharpness > 0 and sharpness < min_sharpness:
                            filter_reason = "Blurry"

                        if filter_reason is not None:
                            cv2.rectangle(annotated, (fx1, fy1), (fx2, fy2), (148, 163, 184), 2)
                            cv2.putText(annotated, f"SKIP: {filter_reason} (S:{sharpness:.0f})", (fx1, max(18, fy1 - 8)),
                                        cv2.FONT_HERSHEY_SIMPLEX, 0.5, (203, 213, 225), 2, cv2.LINE_AA)
                            with self.lock:
                                self.filtered_count += 1
                                self.filtered_reasons[filter_reason] = self.filtered_reasons.get(filter_reason, 0) + 1
                                self.recent_events.insert(0, {
                                    "frame": read_idx,
                                    "time_sec": round(time.time() - self.started_at, 2),
                                    "predicted_name": "-",
                                    "predicted_matric": None,
                                    "distance": None,
                                    "similarity_pct": None,
                                    "det_conf": round(det_conf, 3),
                                    "sharpness": round(sharpness, 1),
                                    "outcome": "FILTERED",
                                    "reason": filter_reason
                                })
                                if len(self.recent_events) > 80:
                                    self.recent_events.pop()
                            continue

                        emb = recognition_model.get(frame, Face(kps=kps_raw))
                        curr_emb = emb.flatten() if (emb is not None and len(emb) > 0) else None
                        if curr_emb is None:
                            continue

                        pred_name, pred_matric, dist = self._match_embedding(curr_emb, mat, names, matrics, dist_thresh)
                        sim_pct = max(0.0, min(100.0, (1.0 - dist) * 100.0))

                        # Asymmetric Gate: Known faces can match at far distance (>=32px),
                        # but if an approaching distant face (<56px) hasn't matched yet, treat it as
                        # "Approaching" instead of prematurely flagging it as Unknown.
                        face_w_px = fx2 - fx1
                        face_h_px = fy2 - fy1
                        if pred_matric is None and use_geom_filter and (face_w_px < 56 or face_h_px < 56):
                            cv2.rectangle(annotated, (fx1, fy1), (fx2, fy2), (148, 163, 184), 2)
                            cv2.putText(annotated, f"SCANNING: Approaching ({face_w_px}px)", (fx1, max(18, fy1 - 8)),
                                        cv2.FONT_HERSHEY_SIMPLEX, 0.48, (203, 213, 225), 2, cv2.LINE_AA)
                            with self.lock:
                                self.filtered_count += 1
                                self.filtered_reasons["Approaching"] = self.filtered_reasons.get("Approaching", 0) + 1
                            continue

                        # Classify outcome against ground truth
                        if impostor_mode:
                            if pred_matric is None:
                                outcome = "TN"
                                box_color = (246, 130, 59)  # Blue (BGR)
                                tag = f"TN: Unknown ({dist:.2f})"
                            else:
                                outcome = "FP"
                                box_color = (68, 68, 239)   # Red (BGR)
                                tag = f"FP: {pred_name} ({dist:.2f})"
                        else:
                            if pred_matric is not None and pred_matric.upper() in target_matrics:
                                outcome = "TP"
                                box_color = (129, 185, 16)  # Green (BGR)
                                tag = f"TP: {pred_name} ({sim_pct:.0f}%)"
                            elif pred_matric is None:
                                outcome = "FN"
                                box_color = (11, 158, 245)  # Amber (BGR)
                                tag = f"FN: Unknown (d:{dist:.2f})"
                            else:
                                outcome = "FP"
                                box_color = (68, 68, 239)   # Red (BGR)
                                tag = f"FP: {pred_name} ({pred_matric})"

                        cv2.rectangle(annotated, (fx1, fy1), (fx2, fy2), box_color, 2)
                        cv2.putText(annotated, tag, (fx1, max(18, fy1 - 8)),
                                    cv2.FONT_HERSHEY_SIMPLEX, 0.55, box_color, 2, cv2.LINE_AA)
                        cv2.putText(annotated, f"conf:{det_conf:.2f} sharp:{sharpness:.0f}", (fx1, min(orig_h - 8, fy2 + 18)),
                                    cv2.FONT_HERSHEY_SIMPLEX, 0.44, (226, 232, 240), 1, cv2.LINE_AA)

                        b_key = f"{pred_name} ({pred_matric})" if pred_matric else "Unknown"
                        with self.lock:
                            self.evaluated_faces += 1
                            if outcome == "TP": self.tp += 1
                            elif outcome == "FP": self.fp += 1
                            elif outcome == "FN": self.fn += 1
                            elif outcome == "TN": self.tn += 1

                            self.distance_sum += dist
                            self.distance_count += 1
                            self.min_distance = dist if self.min_distance is None else min(self.min_distance, dist)
                            self.max_distance = dist if self.max_distance is None else max(self.max_distance, dist)
                            self.sharpness_sum += sharpness
                            self.sharpness_count += 1

                            entry = self.predictions_breakdown.setdefault(b_key, {
                                "name": pred_name,
                                "matric": pred_matric,
                                "count": 0,
                                "dist_sum": 0.0,
                                "outcome": outcome
                            })
                            entry["count"] += 1
                            entry["dist_sum"] += dist

                            self.recent_events.insert(0, {
                                "frame": read_idx,
                                "time_sec": round(time.time() - self.started_at, 2),
                                "predicted_name": pred_name,
                                "predicted_matric": pred_matric,
                                "distance": round(dist, 4),
                                "similarity_pct": round(sim_pct, 1),
                                "det_conf": round(det_conf, 3),
                                "sharpness": round(sharpness, 1),
                                "outcome": outcome,
                                "reason": ""
                            })
                            if len(self.recent_events) > 80:
                                self.recent_events.pop()

                proc_ms = (time.time() - t0) * 1000.0
                with self.lock:
                    self.frames_processed += 1
                    self.latency_sum_ms += proc_ms
                    self.latency_count += 1
                    eval_n = self.evaluated_faces
                    acc_now = ((self.tp + self.tn) / eval_n * 100.0) if eval_n > 0 else 0.0
                    hud = [
                        f"ACC: {acc_now:.1f}% | Eval: {eval_n} | TP:{self.tp} FP:{self.fp} FN:{self.fn} TN:{self.tn}",
                        f"Frame #{read_idx}" + (f"/{self.total_frames}" if self.total_frames > 0 else "") + f" | Latency: {proc_ms:.0f}ms | Filtered: {self.filtered_count}"
                    ]

                self._encode_frame(annotated, hud)

                if source_type == "video" and playback_realtime and self.source_fps > 0:
                    # Sleep only if we are AHEAD of the video's real-time clock
                    video_time_s = read_idx / self.source_fps
                    wall_time_s = time.time() - self.started_at
                    sleep_s = video_time_s - wall_time_s
                    if sleep_s > 0.005:
                        time.sleep(min(sleep_s, 0.25))
                elif source_type != "video":
                    time.sleep(0.005)

            with self.lock:
                if self.status not in ("error",):
                    self.status = "stopped" if self.stop_event.is_set() else "completed"
                self.finished_at = time.time()

        except Exception as e:
            with self.lock:
                self.status = "error"
                self.error_message = str(e)
                self.finished_at = time.time()
        finally:
            if cap is not None:
                try:
                    cap.release()
                except Exception:
                    pass

    def get_snapshot(self):
        with self.lock:
            eval_n = self.evaluated_faces
            acc = ((self.tp + self.tn) / eval_n * 100.0) if eval_n > 0 else 0.0
            prec = (self.tp / (self.tp + self.fp) * 100.0) if (self.tp + self.fp) > 0 else 0.0
            rec = (self.tp / (self.tp + self.fn) * 100.0) if (self.tp + self.fn) > 0 else 0.0
            f1 = (2 * prec * rec / (prec + rec)) if (prec + rec) > 0 else 0.0
            far = (self.fp / (self.fp + self.tn) * 100.0) if (self.fp + self.tn) > 0 else ((self.fp / eval_n * 100.0) if eval_n > 0 else 0.0)
            frr = (self.fn / (self.tp + self.fn) * 100.0) if (self.tp + self.fn) > 0 else 0.0
            avg_dist = (self.distance_sum / self.distance_count) if self.distance_count > 0 else None
            avg_sim = max(0.0, min(100.0, (1.0 - avg_dist) * 100.0)) if avg_dist is not None else None
            avg_sharp = (self.sharpness_sum / self.sharpness_count) if self.sharpness_count > 0 else None
            avg_lat = (self.latency_sum_ms / self.latency_count) if self.latency_count > 0 else 0.0
            elapsed = (self.finished_at or time.time()) - self.started_at

            if self.total_frames > 0:
                progress_pct = min(100.0, round((self.frames_read / float(self.total_frames)) * 100.0, 1))
            elif float(self.config.get("max_duration_sec", 0) or 0) > 0:
                progress_pct = min(100.0, round((elapsed / float(self.config["max_duration_sec"])) * 100.0, 1))
            else:
                progress_pct = None

            breakdown = []
            for label, info in self.predictions_breakdown.items():
                breakdown.append({
                    "label": label,
                    "name": info["name"],
                    "matric": info["matric"],
                    "count": info["count"],
                    "avg_distance": round(info["dist_sum"] / info["count"], 4) if info["count"] > 0 else None,
                    "outcome": info["outcome"]
                })
            breakdown.sort(key=lambda x: x["count"], reverse=True)

            return {
                "test_id": self.test_id,
                "status": self.status,
                "error": self.error_message,
                "config": self.config,
                "embeddings_loaded": self.embeddings_loaded,
                "elapsed_sec": round(elapsed, 2),
                "frames_read": self.frames_read,
                "frames_processed": self.frames_processed,
                "total_frames": self.total_frames,
                "progress_pct": progress_pct,
                "total_detections": self.total_detections,
                "filtered_count": self.filtered_count,
                "filtered_reasons": dict(self.filtered_reasons),
                "evaluated_faces": eval_n,
                "tp": self.tp,
                "fp": self.fp,
                "fn": self.fn,
                "tn": self.tn,
                "accuracy_pct": round(acc, 2),
                "precision_pct": round(prec, 2),
                "recall_pct": round(rec, 2),
                "f1_pct": round(f1, 2),
                "far_pct": round(far, 2),
                "frr_pct": round(frr, 2),
                "avg_distance": round(avg_dist, 4) if avg_dist is not None else None,
                "min_distance": round(self.min_distance, 4) if self.min_distance is not None else None,
                "max_distance": round(self.max_distance, 4) if self.max_distance is not None else None,
                "avg_similarity_pct": round(avg_sim, 1) if avg_sim is not None else None,
                "avg_sharpness": round(avg_sharp, 1) if avg_sharp is not None else None,
                "avg_latency_ms": round(avg_lat, 1),
                "breakdown": breakdown,
                "recent_events": list(self.recent_events[:40])
            }


@flask_app.route('/accuracy_test/start', methods=['POST'])
def accuracy_test_start():
    global active_accuracy_test_id
    payload = request.get_json(silent=True) or {}
    with accuracy_tests_lock:
        if active_accuracy_test_id and active_accuracy_test_id in accuracy_tests:
            accuracy_tests[active_accuracy_test_id].stop()
        # Keep only the 6 most recent runners in memory
        if len(accuracy_tests) > 6:
            oldest_keys = list(accuracy_tests.keys())[:-5]
            for k in oldest_keys:
                accuracy_tests[k].stop()
                del accuracy_tests[k]
        tid = uuid.uuid4().hex[:12]
        runner = AccuracyTestRunner(tid, payload)
        accuracy_tests[tid] = runner
        active_accuracy_test_id = tid
    return jsonify({"ok": True, "test_id": tid})


@flask_app.route('/accuracy_test/stop', methods=['POST'])
def accuracy_test_stop():
    payload = request.get_json(silent=True) or {}
    tid = payload.get("test_id") or active_accuracy_test_id
    with accuracy_tests_lock:
        runner = accuracy_tests.get(tid)
    if not runner:
        return jsonify({"ok": False, "error": "Test session not found"}), 404
    runner.stop()
    time.sleep(0.15)
    return jsonify({"ok": True, "data": runner.get_snapshot()})


@flask_app.route('/accuracy_test/pause', methods=['POST'])
def accuracy_test_pause():
    payload = request.get_json(silent=True) or {}
    tid = payload.get("test_id") or active_accuracy_test_id
    with accuracy_tests_lock:
        runner = accuracy_tests.get(tid)
    if not runner:
        return jsonify({"ok": False, "error": "Test session not found"}), 404
    runner.toggle_pause()
    return jsonify({"ok": True, "data": runner.get_snapshot()})


@flask_app.route('/accuracy_test/status/<test_id>', methods=['GET'])
def accuracy_test_status(test_id):
    with accuracy_tests_lock:
        runner = accuracy_tests.get(test_id)
    if not runner:
        return jsonify({"ok": False, "error": "Test session not found"}), 404
    return jsonify({"ok": True, "data": runner.get_snapshot()})


def generate_accuracy_test_stream(test_id):
    placeholder = np.zeros((360, 640, 3), dtype=np.uint8)
    cv2.putText(placeholder, "INITIALIZING ACCURACY TEST...", (125, 185), cv2.FONT_HERSHEY_SIMPLEX, 0.72, (226, 232, 240), 2)
    _, ph_buf = cv2.imencode('.jpg', placeholder, [int(cv2.IMWRITE_JPEG_QUALITY), 70])
    ph_bytes = ph_buf.tobytes()
    last_seq = -1

    try:
        while True:
            with accuracy_tests_lock:
                runner = accuracy_tests.get(test_id)
            if runner is None:
                break
            with runner.lock:
                jpeg = runner.latest_jpeg
                seq = runner.latest_frame_seq
                st = runner.status
            if jpeg is None:
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + ph_bytes + b'\r\n')
                if st in ("completed", "stopped", "error"):
                    break
                time.sleep(0.15)
                continue
            if seq != last_seq:
                last_seq = seq
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + jpeg + b'\r\n')
            if st in ("completed", "stopped", "error"):
                # Send final frame once more and exit cleanly
                time.sleep(0.2)
                break
            time.sleep(0.05)
    except GeneratorExit:
        pass


@flask_app.route('/accuracy_test/stream/<test_id>')
def accuracy_test_stream(test_id):
    return Response(generate_accuracy_test_stream(test_id), mimetype='multipart/x-mixed-replace; boundary=frame')


# ==========================================
# TEMPORARY DEMO MP4 OVERRIDE ENDPOINTS
# ==========================================
@flask_app.route('/demo_video/set', methods=['POST'])
def demo_video_set():
    payload = request.get_json(silent=True) or {}
    cam_id = int(payload.get("cam_id", 0) or 0)
    video_file = os.path.basename(str(payload.get("video_file", "")).strip())
    loop = bool(payload.get("loop", False))
    autoplay = bool(payload.get("autoplay", False))
    if cam_id <= 0 or not video_file:
        return jsonify({"ok": False, "error": "Missing cam_id or video_file"}), 400

    video_path = os.path.join(ACCURACY_VIDEO_DIR, video_file)
    if not os.path.isfile(video_path):
        return jsonify({"ok": False, "error": f"Video file not found: {video_file}"}), 404

    with demo_override_lock:
        demo_video_overrides[cam_id] = {
            "video_file": video_file,
            "video_path": video_path,
            "loop": loop,
            "autoplay": autoplay
        }

    # Immediately hot-swap if this camera is already active in a running exam session (starts paused until Play is clicked)
    with camera_dict_lock:
        cur = active_cameras.get(cam_id)
        if cur is not None:
            if cur.get("stream") is not None:
                cur["stream"].stop()
            active_cameras[cam_id] = {
                "stream": DemoVideoStream(cam_id, video_path, loop=loop, autoplay=autoplay),
                "source_type": "demo_video",
                "demo_file": video_file,
                "tracker": SimpleIOUTracker(cam_id),
                "hall_id": cur["hall_id"],
                "cam_type": cur["cam_type"]
            }

    return jsonify({"ok": True, "cam_id": cam_id, "video_file": video_file})


def _ensure_active_demo_stream(cam_id):
    """Return active DemoVideoStream for cam_id, auto-creating it if the camera's hall has an active/starting session."""
    with demo_override_lock:
        demo_cfg = demo_video_overrides.get(cam_id)
    with camera_dict_lock:
        cur = active_cameras.get(cam_id)
        if cur is None and demo_cfg is not None:
            # Check DB to see if this camera's hall has an active/starting/paused exam session
            try:
                conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
                c = conn.cursor(dictionary=True)
                c.execute("""
                    SELECT c.exam_hall_id, COALESCE(c.type, 'attendance') AS cam_type
                    FROM camera c
                    JOIN hall_sitting hs ON c.exam_hall_id = hs.exam_hall_id
                    JOIN exam_session es ON hs.sitting_id = es.sitting_id
                    WHERE c.camera_id = ? AND LOWER(es.status) IN ('active', 'starting', 'paused')
                    LIMIT 1
                """, (cam_id,))
                row = c.fetchone()
                conn.close()
                if row:
                    hid = row['exam_hall_id']
                    ctype = (row['cam_type'] or 'attendance').strip().lower()
                    hall_camera_started_at.setdefault(hid, time.time())
                    cur = {
                        "stream": DemoVideoStream(cam_id, demo_cfg["video_path"], loop=demo_cfg.get("loop", False), autoplay=False),
                        "source_type": "demo_video",
                        "demo_file": demo_cfg["video_file"],
                        "tracker": SimpleIOUTracker(cam_id),
                        "hall_id": hid,
                        "cam_type": ctype
                    }
                    active_cameras[cam_id] = cur
            except Exception as e:
                print(f"[DEMO ENSURE ERROR] {e}", flush=True)
        if cur is None:
            return None
        if cur.get("source_type") != "demo_video" and demo_cfg is not None:
            if cur.get("stream") is not None:
                cur["stream"].stop()
            cur = {
                "stream": DemoVideoStream(cam_id, demo_cfg["video_path"], loop=demo_cfg.get("loop", False), autoplay=False),
                "source_type": "demo_video",
                "demo_file": demo_cfg["video_file"],
                "tracker": SimpleIOUTracker(cam_id),
                "hall_id": cur["hall_id"],
                "cam_type": cur["cam_type"]
            }
            active_cameras[cam_id] = cur
        if cur.get("source_type") == "demo_video":
            return cur
    return None


@flask_app.route('/demo_video/play', methods=['POST'])
def demo_video_play():
    payload = request.get_json(silent=True) or {}
    cam_id = int(payload.get("cam_id", 0) or 0)
    if cam_id <= 0:
        return jsonify({"ok": False, "error": "Missing cam_id"}), 400
    cur = _ensure_active_demo_stream(cam_id)
    if cur is None or cur.get("stream") is None:
        return jsonify({"ok": False, "error": "Start the exam session first, then click Play."}), 400
    cur["stream"].play()
    return jsonify({"ok": True, "cam_id": cam_id, "state": "playing"})


@flask_app.route('/demo_video/pause', methods=['POST'])
def demo_video_pause():
    payload = request.get_json(silent=True) or {}
    cam_id = int(payload.get("cam_id", 0) or 0)
    if cam_id <= 0:
        return jsonify({"ok": False, "error": "Missing cam_id"}), 400
    cur = _ensure_active_demo_stream(cam_id)
    if cur is None or cur.get("stream") is None:
        return jsonify({"ok": False, "error": "Start the exam session first."}), 400
    cur["stream"].pause()
    return jsonify({"ok": True, "cam_id": cam_id, "state": "paused"})


@flask_app.route('/demo_video/replay', methods=['POST'])
def demo_video_replay():
    payload = request.get_json(silent=True) or {}
    cam_id = int(payload.get("cam_id", 0) or 0)
    if cam_id <= 0:
        return jsonify({"ok": False, "error": "Missing cam_id"}), 400

    cur = _ensure_active_demo_stream(cam_id)
    if cur is None or cur.get("stream") is None:
        return jsonify({"ok": False, "error": "Start the exam session first, then click Replay."}), 400

    cur["stream"].replay()
    cur["tracker"] = SimpleIOUTracker(cam_id)

    prefix = f"c{cam_id}_"
    with cache_lock:
        for tid in [k for k in identity_cache.keys() if str(k).startswith(prefix)]:
            del identity_cache[tid]
        for tid in [k for k in unknown_track_strikes.keys() if str(k).startswith(prefix)]:
            del unknown_track_strikes[tid]

    return jsonify({"ok": True, "cam_id": cam_id, "state": "playing"})


@flask_app.route('/demo_video/clear', methods=['POST'])
def demo_video_clear():
    payload = request.get_json(silent=True) or {}
    cam_id = int(payload.get("cam_id", 0) or 0)
    if cam_id <= 0:
        return jsonify({"ok": False, "error": "Missing cam_id"}), 400

    with demo_override_lock:
        demo_video_overrides.pop(cam_id, None)

    with camera_dict_lock:
        cur = active_cameras.get(cam_id)
        if cur is not None and cur.get("source_type") == "demo_video":
            if cur.get("stream") is not None:
                cur["stream"].stop()
            del active_cameras[cam_id]

    return jsonify({"ok": True, "cam_id": cam_id})


@flask_app.route('/demo_video/status', methods=['GET'])
def demo_video_status():
    with demo_override_lock:
        data = {str(cid): cfg["video_file"] for cid, cfg in demo_video_overrides.items()}
    return jsonify({"ok": True, "overrides": data})

def ensure_attendance_leave_column():
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cur = conn.cursor()
        cur.execute("SHOW COLUMNS FROM attendance_record LIKE 'leave_time'")
        if not cur.fetchone():
            cur.execute("ALTER TABLE attendance_record ADD COLUMN leave_time DATETIME NULL DEFAULT NULL AFTER timestamp")
            print("[ENGINE] Added leave_time column to attendance_record.", flush=True)
        cur.execute("SHOW COLUMNS FROM camera LIKE 'source_type'")
        if not cur.fetchone():
            cur.execute("ALTER TABLE camera ADD COLUMN source_type VARCHAR(20) NOT NULL DEFAULT 'rtsp' AFTER rtsp")
        cur.execute("SHOW COLUMNS FROM camera LIKE 'last_seen'")
        if not cur.fetchone():
            cur.execute("ALTER TABLE camera ADD COLUMN last_seen DATETIME NULL DEFAULT NULL AFTER operational_status")
        conn.close()
    except Exception as e:
        print(f"[ENGINE] ensure_attendance_leave_column warning: {e}", flush=True)

if __name__ == "__main__":
    ensure_attendance_leave_column()
    reload_embeddings()
    threading.Thread(target=camera_manager_thread, daemon=True).start()
    threading.Thread(target=ai_harvester_loop, daemon=True).start()
    for _ in range(RECOGNITION_WORKERS):
        threading.Thread(target=background_recognition_worker, daemon=True).start()
    
    print(f"Starting Central Stream Server on port {FLASK_PORT}...", flush=True)
    flask_app.run(host='0.0.0.0', port=FLASK_PORT, threaded=True, use_reloader=False)