#!/usr/bin/env python3
"""Build the cleaned Chrono Phasor manifest (one shared dataset for name and face models).

Inputs (all under /workspace/cp_work unless noted):
  clean/people_base.pkl        people.csv + slug + sha1(slug)[:16] person id + split
  clean/faces_meta.pkl         InsightFace buffalo_l per-image detections (114,536 images)
  clean/image_hashes.csv       md5 / pHash / dHash per image (scripts/hash_images.py)
  clean/det_parts/*.pkl        genderage logits for the chosen face + all boxes for multi-face images
                               (scripts/detect_gender.py, buffalo_l det_10g + genderage)
  img_buffalo_all.npy          buffalo_l ArcFace embedding per image (assembled from face-emb shards)
  /workspace/artasite/research/chrono-phasor/data/split_manifest.csv   fixed split

Outputs: clean/clean_people.csv, clean/clean_images.csv, clean/removed_names.csv, clean/CLEANING.md
"""
import glob, pickle, difflib, unicodedata, json
import numpy as np, pandas as pd

C = '/workspace/cp_work/clean/'
SPLIT = '/workspace/artasite/research/chrono-phasor/data/split_manifest.csv'
REF_DATE = pd.Timestamp('2026-12-31')

# thresholds
TINY_PX = 40
MULTI_MIN_PX = 50
MULTI_MIN_RATIO = 0.5
PHASH_WITHIN = 6
PHASH_CROSS = 4
CROSS_MIN_COS = 0.7
OUTLIER_MED_COS = 0.25
FACE_MALE_P = 0.5   # InsightFace gender label M  <=>  p(male) > 0.5
FACE_MALE_P_STRICT = 0.9
IDENT_COS = 0.7
IDENT_IMG_COS = 0.95

def fold(s):
    s = str(s).replace('İ', 'I').replace('ı', 'i')
    return ''.join(c for c in unicodedata.normalize('NFKD', s) if not unicodedata.combining(c)).lower().strip()

# ---------------- load ----------------
b = pd.read_pickle(C + 'people_base.pkl').reset_index(drop=True)
sm = pd.read_csv(SPLIT)
b = b.drop(columns=['split']).merge(sm, left_on='pid', right_on='person_id_sha1', how='left')
assert b.split.notna().all() and len(b) == 32049
f = pd.read_pickle(C + 'faces_meta.pkl').sort_values('global_index').reset_index(drop=True)
h = pd.read_csv(C + 'image_hashes.csv').set_index('rel_path').loc[f.rel_path].reset_index()
gl = []
for fn in sorted(glob.glob(C + 'det_parts/part_*.pkl')):
    gl += pickle.load(open(fn, 'rb'))
gld = {r['rel_path']: r for r in gl}
assert len(gld) == len(f)
E = np.asarray(np.load(C + 'img_buffalo_all.npy', mmap_mode='r'), dtype=np.float32)
E = E / np.maximum(np.linalg.norm(E, axis=1, keepdims=True), 1e-6)
pid_of = dict(zip(b.slug, b.pid))
split_of = dict(zip(b.slug, b.split))

dob = pd.to_datetime(b.dob, errors='coerce')
b['class'] = 1 + ((dob.dt.day - 1) % 9)
b['name_key'] = b.matched_ascii_names.map(fold)

# ---------------- name gender ----------------
N = pd.read_csv(C + 'name_gender_sources.csv')   # built by scripts/name_sources.py
f['male_lbl'] = (f.gender_label == 'M')
fm = f[f.face_detected].groupby('slug').male_lbl.mean()
b['_fm'] = b.slug.map(fm)
name_fm = b.groupby('name_key')._fm.mean()

