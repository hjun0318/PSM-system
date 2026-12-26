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


def ensure_camera_columns(cursor):
    cursor.execute("SHOW COLUMNS FROM camera LIKE 'source_type'")
    if not cursor.fetchone():
        cursor.execute("ALTER TABLE camera ADD COLUMN source_type VARCHAR(20) NOT NULL DEFAULT 'rtsp' AFTER rtsp")
    cursor.execute("SHOW COLUMNS FROM camera LIKE 'last_seen'")
    if not cursor.fetchone():
        cursor.execute("ALTER TABLE camera ADD COLUMN last_seen DATETIME NULL DEFAULT NULL AFTER operational_status")


def monitor_cameras():
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db", autocommit=True)
        cursor = conn.cursor(dictionary=True)
        cursor.execute("SET time_zone = '+08:00'")
        ensure_camera_columns(cursor)

        cursor.execute("""
            SELECT camera_id, rtsp, COALESCE(source_type, 'rtsp') AS source_type,
                   TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS secs_since_seen
            FROM camera
        """)
        cameras = cursor.fetchall()

        for cam in cameras:
            cam_id = cam['camera_id']
            rtsp = cam['rtsp'].strip() if cam['rtsp'] else ""
            src_type = (cam.get('source_type') or 'rtsp').strip().lower()

            # Browser Hardware Camera Node: online if frames arrived within the last 18 seconds
            if src_type == 'hardware' or rtsp.lower().startswith('hardware://'):
                secs = cam.get('secs_since_seen')
                status = 'active' if (secs is not None and int(secs) <= 18) else 'offline'
                cursor.execute("UPDATE camera SET operational_status = ? WHERE camera_id = ?", (status, cam_id))
                continue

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
        time.sleep(10)
