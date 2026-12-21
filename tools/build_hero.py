"""Build hero (real shop photo, extended sky) + stock crops for Pro Wrenchers.

Hero master: full real photo from the top of the sky down to just below the
ground line (0%..67% of source height), with the sky extended upward to an
overall 3:5 (0.6) portrait aspect. Because every hero box is wider than 0.6,
`object-fit:cover; object-position:50% 100%` only ever trims sky; the whole
building (2%..98% wide, 27%..64% high in the source) is always in frame.
"""
from pathlib import Path
from PIL import Image, ImageOps, ImageFilter

S = Path('C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/pw-stock')
D = Path('C:/Users/Milkshake/Projects/pro-wrenchers/assets/img')

shop = ImageOps.exif_transpose(Image.open(S / 'shop-clean.jpg')).convert('RGB')
W, H = shop.size                       # 4032 x 3024
BOTTOM = 0.67                          # ground line is ~0.64
band = shop.crop((0, 0, W, int(H * BOTTOM)))
ASPECT = 0.6
total_h = int(W / ASPECT)
ext_h = total_h - band.height

# Sky extension: stretch the top 6% of real sky upward, blurred, then feather the seam.
top = shop.crop((0, 0, W, int(H * 0.06)))
ext = top.resize((W, ext_h + 220), Image.BICUBIC).filter(ImageFilter.GaussianBlur(40))
master = Image.new('RGB', (W, total_h))
master.paste(ext, (0, 0))
master.paste(band, (0, ext_h))
FEATHER = 220
blend = ext.crop((0, ext_h, W, ext_h + FEATHER))
grad = Image.linear_gradient('L').resize((W, FEATHER))      # 0 top -> 255 bottom
master.paste(blend, (0, ext_h), ImageOps.invert(grad))      # sky over photo, fading out

for w, q in ((2000, 74), (1300, 74), (800, 72)):
    master.resize((w, round(w / ASPECT)), Image.LANCZOS).save(D / f'hero-shop-{w}.webp', quality=q, method=6)

print('heights as fraction of image WIDTH, measured up from bottom edge:')
for name, y in (('roof peak', 0.27), ('left eave', 0.34), ('sign top', 0.35), ('door tops', 0.44)):
    print(f'  {name}: {(BOTTOM - y) * H / W:.4f}')

# Approach photo: stock #5 (Artem Podrez, Pexels 8985601) 4:3 centred on mechanic
u = Image.open(S / 'big-5.jpg').convert('RGB'); uw, uh = u.size
cw = int(uh * 4 / 3); cx = int(uw * 0.60); x0 = max(0, min(uw - cw, cx - cw // 2))
c = u.crop((x0, 0, x0 + cw, uh))
c.resize((1200, 900), Image.LANCZOS).save(D / 'undercarriage.webp', quality=78)
c.resize((700, 525), Image.LANCZOS).save(D / 'undercarriage-sm.webp', quality=76)

for f in sorted(D.glob('hero-shop*.webp')):
    print(f.name, Image.open(f).size, round(f.stat().st_size / 1024), 'KB')
