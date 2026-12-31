#!/usr/bin/env python3
"""Run InsightFace buffalo_l (detection, landmarks, genderage audit, ArcFace 512d) + dhash + aligned crops."""
import argparse
import json
import os
import pickle
import sys
import time
from multiprocessing import Pool

import cv2
import numpy as np

cv2.setNumThreads(1)

MODEL_DIR = "/workspace/cp_work/clean/models/buffalo_l"
PHOTOS_DIR = "/workspace/gender_fb/photos"
CROPS_DIR = "/workspace/gender_fb/crops"
DET_PARTS_DIR = "/workspace/gender_fb/clean/det_parts"

_det = None
_ga = None
_rec = None

def init_worker():
    global _det, _ga, _rec
    from insightface.model_zoo import get_model
    _det = get_model(os.path.join(MODEL_DIR, "det_10g.onnx"), providers=["CPUExecutionProvider"])
    _det.prepare(ctx_id=-1, input_size=(640, 640), det_thresh=0.5)
    _ga = get_model(os.path.join(MODEL_DIR, "genderage.onnx"), providers=["CPUExecutionProvider"])
    _ga.prepare(ctx_id=-1)
    _rec = get_model(os.path.join(MODEL_DIR, "w600k_r50.onnx"), providers=["CPUExecutionProvider"])
    _rec.prepare(ctx_id=-1)

def compute_dhash(img_bgr: np.ndarray) -> int:
    gray = cv2.cvtColor(img_bgr, cv2.COLOR_BGR2GRAY)
    small = cv2.resize(gray, (9, 8), interpolation=cv2.INTER_AREA)
    diff = small[:, 1:] > small[:, :-1]
    val = 0
    for b in diff.flatten():
        val = (val << 1) | int(b)
    return val

def run_genderage(img, bbox):
    from insightface.utils import face_align
    g = _ga
    w = bbox[2] - bbox[0]
    h = bbox[3] - bbox[1]
    c = ((bbox[2] + bbox[0]) / 2.0, (bbox[3] + bbox[1]) / 2.0)
    scale = g.input_size[0] / (max(w, h) * 1.5 + 1e-6)
    aimg, _ = face_align.transform(img, c, g.input_size[0], scale, 0.0)
    blob = cv2.dnn.blobFromImage(
        aimg, 1.0 / g.input_std, (g.input_size[0], g.input_size[1]),
        (g.input_mean, g.input_mean, g.input_mean), swapRB=True
    )
    out = g.session.run(g.output_names, {g.input_name: blob})[0][0]
    # out[0]=female logit, out[1]=male logit, out[2]=age/100
    l0, l1 = float(out[0]), float(out[1])
    m = max(l0, l1)
    p_m = float(np.exp(l1 - m) / (np.exp(l0 - m) + np.exp(l1 - m)))
    return l0, l1, p_m, float(out[2] * 100.0)

def run_arcface(img, kps):
    from insightface.utils import face_align
    aimg = face_align.norm_crop(img, landmark=kps, image_size=112)
    emb = _rec.get_feat(aimg).flatten().astype(np.float32)
    n = np.linalg.norm(emb)
    if n > 0:
        emb /= n
    return emb.astype(np.float16)

def save_face_crop(img, bbox, out_path):
    h, w = img.shape[:2]
    x1, y1, x2, y2 = bbox
    bw, bh = x2 - x1, y2 - y1
    cx, cy = (x1 + x2) / 2.0, (y1 + y2) / 2.0
    # 1.6x padded square crop around face (preserves hair/jawline context for gender)
    side = max(bw, bh) * 1.6
    nx1 = int(round(cx - side / 2.0))
    ny1 = int(round(cy - side / 2.0))
    nx2 = int(round(cx + side / 2.0))
    ny2 = int(round(cy + side / 2.0))
    # Pad with border replication if crop extends beyond image
    pad_l = max(0, -nx1)
    pad_t = max(0, -ny1)
    pad_r = max(0, nx2 - w)
    pad_b = max(0, ny2 - h)
    if pad_l or pad_t or pad_r or pad_b:
        img_p = cv2.copyMakeBorder(img, pad_t, pad_b, pad_l, pad_r, cv2.BORDER_REPLICATE)
        crop = img_p[ny1 + pad_t:ny2 + pad_t, nx1 + pad_l:nx2 + pad_l]
    else:
        crop = img[ny1:ny2, nx1:nx2]
    if crop.size == 0:
        return False
    crop = cv2.resize(crop, (224, 224), interpolation=cv2.INTER_AREA)
    cv2.imwrite(out_path, crop, [int(cv2.IMWRITE_JPEG_QUALITY), 92])
    return True