def name_gender(r):
    ev = []
    if r.ssa_m + r.ssa_f >= 200: ev.append(r.ssa_share)
    if r.tr_m + r.tr_f >= 200: ev.append(r.tr_share)
    if not ev:
        if r.ssa_m + r.ssa_f >= 20: ev.append(r.ssa_share)
        if r.tr_m + r.tr_f >= 20: ev.append(r.tr_share)
    if not ev and r.tarik in ('e', 'k', 'u'):
        ev.append({'e': 1.0, 'k': 0.0, 'u': 0.5}[r.tarik])
    fmn = name_fm.get(r.a, np.nan)
    if not ev:
        # no list covers the name: use the faces of its bearers if there are at least 3
        if r.n >= 3 and pd.notna(fmn) and fmn >= 0.8:
            return 'male', 'no name list; >=80% of bearers have male faces'
        return 'unknown', 'no name list'
    hi, lo = max(ev), min(ev)
    if hi >= 0.85 and lo >= 0.5:
        return 'male', 'name list male share %.2f' % hi
    if hi >= 0.85:  # sources disagree across languages: let the faces decide
        if pd.notna(fmn) and fmn >= 0.6:
            return 'male', 'sources conflict (%.2f vs %.2f); %.0f%% of bearers have male faces' % (hi, lo, 100 * fmn)
        return 'conflict_female', 'sources conflict; bearers mostly female faces'
    if hi >= 0.6:
        if r.n >= 5 and pd.notna(fmn) and fmn >= 0.8:
            return 'male', 'male-leaning name (share %.2f); %.0f%% of bearers have male faces' % (hi, 100 * fmn)
        return 'unisex', 'male-leaning/unisex (share %.2f); decided per person by face' % hi
    return 'female', 'female or unisex'

ng = N.apply(name_gender, axis=1)
N['name_class'] = [x[0] for x in ng]
N['name_basis'] = [x[1] for x in ng]
# If a name is male by the lists but most of its bearers (>=3 people) have female faces, the list
# does not describe how the name is used here (e.g. Korean surnames Han, Son, Nam): decide per person by face.
override = (N.name_class == 'male') & (N.n >= 3) & (N.a.map(name_fm) < 0.5)
N.loc[override, 'name_basis'] = N.loc[override, 'name_basis'] + '; overridden: bearers mostly female faces, decided per person'
N.loc[override, 'name_class'] = 'male_list_overridden_by_faces'
male_names = set(N.loc[N.name_class == 'male', 'a'])
name_class_of = dict(zip(N.a, N.name_class))

# ---------------- face gender per person ----------------
f['pmale'] = [1 / (1 + np.exp(-(gld[r]['gl1'] - gld[r]['gl0']))) for r in f.rel_path]
f.loc[~f.face_detected, 'pmale'] = np.nan
f['conf_male'] = f.pmale > FACE_MALE_P
f['strict_male'] = f.pmale >= FACE_MALE_P_STRICT
gd = f[f.face_detected].groupby('slug').agg(ndet=('pmale', 'size'), ncm=('conf_male', 'sum'), nsm=('strict_male', 'sum'))
b = b.join(gd, on='slug')
b['ndet'] = b.ndet.fillna(0); b['ncm'] = b.ncm.fillna(0); b['nsm'] = b.nsm.fillna(0)
b['male_face_frac'] = b.ncm / b.ndet.clip(lower=1)

reasons = {s: [] for s in b.slug}
def add(slug, r):
    if r not in reasons[slug]: reasons[slug].append(r)

b['male_by_name'] = b.name_key.isin(male_names)
b['male_by_face'] = (b.ndet > 0) & (b.male_face_frac > 0.5)
for s in b.loc[b.male_by_name, 'slug']: add(s, 'male_name')
for s in b.loc[b.male_by_face, 'slug']: add(s, 'male_face')

# ---------------- bad dob ----------------
age_rec = pd.to_numeric(b.age, errors='coerce')
age_calc = (REF_DATE - dob).dt.days / 365.25
bd = {
    'bad_dob_missing_or_unparseable': dob.isna(),
    'bad_dob_future': dob > REF_DATE,
    'bad_dob_age_under_5': (age_calc < 5) | (age_rec < 5),
    'bad_dob_age_over_110': (age_calc > 110) | (age_rec > 110),
}
# placeholder dates: look for spikes by month-day and by full date
mdc = dob.dt.strftime('%m-%d').value_counts()
z = (mdc - mdc.mean()) / np.sqrt(mdc.mean())
placeholder_md = set(z[z > 6].index)
fdc = b.dob.value_counts()
placeholder_full = set(fdc[fdc > 5 * fdc.median() + 10].index)
bd['bad_dob_placeholder'] = dob.dt.strftime('%m-%d').isin(placeholder_md) | b.dob.isin(placeholder_full)
for k, m in bd.items():
    for s in b.loc[m.fillna(False), 'slug']: add(s, k)

