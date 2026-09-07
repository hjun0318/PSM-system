import os
os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = "allowed_media_types;video"

import cv2
import numpy as np
import mariadb
import time
import threading
import sys
import json
import ast
import requests
from queue import LifoQueue, Empty
from insightface.app import FaceAnalysis
from insightface.app.common import Face
from flask import Flask, Response
from dotenv import load_dotenv

load_dotenv()

FLASK_PORT = int(os.getenv("FLASK_PORT", "5001"))

# ==========================================
# 0. LOGGING & CLI SESSION SETUP
# ==========================================
SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
LOG_FILE = os.path.join(SCRIPT_DIR, "python_debug.log")

def log_message(message):
    timestamp = time.strftime("%Y-%m-%d %H:%M:%S")
    log_line = f"[{timestamp}] {message}\n"
    print(message)
    with open(LOG_FILE, "a", encoding="utf-8") as f:
        f.write(log_line)

if __name__ == "__main__":
    if len(sys.argv) < 2:
        log_message("Error: Missing Session ID argument.")
        sys.exit(1)

    current_session_id = sys.argv[1]
    log_message(f"Tracking system init verified for Exam Session: {current_session_id}")

# ==========================================
# 0b. TUNABLE CONSTANTS
# ==========================================
# --- Detection / display ---
TARGET_DETECT_WIDTH = 640          # width the frame is downscaled to for detection + display
DET_INTERVAL = 4                   # run the detector every N frames
DET_CONF_THRESHOLD = 0.45

# --- Track quality gating (fixes "wrong size crop" + motion blur) ---
MIN_FACE_SIZE_PX = 45              # min face width/height in RAW frame pixels to bother recognizing
BLUR_SHARPNESS_THRESHOLD = 60.0    # Laplacian variance; below this = too blurry, keep waiting
MAX_WAIT_BEFORE_PUSH = 0.6         # seconds to wait for a sharper frame before giving up and using best-so-far

# --- Tracking (fixes track-ID churn causing repeated re-analysis) ---
IOU_MATCH_THRESHOLD = 0.3
TRACK_STALE_FRAMES = DET_INTERVAL * 6

# --- Recognition throughput ---
RECOGNITION_QUEUE_MAXSIZE = 8
RECOGNITION_WORKERS = 2            # parallel GPU recognition workers
RECOGNITION_DISTANCE_THRESHOLD = 0.40

# --- In-memory embedding cache (replaces per-frame DB vector scan) ---
EMBEDDING_REFRESH_INTERVAL = 300   # seconds between background reloads of enrolled faces
EMBEDDING_INITIAL_RETRIES = 5

# ==========================================
# 1. INITIALIZE ENGINE
# ==========================================
try:
    log_message("Initializing InsightFace Model on GPU backend...")
    # NOTE: the tuple form below lets onnxruntime tune CUDA kernel search / arena
    # strategy. If your insightface/onnxruntime version rejects this format,
    # fall back to providers=['CUDAExecutionProvider', 'CPUExecutionProvider'].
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
        log_message("Tuned CUDA provider options rejected, falling back to plain provider list.")
        app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider', 'CPUExecutionProvider'])

    app.prepare(ctx_id=0, det_size=(640, 640))
    log_message("InsightFace model loaded successfully.")
except Exception as e:
    log_message(f"Critical error loading InsightFace/CUDA framework: {e}")
    sys.exit(1)

detector_model = app.models['detection']
recognition_model = app.models['recognition']

def warmup_models():
    """Run one dummy inference through both models so the first REAL frame
    doesn't pay CUDA kernel compilation / memory allocation latency."""
    try:
        dummy = np.random.randint(0, 255, (640, 640, 3), dtype=np.uint8)
        detector_model.detect(dummy, input_size=(640, 640))
        fake_kps = np.array([[300, 250], [340, 250], [320, 280], [305, 310], [335, 310]], dtype=np.float32)
        recognition_model.get(dummy, Face(kps=fake_kps))
        log_message("Model warm-up complete.")
    except Exception as e:
        log_message(f"Warm-up skipped (non-fatal): {e}")

