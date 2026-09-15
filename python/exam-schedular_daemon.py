import time
import mariadb
import json
import socket
import urllib.request
from urllib.parse import urlparse
from datetime import datetime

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

def trigger_api(endpoint, session_id):
    url = f"http://127.0.0.1:5000/{endpoint}"
    data = json.dumps({"session_id": session_id}).encode('utf-8')
    req = urllib.request.Request(url, data=data, headers={'Content-Type': 'application/json'})
    try:
        urllib.request.urlopen(req, timeout=5)
    except Exception as e:
        print(f"API Error ({endpoint}): {e}", flush=True)

def check_and_start_exams():
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor(dictionary=True)
        
        # FORCE THE DATABASE TO USE MALAYSIA TIME (+08:00)
        cursor.execute("SET time_zone = '+08:00'")
        
        # --- 1. AUTO-START ---
        query_start = """
            SELECT session_id, exam_hall_id 
            FROM exam_session 
            WHERE LOWER(status) IN ('off', 'scheduled') 
            AND is_auto_start = 1 
            AND CONCAT(exam_date, ' ', IFNULL(auto_start_time, start_time)) <= NOW() 
            AND CONCAT(exam_date, ' ', IFNULL(auto_end_time, end_time)) > NOW()
        """
        cursor.execute(query_start)
        for exam in cursor.fetchall():
            session_id = exam['session_id']
            print(f"[{datetime.now()}] Auto-starting Session {session_id}...", flush=True)

            cursor.execute("SELECT camera_id, rtsp FROM camera WHERE exam_hall_id = ?", (exam['exam_hall_id'],))
            for cam in cursor.fetchall():
                status = ping_camera(cam['rtsp'])
                cursor.execute("UPDATE camera SET operational_status = ? WHERE camera_id = ?", (status, cam['camera_id']))
            
            cursor.execute("UPDATE exam_session SET status = 'starting' WHERE session_id = ?", (session_id,))
            conn.commit()

            trigger_api("start-exam", session_id)
            
        # --- 2. AUTO-STOP ---
        # UPDATED: Now checks is_auto_end = 1 specifically
        query_stop = """
            SELECT session_id 
            FROM exam_session 
            WHERE LOWER(status) IN ('active', 'starting')
            AND is_auto_end = 1 
            AND CONCAT(exam_date, ' ', IFNULL(auto_end_time, end_time)) <= NOW()
        """
        cursor.execute(query_stop)
        for exam in cursor.fetchall():
            session_id = exam['session_id']
            print(f"[{datetime.now()}] Auto-stopping Session {session_id}...", flush=True)

            cursor.execute("UPDATE exam_session SET status = 'ended' WHERE session_id = ?", (session_id,))
            conn.commit()

            trigger_api("stop-exam", session_id)

        conn.close()
    except Exception as e:
        print(f"Watchdog Error: {e}", flush=True)

if __name__ == "__main__":
    print("Exam Scheduler Watchdog is running...", flush=True)
    while True:
        check_and_start_exams()
        time.sleep(1)