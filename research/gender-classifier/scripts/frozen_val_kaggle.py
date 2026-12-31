#!/usr/bin/env python3
"""Reproduce the frozen-backbone + logistic-regression baselines and save VAL probabilities (for val-tuned ensembles)."""
import json, os, tarfile, time
import numpy as np, pandas as pd, timm, torch
from PIL import Image
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, roc_auc_score
from torch.utils.data import DataLoader, Dataset
from torchvision import transforms

torch.manual_seed(42); np.random.seed(42)
DS_DIR = None
for root, dirs, files in os.walk("/kaggle/input"):
    if "clean_photos.csv" in files:
        DS_DIR = root; break
CROP_DIR = "/tmp/gender_crops"
if os.path.exists(os.path.join(DS_DIR, "crops.tar")):
    os.makedirs(CROP_DIR, exist_ok=True)
    with tarfile.open(os.path.join(DS_DIR, "crops.tar")) as tf: tf.extractall(CROP_DIR)
else:
    CROP_DIR = os.path.join(DS_DIR, "crops")
people = pd.read_csv(os.path.join(DS_DIR, "clean_people.csv"))
photos = pd.read_csv(os.path.join(DS_DIR, "clean_photos.csv"))
print("people", len(people), "photos", len(photos), flush=True)
DEV = torch.device("cuda" if torch.cuda.is_available() else "cpu")
tf_eval = transforms.Compose([transforms.Resize((224, 224)), transforms.ToTensor(),
                              transforms.Normalize((0.5, 0.5, 0.5), (0.5, 0.5, 0.5))])

class DS(Dataset):
    def __init__(self, df):
        self.p = [os.path.join(CROP_DIR, c) for c in df["crop_rel"]]; self.s = df["slug"].tolist(); self.y = df["y"].to_numpy()
    def __len__(self): return len(self.p)
    def __getitem__(self, i): return tf_eval(Image.open(self.p[i]).convert("RGB")), self.y[i], self.s[i]

@torch.no_grad()
def feats(m, df):
    dl = DataLoader(DS(df), batch_size=64, shuffle=False, num_workers=2)
    F, S, Y = [], [], []
    for x, y, s in dl:
        with torch.cuda.amp.autocast(enabled=torch.cuda.is_available()):
            f = m.forward_head(m.forward_features(x.to(DEV)), pre_logits=True)
        F.append(f.float().cpu().numpy()); S.extend(s); Y.append(y.numpy())
    F = np.concatenate(F); Y = np.concatenate(Y)
    d = pd.DataFrame({"slug": S, "y": Y}); ps, pf, py = [], [], []
    for sl, idx in d.groupby("slug").indices.items():
        v = F[idx].mean(0); n = np.linalg.norm(v)
        ps.append(sl); pf.append(v / n if n > 0 else v); py.append(int(Y[idx[0]]))
    return ps, np.stack(pf), np.array(py)

out = {}
for tag, cands, Cs in [("frozen_siglip2", ["vit_base_patch16_siglip_224.v2_webli", "vit_base_patch16_siglip_224"], [0.1, 0.5, 1.0, 3.0, 10.0]),
                       ("frozen_convnextv2", ["convnextv2_base.fcmae_ft_in22k_in1k"], None)]:
    m = None
    for c in cands:
        try:
            m = timm.create_model(c, pretrained=True, num_classes=1); break
        except Exception as e:
            print("fail", c, e)
    m.to(DEV).eval()
    if Cs is None:
        # convnext script's C grid: read from its source if present, else default
        Cs = [0.1, 0.5, 1.0, 3.0, 10.0]
    parts = {sp: feats(m, photos[photos.split == sp].reset_index(drop=True)) for sp in ["train", "val", "test"]}
    best = (-1, None, None)
    for C in Cs:
        clf = LogisticRegression(C=C, class_weight="balanced", max_iter=1000).fit(parts["train"][1], parts["train"][2])
        auc = roc_auc_score(parts["val"][2], clf.predict_proba(parts["val"][1])[:, 1])
        if auc > best[0]: best = (auc, C, clf)
    clf = best[2]
    for sp in ["val", "test"]:
        s, X, y = parts[sp]
        p = clf.predict_proba(X)[:, 1]
        pd.DataFrame({"slug": s, "y": y, f"{tag}_prob": p}).to_csv(f"/kaggle/working/{sp}_{tag}.csv", index=False)
        out[f"{tag}_{sp}"] = {"C": best[1], "acc": float(accuracy_score(y, p >= 0.5)), "auc": float(roc_auc_score(y, p)), "n": len(y)}
    print(tag, json.dumps({k: v for k, v in out.items() if k.startswith(tag)}), flush=True)
    del m; torch.cuda.empty_cache()
json.dump(out, open("/kaggle/working/frozen_val_results.json", "w"), indent=2)
