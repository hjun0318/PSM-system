"""
Video Stream Host (benchmark helper service)
============================================
Hosts the MP4 files in shared/accuracy_tests/videos as *live* camera feeds so that the
recognition benchmark (recognition_benchmark.py) consumes a video exactly like it would
consume an IP camera: frames arrive one-by-one at the camera frame rate and are dropped
if the consumer is too slow.

Design follows the existing camera_preview.py / DemoVideoStream pattern (OpenCV decode +
Flask multipart MJPEG). Each multipart part additionally carries
    X-Frame-Index : 0-based index of the frame inside the MP4 (used for ground-truth alignment)
    X-Frame-Pts   : presentation time of the frame in seconds
    X-Send-Ts     : wall-clock time (epoch seconds) when the frame was published
so the consumer can measure end-to-end latency and align predictions with ground truth.
The stream is still a standard MJPEG stream, so it can also be opened with
cv2.VideoCapture("http://video_host:5006/stream/<file>") or a browser <img>.

Endpoints
---------
GET /health
GET /videos                               -> list of hosted MP4s with fps / frames / size
GET /stream/<file>?rate=1&loop=0&q=95      -> live MJPEG feed
        rate = playback speed (1 = real time like a camera, 0 = as fast as the client reads,
               i.e. lossless "every frame" mode for accuracy evaluation)
        loop = 1 to loop forever (camera-like), 0 to end after the last frame
        q    = JPEG quality of the published frames (default 95)
GET /snapshot/<file>?frame=N               -> single JPEG frame

This file does not modify the database or any existing file.
"""
import os
import time
import threading

import cv2
from flask import Flask, Response, jsonify, request, abort

HOST_PORT = int(os.environ.get("VIDEO_HOST_PORT", "5006"))
VIDEO_DIR = os.environ.get("BENCH_VIDEO_DIR", "/app/shared/accuracy_tests/videos")

app = Flask(__name__)
_meta_cache = {}
_meta_lock = threading.Lock()
_active_streams = {}
_active_lock = threading.Lock()


def _safe_path(name):
    base = os.path.basename(str(name or "").strip())
    if not base.lower().endswith(".mp4"):
        return None
    path = os.path.join(VIDEO_DIR, base)
    return path if os.path.isfile(path) else None


def video_meta(path):
    st = os.stat(path)
    key = (path, st.st_mtime, st.st_size)
    with _meta_lock:
        if key in _meta_cache:
            return _meta_cache[key]
    cap = cv2.VideoCapture(path)
    fps = float(cap.get(cv2.CAP_PROP_FPS) or 0.0)
    if not (1.0 <= fps <= 120.0):
        fps = 25.0
    meta = {
        "file": os.path.basename(path),
        "fps": round(fps, 3),
        "frames": int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0),
        "width": int(cap.get(cv2.CAP_PROP_FRAME_WIDTH) or 0),
        "height": int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT) or 0),
        "size_mb": round(st.st_size / 1048576.0, 2),
    }
    meta["duration_sec"] = round(meta["frames"] / fps, 2) if fps > 0 else 0
    cap.release()
    with _meta_lock:
        _meta_cache[key] = meta
    return meta


