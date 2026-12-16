#!/usr/bin/env python3
"""Render docs/life-path/arash-example.png for the worked example:
born 1994-02-15, lows in 2002, 2014, 2026 (degrees of freedom on 0-10 scale).

Usage:
    python3 docs/life-path/render_example.py
"""
from pathlib import Path
import math


def pchip_slopes(xs, ys):
    n = len(xs)
    h = [xs[i + 1] - xs[i] for i in range(n - 1)]
    d = [(ys[i + 1] - ys[i]) / h[i] for i in range(n - 1)]
    m = [0.0] * n
    for i in range(1, n - 1):
        if d[i - 1] * d[i] <= 0:
            m[i] = 0.0
        else:
            w1 = 2 * h[i] + h[i - 1]
            w2 = h[i] + 2 * h[i - 1]
            m[i] = (w1 + w2) / (w1 / d[i - 1] + w2 / d[i])
    d0 = ((2 * h[0] + h[1]) * d[0] - h[0] * d[1]) / (h[0] + h[1])
    if math.copysign(1.0, d0) != math.copysign(1.0, d[0]):
        d0 = 0.0
    elif math.copysign(1.0, d[0]) != math.copysign(1.0, d[1]) and abs(d0) > 3 * abs(d[0]):
        d0 = 3 * d[0]
    m[0] = d0
    dn = ((2 * h[-1] + h[-2]) * d[-1] - h[-1] * d[-2]) / (h[-1] + h[-2])
    if math.copysign(1.0, dn) != math.copysign(1.0, d[-1]):
        dn = 0.0
    elif math.copysign(1.0, d[-1]) != math.copysign(1.0, d[-2]) and abs(dn) > 3 * abs(d[-1]):
        dn = 3 * d[-1]
    m[-1] = dn
    return m


def eval_pchip(xs, ys, m, x):
    if x <= xs[0]:
        return ys[0]
    if x >= xs[-1]:
        return ys[-1]
    i = 0
    while i < len(xs) - 2 and x > xs[i + 1]:
        i += 1
    h = xs[i + 1] - xs[i]
    t = (x - xs[i]) / h
    t2 = t * t
    t3 = t2 * t
    return (
        (2 * t3 - 3 * t2 + 1) * ys[i]
        + (t3 - 2 * t2 + t) * h * m[i]
        + (-2 * t3 + 3 * t2) * ys[i + 1]
        + (t3 - t2) * h * m[i + 1]
    )


def main():
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    knots = [
        (1994.1233, 4.0, "birth", "Birth (1994.1)"),
        (1998.0617, 6.0, "high", "1998 (6)"),
        (2002.0, 2.0, "low", "2002 (Low)"),
        (2008.0, 7.0, "high", "2008 (7)"),
        (2014.0, 2.0, "low", "2014 (Low)"),
        (2020.0, 8.0, "high", "2020 (8)"),
        (2026.0, 2.0, "low", "2026 (Low)"),
    ]
    xs = [k[0] for k in knots]
    ys = [k[1] for k in knots]
    slopes = pchip_slopes(xs, ys)

    grid_x = [xs[0] + (xs[-1] - xs[0]) * i / 400 for i in range(401)]
    grid_y = [eval_pchip(xs, ys, slopes, x) for x in grid_x]

    fig, ax = plt.subplots(figsize=(9, 4.2), dpi=180)
    fig.patch.set_facecolor("#0D0D0F")
    ax.set_facecolor("#161619")
    ax.fill_between(grid_x, grid_y, 0, color="#FFA642", alpha=0.18)
    ax.plot(grid_x, grid_y, color="#FFA642", linewidth=2.6)

    for x, y, kind, label in knots:
        if kind == "low":
            ax.scatter([x], [y], s=64, color="#42A6FF", edgecolor="#0D0D0F", linewidth=1.5, zorder=5)
            ax.annotate(label, (x, y), xytext=(0, -16), textcoords="offset points", ha="center", color="#42A6FF", fontsize=9, fontweight="bold")
        elif kind == "high":
            ax.scatter([x], [y], s=54, facecolor="#161619", edgecolor="#FFA642", linewidth=2.2, zorder=5)
            ax.annotate(label, (x, y), xytext=(0, 10), textcoords="offset points", ha="center", color="#FFA642", fontsize=9, fontweight="bold")
        else:
            ax.scatter([x], [y], s=58, color="#A1A1AA", edgecolor="#0D0D0F", linewidth=1.5, zorder=5)
            ax.annotate(label, (x, y), xytext=(8, 8), textcoords="offset points", ha="left", color="#E4E4E7", fontsize=9)

    ax.set_xlim(1993.5, 2026.8)
    ax.set_ylim(0, 10)
    ax.set_xlabel("Year", color="#A1A1AA")
    ax.set_ylabel("Degrees of freedom", color="#A1A1AA")
    ax.set_title("Arash — Life Path (born 1994-02-15, lows: 2002, 2014, 2026)", color="#F4F4F5", fontsize=12, fontweight="bold", pad=12)
    ax.tick_params(colors="#A1A1AA")
    ax.grid(axis="y", color="#FFFFFF", alpha=0.08)
    for sp in ("top", "right"):
        ax.spines[sp].set_visible(False)
    for sp in ("bottom", "left"):
        ax.spines[sp].set_color("#3F3F46")

    out = Path(__file__).with_name("arash-example.png")
    fig.tight_layout()
    fig.savefig(out, facecolor=fig.get_facecolor())
    print(f"wrote {out}")


if __name__ == "__main__":
    main()
