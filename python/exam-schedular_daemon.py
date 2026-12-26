import os
import time
import mariadb
import socket
from urllib.parse import urlparse
from datetime import datetime, timedelta

# Global throttle dictionary to prevent notification flooding: {session_id: last_alert_timestamp}
last_camera_alert_time = {}

def is_hall_demo_mode(hall_id):
    if not hall_id:
        return False
    hid = int(hall_id)
    shared_flag = f"/app/shared/demo_mode/hall_{hid}.flag"
    legacy_flag = f"/tmp/psm_demo_mode_hall_{hid}"
    return os.path.isfile(shared_flag) or os.path.isfile(legacy_flag)

def ping_camera(rtsp_url):
    try:
        parsed = urlparse(rtsp_url)
        host = parsed.hostname
        port = parsed.port if parsed.port else (554 if parsed.scheme == 'rtsp' else 80)
        
        if not host: 
            return 'offline'
        
        sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        sock.settimeout(1.5) 
        result = sock.connect_ex((host, port))
        sock.close()
        
        return 'active' if result == 0 else 'offline'
    except Exception:
        return 'offline'

def send_db_notification(cursor, user_id, message, msg_type="Exam Session"):
    # Use Malaysia time (UTC+8) to match web/db.php
    now_str = (datetime.utcnow() + timedelta(hours=8)).strftime('%Y-%m-%d %H:%M:%S')
    cursor.execute(
        "INSERT INTO notification (user_id, message, type, is_read, created_at) VALUES (?, ?, ?, 0, ?)",
        (user_id, message, msg_type, now_str)
    )

