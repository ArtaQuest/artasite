#!/usr/bin/env python3
"""Fine-tune SigLIP2 (or SigLIP ViT-B/16) on FamousBirthdays binary gender face crops (Kaggle GPU)."""
import json
import math
import os
import tarfile
import time

import numpy as np
import pandas as pd
import timm
import torch
import torch.nn as nn
from PIL import Image
from scipy.optimize import minimize
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, balanced_accuracy_score, brier_score_loss, confusion_matrix, log_loss, roc_auc_score
from torch.utils.data import DataLoader, Dataset
from torchvision import transforms

SEED = 42
torch.manual_seed(SEED)
np.random.seed(SEED)

# Locate Kaggle input dataset directory (handles both /kaggle/input/<slug> and /kaggle/input/datasets/<user>/<slug>)
INPUT_ROOT = "/kaggle/input"
DS_DIR = None
for root, dirs, files in os.walk(INPUT_ROOT):
    if "clean_photos.csv" in files:
        DS_DIR = root
        break
assert DS_DIR is not None, f"Could not find clean_photos.csv under {INPUT_ROOT}"
print("Using dataset dir:", DS_DIR, "contents:", os.listdir(DS_DIR)[:10], flush=True)

tar_path = os.path.join(DS_DIR, "crops.tar")
if os.path.exists(tar_path):
    CROP_DIR = "/tmp/gender_crops"
    os.makedirs(CROP_DIR, exist_ok=True)
    print("Extracting crops.tar...", flush=True)
    t0 = time.time()
    with tarfile.open(tar_path, "r") as tf:
        tf.extractall(CROP_DIR)
    print(f"Extracted crops in {time.time() - t0:.1f}s", flush=True)
elif os.path.isdir(os.path.join(DS_DIR, "crops")):
    CROP_DIR = os.path.join(DS_DIR, "crops")
    print("Using pre-extracted crops dir:", CROP_DIR, flush=True)
else:
    CROP_DIR = DS_DIR
    print("Using dataset dir as CROP_DIR:", CROP_DIR, flush=True)

df_people = pd.read_csv(os.path.join(DS_DIR, "clean_people.csv"))
df_photos = pd.read_csv(os.path.join(DS_DIR, "clean_photos.csv"))
print(f"Loaded {len(df_people)} people, {len(df_photos)} photos", flush=True)
print(df_people.groupby(["split", "label"]).size().unstack(fill_value=0), flush=True)

DEVICE = torch.device("cuda" if torch.cuda.is_available() else "cpu")
print("Device:", DEVICE, torch.cuda.get_device_name(0) if torch.cuda.is_available() else "CPU", flush=True)

IMAGENET_MEAN = (0.5, 0.5, 0.5)
IMAGENET_STD = (0.5, 0.5, 0.5)

train_tf = transforms.Compose([
    transforms.RandomResizedCrop(224, scale=(0.82, 1.0), ratio=(0.9, 1.1)),
    transforms.RandomHorizontalFlip(p=0.5),
    transforms.ColorJitter(brightness=0.2, contrast=0.2, saturation=0.15, hue=0.03),
    transforms.ToTensor(),
    transforms.Normalize(IMAGENET_MEAN, IMAGENET_STD),
    transforms.RandomErasing(p=0.15, scale=(0.02, 0.12)),
])

eval_tf = transforms.Compose([
    transforms.Resize((224, 224)),
    transforms.ToTensor(),
    transforms.Normalize(IMAGENET_MEAN, IMAGENET_STD),
])

class FaceCropDataset(Dataset):
    def __init__(self, df, transform):
        self.paths = [os.path.join(CROP_DIR, c) for c in df["crop_rel"].tolist()]
        self.y = df["y"].to_numpy(dtype=np.float32)
        self.slugs = df["slug"].tolist()
        self.transform = transform

    def __len__(self):
        return len(self.paths)

    def __getitem__(self, idx):
        img = Image.open(self.paths[idx]).convert("RGB")
        return self.transform(img), self.y[idx], self.slugs[idx]

df_tr = df_photos[df_photos["split"] == "train"].reset_index(drop=True)
df_va = df_photos[df_photos["split"] == "val"].reset_index(drop=True)
df_te = df_photos[df_photos["split"] == "test"].reset_index(drop=True)

