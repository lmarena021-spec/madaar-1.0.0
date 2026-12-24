/**
 * سنجش روانی: FPS اسکرول + وظایف طولانی (long tasks) + تعداد درخواست‌های دوره‌ای.
 * اجرا: node tools/make_mock.mjs && LD_LIBRARY_PATH=/tmp/browser-libs/lib node tools/perf.mjs
 */
import chromium from '@sparticuz/chromium';
import { chromium as pw } from 'playwright-core';

const browser = await pw.launch({
  executablePath: await chromium.executablePath(),
  args: chromium.args,
  headless: true,
});
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(String(e)));
await page.goto('file:///tmp/mock/mock.html');
await page.waitForTimeout(600);

// شمارنده درخواست‌ها (پولینگ‌ها) — قبل از شروع بازه اندازه‌گیری
await page.evaluate(() => {
  window.__fc = 0;
  const of_ = window.fetch;
  window.fetch = (...a) => { window.__fc++; return of_(...a); };
  window.__lt = [];
  new PerformanceObserver((l) => { for (const e of l.getEntries()) window.__lt.push(Math.round(e.duration)); })
    .observe({ entryTypes: ['longtask'] });
});

// FPS هنگام اسکرول ۲ ثانیه‌ای (شبیه‌سازی اسکرول واقعی با rAF)
const fps = await page.evaluate(() => new Promise((res) => {
  let frames = 0;
  const t0 = performance.now();
  const step = () => {
    frames++;
    window.scrollBy(0, 16);
    const dt = performance.now() - t0;
    if (dt < 2000) requestAnimationFrame(step);
    else res(frames / (dt / 1000));
  };
  requestAnimationFrame(step);
}));

// بازه ۶ ثانیه بی‌حرکت تا پولینگ‌ها فرصت شلیک داشته باشند
await page.waitForTimeout(6000);
const out = await page.evaluate(() => ({
  fetches: window.__fc,
  longtasks: window.__lt.length,
  ltTotal: window.__lt.reduce((a, b) => a + b, 0),
  ltMax: Math.max(0, ...window.__lt),
}));

console.log(`FPS اسکرول      : ${fps.toFixed(1)}`);
console.log(`وظایف طولانی    : ${out.longtasks} (مجموع ${out.ltTotal}ms، بیشینه ${out.ltMax}ms)`);
console.log(`درخواست ۶ ثانیه : ${out.fetches}`);
if (errors.length) console.log('خطاهای JS:', errors.join(' | '));
await browser.close();
