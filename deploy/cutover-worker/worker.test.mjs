// node --test deploy/cutover-worker/（Node 20 以上；用 node 內建的 fetch／crypto，不裝套件）
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  handle, ipAllowed, parseIp, passValue, retryAfterSeconds, formatTaipei,
  transitionHtml, readMode, PASS_COOKIE, PASS_PATH,
} from './worker.js';

const ORIGIN = 'ORIGIN-OK';
let originCalls = 0;
globalThis.fetch = async () => { originCalls++; return new Response(ORIGIN, { status: 200 }); };

// 測試用的值都是文件保留位址（RFC 5737／3849），不是真的辦公室 IP
const BASE = {
  MODE: 'block',
  ALLOW_IPS: '203.0.113.7, 198.51.100.0/24, 2001:db8:1::/48',
  PASS_TOKEN: 'test-only-token-0123456789abcdef',
  UNTIL: '2027-01-01T15:00:00+08:00',
};

function req(path = '/', { ip = '192.0.2.50', method = 'GET', cookie, body, headers = {} } = {}) {
  const h = new Headers(headers);
  if (ip) h.set('CF-Connecting-IP', ip);
  if (cookie) h.set('Cookie', cookie);
  return new Request(`https://loveuno.com${path}`, { method, headers: h, body });
}

async function run(r, env = BASE) {
  originCalls = 0;
  const res = await handle(r, env);
  return { res, text: res.body ? await res.text() : '', origin: originCalls };
}

test('MODE 不是 block：全部轉給原站', async () => {
  for (const MODE of [undefined, '', 'open', 'OPEN', 'off', 'blok']) {
    const { text, origin } = await run(req('/'), { ...BASE, MODE });
    assert.equal(text, ORIGIN, `MODE=${MODE}`);
    assert.equal(origin, 1);
  }
});

test('MODE=block 一般訪客：503＋Retry-After＋noindex＋no-store，不碰原站', async () => {
  const { res, text, origin } = await run(req('/diary/123'));
  assert.equal(res.status, 503);
  assert.equal(origin, 0);
  assert.match(res.headers.get('Retry-After'), /^\d+$/);
  assert.equal(res.headers.get('X-Robots-Tag'), 'noindex, nofollow');
  assert.equal(res.headers.get('Cache-Control'), 'no-store');
  assert.match(res.headers.get('Content-Type'), /text\/html; charset=utf-8/);
  assert.match(text, /<html lang="zh-Hant">/);
  assert.match(text, /<h1>愛諾園正在搬家<\/h1>/);
  assert.match(text, /<meta name="robots" content="noindex, nofollow">/);
  assert.match(text, /1 月 1 日 15:00/);
});

test('block 時大小寫、空白不影響', async () => {
  const { res } = await run(req('/'), { ...BASE, MODE: '  Block ' });
  assert.equal(res.status, 503);
});

test('POST 與 HEAD 也擋；HEAD 沒有內文', async () => {
  const p = await run(req('/login', { method: 'POST', body: 'a=1', headers: { 'Content-Type': 'application/x-www-form-urlencoded' } }));
  assert.equal(p.res.status, 503);
  assert.equal(p.origin, 0);
  const h = await run(req('/', { method: 'HEAD' }));
  assert.equal(h.res.status, 503);
  assert.equal(h.text, '');
});

test('辦公室 IP（單一、CIDR、IPv6 CIDR）放行', async () => {
  for (const ip of ['203.0.113.7', '198.51.100.200', '2001:db8:1:ffff::1', '::ffff:203.0.113.7']) {
    const { text } = await run(req('/', { ip }));
    assert.equal(text, ORIGIN, ip);
  }
});

test('不在名單的 IP、沒有 CF-Connecting-IP：擋', async () => {
  for (const ip of ['203.0.113.8', '198.51.101.1', '2001:db8:2::1', '']) {
    const { res } = await run(req('/', { ip }));
    assert.equal(res.status, 503, ip || '(none)');
  }
});

test('ALLOW_IPS 沒設或寫壞：不放行，也不丟例外', async () => {
  for (const ALLOW_IPS of [undefined, '', 'abc, 1.2.3, 203.0.113.7/40, 300.1.1.1']) {
    const { res } = await run(req('/', { ip: '203.0.113.7' }), { ...BASE, ALLOW_IPS });
    assert.equal(res.status, 503, String(ALLOW_IPS));
  }
});

