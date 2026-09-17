import time
import mariadb
from datetime import datetime

def check_and_start_exams():
    try:
        # NEW FIX: Added autocommit=True to prevent stale transaction snapshots
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cursor = conn.cursor(dictionary=True)
        
        # 1. AUTO-START
        query_start = """
            SELECT session_id 
            FROM exam_session 
            WHERE LOWER(status) IN ('off', 'scheduled', 'pending') 
            AND is_auto_start = 1 
            AND CONCAT(exam_date, ' ', IFNULL(NULLIF(auto_start_time, ''), start_time)) <= (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
            AND CONCAT(exam_date, ' ', IFNULL(NULLIF(auto_end_time, ''), end_time)) > (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
        """
        cursor.execute(query_start)
        for exam in cursor.fetchall():
            session_id = exam['session_id']
            print(f"[{datetime.now()}] Auto-starting Session {session_id}...", flush=True)
            cursor.execute("UPDATE exam_session SET status = 'Active' WHERE session_id = ?", (session_id,))
            
        # 2. AUTO-STOP
        query_stop = """
            SELECT session_id 
            FROM exam_session 
            WHERE LOWER(status) IN ('active', 'starting')
            AND is_auto_end = 1 
            AND CONCAT(exam_date, ' ', IFNULL(NULLIF(auto_end_time, ''), end_time)) <= (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
        """
        cursor.execute(query_stop)
        for exam in cursor.fetchall():
            session_id = exam['session_id']
            print(f"[{datetime.now()}] Auto-stopping Session {session_id}...", flush=True)
            cursor.execute("UPDATE exam_session SET status = 'Ended' WHERE session_id = ?", (session_id,))

        conn.close()
    except Exception as e:
        print(f"Watchdog Error: {e}", flush=True)

if __name__ == "__main__":
    print("Exam Scheduler Watchdog is running...", flush=True)
    while True:
        check_and_start_exams()
        time.sleep(2)