warmup_models()

recognition_queue = LifoQueue(maxsize=RECOGNITION_QUEUE_MAXSIZE)
identity_cache = {}
cache_lock = threading.Lock()

pending_quality_buffer = {}   # track_id -> best-so-far snapshot while waiting for a sharp frame
buffer_lock = threading.Lock()

marked_students = set()
marked_students_lock = threading.Lock()

# In-memory embedding cache (replaces per-frame DB vector distance query)
embeddings_matrix = None      # (N, dim) float32, L2-normalized rows
embedding_names = []
embedding_matrics = []
embedding_user_ids = []
embeddings_lock = threading.Lock()

# Flask Setup for Video Streaming
flask_app = Flask(__name__)
latest_frames = {}
frame_lock = threading.Lock()

# ==========================================
# 2. THREADED VIDEO CAPTURE
# ==========================================
class WirelessVideoStream:
    def __init__(self, src):
        self.src = src
        self.read_lock = threading.Lock()
        self.ret = False
        self.frame = None
        self.started = True
        
        log_message(f"Attempting OpenCV VideoCapture on: {self.src}")
        self.stream = cv2.VideoCapture(self.src)
        
        if not self.stream.isOpened():
            log_message(f"❌ Error: OpenCV cannot open stream: {self.src}")
            self.started = False
            return
            
        self.ret, self.frame = self.stream.read()
        log_message(f"Camera connected successfully. First frame read: {self.ret}")
        
        threading.Thread(target=self.update, daemon=True).start()

    def update(self):
        fail_count = 0
        while self.started:
            try:
                ret, frame = self.stream.read()
                
                # If frame drops, sleep to prevent CPU lockup, then auto-reconnect
                if not ret or frame is None:
                    fail_count += 1
                    time.sleep(0.1) 
                    
                    if fail_count > 30: # 3 seconds of dead feed
                        log_message(f"Stream dropped. Reconnecting to {self.src}...")
                        self.stream.release()
                        time.sleep(1)
                        self.stream = cv2.VideoCapture(self.src)
                        fail_count = 0
                    continue
                    
                fail_count = 0
                with self.read_lock:
                    self.ret = ret
                    self.frame = frame
            except Exception as e:
                time.sleep(0.1)

    def read(self):
        with self.read_lock:
            if self.frame is not None:
                return self.ret, self.frame.copy()
            return self.ret, None

    def stop(self):
        self.started = False
        if hasattr(self, 'stream') and self.stream.isOpened():
            self.stream.release()

# ==========================================
# 2b. SIMPLE IOU TRACKER
# ==========================================
# Replaces the old `f"cam{cam_id}_{int(x1/40)}_{int(y1/40)}"` grid-quantized ID.
# That scheme reassigns a NEW track_id whenever a walking person's box crosses
# a 40px grid boundary between detections -- which forces the pipeline to treat
# the same person as "never seen before" over and over, repeatedly restarting
# the "Analyzing..." process. A lightweight IoU tracker keeps the same ID as
# long as the box overlaps its previous position, so a person only needs to be
# resolved ONCE while walking through frame.
def compute_iou(boxA, boxB):
    xA = max(boxA[0], boxB[0])
    yA = max(boxA[1], boxB[1])
    xB = min(boxA[2], boxB[2])
    yB = min(boxA[3], boxB[3])
    interW = max(0, xB - xA)
    interH = max(0, yB - yA)
    interArea = interW * interH
    if interArea == 0:
        return 0.0
    boxAArea = max(0, (boxA[2] - boxA[0])) * max(0, (boxA[3] - boxA[1]))
    boxBArea = max(0, (boxB[2] - boxB[0])) * max(0, (boxB[3] - boxB[1]))
    denom = float(boxAArea + boxBArea - interArea)
    return interArea / denom if denom > 0 else 0.0

