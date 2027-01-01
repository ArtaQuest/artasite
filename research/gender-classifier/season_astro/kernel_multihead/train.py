#!/usr/bin/env python3
"""Joint multi-head classifier on FamousBirthdays face crops (Kaggle GPU).

Shared backbone (SigLIP2 ViT-B/16 by default, or ConvNeXt-V2), fine-tuned end to end, with heads:
  gender (2), season (4, astronomical, hemisphere-aware), daynum (9), sun_sid (12, sidereal Lahiri Sun),
  sidereal Lahiri signs (12 each) of Moon, Mercury, Venus, Mars, Jupiter, Saturn, Uranus, Neptune, Pluto, Rahu, lifepath (9), occupation (top normalized occupations, masked otherwise).
Loss = sum_h 0.5*exp(-s_h)*CE_h + 0.5*s_h   (Kendall uncertainty weighting; s_h learned).
Gender uses plain CE; all other heads use class-balanced CE (weights from the training split).

Inputs (under /kaggle/input/<dataset>/ or a local dir given by MH_DATA_DIR):
  clean_people.csv, clean_photos.csv, crops.tar (or crops/), labels.csv (from build_labels.py + build_bodies.py),
  optional frozen_test_ids.csv (column slug) -> overrides the test split.
Environment overrides: MH_BACKBONE=siglip2|convnextv2, MH_EPOCHS, MH_OUT, MH_HEADS (comma list),
  MH_WEIGHTING=kendall|equal, MH_SAMPLING=balanced|shuffle, MH_GENDER_BALANCE=1|0, MH_SEED, MH_EXTRACT_ONLY=1 (only save frozen embeddings).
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
NATIVE_SIZE = {"siglip2": 224, "convnextv2": 224, "siglip2_large": 256, "siglip2_so400m": 224}
IMG_SIZE = int(os.environ.get("MH_IMG_SIZE", NATIVE_SIZE.get(BACKBONE, 224)))
LARGE = BACKBONE in ("siglip2_large", "siglip2_so400m")
MICRO = int(os.environ.get("MH_MICRO_BATCH", 8 if LARGE else (16 if IMG_SIZE > 224 else 32)))
FREEZE_FRACTION = float(os.environ.get("MH_FREEZE_FRACTION", 0.5 if BACKBONE == "siglip2_so400m" else 0.0))
INFERENCE = os.environ.get("MH_INFERENCE", "auto")  # auto, single, single_flip, multi, multi_flip
SKIP_FROZEN = os.environ.get("MH_SKIP_FROZEN", "0") == "1"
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

pool_mode = os.path.exists(os.path.join(DS, "pool_people.csv")) and os.path.exists(os.path.join(DS, "pool_photos.csv"))
people = pd.read_csv(os.path.join(DS, "pool_people.csv" if pool_mode else "clean_people.csv"))
photos = pd.read_csv(os.path.join(DS, "pool_photos.csv" if pool_mode else "clean_photos.csv"))
labels = pd.read_csv(os.path.join(DS, "labels.csv"))
BODIES = ["moon", "mercury", "venus", "mars", "jupiter", "saturn", "uranus", "neptune", "pluto", "rahu"]
lab_cols = ["slug", "season_hemi", "season_north", "daynum", "sun_sid", "lifepath", "occupation"] + ["sid_" + b for b in BODIES]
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

HEADS_ALL = ["gender", "season", "daynum", "sun_sid", "lifepath", "occupation"] + ["sid_" + b for b in BODIES]
HEADS = os.environ.get("MH_HEADS", ",".join(HEADS_ALL)).split(",")
TARGET_COL = {"gender": "gender", "season": "season_hemi", "daynum": "daynum",
              "sun_sid": "sun_sid", "lifepath": "lifepath", "occupation": "occupation"}
TARGET_COL.update({"sid_" + b: "sid_" + b for b in BODIES})

# occupation classes: top normalized occupations with >= 100 people in train+val (max 20)
oc = tv_people.occupation.dropna().value_counts()
OCC_CLASSES = [c for c in oc.index if oc[c] >= 100][:20]
if len(OCC_CLASSES) < 5:
    OCC_CLASSES = list(oc.index[:10])
fixed_occ = os.path.join(DS, "occupation_classes.json")
if os.path.exists(fixed_occ):
    with open(fixed_occ) as f:
        OCC_CLASSES = json.load(f)  # Keep the same occupation head as earlier learning-curve batches.
occ_ix = {c: i for i, c in enumerate(OCC_CLASSES)}
df["occupation_idx"] = df.occupation.map(lambda o: occ_ix.get(o, -1) if isinstance(o, str) else -1)
K = {"gender": 2, "season": 4, "daynum": 9, "sun_sid": 12, "lifepath": 9, "occupation": len(OCC_CLASSES)}
K.update({"sid_" + b: 12 for b in BODIES})

Y = {}
for h in HEADS_ALL:
    col = "occupation_idx" if h == "occupation" else TARGET_COL[h]
    v = df[col].values.astype(float)
    Y[h] = np.where(np.isnan(v), -1, v).astype(int)
# Data-driven classes, recomputed for every batch. Training counts refer to training people.
MIN_TRAIN, MIN_TEST = 30, 10
SIGNS = ["Aries", "Taurus", "Gemini", "Cancer", "Leo", "Virgo", "Libra", "Scorpio", "Sagittarius", "Capricorn", "Aquarius", "Pisces"]
def original_name(h, c):
    if h == "gender": return ["F", "M"][c]
    if h == "season": return ["spring", "summer", "autumn", "winter"][c]
    if h == "daynum": return str(c + 1) + " (day-number class)"
    if h == "lifepath": return str(c + 1)
    if h == "occupation": return str(OCC_CLASSES[c])
    return SIGNS[c]

CLASS_MAP = {}
for h in HEADS_ALL:
    original = Y[h].copy()
    ok = (original >= 0) & (original < K[h])
    counts = {}
    for sp in ("train", "val", "test"):
        counts[sp] = np.bincount(original[ok & (df.split.values == sp)], minlength=K[h])
    keep = [c for c in range(K[h]) if counts["train"][c] >= MIN_TRAIN and counts["test"][c] >= MIN_TEST]
    if len(keep) < 2:
        raise RuntimeError(f"Head {h} has only {len(keep)} classes meeting the thresholds")
    lookup = np.full(max(K[h], 1) + 1, -1, dtype=int)
    # Index original + 1 so that -1 maps to -1.
    lookup[np.array(keep) + 1] = np.arange(len(keep))
    mapped = np.full(len(original), -1, dtype=int)
    mapped[ok] = lookup[original[ok] + 1]
    Y[h] = mapped
    CLASS_MAP[h] = dict(original_K=int(K[h]), K_present=len(keep), original_ids=[int(c) for c in keep],
                        names=[original_name(h, c) for c in keep],
                        counts={sp: [int(counts[sp][c]) for c in keep] for sp in counts},
                        dropped=[dict(id=int(c), name=original_name(h, c),
                                      train=int(counts["train"][c]), val=int(counts["val"][c]), test=int(counts["test"][c]))
                                 for c in range(K[h]) if c not in keep],
                        masked={sp: int(((original >= 0) & (mapped < 0) & (df.split.values == sp)).sum()) for sp in counts})
    K[h] = len(keep)
with open(os.path.join(OUT, "class_map.json"), "w") as f:
    json.dump(CLASS_MAP, f, indent=1)
log("present classes", {h: K[h] for h in HEADS})

person_index = {s: i for i, s in enumerate(df.slug)}
log("people", len(df), df.split.value_counts().to_dict(), "photos", len(photos))
log("occupation classes", OCC_CLASSES)

# Track B 2D regression target, computed locally by the canonical src.chrono_phasor.targets code.
USE_PHASOR = os.environ.get("MH_PHASOR", "1") == "1"
PHASOR_SHA256 = "ca946636efa2402ff3a37dc20c42cc7ca8388f8c0c9d70015f96bd3dce9c26a1"
if USE_PHASOR:
    if not {"phasor_x", "phasor_y"}.issubset(labels.columns):
        raise RuntimeError("labels.csv lacks phasor_x/phasor_y; run build_phasor.py before uploading")
    import hashlib
    ph_meta_path = os.path.join(DS, "phasor_meta.json")
    if os.path.exists(ph_meta_path):
        with open(ph_meta_path) as f:
            ph_meta = json.load(f)
        if ph_meta.get("sha256") != PHASOR_SHA256:
            raise RuntimeError("Track B configuration hash mismatch")
    ph = labels.set_index("slug")
    if not ph.index.is_unique:
        raise RuntimeError("duplicate slugs in labels.csv")
    PHASOR_Y = ph.loc[df.slug, ["phasor_x", "phasor_y"]].to_numpy(dtype=np.float64)
    PHASOR_VALID = np.isfinite(PHASOR_Y).all(axis=1)
    train_ph = PHASOR_VALID & (df.split.values == "train")
    PHASOR_MEAN = PHASOR_Y[train_ph].mean(axis=0)
    PHASOR_STD = PHASOR_Y[train_ph].std(axis=0)
    PHASOR_Z = np.where(PHASOR_VALID[:, None], (PHASOR_Y - PHASOR_MEAN) / PHASOR_STD, 0.0).astype(np.float32)

DEVICE = torch.device("cuda" if torch.cuda.is_available() else "cpu")
log("device", DEVICE, torch.cuda.get_device_name(0) if torch.cuda.is_available() else "CPU")

MEAN, STD = (0.5, 0.5, 0.5), (0.5, 0.5, 0.5)
train_tf = transforms.Compose([
    transforms.RandomResizedCrop(IMG_SIZE, scale=(0.82, 1.0), ratio=(0.9, 1.1)),
    transforms.RandomHorizontalFlip(p=0.5),
    transforms.ColorJitter(brightness=0.2, contrast=0.2, saturation=0.15, hue=0.03),
    transforms.ToTensor(), transforms.Normalize(MEAN, STD),
    transforms.RandomErasing(p=0.15, scale=(0.02, 0.12))])
eval_tf = transforms.Compose([transforms.Resize((IMG_SIZE, IMG_SIZE)), transforms.ToTensor(), transforms.Normalize(MEAN, STD)])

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

# Each fine-tuning epoch uses all minority-gender training people and a seeded subset of the majority.
# The first epoch is the fixed subset recorded by the local dataset builder.
def epoch_people(ep):
    tp = df[df.split == "train"]
    males = sorted(tp.loc[tp.label == "M", "slug"].astype(str).tolist())
    females = sorted(tp.loc[tp.label == "F", "slug"].astype(str).tolist())
    n = min(len(males), len(females))
    if ep == 0 and "selected_train" in people.columns:
        chosen = people[(people.split == "train") & (people.selected_train.astype(str) == "True")]
        result = set(chosen.slug.astype(str))
    else:
        rng = np.random.default_rng(SEED + ep)
        order_m = rng.permutation(len(males))
        # Cycle through shuffled females so successive epochs cover the whole training pool.
        females_base = sorted(tp.loc[tp.label == "F", "slug"].astype(str).tolist())
        perm = np.random.default_rng(SEED).permutation(len(females_base))
        cycle = [females_base[int(i)] for i in perm]
        chosen_f = set(cycle[(ep * n + j) % len(cycle)] for j in range(n))
        chosen_m = set(males) if len(males) == n else set(males[int(i)] for i in order_m[:n])
        result = chosen_m | chosen_f
    counts = tp[tp.slug.astype(str).isin(result)].label.value_counts().to_dict()
    assert counts.get("M", 0) == counts.get("F", 0) == n, counts
    return result

CANDS = {"siglip2": ["vit_base_patch16_siglip_224.v2_webli", "vit_base_patch16_siglip_224"],
         "convnextv2": ["convnextv2_base.fcmae_ft_in22k_in1k", "convnextv2_base"],
         "siglip2_large": ["vit_large_patch16_siglip_256.v2_webli", "vit_large_patch16_siglip_256"],
         "siglip2_so400m": ["vit_so400m_patch14_siglip_224.v2_webli"]}[BACKBONE]

class MultiHead(nn.Module):
    def __init__(self):
        super().__init__()
        last = None
        for c in CANDS:
            try:
                kw = {}
                if BACKBONE != "convnextv2" and IMG_SIZE != NATIVE_SIZE[BACKBONE]:
                    kw["img_size"] = IMG_SIZE
                self.backbone = timm.create_model(c, pretrained=True, num_classes=0, drop_path_rate=0.1, **kw)
                self.name = c; break
            except Exception as e:
                last = e; log("failed", c, e)
        else:
            raise RuntimeError(last)
        if LARGE and hasattr(self.backbone, "set_grad_checkpointing"):
            self.backbone.set_grad_checkpointing(True)
        elif IMG_SIZE > 224 and hasattr(self.backbone, "set_grad_checkpointing"):
            self.backbone.set_grad_checkpointing(True)
        if FREEZE_FRACTION > 0 and hasattr(self.backbone, "blocks"):
            nfreeze = int(len(self.backbone.blocks) * FREEZE_FRACTION)
            for mod in [getattr(self.backbone, "patch_embed", None), *list(self.backbone.blocks)[:nfreeze]]:
                if mod is not None:
                    for par in mod.parameters():
                        par.requires_grad_(False)
            for n, par in self.backbone.named_parameters():
                if n in ("pos_embed", "cls_token"):
                    par.requires_grad_(False)
        dim = self.backbone.num_features
        self.drop = nn.Dropout(0.1)
        self.heads = nn.ModuleDict({h: nn.Linear(dim, K[h]) for h in HEADS})
        self.log_var = nn.ParameterDict({h: nn.Parameter(torch.zeros(())) for h in HEADS})
        if USE_PHASOR:
            self.heads["phasor"] = nn.Linear(dim, 2)
            self.log_var["phasor"] = nn.Parameter(torch.zeros(()))
    def features(self, x):
        return self.backbone(x)
    def forward(self, x):
        f = self.drop(self.features(x))
        return {h: self.heads[h](f) for h in OUTPUT_HEADS}

OUTPUT_HEADS = list(HEADS) + (["phasor"] if USE_PHASOR else [])
OUTPUT_K = dict(K)
if USE_PHASOR:
    OUTPUT_K["phasor"] = 2
model = MultiHead().to(DEVICE)
if USE_PHASOR:
    PHASOR_TENSOR = torch.tensor(PHASOR_Z, dtype=torch.float32, device=DEVICE)
    PHASOR_MASK = torch.tensor(PHASOR_VALID, dtype=torch.bool, device=DEVICE)
log("backbone", model.name)

@torch.no_grad()
def photo_outputs(loader_, flip=False, want_feats=False):
    model.eval()
    orig = {h: [] for h in OUTPUT_HEADS}; flipped = {h: [] for h in OUTPUT_HEADS}; feats = []; pidx = []
    for x, y, p in loader_:
        x = x.to(DEVICE, non_blocking=True)
        step = MICRO if (LARGE or IMG_SIZE > 224) else len(x)
        for xs in x.split(step):
            with torch.amp.autocast("cuda", enabled=DEVICE.type == "cuda"):
                f = model.features(xs)
                out = {h: model.heads[h](model.drop(f)) for h in OUTPUT_HEADS}
                if flip:
                    f2 = model.features(torch.flip(xs, dims=[3]))
                    out2 = {h: model.heads[h](model.drop(f2)) for h in OUTPUT_HEADS}
            for h in OUTPUT_HEADS:
                orig[h].append(out[h].float().cpu().numpy())
                if flip:
                    flipped[h].append(out2[h].float().cpu().numpy())
            if want_feats:
                feats.append(f.float().cpu().numpy())
        pidx.append(p.numpy())
    return dict(persons=np.concatenate(pidx),
                orig={h: np.concatenate(v) for h, v in orig.items()},
                flipped={h: np.concatenate(v) for h, v in flipped.items()} if flip else None,
                feats=np.concatenate(feats) if want_feats else None)

def aggregate(po, mode="multi"):
    pidx = po["persons"]
    flip = mode.endswith("_flip")
    # The first photo in dataset order is used for the single-photo comparison.
    vals = {h: (po["orig"][h] + po["flipped"][h]) / 2 if flip else po["orig"][h] for h in OUTPUT_HEADS}
    persons, first = np.unique(pidx, return_index=True)
    inv = np.searchsorted(persons, pidx)
    n = np.bincount(inv, minlength=len(persons))
    if mode.startswith("single"):
        return persons, {h: vals[h][first] for h in OUTPUT_HEADS}
    out = {}
    for h in OUTPUT_HEADS:
        z = np.zeros((len(persons), OUTPUT_K[h]), dtype=np.float32)
        np.add.at(z, inv, vals[h])
        out[h] = z / n[:, None]
    return persons, out

@torch.no_grad()
def person_outputs(loader_, want_feats=False):
    po = photo_outputs(loader_, flip=False, want_feats=want_feats)
    persons, lg = aggregate(po, "multi")
    if not want_feats:
        return persons, lg, None
    inv = np.searchsorted(persons, po["persons"])
    z = np.zeros((len(persons), po["feats"].shape[1]), dtype=np.float32)
    np.add.at(z, inv, po["feats"])
    z /= np.bincount(inv, minlength=len(persons))[:, None]
    norm = np.linalg.norm(z, axis=1, keepdims=True)
    return persons, lg, np.where(norm > 0, z / np.maximum(norm, 1e-12), z)

initial_train = epoch_people(0)
dl_tr_eval = DataLoader(Crops(photos[(photos.split == "train") & photos.slug.astype(str).isin(initial_train)].reset_index(drop=True), eval_tf), batch_size=64, num_workers=4)
dl_va = loader("val", eval_tf); dl_te = loader("test", eval_tf)

# ---------- frozen embeddings (before fine-tuning) ----------
if not SKIP_FROZEN:
    parts = []
    for dl in [dl_tr_eval, dl_va, dl_te]:
        parts.append(person_outputs(dl, True))
    slugs, E = [], []
    for persons, _, feats in parts:
        slugs += [df.slug.iloc[p] for p in persons]; E.append(feats)
    np.savez(os.path.join(OUT, f"frozen_{BACKBONE}_person_embs.npz"), slugs=np.array(slugs), embs=np.concatenate(E))
    log("saved frozen embeddings", np.concatenate(E).shape)
    del parts, E
if EXTRACT_ONLY:
    raise SystemExit(0)

# ---------- class weights from the actual epoch's training people and photos ----------
photo_groups = {str(s): g for s, g in photos[photos.split == "train"].groupby("slug", sort=True)}
label_of = dict(zip(df.slug.astype(str), df.label))

def epoch_loader(ep):
    chosen = epoch_people(ep)
    groups = photos.index[(photos.split == "train")]
    train_photos = photos.loc[groups]
    train_photos = train_photos[train_photos.slug.astype(str).isin(chosen)]
    rank = train_photos.groupby("slug", sort=False).cumcount().to_numpy()
    count = train_photos.groupby("slug", sort=False).slug.transform("size").to_numpy()
    chosen_sorted = sorted(chosen)
    offsets = np.array([int.from_bytes(__import__("hashlib").sha1(s.encode()).digest()[:4], "little") for s in chosen_sorted], dtype=np.int64)
    offset_map = dict(zip(chosen_sorted, offsets))
    off = train_photos.slug.astype(str).map(offset_map).to_numpy(dtype=np.int64)
    d = train_photos.loc[rank == ((off + ep) % count)].sort_values("slug").reset_index(drop=True)
    rng = np.random.default_rng(SEED + 1000 + ep)
    # Pair alternating male/female images and build even-sized batches with equal gender counts.
    lab = d.slug.astype(str).map(label_of).to_numpy()
    mi = rng.permutation(np.flatnonzero(lab == "M"))
    fi = rng.permutation(np.flatnonzero(lab == "F"))
    assert len(mi) == len(fi)
    ordered = []
    for start in range(0, len(mi), 16):
        batch = np.concatenate([mi[start:start+16], fi[start:start+16]])
        rng.shuffle(batch)
        ordered.extend(batch.tolist())
    d = d.iloc[ordered].reset_index(drop=True)

    weights = {}
    weight_info = {}
    for h in HEADS:
        y = np.array([Y[h][person_index[s]] for s in d.slug], dtype=int)
        y = y[y >= 0]
        cnt = np.bincount(y, minlength=K[h]).astype(float)
        present = cnt > 0
        w = np.zeros(K[h], dtype=float)
        if present.any():
            w[present] = cnt.sum() / (int(present.sum()) * cnt[present])
        weights[h] = torch.tensor(w, dtype=torch.float32, device=DEVICE)
        weight_info[h] = {"counts": cnt.astype(int).tolist(), "weights": np.round(w, 5).tolist()}
    info = dict(epoch=ep+1, seed=SEED+ep, people_M=int(sum(label_of[s] == "M" for s in chosen)),
                people_F=int(sum(label_of[s] == "F" for s in chosen)),
                images_M=int(len(mi)), images_F=int(len(fi)), heads=weight_info)
    if "source" in people.columns:
        info["turkish_hf_people"] = int(((people.source == "turkish_hf") & people.slug.astype(str).isin(chosen)).sum())
    with open(os.path.join(OUT, f"balance_epoch_{ep+1}_people.txt"), "w") as f:
        f.write("\n".join(sorted(chosen)) + "\n")
    log("balanced epoch", json.dumps({k:v for k,v in info.items() if k != "heads"}))
    # Deterministic order already constructed above; retain the final small balanced batch.
    dl = DataLoader(Crops(d, train_tf), batch_size=32, shuffle=False, num_workers=4, pin_memory=True, drop_last=False)
    return dl, weights, info

def balanced_acc(yt, yp, k):
    cm = np.bincount(k * yt + yp, minlength=k * k).reshape(k, k)
    pres = cm.sum(1) > 0
    return float(np.mean(np.diag(cm)[pres] / cm.sum(1)[pres]))

head_params = [p for n, p in model.named_parameters() if n.startswith("heads") or n.startswith("log_var")]
body_params = [p for n, p in model.named_parameters() if not (n.startswith("heads") or n.startswith("log_var"))]
opt = torch.optim.AdamW([{"params": [p for p in body_params if p.requires_grad], "lr": 1e-5, "weight_decay": 1e-2},
                         {"params": head_params, "lr": 1e-3, "weight_decay": 1e-2}])
# Exact 50/50 gender balance takes precedence over approximate weighted sampling.
SAMPLING = "balanced"
GENDER_BALANCE = True
if os.environ.get("MH_SAMPLING", "balanced") != "balanced" or os.environ.get("MH_GENDER_BALANCE", "1") != "1":
    log("Using exact 50/50 training; unbalanced training overrides are disabled.")
dl_tr, cw, epoch_balance = epoch_loader(0)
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

def phasor_original(pred):
    return np.asarray(pred, dtype=np.float64) * PHASOR_STD + PHASOR_MEAN

def phasor_r2(yt, yp):
    return float(1 - np.sum((yt - yp) ** 2) / np.sum((yt - yt.mean(0)) ** 2))

best_score, best_state, history = -1, None, []
balance_history = []
for ep in range(EPOCHS):
    if ep > 0:
        dl_tr, cw, epoch_balance = epoch_loader(ep)
    balance_history.append(epoch_balance)
    with open(os.path.join(OUT, "balance_history.json"), "w") as f:
        json.dump(balance_history, f, indent=1)
    model.train(); tot = 0.0; nb = 0
    for x, y, p in dl_tr:
        x = x.to(DEVICE, non_blocking=True); y = y.to(DEVICE)
        opt.zero_grad(set_to_none=True)
        # Microbatches accumulate to one logical 50/50 batch. Split the loss using the full batch's
        # class-weight denominators, so accumulation is equivalent to one full-batch update.
        batch_loss = 0.0
        denom = {}
        for h in HEADS:
            yh_all = y[:, HEADS_ALL.index(h)]
            mm = yh_all >= 0
            denom[h] = cw[h][yh_all[mm]].sum()
        for xs, ys, ps in zip(x.split(MICRO), y.split(MICRO), p.split(MICRO)):
            with torch.amp.autocast("cuda", enabled=DEVICE.type == "cuda"):
                out = model(xs)
                loss = 0.0
                for h in HEADS:
                    yh = ys[:, HEADS_ALL.index(h)]
                    full = y[:, HEADS_ALL.index(h)] >= 0
                    if full.sum() == 0:
                        continue
                    m = yh >= 0
                    if m.sum() > 0:
                        ce = F.cross_entropy(out[h][m].float(), yh[m], weight=cw[h], reduction="sum") / denom[h]
                    else:
                        ce = out[h].float().sum() * 0.0
                    frac = len(xs) / len(x)
                    if WEIGHTING == "kendall":
                        s_ = model.log_var[h]
                        loss = loss + 0.5 * torch.exp(-s_) * ce + frac * 0.5 * s_
                    else:
                        loss = loss + ce
                if USE_PHASOR and PHASOR_MASK[p.to(DEVICE)].any():
                    ps = ps.to(DEVICE)
                    pm = PHASOR_MASK[ps]
                    pout = out["phasor"].float()
                    if pm.any():
                        mse = ((pout[pm] - PHASOR_TENSOR[ps[pm]]) ** 2).sum() / (2 * PHASOR_MASK[p.to(DEVICE)].sum())
                    else:
                        mse = pout.sum() * 0.0
                    if WEIGHTING == "kendall":
                        sv = model.log_var["phasor"]
                        loss = loss + 0.5 * torch.exp(-sv) * mse + (len(xs) / len(x)) * 0.5 * sv
                    else:
                        loss = loss + mse
            scaler.scale(loss).backward()
            batch_loss += float(loss.detach())
        scaler.step(opt); scaler.update(); sched.step()
        tot += batch_loss; nb += 1
    ev_persons, ev_logits, vs = evaluate(dl_va)
    ph_val_r2 = None
    if USE_PHASOR:
        pm = PHASOR_VALID[ev_persons]
        ph_val_r2 = phasor_r2(PHASOR_Y[ev_persons][pm], phasor_original(ev_logits["phasor"][pm]))
    sel = [h for h in HEADS if h != "gender"]
    mean_sel = float(np.mean([vs[h] for h in sel]))
    history.append(dict(epoch=ep + 1, train_loss=tot / max(nb, 1), val_balanced_accuracy=vs, val_mean_non_gender=mean_sel,
                        log_var={h: float(model.log_var[h]) for h in OUTPUT_HEADS}, val_phasor_r2=ph_val_r2))
    log(f"epoch {ep+1} loss {tot/max(nb,1):.4f} val", {h: round(v, 4) for h, v in vs.items()})
    if mean_sel > best_score:
        best_score = mean_sel
        best_state = {k: v.detach().cpu().clone() for k, v in model.state_dict().items()}
        best_epoch = ep + 1

model.load_state_dict(best_state)
log("best epoch", best_epoch, "val mean non-gender bacc", best_score)
torch.save(dict(state_dict=best_state, backbone=model.name, heads=HEADS, K=K, occ_classes=OCC_CLASSES,
                target_cols=TARGET_COL, best_epoch=best_epoch, class_map=CLASS_MAP, img_size=IMG_SIZE,
                   phasor=dict(mean=PHASOR_MEAN.tolist(), std=PHASOR_STD.tolist(), sha256=PHASOR_SHA256) if USE_PHASOR else None),
           os.path.join(OUT, f"multihead_{BACKBONE}.pt"))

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
    if USE_PHASOR:
        pr = phasor_original(lg["phasor"])
        for j, axis in enumerate(("x", "y")):
            t[f"phasor_pred_{axis}"] = pr[:, j]
            t[f"phasor_true_{axis}"] = PHASOR_Y[persons, j]
    return t

def scores_of(persons, lg):
    out = {}
    for h in HEADS:
        y = Y[h][persons]; m = y >= 0
        out[h] = balanced_acc(y[m], lg[h][m].argmax(1), K[h])
    return out

def selection_score(sc):
    chosen = [h for h in ("gender", "occupation") if h in sc]
    if not chosen:
        chosen = list(sc)
    return float(np.mean([sc[h] for h in chosen]))

# Compare inference choices on validation only. Previous behavior: average all photos, no flip.
val_photos = photo_outputs(dl_va, flip=True)
inference_val = {}
for mode in ("multi", "multi_flip", "single", "single_flip"):
    pp_, ll_ = aggregate(val_photos, mode)
    sc_ = scores_of(pp_, ll_)
    inference_val[mode] = dict(score=selection_score(sc_), balanced_accuracy=sc_)
if INFERENCE == "auto":
    selected_inference = "multi"
    base_sc = inference_val["multi"]
    for mode in ("multi_flip", "single", "single_flip"):
        cand = inference_val[mode]
        # Keep only if the mean improves and neither gender nor occupation loses more than 0.5 pp.
        safe = all(cand["balanced_accuracy"][h] >= base_sc["balanced_accuracy"][h] - 0.005
                   for h in ("gender", "occupation") if h in HEADS)
        if safe and cand["score"] > inference_val[selected_inference]["score"] + 1e-12:
            selected_inference = mode
else:
    selected_inference = INFERENCE
log("inference selected on validation", selected_inference,
    {m: {h: round(v["balanced_accuracy"][h], 4) for h in ("gender", "occupation") if h in HEADS}
     for m, v in inference_val.items()})
vp, vlg = aggregate(val_photos, selected_inference)
del val_photos
test_photos = photo_outputs(dl_te, flip=selected_inference.endswith("_flip"))
tp, tlg = aggregate(test_photos, selected_inference)
del test_photos
preds_table(vp, vlg).to_csv(os.path.join(OUT, "val_preds_multihead.csv"), index=False)
preds_table(tp, tlg).to_csv(os.path.join(OUT, "test_preds_multihead.csv"), index=False)
metrics = dict(balance="Exact 50/50 M/F people and images per epoch; inverse-frequency class weights for other heads",
               backbone=model.name, heads=HEADS, weighting=WEIGHTING, sampling=SAMPLING, gender_balance=GENDER_BALANCE, epochs=EPOCHS, best_epoch=best_epoch,
               selection="epoch with best mean validation balanced accuracy over non-gender heads",
               occ_classes=OCC_CLASSES, K=K, history=history,
               class_map=CLASS_MAP, img_size=IMG_SIZE, micro_batch=MICRO, freeze_fraction=FREEZE_FRACTION,
               inference=dict(selected=selected_inference, validation=inference_val,
                              selection="mean validation balanced accuracy of gender and occupation; neither may drop by more than 0.5 pp"),
               final_loss_weights={h: float(0.5 * np.exp(-model.log_var[h].detach().cpu())) for h in HEADS},
               split_counts=df.split.value_counts().to_dict(),
               val=metrics_for(vp, vlg), test=metrics_for(tp, tlg), runtime_sec=round(time.time() - T0, 1))
if USE_PHASOR:
    def phasor_metrics(persons, lg):
        m = PHASOR_VALID[persons]
        yt = PHASOR_Y[persons][m]
        yp = phasor_original(lg["phasor"][m])
        return dict(n=int(m.sum()), r2=phasor_r2(yt, yp), mse=float(np.mean((yt-yp)**2)))
    metrics["phasor"] = dict(config_sha256=PHASOR_SHA256, train_mean=PHASOR_MEAN.tolist(), train_std=PHASOR_STD.tolist(),
                             loss="MSE on train-standardized 2D target",
                             loss_weight=float(0.5*np.exp(-model.log_var["phasor"].detach().cpu())),
                             val=phasor_metrics(vp, vlg), test=phasor_metrics(tp, tlg))
with open(os.path.join(OUT, "metrics_multihead.json"), "w") as f:
    json.dump(metrics, f, indent=1, default=float)
log("test", {h: round(metrics["test"][h]["balanced_accuracy"], 4) for h in HEADS})
