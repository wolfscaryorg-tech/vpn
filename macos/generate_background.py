#!/usr/bin/env python3
"""Generate the AllCraft VPN macOS DMG installer background.

Window design: 660 x 400 points. The app icon sits at (165, 205) and the
Applications drop-link at (495, 205) in create-dmg coordinates (see
make-dmg.sh) -- the arrow and labels below are placed to match, and the
icon areas are left clear because Finder draws the real icons on top.

Outputs (next to this script by default):
  background.png     660 x 400   (@1x)
  background@2x.png  1320 x 800  (@2x, used by create-dmg on Retina)

With --preview it also writes installer-preview.png (1320 x 800) with mock
app / Applications icons drawn in, showing how the finished installer
window will look. The preview is for humans only -- never use it as the
DMG background, or the icons would appear twice.

Requires Pillow:  python3 -m pip install Pillow
"""
import argparse
import math
import os
import sys

try:
    from PIL import Image, ImageDraw, ImageFilter, ImageFont
except ImportError:
    sys.exit("Pillow is required:  python3 -m pip install Pillow")

W, H = 660, 400
APP_X, APPS_X, ICON_Y = 165, 495, 205

BG_TOP = (23, 24, 28)       # #17181c (site background)
BG_BOTTOM = (11, 12, 15)    # #0b0c0f
ORANGE = (255, 146, 43)     # #ff922b (site accent)
ORANGE_LIGHT = (255, 178, 92)  # #ffb25c
WHITE = (245, 245, 246)
GREY = (164, 166, 173)

FONT_CANDIDATES_BOLD = [
    "/System/Library/Fonts/SFNS.ttf",
    "/System/Library/Fonts/Helvetica.ttc",
    "/Library/Fonts/Arial Bold.ttf",
    "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf",
]
FONT_CANDIDATES = [
    "/System/Library/Fonts/SFNS.ttf",
    "/System/Library/Fonts/Helvetica.ttc",
    "/Library/Fonts/Arial.ttf",
    "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
]


def font(size, bold=False):
    for path in FONT_CANDIDATES_BOLD if bold else FONT_CANDIDATES:
        if os.path.exists(path):
            try:
                return ImageFont.truetype(path, size)
            except Exception:
                continue
    return ImageFont.load_default()


def shield_points(cx, cy, w, h):
    """Shield outline points (matches vpn/icon.svg shape)."""
    pts = []
    # top-left -> top peak -> top-right -> down the sides, curving to bottom point
    pts.append((cx - w / 2, cy - h * 0.28))
    pts.append((cx, cy - h / 2))
    pts.append((cx + w / 2, cy - h * 0.28))
    pts.append((cx + w / 2, cy + h * 0.05))
    for t in [i / 20 for i in range(1, 21)]:
        # quadratic curve from right side to bottom point
        x0, y0 = cx + w / 2, cy + h * 0.05
        x1, y1 = cx + w / 2, cy + h * 0.38
        x2, y2 = cx, cy + h / 2
        x = (1 - t) ** 2 * x0 + 2 * (1 - t) * t * x1 + t ** 2 * x2
        y = (1 - t) ** 2 * y0 + 2 * (1 - t) * t * y1 + t ** 2 * y2
        pts.append((x, y))
    for t in [i / 20 for i in range(1, 21)]:
        x0, y0 = cx, cy + h / 2
        x1, y1 = cx - w / 2, cy + h * 0.38
        x2, y2 = cx - w / 2, cy + h * 0.05
        x = (1 - t) ** 2 * x0 + 2 * (1 - t) * t * x1 + t ** 2 * x2
        y = (1 - t) ** 2 * y0 + 2 * (1 - t) * t * y1 + t ** 2 * y2
        pts.append((x, y))
    return pts


def draw_logo(draw, cx, cy, size, s):
    """Orange shield + check, like the site logo, on a dark rounded tile."""
    tile = size
    draw.rounded_rectangle(
        [cx - tile / 2, cy - tile / 2, cx + tile / 2, cy + tile / 2],
        radius=tile * 0.22, fill=(32, 33, 38), outline=(69, 70, 76), width=max(1, int(1.5 * s)),
    )
    pts = shield_points(cx, cy, tile * 0.58, tile * 0.66)
    draw.line(pts + [pts[0]], fill=ORANGE, width=max(2, int(4.5 * s)), joint="curve")
    # check mark
    draw.line(
        [(cx - tile * 0.14, cy + tile * 0.01),
         (cx - tile * 0.04, cy + tile * 0.11),
         (cx + tile * 0.16, cy - tile * 0.13)],
        fill=ORANGE_LIGHT, width=max(2, int(4.5 * s)), joint="curve",
    )


