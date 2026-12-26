"""
Face Recognition Benchmark (accuracy / latency / performance)
=============================================================
Evaluates the PSM recognition pipeline on a hosted video stream (video_stream_host.py) against
ground truth, using *exactly the same recognition code as the live system*: this module imports
central_ai_engine.py (unchanged) and calls its InsightFace buffalo_l detector and ArcFace
recogniser, its SimpleIOUTracker, is_valid_face_geometry(), compute_sharpness(),
parse_stored_vector(), load_embeddings_for_db() and its thresholds (DET_CONF_THRESHOLD,
RECOGNITION_DISTANCE_THRESHOLD, MIN_RECOGNIZE_SHARPNESS, ALERT_* gates, UNKNOWN_CONFIRM_STRIKES ...).
Importing central_ai_engine only loads the models; its camera threads, DB writers and Flask server
are guarded by `if __name__ == "__main__"` and are NOT started. The benchmark only performs
read-only SELECTs on the database (embeddings) and never writes to it.

Pipeline per received frame (mirrors ai_harvester_loop + background_recognition_worker):
  resize to TARGET_DETECT_WIDTH -> detector_model.detect(640x640) -> conf >= DET_CONF_THRESHOLD
  -> SimpleIOUTracker.update -> is_valid_face_geometry -> sharpness >= MIN_RECOGNIZE_SHARPNESS
  -> recognition_model.get(frame, Face(kps)) -> cosine distance to every stored embedding
  -> accept best match if distance <= RECOGNITION_DISTANCE_THRESHOLD
Track-level behaviour (identity cache TTLs 5.0 s / 0.35 s / 0.12 s, unknown strikes with the
alert gates, 4-strike confirmation, 0.48 cosine de-duplication of unknown alerts) is simulated on
the video clock so the result is deterministic.

Modes
  realtime   : stream paced at camera FPS, newest frame wins (frames are dropped when the
               pipeline is slower than the camera) -> measures live latency / throughput.
  every_frame: stream back-pressured, every frame is processed -> complete accuracy evaluation.

Ground truth (shared/benchmark/ground_truth)
  <video>.xml   ChokePoint ground-truth XML (eye coordinates per person per frame)
  <video>.json  {"identities": {pid: {"matric": "AI240126"|null, "label": str}},
                 "frames": {"<idx>": [{"pid": pid, "bbox": [x1,y1,x2,y2]}]}}

Usage
  python3 recognition_benchmark.py                      # Flask API on BENCH_PORT (5007)
  python3 recognition_benchmark.py run --video crowd.mp4 --mode every_frame
  python3 recognition_benchmark.py make-gt --run <run_id> --labels labels.json --video crowd.mp4
"""
import os
import sys
import json
import time
import uuid
import glob
import argparse
import threading
import urllib.request
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict

import numpy as np
import cv2

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import central_ai_engine as engine          # <- same models, helpers and thresholds as the live engine
from insightface.app.common import Face
from insightface.utils import face_align
from flask import Flask, Response, request, jsonify

BENCH_PORT = int(os.environ.get("BENCH_PORT", "5007"))
VIDEO_HOST_URL = os.environ.get("VIDEO_HOST_URL", "http://video_host:5006").rstrip("/")
BENCH_DIR = os.environ.get("BENCH_DIR", "/app/shared/benchmark")
GT_DIR = os.path.join(BENCH_DIR, "ground_truth")
RESULT_DIR = os.path.join(BENCH_DIR, "results")
CHOKEPOINT_MP4_OFFSET = int(os.environ.get("CHOKEPOINT_MP4_OFFSET", "1"))
SWEEP_THRESHOLDS =[round(0.30 + 0.05 * i, 2) for i in range(11)]   # 0.30 .. 0.80

flask_app = Flask(__name__)
runs_lock = threading.Lock()
runs = {}


# ==========================================
# 1. HOSTED STREAM READER (camera-like)
# ==========================================
class HostedStreamReader:
    """Reads the multipart MJPEG feed of video_stream_host.py.
    realtime    -> keeps only the newest frame (same semantics as WirelessVideoStream/global_raw_frames)
    every_frame -> hands over every frame (TCP back-pressure slows the host down, nothing is dropped)"""

    def __init__(self, url, keep_all):
        self.url = url
        self.keep_all = keep_all
        self.cond = threading.Condition()
        self.latest = None
        self.queue = []
        self.ended = False
        self.error = None
        self.received = 0
        self.stop_flag = False
        self.t = threading.Thread(target=self._run, daemon=True)
        self.t.start()

    def _run(self):
        try:
            resp = urllib.request.urlopen(self.url, timeout=30)
            while not self.stop_flag:
                line = resp.readline()
                if not line:
                    break
                line = line.strip()
                if line == b"--frame--":
                    break
                if line != b"--frame":
                    continue
                headers = {}
                while True:
                    h = resp.readline()
                    if not h or h in (b"\r\n", b"\n"):
                        break
                    k, _, v = h.decode("latin-1").partition(":")
                    headers[k.strip().lower()] = v.strip()
                n = int(headers.get("content-length", "0"))
                data = resp.read(n) if n > 0 else b""
                recv_ts = time.time()
                if not data:
                    continue
                item = {
                    "jpeg": data,
                    "index": int(headers.get("x-frame-index", self.received)),
                    "pts": float(headers.get("x-frame-pts", 0.0)),
                    "send_ts": float(headers.get("x-send-ts", recv_ts)),
                    "recv_ts": recv_ts,
                }
                with self.cond:
                    self.received += 1
                    if self.keep_all:
                        while len(self.queue) >= 8 and not self.stop_flag:
                            self.cond.wait(0.2)          # back-pressure
                        self.queue.append(item)
                    else:
                        self.latest = item
                    self.cond.notify_all()
            resp.close()
        except Exception as e:
            self.error = str(e)
        finally:
            with self.cond:
                self.ended = True
                self.cond.notify_all()

    def get(self, timeout=5.0):
        with self.cond:
            end = time.time() + timeout
            while True:
                if self.keep_all and self.queue:
                    item = self.queue.pop(0)
                    self.cond.notify_all()
                    return item
                if not self.keep_all and self.latest is not None:
                    item, self.latest = self.latest, None
                    return item
                if self.ended or self.stop_flag:
                    return None
                remaining = end - time.time()
                if remaining <= 0:
                    return None
                self.cond.wait(remaining)

    def stop(self):
        self.stop_flag = True
        with self.cond:
            self.cond.notify_all()


# ==========================================
# 2. GALLERY + GROUND TRUTH
# ==========================================
def load_gallery(db_name="psm_db", gallery_json=None):
    """Embeddings exactly as the engine loads them (facial_embedding JOIN users JOIN student, L2-normalised)."""
    if gallery_json:
        with open(gallery_json, encoding="utf-8") as f:
            rows = json.load(f)
        vecs, names, matrics = [], [], []
        for r in rows:
            v = engine.parse_stored_vector(r["face_embedding"])
            if v is None or v.size == 0 or np.linalg.norm(v) == 0:
                continue
            vecs.append((v / np.linalg.norm(v)).astype(np.float32))
            names.append(r["name"])
            matrics.append(r["matric_id"])
        mat = np.vstack(vecs).astype(np.float32) if vecs else None
        return mat, names, matrics, None
    mat, names, matrics, _uids, err = engine.load_embeddings_for_db(db_name)
    return mat, names, matrics, err


def find_ground_truth(video_file):
    stem = os.path.splitext(os.path.basename(video_file))[0]
    cands = [stem, stem.replace("chokepoint_", "")]
    for c in cands:
        for ext in (".json", ".xml"):
            p = os.path.join(GT_DIR, c + ext)
            if os.path.isfile(p):
                return p
    return None


def load_ground_truth(path, frame_offset=0):
    """Returns {"type": "eyes"|"boxes", "identities": {pid: {...}}, "frames": {idx: [ann, ...]}}"""
    if path is None:
        return None
    if path.endswith(".xml"):
        # ChokePoint frame numbers follow the JPEG file names, which skip the empty parts of the
        # sequence. The MP4 files were encoded from the sorted JPEG list with one extra leading frame,
        # so MP4 frame index = ordinal position of the JPEG + CHOKEPOINT_MP4_OFFSET (verified by PSNR).
        root = ET.parse(path).getroot()
        frames, ids = {}, {}
        ordered = sorted(root.iter("frame"), key=lambda fr: int(fr.get("number")))
        for ordinal, fr in enumerate(ordered):
            idx = ordinal + CHOKEPOINT_MP4_OFFSET + frame_offset
            anns = []
            for p in fr.iter("person"):
                pid = p.get("id")
                le, re_ = p.find("leftEye"), p.find("rightEye")
                if le is None or re_ is None:
                    continue
                anns.append({"pid": pid,
                             "le": (float(le.get("x")), float(le.get("y"))),
                             "re": (float(re_.get("x")), float(re_.get("y")))})
                ids.setdefault(pid, {"matric": f"CP{int(pid):04d}", "label": f"ChokePoint #{pid}"})
            if anns:
                frames[idx] = anns
        return {"type": "eyes", "identities": ids, "frames": frames, "file": os.path.basename(path)}
    with open(path, encoding="utf-8") as f:
        d = json.load(f)
    frames = {int(k) + frame_offset: v for k, v in d.get("frames", {}).items()}
    return {"type": "boxes", "identities": d.get("identities", {}), "frames": frames,
            "file": os.path.basename(path), "notes": d.get("notes", "")}


