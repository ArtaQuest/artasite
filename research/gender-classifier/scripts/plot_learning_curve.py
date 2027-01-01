#!/usr/bin/env python3
"""Generate learning_curve.svg and learning_curve.png from /workspace/gender_fb/clean/learning_curve.csv."""
import os
import pandas as pd

LC_CSV = "/workspace/gender_fb/clean/learning_curve.csv"
OUT_SVG = "/workspace/gender_fb/clean/learning_curve.svg"
OUT_PNG = "/workspace/gender_fb/clean/learning_curve.png"
COLORS = ["#2563eb", "#dc2626", "#16a34a", "#9333ea", "#ea580c", "#0891b2", "#4b5563"]

def build_svg(df: pd.DataFrame) -> str:
    heads = sorted(df["head"].unique().tolist())
    pw, ph = 640, 420
    W = pw * len(heads)
    H = ph
    parts = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{H}" viewBox="0 0 {W} {H}" style="background:#ffffff;font-family:system-ui,-apple-system,sans-serif">']
    ml, mr, mt, mb = 72, 24, 52, 60
    cw, ch = pw - ml - mr, ph - mt - mb
    for hi, head in enumerate(heads):
        ox = hi * pw
        sub = df[df["head"] == head].sort_values("n_train_people")
        xs = sub["n_train_people"].to_numpy(dtype=float)
        ys = sub["accuracy"].to_numpy(dtype=float) * 100.0
        los = sub["acc_ci_lo"].to_numpy(dtype=float) * 100.0
        his = sub["acc_ci_hi"].to_numpy(dtype=float) * 100.0
        xmin = max(0.0, float(xs.min()) * 0.85)
        xmax = max(xmin + 1000.0, float(xs.max()) * 1.15)
        ymin = max(0.0, min(90.0, float(los.min()) - 2.0))
        ymax = 100.2
        def sx(v): return ox + ml + (v - xmin) / max(1e-9, xmax - xmin) * cw
        def sy(v): return mt + ch - (v - ymin) / max(1e-9, ymax - ymin) * ch
        n_test = int(sub.iloc[-1]["n_test_people"])
        parts.append(f'<text x="{ox + pw/2:.1f}" y="28" text-anchor="middle" font-size="15" font-weight="600" fill="#111827">Learning Curve: {head} (frozen test n={n_test})</text>')
        # Grid & axes
        for k in range(5):
            yv = ymin + (ymax - ymin) * k / 4.0
            py = sy(yv)
            parts.append(f'<line x1="{ox+ml}" y1="{py:.1f}" x2="{ox+ml+cw}" y2="{py:.1f}" stroke="#e5e7eb" stroke-width="1"/>')
            parts.append(f'<text x="{ox+ml-8}" y="{py+4:.1f}" text-anchor="end" font-size="11" fill="#4b5563">{yv:.1f}%</text>')
        for k in range(5):
            xv = xmin + (xmax - xmin) * k / 4.0
            px = sx(xv)
            parts.append(f'<line x1="{px:.1f}" y1="{mt}" x2="{px:.1f}" y2="{mt+ch}" stroke="#f3f4f6" stroke-width="1"/>')
            parts.append(f'<text x="{px:.1f}" y="{mt+ch+18}" text-anchor="middle" font-size="11" fill="#4b5563">{int(xv):,}</text>')
        parts.append(f'<rect x="{ox+ml}" y="{mt}" width="{cw}" height="{ch}" fill="none" stroke="#9ca3af" stroke-width="1"/>')
        parts.append(f'<text x="{ox+ml+cw/2:.1f}" y="{ph-16}" text-anchor="middle" font-size="12" fill="#374151">Train people (n)</text>')
        models = sorted(sub["model"].unique().tolist())
        for mi, model in enumerate(models):
            col = COLORS[mi % len(COLORS)]
            grp = sub[sub["model"] == model].sort_values("n_train_people")
            pts = [(sx(float(r.n_train_people)), sy(float(r.accuracy)*100.0), sy(float(r.acc_ci_lo)*100.0), sy(float(r.acc_ci_hi)*100.0)) for r in grp.itertuples()]
            if len(pts) >= 2:
                poly = " ".join(f"{p[0]:.1f},{p[3]:.1f}" for p in pts) + " " + " ".join(f"{p[0]:.1f},{p[2]:.1f}" for p in reversed(pts))
                parts.append(f'<polygon points="{poly}" fill="{col}" fill-opacity="0.14"/>')
                line = " ".join(f"{p[0]:.1f},{p[1]:.1f}" for p in pts)
                parts.append(f'<polyline points="{line}" fill="none" stroke="{col}" stroke-width="2.2"/>')
            for px, py, plo, phi in pts:
                parts.append(f'<line x1="{px:.1f}" y1="{plo:.1f}" x2="{px:.1f}" y2="{phi:.1f}" stroke="{col}" stroke-width="1.6"/>')
                parts.append(f'<circle cx="{px:.1f}" cy="{py:.1f}" r="4.2" fill="{col}"/>')
            # Legend
            ly = mt + 18 + mi * 18
            lx = ox + ml + 14
            short_m = model if len(model) <= 38 else model[:35] + "..."
            last_acc = float(grp.iloc[-1]["accuracy"]) * 100.0
            parts.append(f'<rect x="{lx}" y="{ly-9}" width="10" height="10" fill="{col}"/>')
            parts.append(f'<text x="{lx+15}" y="{ly}" font-size="11" fill="#1f2937">{short_m} ({last_acc:.2f}%)</text>')
    parts.append("</svg>")
    return "\n".join(parts)

