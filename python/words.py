#!/usr/bin/env python3
"""Word boxes of ONE page, as fractions of the page size (0-1), used to highlight search words.

  python words.py --file /path/doc.pdf --page 3 [--dpi 200] [--lang eng+swa]

Prints one JSON object: {"words": [{"t": "word", "x": 0.1, "y": 0.2, "w": 0.05, "h": 0.01}, ...]}
Uses the PDF text layer when the page has one (exact and instant), otherwise Tesseract.
"""
import argparse
import json
import sys

import pytesseract
from PIL import ImageOps

from common import Source, fitz, require_tesseract, resolve_lang


def clamp(v):
    return max(0.0, min(1.0, v))


def from_text_layer(src, i):
    page = src.doc.load_page(i)
    rect = page.rect
    if rect.width <= 0 or rect.height <= 0:
        return []
    out = []
    for w in page.get_text("words"):
        x0, y0, x1, y1, t = w[0], w[1], w[2], w[3], str(w[4])
        if not t.strip():
            continue
        r = fitz.Rect(x0, y0, x1, y1) * page.rotation_matrix   # handle rotated pages
        out.append({
            "t": t,
            "x": round(clamp((r.x0 - rect.x0) / rect.width), 5),
            "y": round(clamp((r.y0 - rect.y0) / rect.height), 5),
            "w": round(clamp((r.x1 - r.x0) / rect.width), 5),
            "h": round(clamp((r.y1 - r.y0) / rect.height), 5),
        })
    return out


def from_tesseract(src, i, dpi, lang):
    img = src.image(i, dpi, gray=True)
    img = ImageOps.autocontrast(img, cutoff=1)
    W, H = img.size
    d = pytesseract.image_to_data(img, lang=lang, config="--psm 3", output_type=pytesseract.Output.DICT)
    out = []
    for k, t in enumerate(d["text"]):
        if not t.strip():
            continue
        try:
            if float(d["conf"][k]) < 0:
                continue
        except (TypeError, ValueError):
            pass
        out.append({
            "t": t,
            "x": round(clamp(d["left"][k] / W), 5),
            "y": round(clamp(d["top"][k] / H), 5),
            "w": round(clamp(d["width"][k] / W), 5),
            "h": round(clamp(d["height"][k] / H), 5),
        })
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--file", required=True)
    ap.add_argument("--page", type=int, required=True)
    ap.add_argument("--dpi", type=int, default=200)
    ap.add_argument("--lang", default="eng+swa")
    a = ap.parse_args()

    src = Source(a.file)
    try:
        i = a.page - 1
        if i < 0 or i >= src.count:
            raise ValueError("page out of range")
        words = []
        if not src.is_image and len(src.text(i).strip()) >= 40:
            words = from_text_layer(src, i)
        if not words:
            require_tesseract()
            words = from_tesseract(src, i, a.dpi, resolve_lang(a.lang))
        print(json.dumps({"words": words}))
    finally:
        src.close()


if __name__ == "__main__":
    try:
        main()
    except Exception as e:
        print(str(e), file=sys.stderr)
        sys.exit(1)
