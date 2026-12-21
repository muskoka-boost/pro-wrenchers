"""Remove the 'Opening soon' banner from the middle bay door.

Clone the same rows from the identical right-hand door (panels aligned by
correlation) across the FULL door width, so the vertical seams sit in the flat
strips beside the panel columns and the horizontal seams sit in flat bands
between panel rows. Brightness/colour is matched with a least-squares PLANE
(a + b*x + c*y per channel) fitted to clean pixels around the banner -- smooth
and stable, no blotches. Banner measured from pixels: x 1377-1666, y 1535-1693.
Writes shop-clean.jpg next to shop-real.jpg.
"""
import numpy as np
from PIL import Image, ImageFilter, ImageDraw
from pathlib import Path

S = Path('C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/pw-stock')
im = Image.open(S / 'shop-real.jpg').convert('RGB')
A = np.asarray(im).astype(np.float32)
G = A.mean(axis=2)

BANNER = (1377, 1535, 1666, 1693)
PATCH = (1252, 1529, 1754, 1726)      # left/right: flat strips by the frame; top: flat band; bottom: flat band below groove

def rows(x0, x1, dy=0):
    return np.vstack([G[1440 + dy:1520 + dy, x0:x1], G[1730 + dy:1800 + dy, x0:x1]])
def z(a): return (a - a.mean()) / (a.std() + 1e-6)
tpl = z(rows(PATCH[0], PATCH[2]))
cands = [((z(rows(PATCH[0] + dx, PATCH[2] + dx, dy)) * tpl).mean(), dx, dy)
         for dx in range(690, 800) for dy in range(-8, 9)]
score, dx, dy = max(cands)
print(f'alignment score {score:.3f}  dx {dx}  dy {dy}')

l, t, r, b = PATCH
src = A[t + dy:b + dy, l + dx:r + dx].copy()
dst = A[t:b, l:r]
h, w = dst.shape[:2]
yy, xx = np.mgrid[0:h, 0:w].astype(np.float32)
valid = np.ones((h, w), bool)
m = 10
valid[max(0, BANNER[1] - t - m):BANNER[3] - t + m, BANNER[0] - l - m:BANNER[2] - l + m] = False
X = np.stack([np.ones(valid.sum()), xx[valid] / w, yy[valid] / h], 1)
for c in range(3):
    diff = (dst[..., c] - src[..., c])[valid]
    keep = np.abs(diff - np.median(diff)) < 25          # ignore groove misregistration outliers
    coef, *_ = np.linalg.lstsq(X[keep], diff[keep], rcond=None)
    src[..., c] += coef[0] + coef[1] * xx / w + coef[2] * yy / h
    print('channel', c, 'plane', np.round(coef, 2))
patch = Image.fromarray(np.clip(src, 0, 255).astype(np.uint8))

F = 3
mask = Image.new('L', patch.size, 0)
ImageDraw.Draw(mask).rectangle([F, F, patch.width - 1 - F, patch.height - 1 - F], fill=255)
mask = mask.filter(ImageFilter.GaussianBlur(1.6))
out = im.copy()
out.paste(patch, (l, t), mask)
out.save(S / 'shop-clean.jpg', quality=95)

zbox = (1180, 1380, 1830, 1900)
a, c2 = im.crop(zbox), out.crop(zbox)
sheet = Image.new('RGB', (a.width * 2 + 20, a.height), 'white')
sheet.paste(a, (0, 0)); sheet.paste(c2, (a.width + 20, 0))
sheet.save(S / 'banner-before-after.png')
zz = out.crop((1230, 1480, 1780, 1760)); zz = zz.resize((zz.width * 3, zz.height * 3), Image.LANCZOS); zz.save(S / 'clean-zoom.png')
print('saved', S / 'shop-clean.jpg')
