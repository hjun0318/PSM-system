import os
#os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = "rtsp_transport;tcp|stimeout;3000000|fflags;nobuffer|analyzeduration;1000000"

import cv2
import numpy as np
import mariadb
import time
import threading
import sys
import json
import ast
from queue import LifoQueue, Empty
from insightface.app import FaceAnalysis
from insightface.app.common import Face
from flask import Flask, Response

# ==========================================
# 0. CONSTANTS & GLOBALS
# ==========================================
FLASK_PORT = 5005
TARGET_DETECT_WIDTH = 640          
DET_INTERVAL = 4                   
DET_CONF_THRESHOLD = 0.45
MIN_FACE_SIZE_PX = 45              
BLUR_SHARPNESS_THRESHOLD = 60.0    
MAX_WAIT_BEFORE_PUSH = 0.6         
IOU_MATCH_THRESHOLD = 0.3
TRACK_STALE_FRAMES = DET_INTERVAL * 6
RECOGNITION_QUEUE_MAXSIZE = 16
RECOGNITION_WORKERS = 3            
RECOGNITION_DISTANCE_THRESHOLD = 0.40

active_cameras = {}          # cam_id -> {"stream": stream_obj, "tracker": tracker_obj, "hall_id": hall_id}
global_raw_frames = {}       # cam_id -> raw numpy frame
global_tracking_state = {}   # cam_id -> list of (bbox, color, label)
frame_locks = {}             # cam_id -> threading.Lock
state_lock = threading.Lock()
camera_dict_lock = threading.Lock()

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
        for bbox, kps in detections:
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
            assigned.append((tid, bbox, kps))
        stale = [tid for tid, t in self.tracks.items() if frame_idx - t["last_frame"] > TRACK_STALE_FRAMES]
        for tid in stale: del self.tracks[tid]
        return assigned

def compute_sharpness(gray_crop):
    if gray_crop is None or gray_crop.size == 0: return 0.0
    return float(cv2.Laplacian(gray_crop, cv2.CV_64F).var())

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
        frame_locks[cam_id] = threading.Lock()
        global_tracking_state[cam_id] = []
        
        print(f"[CAMERA {cam_id}] Attempting to open OpenCV stream: {self.src}", flush=True)
        self.stream = cv2.VideoCapture(self.src) 
        self.stream.set(cv2.CAP_PROP_BUFFERSIZE, 1)
        
        if not self.stream.isOpened():
            print(f"[CAMERA {cam_id}] FAILED to open stream!", flush=True)
            self.started = False
            return
            
        print(f"[CAMERA {cam_id}] Successfully opened stream! Reading frames...", flush=True)
        threading.Thread(target=self.update, daemon=True).start()

    def update(self):
        fail_count = 0
        while self.started:
            try:
                ret, frame = self.stream.read()
                if not ret or frame is None:
                    fail_count += 1
                    if fail_count > 30:
                        if self.stream:
                            self.stream.release()
                        time.sleep(1)
                        self.stream = cv2.VideoCapture(self.src, cv2.CAP_FFMPEG)
                        self.stream.set(cv2.CAP_PROP_BUFFERSIZE, 1)
                        fail_count = 0
                    time.sleep(0.05)
                    continue
                fail_count = 0
                h, w = frame.shape[:2]
                if w > 1080:
                    scale = 1080.0 / w
                    frame = cv2.resize(frame, (1080, int(h * scale)), interpolation=cv2.INTER_AREA)
                with frame_locks[self.cam_id]:
                    global_raw_frames[self.cam_id] = frame
            except Exception as e:
                print(f"[CAMERA {self.cam_id}] Read error: {e}", flush=True)
                time.sleep(0.1)
                
        # FIX: Safely release the stream inside its own thread to prevent Segfault 139
        if self.stream:
            self.stream.release()
            print(f"[CAMERA {self.cam_id}] Stream safely closed.", flush=True)

    def stop(self):
        # FIX: Simply set the flag to false. Do not forcefully call release() here.
        self.started = False