dl_tr = DataLoader(FaceCropDataset(df_tr, train_tf), batch_size=32, shuffle=True, num_workers=4, pin_memory=True, drop_last=True)
dl_tr_eval = DataLoader(FaceCropDataset(df_tr, eval_tf), batch_size=64, shuffle=False, num_workers=4, pin_memory=True)
dl_va = DataLoader(FaceCropDataset(df_va, eval_tf), batch_size=64, shuffle=False, num_workers=4, pin_memory=True)
dl_te = DataLoader(FaceCropDataset(df_te, eval_tf), batch_size=64, shuffle=False, num_workers=4, pin_memory=True)

CANDIDATES = [
    "vit_base_patch16_siglip_224.v2_webli",
    "vit_base_patch16_siglip_224",
    "vit_base_patch16_clip_224.openai",
]
MODEL_NAME = None
model = None
for cand in CANDIDATES:
    try:
        print(f"Trying backbone: {cand}", flush=True)
        model = timm.create_model(cand, pretrained=True, num_classes=1, drop_path_rate=0.15)
        MODEL_NAME = cand
        print(f"Loaded backbone: {MODEL_NAME}", flush=True)
        break
    except Exception as e:
        print(f"Failed {cand}: {e}", flush=True)
assert model is not None, "Could not load any SigLIP/CLIP backbone"
model.to(DEVICE)

def compute_ece(y_true, y_prob, n_bins=10):
    y_true = np.asarray(y_true, dtype=np.float64)
    y_prob = np.asarray(y_prob, dtype=np.float64)
    bins = np.linspace(0.0, 1.0, n_bins + 1)
    ece = 0.0
    n = len(y_true)
    for i in range(n_bins):
        lo, hi = bins[i], bins[i + 1]
        mask = (y_prob >= lo) & (y_prob <= hi if i == n_bins - 1 else y_prob < hi)
        if mask.sum() > 0:
            ece += (mask.sum() / n) * abs(y_true[mask].mean() - y_prob[mask].mean())
    return float(ece)

@torch.no_grad()
def extract_features(mdl, loader):
    mdl.eval()
    feats, slugs, ys = [], [], []
    for x, y, s in loader:
        x = x.to(DEVICE, non_blocking=True)
        with torch.cuda.amp.autocast(enabled=torch.cuda.is_available()):
            f = mdl.forward_features(x)
            f = mdl.forward_head(f, pre_logits=True)
        feats.append(f.float().cpu().numpy())
        slugs.extend(s)
        ys.append(y.numpy())
    feats = np.concatenate(feats, axis=0)
    ys = np.concatenate(ys, axis=0)
    # Aggregate per person
    df_f = pd.DataFrame({"slug": slugs, "y": ys})
    p_slugs, p_feats, p_y = [], [], []
    for sl, idx in df_f.groupby("slug").indices.items():
        v = feats[idx].mean(axis=0)
        n = np.linalg.norm(v)
        if n > 0:
            v /= n
        p_slugs.append(sl)
        p_feats.append(v)
        p_y.append(int(ys[idx[0]]))
    return p_slugs, np.stack(p_feats, axis=0), np.array(p_y, dtype=np.int64)

def eval_person_table(df_sub, slug_to_logit, temp=1.0):
    logits = np.array([slug_to_logit[s] for s in df_sub["slug"]], dtype=np.float64)
    probs = 1.0 / (1.0 + np.exp(-logits / temp))
    probs = np.clip(probs, 1e-6, 1 - 1e-6)
    y = df_sub["y"].to_numpy()
    pred = (probs >= 0.5).astype(int)
    cm = confusion_matrix(y, pred).tolist()
    out = {
        "n_people": int(len(y)),
        "accuracy": round(float(accuracy_score(y, pred)), 5),
        "balanced_accuracy": round(float(balanced_accuracy_score(y, pred)), 5),
        "roc_auc": round(float(roc_auc_score(y, probs)), 5),
        "brier": round(float(brier_score_loss(y, probs)), 5),
        "log_loss": round(float(log_loss(y, probs)), 5),
        "ece_10bin": round(compute_ece(y, probs, 10), 5),
        "male_acc": round(float((pred[y == 1] == 1).mean()), 5),
        "female_acc": round(float((pred[y == 0] == 0).mean()), 5),
        "confusion_matrix": cm,
        "by_age_band": {},
        "by_region": {},
    }
    for ab, g in df_sub.groupby("age_band"):
        loc = df_sub.index.get_indexer(g.index)
        yt, pr = y[loc], pred[loc]
        out["by_age_band"][ab] = {
            "n": int(len(yt)),
            "accuracy": round(float(accuracy_score(yt, pr)), 5),
            "balanced_accuracy": round(float(balanced_accuracy_score(yt, pr)), 5) if len(np.unique(yt)) == 2 else None,
        }
    for reg, g in df_sub.groupby("region"):
        if len(g) < 10:
            continue
        loc = df_sub.index.get_indexer(g.index)
        yt, pr = y[loc], pred[loc]
        out["by_region"][reg] = {
            "n": int(len(yt)),
            "accuracy": round(float(accuracy_score(yt, pr)), 5),
            "balanced_accuracy": round(float(balanced_accuracy_score(yt, pr)), 5) if len(np.unique(yt)) == 2 else None,
        }
    return out, probs

