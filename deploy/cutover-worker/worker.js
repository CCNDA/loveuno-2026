// 1/1 切換過渡頁 Worker（Asana 1221841340671021）
//
// 放在 Cloudflare 最前面：MODE=block 時，一般訪客看到過渡頁（503＋Retry-After＋noindex），
// 辦公室 IP、帶通行 cookie 的同工、健康檢查路徑照常轉給原站；MODE 不是 block 就全部照常轉給原站。
//
// 設定（都在 Cloudflare 設，repo 裡不放任何 IP 或密碼）：
//   MODE           "block" 才擋；其他值或沒設＝放行（見 README「為什麼不是 block 就放行」）
//   CUTOVER_KV     （選用）綁 KV 時優先讀 key "mode"，改這一筆就生效、不用重新部署
//   ALLOW_IPS      逗號分隔，可寫 CIDR，IPv4／IPv6 都可（例：203.0.113.7, 198.51.100.0/24）
//   PASS_TOKEN     （secret）同工通行碼；沒設就不能用 cookie 通行
//   UNTIL          （選用）預計開放時間，ISO 8601 帶時區（例 2027-01-01T15:00:00+08:00）
//   HEALTH_PATHS   （選用）逗號分隔，預設 "/up"
//   SUPPORT_EMAIL  （選用）預設 support@loveuno.com

export const PASS_COOKIE = 'lu_cutover_pass';
export const PASS_PATH = '/__cutover-pass';
const PASS_MAX_AGE = 2 * 24 * 3600;
const DEFAULT_RETRY_AFTER = 3600;

export default {
  async fetch(request, env) {
    return handle(request, env);
  },
};

export async function handle(request, env) {
  const url = new URL(request.url);
  const mode = await readMode(env);
  if (mode !== 'block') return fetch(request);

  if (url.pathname === PASS_PATH) return passPage(request, env);

  if (healthPaths(env).includes(url.pathname)) return fetch(request);

  const ip = request.headers.get('CF-Connecting-IP') || '';
  if (ip && ipAllowed(ip, env.ALLOW_IPS)) return fetch(request);

  if (await hasValidPass(request, env)) return fetch(request);

  return transitionPage(request, env);
}

export async function readMode(env) {
  let v = null;
  if (env.CUTOVER_KV && typeof env.CUTOVER_KV.get === 'function') {
    try {
      v = await env.CUTOVER_KV.get('mode');
    } catch (_) {
      v = null;
    }
  }
  if (v === null || v === undefined) v = env.MODE;
  return String(v || '').trim().toLowerCase();
}

function healthPaths(env) {
  const raw = env.HEALTH_PATHS === undefined ? '/up' : String(env.HEALTH_PATHS);
  return raw.split(',').map((s) => s.trim()).filter(Boolean);
}

// ---------- IP ----------

export function ipAllowed(ip, list) {
  const addr = parseIp(ip);
  if (!addr) return false;
  for (const item of String(list || '').split(',')) {
    const entry = item.trim();
    if (!entry) continue;
    const net = parseCidr(entry);
    if (!net) {
      warnBadEntry(entry);
      continue;
    }
    if (net.v !== addr.v) continue;
    const bits = addr.v === 4 ? 32 : 128;
    const len = net.len;
    const shift = BigInt(bits - len);
    if ((addr.n >> shift) === (net.n >> shift)) return true;
  }
  return false;
}

// 解析 ALLOW_IPS 的一項：「位址」或「位址/前綴長度」。寫壞的一律回 null（呼叫端略過），
// 絕不可退成 /0。前綴必須是 1～3 位數字，而且在 0～32（IPv4）或 0～128（IPv6）之間。
// 注意：Number('') 和 Number(' ') 都是 0，所以不能直接 Number(lenStr)。
export function parseCidr(entry) {
  const parts = String(entry || '').split('/');
  if (parts.length > 2) return null;
  const net = parseIp(parts[0]);
  if (!net) return null;
  const bits = net.v === 4 ? 32 : 128;
  if (parts.length === 1) return { ...net, len: bits };
  const lenStr = parts[1].trim();
  if (!/^\d{1,3}$/.test(lenStr)) return null;
  const len = Number(lenStr);
  if (len > bits) return null;
  return { ...net, len };
}

