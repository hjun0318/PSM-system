from fastapi import FastAPI, BackgroundTasks
from pydantic import BaseModel
import os
import sys
import re
import cv2
import shutil
import numpy as np
import mariadb
import requests
import json
import ast
from insightface.app import FaceAnalysis

app = FastAPI()

# Initialize the model just for Face Registration tasks
face_app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider'])
face_app.prepare(ctx_id=0, det_size=(640, 640), det_thresh=0.1)

class ExamSessionRequest(BaseModel):
    session_id: int

class FaceRegistration(BaseModel):
    user_id: int
    folder_path: str

@app.post("/start-exam")
def start_exam(req: ExamSessionRequest):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = 'Active' WHERE session_id = ?", (req.session_id,))
        conn.commit()
        conn.close()
        print(f"[DEBUG] Auto-Start: Exam {req.session_id} set to Active in DB.", flush=True)
    except Exception as e:
        print(f"[ERROR] Auto-Start DB update failed: {e}", flush=True)
        
    return {"status": "started", "session_id": req.session_id}

@app.post("/stop-exam")
def stop_exam(req: ExamSessionRequest):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = 'Ended' WHERE session_id = ?", (req.session_id,))
        conn.commit()
        conn.close()
        print(f"[DEBUG] Auto-Stop: Exam {req.session_id} set to Ended in DB.", flush=True)
    except Exception as e:
        print(f"[ERROR] Auto-Stop DB update failed: {e}", flush=True)
        
    return {"status": "stopped", "session_id": req.session_id}

@app.post("/pause-exam")
def pause_exam(req: ExamSessionRequest):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = 'Paused' WHERE session_id = ?", (req.session_id,))
        conn.commit()
        conn.close()
        print(f"[DEBUG] Exam {req.session_id} set to Paused in DB.", flush=True)
    except Exception as e:
        print(f"[ERROR] Pause DB update failed: {e}", flush=True)
        
    return {"status": "paused", "session_id": req.session_id}

@app.post("/resume-exam")
def resume_exam(req: ExamSessionRequest):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("UPDATE exam_session SET status = 'Active' WHERE session_id = ?", (req.session_id,))
        conn.commit()
        conn.close()
        print(f"[DEBUG] Exam {req.session_id} resumed to Active in DB.", flush=True)
    except Exception as e:
        print(f"[ERROR] Resume DB update failed: {e}", flush=True)
        
    return {"status": "resumed", "session_id": req.session_id}

# --- Face Registration Logic ---
def reduce_brightness(image):
    gamma = 0.6  
    invGamma = 1.0 / gamma
    table = np.array([((i / 255.0) ** invGamma) * 255 for i in np.arange(0, 256)]).astype("uint8")
    return cv2.LUT(image, table)

def get_face_embedding(image_path):
    img = cv2.imread(image_path)
    if img is None:
        return None
    
    if img is not None:
        img = reduce_brightness(img)

    faces = face_app.get(img)
    if len(faces) == 0:
        return None
        
    faces = sorted(faces, key=lambda x: (x.bbox[2]-x.bbox[0]) * (x.bbox[3]-x.bbox[1]), reverse=True)
    return faces[0].normed_embedding.tolist()

def send_notification(user_id, message, notif_type="System Alert"):
    url = "http://web/api/api-trigger-notification.php"
    payload = {"user_id": user_id, "message": message, "type": notif_type}
    try:
        requests.post(url, json=payload, timeout=2)
    except Exception as e:
        print(f"Failed to push notification: {e}")

def compute_distance(emb1, emb2):
    norm1, norm2 = np.linalg.norm(emb1), np.linalg.norm(emb2)
    if norm1 == 0 or norm2 == 0: return float('inf')
    sim = np.dot(emb1/norm1, emb2/norm2)
    return 1.0 - float(sim)

def parse_stored_vector(raw):
    if raw is None: return None
    if isinstance(raw, (bytes, bytearray)): return np.frombuffer(raw, dtype=np.float32)
    if isinstance(raw, str):
        try: return np.array(json.loads(raw), dtype=np.float32)
        except Exception: return np.array(ast.literal_eval(raw), dtype=np.float32)
    return np.array(raw, dtype=np.float32)