def assign_ground_truth(gt, frame_idx, dets):
    """dets: list of (bbox, kps). Returns list of pid|None aligned with dets."""
    out = [None] * len(dets)
    if gt is None:
        return out
    anns = gt["frames"].get(frame_idx, [])
    if not anns:
        return out
    used = set()
    if gt["type"] == "eyes":
        pairs = []
        for di, (bb, kps) in enumerate(dets):
            x1, y1, x2, y2 = bb
            mx, my = (x2 - x1) * 0.10, (y2 - y1) * 0.10
            dmid = ((kps[0][0] + kps[1][0]) / 2.0, (kps[0][1] + kps[1][1]) / 2.0) if kps is not None else ((x1 + x2) / 2, (y1 + y2) / 2)
            for ai, a in enumerate(anns):
                inside = all((x1 - mx) <= e[0] <= (x2 + mx) and (y1 - my) <= e[1] <= (y2 + my) for e in (a["le"], a["re"]))
                if inside:
                    gmid = ((a["le"][0] + a["re"][0]) / 2.0, (a["le"][1] + a["re"][1]) / 2.0)
                    pairs.append((float(np.hypot(gmid[0] - dmid[0], gmid[1] - dmid[1])), di, ai))
        for _d, di, ai in sorted(pairs):
            if out[di] is None and ai not in used:
                out[di] = anns[ai]["pid"]
                used.add(ai)
    else:
        pairs = []
        for di, (bb, _k) in enumerate(dets):
            for ai, a in enumerate(anns):
                iou = engine.compute_iou(bb, a["bbox"])
                if iou >= 0.30:
                    pairs.append((-iou, di, ai))
        for _n, di, ai in sorted(pairs):
            if out[di] is None and ai not in used:
                out[di] = anns[ai]["pid"]
                used.add(ai)
    return out


def gt_total_faces(gt, frame_indices):
    if gt is None:
        return 0
    return sum(len(gt["frames"].get(i, [])) for i in frame_indices)


# ==========================================
# 3. METRICS
# ==========================================
def pct(a, b):
    return round(100.0 * a / b, 2) if b else None


def stats_ms(values):
    if not values:
        return {"n": 0}
    a = np.asarray(values, dtype=np.float64)
    return {"n": int(a.size), "mean": round(float(a.mean()), 2), "p50": round(float(np.percentile(a, 50)), 2),
            "p95": round(float(np.percentile(a, 95)), 2), "p99": round(float(np.percentile(a, 99)), 2),
            "min": round(float(a.min()), 2), "max": round(float(a.max()), 2)}


def face_outcome(gt_matric, gt_in_gallery, pred_matric):
    if gt_matric is None and not gt_in_gallery:
        return "IMPOSTOR_ACCEPT" if pred_matric else "CORRECT_REJECT"
    if pred_matric is None:
        return "MISSED"
    return "CORRECT" if pred_matric.upper() == gt_matric.upper() else "WRONG_ID"


def face_metrics(records, threshold, pre=""):
    """records: evaluated faces with gt_pid known. Recomputes outcomes for any threshold.
    pre = "" (live engine), "f_" (flip TTA) or "t_" (flip TTA + causal track template)."""
    c = Counter()
    for r in records:
        bm, bd = r.get(pre + "best_matric"), r.get(pre + "best_dist")
        pred = bm if (bm is not None and bd is not None and bd <= threshold) else None
        c[face_outcome(r["gt_matric"], r["gt_in_gallery"], pred)] += 1
    genuine = c["CORRECT"] + c["WRONG_ID"] + c["MISSED"]
    impostor = c["IMPOSTOR_ACCEPT"] + c["CORRECT_REJECT"]
    accepted = c["CORRECT"] + c["WRONG_ID"] + c["IMPOSTOR_ACCEPT"]
    prec = pct(c["CORRECT"], accepted)
    rec = pct(c["CORRECT"], genuine)
    f1 = round(2 * prec * rec / (prec + rec), 2) if (prec and rec) else (0.0 if (prec is not None and rec is not None) else None)
    return {
        "threshold": threshold, "genuine_faces": genuine, "impostor_faces": impostor,
        "correct": c["CORRECT"], "wrong_id": c["WRONG_ID"], "missed": c["MISSED"],
        "impostor_accept": c["IMPOSTOR_ACCEPT"], "correct_reject": c["CORRECT_REJECT"],
        "accuracy_pct": pct(c["CORRECT"] + c["CORRECT_REJECT"], genuine + impostor),
        "identification_rate_pct": rec, "precision_pct": prec, "recall_pct": rec, "f1_pct": f1,
        "frr_pct": pct(c["MISSED"] + c["WRONG_ID"], genuine), "fnmr_unknown_pct": pct(c["MISSED"], genuine),
        "misidentification_pct": pct(c["WRONG_ID"], genuine),
        "far_pct": pct(c["IMPOSTOR_ACCEPT"], impostor),
    }


def pipeline_summary(records, threshold, pre):
    """Accuracy block for one pipeline variant: metrics at the threshold, sweep, leave-one-out FAR, size bins, rank-1, EER."""
    recs = [r for r in records if r.get(pre + "best_matric") is not None]
    if not recs:
        return None
    loo = [r[pre + "best_other_dist"] for r in recs if r["gt_in_gallery"] and r.get(pre + "best_other_dist") is not None]
    gal = [r for r in recs if r["gt_in_gallery"]]
    sizes = {}
    for lo, hi, key in ((0, 64, "32-63px"), (64, 96, "64-95px"), (96, 100000, ">=96px")):
        sizes[key] = face_metrics([r for r in recs if lo <= r["size"] < hi], threshold, pre)
    per_id = defaultdict(Counter)
    for r in recs:
        pred = r[pre + "best_matric"] if r[pre + "best_dist"] <= threshold else None
        per_id[r["gt_pid"]][face_outcome(r["gt_matric"], r["gt_in_gallery"], pred)] += 1
    remap = [{"dist_to_gt": r.get(pre + "dist_to_gt"), "best_other_dist": r.get(pre + "best_other_dist")} for r in recs]
    return {
        "face_level": face_metrics(recs, threshold, pre),
        "threshold_sweep": [face_metrics(recs, t, pre) for t in SWEEP_THRESHOLDS],
        "leave_one_out_impostor": {"threshold": threshold, "probes": len(loo), "false_accepts": int(sum(1 for x in loo if x <= threshold)),
                                   "far_pct": pct(sum(1 for x in loo if x <= threshold), len(loo)),
                                   "min_impostor_distance": round(min(loo), 4) if loo else None},
        "leave_one_out_sweep": [{"threshold": t, "probes": len(loo), "false_accepts": int(sum(1 for x in loo if x <= t)),
                                 "far_pct": pct(sum(1 for x in loo if x <= t), len(loo))} for t in SWEEP_THRESHOLDS],
        "face_level_by_size": sizes,
        "rank1_closed_set_pct": pct(sum(1 for r in gal if r[pre + "best_matric"] == r["gt_matric"].upper()), len(gal)),
        "eer": eer_estimate(remap),
        "per_identity": {pid: dict(c) for pid, c in per_id.items()},
    }


def eer_estimate(records):
    """Verification-style EER: genuine scores = distance to the correct identity's best embedding,
    impostor scores = best distance to any *other* identity (gallery) or to anyone (non-gallery)."""
    gen = [r["dist_to_gt"] for r in records if r.get("dist_to_gt") is not None]
    imp = [r["best_other_dist"] for r in records if r.get("best_other_dist") is not None]
    if not gen or not imp:
        return None
    gen, imp = np.sort(gen), np.sort(imp)
    best = None
    for t in np.linspace(0.0, 1.2, 1201):
        frr = 1.0 - np.searchsorted(gen, t, side="right") / gen.size
        far = np.searchsorted(imp, t, side="right") / imp.size
        gap = abs(frr - far)
        if best is None or gap < best[0]:
            best = (gap, t, frr, far)
    return {"eer_pct": round(100 * (best[2] + best[3]) / 2, 2), "eer_threshold": round(float(best[1]), 3),
            "genuine_dist_mean": round(float(gen.mean()), 4), "impostor_dist_mean": round(float(imp.mean()), 4),
            "genuine_n": int(gen.size), "impostor_n": int(imp.size)}