def generate_hosted_stream(path, rate=1.0, loop=False, quality=95, stream_key=None):
    """Publish frames of `path` paced at rate x native FPS (rate<=0: unpaced / back-pressured)."""
    meta = video_meta(path)
    fps = meta["fps"]
    frame_dt = 1.0 / fps
    encode_param = [int(cv2.IMWRITE_JPEG_QUALITY), int(quality)]
    cap = cv2.VideoCapture(path)
    idx = 0
    t_start = time.time()
    print(f"[VIDEO HOST] Streaming '{meta['file']}' @ {fps:.2f} FPS rate={rate} loop={loop}", flush=True)
    try:
        while True:
            ret, frame = cap.read()
            if not ret or frame is None:
                if loop:
                    cap.release()
                    cap = cv2.VideoCapture(path)
                    idx = 0
                    t_start = time.time()
                    continue
                break

            if rate > 0:
                # Real-time pacing exactly like DemoVideoStream: frame N is due at N / (fps * rate)
                due = t_start + (idx * frame_dt) / rate
                sleep_s = due - time.time()
                if sleep_s > 0.002:
                    time.sleep(sleep_s)

            ok, buf = cv2.imencode(".jpg", frame, encode_param)
            if not ok:
                idx += 1
                continue
            jpeg = buf.tobytes()
            head = (
                b"--frame\r\n"
                b"Content-Type: image/jpeg\r\n"
                + f"Content-Length: {len(jpeg)}\r\n".encode()
                + f"X-Frame-Index: {idx}\r\n".encode()
                + f"X-Frame-Pts: {idx * frame_dt:.4f}\r\n".encode()
                + f"X-Send-Ts: {time.time():.6f}\r\n\r\n".encode()
            )
            yield head + jpeg + b"\r\n"
            if stream_key is not None:
                with _active_lock:
                    if stream_key in _active_streams:
                        _active_streams[stream_key]["frame"] = idx
            idx += 1
        yield b"--frame--\r\n"
    except GeneratorExit:
        print(f"[VIDEO HOST] Client disconnected from '{meta['file']}' at frame {idx}.", flush=True)
    finally:
        cap.release()
        if stream_key is not None:
            with _active_lock:
                _active_streams.pop(stream_key, None)


@app.route("/health")
def health():
    with _active_lock:
        active = list(_active_streams.values())
    return jsonify({"ok": True, "service": "video_stream_host", "video_dir": VIDEO_DIR, "active_streams": active})


@app.route("/videos")
def list_videos():
    items = []
    if os.path.isdir(VIDEO_DIR):
        for f in sorted(os.listdir(VIDEO_DIR)):
            p = os.path.join(VIDEO_DIR, f)
            if f.lower().endswith(".mp4") and os.path.isfile(p):
                try:
                    items.append(video_meta(p))
                except Exception as e:
                    items.append({"file": f, "error": str(e)})
    return jsonify({"ok": True, "videos": items})


@app.route("/stream/<path:name>")
def stream(name):
    path = _safe_path(name)
    if path is None:
        abort(404)
    rate = max(0.0, min(8.0, float(request.args.get("rate", 1.0))))
    loop = request.args.get("loop", "0") in ("1", "true", "yes")
    quality = max(50, min(100, int(request.args.get("q", 95))))
    key = f"{os.path.basename(path)}#{time.time():.6f}"
    with _active_lock:
        _active_streams[key] = {"file": os.path.basename(path), "rate": rate, "loop": loop, "frame": 0,
                                "client": request.remote_addr, "started": time.time()}
    return Response(generate_hosted_stream(path, rate, loop, quality, key),
                    mimetype="multipart/x-mixed-replace; boundary=frame",
                    headers={"Cache-Control": "no-cache, no-store", "X-Video-Fps": str(video_meta(path)["fps"])})


@app.route("/snapshot/<path:name>")
def snapshot(name):
    path = _safe_path(name)
    if path is None:
        abort(404)
    n = max(0, int(request.args.get("frame", 0)))
    cap = cv2.VideoCapture(path)
    cap.set(cv2.CAP_PROP_POS_FRAMES, n)
    ret, frame = cap.read()
    cap.release()
    if not ret:
        abort(404)
    ok, buf = cv2.imencode(".jpg", frame, [int(cv2.IMWRITE_JPEG_QUALITY), 90])
    return Response(buf.tobytes(), mimetype="image/jpeg")


if __name__ == "__main__":
    print(f"Starting Video Stream Host on port {HOST_PORT} (videos: {VIDEO_DIR})", flush=True)
    app.run(host="0.0.0.0", port=HOST_PORT, threaded=True)