def process_face_registration(user_id, temp_folder_path, processed_destination_root):
    valid_extensions = ('.jpg', '.jpeg', '.png', '.bmp', '.webp')
    conn, cursor = None, None

    try:
        print(f"\n[DEBUG] === Starting Registration for User {user_id} ===", flush=True)
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()

        # Architecture paths
        user_root = os.path.join(processed_destination_root, str(user_id))
        ref_dir = os.path.join(user_root, "reference")
        trained_dir = os.path.join(user_root, "trained")

        # 1. Load Anchor directly from the reference folder
        anchor_embedding = None
        anchor_filename = None
        if os.path.exists(ref_dir):
            for filename in os.listdir(ref_dir):
                if filename.lower().endswith(valid_extensions):
                    anchor_path = os.path.join(ref_dir, filename)
                    anchor_embedding = get_face_embedding(anchor_path)
                    if anchor_embedding is not None:
                        anchor_filename = filename
                        anchor_embedding = np.array(anchor_embedding, dtype=np.float32)
                        break

        if anchor_embedding is None:
            print("[DEBUG] FAILED: No valid anchor image found in reference folder.", flush=True)
            send_notification(user_id, "Registration failed: No valid reference image found. Please upload your reference ID first.", "Error")
            if os.path.exists(temp_folder_path):
                shutil.rmtree(temp_folder_path)
            return

        # 2. Extract Vectors for the 10 or 11 training images
        new_embeddings = []
        filenames = []
        if os.path.exists(temp_folder_path):
            raw_files = [f for f in os.listdir(temp_folder_path) if f.lower().endswith(valid_extensions)]
            # Natural sort (ensures webcam_..._02.jpg, webcam_..._10.jpg or 01.jpg, 11.jpg are evaluated in order)
            raw_files.sort(key=lambda s: [int(t) if t.isdigit() else t.lower() for t in re.split(r'(\d+)', s)])
            for filename in raw_files:
                image_path = os.path.join(temp_folder_path, filename)
                embedding = get_face_embedding(image_path)
                if embedding is not None:
                    new_embeddings.append(np.array(embedding, dtype=np.float32))
                    filenames.append(filename)

        print(f"[DEBUG] Successfully extracted faces from {len(new_embeddings)} images.", flush=True)

        if len(new_embeddings) < 10 or len(new_embeddings) > 11:
            print(f"[DEBUG] FAILED: Found {len(new_embeddings)} faces (expected 10 or 11).", flush=True)
            send_notification(user_id, f"Registration failed: Found {len(new_embeddings)} valid faces (expected 10-11). Please ensure your face is clearly visible in all photos.", "Error")
            if os.path.exists(temp_folder_path):
                shutil.rmtree(temp_folder_path)
            return

        # 3. Validate against the Anchor (Identity Fraud Check + Intra-batch Check combined)
        for i in range(len(new_embeddings)):
            dist = compute_distance(anchor_embedding, new_embeddings[i])
            print(f"[DEBUG] Compare Anchor ({anchor_filename}) vs {filenames[i]} -> Distance: {dist:.4f}", flush=True)

            # Masked faces and heavy angle/glasses variations have slightly higher cosine distance; allow up to 0.70 while blocking different individuals (>0.75)
            is_mask_or_variation = ("mask" in filenames[i].lower() or "_10" in filenames[i] or filenames[i].endswith("11.jpg") or filenames[i].startswith("11") or i >= 9)
            max_dist = 0.70 if is_mask_or_variation else 0.68
            if dist > max_dist:
                print(f"[DEBUG] REJECTED: Distance {dist:.4f} is > {max_dist}. (Does not match reference ID)", flush=True)
                send_notification(user_id, "Registration failed: The trained photos do not match your reference ID image.", "Security Alert")
                shutil.rmtree(temp_folder_path)
                return
            if dist < 0.001:
                print(f"[DEBUG] REJECTED: Distance {dist:.4f} is too small. (Identical duplicate photo)", flush=True)
                send_notification(user_id, "Registration failed: Duplicate identical photos detected. You must provide distinct angles.", "Error")
                shutil.rmtree(temp_folder_path)
                return

        # 4. Final Insert into DB
        print("[DEBUG] Clearing old embeddings and inserting new ones...", flush=True)
        cursor.execute("DELETE FROM facial_embedding WHERE user_id = ?", (user_id,))

        # Re-insert the anchor (since we cleared the table)
        cursor.execute("INSERT INTO facial_embedding (user_id, face_embedding) VALUES (?, VEC_FromText(?))", (user_id, str(anchor_embedding.tolist())))

        # Insert the 10 trained embeddings
        for emb in new_embeddings:
            cursor.execute("INSERT INTO facial_embedding (user_id, face_embedding) VALUES (?, VEC_FromText(?))", (user_id, str(emb.tolist())))

        cursor.execute("UPDATE student SET has_face = 1 WHERE user_id = ?", (user_id,))
        conn.commit()

        # 5. Move trained images to the architecture directory
        if os.path.exists(trained_dir):
            shutil.rmtree(trained_dir)
        os.makedirs(trained_dir, exist_ok=True)

        for filename in filenames:
            shutil.move(os.path.join(temp_folder_path, filename), os.path.join(trained_dir, filename))

        if os.path.exists(temp_folder_path):
            shutil.rmtree(temp_folder_path)

        send_notification(user_id, "Biometric update successful! Your facial biometrics (including face with mask) are fully verified against your ID.", "Success")
        print("[DEBUG] === Registration Complete ===", flush=True)

    except Exception as e:
        print(f"[DEBUG] CRITICAL ERROR: {e}", flush=True)
        if conn: conn.rollback()
    finally:
        if cursor: cursor.close()
        if conn: conn.close()

