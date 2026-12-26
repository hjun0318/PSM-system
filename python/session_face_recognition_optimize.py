import os
# Force ultra-low latency FFMPEG rules to eliminate the 2-3 second Tapo RTSP buffer
os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = "rtsp_transport;tcp|stimeout;3000000|fflags;nobuffer|analyzeduration;1000000"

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
FLASK_PORT = int(sys.argv[2]) if len(sys.argv) > 2 else 5001

# ==========================================
# 0. CONSTANTS & GLOBALS
# ==========================================
SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
LOG_FILE = os.path.join(SCRIPT_DIR, "python_debug.log")

TARGET_DETECT_WIDTH = 640          
DET_INTERVAL = 4                   
DET_CONF_THRESHOLD = 0.45
MIN_FACE_SIZE_PX = 45              
BLUR_SHARPNESS_THRESHOLD = 60.0    
MAX_WAIT_BEFORE_PUSH = 0.6         
IOU_MATCH_THRESHOLD = 0.3
TRACK_STALE_FRAMES = DET_INTERVAL * 6
RECOGNITION_QUEUE_MAXSIZE = 8
RECOGNITION_WORKERS = 2            
RECOGNITION_DISTANCE_THRESHOLD = 0.40
EMBEDDING_REFRESH_INTERVAL = 300   

# Shared State for Asynchronous Streaming
global_raw_frames = {}       # cam_id -> raw numpy frame
global_tracking_state = {}   # cam_id -> list of (bbox, color, label)
frame_locks = {}             # cam_id -> threading.Lock
state_lock = threading.Lock()

recognition_queue = LifoQueue(maxsize=RECOGNITION_QUEUE_MAXSIZE)
identity_cache = {}
cache_lock = threading.Lock()

marked_students = set()
marked_students_lock = threading.Lock()

embeddings_matrix = None      
embedding_names = []
embedding_matrics = []
embedding_user_ids = []
embeddings_lock = threading.Lock()

flask_app = Flask(__name__)

def log_message(message):
    timestamp = time.strftime("%Y-%m-%d %H:%M:%S")
    print(message)
    with open(LOG_FILE, "a", encoding="utf-8") as f:
        f.write(f"[{timestamp}] {message}\n")

if len(sys.argv) < 2:
    sys.exit(1)
current_session_id = sys.argv[1]

# ==========================================
# 1. INITIALIZE ENGINE (Unified InsightFace)
# ==========================================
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
except Exception as e:
    log_message(f"Critical error loading CUDA: {e}")
    sys.exit(1)

# ==========================================
# 2. THREAD 1: RAW VIDEO INGESTION
# ==========================================
class WirelessVideoStream:
    def __init__(self, cam_id, src):
        self.cam_id = cam_id
        self.src = src
        self.started = True
        
        frame_locks[cam_id] = threading.Lock()
        global_tracking_state[cam_id] = []
        
        self.stream = cv2.VideoCapture(self.src, cv2.CAP_FFMPEG)
        self.stream.set(cv2.CAP_PROP_BUFFERSIZE, 1)
        
        if not self.stream.isOpened():
            self.started = False
            return
            
        threading.Thread(target=self.update, daemon=True).start()

    def update(self):
        fail_count = 0
        while self.started:
            ret, frame = self.stream.read()
            if not ret or frame is None:
                fail_count += 1
                if fail_count > 30:
                    self.stream.release()
                    time.sleep(1)
                    self.stream = cv2.VideoCapture(self.src, cv2.CAP_FFMPEG)
                    self.stream.set(cv2.CAP_PROP_BUFFERSIZE, 1)
                    fail_count = 0
                time.sleep(0.05)
                continue
                
            fail_count = 0
            
            # IMMEDIATELY downscale high-res streams to stop RAM bottlenecks
            h, w = frame.shape[:2]
            if w > 1080:
                scale = 1080.0 / w
                frame = cv2.resize(frame, (1080, int(h * scale)), interpolation=cv2.INTER_AREA)

            with frame_locks[self.cam_id]:
                global_raw_frames[self.cam_id] = frame

# ==========================================
# 3. HELPER FUNCTIONS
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
        for bbox, kps in detections:
            best_iou = 0.0
            best_tid = None
            for tid, t in self.tracks.items():
                if tid in used_track_ids: continue
                iou = compute_iou(bbox, t["bbox"])
                if iou > best_iou:
                    best_iou, best_tid = iou, tid
                    
            tid = best_tid if best_iou >= IOU_MATCH_THRESHOLD else f"c{self.cam_id}_t{self.next_id}"
            if best_iou < IOU_MATCH_THRESHOLD: self.next_id += 1
            
            used_track_ids.add(tid)
            self.tracks[tid] = {"bbox": bbox, "last_frame": frame_idx}
            assigned.append((tid, bbox, kps))

        stale = [tid for tid, t in self.tracks.items() if frame_idx - t["last_frame"] > TRACK_STALE_FRAMES]
        for tid in stale: del self.tracks[tid]
        return assigned

