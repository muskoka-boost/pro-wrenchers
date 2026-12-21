"""First-screen hero check at realistic browser viewports (window minus browser chrome).
Asserts: whole building visible above the fold; copy clears the bay doors and the sign.
Usage: python tools/hero_check.py URL OUTDIR
"""
import asyncio, base64, json, subprocess, sys, time, urllib.request, glob, os, tempfile
import websockets

URL, OUT = sys.argv[1], sys.argv[2]
os.makedirs(OUT, exist_ok=True)
CH = glob.glob('C:/Users/Milkshake/AppData/Local/ms-playwright/chromium-*/chrome-win64/chrome.exe')[-1]
prof = tempfile.mkdtemp(prefix='hero-chrome-')
proc = subprocess.Popen([CH, '--headless=new', '--remote-debugging-port=9334', '--disable-gpu', '--hide-scrollbars', f'--user-data-dir={prof}', 'about:blank'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
# (label, width, visible height, mobile)
VIEWS = [('1920x1080', 1920, 960, False), ('1536x864', 1536, 745, False), ('1440x900', 1440, 780, False),
         ('1366x768', 1366, 650, False), ('1280x720', 1280, 600, False), ('ipad-land', 1024, 700, True),
         ('ipad-port', 768, 950, True), ('iphone-safari', 390, 664, True), ('iphone-full', 390, 750, True),
         ('android', 412, 780, True), ('small-android', 360, 640, True)]
# building geometry, as fraction of rendered image WIDTH up from the image bottom (from build_hero.py)
ROOF, EAVE, SIGN, DOORS = 0.30, 0.2475, 0.24, 0.1725
SIGN_X = (0.40, 0.62)

def ws_url():
    for _ in range(60):
        try:
            return [t for t in json.load(urllib.request.urlopen('http://127.0.0.1:9334/json')) if t['type'] == 'page'][0]['webSocketDebuggerUrl']
        except Exception:
            time.sleep(0.2)
    raise SystemExit('chrome did not start')

async def main():
    fails = 0
    async with websockets.connect(ws_url(), max_size=200_000_000) as ws:
        n = 0
        async def cdp(method, **params):
            nonlocal n
            n += 1; mid = n
            await ws.send(json.dumps({'id': mid, 'method': method, 'params': params}))
            while True:
                m = json.loads(await ws.recv())
                if m.get('id') == mid:
                    if 'error' in m: raise RuntimeError(m['error'])
                    return m.get('result', {})
        await cdp('Page.enable')
        for label, w, h, mobile in VIEWS:
            await cdp('Emulation.setDeviceMetricsOverride', width=w, height=h, deviceScaleFactor=1, mobile=mobile)
            await cdp('Page.navigate', url=URL); await asyncio.sleep(2.6)
            r = await cdp('Runtime.evaluate', returnByValue=True, expression="""(()=>{
              const R=e=>{const b=e.getBoundingClientRect();return {l:b.left,r:b.right,t:b.top,b:b.bottom}};
              const hero=document.querySelector('.hero'), img=document.querySelector('.hero-photo img');
              const copy=[...document.querySelectorAll('.hero h1, .hero-copy>p, .hero-actions > *')].filter(e=>e.offsetParent).map(R);
              const fab=document.querySelector('.floating-call');const fo=+getComputedStyle(fab).opacity;return {vh:innerHeight, vw:innerWidth, hero:R(hero), img:R(img), copy, fab:R(fab), fabOpacity:fo};})()""")
            d = r['result']['value']
            hb, W = d['hero']['b'], d['img']['r'] - d['img']['l']
            roof, doors, sign = hb - ROOF * W, hb - DOORS * W, hb - SIGN * W
            sx0, sx1 = d['img']['l'] + SIGN_X[0] * W, d['img']['l'] + SIGN_X[1] * W
            problems = []
            if hb > d['vh'] + 0.5: problems.append(f'building bottom {hb:.0f} below fold {d["vh"]}')
            if roof < d['hero']['t']: problems.append('roof cut off at top')
            low = max(c['b'] for c in d['copy'])
            if low > doors - 6: problems.append(f'copy bottom {low:.0f} hits doors {doors:.0f}')
            for c in d['copy']:
                if c['r'] > sx0 and c['l'] < sx1 and c['b'] > sign - 6: problems.append(f'copy overlaps sign ({c["b"]:.0f} > {sign:.0f})')
            if d['fabOpacity'] > 0.05 and d['fab']['b'] > roof and d['fab']['t'] < hb: problems.append('floating call button covers the shop')
            ok = not problems
            fails += not ok
            print(f"{'PASS' if ok else 'FAIL'} {label:14} hero {d['hero']['t']:.0f}-{hb:.0f}/{d['vh']}  roof {roof:.0f} doors {doors:.0f} copy-bottom {low:.0f}  {'; '.join(problems)}")
            shot = await cdp('Page.captureScreenshot', format='png')
            open(f'{OUT}/{label}.png', 'wb').write(base64.b64decode(shot['data']))
    print('ALL PASSED' if not fails else f'{fails} FAILED')

try:
    asyncio.run(main())
finally:
    proc.kill()
