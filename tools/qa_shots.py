"""Device-emulated screenshots + checks via raw CDP (no Playwright needed).
Usage: python tools/qa_shots.py URL OUTDIR
"""
import asyncio, base64, json, subprocess, sys, time, urllib.request, glob, os, tempfile
import websockets

URL, OUT = sys.argv[1], sys.argv[2]
os.makedirs(OUT, exist_ok=True)
CH = glob.glob('C:/Users/Milkshake/AppData/Local/ms-playwright/chromium-*/chrome-win64/chrome.exe')[-1]
prof = tempfile.mkdtemp(prefix='qa-chrome-')
proc = subprocess.Popen([CH, '--headless=new', '--remote-debugging-port=9333', '--disable-gpu', '--hide-scrollbars', f'--user-data-dir={prof}', 'about:blank'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

def ws_url():
    for _ in range(50):
        try:
            tabs = json.load(urllib.request.urlopen('http://127.0.0.1:9333/json'))
            return [t for t in tabs if t['type'] == 'page'][0]['webSocketDebuggerUrl']
        except Exception:
            time.sleep(0.2)
    raise SystemExit('chrome did not start')

async def main():
    async with websockets.connect(ws_url(), max_size=200_000_000) as ws:
        n = 0
        async def cdp(method, **params):
            nonlocal n
            n += 1; mid = n
            await ws.send(json.dumps({'id': mid, 'method': method, 'params': params}))
            while True:
                msg = json.loads(await ws.recv())
                if msg.get('id') == mid:
                    if 'error' in msg: raise RuntimeError(msg['error'])
                    return msg.get('result', {})
        async def ev(expr):
            r = await cdp('Runtime.evaluate', expression=expr, returnByValue=True, awaitPromise=True)
            return r['result'].get('value')
        await cdp('Page.enable'); await cdp('Runtime.enable')
        results = {}
        for w, mobile in [(360, True), (390, True), (768, True), (1024, False), (1440, False)]:
            await cdp('Emulation.setDeviceMetricsOverride', width=w, height=900, deviceScaleFactor=1, mobile=mobile)
            await cdp('Page.navigate', url=URL); await asyncio.sleep(2.5)
            await ev("document.querySelectorAll('img').forEach(i=>i.loading='eager');document.querySelectorAll('iframe').forEach(f=>f.remove());")
            await asyncio.sleep(1.5)
            info = await ev("""({w:innerWidth, sw:document.documentElement.scrollWidth, h:document.documentElement.scrollHeight,
              imgs:[...document.images].every(i=>i.complete&&i.naturalWidth>0),
              wide:[...document.querySelectorAll('body *')].filter(e=>{const r=e.getBoundingClientRect();return r.right>innerWidth+1&&getComputedStyle(e).position!=='fixed'&&!e.closest('.honey')}).slice(0,5).map(e=>e.tagName+'.'+e.className)})""")
            results[w] = info
            h = min(info['h'], 9000)
            await cdp('Emulation.setDeviceMetricsOverride', width=w, height=h, deviceScaleFactor=1, mobile=mobile)
            await asyncio.sleep(0.8)
            shot = await cdp('Page.captureScreenshot', format='png')
            open(f'{OUT}/full-{w}.png', 'wb').write(base64.b64decode(shot['data']))
        print(json.dumps(results, indent=1))

try:
    asyncio.run(main())
finally:
    proc.kill()