def check_and_start_exams():
    try:
        # Added autocommit=True to prevent stale transaction snapshots
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cursor = conn.cursor(dictionary=True)
        
        # 1. AUTO-START WITH CAMERA VALIDATION
        query_start = """
            SELECT es.session_id, hs.exam_hall_id, es.course_code, eh.location
            FROM exam_session es
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            LEFT JOIN exam_hall eh ON hs.exam_hall_id = eh.exam_hall_id
            WHERE LOWER(es.status) IN ('off', 'scheduled', 'pending') 
            AND hs.is_auto_start = 1 
            AND CONCAT(hs.exam_date, ' ', IFNULL(NULLIF(hs.auto_start_time, ''), hs.start_time)) <= (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
            AND CONCAT(hs.exam_date, ' ', IFNULL(NULLIF(es.auto_end_time, ''), es.end_time)) > (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
        """
        cursor.execute(query_start)
        pending_starts = cursor.fetchall()

        for exam in pending_starts:
            session_id = exam['session_id']
            hall_id = exam['exam_hall_id']
            course_code = exam['course_code'] or 'Exam'
            location = exam['location'] or 'Exam Hall'

            # --- CAMERA VALIDATION ---
            hall_demo_mode = is_hall_demo_mode(hall_id)
            active_cameras = 0
            active_attendance_cameras = 0
            active_temp_leave_cameras = 0
            total_cameras = 0

            if hall_id:
                cursor.execute("""
                    SELECT camera_id, rtsp, COALESCE(source_type, 'rtsp') AS source_type, type, operational_status,
                           TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS age_sec
                    FROM camera
                    WHERE exam_hall_id = ?
                """, (hall_id,))
                hall_cameras = cursor.fetchall()
                for cam in hall_cameras:
                    total_cameras += 1
                    rtsp = cam['rtsp'].strip() if cam['rtsp'] else ""
                    src_type = (cam.get('source_type') or 'rtsp').strip().lower()
                    cam_id = cam['camera_id']
                    cam_type = (cam.get('type') or 'attendance').strip().lower()
                    is_hardware = (src_type == 'hardware' or rtsp.lower().startswith('hardware://'))

                    if hall_demo_mode:
                        status = 'active'
                    elif is_hardware:
                        age_sec = cam.get('age_sec')
                        is_live_hw = (age_sec is not None and int(age_sec) <= 15 and (cam.get('operational_status') or '').strip().lower() == 'active')
                        status = 'active' if is_live_hw else 'offline'
                    else:
                        status = ping_camera(rtsp) if rtsp else 'offline'

                    if status == 'active':
                        active_cameras += 1
                        if cam_type == 'temp leave':
                            active_temp_leave_cameras += 1
                        else:
                            active_attendance_cameras += 1
                    cursor.execute("UPDATE camera SET operational_status = ? WHERE camera_id = ?", (status, cam_id))

            # STRICT VALIDATION: Auto-start requires >= 2 live cameras (>= 1 attendance AND >= 1 temp leave),
            # unless Demo Mode is enabled for this hall.
            if not hall_demo_mode and (active_cameras < 2 or active_attendance_cameras < 1 or active_temp_leave_cameras < 1):
                now_epoch = time.time()
                last_alert = last_camera_alert_time.get(session_id, 0)

                print(
                    f"[{datetime.now()}] [Auto-Start BLOCKED] Session {session_id} ({course_code}): "
                    f"Hall {hall_id} ({location}) has {active_attendance_cameras} Attendance, {active_temp_leave_cameras} Temp Leave camera(s) online (requires >=1 of each).",
                    flush=True
                )

                # Send warning notification once per 60 seconds to avoid spamming
                if now_epoch - last_alert >= 60:
                    last_camera_alert_time[session_id] = now_epoch
                    alert_msg = (
                        f"Cannot auto-start Session #{session_id} ({course_code}) in {location}: Requires at least 2 online cameras "
                        f"(minimum 1 'Attendance' and 1 'Temp Leave'). Currently online: "
                        f"{active_attendance_cameras} Attendance, {active_temp_leave_cameras} Temp Leave."
                    )
                    
                    # Notify assigned invigilators & admins (deduplicated per user_id)
                    notified_uids = set()
                    cursor.execute("SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = ?", (session_id,))
                    for inv in cursor.fetchall():
                        if inv['user_id'] not in notified_uids:
                            notified_uids.add(inv['user_id'])
                            send_db_notification(cursor, inv['user_id'], alert_msg, "Security Alert")
                    
                    cursor.execute("SELECT user_id FROM users WHERE LOWER(role) IN ('admin', 'administrator')")
                    for adm in cursor.fetchall():
                        if adm['user_id'] not in notified_uids:
                            notified_uids.add(adm['user_id'])
                            send_db_notification(cursor, adm['user_id'], alert_msg, "Security Alert")

                # Skip starting this session until required cameras are online
                continue

            # Live cameras meet requirement: Proceed to start session!
            print(f"[{datetime.now()}] [Auto-Start SUCCESS] Auto-starting Session {session_id} ({course_code}) with {active_cameras}/{total_cameras} live camera(s)...", flush=True)
            # Ensure attendance_record rows exist for all enrolled students before activating
            cursor.execute("""
                INSERT INTO attendance_record (session_id, matric_id, status)
                SELECT ?, rc.matric_id, 'Absent'
                FROM registered_course rc
                WHERE rc.course_code = ?
                  AND NOT EXISTS (
                      SELECT 1 FROM attendance_record ar
                      WHERE ar.session_id = ? AND ar.matric_id = rc.matric_id
                  )
            """, (session_id, course_code, session_id))
            cursor.execute("UPDATE exam_session SET status = 'Active' WHERE session_id = ?", (session_id,))

            # Clear any blocked alert state
            last_camera_alert_time.pop(session_id, None)

            # Notify Invigilators
            cursor.execute("SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = ?", (session_id,))
            for inv in cursor.fetchall():
                send_db_notification(cursor, inv['user_id'], f"Exam session #{session_id} ({course_code}) has AUTO-STARTED in {location}.", "Exam Session")

            # Notify Enrolled Students
            cursor.execute("SELECT DISTINCT s.user_id FROM registered_course rc JOIN student s ON rc.matric_id = s.matric_id WHERE rc.course_code = ?", (course_code,))
            for stu in cursor.fetchall():
                send_db_notification(cursor, stu['user_id'], f"Your exam session #{session_id} ({course_code}) has AUTO-STARTED. Please remain seated and face the camera.", "Exam Session")
            
        # 2. AUTO-STOP (respects per-course end_time / auto_end_time inside shared sittings)
        query_stop = """
            SELECT es.session_id, es.sitting_id, es.course_code
            FROM exam_session es
            JOIN hall_sitting hs ON es.sitting_id = hs.sitting_id
            WHERE LOWER(es.status) IN ('active', 'starting', 'paused')
            AND es.is_auto_end = 1 
            AND CONCAT(hs.exam_date, ' ', COALESCE(NULLIF(es.auto_end_time, ''), es.end_time)) <= (UTC_TIMESTAMP() + INTERVAL 8 HOUR)
        """
        cursor.execute(query_stop)
        stopped_exams = cursor.fetchall()
        for exam in stopped_exams:
            import hashlib
            import hmac
            import json
            import os
            import urllib.request

            session_id = exam['session_id']
            course_code = exam['course_code'] or 'Exam'
            print(f"[{datetime.now()}] Auto-stopping Session {session_id} ({course_code})...", flush=True)
            cursor.execute("UPDATE exam_session SET status = 'Ended' WHERE session_id = ?", (session_id,))
            conn.commit()

            python_api_base = os.environ.get("PSM_PYTHON_API_URL", "http://python:5000").rstrip("/")
            web_base = os.environ.get("PSM_WEB_BASE_URL", "http://web").rstrip("/")

            # Stop AI monitoring for this session (fail-soft)
            try:
                stop_req = urllib.request.Request(
                    f"{python_api_base}/stop-exam",
                    data=json.dumps({"session_id": session_id}).encode("utf-8"),
                    headers={"Content-Type": "application/json"},
                    method="POST"
                )
                with urllib.request.urlopen(stop_req, timeout=3):
                    pass
            except Exception as stop_err:
                print(f"[{datetime.now()}] Auto-stop AI notify skipped for Session {session_id}: {stop_err}", flush=True)

            # Generate cached PDF report cleanly matching manual end
            try:
                db_secret = DB_CONFIG.get("password", "").encode("utf-8")
                sig = hmac.new(db_secret, f"generate_report:{session_id}".encode("utf-8"), hashlib.sha256).hexdigest()
                rep_req = urllib.request.Request(
                    f"{web_base}/api/api-generate-report.php?session_id={session_id}",
                    headers={"X-PSM-Internal-Key": sig},
                    method="GET"
                )
                with urllib.request.urlopen(rep_req, timeout=30) as rep_resp:
                    rep_resp.read(256)
            except Exception as rep_err:
                print(f"[{datetime.now()}] Auto-end report generation error for Session {session_id}: {rep_err}", flush=True)

            # Notify assigned invigilators (matches update-session.php so popup click opens report)
            cursor.execute("SELECT DISTINCT i.user_id FROM session_invigilator si JOIN invigilator i ON si.invigilator_id = i.invigilator_id WHERE si.session_id = ?", (session_id,))
            for inv in cursor.fetchall():
                send_db_notification(
                    cursor,
                    inv['user_id'],
                    f"Exam session #{session_id} ({course_code}) has ENDED. Final attendance report is ready.",
                    "Session Ended"
                )

            # Notify all Admins (matches update-session.php)
            cursor.execute("SELECT user_id FROM users WHERE LOWER(role) = 'admin'")
            for adm in cursor.fetchall():
                send_db_notification(
                    cursor,
                    adm['user_id'],
                    f"Exam session #{session_id} ({course_code}) has concluded. Attendance report generated.",
                    "Session Ended"
                )
            conn.commit()

        conn.close()
    except Exception as e:
        print(f"Watchdog Error: {e}", flush=True)

if __name__ == "__main__":
    print("Exam Scheduler Watchdog is running...", flush=True)
    while True:
        check_and_start_exams()
        time.sleep(2)