const warnedEntries = new Set();
function warnBadEntry(entry) {
  if (warnedEntries.has(entry)) return;
  warnedEntries.add(entry);
  // 只記項目的長度，不把 ALLOW_IPS 的內容印出來
  console.warn(`cutover-worker: ALLOW_IPS 有一項寫壞，已略過（長度 ${entry.length}）`);
}

export function parseIp(s) {
  s = String(s || '').trim();
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(s)) {
    const parts = s.split('.').map(Number);
    if (parts.some((p) => p > 255)) return null;
    return { v: 4, n: parts.reduce((acc, p) => (acc << 8n) + BigInt(p), 0n) };
  }
  if (!s.includes(':') || !/^[0-9a-fA-F:.]+$/.test(s)) return null;
  // IPv4-mapped（::ffff:1.2.3.4）當 IPv4 看
  const mapped = s.match(/^::ffff:(\d{1,3}(\.\d{1,3}){3})$/i);
  if (mapped) return parseIp(mapped[1]);
  const halves = s.split('::');
  if (halves.length > 2) return null;
  const head = halves[0] ? halves[0].split(':') : [];
  const tail = halves.length === 2 && halves[1] ? halves[1].split(':') : [];
  const fill = halves.length === 2 ? 8 - head.length - tail.length : 0;
  if (fill < 0 || (halves.length === 1 && head.length !== 8)) return null;
  const groups = [...head, ...Array(fill).fill('0'), ...tail];
  if (groups.length !== 8) return null;
  let n = 0n;
  for (const g of groups) {
    if (!/^[0-9a-fA-F]{1,4}$/.test(g)) return null;
    n = (n << 16n) + BigInt(parseInt(g, 16));
  }
  return { v: 6, n };
}

// ---------- 通行 cookie ----------