# ---------------- non-person ----------------
fn = b.full_name.fillna('')
duo = fn.str.contains(r'&|and|Twins|Sisters|Brothers', regex=True) & ~fn.str.contains('Christine and the Queens')
animal = b.profession.isin(['Dog', 'Cat'])
nphoto = f.groupby('slug').size()
ndet_all = f.groupby('slug').face_detected.sum()
noface = b.slug.map(ndet_all).fillna(0) == 0
for s in b.loc[duo | animal, 'slug']: add(s, 'non_person_group_or_animal')
for s in b.loc[noface, 'slug']: add(s, 'non_person_no_face')

# ---------------- duplicates ----------------
parent = {s: s for s in b.slug}
def find(x):
    while parent[x] != x:
        parent[x] = parent[parent[x]]; x = parent[x]
    return x
def union(x, y):
    rx, ry = find(x), find(y)
    if rx != ry: parent[ry] = rx
dup_edges = []
for col in ['profile_url']:
    for _, g in b[b[col].duplicated(keep=False)].groupby(col):
        ss = g.slug.tolist()
        for o in ss[1:]: union(ss[0], o); dup_edges.append((ss[0], o, 'profile_url'))
dd = b.assign(_k=b.full_name.map(fold) + '|' + b.dob.astype(str))
for _, g in dd[dd._k.duplicated(keep=False)].groupby('_k'):
    ss = g.slug.tolist()
    for o in ss[1:]: union(ss[0], o); dup_edges.append((ss[0], o, 'name_dob'))

cen = np.load(C + 'person_centroid.npy')
csl = pd.read_csv(C + 'person_centroid_slugs.csv').iloc[:, 0].tolist()
cen = cen / np.linalg.norm(cen, axis=1, keepdims=True)
pairs = []
for a0 in range(0, len(csl), 2000):
    S = cen[a0:a0 + 2000] @ cen.T
    ii, jj = np.where(S > IDENT_COS)
    for i, j in zip(ii, jj):
        if a0 + i < j: pairs.append((csl[a0 + i], csl[j], float(S[i, j])))
cp = pd.DataFrame(pairs, columns=['a', 'b', 'cos'])
# image-level identity: near-identical ArcFace embeddings across persons
det_idx = np.where(f.face_detected.values)[0]
X = E[det_idx]; code, uniq = pd.factorize(f.slug.values[det_idx])
imax = {}
for a0 in range(0, len(X), 4096):
    S = X[a0:a0 + 4096] @ X.T
    ii, jj = np.where(S > IDENT_IMG_COS)
    gi = a0 + ii
    m = (gi < jj) & (code[gi] != code[jj])
    for i, j, v in zip(gi[m], jj[m], S[ii[m], jj[m]]):
        k = tuple(sorted((uniq[code[i]], uniq[code[j]])))
        imax[k] = max(imax.get(k, 0), float(v))
im = pd.DataFrame([(a, bb, v) for (a, bb), v in imax.items()], columns=['a', 'b', 'img_cos'])
allp = cp.merge(im, on=['a', 'b'], how='outer')
bi = b.set_index('slug')
twin_kept = []
ident_edges = []
for r in allp.itertuples():
    na, nb = fold(bi.loc[r.a, 'full_name']), fold(bi.loc[r.b, 'full_name'])
    ta, tb = na.split(), nb.split()
    same_dob = bi.loc[r.a, 'dob'] == bi.loc[r.b, 'dob']
    twin_like = same_dob and ta[0] != tb[0] and ta[-1] == tb[-1] and len(ta) > 1 and len(tb) > 1
    if twin_like:
        twin_kept.append((r.a, r.b)); continue
    union(r.a, r.b); ident_edges.append((r.a, r.b))

