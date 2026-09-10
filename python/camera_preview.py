import os
# Added 'nobuffer' and reduced analyzeduration to kill FFMPEG's internal cache
os.environ["OPENCV_FFMPEG_CAPTURE_OPTIONS"] = "rtsp_transport;tcp|stimeout;3000000|fflags;nobuffer|analyzeduration;1000000"

import cv2
import mariadb
import time
from flask import Flask, Response

app = Flask(__name__)
PREVIEW_PORT = 5002

def get_rtsp_url(camera_id):
    try:
        conn = mariadb.connect(user="root", password="psm", host="db", port=3306, database="psm_db")
        cursor = conn.cursor()
        cursor.execute("SELECT rtsp FROM camera WHERE camera_id = ?", (camera_id,))
        result = cursor.fetchone()
        conn.close()
        return result[0].strip() if result else None
    except Exception as e:
        print(f"DB Error: {e}")
        return None

def generate_preview_stream(camera_id):
    rtsp_url = get_rtsp_url(camera_id)
    
    if not rtsp_url:
        yield (b'--frame\r\nContent-Type: text/plain\r\n\r\nCamera not found in DB.\r\n')
        return

    print(f"Starting on-demand preview for Camera {camera_id}: {rtsp_url}")
    stream = cv2.VideoCapture(rtsp_url, cv2.CAP_FFMPEG)
    
    # Force the backend to only keep 1 frame in memory (drops older frames if we fall behind)
    stream.set(cv2.CAP_PROP_BUFFERSIZE, 1)
    
    stream.set(cv2.CAP_PROP_FRAME_WIDTH, 640)
    stream.set(cv2.CAP_PROP_FRAME_HEIGHT, 480)

    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), 60]
    fail_count = 0

    try:
        while True:
            # stream.read() will block naturally at the exact framerate of your camera
            ret, frame = stream.read()
            if not ret:
                fail_count += 1
                if fail_count > 30: 
                    print(f"Stream dropped for Camera {camera_id}.")
                    break
                time.sleep(0.1)
                continue
                
            fail_count = 0
            
            timestamp = time.strftime("%Y-%m-%d %H:%M:%S")
            cv2.putText(frame, f"LIVE PREVIEW - {timestamp}", (10, 20), cv2.FONT_HERSHEY_SIMPLEX, 0.5, (0, 255, 0), 1)

            ret, buffer = cv2.imencode('.jpg', frame, encode_param)
            frame_bytes = buffer.tobytes()

            yield (b'--frame\r\n'
                   b'Content-Type: image/jpeg\r\n\r\n' + frame_bytes + b'\r\n')
                   
            # REMOVED time.sleep(0.04) - Let OpenCV sync directly with the stream's hardware clock
            
    except GeneratorExit:
        print(f"Client disconnected. Shutting down stream for Camera {camera_id}.")
    finally:
        stream.release()

@app.route('/preview/<int:camera_id>')
def preview_feed(camera_id):
    return Response(generate_preview_stream(camera_id), mimetype='multipart/x-mixed-replace; boundary=frame')

if __name__ == "__main__":
    print(f"Starting Dedicated Camera Preview Service on port {PREVIEW_PORT}...")
    app.run(host='0.0.0.0', port=PREVIEW_PORT, threaded=True, use_reloader=False)