class SimpleIOUTracker:
    def __init__(self, cam_id):
        self.cam_id = cam_id
        self.tracks = {}  # track_id -> {"bbox":..., "last_frame":...}
        self.next_id = 0
        self._lock = threading.Lock()

    def update(self, detections, frame_idx):
        """detections: list of (bbox_tuple, kps). Returns list of (track_id, bbox, kps)."""
        assigned = []
        used_track_ids = set()
        with self._lock:
            for bbox, kps in detections:
                best_iou = 0.0
                best_tid = None
                for tid, t in self.tracks.items():
                    if tid in used_track_ids:
                        continue
                    iou = compute_iou(bbox, t["bbox"])
                    if iou > best_iou:
                        best_iou = iou
                        best_tid = tid
                if best_iou >= IOU_MATCH_THRESHOLD:
                    tid = best_tid
                else:
                    tid = f"cam{self.cam_id}_id{self.next_id}"
                    self.next_id += 1
                used_track_ids.add(tid)
                self.tracks[tid] = {"bbox": bbox, "last_frame": frame_idx}
                assigned.append((tid, bbox, kps))

            stale = [tid for tid, t in self.tracks.items() if frame_idx - t["last_frame"] > TRACK_STALE_FRAMES]
            for tid in stale:
                del self.tracks[tid]

        return assigned

# ==========================================
# 2c. IMAGE QUALITY HELPERS (fixes blur + wrong-size crop)
# ==========================================
def compute_sharpness(gray_crop):
    if gray_crop is None or gray_crop.size == 0:
        return 0.0
    return float(cv2.Laplacian(gray_crop, cv2.CV_64F).var())

def crop_with_margin(img, bbox, margin=0.15):
    h, w = img.shape[:2]
    x1, y1, x2, y2 = bbox
    bw, bh = x2 - x1, y2 - y1
    mx, my = bw * margin, bh * margin
    x1 = max(0, int(x1 - mx)); y1 = max(0, int(y1 - my))
    x2 = min(w, int(x2 + mx)); y2 = min(h, int(y2 + my))
    if x2 <= x1 or y2 <= y1:
        return None
    return img[y1:y2, x1:x2]

# ==========================================
# 3. DATABASE HELPER FUNCTIONS
# ==========================================
def parse_stored_vector(raw):
    """
    Convert a fetched face_embedding value into a 1D float32 numpy array.
    MariaDB VECTOR columns are typically returned as raw bytes (packed
    little-endian float32). Verify this against your driver/schema -- if your
    setup returns a JSON/text string like "[0.1, 0.2, ...]" instead, the
    fallback branches below already handle that.
    """
    if raw is None:
        return None
    if isinstance(raw, (bytes, bytearray)):
        return np.frombuffer(raw, dtype=np.float32)
    if isinstance(raw, str):
        try:
            return np.array(json.loads(raw), dtype=np.float32)
        except Exception:
            return np.array(ast.literal_eval(raw), dtype=np.float32)
    return np.array(raw, dtype=np.float32)

def reload_embeddings():
    global embeddings_matrix, embedding_names, embedding_matrics, embedding_user_ids
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("""
            SELECT u.name, s.matric_id, u.user_id, fe.face_embedding
            FROM facial_embedding fe
            INNER JOIN users u ON fe.user_id = u.user_id
            INNER JOIN student s ON u.user_id = s.user_id
        """)
        rows = cursor.fetchall()
        conn.close()
    except mariadb.Error as e:
        log_message(f"Embedding refresh failed (DB error): {e}")
        return False

    names, matrics, uids, vectors = [], [], [], []
    for name, matric_id, user_id, emb_raw in rows:
        vec = parse_stored_vector(emb_raw)
        if vec is None or vec.size == 0: continue
        norm = np.linalg.norm(vec)
        if norm == 0: continue
        vectors.append(vec / norm)
        names.append(name)
        matrics.append(matric_id)
        uids.append(user_id)

    if not vectors: return False

    new_matrix = np.vstack(vectors).astype(np.float32)

    with embeddings_lock:
        embeddings_matrix = new_matrix
        embedding_names = names
        embedding_matrics = matrics
        embedding_user_ids = uids

    log_message(f"Embedding cache refreshed: {len(names)} enrolled faces loaded.")
    return True

