#!/usr/bin/env python3
"""Joint multi-head classifier on FamousBirthdays face crops (Kaggle GPU).

Shared backbone (SigLIP2 ViT-B/16 by default, or ConvNeXt-V2), fine-tuned end to end, with heads:
  gender (2), season (4, astronomical, hemisphere-aware), daynum (9), sun_trop (12, Western tropical),
  sun_sid (12, sidereal Lahiri), lifepath (9), occupation (top normalized occupations, masked otherwise).
Loss = sum_h 0.5*exp(-s_h)*CE_h + 0.5*s_h   (Kendall uncertainty weighting; s_h learned).
Gender uses plain CE; all other heads use class-balanced CE (weights from the training split).

Inputs (under /kaggle/input/<dataset>/ or a local dir given by MH_DATA_DIR):
  clean_people.csv, clean_photos.csv, crops.tar (or crops/), labels.csv (from build_labels.py),
  optional frozen_test_ids.csv (column slug) -> overrides the test split.
Environment overrides: MH_BACKBONE=siglip2|convnextv2, MH_EPOCHS, MH_OUT, MH_HEADS (comma list),
  MH_WEIGHTING=kendall|equal, MH_SEED, MH_EXTRACT_ONLY=1 (only save frozen embeddings).
Outputs (MH_OUT, default /kaggle/working):
  frozen_<backbone>_person_embs.npz, multihead_<backbone>.pt (weights; keep out of git),
  test_preds_multihead.csv (person-level logits/preds per head), metrics_multihead.json (per head),
  val_preds_multihead.csv.
"""
import json, math, os, tarfile, time
import numpy as np, pandas as pd
import torch, torch.nn as nn, torch.nn.functional as F
from PIL import Image
from torch.utils.data import DataLoader, Dataset
from torchvision import transforms
import timm

T0 = time.time()
def log(*a): print(f"[{time.time()-T0:7.1f}s]", *a, flush=True)

SEED = int(os.environ.get("MH_SEED", 42))
torch.manual_seed(SEED); np.random.seed(SEED)
BACKBONE = os.environ.get("MH_BACKBONE", "siglip2")
EPOCHS = int(os.environ.get("MH_EPOCHS", 8))
WEIGHTING = os.environ.get("MH_WEIGHTING", "kendall")
OUT = os.environ.get("MH_OUT", "/kaggle/working" if os.path.isdir("/kaggle/working") else "./out")
os.makedirs(OUT, exist_ok=True)
EXTRACT_ONLY = os.environ.get("MH_EXTRACT_ONLY", "0") == "1"

def find_data_dir():
    if os.environ.get("MH_DATA_DIR"):
        return os.environ["MH_DATA_DIR"]
    for root, dirs, files in os.walk("/kaggle/input"):
        if "clean_photos.csv" in files and "labels.csv" in files:
            return root
    raise FileNotFoundError("dataset with clean_photos.csv + labels.csv not found")

DS = find_data_dir()
log("dataset dir", DS, sorted(os.listdir(DS)))
if os.path.exists(os.path.join(DS, "crops.tar")):
    CROP_DIR = "/tmp/mh_crops"
    os.makedirs(CROP_DIR, exist_ok=True)
    with tarfile.open(os.path.join(DS, "crops.tar")) as tf:
        tf.extractall(CROP_DIR)
elif os.path.isdir(os.path.join(DS, "crops")):
    CROP_DIR = os.path.join(DS, "crops")
else:
    CROP_DIR = DS

people = pd.read_csv(os.path.join(DS, "clean_people.csv"))
photos = pd.read_csv(os.path.join(DS, "clean_photos.csv"))
labels = pd.read_csv(os.path.join(DS, "labels.csv"))
lab_cols = ["slug", "season_hemi", "season_north", "daynum", "sun_trop", "sun_sid", "lifepath", "occupation"]
df = people[["slug", "label", "split"]].merge(labels[lab_cols], on="slug", how="left")
frozen_path = os.path.join(DS, "frozen_test_ids.csv")
if os.path.exists(frozen_path):
    ft = pd.read_csv(frozen_path)
    ids = set(ft["slug" if "slug" in ft.columns else ft.columns[0]].astype(str))
    s = df.slug.astype(str)
    df["split"] = np.where(s.isin(ids), "test", np.where(df.split == "test", "train", df.split))
    log("using frozen test ids:", len(ids))
df["gender"] = (df.label == "M").astype(float)

split_of = dict(zip(df.slug, df.split))
photos = photos[photos.slug.isin(split_of)].copy()
photos["split"] = photos.slug.map(split_of)
tr_people = df[df.split == "train"]
tv_people = df[df.split != "test"]

