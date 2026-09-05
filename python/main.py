from fastapi import FastAPI, BackgroundTasks
from pydantic import BaseModel
import subprocess
import os
import sys
import cv2
import shutil
import numpy as np
import mariadb
from insightface.app import FaceAnalysis

app = FastAPI()

running_exams = {}

# 1. Initialize the InsightFace Buffalo_L Model ONCE
face_app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider'])
face_app.prepare(ctx_id=0, det_size=(640, 640), det_thresh=0.1)

class ExamSessionRequest(BaseModel):
    session_id: int

class FaceRegistration(BaseModel):
    user_id: int
    folder_path: str

def run_exam_recognition(session_id: int):
    log_path = f"/app/shared/exam_{session_id}_debug.log"
    print(f"[DEBUG] Attempting to spawn recognition script for session {session_id}", flush=True)
    
    try:
        with open(log_path, "w") as log_file:
            log_file.write(f"Spawning session {session_id}...\n")
            process = subprocess.Popen(
                [sys.executable, "session_face_recognition_optimize.py", str(session_id)],
                stdout=log_file,
                stderr=subprocess.STDOUT
            )
            running_exams[session_id] = process
            process.wait()
            log_file.write(f"\nProcess exited with code: {process.returncode}\n")
            print(f"[DEBUG] Session {session_id} exited with code {process.returncode}", flush=True)
    except Exception as e:
        print(f"[ERROR] Failed to spawn process: {e}", flush=True)
        with open(log_path, "a") as log_file:
            log_file.write(f"\nCRITICAL ERROR spawning subprocess: {str(e)}\n")
    finally:
        if session_id in running_exams:
            del running_exams[session_id]

@app.post("/start-exam")
def start_exam(req: ExamSessionRequest, background_tasks: BackgroundTasks):
    print(f"[DEBUG] Received HTTP POST /start-exam for session_id: {req.session_id}", flush=True)
    if req.session_id in running_exams:
        print(f"[WARNING] Session {req.session_id} is already running.", flush=True)
        return {"status": "error", "message": "Exam is already running"}
        
    background_tasks.add_task(run_exam_recognition, req.session_id)
    return {"status": "started", "session_id": req.session_id}

@app.post("/stop-exam")
def stop_exam(req: ExamSessionRequest):
    print(f"[DEBUG] Received HTTP POST /stop-exam for session_id: {req.session_id}", flush=True)
    session_id = req.session_id
    if session_id in running_exams:
        process = running_exams[session_id]
        process.terminate()
        del running_exams[session_id]
        return {"status": "stopped", "session_id": session_id}
        
    return {"status": "ignored", "message": "No active process found"}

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

def train_single_folder(person_folder_path, processed_destination_root):
    valid_extensions = ('.jpg', '.jpeg', '.png', '.bmp', '.webp')
    user_id = os.path.basename(os.path.normpath(person_folder_path))
    
    conn = None
    cursor = None
    try:
        print(f"Connecting to database for User {user_id}...", flush=True)
        # Using Docker network DB credentials
        conn = mariadb.connect(
            user="root", 
            password="psm",
            host="db",
            port=3306, 
            database="psm_db"
        )
        cursor = conn.cursor()
        angle_count = 0
        
        for filename in os.listdir(person_folder_path):
            if filename.lower().endswith(valid_extensions):
                image_path = os.path.join(person_folder_path, filename)
                embedding = get_face_embedding(image_path)

                if embedding is not None:
                    vector_string = str(embedding)
                    query = "INSERT INTO facial_embedding (user_id, face_embedding) VALUES (?, VEC_FromText(?))"
                    cursor.execute(query, (user_id, vector_string))
                    angle_count += 1
                    print(f"Saved embedding for: {filename}", flush=True)
        
        if angle_count > 0:
            update_query = "UPDATE student SET has_face = 1 WHERE user_id = ?"
            cursor.execute(update_query, (user_id,))
            conn.commit()
            print(f"Success! Processed {angle_count} faces.", flush=True)
        else:
            update_query = "UPDATE student SET has_face = 0 WHERE user_id = ?"
            cursor.execute(update_query, (user_id,))
            conn.commit()
            print("Failed: No faces found in images.", flush=True)
            
    except Exception as e:
        print(f"Database error: {e}", flush=True)
        if conn:
            conn.rollback()
        raise e  
    finally:
        if cursor:
            cursor.close()
        if conn:
            conn.close()
        move_folder(person_folder_path, processed_destination_root)

# API Endpoint to replace CLI execution
@app.post("/register-face")
def register_face(data: FaceRegistration):
    folder_to_train = data.folder_path
    processed_archive = "/app/shared/user_face" 
    
    print(f"Received request to train folder: {folder_to_train}", flush=True)

    if os.path.exists(folder_to_train) and os.path.isdir(folder_to_train):
        try:
            train_single_folder(folder_to_train, processed_archive)
            print("Training completed successfully.", flush=True)
            return {"status": "success", "message": "Training completed"}
        except Exception as e:
            print(f"PYTHON CRASHED: {str(e)}", flush=True)
            return {"status": "error", "message": str(e)}
    else:
        print(f"Error: Folder does not exist at {folder_to_train}", flush=True)
        return {"status": "error", "message": "Folder does not exist"}

if __name__ == "__main__":
    import uvicorn
    uvicorn.run(app, host="0.0.0.0", port=5000)