def query_best_match_inmemory(live_vector, distance_threshold):
    with embeddings_lock:
        matrix = embeddings_matrix
        names = embedding_names
        matrics = embedding_matrics
        uids = embedding_user_ids

    if matrix is None or matrix.shape[0] == 0:
        return "Unknown", None, float('inf'), None

    norm = np.linalg.norm(live_vector)
    if norm == 0: return "Unknown", None, float('inf'), None
    
    norm_live = live_vector / norm
    sims = matrix @ norm_live
    best_idx = int(np.argmax(sims))
    distance = 1.0 - float(sims[best_idx])

    if distance <= distance_threshold:
        return names[best_idx], matrics[best_idx], distance, uids[best_idx]
    return "Unknown", None, float('inf'), None

def embedding_refresh_loop():
    while True:
        time.sleep(EMBEDDING_REFRESH_INTERVAL)
        reload_embeddings()

def mark_attendance(conn, cursor, session_id, matric_id):
    try:
        session_id = int(session_id)
        check_query = "SELECT status FROM attendance_record WHERE session_id = ? AND matric_id = ?"
        cursor.execute(check_query, (session_id, matric_id))
        result = cursor.fetchone()

        if not result:
            return "NOT_REGISTERED"
        if result[0].lower() == 'attend':
            return True

        update_query = """
            UPDATE attendance_record
            SET status = 'Attend', timestamp = NOW()
            WHERE session_id = ? AND matric_id = ?
        """
        cursor.execute(update_query, (session_id, matric_id))
        conn.commit()
        return True
    except mariadb.Error as e:
        log_message(f"Failed to process attendance for {matric_id}: {e}")
        return False

def get_camera_rtsps(session_id):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        query = """
            SELECT c.rtsp
            FROM camera c
            JOIN exam_session es ON c.exam_hall_id = es.exam_hall_id
            WHERE es.session_id = ? AND LOWER(c.operational_status) = 'active'
        """
        cursor.execute(query, (session_id,))
        results = cursor.fetchall()
        conn.close()
        return [row[0].strip() for row in results] if results else []
    except mariadb.Error as e:
        return []

def update_session_status(status_string):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = ? WHERE session_id = ?", (status_string, current_session_id))
        conn.commit()
        conn.close()
    except Exception as e:
        log_message(f"⚠️ Failed to update session status to '{status_string}': {e}")

def get_invigilator_id(cursor):
    """
    Retrieves a valid admin/invigilator ID to receive security alerts.
    Adjust the query if your exam_session table stores a specific invigilator_id.
    """
    try:
        cursor.execute("SELECT user_id FROM users WHERE LOWER(role) IN ('administrator', 'admin') LIMIT 1")
        result = cursor.fetchone()
        return result[0] if result else 1
    except Exception as e:
        log_message(f"Error fetching invigilator ID: {e}")
        return 1

def trigger_dashboard_alert(user_id, message, notif_type="Security Alert"):
    # IMPORTANT: Use your Docker PHP container's internal network name (e.g., 'web', 'php', 'apache')
    # If the python container and php container are on the same docker network, use the service name.
    # If running directly on the host, use http://localhost/api-trigger-notification.php
    url = "http://web/api-trigger-notification.php" 
    
    payload = {
        "user_id": user_id,
        "message": message,
        "type": notif_type
    }
    
    try:
        requests.post(url, json=payload, timeout=2)
        log_message(f"Pushed notification to user {user_id}: {message}")
    except Exception as e:
        log_message(f"Failed to push notification to API: {e}")