# 1. Frozen SigLIP2 embedding + Logistic Regression baseline (before fine-tuning!)
print("=== Extracting frozen SigLIP2 embeddings ===", flush=True)
t_fe = time.time()
s_tr, X_tr, y_tr_p = extract_features(model, dl_tr_eval)
s_va, X_va, y_va_p = extract_features(model, dl_va)
s_te, X_te, y_te_p = extract_features(model, dl_te)
print(f"Frozen feature extraction done in {time.time() - t_fe:.1f}s (dim={X_tr.shape[1]})", flush=True)

best_c, best_auc, best_clf = None, -1.0, None
for C in [0.1, 0.5, 1.0, 3.0, 10.0]:
    clf = LogisticRegression(C=C, class_weight="balanced", max_iter=1000)
    clf.fit(X_tr, y_tr_p)
    auc = roc_auc_score(y_va_p, clf.predict_proba(X_va)[:, 1])
    if auc > best_auc:
        best_auc, best_c, best_clf = auc, C, clf

df_te_people = df_people[df_people["split"] == "test"].reset_index(drop=True)
df_va_people = df_people[df_people["split"] == "val"].reset_index(drop=True)
te_dec = best_clf.decision_function(X_te)
frozen_slug_to_logit = dict(zip(s_te, te_dec.tolist()))
frozen_eval, frozen_te_probs = eval_person_table(df_te_people, frozen_slug_to_logit, temp=1.0)
frozen_eval["best_C"] = best_c
frozen_eval["val_roc_auc"] = round(float(best_auc), 5)
print("Frozen SigLIP2 LogReg test:", frozen_eval["accuracy"], frozen_eval["balanced_accuracy"], frozen_eval["roc_auc"], flush=True)

# 2. Full fine-tuning of SigLIP2 Base
n_pos = float((df_tr["y"] == 1).sum())
n_neg = float((df_tr["y"] == 0).sum())
pos_weight = torch.tensor([n_neg / max(1.0, n_pos)], device=DEVICE)
criterion = nn.BCEWithLogitsLoss(pos_weight=pos_weight)

head_params = [p for n, p in model.named_parameters() if "head" in n]
body_params = [p for n, p in model.named_parameters() if "head" not in n]
optimizer = torch.optim.AdamW([
    {"params": body_params, "lr": 1e-5, "weight_decay": 1e-2},
    {"params": head_params, "lr": 1e-3, "weight_decay": 1e-2},
])

EPOCHS = 8
total_steps = EPOCHS * len(dl_tr)
warmup_steps = int(0.1 * total_steps)

def lr_lambda(step):
    if step < warmup_steps:
        return float(step + 1) / float(max(1, warmup_steps))
    prog = float(step - warmup_steps) / float(max(1, total_steps - warmup_steps))
    return 0.5 * (1.0 + math.cos(math.pi * prog))

scheduler = torch.optim.lr_scheduler.LambdaLR(optimizer, lr_lambda)
scaler = torch.cuda.amp.GradScaler(enabled=torch.cuda.is_available())

@torch.no_grad()
def predict_person_logits(mdl, loader):
    mdl.eval()
    by_slug = {}
    for x, _, slugs in loader:
        x = x.to(DEVICE, non_blocking=True)
        with torch.cuda.amp.autocast(enabled=torch.cuda.is_available()):
            # Test-time augmentation: average original + horizontal flip!
            l1 = mdl(x).squeeze(-1)
            l2 = mdl(torch.flip(x, dims=[3])).squeeze(-1)
            logits = 0.5 * (l1 + l2)
        for s, lv in zip(slugs, logits.float().cpu().numpy()):
            by_slug.setdefault(s, []).append(float(lv))
    return {s: float(np.mean(vs)) for s, vs in by_slug.items()}

best_val_bacc = -1.0
best_ckpt = "/kaggle/working/best_siglip2_gender.pt"
history = []

