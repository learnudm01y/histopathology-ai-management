#!/usr/bin/env python3
"""Export a finished V2 Diagnose run for the demo portal.

    python portal_export.py RUN_DIR OUT_DIR [--regions 12] [--region-px 384]

Reads RUN/final.json (level-0 coordinates), RUN/thumb.jpg (or overview.jpg)
and RUN/view/<tile>.jpg, and writes into OUT_DIR:

    overview.jpg   the whole slide, small (the run's thumbnail)
    heatmap.png    the heat layer, RGBA, the same pixel size as overview.jpg,
                   transparent where there is no heat
    roi-NN.jpg     the strongest regions, cut from the tile view images
    export.json    what the portal API serves: diagnosis, summary, findings,
                   overview size and scale, every region's box in level-0
                   and in overview pixels

Only the run folder is read, never the slide, so a run whose slide copy is
gone still exports. PIL and numpy only.
"""
import argparse
import json
import os
import sys

import numpy as np
from PIL import Image, ImageFilter

FINDINGS = ("grade", "grade_basis", "in_situ", "lvi")


def load(path):
    with open(path, encoding="utf-8") as f:
        return json.load(f)


def colour(v):
    """0..1 heat -> RGBA: transparent below ~0.08, blue -> cyan -> yellow -> red."""
    stops = [0.0, 0.35, 0.65, 1.0]
    cols = np.array([[40, 90, 255], [0, 210, 230], [255, 220, 0], [230, 20, 20]], dtype=np.float32)
    rgb = [np.interp(v, stops, cols[:, i]) for i in range(3)]
    alpha = np.clip((v - 0.08) / 0.5, 0.0, 1.0) * 210.0
    return np.dstack(rgb + [alpha]).astype(np.uint8)


def heat_canvas(final, tiles, ow, oh, scale):
    """Each tile's heat grid, stretched over the tile's footprint on the overview."""
    canvas = np.zeros((oh, ow), dtype=np.float32)
    for pid, grid in ((final.get("heatmap") or {}).get("tiles") or {}).items():
        t = tiles.get(pid)
        g = np.asarray(grid if grid else [], dtype=np.float32)
        if not t or g.ndim != 2 or not g.size:
            continue
        x0, y0, s = t["x"] / scale, t["y"] / scale, t["size_l0"] / scale
        ix0, iy0 = int(round(x0)), int(round(y0))
        ix1, iy1 = max(ix0 + 1, int(round(x0 + s))), max(iy0 + 1, int(round(y0 + s)))
        cx0, cy0, cx1, cy1 = max(ix0, 0), max(iy0, 0), min(ix1, ow), min(iy1, oh)
        if cx1 <= cx0 or cy1 <= cy0:
            continue
        up = Image.fromarray(np.clip(g, 0.0, 1.0), mode="F").resize((ix1 - ix0, iy1 - iy0), Image.BILINEAR)
        part = np.asarray(up, dtype=np.float32)[cy0 - iy0:cy1 - iy0, cx0 - ix0:cx1 - ix0]
        canvas[cy0:cy1, cx0:cx1] = np.maximum(canvas[cy0:cy1, cx0:cx1], part)
    hot = canvas[canvas > 0]
    if not hot.size:
        return None
    # A few extreme cells would flatten everything else: scale to the 99th percentile.
    top = float(np.percentile(hot, 99)) or float(hot.max())
    return np.clip(canvas / top, 0.0, 1.0)


def square(box, bounds, min_side):
    """A square around the box, at least min_side, kept inside bounds where it fits."""
    x1, y1, x2, y2 = box
    bx1, by1, bx2, by2 = bounds
    side = min(max(x2 - x1, y2 - y1) * 1.15, max(bx2 - bx1, by2 - by1))
    side = max(side, min(min_side, bx2 - bx1, by2 - by1))
    cx, cy = (x1 + x2) / 2, (y1 + y2) / 2
    sx = min(max(cx - side / 2, bx1), bx2 - side)
    sy = min(max(cy - side / 2, by1), by2 - side)
    return max(sx, bx1), max(sy, by1), min(sx + side, bx2), min(sy + side, by2)


def cut_from_tile(run, tile, box, px):
    """The region from its tile's view image (~1 um/px), or None."""
    if not tile or not tile.get("view"):
        return None
    path = os.path.join(run, tile["view"])
    if not os.path.isfile(path):
        return None
    tx, ty, size = float(tile["x"]), float(tile["y"]), float(tile["size_l0"])
    x1, y1, x2, y2 = square(box, (tx, ty, tx + size, ty + size), size * 0.25)
    with Image.open(path) as im:
        k = im.width / size
        crop = im.convert("RGB").crop((int((x1 - tx) * k), int((y1 - ty) * k),
                                       int(round((x2 - tx) * k)), int(round((y2 - ty) * k))))
    if crop.width < 8 or crop.height < 8:
        return None
    crop.thumbnail((px, px), Image.LANCZOS)
    return crop