def render_png_pil(df: pd.DataFrame):
    try:
        from PIL import Image, ImageDraw
    except Exception:
        return
    heads = sorted(df["head"].unique().tolist())
    pw, ph = 640, 420
    img = Image.new("RGB", (pw * len(heads), ph), (255, 255, 255))
    draw = ImageDraw.Draw(img)
    ml, mr, mt, mb = 72, 24, 52, 60
    cw, ch = pw - ml - mr, ph - mt - mb
    rgb = [(37,99,235),(220,38,38),(22,163,74),(147,51,234),(234,88,12),(8,145,178),(75,85,99)]
    for hi, head in enumerate(heads):
        ox = hi * pw
        sub = df[df["head"] == head].sort_values("n_train_people")
        xs = sub["n_train_people"].to_numpy(dtype=float)
        los = sub["acc_ci_lo"].to_numpy(dtype=float) * 100.0
        xmin = max(0.0, float(xs.min()) * 0.85)
        xmax = max(xmin + 1000.0, float(xs.max()) * 1.15)
        ymin = max(0.0, min(90.0, float(los.min()) - 2.0))
        ymax = 100.2
        def sx(v): return int(round(ox + ml + (v - xmin) / max(1e-9, xmax - xmin) * cw))
        def sy(v): return int(round(mt + ch - (v - ymin) / max(1e-9, ymax - ymin) * ch))
        n_test = int(sub.iloc[-1]["n_test_people"])
        draw.text((ox + ml + 40, 18), f"Learning Curve: {head} (frozen test n={n_test})", fill=(17,24,39))
        draw.rectangle([ox+ml, mt, ox+ml+cw, mt+ch], outline=(156,163,175))
        for k in range(5):
            yv = ymin + (ymax - ymin) * k / 4.0
            py = sy(yv)
            draw.line([(ox+ml, py), (ox+ml+cw, py)], fill=(229,231,235))
            draw.text((ox+16, py-6), f"{yv:.1f}%", fill=(75,85,99))
        models = sorted(sub["model"].unique().tolist())
        for mi, model in enumerate(models):
            col = rgb[mi % len(rgb)]
            grp = sub[sub["model"] == model].sort_values("n_train_people")
            pts = [(sx(float(r.n_train_people)), sy(float(r.accuracy)*100.0), sy(float(r.acc_ci_lo)*100.0), sy(float(r.acc_ci_hi)*100.0)) for r in grp.itertuples()]
            if len(pts) >= 2:
                draw.line([(p[0], p[1]) for p in pts], fill=col, width=2)
            for px, py, plo, phi in pts:
                draw.line([(px, plo), (px, phi)], fill=col, width=2)
                draw.ellipse([px-4, py-4, px+4, py+4], fill=col)
            ly = mt + 14 + mi * 16
            draw.rectangle([ox+ml+12, ly, ox+ml+22, ly+10], fill=col)
            last_acc = float(grp.iloc[-1]["accuracy"]) * 100.0
            draw.text((ox+ml+28, ly-1), f"{model[:36]} ({last_acc:.2f}%)", fill=(31,41,55))
    img.save(OUT_PNG)

def main():
    if not os.path.exists(LC_CSV):
        return
    df = pd.read_csv(LC_CSV)
    if df.empty:
        return
    svg = build_svg(df)
    with open(OUT_SVG, "w", encoding="utf-8") as f:
        f.write(svg)
    render_png_pil(df)
    print(f"Saved {OUT_SVG} and {OUT_PNG} ({len(df)} rows)")

if __name__ == "__main__":
    main()
