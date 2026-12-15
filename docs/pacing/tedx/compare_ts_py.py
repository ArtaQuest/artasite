#!/usr/bin/env python3
"""compare_ts_py.py - replay identical event scripts through live_meter.py and artacast-pace-meter.ts (node) and require
bit-identical readings. Scripts hold word TIMES only (no caption text) and are saved in fixtures/."""
import csv, json, math, os, subprocess, sys
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
import pacing_common as C
from live_meter import LivePaceMeter


def script_oracle(times, dur, name):
    return {'name': name, 'delay': 0.0, 'seconds': int(dur), 'pre': [['push', t] for t in times], 'per_second': {}}


def script_cues(cues, dur, name):
    return {'name': name, 'delay': 0.0, 'seconds': int(dur), 'pre': [['phrase', n, s, e] for (s, e, n) in cues], 'per_second': {}}


def script_feed(feed, dur, delay, name):
    ps = {}
    for arr, kind, n, s, e in feed:
        sec = max(1, math.ceil(arr - 1e-12))
        if sec > dur:
            continue
        ps.setdefault(str(sec), []).append(['phrase' if kind == 'final' else 'interim', n, s, e])
    return {'name': name, 'delay': delay, 'seconds': int(dur), 'pre': [], 'per_second': ps}


def run_py(sc):
    m = LivePaceMeter(display_delay_s=sc['delay'])
    def apply(op):
        if op[0] == 'push': m.push(op[1])
        elif op[0] == 'phrase': m.push_phrase(op[1], op[2], op[3])
        else: m.set_interim(op[1], op[2], op[3])
    for op in sc['pre']: apply(op)
    out = []
    for now in range(1, sc['seconds'] + 1):
        for op in sc['per_second'].get(str(now), []): apply(op)
        r = m.tick(now)
        out.append([r['at'], r['speed_wpm'], r['accel_wpm_per_s'], r['felt_speed_wpm'], r['felt_accel_wpm_per_s']])
    return out


if __name__ == '__main__':
    rows = list(csv.DictReader(open(C.ROOT + '/talks_top10k.csv')))
    pick_auto = [r for r in rows if r['sub_kind'] == 'auto' and 600 < float(r['duration']) < 900][:2]
    pick_man = [r for r in rows if r['sub_kind'] == 'manual' and 600 < float(r['duration']) < 900][:1]
    scripts = []
    for r in pick_auto:
        times = sorted(e[1] for e in C.load_reference(r['id'], 'auto'))
        dur = float(r['duration'])
        scripts.append((r['id'], script_oracle(times, dur, 'auto per-word times (oracle), zero delay')))
        scripts.append((r['id'], script_feed(C.simulate_feed(times, C.WHISPER_RELAY), dur, 2.0, 'relay feed: finals+interims in arrival order, display delay 2 s')))
        scripts.append((r['id'], script_feed(C.simulate_feed(times, C.WEB_SPEECH), dur, 3.0, 'web-speech feed: finals+interims, display delay 3 s')))
    for r in pick_man:
        cues = [(e[1], e[2], e[3]) for e in C.load_reference(r['id'], 'manual')]
        scripts.append((r['id'], script_cues(cues, float(r['duration']), 'manual cues, zero delay')))
    total = 0; ok = True
    os.makedirs(os.path.join(HERE, 'fixtures'), exist_ok=True)
    for i, (vid, sc) in enumerate(scripts):
        sp = os.path.join(HERE, 'fixtures', f'case{i}.json')
        json.dump(sc, open(sp, 'w'))
        py = run_py(sc)
        tmp = os.path.join(HERE, 'fixtures', f'case{i}.ts_out.json')
        subprocess.run(['node', os.path.join(HERE, 'run_script.ts'), sp, tmp], check=True, capture_output=True)
        ts = json.load(open(tmp))
        os.remove(tmp)
        same = (ts == py)
        nread = sum(1 for row in py for x in row[1:] if x is not None)
        maxdiff = max((abs(a - b) for ra, rb in zip(py, ts) for a, b in zip(ra[1:], rb[1:]) if a is not None and b is not None), default=0)
        print(('IDENTICAL ' if same else 'DIFFERENT ') + f"case{i} ({sc['name']}) talk {vid}: {len(py)} ticks, {nread} readings, max abs diff {maxdiff}")
        ok &= same; total += nread
    print(f'{"ALL IDENTICAL" if ok else "MISMATCH"}: {total} readings compared')
    sys.exit(0 if ok else 1)