def process_one(item):
    slug, idx_u, rel_path = item
    full_path = os.path.join(PHOTOS_DIR, rel_path)
    res = {
        "slug": slug, "idx": idx_u, "rel_path": rel_path,
        "read_ok": False, "img_w": 0, "img_h": 0, "dhash": 0,
        "num_faces": 0, "det_score": 0.0,
        "bbox": None, "face_min_dim": 0.0, "face_area_frac": 0.0,
        "if_l0": np.nan, "if_l1": np.nan, "if_prob_m": np.nan, "if_age": np.nan,
        "emb": None, "crop_ok": False,
    }
    img = cv2.imread(full_path)
    if img is None or img.size == 0:
        return res
    h, w = img.shape[:2]
    res["read_ok"] = True
    res["img_w"] = w
    res["img_h"] = h
    res["dhash"] = compute_dhash(img)

    bboxes, kpss = _det.detect(img, max_num=0)
    valid = [(b, k) for b, k in zip(bboxes, kpss) if float(b[4]) >= 0.5] if (bboxes is not None and len(bboxes) > 0) else []
    # Tight 300x300 headshots often miss SCRFD without margin; retry with replicate border padding
    if len(valid) == 0 or max(float(b[4]) for b, _ in valid) < 0.60:
        pad = max(100, int(0.4 * max(h, w)))
        img_pad = cv2.copyMakeBorder(img, pad, pad, pad, pad, cv2.BORDER_REPLICATE)
        bp, kp = _det.detect(img_pad, max_num=0)
        valid_p = []
        if bp is not None and len(bp) > 0:
            for b, k in zip(bp, kp):
                if float(b[4]) >= 0.5:
                    b2 = b.copy()
                    b2[0] -= pad; b2[1] -= pad; b2[2] -= pad; b2[3] -= pad
                    k2 = k.copy()
                    k2[:, 0] -= pad; k2[:, 1] -= pad
                    valid_p.append((b2, k2))
        if len(valid_p) > 0 and (len(valid) == 0 or max(float(b[4]) for b, _ in valid_p) > max(float(b[4]) for b, _ in valid)):
            valid = valid_p
    res["num_faces"] = len(valid)
    if len(valid) == 0:
        return res

    # Pick largest/highest-confidence face for metrics
    valid.sort(key=lambda bk: (bk[0][2] - bk[0][0]) * (bk[0][3] - bk[0][1]), reverse=True)
    b, k = valid[0]
    x1, y1, x2, y2, score = [float(v) for v in b[:5]]
    bw, bh = max(0.0, x2 - x1), max(0.0, y2 - y1)
    res["det_score"] = score
    res["bbox"] = [x1, y1, x2, y2]
    res["face_min_dim"] = min(bw, bh)
    res["face_area_frac"] = (bw * bh) / max(1.0, float(w * h))

    l0, l1, p_m, age_est = run_genderage(img, [x1, y1, x2, y2])
    res["if_l0"] = l0
    res["if_l1"] = l1
    res["if_prob_m"] = p_m
    res["if_age"] = age_est
    res["emb"] = run_arcface(img, k)

    if len(valid) == 1 and score >= 0.60 and min(bw, bh) >= 40:
        crop_path = os.path.join(CROPS_DIR, f"{slug}_{idx_u}.jpg")
        res["crop_ok"] = save_face_crop(img, [x1, y1, x2, y2], crop_path)
    return res

def process_chunk(args):
    ci, items = args
    fn = os.path.join(DET_PARTS_DIR, f"part_{ci:04d}.pkl")
    if os.path.exists(fn):
        with open(fn, "rb") as f:
            prev = pickle.load(f)
        prev_rels = {d["rel_path"] for d in prev}
        if prev_rels == {it[2] for it in items}:
            return ci, len(items), True
        # Reuse finished photos; only process newly arrived ones.
        by_rel = {d["rel_path"]: d for d in prev}
        out = []
        for it in items:
            if it[2] in by_rel:
                out.append(by_rel[it[2]])
            else:
                out.append(process_one(it))
        with open(fn + ".tmp", "wb") as f:
            pickle.dump(out, f)
        os.replace(fn + ".tmp", fn)
        return ci, len(out), False
    out = [process_one(it) for it in items]
    with open(fn + ".tmp", "wb") as f:
        pickle.dump(out, f)
    os.replace(fn + ".tmp", fn)
    return ci, len(out), False

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--workers", type=int, default=3)
    ap.add_argument("--chunk-size", type=int, default=500)
    args = ap.parse_args()

    os.makedirs(CROPS_DIR, exist_ok=True)
    os.makedirs(DET_PARTS_DIR, exist_ok=True)

    manifest_path = "/workspace/gender_fb/crawl/photos_manifest.jsonl"
    items = []
    seen = set()
    with open(manifest_path, "r", encoding="utf-8") as f:
        for line in f:
            if not line.strip():
                continue
            d = json.loads(line)
            if not d.get("ok"):
                continue
            rel = d["rel_path"]
            if rel in seen:
                continue
            if not os.path.exists(os.path.join(PHOTOS_DIR, rel)):
                continue
            seen.add(rel)
            items.append((d["slug"], int(d["idx"]), rel))

    # Stable buckets by relative path so later photos do not reshuffle finished chunks.
    import hashlib
    n_buckets = max(1, args.chunk_size)  # reused as bucket count when --stable
    buckets = {}
    for it in items:
        h = int(hashlib.md5(it[2].encode()).hexdigest(), 16) % args.chunk_size
        buckets.setdefault(h, []).append(it)
    chunks = sorted(buckets.items())
    print(f"[insightface] total_photos={len(items)} chunks={len(chunks)} workers={args.workers}", flush=True)
    t0 = time.time()
    done = 0
    with Pool(args.workers, initializer=init_worker) as pool:
        for ci, n, skipped in pool.imap_unordered(process_chunk, chunks):
            done += n
            elapsed = time.time() - t0
            print(f"[insightface] chunk={ci:04d} ({'skip' if skipped else 'done'}) progress={done}/{len(items)} rate={done/max(1,elapsed):.1f}/s", flush=True)
    print(f"[insightface] finished {done} photos in {time.time()-t0:.1f}s", flush=True)

if __name__ == "__main__":
    main()