def cut_from_overview(overview, box, scale, px):
    """Fallback: the region from the overview image itself."""
    ow, oh = overview.size
    x1, y1, x2, y2 = square([v / scale for v in box], (0, 0, ow, oh), 48)
    crop = overview.crop((int(x1), int(y1), int(round(x2)), int(round(y2))))
    return crop.resize((px, px), Image.LANCZOS) if crop.width and crop.height else None


def text(v):
    return v.strip() if isinstance(v, str) and v.strip() else None


def main():
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("run")
    ap.add_argument("out")
    ap.add_argument("--regions", type=int, default=12)
    ap.add_argument("--region-px", type=int, default=384)
    a = ap.parse_args()

    final = load(os.path.join(a.run, "final.json"))
    sw, sh = int(final["slide_width"]), int(final["slide_height"])
    src = next((p for p in (os.path.join(a.run, n) for n in ("thumb.jpg", "overview.jpg")) if os.path.isfile(p)), None)
    if not src:
        sys.exit("no thumbnail in the run folder")
    overview = Image.open(src).convert("RGB")
    ow, oh = overview.size
    scale = sw / ow                                         # level-0 px per overview px

    os.makedirs(a.out, exist_ok=True)
    overview.save(os.path.join(a.out, "overview.jpg"), quality=88)

    tiles = {t["id"]: t for t in final.get("tiles") or [] if "id" in t}
    heat = heat_canvas(final, tiles, ow, oh, scale)
    if heat is not None:
        Image.fromarray(colour(heat), "RGBA").filter(ImageFilter.GaussianBlur(1.2)) \
            .save(os.path.join(a.out, "heatmap.png"), optimize=True)

    regions = [g for g in final.get("regions") or [] if isinstance(g.get("box"), list) and len(g["box"]) == 4]
    regions.sort(key=lambda g: (-float(g.get("confidence") or 0), str(g.get("id"))))
    rois = []
    for g in regions:
        if len(rois) >= a.regions:
            break
        x1, x2 = sorted(float(v) for v in (g["box"][0], g["box"][2]))
        y1, y2 = sorted(float(v) for v in (g["box"][1], g["box"][3]))
        x1, y1, x2, y2 = max(0.0, x1), max(0.0, y1), min(float(sw), x2), min(float(sh), y2)
        if x2 <= x1 or y2 <= y1:
            continue
        rank = len(rois) + 1
        crop = cut_from_tile(a.run, tiles.get(g.get("patch")), (x1, y1, x2, y2), a.region_px) \
            or cut_from_overview(overview, (x1, y1, x2, y2), scale, a.region_px)
        name = f"roi-{rank:02d}.jpg"
        if crop is None:
            continue
        crop.save(os.path.join(a.out, name), quality=88)
        rois.append({
            "rank": rank,
            "id": str(g.get("id") or f"R{rank}"),
            "label": str(g.get("label") or ""),
            "score": round(float(g.get("confidence") or 0), 4),
            "note": str(g.get("note") or ""),
            "box_l0": [int(round(x1)), int(round(y1)), int(round(x2)), int(round(y2))],
            "box": [round(x1 / scale, 1), round(y1 / scale, 1), round((x2 - x1) / scale, 1), round((y2 - y1) / scale, 1)],
            "file": name,
        })

    report = final.get("report") if isinstance(final.get("report"), dict) else {}
    findings = {k: text(report.get(k)) for k in FINDINGS if text(report.get(k))}
    cov = final.get("coverage") if isinstance(final.get("coverage"), dict) else {}
    out = {
        "diagnosis": {"code": text(final.get("diagnosis_code")), "label": text(final.get("diagnosis")),
                      "confidence": float(final["confidence"]) if final.get("confidence") is not None else None},
        "summary": text(final.get("summary")),
        "findings": findings or None,
        "slide": {"width": sw, "height": sh},
        "overview": {"file": "overview.jpg", "width": ow, "height": oh, "scale": round(scale, 6)},
        "heatmap": {"file": "heatmap.png", "width": ow, "height": oh} if heat is not None else None,
        "rois": rois,
        "coverage": {"tiles": cov.get("tiles"), "tumour_tiles": cov.get("tumour_tiles")} if cov else None,
    }
    with open(os.path.join(a.out, "export.json"), "w", encoding="utf-8") as f:
        json.dump(out, f, ensure_ascii=False)
    print(json.dumps({"regions": len(rois), "heatmap": heat is not None, "overview": [ow, oh]}))


if __name__ == "__main__":
    main()