def compute_sharpness(gray_crop):
    if gray_crop is None or gray_crop.size == 0: return 0.0
    return float(cv2.Laplacian(gray_crop, cv2.CV_64F).var())

def crop_with_margin(img, bbox, margin=0.15):
    h, w = img.shape[:2]
    x1, y1, x2, y2 = bbox
    mx, my = (x2 - x1) * margin, (y2 - y1) * margin
    x1, y1 = max(0, int(x1 - mx)), max(0, int(y1 - my))
    x2, y2 = min(w, int(x2 + mx)), min(h, int(y2 + my))
    if x2 <= x1 or y2 <= y1: return None
    return img[y1:y2, x1:x2]

# ... [Keep your identical Database parsing, reloading, attendance, and alert helpers from Source 7 here] ...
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
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("SELECT u.name, s.matric_id, u.user_id, fe.face_embedding FROM facial_embedding fe INNER JOIN users u ON fe.user_id = u.user_id INNER JOIN student s ON u.user_id = s.user_id")
        rows = cursor.fetchall()
        conn.close()
    except mariadb.Error:
        return False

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

def mark_attendance(conn, cursor, session_id, matric_id):
    try:
        # NOTE: Change 'seat_no' if your database uses a different column name!
        cursor.execute("SELECT status, seat_no FROM attendance_record WHERE session_id = ? AND matric_id = ?", (int(session_id), matric_id))
        result = cursor.fetchone()
        
        if not result: return "NOT_REGISTERED", "-"
        
        status = result[0]
        seat = result[1] if result[1] else "Unassigned"
        
        if status.lower() == 'attend': return True, seat
        
        cursor.execute("UPDATE attendance_record SET status = 'Attend', timestamp = NOW() WHERE session_id = ? AND matric_id = ?", (int(session_id), matric_id))
        conn.commit()
        return True, seat
    except mariadb.Error as e:
        print(f"Attendance DB Error: {e}")
        return False, "-"

def update_session_status(status_string):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = ? WHERE session_id = ?", (status_string, current_session_id))
        conn.commit()
        conn.close()
    except Exception: pass