# ==========================================
# 4. BENCHMARK RUNNER
# ==========================================
class BenchmarkRun:
    def __init__(self, run_id, cfg):
        self.run_id = run_id
        self.cfg = cfg
        self.lock = threading.Lock()
        self.stop_event = threading.Event()
        self.status = "starting"
        self.error = None
        self.started_at = time.time()
        self.finished_at = None
        self.progress = {}
        self.latest_jpeg = None
        self.latest_seq = 0
        self.result = None
        self.thread = threading.Thread(target=self._run, daemon=True)
        self.thread.start()

    # ---------- helpers ----------
    def _set(self, **kw):
        with self.lock:
            for k, v in kw.items():
                setattr(self, k, v)

    def _publish(self, frame, hud):
        h, w = frame.shape[:2]
        disp = frame
        if w > engine.STREAM_MAX_WIDTH:
            s = engine.STREAM_MAX_WIDTH / float(w)
            disp = cv2.resize(frame, (engine.STREAM_MAX_WIDTH, int(h * s)), interpolation=cv2.INTER_AREA)
        ov = disp.copy()
        cv2.rectangle(ov, (6, 6), (min(disp.shape[1] - 6, 520), 14 + 20 * len(hud)), (15, 23, 42), -1)
        cv2.addWeighted(ov, 0.72, disp, 0.28, 0, disp)
        for i, line in enumerate(hud):
            cv2.putText(disp, line, (14, 24 + i * 20), cv2.FONT_HERSHEY_SIMPLEX, 0.48, (241, 245, 249), 1, cv2.LINE_AA)
        ok, buf = cv2.imencode(".jpg", disp, [int(cv2.IMWRITE_JPEG_QUALITY), 75])
        if ok:
            with self.lock:
                self.latest_jpeg = buf.tobytes()
                self.latest_seq += 1

    @staticmethod
    def _proc_cpu_seconds():
        try:
            with open("/proc/self/stat") as f:
                parts = f.read().split(")")[-1].split()
            tck = os.sysconf(os.sysconf_names["SC_CLK_TCK"])
            return (int(parts[11]) + int(parts[12])) / float(tck)
        except Exception:
            return None

    @staticmethod
    def _rss_mb():
        try:
            with open("/proc/self/status") as f:
                for line in f:
                    if line.startswith("VmRSS:"):
                        return round(int(line.split()[1]) / 1024.0, 1)
        except Exception:
            pass
        return None

    @staticmethod
    def _gpu_info():
        try:
            import subprocess
            out = subprocess.run(["nvidia-smi", "--query-gpu=name,memory.used,memory.total,utilization.gpu",
                                  "--format=csv,noheader,nounits"], capture_output=True, text=True, timeout=3)
            if out.returncode == 0 and out.stdout.strip():
                n, mu, mt, ut = [x.strip() for x in out.stdout.strip().splitlines()[0].split(",")]
                return {"name": n, "mem_used_mb": float(mu), "mem_total_mb": float(mt), "util_pct": float(ut)}
        except Exception:
            pass
        return None

    # ---------- main loop ----------
    def _run(self):
        cfg = self.cfg
        reader = None
        try:
            video = os.path.basename(cfg["video_file"])
            mode = cfg.get("mode", "every_frame")
            thr = float(cfg.get("distance_threshold", engine.RECOGNITION_DISTANCE_THRESHOLD))
            det_thr = float(cfg.get("det_conf_threshold", engine.DET_CONF_THRESHOLD))
            min_sharp = float(cfg.get("min_sharpness", engine.MIN_RECOGNIZE_SHARPNESS))
            save_crops = bool(cfg.get("save_track_crops", True))
            enhanced = bool(cfg.get("enhanced", True))
            flip_ms_list = []
            emb_dump = []
            batch_embed = bool(cfg.get("batch_embed", True))
            batch_sizes = []
            skip_confirmed = bool(cfg.get("skip_confirmed", mode == "realtime"))
            carry_strikes = bool(cfg.get("carry_strikes", True))
            strike_bank = {}          # tid -> (t, unit embedding, strikes) of recent gated unknown attempts
            cached_faces = 0

            def confirmed(t_id, t_v):
                ce_ = cache.get(t_id)
                return bool(ce_ and ce_.get("status") == "done" and ce_.get("matric") and t_v < ce_["until"])
            out_dir = os.path.join(RESULT_DIR, self.run_id)
            os.makedirs(out_dir, exist_ok=True)

            mat, names, matrics, err = load_gallery(cfg.get("db_name", "psm_db"), cfg.get("gallery_json"))
            if err or mat is None:
                raise RuntimeError(f"Cannot load gallery embeddings: {err or 'empty'}")
            gallery_ids = sorted(set(m.upper() for m in matrics))
            matrics_u = np.array([m.upper() for m in matrics])
            name_of = {m.upper(): n for m, n in zip(matrics, names)}

            gt_path = cfg.get("ground_truth") or find_ground_truth(video)
            if gt_path and not os.path.isabs(gt_path):
                gt_path = os.path.join(GT_DIR, gt_path)
            gt = load_ground_truth(gt_path, int(cfg.get("gt_frame_offset", 0))) if gt_path else None

            meta = json.loads(urllib.request.urlopen(f"{VIDEO_HOST_URL}/videos", timeout=10).read().decode())
            vmeta = next((v for v in meta.get("videos", []) if v.get("file") == video), None)
            if vmeta is None:
                raise RuntimeError(f"Video '{video}' is not hosted by video_stream_host")
            fps = float(vmeta["fps"])
            rate = 1.0 if mode == "realtime" else 0.0
            url = f"{VIDEO_HOST_URL}/stream/{urllib.request.quote(video)}?rate={rate}&loop=0&q={int(cfg.get('jpeg_quality', 95))}"
            reader = HostedStreamReader(url, keep_all=(mode != "realtime"))

            tracker = engine.SimpleIOUTracker(0)
            tracks = {}               # tid -> track summary
            cache = {}                # tid -> {"status","matric","until"}   (identity_cache on video clock)
            strikes = {}              # tid -> {"count","last"}             (unknown_track_strikes)
            alert_embs = []           # (time, emb) for UNKNOWN_DEDUP_COSINE_DIST
            alerts_raised = []
            face_records = []         # every recognised face
            box_rows = []             # every tracked detection (for ground-truth labelling)
            frame_perf = []
            processed_idx = []
            filt = Counter()
            detections_total = 0
            gt_faces_detected = 0
            cpu0, wall0 = self._proc_cpu_seconds(), time.time()
            gpu_samples = []
            first_frame_ts = None

            self._set(status="running", started_at=time.time())

            while not self.stop_event.is_set():
                item = reader.get(timeout=10.0)
                if item is None:
                    break
                t_got = time.time()
                if first_frame_ts is None:
                    first_frame_ts = t_got
                frame = cv2.imdecode(np.frombuffer(item["jpeg"], np.uint8), cv2.IMREAD_COLOR)
                if frame is None:
                    continue
                fidx = item["index"]
                vt = fidx / fps                                  # video clock (s)
                processed_idx.append(fidx)
                t0 = time.time()

                # ---- detection (identical to ai_harvester_loop) ----
                h, w = frame.shape[:2]
                if w > 1080:                                     # WirelessVideoStream / DemoVideoStream cap
                    frame = cv2.resize(frame, (1080, int(h * 1080.0 / w)), interpolation=cv2.INTER_AREA)
                    h, w = frame.shape[:2]
                target_h = int(h * (engine.TARGET_DETECT_WIDTH / w))
                small = cv2.resize(frame, (engine.TARGET_DETECT_WIDTH, target_h))
                sx, sy = w / engine.TARGET_DETECT_WIDTH, h / target_h
                td0 = time.time()
                bboxes, kpss = engine.detector_model.detect(small, input_size=(640, 640))
                t_det = (time.time() - td0) * 1000.0
                raw = [((int(b[0]), int(b[1]), int(b[2]), int(b[3])), k, float(b[4]))
                       for b, k in zip(bboxes, kpss) if float(b[4]) >= det_thr] if bboxes is not None else []
                dets = tracker.update(raw, fidx)
                detections_total += len(dets)

                full = []
                for tid, bb, kps, conf in dets:
                    x1, y1, x2, y2 = bb
                    full.append(((x1 * sx, y1 * sy, x2 * sx, y2 * sy), kps * np.array([sx, sy], dtype=np.float32), conf, tid))
                gt_pids = assign_ground_truth(gt, fidx, [(f[0], f[1]) for f in full])
                for (bb_r, _k, cf, tid_r) in full:
                    box_rows.append((fidx, tid_r, bb_r[0], bb_r[1], bb_r[2], bb_r[3], cf))
                gt_faces_detected += sum(1 for p in gt_pids if p is not None)

                # ---- batched embedding (real-time optimisation) ----
                # All valid faces of the frame and their mirror images are aligned and embedded in ONE ArcFace
                # inference. norm_crop + get_feat is exactly what recognition_model.get() does per face, so the
                # features are the same; only the number of GPU calls per frame drops from 2N to 1.
                pre_emb = {}
                if batch_embed and full:
                    idxs, imgs = [], []
                    for i, (bbox_raw, kps_raw, conf, tid) in enumerate(full):
                        bx1, by1, bx2, by2 = bbox_raw
                        okg, _r = engine.is_valid_face_geometry(bbox_raw, kps_raw, w, h)
                        if not okg:
                            continue
                        cp = frame[max(0, int(by1)):min(h, int(by2)), max(0, int(bx1)):min(w, int(bx2))]
                        shp = engine.compute_sharpness(cv2.cvtColor(cp, cv2.COLOR_BGR2GRAY) if cp is not None and cp.size > 0 else None)
                        if shp < min_sharp:
                            continue
                        if skip_confirmed and confirmed(tid, vt):
                            continue                                  # cached identity, no embedding needed
                        idxs.append(i)
                        imgs.append(face_align.norm_crop(frame, landmark=kps_raw, image_size=engine.recognition_model.input_size[0]))
                    if imgs:
                        tb0 = time.time()
                        batch = imgs + ([np.ascontiguousarray(a[:, ::-1]) for a in imgs] if enhanced else [])
                        feats = np.asarray(engine.recognition_model.get_feat(batch))
                        per_face_ms = (time.time() - tb0) * 1000.0 / len(imgs)
                        for j, i in enumerate(idxs):
                            pre_emb[i] = (feats[j], feats[len(imgs) + j] if enhanced else None, per_face_ms)
                        batch_sizes.append(len(batch))

                emb_times, match_times = [], []
                annotated = frame.copy()
                for fi_, ((bbox_raw, kps_raw, conf, tid), gpid) in enumerate(zip(full, gt_pids)):
                    x1, y1, x2, y2 = bbox_raw
                    fw, fh = x2 - x1, y2 - y1
                    gt_matric = None
                    gt_in_gallery = False
                    if gpid is not None:
                        gt_matric = (gt["identities"].get(gpid, {}) or {}).get("matric")
                        gt_in_gallery = bool(gt_matric) and gt_matric.upper() in gallery_ids
                        if not gt_in_gallery:
                            gt_matric = None
                    tr = tracks.setdefault(tid, {"tid": tid, "first_frame": fidx, "first_t": vt, "last_frame": fidx,
                                                 "gt_votes": Counter(), "attempts": 0, "accepted": Counter(),
                                                 "first_match": None, "first_match_t": None, "alert_t": None,
                                                 "best_sharp": -1.0, "max_size": 0, "n_frames": 0})
                    tr["last_frame"] = fidx
                    tr["n_frames"] += 1
                    tr["max_size"] = max(tr["max_size"], int(min(fw, fh)))
                    if gpid is not None:
                        tr["gt_votes"][gpid] += 1

                    # identity cache (same TTLs as ai_harvester_loop)
                    # Face-level accuracy evaluates EVERY valid face; the live identity cache only decides
                    # whether this face would have been a new recognition attempt for the track simulation.
                    ce = cache.get(tid)
                    live_attempt = not (ce and vt < ce["until"])

                    ok_geom, reason = engine.is_valid_face_geometry(bbox_raw, kps_raw, w, h)
                    crop = frame[max(0, int(y1)):min(h, int(y2)), max(0, int(x1)):min(w, int(x2))]
                    sharp = engine.compute_sharpness(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY) if crop is not None and crop.size > 0 else None)
                    if not ok_geom or sharp < min_sharp:
                        filt[reason if not ok_geom else "Blurry"] += 1
                        cv2.rectangle(annotated, (int(x1), int(y1)), (int(x2), int(y2)), (148, 163, 184), 1)
                        continue

                    # ---- real-time mode: a track confirmed within the identity-cache TTL keeps its name ----
                    # (same rule as the live engine: no new embedding until the 5 s cache expires)
                    if skip_confirmed and confirmed(tid, vt) and tr.get("last_rec"):
                        cp = cache[tid]["matric"]
                        rec = dict(tr["last_rec"])
                        rec.update({"frame": fidx, "t": round(vt, 3), "bbox": [round(x1), round(y1), round(x2), round(y2)],
                                    "size": int(min(fw, fh)), "det_conf": round(conf, 3), "sharpness": round(sharp, 1),
                                    "gt_pid": gpid, "gt_matric": gt_matric, "gt_in_gallery": gt_in_gallery,
                                    "emb_ms": 0.0, "live_attempt": False, "cached": True, "pred": cp})
                        for px in ("", "f_", "t_", "q_"):
                            if px + "best_dist" in rec:
                                rec[px + "best_matric"] = cp
                                rec[px + "best_dist"] = min(rec[px + "best_dist"], thr)
                                rec[px + "dist_to_gt"] = rec[px + "best_dist"] if (gt_in_gallery and gt_matric.upper() == cp) else None
                                rec[px + "best_other_dist"] = None        # not a new probe: excluded from leave-one-out
                        rec["outcome"] = face_outcome(gt_matric, gt_in_gallery, cp) if gpid is not None else "NO_GT"
                        face_records.append(rec)
                        cached_faces += 1
                        tr["faces"] = tr.get("faces", 0) + 1
                        cv2.rectangle(annotated, (int(x1), int(y1)), (int(x2), int(y2)), (16, 185, 129), 2)
                        cv2.putText(annotated, f"{cp} (cached)", (int(x1), max(14, int(y1) - 6)), cv2.FONT_HERSHEY_SIMPLEX, 0.45, (16, 185, 129), 1, cv2.LINE_AA)
                        continue

                    # ---- recognition (identical to background_recognition_worker) ----
                    te0 = time.time()
                    if fi_ in pre_emb:
                        emb, t_emb = pre_emb[fi_][0], pre_emb[fi_][2]
                    else:
                        emb = engine.recognition_model.get(frame, Face(kps=kps_raw))
                        t_emb = (time.time() - te0) * 1000.0
                    emb_times.append(t_emb)
                    v = emb.flatten() if (emb is not None and len(emb) > 0) else None
                    if v is None or np.linalg.norm(v) == 0:
                        continue
                    tm0 = time.time()
                    unit = v / np.linalg.norm(v)
                    sims = mat @ unit
                    bi = int(np.argmax(sims))
                    best_dist = 1.0 - float(sims[bi])
                    best_matric = matrics_u[bi]
                    pred = best_matric if best_dist <= thr else None
                    t_match = (time.time() - tm0) * 1000.0
                    match_times.append(t_match)

                    dist_to_gt, best_other = None, None
                    if gt_in_gallery:
                        m = matrics_u == gt_matric.upper()
                        dist_to_gt = 1.0 - float(sims[m].max())
                        best_other = 1.0 - float(sims[~m].max()) if (~m).any() else None
                    elif gpid is not None:
                        best_other = best_dist

                    rec = {"frame": fidx, "t": round(vt, 3), "track": tid, "bbox": [round(x1), round(y1), round(x2), round(y2)],
                           "size": int(min(fw, fh)), "det_conf": round(conf, 3), "sharpness": round(sharp, 1),
                           "best_matric": str(best_matric), "best_dist": round(best_dist, 4), "pred": pred,
                           "gt_pid": gpid, "gt_matric": gt_matric, "gt_in_gallery": gt_in_gallery,
                           "dist_to_gt": None if dist_to_gt is None else round(dist_to_gt, 4),
                           "best_other_dist": None if best_other is None else round(best_other, 4),
                           "emb_ms": round(t_emb, 2), "outcome": face_outcome(gt_matric, gt_in_gallery, pred) if gpid is not None else "NO_GT"}
                    rec["live_attempt"] = live_attempt

                    # ---- enhanced pipeline (benchmark only; the live engine is not changed) ----
                    # f_  flip test-time augmentation: average of the ArcFace embedding of the aligned face and of
                    #     its mirror image (standard ArcFace evaluation practice).
                    # t_  + plain causal track template: unweighted running mean of the flip-fused embeddings of the
                    #     same IoU track (past frames only). Kept for the ablation: it hurts when a track starts with
                    #     many tiny faces, because low-quality embeddings drift towards a common direction.
                    # q_  + quality-weighted track template (final design): faces are weighted by
                    #     q = min(1, size / 112)^2 (112 px = ArcFace input size, so a face at native resolution has
                    #     full weight), and every gallery identity is scored with the better of the current frame
                    #     and the template, so the template can only add evidence. Same gallery and threshold.
                    if enhanced:
                        tf0 = time.time()
                        if fi_ in pre_emb and pre_emb[fi_][1] is not None:
                            fv = np.asarray(pre_emb[fi_][1]).flatten()
                        else:
                            aimg = face_align.norm_crop(frame, landmark=kps_raw, image_size=engine.recognition_model.input_size[0])
                            fv = engine.recognition_model.get_feat(np.ascontiguousarray(aimg[:, ::-1])).flatten()
                        fused = unit + fv / max(np.linalg.norm(fv), 1e-9)
                        fused = fused / max(np.linalg.norm(fused), 1e-9)
                        q = min(1.0, min(fw, fh) / float(engine.recognition_model.input_size[0])) ** 2
                        tr["tsum"] = fused.copy() if tr.get("tsum") is None else tr["tsum"] + fused
                        tr["qsum"] = q * fused if tr.get("qsum") is None else tr["qsum"] + q * fused
                        tmpl = tr["tsum"] / max(np.linalg.norm(tr["tsum"]), 1e-9)
                        qtmpl = tr["qsum"] / max(np.linalg.norm(tr["qsum"]), 1e-9)
                        flip_ms_list.append((time.time() - tf0) * 1000.0)
                        sv_f = mat @ fused
                        for pre, sv in (("f_", sv_f), ("t_", mat @ tmpl), ("q_", np.maximum(sv_f, mat @ qtmpl))):
                            bj = int(np.argmax(sv))
                            rec[pre + "best_matric"] = str(matrics_u[bj])
                            rec[pre + "best_dist"] = round(1.0 - float(sv[bj]), 4)
                            if gt_in_gallery:
                                m2 = matrics_u == gt_matric.upper()
                                rec[pre + "dist_to_gt"] = round(1.0 - float(sv[m2].max()), 4)
                                rec[pre + "best_other_dist"] = round(1.0 - float(sv[~m2].max()), 4) if (~m2).any() else None
                            else:
                                rec[pre + "dist_to_gt"] = None
                                rec[pre + "best_other_dist"] = rec[pre + "best_dist"] if gpid is not None else None
                        emb_dump.append((len(face_records), unit.astype(np.float16), fused.astype(np.float16), q))
                        # the track behaviour (identity cache, unknown alerts) follows the improved engine
                        pred = rec["q_best_matric"] if rec["q_best_dist"] <= thr else None
                        best_dist = rec["q_best_dist"]
                    tr["last_rec"] = rec
                    face_records.append(rec)
                    tr["faces"] = tr.get("faces", 0) + 1

                    if save_crops and sharp > tr["best_sharp"]:
                        tr["best_sharp"] = sharp
                        ph, pw = int(fh * 0.40), int(fw * 0.30)
                        c2 = frame[max(0, int(y1) - ph):min(h, int(y2) + int(fh * 0.30)), max(0, int(x1) - pw):min(w, int(x2) + pw)]
                        if c2.size > 0:
                            os.makedirs(os.path.join(out_dir, "tracks"), exist_ok=True)
                            cv2.imwrite(os.path.join(out_dir, "tracks", f"{tid}.jpg"), c2)
                            tr["crop_frame"] = fidx

                    # ---- track state machine (identity_cache + unknown strikes) ----
                    if not live_attempt:
                        pass
                    elif pred is not None:
                        tr["attempts"] += 1
                        tr["accepted"][pred] += 1
                        if tr["first_match"] is None:
                            tr["first_match"], tr["first_match_t"] = pred, vt
                        strikes.pop(tid, None)
                        cache[tid] = {"status": "done", "matric": pred, "until": vt + 5.0,
                                      "label": f"{name_of.get(pred, pred)} ({pred})"}
                    else:
                        tr["attempts"] += 1
                        gate = (fw >= engine.ALERT_MIN_FACE_SIZE_PX and fh >= engine.ALERT_MIN_FACE_SIZE_PX
                                and conf >= engine.ALERT_DET_CONF_THRESHOLD and sharp >= engine.ALERT_MIN_SHARPNESS)
                        if gate:
                            st = strikes.get(tid, {"count": 0, "last": 0.0})
                            if vt - st["last"] > 6.0:
                                st = {"count": 0, "last": vt}
                            # real-time robustness: when frames are dropped the IoU tracker can split one person into
                            # several short tracks; a new track inherits the strikes of a recent unknown track of the
                            # same face (within 6 s and closer than the engine's unknown de-duplication distance)
                            if carry_strikes and st["count"] == 0:
                                prev = [b[2] for k_, b in strike_bank.items() if k_ != tid and vt - b[0] <= 6.0
                                        and (1.0 - float(np.dot(unit, b[1]))) < engine.UNKNOWN_DEDUP_COSINE_DIST]
                                if prev:
                                    st["count"] = max(prev)
                            st["count"] += 1
                            st["last"] = vt
                            strikes[tid] = st
                            strike_bank[tid] = (vt, unit, st["count"])
                            if st["count"] >= engine.UNKNOWN_CONFIRM_STRIKES:
                                alert_embs[:] = [a for a in alert_embs if vt - a[0] < 120.0]
                                dup = any((1.0 - float(np.dot(unit, a[1]))) < engine.UNKNOWN_DEDUP_COSINE_DIST for a in alert_embs)
                                if tr["alert_t"] is None:
                                    tr["alert_t"] = vt
                                if not dup:
                                    alert_embs.append((vt, unit))
                                    alerts_raised.append({"frame": fidx, "t": round(vt, 2), "track": tid, "gt_pid": gpid})
                                cache[tid] = {"status": "done", "matric": None, "until": vt + 0.35, "label": "Unknown"}
                            else:
                                cache[tid] = {"status": "verifying", "matric": None, "until": vt + 0.12, "label": "Verifying..."}
                        else:
                            cache[tid] = {"status": "verifying", "matric": None, "until": vt + 0.12, "label": "Verifying..."}

                    col = {"CORRECT": (16, 185, 129), "CORRECT_REJECT": (246, 130, 59), "MISSED": (11, 158, 245),
                           "WRONG_ID": (68, 68, 239), "IMPOSTOR_ACCEPT": (68, 68, 239)}.get(rec["outcome"], (226, 232, 240))
                    gt_txt = (gt["identities"].get(gpid, {}).get("label", gpid) if gpid else "no GT")
                    cv2.rectangle(annotated, (int(x1), int(y1)), (int(x2), int(y2)), col, 2)
                    cv2.putText(annotated, f"{pred or 'Unknown'} d={best_dist:.2f}", (int(x1), max(14, int(y1) - 6)),
                                cv2.FONT_HERSHEY_SIMPLEX, 0.45, col, 1, cv2.LINE_AA)
                    cv2.putText(annotated, f"GT: {gt_txt}", (int(x1), min(h - 4, int(y2) + 14)),
                                cv2.FONT_HERSHEY_SIMPLEX, 0.40, (226, 232, 240), 1, cv2.LINE_AA)

                t_total = (time.time() - t0) * 1000.0
                e2e = (time.time() - item["send_ts"]) * 1000.0
                frame_perf.append({"frame": fidx, "faces": len(dets), "recognised": len(emb_times), "det_ms": t_det,
                                   "emb_ms": sum(emb_times), "match_ms": sum(match_times), "total_ms": t_total,
                                   "e2e_ms": e2e, "queue_ms": (t0 - item["recv_ts"]) * 1000.0})
                for tid in list(cache.keys()):
                    if tid not in tracker.tracks:
                        cache.pop(tid, None)
                if len(frame_perf) % 30 == 1:
                    g = self._gpu_info()
                    if g:
                        gpu_samples.append(g)

                n = len(face_records)
                lab = [r for r in face_records if r["gt_pid"] is not None]
                ok_n = sum(1 for r in lab if r["outcome"] in ("CORRECT", "CORRECT_REJECT"))
                hud = [f"{video} [{mode}]  frame {fidx + 1}/{vmeta['frames']}  received {reader.received}  processed {len(processed_idx)}",
                       f"faces recognised {n} | labelled {len(lab)} | acc {pct(ok_n, len(lab)) or 0:.1f}% | alerts {len(alerts_raised)}",
                       f"latency det {t_det:.0f} ms  total {t_total:.0f} ms  e2e {e2e:.0f} ms"]
                self._publish(annotated, hud)
                with self.lock:
                    self.progress = {"frame": fidx, "total_frames": vmeta["frames"], "received": reader.received,
                                     "processed": len(processed_idx), "faces_recognised": n, "labelled": len(lab),
                                     "running_accuracy_pct": pct(ok_n, len(lab)), "alerts": len(alerts_raised),
                                     "last_total_ms": round(t_total, 1), "last_e2e_ms": round(e2e, 1)}

            wall = time.time() - wall0
            cpu1 = self._proc_cpu_seconds()
            if reader.error and not processed_idx:
                raise RuntimeError(f"Stream error: {reader.error}")

            # ---------- summarise ----------
            labelled = [r for r in face_records if r["gt_pid"] is not None]
            sweep = [face_metrics(labelled, t) for t in SWEEP_THRESHOLDS]
            at_thr = face_metrics(labelled, thr)
            # Leave-one-out open-set test: every enrolled face is also used as an impostor probe against the
            # gallery WITHOUT its own identity (its best match among the other identities = best_other_dist).
            loo_probes = [r["best_other_dist"] for r in labelled if r["gt_in_gallery"] and r["best_other_dist"] is not None]
            loo_sweep = [{"threshold": t, "probes": len(loo_probes),
                          "false_accepts": int(sum(1 for x in loo_probes if x <= t)),
                          "far_pct": pct(sum(1 for x in loo_probes if x <= t), len(loo_probes))} for t in SWEEP_THRESHOLDS]
            loo_at = {"threshold": thr, "probes": len(loo_probes),
                      "false_accepts": int(sum(1 for x in loo_probes if x <= thr)),
                      "far_pct": pct(sum(1 for x in loo_probes if x <= thr), len(loo_probes)),
                      "min_impostor_distance": round(min(loo_probes), 4) if loo_probes else None}
            rank1 = [r for r in labelled if r["gt_in_gallery"]]
            rank1_ok = sum(1 for r in rank1 if r["best_matric"] == r["gt_matric"].upper())

            # per identity (face level)
            per_id = defaultdict(Counter)
            per_id_dist = defaultdict(list)
            for r in labelled:
                per_id[r["gt_pid"]][r["outcome"]] += 1
                if r["dist_to_gt"] is not None:
                    per_id_dist[r["gt_pid"]].append(r["dist_to_gt"])
            per_identity = []
            for pid, c in sorted(per_id.items()):
                info = (gt["identities"].get(pid) or {}) if gt else {}
                m = info.get("matric")
                tot = sum(c.values())
                per_identity.append({"pid": pid, "label": info.get("label", pid), "matric": m,
                                     "in_gallery": bool(m) and m.upper() in gallery_ids, "faces": tot,
                                     "correct": c["CORRECT"], "wrong_id": c["WRONG_ID"], "missed": c["MISSED"],
                                     "impostor_accept": c["IMPOSTOR_ACCEPT"], "correct_reject": c["CORRECT_REJECT"],
                                     "accuracy_pct": pct(c["CORRECT"] + c["CORRECT_REJECT"], tot),
                                     "mean_dist_to_own": round(float(np.mean(per_id_dist[pid])), 4) if per_id_dist[pid] else None})

            # track / person level (what the live system would display, mark and alert)
            track_rows = []
            for tid, tr in tracks.items():
                gpid = tr["gt_votes"].most_common(1)[0][0] if tr["gt_votes"] else None
                info = (gt["identities"].get(gpid) or {}) if (gt and gpid) else {}
                m = (info.get("matric") or "").upper() or None
                in_gal = bool(m) and m in gallery_ids
                acc_ids = set(tr["accepted"].keys())
                if gpid is None:
                    outcome = "NO_GT"
                elif in_gal:
                    if not acc_ids:
                        outcome = "NOT_RECOGNISED"
                    elif acc_ids == {m}:
                        outcome = "CORRECT"
                    elif tr["first_match"] == m:
                        outcome = "CORRECT_THEN_WRONG"
                    else:
                        outcome = "WRONG_ID"
                else:
                    outcome = "FALSE_ACCEPT" if acc_ids else "CORRECT_REJECT"
                track_rows.append({"track": tid, "gt_pid": gpid, "gt_label": info.get("label"), "gt_matric": m,
                                   "in_gallery": in_gal, "frames": tr["n_frames"], "first_frame": tr["first_frame"],
                                   "last_frame": tr["last_frame"], "attempts": tr["attempts"],
                                   "max_face_px": tr["max_size"], "accepted": dict(tr["accepted"]),
                                   "first_match": tr["first_match"],
                                   "time_to_recognise_s": round(tr["first_match_t"] - tr["first_t"], 3) if tr["first_match_t"] is not None else None,
                                   "unknown_alert": tr["alert_t"] is not None,
                                   "alert_after_s": round(tr["alert_t"] - tr["first_t"], 3) if tr["alert_t"] is not None else None,
                                   "outcome": outcome, "crop": f"tracks/{tid}.jpg" if tr.get("crop_frame") is not None else None})
            track_rows.sort(key=lambda r: r["first_frame"])
            tc = Counter(r["outcome"] for r in track_rows if r["attempts"] > 0)

            persons = []
            by_pid = defaultdict(list)
            for r in track_rows:
                if r["gt_pid"] is not None:
                    by_pid[r["gt_pid"]].append(r)
            for pid, rows in sorted(by_pid.items()):
                info = (gt["identities"].get(pid) or {}) if gt else {}
                m = (info.get("matric") or "").upper() or None
                in_gal = bool(m) and m in gallery_ids
                acc = Counter()
                for r in rows:
                    acc.update(r["accepted"])
                ttr = [r["time_to_recognise_s"] + (r["first_frame"] - rows[0]["first_frame"]) / fps
                       for r in rows if r["time_to_recognise_s"] is not None and r["first_match"] == m]
                persons.append({"pid": pid, "label": info.get("label", pid), "matric": m, "in_gallery": in_gal,
                                "tracks": len(rows), "accepted_as": dict(acc),
                                "recognised_correctly": bool(in_gal and acc.get(m, 0) > 0),
                                "wrongly_accepted_as": sorted(k for k in acc if k != m),
                                "unknown_alert": any(r["unknown_alert"] for r in rows),
                                "first_recognition_s": round(min(ttr), 3) if ttr else None})

            fp_tot = [p["total_ms"] for p in frame_perf]
            proc_fps = len(frame_perf) / wall if wall > 0 else 0.0
            gt_total = gt_total_faces(gt, processed_idx)
            perf = {
                "frames_in_video": vmeta["frames"], "frames_received": reader.received, "frames_processed": len(frame_perf),
                "frames_dropped": max(0, reader.received - len(frame_perf)) if mode == "realtime" else 0,
                "drop_pct": pct(max(0, vmeta["frames"] - len(frame_perf)), vmeta["frames"]) if mode == "realtime" else 0.0,
                "wall_time_s": round(wall, 2), "video_duration_s": vmeta["duration_sec"],
                "processing_fps": round(proc_fps, 2), "source_fps": fps,
                "realtime_factor": round(proc_fps / fps, 3) if fps else None,
                "detect_ms": stats_ms([p["det_ms"] for p in frame_perf]),
                "embed_ms_per_face": stats_ms([r["emb_ms"] for r in face_records]),
                "match_ms_per_frame": stats_ms([p["match_ms"] for p in frame_perf if p["recognised"]]),
                "frame_total_ms": stats_ms(fp_tot),
                "frame_total_ms_by_faces": {str(k): stats_ms([p["total_ms"] for p in frame_perf if min(p["recognised"], 8) == k])
                                            for k in sorted(set(min(p["recognised"], 8) for p in frame_perf))},
                "end_to_end_ms": stats_ms([p["e2e_ms"] for p in frame_perf]),
                "cpu_util_pct": round(100.0 * (cpu1 - cpu0) / wall, 1) if (cpu0 is not None and cpu1 is not None and wall > 0) else None,
                "cpu_cores": os.cpu_count(), "rss_mb": self._rss_mb(),
                "gpu": gpu_samples[-1] if gpu_samples else None,
                "onnx_providers": list(getattr(engine.detector_model.session, "get_providers", lambda: [])()),
            }
            by_size = {}
            for lo, hi, key in ((0, 64, "32-63px"), (64, 96, "64-95px"), (96, 100000, ">=96px")):
                sub = [r for r in labelled if lo <= r["size"] < hi]
                by_size[key] = face_metrics(sub, thr)

            self.result = {
                "run_id": self.run_id, "created_at": time.strftime("%Y-%m-%d %H:%M:%S"), "config": {k: v for k, v in cfg.items()},
                "video": vmeta, "mode": mode, "ground_truth": gt["file"] if gt else None, "gt_type": gt["type"] if gt else None,
                "gallery": {"source": cfg.get("gallery_json") or cfg.get("db_name", "psm_db"), "embeddings": int(mat.shape[0]),
                            "identities": len(gallery_ids), "ids": gallery_ids},
                "engine_constants": {k: getattr(engine, k) for k in (
                    "TARGET_DETECT_WIDTH", "DET_CONF_THRESHOLD", "RECOGNITION_DISTANCE_THRESHOLD", "MIN_FACE_SIZE_PX",
                    "MIN_RECOGNIZE_SHARPNESS", "ALERT_MIN_FACE_SIZE_PX", "ALERT_DET_CONF_THRESHOLD", "ALERT_MIN_SHARPNESS",
                    "UNKNOWN_CONFIRM_STRIKES", "IOU_MATCH_THRESHOLD", "TRACK_STALE_FRAMES", "UNKNOWN_DEDUP_COSINE_DIST")},
                "detection": {"detections": detections_total, "recognised_faces": len(face_records),
                              "filtered": dict(filt), "labelled_faces": len(labelled),
                              "no_gt_faces": len(face_records) - len(labelled),
                              "gt_faces_in_processed_frames": gt_total,
                              "gt_faces_detected": gt_faces_detected,
                              "gt_detection_rate_pct": pct(gt_faces_detected, gt_total) if gt and gt["type"] == "eyes" else None},
                "face_level": at_thr, "face_level_by_size": by_size, "threshold_sweep": sweep,
                "leave_one_out_impostor": loo_at, "leave_one_out_sweep": loo_sweep,
                "pipelines": {"engine": pipeline_summary(labelled, thr, ""),
                              "flip_tta": pipeline_summary(labelled, thr, "f_") if enhanced else None,
                              "flip_tta_track_template": pipeline_summary(labelled, thr, "t_") if enhanced else None,
                              "flip_tta_quality_template": pipeline_summary(labelled, thr, "q_") if enhanced else None},
                "flip_ms_per_face": stats_ms(flip_ms_list),
                "skip_confirmed_tracks": {"enabled": skip_confirmed, "cached_faces": cached_faces},
                "carry_unknown_strikes": carry_strikes,
                "batched_embedding": {"enabled": batch_embed, "batches": len(batch_sizes),
                                      "mean_batch_size": round(float(np.mean(batch_sizes)), 2) if batch_sizes else None},
                "rank1_closed_set_pct": pct(rank1_ok, len(rank1)), "eer": eer_estimate(labelled),
                "per_identity": per_identity,
                "track_level": {"tracks": len(track_rows), "tracks_with_attempts": sum(1 for r in track_rows if r["attempts"] > 0),
                                "outcomes": dict(tc), "unknown_alerts_raised": len(alerts_raised), "alerts": alerts_raised},
                "persons": persons, "tracks": track_rows, "performance": perf,
            }
            with open(os.path.join(out_dir, "result.json"), "w", encoding="utf-8") as f:
                json.dump(self.result, f, indent=1, default=str)
            if emb_dump:   # per-face embeddings, so other template rules can be evaluated offline without re-running
                np.savez_compressed(os.path.join(out_dir, "embeddings.npz"), face_index=np.array([e[0] for e in emb_dump]),
                                    unit=np.stack([e[1] for e in emb_dump]), fused=np.stack([e[2] for e in emb_dump]),
                                    quality=np.array([e[3] for e in emb_dump], dtype=np.float32),
                                    gallery=mat.astype(np.float16), gallery_ids=np.array([str(x) for x in matrics_u]))
            with open(os.path.join(out_dir, "faces.csv"), "w", encoding="utf-8") as f:
                cols = ["frame", "t", "track", "bbox", "size", "det_conf", "sharpness", "best_matric", "best_dist", "pred",
                        "gt_pid", "gt_matric", "dist_to_gt", "best_other_dist", "outcome", "live_attempt", "emb_ms",
                        "f_best_matric", "f_best_dist", "t_best_matric", "t_best_dist", "t_dist_to_gt", "t_best_other_dist",
                        "q_best_matric", "q_best_dist", "q_dist_to_gt", "q_best_other_dist"]
                f.write(",".join(cols) + "\n")
                for r in face_records:
                    f.write(",".join('"' + " ".join(map(str, r[c])) + '"' if c == "bbox" else str(r.get(c) if r.get(c) is not None else "") for c in cols) + "\n")
            with open(os.path.join(out_dir, "boxes.csv"), "w", encoding="utf-8") as f:
                f.write("frame,track,x1,y1,x2,y2,conf\n")
                for row in box_rows:
                    f.write("%d,%s,%.1f,%.1f,%.1f,%.1f,%.3f\n" % row)
            with open(os.path.join(out_dir, "frames.csv"), "w", encoding="utf-8") as f:
                f.write("frame,faces,recognised,det_ms,emb_ms,match_ms,total_ms,e2e_ms,queue_ms\n")
                for p in frame_perf:
                    f.write(f"{p['frame']},{p['faces']},{p['recognised']},{p['det_ms']:.2f},{p['emb_ms']:.2f},{p['match_ms']:.3f},{p['total_ms']:.2f},{p['e2e_ms']:.2f},{p['queue_ms']:.2f}\n")
            self._set(status="stopped" if self.stop_event.is_set() else "completed", finished_at=time.time())
        except Exception as e:
            import traceback
            traceback.print_exc()
            self._set(status="error", error=str(e), finished_at=time.time())
        finally:
            if reader is not None:
                reader.stop()

    def snapshot(self):
        with self.lock:
            return {"run_id": self.run_id, "status": self.status, "error": self.error, "config": self.cfg,
                    "elapsed_sec": round((self.finished_at or time.time()) - self.started_at, 2),
                    "progress": dict(self.progress), "has_result": self.result is not None}


