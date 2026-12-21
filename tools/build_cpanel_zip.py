"""Build the cPanel upload zip: Unix permissions 644 files / 755 dirs, production tweaks.
Usage: python tools/build_cpanel_zip.py [out.zip]
"""
import re, secrets, subprocess, sys, time, zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT = Path(sys.argv[1]) if len(sys.argv) > 1 else Path.home() / 'Desktop' / 'pro-wrenchers-cpanel.zip'
SKIP = ('tools/', 'README.md', 'PRODUCT.md', '.nojekyll', '.gitignore')

files = subprocess.run(['git', 'ls-files'], cwd=ROOT, capture_output=True, text=True, check=True).stdout.split()
content = {}
for f in files:
    if f.startswith(SKIP):
        continue
    data = (ROOT / f).read_bytes()
    if f == 'index.html':
        s = data.decode('utf-8')
        s = s.replace('<meta name="robots" content="noindex,nofollow">', '')
        s = s.replace('https://muskoka-boost.github.io/pro-wrenchers/assets/img/logo.webp', 'https://prowrenchers.ca/assets/img/logo.webp')
        s = s.replace('<meta property="og:type" content="website">', '<meta property="og:type" content="website"><meta property="og:url" content="https://prowrenchers.ca/">')
        assert 'noindex' not in s and 'github.io' not in s
        data = s.encode('utf-8')
    content[f] = data

content['config.php'] = (ROOT / 'config.sample.php').read_text(encoding='utf-8').replace(
    '// Copy to config.php on cPanel only.', '// Production config. Fill in MAIL_TO and MAIL_FROM to switch the form on.').encode('utf-8')
admin_cfg = (ROOT / 'admin/config.php').read_text(encoding='utf-8')
content['admin/config.php'] = re.sub(r"'setup_key' => '[^']*'", "'setup_key' => '" + secrets.token_urlsafe(24) + "'", admin_cfg).encode('utf-8')

dirs = set()
for f in content:
    parts = f.split('/')[:-1]
    for i in range(1, len(parts) + 1):
        dirs.add('/'.join(parts[:i]))

stamp = time.localtime()[:6]
with zipfile.ZipFile(OUT, 'w', zipfile.ZIP_DEFLATED) as z:
    for d in sorted(dirs):
        zi = zipfile.ZipInfo(d + '/', stamp)
        zi.create_system = 3
        zi.external_attr = (0o040755 << 16) | 0x10
        z.writestr(zi, b'')
    for f in sorted(content):
        zi = zipfile.ZipInfo(f, stamp)
        zi.create_system = 3
        zi.external_attr = 0o100644 << 16
        zi.compress_type = zipfile.ZIP_DEFLATED
        z.writestr(zi, content[f])

z = zipfile.ZipFile(OUT)
bad = [i.filename for i in z.infolist() if ((i.external_attr >> 16) & 0o777) not in (0o644, 0o755)]
assert not bad, bad
assert z.testzip() is None
print(OUT, len(z.namelist()), 'entries; all 644/755; top level:', sorted({n.split('/')[0] for n in z.namelist()}))