# ==========================================
# 4. THREAD 2: GPU RECOGNIZER
# ==========================================
def background_recognition_worker(session_id):
    conn, cursor = None, None
    saved_recognized, saved_unknowns = set(), set()
    unauthorized_counter, unknown_counter = 1, 1
    last_unauthorized_save_time, last_unknown_save_time = 0.0, 0.0

    save_dir = f"/app/shared/exam_session/{session_id}"
    os.makedirs(save_dir, exist_ok=True)
    try: os.chmod(save_dir, 0o777)
    except Exception: pass

    def connect_db():
        nonlocal conn, cursor
        try:
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
            cursor = conn.cursor()
            cursor.execute("SET time_zone = '+08:00'")
        except mariadb.Error: conn, cursor = None, None

    connect_db()

    while True:
        if conn is None: connect_db()
        try:
            task = recognition_queue.get(timeout=1)
            frame_snapshot, face_coords, scaled_kps, track_id, timestamp = task
            
            if time.time() - timestamp > 0.5:
                with cache_lock:
                    if identity_cache.get(track_id, {}).get("status") == "pending":
                        del identity_cache[track_id]
                continue

            embedding = recognition_model.get(frame_snapshot, Face(kps=scaled_kps))
            if embedding is None or len(embedding) == 0:
                with cache_lock:
                    identity_cache[track_id] = {"status": "done", "name": "Unknown", "matric_id": None, "unregistered": False}
                continue

            name, matric_id, distance, user_id = query_best_match_inmemory(embedding.flatten(), RECOGNITION_DISTANCE_THRESHOLD)
            
            attendance_status = None
            seat_number = "-"
            if matric_id:
                with marked_students_lock:
                    if matric_id not in marked_students:
                        # Unpack the two values returned by the updated function
                        att_result = mark_attendance(conn, cursor, session_id, matric_id)
                        attendance_status, seat_number = att_result[0], att_result[1]
                        
                        if attendance_status in (True, "NOT_REGISTERED"):
                            marked_students.add(matric_id)

            # --- Expanded Bounding Box Calculation ---
            rx1, ry1, rx2, ry2 = [int(v) for v in face_coords]
            raw_h, raw_w = frame_snapshot.shape[:2]
            face_w, face_h = rx2 - rx1, ry2 - ry1
            
            ex1 = max(0, int(rx1 - (face_w * 0.8)))
            ey1 = max(0, int(ry1 - (face_h * 0.8)))
            ex2 = min(raw_w, int(rx2 + (face_w * 0.8)))
            ey2 = min(raw_h, int(ry2 + (face_h * 2.0)))
            
            face_crop_expanded = frame_snapshot[ey1:ey2, ex1:ex2]
            # -----------------------------------------

            # --- Trigger Alerts & Save Images & Log Events ---
            try:
                if matric_id is None: # UNKNOWN FACE
                    if (time.time() - last_unknown_save_time) > 4.0:
                        file_path = os.path.join(save_dir, f"unknown_{unknown_counter:02d}.jpg")
                        cv2.imwrite(file_path, face_crop_expanded)
                        try: os.chmod(file_path, 0o666)
                        except: pass
                        
                        # NEW: Log to recognition_event table
                        cursor.execute("INSERT INTO recognition_event (session_id, event_type, name) VALUES (?, 'unknown', 'Unknown Person')", (int(session_id),))
                        conn.commit()
                        
                        invigilator_id = get_invigilator_id(cursor) if 'get_invigilator_id' in globals() else 1
                        trigger_dashboard_alert(invigilator_id, f"Unknown face detected in Exam {session_id}.", "Security Alert") if 'trigger_dashboard_alert' in globals() else None
                        
                        unknown_counter += 1
                        last_unknown_save_time = time.time()
                        
                elif attendance_status == "NOT_REGISTERED": # WRONG HALL
                    if (time.time() - last_unauthorized_save_time) > 4.0:
                        file_path = os.path.join(save_dir, f"unauthorized_{matric_id}_{unauthorized_counter:02d}.jpg")
                        cv2.imwrite(file_path, face_crop_expanded)
                        try: os.chmod(file_path, 0o666)
                        except: pass
                        
                        # NEW: Log to recognition_event table
                        cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, distance) VALUES (?, 'unknown', ?, ?, ?)", 
                                       (int(session_id), matric_id, f"Wrong Hall: {name}", float(distance)))
                        conn.commit()
                        
                        invigilator_id = get_invigilator_id(cursor) if 'get_invigilator_id' in globals() else 1
                        trigger_dashboard_alert(invigilator_id, f"Wrong Hall: {name} ({matric_id}) detected in Exam {session_id}.", "Security Alert") if 'trigger_dashboard_alert' in globals() else None
                        
                        unauthorized_counter += 1
                        last_unauthorized_save_time = time.time()
                        
                elif user_id not in saved_recognized: # NORMAL RECOGNIZED (First Time)
                    file_path = os.path.join(save_dir, f"{user_id}.jpg")
                    cv2.imwrite(file_path, face_crop_expanded)
                    try: os.chmod(file_path, 0o666)
                    except: pass
                    
                    # NEW: Include 'seat' in the query and pass the seat_number!
                    cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance) VALUES (?, 'success', ?, ?, ?, ?)", 
                                   (int(session_id), matric_id, name, seat_number, float(distance)))
                    conn.commit()
                    
                    saved_recognized.add(user_id)
            except mariadb.Error as e:
                print(f"DB Insert Error: {e}", flush=True)

            display_name = "UNAUTHORIZED" if attendance_status == "NOT_REGISTERED" else name
            with cache_lock:
                identity_cache[track_id] = {"status": "done", "name": display_name, "matric_id": matric_id, "unregistered": (attendance_status == "NOT_REGISTERED")}

        except Empty: continue
        except Exception: time.sleep(0.05)