# ==========================================
# 5. FLASK API (proxied by web/api/api-face-recognition-benchmark.php)
# ==========================================
@flask_app.route("/benchmark/health")
def bm_health():
    return jsonify({"ok": True, "service": "recognition_benchmark", "video_host": VIDEO_HOST_URL,
                    "providers": list(getattr(engine.detector_model.session, "get_providers", lambda: [])())})


@flask_app.route("/benchmark/videos")
def bm_videos():
    try:
        meta = json.loads(urllib.request.urlopen(f"{VIDEO_HOST_URL}/videos", timeout=10).read().decode())
    except Exception as e:
        return jsonify({"ok": False, "error": f"video_stream_host unreachable: {e}"}), 502
    for v in meta.get("videos", []):
        g = find_ground_truth(v.get("file", ""))
        v["ground_truth"] = os.path.basename(g) if g else None
    return jsonify(meta)


@flask_app.route("/benchmark/start", methods=["POST"])
def bm_start():
    cfg = request.get_json(silent=True) or {}
    if not cfg.get("video_file"):
        return jsonify({"ok": False, "error": "video_file is required"}), 400
    cfg["mode"] = "realtime" if cfg.get("mode") == "realtime" else "every_frame"
    rid = time.strftime("BM-%Y%m%d-%H%M%S-") + uuid.uuid4().hex[:4]
    with runs_lock:
        for r in runs.values():
            if r.status in ("starting", "running"):
                return jsonify({"ok": False, "error": f"Benchmark {r.run_id} is still running"}), 409
        runs[rid] = BenchmarkRun(rid, cfg)
    return jsonify({"ok": True, "run_id": rid})