HEADS_ALL = ["gender", "season", "daynum", "sun_trop", "sun_sid", "lifepath", "occupation"]
HEADS = os.environ.get("MH_HEADS", ",".join(HEADS_ALL)).split(",")
TARGET_COL = {"gender": "gender", "season": "season_hemi", "daynum": "daynum", "sun_trop": "sun_trop",
              "sun_sid": "sun_sid", "lifepath": "lifepath", "occupation": "occupation"}

# occupation classes: top normalized occupations with >= 100 people in train+val (max 20)
oc = tv_people.occupation.dropna().value_counts()
OCC_CLASSES = [c for c in oc.index if oc[c] >= 100][:20]
if len(OCC_CLASSES) < 5:
    OCC_CLASSES = list(oc.index[:10])
occ_ix = {c: i for i, c in enumerate(OCC_CLASSES)}
df["occupation_idx"] = df.occupation.map(lambda o: occ_ix.get(o, -1) if isinstance(o, str) else -1)
K = {"gender": 2, "season": 4, "daynum": 9, "sun_trop": 12, "sun_sid": 12, "lifepath": 9, "occupation": len(OCC_CLASSES)}

Y = {}
for h in HEADS_ALL:
    col = "occupation_idx" if h == "occupation" else TARGET_COL[h]
    v = df[col].values.astype(float)
    Y[h] = np.where(np.isnan(v), -1, v).astype(int)
person_index = {s: i for i, s in enumerate(df.slug)}
log("people", len(df), df.split.value_counts().to_dict(), "photos", len(photos))
log("occupation classes", OCC_CLASSES)

DEVICE = torch.device("cuda" if torch.cuda.is_available() else "cpu")
log("device", DEVICE, torch.cuda.get_device_name(0) if torch.cuda.is_available() else "CPU")

MEAN, STD = (0.5, 0.5, 0.5), (0.5, 0.5, 0.5)
train_tf = transforms.Compose([
    transforms.RandomResizedCrop(224, scale=(0.82, 1.0), ratio=(0.9, 1.1)),
    transforms.RandomHorizontalFlip(p=0.5),
    transforms.ColorJitter(brightness=0.2, contrast=0.2, saturation=0.15, hue=0.03),
    transforms.ToTensor(), transforms.Normalize(MEAN, STD),
    transforms.RandomErasing(p=0.15, scale=(0.02, 0.12))])
eval_tf = transforms.Compose([transforms.Resize((224, 224)), transforms.ToTensor(), transforms.Normalize(MEAN, STD)])

class Crops(Dataset):
    def __init__(self, d, tf):
        self.paths = [os.path.join(CROP_DIR, c) for c in d.crop_rel]
        self.pidx = np.array([person_index[s] for s in d.slug])
        self.tf = tf
    def __len__(self): return len(self.paths)
    def __getitem__(self, i):
        img = Image.open(self.paths[i]).convert("RGB")
        p = self.pidx[i]
        y = torch.tensor([Y[h][p] for h in HEADS_ALL], dtype=torch.long)
        return self.tf(img), y, p

def loader(split, tf, shuffle=False, bs=64):
    d = photos[photos.split == split].reset_index(drop=True)
    return DataLoader(Crops(d, tf), batch_size=bs, shuffle=shuffle, num_workers=4, pin_memory=True, drop_last=shuffle)

CANDS = {"siglip2": ["vit_base_patch16_siglip_224.v2_webli", "vit_base_patch16_siglip_224"],
         "convnextv2": ["convnextv2_base.fcmae_ft_in22k_in1k", "convnextv2_base"]}[BACKBONE]

class MultiHead(nn.Module):
    def __init__(self):
        super().__init__()
        last = None
        for c in CANDS:
            try:
                self.backbone = timm.create_model(c, pretrained=True, num_classes=0, drop_path_rate=0.1)
                self.name = c; break
            except Exception as e:
                last = e; log("failed", c, e)
        else:
            raise RuntimeError(last)
        dim = self.backbone.num_features
        self.drop = nn.Dropout(0.1)
        self.heads = nn.ModuleDict({h: nn.Linear(dim, K[h]) for h in HEADS})
        self.log_var = nn.ParameterDict({h: nn.Parameter(torch.zeros(())) for h in HEADS})
    def features(self, x):
        return self.backbone(x)
    def forward(self, x):
        f = self.drop(self.features(x))
        return {h: self.heads[h](f) for h in HEADS}

model = MultiHead().to(DEVICE)
log("backbone", model.name)

