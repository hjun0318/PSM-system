from fastapi import FastAPI, BackgroundTasks
from pydantic import BaseModel
import os
import sys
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

def move_folder(source_path, destination_root):
    try:
        if not os.path.exists(destination_root):
            os.makedirs(destination_root)
            
        folder_name = os.path.basename(os.path.normpath(source_path))
        destination_path = os.path.join(destination_root, folder_name)
        
        # Forcefully delete the leftover folder if it exists
        if os.path.exists(destination_path):
            shutil.rmtree(destination_path)

        shutil.move(source_path, destination_path)
    except Exception as e:
        print(f"Failed to move folder: {e}")

def send_notification(user_id, message, notif_type="System Alert"):
    url = "http://web/api-trigger-notification.php"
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
        
        # 1. Extract Vectors
        new_embeddings = []
        filenames = []
        for filename in os.listdir(temp_folder_path):
            if filename.lower().endswith(valid_extensions):
                image_path = os.path.join(temp_folder_path, filename)
                embedding = get_face_embedding(image_path)
                if embedding is not None:
                    new_embeddings.append(np.array(embedding, dtype=np.float32))
                    filenames.append(filename)

        print(f"[DEBUG] Successfully extracted faces from {len(new_embeddings)} images.", flush=True)

        if len(new_embeddings) != 10:
            print("[DEBUG] FAILED: Did not find exactly 10 faces.", flush=True)
            send_notification(user_id, f"Registration failed: Found {len(new_embeddings)}/10 valid faces. Please ensure your face is clearly visible in all photos.", "Error")
            shutil.rmtree(temp_folder_path)
            return

        anchor = new_embeddings[0]
        print(f"[DEBUG] Anchor image selected: {filenames[0]}", flush=True)
        
        # Rule 2: Intra-batch Validation (Contamination & Duplicates)
        for i in range(1, len(new_embeddings)):
            dist = compute_distance(anchor, new_embeddings[i])
            print(f"[DEBUG] Compare Anchor vs {filenames[i]} -> Distance: {dist:.4f}", flush=True)
            
            # Increased threshold to 0.60 to account for head tilting and lighting changes
            if dist > 0.60:
                print(f"[DEBUG] REJECTED: Distance {dist:.4f} is > 0.60. (Likely a different person)", flush=True)
                send_notification(user_id, "Registration failed: Multiple different people detected in your uploaded photos.", "Error")
                shutil.rmtree(temp_folder_path)
                return
            if dist < 0.001:
                print(f"[DEBUG] REJECTED: Distance {dist:.4f} is too small. (Identical duplicate photo)", flush=True)
                send_notification(user_id, "Registration failed: Duplicate identical photos detected. You must provide 10 distinct angles.", "Error")
                shutil.rmtree(temp_folder_path)
                return

        # Rule 3: Fraud Check against existing DB records
        cursor.execute("SELECT face_embedding FROM facial_embedding WHERE user_id = ?", (user_id,))
        old_records = cursor.fetchall()
        
        if old_records:
            print("[DEBUG] Existing face records found. Performing Fraud Check...", flush=True)
            matched_identity = False
            for old_raw in old_records:
                old_vec = parse_stored_vector(old_raw[0])
                old_dist = compute_distance(anchor, old_vec)
                print(f"[DEBUG] Compare Anchor vs DB Record -> Distance: {old_dist:.4f}", flush=True)
                
                if old_dist <= 0.5: # Slightly looser tolerance for aging over time
                    matched_identity = True
                    break
                    
            if not matched_identity:
                print("[DEBUG] REJECTED: Fraud Check Failed. Anchor does not match DB.", flush=True)
                send_notification(user_id, "Security Alert: The submitted face does not match your existing registered identity. Update rejected.", "Security Alert")
                shutil.rmtree(temp_folder_path)
                return

            print("[DEBUG] Fraud Check Passed. Deleting old embeddings...", flush=True)
            cursor.execute("DELETE FROM facial_embedding WHERE user_id = ?", (user_id,))
            old_archive_dir = os.path.join(processed_destination_root, str(user_id))
            if os.path.exists(old_archive_dir):
                shutil.rmtree(old_archive_dir)

        # 4. Final Insert
        print("[DEBUG] Inserting new embeddings into MariaDB...", flush=True)
        for emb in new_embeddings:
            cursor.execute("INSERT INTO facial_embedding (user_id, face_embedding) VALUES (?, VEC_FromText(?))", (user_id, str(emb.tolist())))

        cursor.execute("UPDATE student SET has_face = 1 WHERE user_id = ?", (user_id,))
        conn.commit()
        
        move_folder(temp_folder_path, processed_destination_root)
        send_notification(user_id, "Biometric update successful! Your 10-angle face registration is fully verified and active.", "Success")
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
        # Fire and forget: Python processes the 10 images while PHP has already returned the UI to the user
        background_tasks.add_task(process_face_registration, data.user_id, folder_to_train, processed_archive)
        return {"status": "success", "message": "Training queued"}
    else:
        return {"status": "error", "message": "Temp folder missing"}

class ReferenceRegistration(BaseModel):
    user_id: int
    image_path: str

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