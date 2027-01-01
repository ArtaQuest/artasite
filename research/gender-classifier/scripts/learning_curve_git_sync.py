#!/usr/bin/env python3
"""Publish learning-curve results through an isolated worktree, preserving unrelated local changes."""
import csv, fcntl, io, json, os, re, subprocess, sys, tempfile, time
from pathlib import Path
from datetime import datetime, timedelta, timezone

WORK = Path("/workspace/gender_fb")
CLEAN = WORK / "clean"
REPO = WORK / "artasite-gender"
BRANCH = "gender-classifier"
BASE = "research/gender-classifier"
PENDING = CLEAN / "lc_git_sync_pending.json"

FILES = {
    f"{BASE}/results/{name}": CLEAN / name
    for name in ["learning_curve.csv", "learning_curve.png", "learning_curve.svg",
                 "learning_curve_sources.csv", "eval_v1.json", "eval_v2.json", "eval_v3.json"]
}
FILES[f"{BASE}/STATUS.md"] = WORK / "STATUS.md"

def log(msg):
    now = datetime.now(timezone(timedelta(hours=3))).isoformat(timespec="seconds")
    print(f"[lc_driver {now}] git sync: {msg}", flush=True)

def git(repo, *args, check=True):
    p = subprocess.run(["git", "-C", str(repo), *args], capture_output=True)
    if check and p.returncode:
        raise RuntimeError(f"git {' '.join(args)} failed ({p.returncode}): " +
                           (p.stderr or p.stdout).decode(errors="replace").strip()[:1000])
    return p

def text(repo, *args, **kw):
    return git(repo, *args, **kw).stdout.decode().strip()

def blob(repo, rev, path):
    spec = f":{path}" if rev == "" else f"{rev}:{path}"
    p = git(repo, "show", spec, check=False)
    return p.stdout if p.returncode == 0 else None

def read(path):
    return path.read_bytes() if path.is_file() else None

def rows(data):
    return {(r.get("batch"), r.get("head"), r.get("model"))
            for r in csv.DictReader(io.StringIO(data.decode("utf-8")))}

def backup(path, data):
    if data is None:
        return
    d = CLEAN / "git_sync_backups"
    d.mkdir(exist_ok=True)
    import hashlib
    h = hashlib.sha256(data).hexdigest()[:12]
    out = d / f"{h}_{Path(path).name}"
    if not out.exists():
        out.write_bytes(data)

def prepare(tree):
    paths = []
    head = text(REPO, "rev-parse", "HEAD")
    for dst, src in FILES.items():
        target = tree / dst
        local = read(REPO / dst)
        original = blob(REPO, head, dst)
        data = read(src)
        remote = read(target)

        # Preserve a pending repository edit before replacing it with the generated source.
        if local is not None and local != original:
            backup(dst, local)
            if data is None:
                data = local

        # Only publish historical evaluations if the repository already tracks them.
        if re.search(r"/eval_v[123]\.json$", dst) and remote is None and original is None:
            continue
        if data is None:
            continue

        if dst.endswith(".json"):
            new = json.loads(data)
            if remote is not None and "/eval_v" in dst:
                old = json.loads(remote)
                # Keep earlier recorded models and ensembles that a later evaluation no longer lists.
                changed = False
                for key in ("models", "ensembles"):
                    if isinstance(old.get(key), dict) and isinstance(new.get(key), dict):
                        for name, value in old[key].items():
                            if name not in new[key]:
                                new[key][name] = value
                                changed = True
                if changed:
                    data = (json.dumps(new, indent=2) + "\n").encode()

        if dst.endswith("/learning_curve.csv") and remote is not None:
            missing = rows(remote) - rows(data)
            if missing:
                raise RuntimeError(f"local learning curve is missing {len(missing)} published rows; nothing removed")

        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data)
        paths.append(dst)

    # Merge only the generated learning-curve section; retain all other report content.
    rel = f"{BASE}/RESULTS.md"
    src = read(WORK / "RESULTS.md")
    if src is not None:
        pattern = r"<!-- learning-curve-start -->.*?<!-- learning-curve-end -->"
        m = re.search(pattern, src.decode(), flags=re.S)
        if m:
            target = REPO / rel
            remote = read(tree / rel)
            content = (remote if remote is not None else target.read_bytes() if target.exists() else b"# Results\n").decode()
            if re.search(pattern, content, flags=re.S):
                updated = re.sub(pattern, lambda _: m.group(0), content, flags=re.S)
            else:
                updated = content.rstrip() + "\n\n" + m.group(0) + "\n"
            (tree / rel).parent.mkdir(parents=True, exist_ok=True)
            (tree / rel).write_text(updated)
            paths.append(rel)
    return paths

