#!/usr/bin/env python3
"""
Builds every photo the site serves, from the full-resolution originals in
assets/source/, into AVIF + WebP at the exact size each slot renders at.

Run after adding or replacing a source:

    python3 scripts/photos.py

The originals are Kay's own, at 2500-2800 px. Before them the site ran on
Instagram exports at 861 px, which is why the hero looked soft on a laptop
and the Open Graph card had to be upscaled.

Each slot names its source, its output size, and a focal point — the part of
the frame that must survive the crop, as a fraction of width and height.
Centre-cropping a photograph is how you decapitate the diver.
"""
from PIL import Image
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parent.parent
SRC = ROOT / "assets" / "source"
OUT = ROOT / "public" / "assets" / "photos"

# slot: (source, width, height, focal x, focal y[, zoom])
# zoom < 1 keeps only that share of the widest possible crop, to close in on
# the subject rather than frame the whole scene.
SLOTS = {
    # The hero is the one image people see before anything else.
    "hero":          ("angelita",  1920, 1185, 0.50, 0.50),
    # Same frame, cut much wider for the band that breaks up the page.
    "band":          ("angelita",  1720,  882, 0.52, 0.46),

    # The rope over the water is Cenote Car Wash, whatever the slot is called:
    # it serves Car Wash in the cenote guide.
    "card-casa":     ("casa",       960,  660, 0.50, 0.55),
    # A diver in a shaft of light under the roots: Discover Scuba.
    "card-discover-roots": ("discover-roots", 960, 660, 0.50, 0.50),
    "card-angelita": ("mangrove",   960,  660, 0.48, 0.50),
    "guide":         ("guide",      900, 1125, 0.50, 0.45),

    # Casa Cenote's green water — the freshwater half of Reef & Cenote.
    "card-reef":     ("casa-green",  960,  660, 0.42, 0.58),
    # A snorkeller from above, face in the water, fins up. A new name, not
    # card-snorkel: photos are cached for a year as immutable (public-htaccess),
    # so a replaced photograph has to be a new file or nobody sees it.
    "card-snorkel-top": ("snorkel",   960, 660, 0.50, 0.60),
    # A diver coming through the roots towards the camera. The Open Water card
    # used to borrow "guide", which the About section keeps.
    "card-openwater": ("open-water",  960, 660, 0.52, 0.46),
    # A diver giving a thumbs-up under a column of bubbles, Kay's pick for
    # the Advanced card (it replaced deep-stage).
    "card-advanced-ok": ("advanced",  960, 660, 0.50, 0.45),
    # The bull sharks are a product now, so the photograph moves out of the
    # gallery and onto the card that sells the dive.
    "card-sharks":   ("sharks",       960, 660, 0.52, 0.55),
    # The cenote guide: one photograph per cenote, each taken there.
    "cenote-casa-surface": ("casa-surface", 1200, 800, 0.45, 0.55),
    "cenote-angelita": ("cenote-angelita", 1200, 800, 0.56, 0.50),
    "cenote-dos-ojos": ("cenote-dos-ojos", 1200, 800, 0.50, 0.50),
    "cenote-el-pit":   ("cenote-el-pit",   1200, 800, 0.50, 0.40),
    "cenote-tak-be-luum": ("cenote-tak-be-luum", 1200, 800, 0.55, 0.55),
    "cenote-nicte-ha":    ("cenote-nicte-ha",    1200, 800, 0.50, 0.50),
    "cenote-nohoch-nah-chich": ("cenote-nohoch-nah-chich", 1200, 800, 0.50, 0.58),
    # A diver in sidemount lighting the pale rock of Dreamgate. The source
    # arrived at 1280 px, so the slot stops short of that.
    "cenote-dreamgate": ("cenote-dreamgate", 1200, 800, 0.45, 0.50),
    # Kay's latest dive at Dos Ojos, Barbie Line and Bat Cave, for the
    # cenote's own page. The sources arrived at 1280 px, so the slots stop
    # short of that rather than upscale.
    "dos-ojos-dive-1": ("dos-ojos-dive-1", 1200, 800, 0.40, 0.55),
    "dos-ojos-dive-2": ("dos-ojos-dive-2", 1200, 800, 0.50, 0.50),
    "dos-ojos-dive-3": ("dos-ojos-dive-3", 1200, 800, 0.55, 0.50),
    "dos-ojos-dive-4": ("dos-ojos-dive-4", 1200, 800, 0.55, 0.55),
    "dos-ojos-dive-5": ("dos-ojos-dive-5", 1200, 800, 0.55, 0.50),
    "dos-ojos-dive-6": ("dos-ojos-dive-6", 1200, 800, 0.45, 0.50),
    # Three more from Kay, December 2026: a diver under the shafts of light,
    # one beside a column, and two silhouettes framed by the cavern pillars.
    "dos-ojos-dive-7": ("dos-ojos-dive-7", 1200, 800, 0.48, 0.45),
    "dos-ojos-dive-8": ("dos-ojos-dive-8", 1200, 800, 0.40, 0.50),
    "dos-ojos-dive-9": ("dos-ojos-dive-9", 1200, 800, 0.50, 0.50),
    # The gallery, carrying only photographs the page has not used above.
    # Five tiles is what the grid was drawn for: one tall on the left, four
    # filling the two columns beside it.
    "gallery-1":     ("deep-descent",      880, 1180, 0.50, 0.50),  # la tuile haute
    # Shafts of daylight in Dos Ojos, from that same dive.
    "gallery-dos-ojos": ("dos-ojos-dive-1", 900, 600, 0.42, 0.50),
    "gallery-3":     ("cavern-posts",      900,  600, 0.50, 0.52),
    # The pillars of Dos Ojos with two divers between them. Square-ish: it
    # fills one column over two rows beside the wide video on a laptop, and
    # a full-width row on a phone (object-fit crops the rest).
    "gallery-dos-ojos-pillars": ("dos-ojos-dive-9", 1000, 1000, 0.55, 0.50),
    # Large, sur deux colonnes. As wide as the frame allows while the small
    # shark low on the left stays out: anchored top-right, stopping just above
    # its dorsal fin (row 840 of 1058).
    "gallery-bull-shark": ("bull-shark",  1320,  566, 1.00, 0.00, 0.968),
}