# ==========================================
# 5. THREAD 3: AI HARVESTER LOOP (Draws Boxes)
# ==========================================
def ai_harvester_loop(session_id):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("SELECT c.camera_id, c.rtsp FROM camera c JOIN hall_sitting hs ON c.exam_hall_id = hs.exam_hall_id JOIN exam_session es ON hs.sitting_id = es.sitting_id WHERE es.session_id = ? AND LOWER(c.operational_status) = 'active'", (session_id,))
        cameras = cursor.fetchall()
        conn.close()
    except Exception: cameras = []

    if not cameras:
        update_session_status('error')
        return

    update_session_status('active')
    streams = [{"id": cam[0], "stream": WirelessVideoStream(cam[0], cam[1].strip()), "tracker": SimpleIOUTracker(cam[0])} for cam in cameras]
    
    for _ in range(RECOGNITION_WORKERS):
        threading.Thread(target=background_recognition_worker, args=(session_id,), daemon=True).start()

    pending_quality_buffer = {}
    frame_counter = 0

    while True:
        frame_counter += 1
        
        # Cleanup stale tracks
        if frame_counter % 30 == 0:
            now = time.time()
            with cache_lock:
                for tid in list(identity_cache.keys()):
                    if now - identity_cache.get(tid, {}).get("timestamp", 0) > 3.0:
                        del identity_cache[tid]

        for cam in streams:
            cam_id = cam["id"]
            
            with frame_locks.get(cam_id, state_lock):
                frame = global_raw_frames.get(cam_id)
                if frame is None: continue
                work_frame = frame.copy()

            h, w = work_frame.shape[:2]
            target_h = int(h * (TARGET_DETECT_WIDTH / w))
            small_frame = cv2.resize(work_frame, (TARGET_DETECT_WIDTH, target_h))
            scale_x, scale_y = w / TARGET_DETECT_WIDTH, h / target_h

            if frame_counter % DET_INTERVAL == 0:
                bboxes, kpss = detector_model.detect(small_frame, input_size=(640, 640))
                raw_dets = [((int(b[0]), int(b[1]), int(b[2]), int(b[3])), k) for b, k in zip(bboxes, kpss) if b[4] >= DET_CONF_THRESHOLD] if bboxes is not None else []
                current_dets = cam["tracker"].update(raw_dets, frame_counter)
                cam["last_dets"] = current_dets
            else:
                current_dets = cam.get("last_dets", [])

            active_boxes = []
            for track_id, bbox, kps in current_dets:
                x1, y1, x2, y2 = bbox
                bbox_raw = (x1 * scale_x, y1 * scale_y, x2 * scale_x, y2 * scale_y)
                kps_raw = kps * np.array([scale_x, scale_y], dtype=np.float32)

                with cache_lock: cached = identity_cache.get(track_id)
                status = cached.get("status") if cached else None

                label, color = "Analyzing...", (0, 255, 255)

                if status == "done":
                    name, matric = cached["name"], cached["matric_id"]
                    if name == "Unknown" or matric is None:
                        label, color = "Unknown Student", (0, 0, 255)
                    elif cached.get("unregistered", False):
                        label, color = f"NOT REGISTERED: {name}", (0, 0, 255)
                    else:
                        label, color = f"{name} ({matric})", (0, 255, 0)
                elif status != "pending":
                    if min(bbox_raw[2] - bbox_raw[0], bbox_raw[3] - bbox_raw[1]) < MIN_FACE_SIZE_PX:
                        label, color = "Too Far", (0, 165, 255)
                    elif frame_counter % DET_INTERVAL == 0:
                        crop = crop_with_margin(work_frame, bbox_raw)
                        sharpness = compute_sharpness(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY) if crop is not None else None)
                        
                        buf = pending_quality_buffer.setdefault(track_id, {"score": sharpness, "frame": work_frame.copy(), "bbox": bbox_raw, "kps": kps_raw, "first_seen": time.time()})
                        if sharpness > buf["score"]: buf.update({"score": sharpness, "frame": work_frame.copy(), "bbox": bbox_raw, "kps": kps_raw})

                        if buf["score"] >= BLUR_SHARPNESS_THRESHOLD or (time.time() - buf["first_seen"]) >= MAX_WAIT_BEFORE_PUSH:
                            if not recognition_queue.full():
                                recognition_queue.put((buf["frame"], buf["bbox"], buf["kps"], track_id, time.time()))
                                with cache_lock: identity_cache[track_id] = {"status": "pending", "timestamp": time.time()}
                            del pending_quality_buffer[track_id]

                active_boxes.append((bbox_raw, color, label))

            # Publish boxes for the web stream to draw asynchronously
            with state_lock:
                global_tracking_state[cam_id] = active_boxes
        
        time.sleep(0.01)

# ==========================================
# 6. THREAD 4: FLASK STREAM SERVER (ZERO-COPY)
# ==========================================
def generate_stream(cam_id):
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 65]
    while True:
        with frame_locks.get(cam_id, state_lock):
            frame = global_raw_frames.get(cam_id)
            
        if frame is None:
            time.sleep(0.1)
            continue
            
        display_frame = frame.copy()
        
        with state_lock:
            boxes_to_draw = global_tracking_state.get(cam_id, [])
            
        for bbox, color, label in boxes_to_draw:
            x1, y1, x2, y2 = [int(v) for v in bbox]
            cv2.rectangle(display_frame, (x1, y1), (x2, y2), color, 2)
            cv2.putText(display_frame, label, (x1, y1 - 10), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (255, 255, 255), 2)

        ret, buffer = cv2.imencode('.jpg', display_frame, encode_param)
        yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + buffer.tobytes() + b'\r\n')
        time.sleep(0.04)

@flask_app.route('/video_feed/<int:cam_id>')
def video_feed(cam_id):
    return Response(generate_stream(cam_id), mimetype='multipart/x-mixed-replace; boundary=frame')

if __name__ == "__main__":
    reload_embeddings()
    threading.Thread(target=ai_harvester_loop, args=(current_session_id,), daemon=True).start()
    
    log_message(f"Starting Asynchronous Stream Server on port {FLASK_PORT}...")
    flask_app.run(host='0.0.0.0', port=FLASK_PORT, threaded=True, use_reloader=False)