# ==========================================
# 4. THREAD: CENTRAL CAMERA MANAGER
# ==========================================
def camera_manager_thread():
    """Polls the DB to see which halls have active exams and turns cameras on/off dynamically"""
    while True:
        try:
            # FIX: Added autocommit=True to ensure fresh data
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
            cursor = conn.cursor(dictionary=True)

            cursor.execute("UPDATE exam_session SET status = 'Active' WHERE LOWER(status) = 'starting'")
            
            cursor.execute("""
                SELECT DISTINCT c.camera_id, c.rtsp, c.exam_hall_id 
                FROM camera c 
                JOIN exam_session es ON c.exam_hall_id = es.exam_hall_id 
                WHERE LOWER(es.status) IN ('active', 'starting') AND LOWER(c.operational_status) = 'active'
            """)
            required_cams = {row['camera_id']: row for row in cursor.fetchall()}
            conn.close()

            with camera_dict_lock:
                current_cam_ids = list(active_cameras.keys())
                
                # Stop cameras that are no longer needed
                for cid in current_cam_ids:
                    if cid not in required_cams:
                        print(f"[ENGINE] Stopping Camera {cid}", flush=True)
                        active_cameras[cid]["stream"].stop()
                        del active_cameras[cid]
                        if cid in global_raw_frames: del global_raw_frames[cid]
                        if cid in global_tracking_state: del global_tracking_state[cid]

                # Start new cameras
                for cid, cdata in required_cams.items():
                    if cid not in active_cameras:
                        print(f"[ENGINE] Starting Camera {cid} for Hall {cdata['exam_hall_id']}", flush=True)
                        active_cameras[cid] = {
                            "stream": WirelessVideoStream(cid, cdata['rtsp'].strip()),
                            "tracker": SimpleIOUTracker(cid),
                            "hall_id": cdata['exam_hall_id']
                        }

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
            # FIX: Added autocommit=True
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
            cursor = conn.cursor()
            cursor.execute("SET time_zone = '+08:00'") 
        except mariadb.Error as e: 
            print(f"[WORKER] DB Connect Error: {e}", flush=True)
            conn, cursor = None, None

    connect_db()

    while True:
        if conn is None: connect_db()
        try:
            task = recognition_queue.get(timeout=1)
            frame_snapshot, face_coords, scaled_kps, track_id, timestamp, cam_id, hall_id = task
            
            if time.time() - timestamp > 0.5:
                with cache_lock:
                    if identity_cache.get(track_id, {}).get("status") == "pending":
                        del identity_cache[track_id]
                continue

            display_name = "Unknown"
            matric_id = None
            is_unregistered = False

            try:
                embedding = recognition_model.get(frame_snapshot, Face(kps=scaled_kps))
                if embedding is not None and len(embedding) > 0:
                    name, matric_id, distance, user_id = query_best_match_inmemory(embedding.flatten(), RECOGNITION_DISTANCE_THRESHOLD)
                    display_name = name
                    
                    registered_session_id = None
                    seat_number = "-"
                    
                    if cursor:
                        cursor.execute("SELECT session_id FROM exam_session WHERE exam_hall_id = ? AND LOWER(status) = 'active'", (hall_id,))
                        active_sessions = [row[0] for row in cursor.fetchall()]
                    else:
                        active_sessions = []

                    if matric_id and active_sessions:
                        for s_id in active_sessions:
                            # FIX: Correctly JOIN exam_seat to fetch the seat_number. The old 'seat_no' in attendance_record doesn't exist anymore.
                            cursor.execute("""
                                SELECT ar.status, esat.seat_number 
                                FROM attendance_record ar
                                LEFT JOIN exam_seat esat ON ar.session_id = esat.session_id AND ar.matric_id = esat.matric_id
                                WHERE ar.session_id = ? AND ar.matric_id = ?
                            """, (s_id, matric_id))
                            att = cursor.fetchone()
                            if att:
                                registered_session_id = s_id
                                seat_number = att[1] if att[1] else "Unassigned"
                                if att[0].lower() != 'attend':
                                    cursor.execute("UPDATE attendance_record SET status = 'Attend', timestamp = NOW() WHERE session_id = ? AND matric_id = ?", (s_id, matric_id))
                                break
                    
                    if matric_id and registered_session_id is None:
                        is_unregistered = True
                        display_name = "UNAUTHORIZED"

                    # Face Crop & Save Logs
                    rx1, ry1, rx2, ry2 = [int(v) for v in face_coords]
                    raw_h, raw_w = frame_snapshot.shape[:2]
                    face_w, face_h = rx2 - rx1, ry2 - ry1
                    face_crop = frame_snapshot[max(0, int(ry1 - (face_h * 0.8))):min(raw_h, int(ry2 + (face_h * 2.0))), 
                                               max(0, int(rx1 - (face_w * 0.8))):min(raw_w, int(rx2 + (face_w * 0.8)))]

                    throttle_key = f"{cam_id}_{matric_id if matric_id else 'unknown'}"
                    current_time = time.time()
                    
                    for s_id in active_sessions:
                        save_dir = f"/app/shared/exam_session/{s_id}"
                        os.makedirs(save_dir, exist_ok=True)
                        
                        if matric_id is None:
                            if current_time - last_action_time.get(f"{cam_id}_unknown", 0) > 4.0:
                                file_path = os.path.join(save_dir, f"unknown_{int(current_time)}.jpg")
                                cv2.imwrite(file_path, face_crop)
                                cursor.execute("INSERT INTO recognition_event (session_id, event_type, name) VALUES (?, 'unknown', 'Unknown Person')", (s_id,))
                                last_action_time[f"{cam_id}_unknown"] = current_time
                                
                        elif is_unregistered: 
                            if current_time - last_action_time.get(throttle_key, 0) > 4.0:
                                file_path = os.path.join(save_dir, f"unauthorized_{matric_id}_{int(current_time)}.jpg")
                                cv2.imwrite(file_path, face_crop)
                                cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, distance) VALUES (?, 'unknown', ?, ?, ?)", 
                                               (s_id, matric_id, f"Wrong Hall: {name}", float(distance)))
                                last_action_time[throttle_key] = current_time
                                
                        elif s_id == registered_session_id: 
                            with marked_students_lock:
                                key = f"{s_id}_{matric_id}"
                                if key not in marked_students:
                                    cv2.imwrite(os.path.join(save_dir, f"{user_id}.jpg"), face_crop)
                                    cursor.execute("INSERT INTO recognition_event (session_id, event_type, matric_id, name, seat, distance) VALUES (?, 'success', ?, ?, ?, ?)", 
                                                   (s_id, matric_id, name, seat_number, float(distance)))
                                    marked_students.add(key)

            except Exception as inner_e:
                print(f"[WORKER ERROR] Recognition/DB failed: {inner_e}", flush=True)

            finally:
                with cache_lock:
                    identity_cache[track_id] = {
                        "status": "done", 
                        "name": display_name, 
                        "matric_id": matric_id, 
                        "unregistered": is_unregistered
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
        
        if frame_counter % 30 == 0:
            now = time.time()
            with cache_lock:
                for tid in list(identity_cache.keys()):
                    if now - identity_cache.get(tid, {}).get("timestamp", 0) > 3.0: del identity_cache[tid]

        with camera_dict_lock:
            current_cameras = list(active_cameras.items())

        for cam_id, cam_data in current_cameras:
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
                current_dets = cam_data["tracker"].update(raw_dets, frame_counter)
                cam_data["last_dets"] = current_dets
            else:
                current_dets = cam_data.get("last_dets", [])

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
                    if name == "Unknown" or matric is None: label, color = "Unknown", (0, 0, 255)
                    elif cached.get("unregistered", False): label, color = f"NOT REG: {name}", (0, 0, 255)
                    else: label, color = f"{name} ({matric})", (0, 255, 0)
                elif status != "pending":
                    if min(bbox_raw[2] - bbox_raw[0], bbox_raw[3] - bbox_raw[1]) < MIN_FACE_SIZE_PX:
                        label, color = "Too Far", (0, 165, 255)
                    elif frame_counter % DET_INTERVAL == 0:
                        crop = work_frame[max(0, int(bbox_raw[1])):min(h, int(bbox_raw[3])), max(0, int(bbox_raw[0])):min(w, int(bbox_raw[2]))]
                        sharpness = compute_sharpness(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY) if crop is not None and crop.size > 0 else None)
                        
                        buf = pending_quality_buffer.setdefault(track_id, {"score": sharpness, "frame": work_frame.copy(), "bbox": bbox_raw, "kps": kps_raw, "first_seen": time.time()})
                        if sharpness > buf["score"]: buf.update({"score": sharpness, "frame": work_frame.copy(), "bbox": bbox_raw, "kps": kps_raw})

                        if buf["score"] >= BLUR_SHARPNESS_THRESHOLD or (time.time() - buf["first_seen"]) >= MAX_WAIT_BEFORE_PUSH:
                            if not recognition_queue.full():
                                recognition_queue.put((buf["frame"], buf["bbox"], buf["kps"], track_id, time.time(), cam_id, cam_data["hall_id"]))
                                with cache_lock: identity_cache[track_id] = {"status": "pending", "timestamp": time.time()}
                            del pending_quality_buffer[track_id]

                active_boxes.append((bbox_raw, color, label))

            with state_lock: global_tracking_state[cam_id] = active_boxes
        time.sleep(0.01)