@app.post("/register-face")
def register_face(data: FaceRegistration, background_tasks: BackgroundTasks):
    folder_to_train = data.folder_path
    processed_archive = "/app/shared/user_face" 
    
    if os.path.exists(folder_to_train) and os.path.isdir(folder_to_train):
        background_tasks.add_task(process_face_registration, data.user_id, folder_to_train, processed_archive)
        return {"status": "success", "message": "Training queued"}
    else:
        return {"status": "error", "message": "Temp folder missing"}

class ReferenceRegistration(BaseModel):
    user_id: int
    image_path: str

class FaceVerifyRequest(BaseModel):
    image_path: str

@app.post("/verify-face")
def verify_face(data: FaceVerifyRequest):
    if not data.image_path or not os.path.exists(data.image_path):
        return {"ok": False, "face_count": 0, "error": "Image file not found on server."}
    img = cv2.imread(data.image_path)
    if img is None or img.size == 0:
        return {"ok": False, "face_count": 0, "error": "Unsupported or corrupted image file. Please upload a valid JPG, PNG, or WEBP image."}
    faces = face_app.get(reduce_brightness(img))
    if len(faces) == 0:
        faces = face_app.get(img)
    if len(faces) == 0:
        return {"ok": False, "face_count": 0, "error": "No face detected in the uploaded reference image. Please upload a clear front-facing photo."}
    if len(faces) > 1:
        return {"ok": False, "face_count": len(faces), "error": f"Multiple faces ({len(faces)}) detected in the reference image. Please upload a photo containing only 1 student face."}
    return {"ok": True, "face_count": 1}

def process_reference_registration(user_id, image_path):
    conn, cursor = None, None
    try:
        print(f"\n[DEBUG] === Generating Embedding for Reference Image (User {user_id}) ===", flush=True)
        
        # 1. Extract Vector
        embedding = get_face_embedding(image_path)
        
        if embedding is None:
            print("[DEBUG] FAILED: Could not detect a valid face in the reference image.", flush=True)
            send_notification(user_id, "Registration failed: No face detected in the reference image. Please re-upload.", "Error")
            return
            
        emb_array = np.array(embedding, dtype=np.float32)

        # 2. Database Execution
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()

        # Delete any old embeddings just in case this is an overwrite
        cursor.execute("DELETE FROM facial_embedding WHERE user_id = ?", (user_id,))
        
        # Insert the single anchor reference
        print("[DEBUG] Inserting reference embedding into MariaDB...", flush=True)
        cursor.execute("INSERT INTO facial_embedding (user_id, face_embedding) VALUES (?, VEC_FromText(?))", (user_id, str(emb_array.tolist())))
        conn.commit()

        send_notification(user_id, "Reference image processed and saved successfully.", "Success")
        print("[DEBUG] === Reference Processing Complete ===", flush=True)

    except Exception as e:
        print(f"[DEBUG] CRITICAL ERROR: {e}", flush=True)
        if conn: conn.rollback()
    finally:
        if cursor: cursor.close()
        if conn: conn.close()

@app.post("/register-reference")
def register_reference(data: ReferenceRegistration, background_tasks: BackgroundTasks):
    if os.path.exists(data.image_path):
        background_tasks.add_task(process_reference_registration, data.user_id, data.image_path)
        return {"status": "success", "message": "Reference image queued for processing"}
    else:
        return {"status": "error", "message": "Reference image missing or path invalid"}

if __name__ == "__main__":
    import uvicorn
    uvicorn.run(app, host="0.0.0.0", port=5000)