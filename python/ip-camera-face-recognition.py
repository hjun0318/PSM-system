import cv2
import numpy as np
import mariadb
import time
import threading
from insightface.app import FaceAnalysis

# 1. INITIALIZE INSIGHTFACE ON GPU
app = FaceAnalysis(name='buffalo_l', providers=['CUDAExecutionProvider'])
app.prepare(ctx_id=0, det_size=(640, 640))


class WirelessVideoStream:
    """Handles continuous, non-blocking frame grabbing from the IP stream in a separate thread."""
    def __init__(self, src):
        self.stream = cv2.VideoCapture(src)
        if not self.stream.isOpened():
            print(f"❌ Error: Could not open wireless stream: {src}")
            self.started = False
            return
            
        self.started = True
        self.ret, self.frame = self.stream.read()
        self.read_lock = threading.Lock()
        
        # Start background daemon thread
        self.thread = threading.Thread(target=self.update, args=())
        self.thread.daemon = True
        self.thread.start()

    def update(self):
        while self.started:
            ret, frame = self.stream.read()
            if not ret:
                print("⚠️ Stream disconnected or failed to read frame.")
                self.started = False
                break
            with self.read_lock:
                self.ret = ret
                self.frame = frame

    def read(self):
        with self.read_lock:
            # Return a copy to avoid memory conflicts during simultaneous AI analysis
            if self.frame is not None:
                return self.ret, self.frame.copy()
            return self.ret, None

    def stop(self):
        self.started = False
        if self.stream.isOpened():
            self.stream.release()


def query_best_match(cursor, live_vector):
    """Sends the live vector to MariaDB, joins facial_embedding with users to get the name,

    and lets the engine perform vector distance calculation.
    """
    vector_str = str(live_vector.tolist())
    
    # Updated Query: JOINs facial_embedding with users table to pull the name string via user_id
    query = """
        SELECT u.name, VEC_DISTANCE_COSINE(fe.face_embedding, VEC_FromText(?)) as distance 
        FROM facial_embedding fe
        INNER JOIN users u ON fe.user_id = u.user_id
        ORDER BY distance ASC 
        LIMIT 1
    """
    
    try:
        cursor.execute(query, (vector_str,))
        result = cursor.fetchone()
        
        if result:
            person_name, distance = result
            return person_name, distance
    except mariadb.Error as e:
        print(f"❌ Database query error: {e}")
        
    return "Unknown", float('inf')


def start_realtime_recognition(distance_threshold=0.55):
    """Starts the threaded wireless stream and performs real-time face matching via MariaDB lookups."""
    
    # Establish persistent connection to MariaDB (Updated database name to 'psm')
    try:
        conn = mariadb.connect(
            user="root", password="psm", host="127.0.0.1", port=3306, database="psm_db"
        )
        cursor = conn.cursor()
        print("📥 Connected to MariaDB Vector Database successfully.")
    except mariadb.Error as e:
        print(f"❌ Database connection error: {e}. Exiting.")
        return

    # --- WIRELESS STREAM CONFIGURATION ---
    IP_WITH_PORT = "192.168.0.123:8888" 
    USERNAME = "jun"
    PASSWORD = "jun"
    
    # High-speed stream URL string formatted with credentials
    STREAM_URL = f"http://{USERNAME}:{PASSWORD}@{IP_WITH_PORT}/video"
    
    print(f"Connecting to wireless camera feed at: http://{IP_WITH_PORT}/video")
    vs = WirelessVideoStream(STREAM_URL)
    
    if not vs.started:
        cursor.close()
        conn.close()
        return

    print("\n🎥 Wireless streaming thread initialized. Press 'q' to quit.")
    prev_frame_time = 0
    
    while True:
        ret, frame = vs.read()
        if not ret or frame is None:
            time.sleep(0.01)  # Brief pause waiting for the next valid thread frame
            continue

        # Pass the current live frame straight to the GPU
        faces = app.get(frame)

        # Process every face visible in the video frame
        for face in faces:
            bbox = face.bbox.astype(int)
            cv2.rectangle(frame, (bbox[0], bbox[1]), (bbox[2], bbox[3]), (0, 255, 0), 2)

            # Extract the live 512-d embedding
            live_vector = face.normed_embedding

            # Let MariaDB handle the heavy calculation natively
            best_match_name, distance = query_best_match(cursor, live_vector)

            # Cosine distance evaluation rule
            if distance > distance_threshold:
                best_match_name = "Unknown"

            # Create UI text overlay displaying Name instead of ID
            label = f"{best_match_name} (Dist: {distance:.2f})"
            cv2.putText(frame, label, (bbox[0], bbox[1] - 10), 
                        cv2.FONT_HERSHEY_SIMPLEX, 0.6, (255, 255, 255), 2)

        # Calculate and render FPS
        new_frame_time = time.time()
        fps = int(1 / (new_frame_time - prev_frame_time)) if (new_frame_time - prev_frame_time) > 0 else 0
        prev_frame_time = new_frame_time
        cv2.putText(frame, f"FPS: {fps}", (10, 30), cv2.FONT_HERSHEY_SIMPLEX, 1, (0, 255, 255), 2)

        cv2.imshow("Real-Time Face Recognition (Wireless + MariaDB Vector)", frame)

        if cv2.waitKey(1) & 0xFF == ord('q'):
            break

    # Clean up assets safely
    vs.stop()
    cv2.destroyAllWindows()
    cursor.close()
    conn.close()
    print("🔌 Database connection and stream closed cleanly.")


if __name__ == "__main__":
    start_realtime_recognition(distance_threshold=0.55)