@torch.no_grad()
def person_outputs(loader_, want_feats=False):
    model.eval()
    logits = {h: [] for h in HEADS}; feats = []; pidx = []
    for x, y, p in loader_:
        x = x.to(DEVICE, non_blocking=True)
        with torch.amp.autocast("cuda", enabled=DEVICE.type == "cuda"):
            f = model.features(x)
            out = {h: model.heads[h](model.drop(f)) for h in HEADS}
        for h in HEADS:
            logits[h].append(out[h].float().cpu().numpy())
        feats.append(f.float().cpu().numpy()); pidx.append(p.numpy())
    pidx = np.concatenate(pidx); feats = np.concatenate(feats)
    logits = {h: np.concatenate(v) for h, v in logits.items()}
    persons = np.unique(pidx)
    agg_logits, agg_feats = {h: [] for h in HEADS}, []
    for p in persons:
        m = pidx == p
        for h in HEADS:
            agg_logits[h].append(logits[h][m].mean(0))
        v = feats[m].mean(0); n = np.linalg.norm(v)
        agg_feats.append(v / n if n > 0 else v)
    return persons, {h: np.stack(v) for h, v in agg_logits.items()}, np.stack(agg_feats)

dl_tr_eval = DataLoader(Crops(photos[photos.split == "train"].reset_index(drop=True), eval_tf), batch_size=64, num_workers=4)
dl_va = loader("val", eval_tf); dl_te = loader("test", eval_tf)

# ---------- frozen embeddings (before fine-tuning) ----------
parts = []
for dl in [dl_tr_eval, dl_va, dl_te]:
    parts.append(person_outputs(dl, True))
slugs, E = [], []
for persons, _, feats in parts:
    slugs += [df.slug.iloc[p] for p in persons]; E.append(feats)
np.savez(os.path.join(OUT, f"frozen_{BACKBONE}_person_embs.npz"), slugs=np.array(slugs), embs=np.concatenate(E))
log("saved frozen embeddings", np.concatenate(E).shape)
if EXTRACT_ONLY:
    raise SystemExit(0)

# ---------- class weights from training split ----------
cw = {}
for h in HEADS:
    y = Y[h][df.split.values == "train"]
    y = y[y >= 0]
    cnt = np.bincount(y, minlength=K[h]).astype(float)
    w = cnt.sum() / (K[h] * np.maximum(cnt, 1))
    cw[h] = None if h == "gender" else torch.tensor(w, dtype=torch.float32, device=DEVICE)

def balanced_acc(yt, yp, k):
    cm = np.bincount(k * yt + yp, minlength=k * k).reshape(k, k)
    pres = cm.sum(1) > 0
    return float(np.mean(np.diag(cm)[pres] / cm.sum(1)[pres]))

head_params = [p for n, p in model.named_parameters() if n.startswith("heads") or n.startswith("log_var")]
body_params = [p for n, p in model.named_parameters() if not (n.startswith("heads") or n.startswith("log_var"))]
opt = torch.optim.AdamW([{"params": body_params, "lr": 1e-5, "weight_decay": 1e-2},
                         {"params": head_params, "lr": 1e-3, "weight_decay": 1e-2}])
dl_tr = loader("train", train_tf, shuffle=True, bs=32)
steps = EPOCHS * len(dl_tr); warm = max(1, int(0.1 * steps))
sched = torch.optim.lr_scheduler.LambdaLR(opt, lambda s: (s + 1) / warm if s < warm else 0.5 * (1 + math.cos(math.pi * (s - warm) / max(1, steps - warm))))
scaler = torch.amp.GradScaler("cuda", enabled=DEVICE.type == "cuda")

def evaluate(dl):
    persons, lg, _ = person_outputs(dl)
    scores = {}
    for h in HEADS:
        y = Y[h][persons]; m = y >= 0
        scores[h] = balanced_acc(y[m], lg[h][m].argmax(1), K[h])
    return persons, lg, scores

