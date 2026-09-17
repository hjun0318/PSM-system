import time
import mariadb
import socket
from urllib.parse import urlparse

def ping_camera(rtsp_url):
    try:
        parsed = urlparse(rtsp_url)
        host = parsed.hostname
        # Default to 554 for RTSP, 80 for HTTP if port is omitted
        port = parsed.port if parsed.port else (554 if parsed.scheme == 'rtsp' else 80)
        
        if not host: 
            return 'offline'
        
        # Fast 1.5-second socket ping
        sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        sock.settimeout(1.5) 
        result = sock.connect_ex((host, port))
        sock.close()
        
        return 'active' if result == 0 else 'offline'
    except Exception:
        return 'offline'

def monitor_cameras():
    try:
        # autocommit=True prevents stale transaction data
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cursor = conn.cursor(dictionary=True)
        
        cursor.execute("SELECT camera_id, rtsp FROM camera")
        cameras = cursor.fetchall()
        
        for cam in cameras:
            cam_id = cam['camera_id']
            rtsp = cam['rtsp'].strip() if cam['rtsp'] else ""
            
            if not rtsp:
                continue
                
            status = ping_camera(rtsp)
            cursor.execute("UPDATE camera SET operational_status = ? WHERE camera_id = ?", (status, cam_id))
            
        conn.close()
    except Exception as e:
        print(f"Camera Monitor Error: {e}", flush=True)

if __name__ == "__main__":
    print("Camera Monitor Daemon is running...", flush=True)
    while True:
        monitor_cameras()
        # Ping all cameras every 10 seconds to keep the database fresh
        time.sleep(10)