# ==========================================
# 7. FLASK SERVER
# ==========================================
def generate_stream(cam_id):
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 65]
    
    placeholder = np.zeros((480, 640, 3), dtype=np.uint8)
    cv2.putText(placeholder, "WAITING FOR VIDEO FEED...", (80, 240), cv2.FONT_HERSHEY_SIMPLEX, 0.8, (255, 255, 255), 2)
    ret, placeholder_buffer = cv2.imencode('.jpg', placeholder, encode_param)
    placeholder_bytes = placeholder_buffer.tobytes()

    try:
        while True:
            frame = None
            if cam_id in frame_locks:
                with frame_locks[cam_id]:
                    frame = global_raw_frames.get(cam_id)
                
            if frame is None:
                yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + placeholder_bytes + b'\r\n')
                time.sleep(0.5)
                continue
                
            display_frame = frame.copy()
            with state_lock: boxes_to_draw = global_tracking_state.get(cam_id, [])
                
            for bbox, color, label in boxes_to_draw:
                x1, y1, x2, y2 = [int(v) for v in bbox]
                cv2.rectangle(display_frame, (x1, y1), (x2, y2), color, 2)
                cv2.putText(display_frame, label, (x1, y1 - 10), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (255, 255, 255), 2)

            ret, buffer = cv2.imencode('.jpg', display_frame, encode_param)
            yield (b'--frame\r\nContent-Type: image/jpeg\r\n\r\n' + buffer.tobytes() + b'\r\n')
            time.sleep(0.04)
            
    except GeneratorExit:
        # Kills the Python thread instantly when PHP disconnects
        print(f"[STREAM] Client viewer disconnected from camera {cam_id}.", flush=True)
    except Exception as e:
        print(f"[STREAM] Connection closed with error: {e}", flush=True)

@flask_app.route('/video_feed/<int:cam_id>')
def video_feed(cam_id):
    return Response(generate_stream(cam_id), mimetype='multipart/x-mixed-replace; boundary=frame')

if __name__ == "__main__":
    reload_embeddings()
    threading.Thread(target=camera_manager_thread, daemon=True).start()
    threading.Thread(target=ai_harvester_loop, daemon=True).start()
    for _ in range(RECOGNITION_WORKERS):
        threading.Thread(target=background_recognition_worker, daemon=True).start()
    
    print(f"Starting Central Stream Server on port {FLASK_PORT}...", flush=True)
    flask_app.run(host='0.0.0.0', port=FLASK_PORT, threaded=True, use_reloader=False)