@flask_app.route("/benchmark/stop", methods=["POST"])
def bm_stop():
    rid = (request.get_json(silent=True) or {}).get("run_id")
    with runs_lock:
        r = runs.get(rid)
    if r:
        r.stop_event.set()
    return jsonify({"ok": bool(r)})


@flask_app.route("/benchmark/status/<rid>")
def bm_status(rid):
    with runs_lock:
        r = runs.get(rid)
    if r is None:
        return jsonify({"ok": False, "error": "unknown run"}), 404
    return jsonify({"ok": True, **r.snapshot()})


def _result_path(rid):
    rid = os.path.basename(rid)
    return os.path.join(RESULT_DIR, rid, "result.json")


@flask_app.route("/benchmark/result/<rid>")
def bm_result(rid):
    p = _result_path(rid)
    if not os.path.isfile(p):
        return jsonify({"ok": False, "error": "result not found"}), 404
    with open(p, encoding="utf-8") as f:
        return jsonify({"ok": True, "result": json.load(f)})


@flask_app.route("/benchmark/results")
def bm_results():
    out = []
    for p in sorted(glob.glob(os.path.join(RESULT_DIR, "*", "result.json")), reverse=True):
        try:
            with open(p, encoding="utf-8") as f:
                d = json.load(f)
            fl, pf = d.get("face_level", {}), d.get("performance", {})
            out.append({"run_id": d["run_id"], "created_at": d.get("created_at"), "video": d["video"]["file"], "mode": d["mode"],
                        "gallery": d["gallery"]["source"], "ground_truth": d.get("ground_truth"),
                        "threshold": fl.get("threshold"), "accuracy_pct": fl.get("accuracy_pct"),
                        "identification_rate_pct": fl.get("identification_rate_pct"), "far_pct": fl.get("far_pct"),
                        "precision_pct": fl.get("precision_pct"), "f1_pct": fl.get("f1_pct"),
                        "frame_ms_mean": (pf.get("frame_total_ms") or {}).get("mean"),
                        "e2e_ms_p95": (pf.get("end_to_end_ms") or {}).get("p95"),
                        "processing_fps": pf.get("processing_fps"), "providers": pf.get("onnx_providers")})
        except Exception:
            continue
    return jsonify({"ok": True, "results": out})


