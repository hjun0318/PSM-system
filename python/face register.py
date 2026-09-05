import os
import shutil
import numpy as np
import cv2
import mariadb
from fastapi import FastAPI, BackgroundTasks
from pydantic import BaseModel
from insightface.app import FaceAnalysis

app = FastAPI()

# 1. Initialize the InsightFace Buffalo_L Model ONCE
face_app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider'])
face_app.prepare(ctx_id=0, det_size=(640, 640), det_thresh=0.1)

class FaceRegistration(BaseModel):
    folder_path: str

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
        
        if angle_count > 0:
            update_query = "UPDATE student SET has_face = 1 WHERE user_id = ?"
            cursor.execute(update_query, (user_id,))
            conn.commit()
            cursor.close()
            conn.close()
            move_folder(person_folder_path, processed_destination_root)
        else:
            update_query = "UPDATE student SET has_face = 0 WHERE user_id = ?"
            cursor.execute(update_query, (user_id,))
            conn.commit()
            cursor.close()
            conn.close()
        
    except Exception as e:
        print(f"Error: {e}")
        if conn:
            conn.rollback()

# API Endpoint to replace CLI execution
@app.post("/register-face")
def register_face(data: FaceRegistration, background_tasks: BackgroundTasks):
    folder_to_train = data.folder_path
    processed_archive = "/app/shared/user_face" 
    
    if os.path.exists(folder_to_train) and os.path.isdir(folder_to_train):
        background_tasks.add_task(train_single_folder, folder_to_train, processed_archive)
        return {"status": "success", "message": "Training started in background"}
    else:
        return {"status": "error", "message": "Folder does not exist"}