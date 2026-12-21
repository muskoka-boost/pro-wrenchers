"""Build hero (real shop photo) + stock crops for Pro Wrenchers."""
from pathlib import Path
from PIL import Image, ImageOps, ImageFilter

S = Path('C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/pw-stock')
D = Path('C:/Users/Milkshake/Projects/pro-wrenchers/assets/img')
shop = ImageOps.exif_transpose(Image.open(S / 'shop-real.jpg')).convert('RGB')
W, H = shop.size  # 4032x3024

# Desktop hero: 16:9 crop, sky + whole building + a little lot (0%..75%)
desk = shop.crop((0, 0, W, int(W * 9 / 16)))
for w, suf, q in ((2000, '', 78), (1200, '-md', 76)):
    desk.resize((w, round(w * 9 / 16)), Image.LANCZOS).save(D / f'hero-shop{suf}.webp', quality=q)

# Phone hero: whole building at bottom, sky extended upward (900x1500)
PW, PH = 900, 1500
band = shop.crop((0, int(H * 0.20), W, int(H * 0.74)))           # sky edge + building + lot
band = band.resize((PW, round(band.height * PW / W)), Image.LANCZOS)
sky = shop.crop((0, 0, W, int(H * 0.20)))                         # smooth sky gradient
sky = sky.resize((PW, PH - band.height + 40), Image.BICUBIC).filter(ImageFilter.GaussianBlur(6))
phone = Image.new('RGB', (PW, PH))
phone.paste(sky, (0, 0))
# feather the seam over 40px
mask = Image.linear_gradient('L').resize((PW, 40))
top_of_band = PH - band.height
phone.paste(band, (0, top_of_band))
seam = band.crop((0, 0, PW, 40))
phone.paste(sky.crop((0, top_of_band, PW, top_of_band + 40)), (0, top_of_band), ImageOps.invert(mask))
phone.save(D / 'hero-shop-sm.webp', quality=78)

# Approach photo: stock #5 (Artem Podrez, Pexels 8985601) 4:3 centred on mechanic
u = Image.open(S / 'big-5.jpg').convert('RGB'); uw, uh = u.size
cw = int(uh * 4 / 3); cx = int(uw * 0.60); x0 = max(0, min(uw - cw, cx - cw // 2))
c = u.crop((x0, 0, x0 + cw, uh))
c.resize((1200, 900), Image.LANCZOS).save(D / 'undercarriage.webp', quality=78)
c.resize((700, 525), Image.LANCZOS).save(D / 'undercarriage-sm.webp', quality=76)

for f in sorted(D.glob('*.webp')):
    print(f.name, Image.open(f).size, round(f.stat().st_size / 1024), 'KB')