# ==========================================
# 4. BACKGROUND WORKER(S): EMBED & MATCH
# ==========================================
def background_recognition_worker(session_id, distance_threshold=RECOGNITION_DISTANCE_THRESHOLD):
    conn = None
    cursor = None
    
    saved_recognized = set()
    saved_unknowns = set()
    unknown_counter = 1
    last_unknown_save_time = 0.0

    # NEW: Tracking for Wrong Hall students
    unauthorized_counter = 1
    last_unauthorized_save_time = 0.0

    save_dir = f"/app/shared/exam_session/{session_id}"
    os.makedirs(save_dir, exist_ok=True)
    try:
        os.chmod(save_dir, 0o777) # CRITICAL: Gives PHP permission to add/remove files in this directory
    except Exception as e:
        pass

    def connect_db():
        nonlocal conn, cursor
        try:
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
            cursor = conn.cursor()
        except mariadb.Error:
            conn = None
            cursor = None

    connect_db()

    while True:
        try:
            if conn is None or cursor is None:
                time.sleep(2)
                connect_db()
                continue

            task_package = recognition_queue.get(timeout=1)
            if task_package is None:
                continue

            frame_snapshot, face_coords, scaled_kps, track_id, timestamp = task_package
            if time.time() - timestamp > 0.5:
                with cache_lock:
                    if identity_cache.get(track_id, {}).get("status") == "pending":
                        del identity_cache[track_id]
                continue

            face_obj = Face(kps=scaled_kps)
            embedding = recognition_model.get(frame_snapshot, face_obj)

            if embedding is None or len(embedding) == 0:
                with cache_lock:
                    identity_cache[track_id] = {
                        "status": "done", "name": "Unknown", "matric_id": None,
                        "dist": 1.0, "timestamp": time.time(), "unregistered": False
                    }
                continue

            live_vector = embedding.flatten()
            name, matric_id, distance, user_id = query_best_match_inmemory(live_vector, distance_threshold)

            attendance_status = None
            if matric_id:
                with marked_students_lock:
                    already_marked = matric_id in marked_students
                if not already_marked:
                    attendance_status = mark_attendance(conn, cursor, session_id, matric_id)
                    if attendance_status == True or attendance_status == "NOT_REGISTERED":
                        with marked_students_lock:
                            marked_students.add(matric_id)
                            
            # --- IMAGE SAVING LOGIC (WITH DIAGNOSTICS) ---
            try:
                rx1, ry1, rx2, ry2 = [int(v) for v in face_coords]
                raw_h, raw_w = frame_snapshot.shape[:2]
                
                # 1. Expand bounding box to capture hair, shoulders, and shirt
                face_w = rx2 - rx1
                face_h = ry2 - ry1
                
                # Expand Left/Right by 80% of face width, Up by 80% (hair), Down by 200% (chest/shirt)
                ex1 = max(0, int(rx1 - (face_w * 0.8)))
                ey1 = max(0, int(ry1 - (face_h * 0.8)))
                ex2 = min(raw_w, int(rx2 + (face_w * 0.8)))
                ey2 = min(raw_h, int(ry2 + (face_h * 2.0)))
                
                if (rx2 - rx1) > 10 and (ry2 - ry1) > 10: 
                    # Use the new expanded coordinates for the crop
                    face_crop_expanded = frame_snapshot[ey1:ey2, ex1:ex2]
                    
                    if matric_id:
                        if attendance_status == "NOT_REGISTERED":
                            current_time = time.time()
                            if (current_time - last_unauthorized_save_time) > 4.0:
                                log_message(f"🚨 FLAG 1: Wrong Hall student detected: {matric_id}")
                                file_name = f"unauthorized_{matric_id}_{unauthorized_counter:02d}.jpg"
                                file_path = os.path.join(save_dir, file_name)
                                
                                cv2.imwrite(file_path, face_crop_expanded)
                                os.chmod(file_path, 0o666) # FIX: Allow PHP web user to delete this file
                                
                                invigilator_id = get_invigilator_id(cursor)
                                alert_msg = f"Wrong Hall: {name} ({matric_id}) detected in Exam {session_id}."
                                trigger_dashboard_alert(invigilator_id, alert_msg)
                                
                                unauthorized_counter += 1
                                last_unauthorized_save_time = current_time
                        else:
                            if user_id not in saved_recognized:
                                file_path = os.path.join(save_dir, f"{user_id}.jpg")
                                cv2.imwrite(file_path, face_crop_expanded)
                                os.chmod(file_path, 0o666) # FIX permissions for normal captures too
                                saved_recognized.add(user_id)
                    else:
                        current_time = time.time()
                        if (current_time - last_unknown_save_time) > 4.0:
                            log_message(f"🚨 FLAG 2: Unknown face detected.")
                            file_name = f"unknown_{unknown_counter:02d}.jpg"
                            file_path = os.path.join(save_dir, file_name)
                            
                            cv2.imwrite(file_path, face_crop_expanded)
                            os.chmod(file_path, 0o666) # FIX: Allow PHP web user to delete this file
                            
                            invigilator_id = get_invigilator_id(cursor)
                            alert_msg = f"Unknown face detected in Exam {session_id}. Capture: {file_name}"
                            trigger_dashboard_alert(invigilator_id, alert_msg)

                            unknown_counter += 1
                            last_unknown_save_time = current_time
            except Exception as e:
                log_message(f"Error saving face capture: {e}")
            # --------------------------

            display_name = name
            if attendance_status == "NOT_REGISTERED":
                display_name = "UNAUTHORIZED"

            with cache_lock:
                identity_cache[track_id] = {
                    "status": "done",
                    "name": display_name,
                    "matric_id": matric_id,
                    "dist": distance,
                    "timestamp": time.time(),
                    "unregistered": (attendance_status == "NOT_REGISTERED")
                }

        except mariadb.Error:
            conn = None
            cursor = None
        except Empty:
            continue
        except Exception:
            time.sleep(0.05)