def reconcile(new, captured=None):
    """Fast-forward the shared working tree only where doing so cannot lose any local edit."""
    branch = text(REPO, "branch", "--show-current")
    if branch != BRANCH:
        log(f"published, but local worktree is on {branch}; left it unchanged")
        return
    head = text(REPO, "rev-parse", "HEAD")
    if head == new:
        return
    if git(REPO, "merge-base", "--is-ancestor", head, new, check=False).returncode:
        log("published; local worktree contains other commits and was left unchanged")
        return
    changed = [p.decode() for p in git(REPO, "diff", "--name-only", "-z", head, new).stdout.split(b"\0") if p]
    conflicts = []
    captured = captured or {}
    for p in changed:
        before, after = blob(REPO, head, p), blob(REPO, new, p)
        current, staged = read(REPO / p), blob(REPO, "", p)
        known = (before, after)
        if p in captured:
            known = known + (captured[p][0],)
        if current not in known or staged != before:
            conflicts.append(p)
    if conflicts:
        log("published; local fast-forward deferred because these files have other edits: " + ", ".join(conflicts))
        return

    # Restore only files whose content is already preserved and published.
    for p in changed:
        before, after = blob(REPO, head, p), blob(REPO, new, p)
        current, staged = read(REPO / p), blob(REPO, "", p)
        if current == before and staged == before:
            continue
        backup(p, current)
        if before is not None:
            git(REPO, "restore", f"--source={head}", "--staged", "--worktree", "--", p)
        else:
            git(REPO, "rm", "--cached", "--ignore-unmatch", "-q", "--", p)
            if (REPO / p).exists():
                (REPO / p).unlink()
    git(REPO, "merge", "--ff-only", new)

def sync(ver):
    if not REPO.is_dir():
        return True
    with open(CLEAN / "lc_git_sync.lock", "a+") as lock:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX)
        PENDING.write_text(json.dumps({"version": ver}))
        error = None
        for attempt in range(1, 4):
            tree = None
            try:
                git(REPO, "fetch", "origin", BRANCH)
                remote = text(REPO, "rev-parse", "FETCH_HEAD")
                tree = Path(tempfile.mkdtemp(prefix="lc-git-sync-"))
                tree.rmdir()
                git(REPO, "worktree", "add", "--detach", str(tree), remote)
                captured = {}
                local_head = text(REPO, "rev-parse", "HEAD")
                for path in list(FILES) + [f"{BASE}/RESULTS.md"]:
                    current = read(REPO / path)
                    staged = blob(REPO, "", path)
                    # Known unstaged result edits are backed up by prepare() or preserved below.
                    if staged == blob(REPO, local_head, path):
                        if path == f"{BASE}/RESULTS.md" and current != blob(REPO, local_head, path):
                            continue
                        if current is not None and current != blob(REPO, local_head, path):
                            backup(path, current)
                        captured[path] = (current,)
                paths = prepare(tree)
                if paths:
                    git(tree, "add", "--", *paths)
                diff = git(tree, "diff", "--cached", "--quiet", check=False)
                if diff.returncode not in (0, 1):
                    raise RuntimeError("could not inspect staged changes")
                if diff.returncode == 1:
                    git(tree, "-c", "user.name=ArtaCEO", "-c",
                        "user.email=15813444+ArtaCEO@users.noreply.github.com",
                        "commit", "-m", f"gender-classifier: learning curve batch {ver}", "--", *paths)
                    git(tree, "push", "origin", f"HEAD:refs/heads/{BRANCH}")
                new = text(tree, "rev-parse", "HEAD")
                try:
                    reconcile(new, captured)
                except Exception as e:
                    log(f"published {new[:8]}, but local worktree update needs attention: {e}")
                log(f"published {new}")
                if PENDING.exists():
                    PENDING.unlink()
                return True
            except Exception as e:
                error = e
                log(f"attempt {attempt}/3 failed: {e}")
            finally:
                if tree is not None:
                    # This temporary worktree contains only copies made by this sync process.
                    git(REPO, "worktree", "remove", "--force", str(tree), check=False)
            if attempt < 3:
                time.sleep(3 * attempt)
        log(f"still pending; will retry on a later driver loop: {error}")
        return False

if __name__ == "__main__":
    if len(sys.argv) > 1 and sys.argv[1] == "--retry":
        if not PENDING.exists():
            sys.exit(0)
        version = json.loads(PENDING.read_text())["version"]
    else:
        version = sys.argv[1] if len(sys.argv) > 1 else "pending"
    sys.exit(0 if sync(version) else 1)
