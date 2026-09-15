import time
import mariadb
import socket
import concurrent.futures
from urllib.parse import urlparse
from datetime import datetime

# Reusing your exact ping logic
def ping_camera(rtsp_url):
    try:
        parsed = urlparse(rtsp_url)
        host = parsed.hostname
        port = parsed.port if parsed.port else 80
        if not host: return 'offline'
        
        sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        sock.settimeout(1.0) 
        result = sock.connect_ex((host, port))
        sock.close()
        return 'active' if result == 0 else 'offline'
    except Exception:
        return 'offline'

def check_camera(cam):
    cam_id, rtsp, current_status = cam
    new_status = ping_camera(rtsp)
    return cam_id, new_status, current_status

def monitor_cameras():
    print("Camera Monitor Daemon is running...", flush=True)
    while True:
        try:
            conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
            cursor = conn.cursor()
            
            # Fetch all cameras
            cursor.execute("SELECT camera_id, rtsp, operational_status FROM camera")
            cameras = cursor.fetchall()
            
            updates = []
            
            # Ping all cameras at the exact same time
            with concurrent.futures.ThreadPoolExecutor(max_workers=10) as executor:
                futures = [executor.submit(check_camera, cam) for cam in cameras]
                for future in concurrent.futures.as_completed(futures):
                    cam_id, new_status, current_status = future.result()
                    
                    # Only update the database if the status actually changed
                    # (this prevents hammering the database with unnecessary writes)
                    if new_status != (current_status.lower() if current_status else 'offline'):
                        updates.append((new_status, cam_id))
            
            if updates:
                cursor.executemany("UPDATE camera SET operational_status = ? WHERE camera_id = ?", updates)
                conn.commit()
                print(f"[{datetime.now()}] Status changed for {len(updates)} camera(s). DB Updated.", flush=True)
            
            conn.close()
            
        except Exception as e:
            print(f"[{datetime.now()}] Database Error: {e}", flush=True)
        
        # Wait 10 seconds before checking the network again
        time.sleep(10)

if __name__ == "__main__":
    monitor_cameras()