test('健康檢查 /up 放行；可用 HEALTH_PATHS 改', async () => {
  assert.equal((await run(req('/up'))).text, ORIGIN);
  assert.equal((await run(req('/upx'))).res.status, 503);
  assert.equal((await run(req('/up'), { ...BASE, HEALTH_PATHS: '/healthz' })).res.status, 503);
  assert.equal((await run(req('/healthz'), { ...BASE, HEALTH_PATHS: '/healthz' })).text, ORIGIN);
});

test('通行碼：GET 表單有 label、POST 對的設 cookie，cookie 不是通行碼本身', async () => {
  const g = await run(req(PASS_PATH));
  assert.equal(g.res.status, 200);
  assert.equal(g.origin, 0);
  assert.match(g.text, /<label for="token">通行碼<\/label>/);
  assert.match(g.text, /id="token" name="token" type="password"/);

  const body = new URLSearchParams({ token: BASE.PASS_TOKEN });
  const p = await run(req(PASS_PATH, { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } }));
  assert.equal(p.res.status, 303);
  assert.equal(p.res.headers.get('Location'), '/');
  const sc = p.res.headers.get('Set-Cookie');
  assert.match(sc, new RegExp(`^${PASS_COOKIE}=[0-9a-f]{64}; Path=/; Max-Age=\\d+; HttpOnly; Secure; SameSite=Lax$`));
  assert.ok(!sc.includes(BASE.PASS_TOKEN), 'cookie 不能直接放通行碼');
});

test('通行碼錯：403，不設 cookie', async () => {
  const body = new URLSearchParams({ token: 'wrong' });
  const p = await run(req(PASS_PATH, { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } }));
  assert.equal(p.res.status, 403);
  assert.equal(p.res.headers.get('Set-Cookie'), null);
  assert.match(p.text, /role="alert"/);
});

test('帶對的 cookie 放行；錯的、舊通行碼的 cookie 擋', async () => {
  const good = await passValue(BASE.PASS_TOKEN);
  assert.equal((await run(req('/', { cookie: `a=1; ${PASS_COOKIE}=${good}` }))).text, ORIGIN);
  assert.equal((await run(req('/', { cookie: `${PASS_COOKIE}=${'0'.repeat(64)}` }))).res.status, 503);
  const old = await passValue('previous-token');
  assert.equal((await run(req('/', { cookie: `${PASS_COOKIE}=${old}` }))).res.status, 503);
  assert.equal((await run(req('/', { cookie: `${PASS_COOKIE}=${BASE.PASS_TOKEN}` }))).res.status, 503);
});

test('PASS_TOKEN 沒設：cookie 與表單都不能通行', async () => {
  const env = { ...BASE, PASS_TOKEN: undefined };
  const fake = await passValue('anything');
  assert.equal((await run(req('/', { cookie: `${PASS_COOKIE}=${fake}` }), env)).res.status, 503);
  const body = new URLSearchParams({ token: '' });
  const p = await run(req(PASS_PATH, { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } }), env);
  assert.notEqual(p.res.status, 303);
});

test('通行頁不接受 PUT', async () => {
  const p = await run(req(PASS_PATH, { method: 'PUT', body: 'x' }));
  assert.equal(p.res.status, 405);
});

test('KV 的 mode 優先於 MODE；KV 壞掉退回 MODE', async () => {
  const kv = (v) => ({ get: async () => v });
  assert.equal(await readMode({ MODE: 'block', CUTOVER_KV: kv('open') }), 'open');
  assert.equal(await readMode({ MODE: 'open', CUTOVER_KV: kv('block') }), 'block');
  assert.equal(await readMode({ MODE: 'block', CUTOVER_KV: kv(null) }), 'block');
  assert.equal(await readMode({ MODE: 'block', CUTOVER_KV: { get: async () => { throw new Error('x'); } } }), 'block');
});

test('Retry-After：照 UNTIL 算、過期給 300、沒設或寫壞給 3600、最多一天', () => {
  const now = Date.parse('2027-01-01T09:00:00+08:00');
  assert.equal(retryAfterSeconds('2027-01-01T15:00:00+08:00', now), 6 * 3600);
  assert.equal(retryAfterSeconds('2027-01-01T08:00:00+08:00', now), 300);
  assert.equal(retryAfterSeconds(undefined, now), 3600);
  assert.equal(retryAfterSeconds('not a date', now), 3600);
  assert.equal(retryAfterSeconds('2027-01-05T00:00:00+08:00', now), 24 * 3600);
});