@flask_app.route("/benchmark/crop/<rid>/<path:name>")
def bm_crop(rid, name):
    p = os.path.join(RESULT_DIR, os.path.basename(rid), "tracks", os.path.basename(name))
    if not os.path.isfile(p):
        return Response(status=404)
    with open(p, "rb") as f:
        return Response(f.read(), mimetype="image/jpeg")


def _bm_stream(rid):
    last = -1
    while True:
        with runs_lock:
            r = runs.get(rid)
        if r is None:
            break
        with r.lock:
            seq, jpg, st = r.latest_seq, r.latest_jpeg, r.status
        if jpg is not None and seq != last:
            last = seq
            yield b"--frame\r\nContent-Type: image/jpeg\r\n\r\n" + jpg + b"\r\n"
        elif st not in ("starting", "running"):
            if jpg is not None:
                yield b"--frame\r\nContent-Type: image/jpeg\r\n\r\n" + jpg + b"\r\n"
            break
        time.sleep(0.05)


@flask_app.route("/benchmark/stream/<rid>")
def bm_stream(rid):
    return Response(_bm_stream(rid), mimetype="multipart/x-mixed-replace; boundary=frame")


# ==========================================
# 6. CLI
# ==========================================
def make_ground_truth(run_id, labels_path, video, out_path=None):
    """Convert labelled tracks of a completed every_frame run into a frame-level box ground truth.
    labels.json: {"identities": {pid: {"matric":..., "label":...}}, "tracks": {track_id: pid|null}}"""
    rdir = os.path.join(RESULT_DIR, run_id)
    with open(labels_path, encoding="utf-8") as f:
        labels = json.load(f)
    frames = defaultdict(list)
    import csv
    seen = set()
    with open(os.path.join(rdir, "boxes.csv"), encoding="utf-8") as f:
        for row in csv.DictReader(f):
            pid = labels["tracks"].get(row["track"])
            key = (row["frame"], row["track"])
            if pid is None or key in seen:
                continue
            seen.add(key)
            frames[int(row["frame"])].append({"pid": pid, "bbox": [float(row["x1"]), float(row["y1"]), float(row["x2"]), float(row["y2"])]})
    gt = {"video": video, "source_run": run_id, "notes": labels.get("notes", ""), "identities": labels["identities"],
          "frames": {str(k): v for k, v in sorted(frames.items())}}
    out_path = out_path or os.path.join(GT_DIR, os.path.splitext(video)[0] + ".json")
    os.makedirs(os.path.dirname(out_path), exist_ok=True)
    with open(out_path, "w", encoding="utf-8") as f:
        json.dump(gt, f, indent=1)
    return out_path