# ==========================================
# 5. CORE PROCESSING LOOP (BACKGROUND THREAD)
# ==========================================
def frame_processing_loop(session_id):
    import traceback
    try:
        stream_urls = get_camera_rtsps(session_id)
        log_message(f"Database returned {len(stream_urls)} active cameras: {stream_urls}")
        
        if not stream_urls:
            update_session_status('error')
            return

        streams = []
        for i, url in enumerate(stream_urls):
            vs = WirelessVideoStream(url)
            if vs.started:
                streams.append({"id": i, "stream": vs, "tracker": SimpleIOUTracker(cam_id=i)})

        if not streams:
            update_session_status('error')
            return

        update_session_status('active')

        for _ in range(RECOGNITION_WORKERS):
            threading.Thread(target=background_recognition_worker, args=(session_id,), daemon=True).start()

        threading.Thread(target=embedding_refresh_loop, daemon=True).start()

        frame_counter = 0

        while True:
            try:
                frame_counter += 1

                # Clean up memory buffers periodically
                if frame_counter % 30 == 0:
                    now = time.time()
                    with cache_lock:
                        for tid in list(identity_cache.keys()):
                            if now - identity_cache[tid]["timestamp"] > 3.0:
                                del identity_cache[tid]
                    with buffer_lock:
                        for tid in list(pending_quality_buffer.keys()):
                            if now - pending_quality_buffer[tid]["first_seen"] > 2.0:
                                del pending_quality_buffer[tid]

                any_frame_read = False

                for cam in streams:
                    cam_id = cam["id"]
                    vs = cam["stream"]

                    ret, raw_frame = vs.read()
                    if not ret or raw_frame is None:
                        continue

                    any_frame_read = True

                    h, w = raw_frame.shape[:2]
                    target_w = TARGET_DETECT_WIDTH
                    target_h = int(h * (target_w / w))
                    frame = cv2.resize(raw_frame, (target_w, target_h), interpolation=cv2.INTER_AREA)

                    scale_x = w / target_w
                    scale_y = h / target_h

                    if frame_counter % DET_INTERVAL == 0:
                        bboxes, kpss = detector_model.detect(frame, input_size=(640, 640))
                        raw_dets = []
                        if bboxes is not None and kpss is not None:
                            for bbox, kps in zip(bboxes, kpss):
                                if bbox[4] < DET_CONF_THRESHOLD:
                                    continue
                                x1, y1, x2, y2 = int(bbox[0]), int(bbox[1]), int(bbox[2]), int(bbox[3])
                                raw_dets.append(((x1, y1, x2, y2), kps))

                        current_dets = cam["tracker"].update(raw_dets, frame_counter)
                        cam["last_dets"] = current_dets
                    else:
                        current_dets = cam.get("last_dets", [])

                    for track_id, bbox, kps in current_dets:
                        x1, y1, x2, y2 = bbox
                        
                        # Scale back to HD
                        bbox_raw = (x1 * scale_x, y1 * scale_y, x2 * scale_x, y2 * scale_y)
                        kps_raw = kps * np.array([scale_x, scale_y], dtype=np.float32)

                        name = "Analyzing..."
                        label = "Analyzing..."
                        box_color = (0, 255, 255)

                        with cache_lock:
                            cached = identity_cache.get(track_id)
                        status = cached.get("status") if cached else None

                        if status == "done":
                            name = cached["name"]
                            matric = cached["matric_id"]
                            is_unregistered = cached.get("unregistered", False)

                            if name == "Unknown" or matric is None:
                                box_color = (0, 0, 255)
                                label = "Unknown Student"
                            elif is_unregistered:
                                box_color = (0, 0, 255)
                                label = f"NOT REGISTERED: {name}"
                            else:
                                box_color = (0, 255, 0)
                                label = f"{name} ({matric})"

                        elif status == "pending":
                            label = "Analyzing..."
                            box_color = (0, 255, 255)

                        else:
                            min_dim = min(bbox_raw[2] - bbox_raw[0], bbox_raw[3] - bbox_raw[1])

                            if min_dim < MIN_FACE_SIZE_PX:
                                label = "Too Far"
                                box_color = (0, 165, 255)
                            else:
                                label = "Analyzing..."
                                box_color = (0, 255, 255)

                                # Push high-quality frames to the recognition queue
                                if frame_counter % DET_INTERVAL == 0:
                                    crop = crop_with_margin(raw_frame, bbox_raw)
                                    gray_crop = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY) if crop is not None else None
                                    sharpness = compute_sharpness(gray_crop)

                                    push_now = False
                                    snapshot = snap_kps = snap_bbox = None

                                    with buffer_lock:
                                        buf = pending_quality_buffer.get(track_id)
                                        if buf is None:
                                            pending_quality_buffer[track_id] = {
                                                "score": sharpness, "frame": raw_frame.copy(),
                                                "bbox": bbox_raw, "kps": kps_raw, "first_seen": time.time()
                                            }
                                            buf = pending_quality_buffer[track_id]
                                        elif sharpness > buf["score"]:
                                            buf["score"] = sharpness
                                            buf["frame"] = raw_frame.copy()
                                            buf["bbox"] = bbox_raw
                                            buf["kps"] = kps_raw

                                        waited = time.time() - buf["first_seen"]
                                        good_enough = buf["score"] >= BLUR_SHARPNESS_THRESHOLD
                                        timed_out = waited >= MAX_WAIT_BEFORE_PUSH

                                        if good_enough or timed_out:
                                            snapshot = buf["frame"]
                                            snap_bbox = buf["bbox"]
                                            snap_kps = buf["kps"]
                                            push_now = True
                                            del pending_quality_buffer[track_id]

                                    if push_now:
                                        if recognition_queue.full():
                                            try:
                                                recognition_queue.get_nowait()
                                            except Empty:
                                                pass
                                        
                                        # Correctly pass the 5-item tuple required by the worker
                                        recognition_queue.put((snapshot, snap_bbox, snap_kps, track_id, time.time()))
                                        with cache_lock:
                                            identity_cache[track_id] = {"status": "pending", "timestamp": time.time()}

                        cv2.rectangle(frame, (x1, y1), (x2, y2), box_color, 2)
                        cv2.putText(frame, label, (x1, y1 - 10), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (255, 255, 255), 2)

                    # Update the live stream view
                    with frame_lock:
                        latest_frames[cam_id] = frame.copy()

                if not any_frame_read:
                    time.sleep(0.01)

            except Exception as loop_e:
                log_message(f"CRASH in frame processing loop cycle:\n{traceback.format_exc()}")
                time.sleep(1) 

    except Exception as e:
        log_message(f"FATAL ERROR: Frame processing thread died entirely:\n{traceback.format_exc()}")