test('頁面：沒設 UNTIL 不顯示時間；SUPPORT_EMAIL 會跳脫', () => {
  assert.equal(formatTaipei('2027-01-01T07:05:00Z'), '1 月 1 日 15:05');
  const h = transitionHtml({ SUPPORT_EMAIL: 'a"<b>@x' });
  assert.doesNotMatch(h, /預計/);
  assert.match(h, /a&quot;&lt;b&gt;@x/);
});

test('parseIp／ipAllowed 邊界', () => {
  assert.equal(parseIp('256.1.1.1'), null);
  assert.equal(parseIp('1:2:3'), null);
  assert.equal(parseIp('1::2::3'), null);
  assert.ok(parseIp('::1'));
  assert.ok(ipAllowed('10.0.0.1', '0.0.0.0/0'));
  assert.ok(!ipAllowed('10.0.0.1', '2001:db8::/32'));
  assert.ok(ipAllowed('2001:db8::5', '2001:db8::5'));
});

// 小雙 12/27 審查：尾斜線會被 Number("") 當成 /0，放行全網。以下每一筆寫壞的項目都只能被略過，絕不可放行全部。
test('ALLOW_IPS 寫壞的 CIDR：略過，不會變成 /0 放行全網', () => {
  const outsider4 = '1.2.3.4';
  const outsider6 = '2606:4700::1';
  const bad4 = [
    '203.0.113.7/', '203.0.113.7/ ', '203.0.113.7/\t', '203.0.113.7//',
    '203.0.113.7/24/8', '203.0.113.7/-1', '203.0.113.7/33', '203.0.113.7/0x18',
    '203.0.113.7/24.0', '203.0.113.7/1e1', '203.0.113.7/+8', '/', '/0', '/24', ' / ',
  ];
  const bad6 = [
    '2001:db8::1/', '2001:db8::1/ ', '2001:db8::/129', '2001:db8::/32/16', '2001:db8::/-0',
  ];
  for (const e of bad4) {
    assert.equal(ipAllowed(outsider4, e), false, JSON.stringify(e));
    assert.equal(ipAllowed('::ffff:1.2.3.4', e), false, 'mapped ' + JSON.stringify(e));
  }
  for (const e of bad6) assert.equal(ipAllowed(outsider6, e), false, JSON.stringify(e));
  // 多段斜線整項作廢：不可只取前兩段當成 /24 或 /32
  assert.equal(ipAllowed('203.0.113.99', '203.0.113.7/24/8'), false);
  assert.equal(ipAllowed('2001:db8::99', '2001:db8::/32/16'), false);
  // 混在好的項目旁邊：好的照常有效，壞的不放行別人
  const mixed = '203.0.113.7/, , 198.51.100.0/24, 2001:db8::1/';
  assert.equal(ipAllowed(outsider4, mixed), false);
  assert.equal(ipAllowed(outsider6, mixed), false);
  assert.equal(ipAllowed('198.51.100.9', mixed), true);
});

test('ALLOW_IPS 寫壞時整個 Worker 照樣擋外人（端對端）', async () => {
  for (const ALLOW_IPS of ['203.0.113.7/', '2001:db8::1/', ' / ', '203.0.113.7/24/8']) {
    for (const ip of ['1.2.3.4', '2606:4700::1']) {
      const { res, origin } = await run(req('/', { ip }), { ...BASE, ALLOW_IPS });
      assert.equal(res.status, 503, `${ALLOW_IPS} ${ip}`);
      assert.equal(origin, 0);
    }
  }
});

test('ALLOW_IPS 合法寫法：空項目、空白、IPv6 縮寫、IPv4-mapped', () => {
  assert.ok(ipAllowed('203.0.113.7', ' , 203.0.113.7 ,, '));
  assert.ok(ipAllowed('203.0.113.7', '203.0.113.0 / 24'));
  assert.ok(ipAllowed('203.0.113.7', '203.0.113.7/32'));
  assert.ok(!ipAllowed('203.0.113.8', '203.0.113.7/32'));
  assert.ok(ipAllowed('::ffff:203.0.113.7', '203.0.113.0/24'));
  assert.ok(ipAllowed('203.0.113.7', '::ffff:203.0.113.7'));
  assert.ok(ipAllowed('2001:db8:0:0:0:0:0:1', '2001:db8::1'));
  assert.ok(ipAllowed('2001:DB8::abcd', '2001:db8::/32'));
  assert.ok(ipAllowed('2001:db8::1', '2001:db8::1/128'));
  assert.ok(!ipAllowed('2001:db8::2', '2001:db8::1/128'));
  assert.ok(ipAllowed('::1', '::1'));
});