groups = {}
for s in b.slug: groups.setdefault(find(s), []).append(s)
nphotos = b.set_index('slug').n_photos.astype(int)
dup_removed = []
for root, members in groups.items():
    if len(members) < 2: continue
    order = sorted(members, key=lambda s: (split_of[s] != 'train', -nphotos[s], s))
    for s in order[1:]:
        add(s, 'duplicate_person'); dup_removed.append(s)

# ---------------- image checks ----------------
img = f[['global_index', 'rel_path', 'slug', 'face_detected', 'num_faces', 'det_score', 'bbox_x1', 'bbox_y1', 'bbox_x2', 'bbox_y2']].copy()
img['decode_error'] = h.decode_error.fillna('').values
img['md5'] = h.md5.values; img['phash'] = h.phash.values
ir = {r: [] for r in img.rel_path}
def iadd(rel, r):
    if r not in ir[rel]: ir[rel].append(r)
for r in img.loc[img.decode_error != '', 'rel_path']: iadd(r, 'corrupt')
for r in img.loc[~img.face_detected, 'rel_path']: iadd(r, 'no_face')
fsize = np.maximum(img.bbox_x2 - img.bbox_x1, img.bbox_y2 - img.bbox_y1)
img['face_px'] = fsize
for r in img.loc[img.face_detected & (fsize < TINY_PX), 'rel_path']: iadd(r, 'tiny_face')

B = pd.read_pickle(C + 'redet_boxes.pkl')
fi = img.set_index('rel_path')
multi = set()
for rel, g in B.groupby('rel_path'):
    m = fi.loc[rel]
    if not m.face_detected: continue
    pcx, pcy = (m.bbox_x1 + m.bbox_x2) / 2, (m.bbox_y1 + m.bbox_y2) / 2
    cx, cy = (g.x1 + g.x2) / 2, (g.y1 + g.y2) / 2
    dist = np.hypot(cx - pcx, cy - pcy)
    o = g.drop(dist.idxmin())
    if len(o) == 0: continue
    ps = m.face_px
    if ((o['size'] >= MULTI_MIN_PX) & (o['size'] / ps >= MULTI_MIN_RATIO)).any():
        multi.add(rel)
for r in multi: iadd(r, 'multiple_large_faces')

def bits(s): return np.unpackbits(np.frombuffer(bytes.fromhex(s), dtype=np.uint8))
PH = np.stack([bits(s) for s in img.phash])
# within-person near duplicates
img['ok_basic'] = img.decode_error.eq('') & img.face_detected
drop_within = set()
for s, g in img.groupby('slug'):
    ix = g.index.values
    if len(ix) < 2: continue
    order = sorted(ix, key=lambda i: (not img.ok_basic[i], -img.det_score[i] if pd.notna(img.det_score[i]) else 0, img.rel_path[i]))
    kept = []
    for i in order:
        if any((PH[i] != PH[k]).sum() <= PHASH_WITHIN for k in kept):
            drop_within.add(img.rel_path[i])
        else:
            kept.append(i)
for r in drop_within: iadd(r, 'near_duplicate_within_person')

# duplicates across people: identical bytes, or pHash<=4 with same face (cos>0.7)
cross = pd.read_pickle(C + 'cross_pairs_phash.pkl')
rel = img.rel_path.values
pairs_x = set()
md5g = img[img.md5.notna() & (img.md5 != '')].groupby('md5')
for k, g in md5g:
    if g.slug.nunique() > 1:
        ix = g.index.tolist()
        for a in range(len(ix)):
            for c in range(a + 1, len(ix)):
                if img.slug[ix[a]] != img.slug[ix[c]]:
                    pairs_x.add((min(ix[a], ix[c]), max(ix[a], ix[c])))
cx = cross[(cross.ph <= PHASH_CROSS) & (cross.cos > CROSS_MIN_COS)]
for r in cx.itertuples():
    pairs_x.add((min(r.i, r.j), max(r.i, r.j)))
# union-find over images
ip = {}
def ifind(x):
    ip.setdefault(x, x)
    while ip[x] != x:
        ip[x] = ip.get(ip[x], ip[x]); x = ip[x]
    return x
for i, j in pairs_x:
    ri, rj = ifind(i), ifind(j)
    if ri != rj: ip[rj] = ri