def render(scale=2, preview=False):
    s = scale
    img = Image.new("RGB", (W * s, H * s), BG_BOTTOM)
    d = ImageDraw.Draw(img, "RGBA")

    # vertical gradient
    for y in range(H * s):
        t = y / (H * s)
        d.line([(0, y), (W * s, y)], fill=tuple(
            int(BG_TOP[i] + (BG_BOTTOM[i] - BG_TOP[i]) * t) for i in range(3)))

    # soft orange glow behind the title
    glow = Image.new("RGBA", (W * s, H * s), (0, 0, 0, 0))
    gd = ImageDraw.Draw(glow)
    gd.ellipse([(W / 2 - 230) * s, -190 * s, (W / 2 + 230) * s, 150 * s],
               fill=ORANGE + (46,))
    img = Image.alpha_composite(img.convert("RGBA"), glow.filter(ImageFilter.GaussianBlur(60 * s)))
    d = ImageDraw.Draw(img, "RGBA")

    # thin orange rule at the very top
    d.rectangle([0, 0, W * s, 3 * s], fill=ORANGE)

    # logo + title
    draw_logo(d, 196 * s, 62 * s, 54 * s, s)
    d.text((234 * s, 62 * s), "AllCraft VPN", font=font(34 * s, bold=True),
           fill=WHITE, anchor="lm")
    d.text((W / 2 * s, 112 * s), "Drag AllCraft VPN to Applications",
           font=font(19 * s, bold=True), fill=ORANGE_LIGHT, anchor="mm")

    # dashed guide circles where Finder will draw the icons
    for cx in (APP_X, APPS_X):
        r = 62
        for a in range(0, 360, 6):
            if (a // 6) % 2 == 0:
                x1 = cx + r * math.cos(math.radians(a))
                y1 = ICON_Y + r * math.sin(math.radians(a))
                x2 = cx + r * math.cos(math.radians(a + 4))
                y2 = ICON_Y + r * math.sin(math.radians(a + 4))
                d.line([(x1 * s, y1 * s), (x2 * s, y2 * s)],
                       fill=(120, 122, 130, 160), width=max(1, int(1.5 * s)))

    # arrow between the icons
    ay = ICON_Y * s
    d.line([(252 * s, ay), (398 * s, ay)], fill=ORANGE, width=5 * s)
    d.polygon([(398 * s, ay - 13 * s), (398 * s, ay + 13 * s), (424 * s, ay)],
              fill=ORANGE)

    # No labels in the real background: Finder draws the icon names itself.
    # The preview draws them to show where they will appear.
    if preview:
        d.text((APP_X * s, (ICON_Y + 72) * s), "AllCraft VPN",
               font=font(14 * s, bold=True), fill=WHITE, anchor="mm")
        d.text((APPS_X * s, (ICON_Y + 72) * s), "Applications",
               font=font(14 * s, bold=True), fill=WHITE, anchor="mm")

    # footer
    d.text((W / 2 * s, 362 * s), "Fast, private internet  •  allcraftstudio.com",
           font=font(13 * s), fill=GREY, anchor="mm")

    if preview:
        # mock app icon (what Finder draws) + mock Applications folder
        draw_logo(d, APP_X * s, ICON_Y * s, 100 * s, s)
        fx, fy = APPS_X * s, ICON_Y * s
        d.rounded_rectangle([fx - 52 * s, fy - 34 * s, fx - 8 * s, fy - 22 * s],
                            radius=6 * s, fill=(86, 156, 214))
        d.rounded_rectangle([fx - 56 * s, fy - 26 * s, fx + 56 * s, fy + 42 * s],
                            radius=8 * s, fill=(110, 178, 232))
        d.rounded_rectangle([fx - 56 * s, fy - 26 * s, fx + 56 * s, fy - 8 * s],
                            radius=8 * s, fill=(140, 198, 242))

    return img.convert("RGB")


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("--out-dir", default=os.path.dirname(os.path.abspath(__file__)))
    ap.add_argument("--preview", action="store_true",
                    help="also write installer-preview.png with mock icons")
    args = ap.parse_args()
    os.makedirs(args.out_dir, exist_ok=True)

    render(scale=1).save(os.path.join(args.out_dir, "background.png"))
    render(scale=2).save(os.path.join(args.out_dir, "background@2x.png"))
    print("wrote background.png (660x400) and background@2x.png (1320x800)")
    if args.preview:
        render(scale=2, preview=True).save(
            os.path.join(args.out_dir, "installer-preview.png"))
        print("wrote installer-preview.png (1320x800, mock icons, not for the DMG)")


if __name__ == "__main__":
    main()