def crop_to(im: Image.Image, w: int, h: int, fx: float, fy: float,
            zoom: float = 1.0) -> Image.Image:
    """Cover-crop around a focal point, then resize. Never upscales silently."""
    target = w / h
    sw, sh = im.size
    if sw / sh > target:                      # source too wide: trim the sides
        cw, ch = int(round(sh * target)), sh
    else:                                     # too tall: trim top and bottom
        cw, ch = sw, int(round(sw / target))
    cw, ch = int(round(cw * zoom)), int(round(ch * zoom))
    left = min(max(int(round(sw * fx - cw / 2)), 0), sw - cw)
    top = min(max(int(round(sh * fy - ch / 2)), 0), sh - ch)
    box = im.crop((left, top, left + cw, top + ch))
    if cw < w:
        print(f"    ! only {cw}px of source for a {w}px slot — it will be soft")
    return box.resize((w, h), Image.LANCZOS)


def main() -> int:
    if not SRC.is_dir():
        print(f"no sources in {SRC}", file=sys.stderr)
        return 1
    OUT.mkdir(parents=True, exist_ok=True)
    total = 0
    for slot, (name, w, h, fx, fy, *zoom) in SLOTS.items():
        matches = sorted(SRC.glob(f"{name}.*"))
        if not matches:
            print(f"  MISSING source '{name}' for slot '{slot}'", file=sys.stderr)
            return 1
        im = Image.open(matches[0]).convert("RGB")
        out = crop_to(im, w, h, fx, fy, *zoom)
        # AVIF first for the browsers that take it, WebP for the rest.
        out.save(OUT / f"{slot}.avif", quality=62, speed=4)
        out.save(OUT / f"{slot}.webp", quality=80, method=6)
        a = (OUT / f"{slot}.avif").stat().st_size
        b = (OUT / f"{slot}.webp").stat().st_size
        total += a + b
        print(f"  {slot:<16} {w}x{h}  avif {a//1024:>4} KB  webp {b//1024:>4} KB   <- {matches[0].name}")
    print(f"\n  {len(SLOTS)} slots, {total//1024} KB in total")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