def dump_boxes(video, out_csv, det_thr=None):
    """Every-frame pass that records every tracked detection box (used for ground-truth labelling)."""
    meta = json.loads(urllib.request.urlopen(f"{VIDEO_HOST_URL}/videos", timeout=10).read().decode())
    vmeta = next(v for v in meta["videos"] if v["file"] == video)
    reader = HostedStreamReader(f"{VIDEO_HOST_URL}/stream/{urllib.request.quote(video)}?rate=0&loop=0&q=95", keep_all=True)
    tracker = engine.SimpleIOUTracker(0)
    det_thr = engine.DET_CONF_THRESHOLD if det_thr is None else det_thr
    with open(out_csv, "w", encoding="utf-8") as f:
        f.write("frame,track,x1,y1,x2,y2,conf\n")
        while True:
            item = reader.get(10.0)
            if item is None:
                break
            frame = cv2.imdecode(np.frombuffer(item["jpeg"], np.uint8), cv2.IMREAD_COLOR)
            h, w = frame.shape[:2]
            if w > 1080:
                frame = cv2.resize(frame, (1080, int(h * 1080.0 / w)), interpolation=cv2.INTER_AREA)
                h, w = frame.shape[:2]
            th = int(h * (engine.TARGET_DETECT_WIDTH / w))
            small = cv2.resize(frame, (engine.TARGET_DETECT_WIDTH, th))
            sx, sy = w / engine.TARGET_DETECT_WIDTH, h / th
            b, k = engine.detector_model.detect(small, input_size=(640, 640))
            raw = [((int(x[0]), int(x[1]), int(x[2]), int(x[3])), kk, float(x[4])) for x, kk in zip(b, k) if float(x[4]) >= det_thr] if b is not None else []
            for tid, bb, _kps, conf in tracker.update(raw, item["index"]):
                f.write(f"{item['index']},{tid},{bb[0]*sx:.1f},{bb[1]*sy:.1f},{bb[2]*sx:.1f},{bb[3]*sy:.1f},{conf:.3f}\n")
    return vmeta


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd")
    r = sub.add_parser("run")
    r.add_argument("--video", required=True)
    r.add_argument("--mode", choices=["every_frame", "realtime"], default="every_frame")
    r.add_argument("--db", default="psm_db")
    r.add_argument("--gallery-json")
    r.add_argument("--ground-truth")
    r.add_argument("--gt-frame-offset", type=int, default=0)
    r.add_argument("--threshold", type=float, default=engine.RECOGNITION_DISTANCE_THRESHOLD)
    r.add_argument("--run-id")
    b = sub.add_parser("dump-boxes")
    b.add_argument("--video", required=True)
    b.add_argument("--out", required=True)
    g = sub.add_parser("make-gt")
    g.add_argument("--run", required=True)
    g.add_argument("--labels", required=True)
    g.add_argument("--video", required=True)
    g.add_argument("--out")
    a = ap.parse_args()

    if a.cmd == "run":
        cfg = {"video_file": a.video, "mode": a.mode, "db_name": a.db, "gallery_json": a.gallery_json,
               "ground_truth": a.ground_truth, "gt_frame_offset": a.gt_frame_offset, "distance_threshold": a.threshold}
        rid = a.run_id or time.strftime("BM-%Y%m%d-%H%M%S-") + uuid.uuid4().hex[:4]
        run = BenchmarkRun(rid, cfg)
        last = 0
        while run.thread.is_alive():
            time.sleep(2)
            s = run.snapshot()
            if time.time() - last > 20:
                print(json.dumps({"status": s["status"], **s["progress"]}), flush=True)
                last = time.time()
        s = run.snapshot()
        if s["status"] == "error":
            print("ERROR:", s["error"], flush=True)
            sys.exit(1)
        res = run.result
        print(json.dumps({"run_id": rid, "face_level": res["face_level"], "rank1": res["rank1_closed_set_pct"],
                          "eer": res["eer"], "track_outcomes": res["track_level"]["outcomes"],
                          "perf": {k: res["performance"][k] for k in ("processing_fps", "frame_total_ms", "end_to_end_ms", "detect_ms", "embed_ms_per_face", "onnx_providers")}},
                         indent=1), flush=True)
    elif a.cmd == "dump-boxes":
        print(dump_boxes(a.video, a.out))
    elif a.cmd == "make-gt":
        print(make_ground_truth(a.run, a.labels, a.video, a.out))
    else:
        os.makedirs(RESULT_DIR, exist_ok=True)
        print(f"Starting Recognition Benchmark API on port {BENCH_PORT} (video host: {VIDEO_HOST_URL})", flush=True)
        flask_app.run(host="0.0.0.0", port=BENCH_PORT, threaded=True)


if __name__ == "__main__":
    main()
