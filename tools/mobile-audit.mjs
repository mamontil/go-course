// Ищем, что вылезает за экран на мобильной ширине. Запуск: node mobile-audit.mjs <url> [width]
import { spawn } from 'node:child_process';

const url = process.argv[2];
const width = Number(process.argv[3] || 390);
const CHROME = process.env.HOME + '/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome';
const port = 9333;

const child = spawn(CHROME, [
  '--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars',
  `--remote-debugging-port=${port}`, `--window-size=${width},900`, 'about:blank',
], { stdio: 'ignore' });

const sleep = (ms) => new Promise(r => setTimeout(r, ms));

// Страховка: если страница зависла и не отдаёт ответ, скрипт не должен висеть вечно
const watchdog = setTimeout(() => {
  console.error('таймаут проверки: страница не ответила');
  try { child.kill('SIGKILL'); } catch {}
  process.exit(2);
}, 120000);
watchdog.unref();

async function targets() {
  for (let i = 0; i < 40; i++) {
    try {
      const r = await fetch(`http://127.0.0.1:${port}/json/list`);
      const list = await r.json();
      const page = list.find(t => t.type === 'page');
      if (page) return page;
    } catch {}
    await sleep(250);
  }
  throw new Error('devtools не поднялся');
}

const page = await targets();
const ws = new WebSocket(page.webSocketDebuggerUrl);
let id = 0;
const pending = new Map();
ws.addEventListener('message', (e) => {
  const msg = JSON.parse(e.data);
  if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
});
await new Promise(r => ws.addEventListener('open', r));

function send(method, params = {}) {
  const mid = ++id;
  ws.send(JSON.stringify({ id: mid, method, params }));
  return new Promise(r => pending.set(mid, r));
}

await send('Page.enable');
await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 2, mobile: true });
await send('Page.navigate', { url });
await sleep(6000);

const expr = `(() => {
  const vw = window.innerWidth;
  const doc = document.documentElement;
  const over = [];
  const all = document.querySelectorAll('body *');
  for (const el of all) {
    const r = el.getBoundingClientRect();
    const cs = getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden') continue;
    if (r.width < 3) continue;                 // рекламные пиксели и невидимки
    if (el.tagName === 'IFRAME') continue;      // рекламные фреймы Яндекса
    if (el.id && /^(ad|yandex|id\d)/.test(el.id)) continue;
    if (r.right > vw + 1 || r.left < -1) {
      const path = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\\s+/).slice(0,2).join('.') : '');
      over.push({ el: path, left: Math.round(r.left), right: Math.round(r.right), w: Math.round(r.width), text: (el.textContent || '').trim().slice(0, 40) });
    }
  }
  // убираем вложенные дубли: оставляем самые крупные
  over.sort((a, b) => b.w - a.w);
  return {
    viewport: vw,
    scrollWidth: doc.scrollWidth,
    overflow: doc.scrollWidth > vw + 1,
    count: over.length,
    top: over.slice(0, 15),
  };
})()`;

const res = await send('Runtime.evaluate', { expression: expr, returnByValue: true });

// скриншот всей страницы в мобильном размере
const shot = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
const fs = await import('node:fs');
const name = process.env.SHOT || '/tmp/wte/shots/mobile.png';
fs.writeFileSync(name, Buffer.from(shot.result.data, 'base64'));

console.log(JSON.stringify(res.result.result.value, null, 2));
console.log('скриншот:', name);
clearTimeout(watchdog);
ws.close();
child.kill();
process.exit(0);
