# 單篇日記照片：開真的瀏覽器量尺寸（CI 沒有瀏覽器，送審、發版前手動跑）
# 1. mkdir /tmp/dp && DIARY_HTML_DIR=/tmp/dp php artisan test --filter=test_layout_follows_photo_shape
# 2. python tests/browser/diary_photo.py /tmp/dp public/css/app.css      要先 pip install playwright && playwright install chromium
# 全過 exit 0。頁面是 Laravel 真的輸出的，樣式是 repo 的 app.css，照片換成同樣寬高的圖；其他外部檔案一律不載
import glob, os, re, struct, sys, zlib
from playwright.sync_api import sync_playwright

folder, css = sys.argv[1], open(sys.argv[2], encoding='utf-8').read()
bad = 0


def check(what, ok, extra=''):
    global bad
    bad += not ok
    print(('  ok  ' if ok else '  NG  ') + what, extra)


def png(w, h):
    part = lambda k, d: struct.pack('>I', len(d)) + k + d + struct.pack('>I', zlib.crc32(k + d))
    return b'\x89PNG\r\n\x1a\n' + part(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 0, 0, 0, 0)) + part(b'IDAT', zlib.compress((b'\0' + b'\x88' * w) * h)) + part(b'IEND', b'')


BOX = """() => { const r = (s) => { const b = document.querySelector(s).getBoundingClientRect(); return { x: b.x, y: b.y, w: b.width, h: b.height, b: b.bottom } };
  const t = document.createRange(); t.selectNodeContents(document.querySelector('.diary-body'));
  return { img: r('.diary-image'), box: r('.diary-image-link'), card: r('.diary-single'), h1: r('.diary-single h1'), last: [...t.getClientRects()].pop().x,
           first: t.getClientRects()[0].x, over: document.documentElement.scrollWidth - innerWidth } }"""
files = sorted(glob.glob(os.path.join(folder, '*.html')))
check('有頁面可以量', len(files) >= 7, str(len(files)))
with sync_playwright() as p:
    browser = p.chromium.launch()
    for f in files:
        name, html = os.path.basename(f)[:-5], open(f, encoding='utf-8').read()
        side = 'photo-side' in html
        w, h = map(int, re.search(r'class="diary-image"[^>]* width="(\d+)" height="(\d+)"', html).groups())
        for text in ('短短一句。', '這是一段比較長的內文。' * 180):
            doc = html.replace('內文在這', text)
            for width in (390, 1280):
                size = {}
                for load in (False, True):   # 照片還沒載、載完
                    page = browser.new_page(viewport={'width': width, 'height': 900})

                    def serve(route):
                        q = route.request
                        if q.url == 'http://diary.test/':
                            route.fulfill(content_type='text/html; charset=utf-8', body=doc)
                        elif q.resource_type == 'stylesheet' and 'app.css' in q.url:
                            route.fulfill(content_type='text/css', body=css)
                        elif q.resource_type == 'image' and "/image" in q.url and load:
                            route.fulfill(content_type='image/png', body=png(w, h))
                        else:
                            route.abort()
                    page.route('**/*', serve)
                    page.goto('http://diary.test/')
                    if load:
                        check(f'{name} {width} 照片有載到', page.evaluate("document.querySelector('.diary-image').naturalHeight") == h)
                    size[load] = page.evaluate(BOX)
                    page.close()
                s, tag = size[True], f"{name} {w}x{h} 寬{width} {'長文' if len(text) > 9 else '短文'}"
                i = s['img']
                check(tag + ' 沒有左右捲動', s['over'] <= 0, str(s['over']))
                if side and width >= 864:   # 48rem、根字級 18px
                    check(tag + ' 高度不超過 640、不放大', i['h'] <= 640.01 and i['w'] <= w + .01, f"{i['w']:.3f}x{i['h']:.2f}")
                    check(tag + ' 比例沒有變', abs(i['w'] * h / w - i['h']) < 1.5 * max(1, h / w / 64), f"{i['w'] * h / w:.2f}")
                    check(tag + ' 外框跟照片一樣大', abs(s['box']['h'] - i['h']) < 12 and abs(s['box']['w'] - i['w']) < .1)
                    check(tag + ' 標題在照片右邊', s['h1']['x'] >= s['card']['x'] and s['first'] > s['box']['x'] + s['box']['w'])
                    if len(text) > 9 and h / w < 5:
                        check(tag + ' 文字比照片長就繞到照片下面', s['last'] < s['box']['x'] + 5)
                    check(tag + ' 照片載完文字不會跳', size[False]['h1'] == s['h1'] and size[False]['first'] == s['first'])
    browser.close()
print('NG' if bad else 'OK', bad)
sys.exit(1 if bad else 0)