for ep in range(1, EPOCHS + 1):
    model.train()
    t_ep = time.time()
    loss_sum = 0.0
    n_b = 0
    for x, y, _ in dl_tr:
        x = x.to(DEVICE, non_blocking=True)
        # Mild label smoothing (0.02)
        y_smooth = y.to(DEVICE, non_blocking=True) * 0.96 + 0.02
        optimizer.zero_grad(set_to_none=True)
        with torch.cuda.amp.autocast(enabled=torch.cuda.is_available()):
            logits = model(x).squeeze(-1)
            loss = criterion(logits, y_smooth)
        scaler.scale(loss).backward()
        scaler.unscale_(optimizer)
        torch.nn.utils.clip_grad_norm_(model.parameters(), 1.0)
        scaler.step(optimizer)
        scaler.update()
        scheduler.step()
        loss_sum += float(loss.item())
        n_b += 1

    va_logits = predict_person_logits(model, dl_va)
    va_metrics, _ = eval_person_table(df_va_people, va_logits, temp=1.0)
    ep_info = {
        "epoch": ep,
        "train_loss": round(loss_sum / max(1, n_b), 5),
        "val_acc": va_metrics["accuracy"],
        "val_bacc": va_metrics["balanced_accuracy"],
        "val_auc": va_metrics["roc_auc"],
        "val_ece": va_metrics["ece_10bin"],
        "sec": round(time.time() - t_ep, 1),
    }
    history.append(ep_info)
    print(f"Epoch {ep}/{EPOCHS}: {ep_info}", flush=True)

    if va_metrics["balanced_accuracy"] > best_val_bacc:
        best_val_bacc = va_metrics["balanced_accuracy"]
        torch.save({"model_name": MODEL_NAME, "state_dict": model.state_dict(), "epoch": ep, "val_metrics": va_metrics}, best_ckpt)

# Reload best checkpoint, fit temperature scaling on val, and evaluate on test
ckpt = torch.load(best_ckpt, map_location=DEVICE, weights_only=False)
model.load_state_dict(ckpt["state_dict"])
va_logits = predict_person_logits(model, dl_va)
te_logits = predict_person_logits(model, dl_te)

va_l_arr = np.array([va_logits[s] for s in df_va_people["slug"]], dtype=np.float64)
va_y_arr = df_va_people["y"].to_numpy(dtype=np.float64)

def nll_temp(t_arr):
    t = float(t_arr[0])
    p = 1.0 / (1.0 + np.exp(-va_l_arr / t))
    p = np.clip(p, 1e-6, 1 - 1e-6)
    return -float(np.mean(va_y_arr * np.log(p) + (1 - va_y_arr) * np.log(1 - p)))

opt_t = minimize(nll_temp, x0=[1.0], bounds=[(0.2, 5.0)], method="L-BFGS-B")
best_temp = float(opt_t.x[0])
print(f"Fitted temperature scaling T={best_temp:.4f}", flush=True)

te_raw_eval, te_raw_probs = eval_person_table(df_te_people, te_logits, temp=1.0)
te_cal_eval, te_cal_probs = eval_person_table(df_te_people, te_logits, temp=best_temp)

# Save test person predictions
df_out = df_te_people[["slug", "full_name", "label", "y", "age", "age_band", "region", "if_prob_m"]].copy()
df_out["siglip2_logit"] = [te_logits[s] for s in df_out["slug"]]
df_out["siglip2_prob_raw"] = te_raw_probs
df_out["siglip2_prob_cal"] = te_cal_probs
df_out["frozen_siglip2_prob"] = frozen_te_probs
df_out.to_csv("/kaggle/working/test_person_preds.csv", index=False)

df_va_out = df_va_people[["slug", "label", "y", "if_prob_m"]].copy()
df_va_out["siglip2_logit"] = [va_logits[s] for s in df_va_out["slug"]]
df_va_out["siglip2_prob_cal"] = 1.0 / (1.0 + np.exp(-df_va_out["siglip2_logit"].to_numpy() / best_temp))
df_va_out.to_csv("/kaggle/working/val_person_preds.csv", index=False)

results = {
    "model_name": MODEL_NAME,
    "best_epoch": int(ckpt["epoch"]),
    "temperature": round(best_temp, 4),
    "history": history,
    "frozen_siglip2_logreg_test": frozen_eval,
    "finetuned_siglip2_test_raw": te_raw_eval,
    "finetuned_siglip2_test_calibrated": te_cal_eval,
}
with open("/kaggle/working/kaggle_results.json", "w") as f:
    json.dump(results, f, indent=2)
print("=== FINAL TEST RESULTS ===", flush=True)
print(json.dumps(results["finetuned_siglip2_test_calibrated"], indent=2), flush=True)