best_score, best_state, history = -1, None, []
for ep in range(EPOCHS):
    model.train(); tot = 0.0; nb = 0
    for x, y, p in dl_tr:
        x = x.to(DEVICE, non_blocking=True); y = y.to(DEVICE)
        opt.zero_grad(set_to_none=True)
        with torch.amp.autocast("cuda", enabled=DEVICE.type == "cuda"):
            out = model(x)
            loss = 0.0
            for h in HEADS:
                yh = y[:, HEADS_ALL.index(h)]
                m = yh >= 0
                if m.sum() == 0:
                    continue
                ce = F.cross_entropy(out[h][m].float(), yh[m], weight=cw[h])
                if WEIGHTING == "kendall":
                    s = model.log_var[h]
                    loss = loss + 0.5 * torch.exp(-s) * ce + 0.5 * s
                else:
                    loss = loss + ce
        scaler.scale(loss).backward(); scaler.step(opt); scaler.update(); sched.step()
        tot += float(loss); nb += 1
    _, _, vs = evaluate(dl_va)
    sel = [h for h in HEADS if h != "gender"]
    mean_sel = float(np.mean([vs[h] for h in sel]))
    history.append(dict(epoch=ep + 1, train_loss=tot / max(nb, 1), val_balanced_accuracy=vs, val_mean_non_gender=mean_sel,
                        log_var={h: float(model.log_var[h]) for h in HEADS}))
    log(f"epoch {ep+1} loss {tot/max(nb,1):.4f} val", {h: round(v, 4) for h, v in vs.items()})
    if mean_sel > best_score:
        best_score = mean_sel
        best_state = {k: v.detach().cpu().clone() for k, v in model.state_dict().items()}
        best_epoch = ep + 1

model.load_state_dict(best_state)
log("best epoch", best_epoch, "val mean non-gender bacc", best_score)
torch.save(dict(state_dict=best_state, backbone=model.name, heads=HEADS, K=K, occ_classes=OCC_CLASSES,
                target_cols=TARGET_COL, best_epoch=best_epoch), os.path.join(OUT, f"multihead_{BACKBONE}.pt"))

def metrics_for(persons, lg):
    rng = np.random.default_rng(SEED)
    res = {}
    for h in HEADS:
        y = Y[h][persons]; m = y >= 0
        yt = y[m]; pred = lg[h][m].argmax(1); k = K[h]
        b = balanced_acc(yt, pred, k)
        draws = np.zeros(2000)
        cls = [c for c in range(k) if (yt == c).any()]
        for c in cls:
            mm = yt == c
            draws += rng.binomial(int(mm.sum()), float((pred[mm] == c).mean()), 2000) / mm.sum()
        draws /= len(cls)
        ge = sum(balanced_acc(rng.permutation(yt), pred, k) >= b - 1e-12 for _ in range(2000))
        from sklearn.metrics import f1_score
        r = dict(n=int(m.sum()), balanced_accuracy=b, ci95=[float(np.percentile(draws, 2.5)), float(np.percentile(draws, 97.5))],
                 accuracy=float((yt == pred).mean()), macro_f1=float(f1_score(yt, pred, average="macro")),
                 chance=1.0 / k, p_perm=(1 + ge) / 2001,
                 confusion=np.bincount(k * yt + pred, minlength=k * k).reshape(k, k).tolist())
        if h != "gender":
            r["by_gender"] = {}
            g = df.gender.values[persons][m]
            for gl, gv in [("M", 1), ("F", 0)]:
                if (g == gv).any():
                    r["by_gender"][gl] = dict(n=int((g == gv).sum()), balanced_accuracy=balanced_acc(yt[g == gv], pred[g == gv], k))
        res[h] = r
    return res

def preds_table(persons, lg):
    t = pd.DataFrame({"slug": [df.slug.iloc[p] for p in persons]})
    for h in HEADS:
        for c in range(K[h]):
            t[f"{h}_logit{c}"] = lg[h][:, c]
        t[f"{h}_pred"] = lg[h].argmax(1)
        t[f"{h}_true"] = Y[h][persons]
    return t

vp, vlg, _ = evaluate(dl_va)
tp, tlg, _ = evaluate(dl_te)
preds_table(vp, vlg).to_csv(os.path.join(OUT, "val_preds_multihead.csv"), index=False)
preds_table(tp, tlg).to_csv(os.path.join(OUT, "test_preds_multihead.csv"), index=False)
metrics = dict(backbone=model.name, heads=HEADS, weighting=WEIGHTING, epochs=EPOCHS, best_epoch=best_epoch,
               selection="epoch with best mean validation balanced accuracy over non-gender heads",
               occ_classes=OCC_CLASSES, K=K, history=history,
               final_loss_weights={h: float(0.5 * np.exp(-model.log_var[h].detach().cpu())) for h in HEADS},
               split_counts=df.split.value_counts().to_dict(),
               val=metrics_for(vp, vlg), test=metrics_for(tp, tlg), runtime_sec=round(time.time() - T0, 1))
with open(os.path.join(OUT, "metrics_multihead.json"), "w") as f:
    json.dump(metrics, f, indent=1, default=float)
log("test", {h: round(metrics["test"][h]["balanced_accuracy"], 4) for h in HEADS})