igroups = {}
for i in list(ip): igroups.setdefault(ifind(i), []).append(i)
person_bad = {s for s in b.slug if reasons[s]}
drop_cross = set()
for root, members in igroups.items():
    if len({img.slug[i] for i in members}) < 2: continue
    order = sorted(members, key=lambda i: (img.slug[i] in person_bad, bool(ir[img.rel_path[i]]), split_of.get(img.slug[i]) != 'train', -nphotos.get(img.slug[i], 0), img.rel_path[i]))
    owner = img.slug[order[0]]
    for i in order[1:]:
        if img.slug[i] != owner:
            drop_cross.add(img.rel_path[i])
for r in drop_cross: iadd(r, 'duplicate_across_people')

# embedding outliers within a person (>=3 detected photos)
outl = set()
n_outl_persons = 0
for s, g in img[img.face_detected].groupby('slug'):
    ix = g.index.values
    if len(ix) < 3: continue
    S = E[ix] @ E[ix].T
    np.fill_diagonal(S, np.nan)
    med = np.nanmedian(S, axis=1)
    bad = ix[med < OUTLIER_MED_COS]
    if len(bad): n_outl_persons += 1
    for i in bad: outl.add(img.rel_path[i])
for r in outl: iadd(r, 'embedding_outlier')

img['reasons'] = img.rel_path.map(lambda r: ';'.join(ir[r]))
img['keep'] = img.reasons == ''
img['person_id'] = img.slug.map(pid_of)

# ---------------- person final ----------------
clean_imgs = img[img.keep].groupby('slug').size()
b['n_clean_images'] = b.slug.map(clean_imgs).fillna(0).astype(int)
for s in b.loc[b.n_clean_images == 0, 'slug']: add(s, 'no_clean_image')
b['reasons'] = b.slug.map(lambda s: ';'.join(reasons[s]))
person_fail = b.slug.map(lambda s: any(r != 'no_clean_image' for r in reasons[s]))
b['keep_final'] = (~person_fail) & (b.n_clean_images > 0)

people_out = pd.DataFrame({
    'person_id': b.pid, 'split': b.split, 'class': b['class'].astype('Int64'),
    'keep_final': b.keep_final, 'reasons': b.reasons,
    'n_images': b.slug.map(nphoto).fillna(0).astype(int), 'n_clean_images': b.n_clean_images,
})
people_out.to_csv(C + 'clean_people.csv', index=False)
img_out = pd.DataFrame({'image_path': img.rel_path, 'person_id': img.person_id, 'keep': img.keep, 'reasons': img.reasons})
img_out.to_csv(C + 'clean_images.csv', index=False)

# removed names
b['male_any'] = b.male_by_name | b.male_by_face
rn = b.groupby('name_key').agg(name=('matched_ascii_names', 'first'), n_people=('slug', 'size'),
                               n_male_by_name=('male_by_name', 'sum'), n_male_by_face=('male_by_face', 'sum'),
                               n_removed_as_male=('male_any', 'sum')).reset_index()
rn['name_class'] = rn.name_key.map(name_class_of)
nb = dict(zip(N.a, N.name_basis))
rn['basis'] = rn.name_key.map(nb)
rn = rn[rn.n_removed_as_male > 0].sort_values(['n_removed_as_male', 'name'], ascending=[False, True])
rn['removal'] = np.where(rn.n_male_by_name > 0, 'male_name', 'male_face_only')
rn[['name', 'n_people', 'n_removed_as_male', 'n_male_by_name', 'n_male_by_face', 'removal', 'name_class', 'basis']].to_csv(C + 'removed_names.csv', index=False)
N.to_csv(C + 'name_gender_classification.csv', index=False)

stats = dict(twin_pairs_kept=len(twin_kept), dup_edges_meta=len(dup_edges), ident_edges=len(ident_edges),
             dup_removed=len(dup_removed), placeholder_md=sorted(placeholder_md), placeholder_full=sorted(placeholder_full),
             cross_pairs=len(pairs_x), cross_groups=len(igroups), outlier_persons=n_outl_persons)
json.dump(stats, open(C + 'clean_stats.json', 'w'), indent=1, default=str)
print(json.dumps(stats, default=str))