# ==========================================
# 6. FLASK SERVER SETUP (STREAM TO PHP)
# ==========================================
def generate_stream(cam_id):
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 65]
    
    # Create a fallback "Camera Offline" image
    offline_frame = np.zeros((480, 640, 3), dtype=np.uint8)
    cv2.putText(offline_frame, "NO CAMERA SIGNAL", (120, 240), cv2.FONT_HERSHEY_SIMPLEX, 1, (0, 0, 255), 2)
    cv2.putText(offline_frame, "Check RTSP URL & Network", (150, 280), cv2.FONT_HERSHEY_SIMPLEX, 0.7, (255, 255, 255), 1)
    ret, offline_buffer = cv2.imencode('.jpg', offline_frame, encode_param)
    offline_bytes = offline_buffer.tobytes()

    timeout_counter = 0

    while True:
        with frame_lock:
            frame = latest_frames.get(cam_id)

        if frame is None:
            timeout_counter += 1
            if timeout_counter > 20: # If no frames arrive for 2 seconds
                yield (b'--frame\r\n'
                       b'Content-Type: image/jpeg\r\n\r\n' + offline_bytes + b'\r\n')
            time.sleep(0.1)
            continue

        # Reset timeout if frames arrive normally
        timeout_counter = 0
        ret, buffer = cv2.imencode('.jpg', frame, encode_param)
        frame_bytes = buffer.tobytes()

        yield (b'--frame\r\n'
               b'Content-Type: image/jpeg\r\n\r\n' + frame_bytes + b'\r\n')

        time.sleep(0.04)

@flask_app.route('/video_feed/<int:cam_id>')
def video_feed(cam_id):
    return Response(generate_stream(cam_id), mimetype='multipart/x-mixed-replace; boundary=frame')

if __name__ == "__main__":
    # Load enrolled-student embeddings into memory BEFORE serving, with a few
    # retries in case MariaDB isn't ready yet at process start.
    for attempt in range(EMBEDDING_INITIAL_RETRIES):
        if reload_embeddings():
            break
        log_message(f"Embedding cache load attempt {attempt + 1}/{EMBEDDING_INITIAL_RETRIES} failed, retrying...")
        time.sleep(2)
    else:
        log_message("⚠️ Starting without a loaded embedding cache -- all faces will read as Unknown until the next refresh succeeds.")

    processing_thread = threading.Thread(target=frame_processing_loop, args=(current_session_id,), daemon=True)
    processing_thread.start()

    log_message(f"Starting Flask Stream Server on port {FLASK_PORT}...")
    flask_app.run(host='0.0.0.0', port=FLASK_PORT, threaded=True, use_reloader=False)