export async function passValue(token) {
  const key = await crypto.subtle.importKey(
    'raw',
    new TextEncoder().encode(token),
    { name: 'HMAC', hash: 'SHA-256' },
    false,
    ['sign'],
  );
  const sig = await crypto.subtle.sign('HMAC', key, new TextEncoder().encode('loveuno-cutover-pass-v1'));
  return [...new Uint8Array(sig)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function timingSafeEqual(a, b) {
  if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length) return false;
  let diff = 0;
  for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return diff === 0;
}

function readCookie(request, name) {
  const header = request.headers.get('Cookie') || '';
  for (const part of header.split(';')) {
    const i = part.indexOf('=');
    if (i < 0) continue;
    if (part.slice(0, i).trim() === name) return part.slice(i + 1).trim();
  }
  return null;
}

export async function hasValidPass(request, env) {
  if (!env.PASS_TOKEN) return false;
  const got = readCookie(request, PASS_COOKIE);
  if (!got) return false;
  return timingSafeEqual(got, await passValue(env.PASS_TOKEN));
}

async function passPage(request, env) {
  if (request.method === 'POST' && env.PASS_TOKEN) {
    let given = '';
    try {
      const form = await request.formData();
      given = String(form.get('token') || '');
    } catch (_) {
      given = '';
    }
    const expect = await passValue(env.PASS_TOKEN);
    if (given && timingSafeEqual(await passValue(given), expect)) {
      return new Response(null, {
        status: 303,
        headers: {
          Location: '/',
          'Set-Cookie': `${PASS_COOKIE}=${expect}; Path=/; Max-Age=${PASS_MAX_AGE}; HttpOnly; Secure; SameSite=Lax`,
          'Cache-Control': 'no-store',
          'X-Robots-Tag': 'noindex, nofollow',
        },
      });
    }
    return htmlResponse(passFormHtml('通行碼不對，請再試一次。'), 403);
  }
  if (request.method === 'GET' || request.method === 'HEAD') {
    return htmlResponse(passFormHtml(''), 200, request.method === 'HEAD');
  }
  return htmlResponse(passFormHtml(''), 405, false, { Allow: 'GET, HEAD, POST' });
}

// ---------- 頁面 ----------

export function retryAfterSeconds(until, now = Date.now()) {
  if (!until) return DEFAULT_RETRY_AFTER;
  const t = Date.parse(until);
  if (Number.isNaN(t)) return DEFAULT_RETRY_AFTER;
  const s = Math.ceil((t - now) / 1000);
  if (s <= 0) return 300;
  return Math.min(s, 24 * 3600);
}

export function formatTaipei(until) {
  const t = Date.parse(until || '');
  if (Number.isNaN(t)) return '';
  const d = new Date(t + 8 * 3600 * 1000);
  const pad = (x) => String(x).padStart(2, '0');
  return `${d.getUTCMonth() + 1} 月 ${d.getUTCDate()} 日 ${pad(d.getUTCHours())}:${pad(d.getUTCMinutes())}`;
}

function esc(s) {
  return String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
}

const STYLE = `
  :root { color-scheme: light; }
  body { margin: 0; font-family: system-ui, -apple-system, "Noto Sans TC", "PingFang TC", "Microsoft JhengHei", sans-serif;
         background: #ffffff; color: #1f2937; line-height: 1.7; }
  main { max-width: 36rem; margin: 0 auto; padding: 3rem 1.25rem; }
  h1 { font-size: 1.75rem; line-height: 1.3; margin: 0 0 1rem; color: #111827; }
  p { font-size: 1.0625rem; margin: 0 0 1rem; }
  a { color: #1d4ed8; text-decoration: underline; }
  a:focus-visible, button:focus-visible, input:focus-visible { outline: 3px solid #1d4ed8; outline-offset: 2px; }
  label { display: block; font-weight: 600; margin-bottom: .25rem; }
  input { font-size: 1rem; padding: .5rem; border: 1px solid #4b5563; border-radius: .25rem; width: 100%; box-sizing: border-box; }
  button { margin-top: .75rem; font-size: 1rem; padding: .5rem 1.25rem; border: 0; border-radius: .25rem; background: #1d4ed8; color: #ffffff; cursor: pointer; }
  .err { color: #b91c1c; font-weight: 600; }
`;

function page(title, body) {
  return `<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>${esc(title)}</title>
<style>${STYLE}</style>
</head>
<body>
<main>
${body}
</main>
</body>
</html>`;
}

export function transitionHtml(env) {
  const when = formatTaipei(env.UNTIL);
  const support = env.SUPPORT_EMAIL || 'support@loveuno.com';
  const whenLine = when
    ? `<p>預計 <strong>${esc(when)}</strong>（台灣時間）開放。</p>`
    : '<p>搬家完成就會開放，請稍後再回來看看。</p>';
  return page(
    '愛諾園正在搬家',
    `<h1>愛諾園正在搬家</h1>
<p>我們正在把愛諾園搬到新版網站，這段時間暫時不能使用。</p>
${whenLine}
<p>有問題請寫信到 <a href="mailto:${esc(support)}">${esc(support)}</a>。</p>`,
  );
}

function passFormHtml(error) {
  return page(
    '同工通行',
    `<h1>同工通行</h1>
${error ? `<p class="err" role="alert">${esc(error)}</p>` : ''}
<form method="post" action="${PASS_PATH}">
<label for="token">通行碼</label>
<input id="token" name="token" type="password" autocomplete="off" required>
<button type="submit">進站</button>
</form>`,
  );
}

function htmlResponse(html, status, headOnly = false, extra = {}) {
  return new Response(headOnly ? null : html, {
    status,
    headers: {
      'Content-Type': 'text/html; charset=utf-8',
      'Cache-Control': 'no-store',
      'X-Robots-Tag': 'noindex, nofollow',
      ...extra,
    },
  });
}

function transitionPage(request, env) {
  return htmlResponse(transitionHtml(env), 503, request.method === 'HEAD', {
    'Retry-After': String(retryAfterSeconds(env.UNTIL)),
  });
}
