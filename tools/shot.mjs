/**
 * تست بصری سایدبار: دسکتاپ باز/بسته/تولتیپ/پایداری + موبایل بسته/باز.
 * خروجی: /tmp/shots/*.png — خطای assert پیام مشخص می‌دهد.
 * پیش‌نیاز: cd tools && npm i playwright-core @sparticuz/chromium
 * اجرا: node tools/make_mock.mjs && node tools/shot.mjs
 */
import chromium from '@sparticuz/chromium';
import { chromium as pw } from 'playwright-core';
import fs from 'node:fs';

const SHOTS = '/tmp/shots';
fs.mkdirSync(SHOTS, { recursive: true });
const URL = 'file:///tmp/mock/mock.html';
let failed = 0;
const assert = (cond, msg) => {
  if (cond) console.log('  ✓', msg);
  else { console.log('  ✗ FAIL:', msg); failed++; }
};

const browser = await pw.launch({
  executablePath: await chromium.executablePath(),
  args: chromium.args,
  headless: true,
});

// ── دسکتاپ ──
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(String(e)));
await page.goto(URL);
await page.waitForTimeout(400);

// 1) حالت پیش‌فرض: باز
assert(!(await page.evaluate(() => document.documentElement.classList.contains('side-collapsed'))), 'شروع در حالت باز');
const w1 = await page.evaluate(() => document.querySelector('.app-shell').getBoundingClientRect().width);
const sb1 = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().width);
assert(Math.abs(sb1 - 300) < 2, `عرض سایدبار باز = ${Math.round(sb1)} (انتظار 300)`);
// در حالت باز هم نباید هیچ اسکرول افقی وجود داشته باشد
const noH0 = await page.evaluate(() => {
  const s = document.getElementById('sidebar');
  const n = document.querySelector('.side-nav');
  return { s: s.scrollWidth - s.clientWidth, n: n.scrollWidth - n.clientWidth };
});
assert(noH0.s <= 0 && noH0.n <= 0, `حالت باز بدون اسکرول افقی (sidebar=${noH0.s}, nav=${noH0.n})`);
await page.screenshot({ path: `${SHOTS}/01_desktop_expanded.png` });

// 1b) رگرسیون: تولتیپ دکمه جمع‌وجور نباید بریده شود و نباید اسکرول افقی بسازد
await page.hover('[data-side-toggle]');
await page.waitForTimeout(300);
const tipT = await page.evaluate(() => {
  const b = document.querySelector('[data-side-toggle]');
  const cs = getComputedStyle(b, '::after');
  const sb = getComputedStyle(document.getElementById('sidebar'));
  return { content: cs.content, overflow: sb.overflow, docW: document.documentElement.scrollWidth, vw: innerWidth };
});
assert(tipT.content.includes('جمع کردن منو'), `محتوای تولتیپ دکمه (content=${tipT.content})`);
assert(tipT.overflow !== 'hidden', `overflow سایدبار="${tipT.overflow}" — تولتیپ بریده نمی‌شود`);
assert(tipT.docW <= tipT.vw, `بدون اسکرول افقی با تولتیپ باز (${tipT.docW} <= ${tipT.vw})`);
const sbZ = await page.evaluate(() => parseInt(getComputedStyle(document.getElementById('sidebar')).zIndex, 10));
assert(sbZ >= 50, `z-index سایدبار=${sbZ} ≥ ۵۰ — تولتیپ روی توپ‌بار می‌نشیند نه زیر آن`);
await page.screenshot({ path: `${SHOTS}/08_toggle_tooltip.png` });
await page.mouse.move(720, 500);

// 2) کلیک دکمه جمع‌وجور + سنجش روانی انیمیشن
const tglFps = await page.evaluate(() => new Promise((res) => {
  let f = 0;
  const t0 = performance.now();
  document.querySelector('[data-side-toggle]').click();
  const step = () => {
    f++;
    const dt = performance.now() - t0;
    if (dt < 500) requestAnimationFrame(step);
    else res(f / (dt / 1000));
  };
  requestAnimationFrame(step);
}));
assert(tglFps >= 30, `FPS انیمیشن باز/بسته = ${tglFps.toFixed(0)} (انتظار ≥30)`);
assert(await page.evaluate(() => document.documentElement.classList.contains('side-collapsed')), 'کلاس side-collapsed اعمال شد');
const sb2 = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().width);
assert(Math.abs(sb2 - 80) < 3, `عرض ریل جمع‌شده = ${Math.round(sb2)} (انتظار ~80)`);
const labelHidden = await page.evaluate(() => {
  const l = document.querySelector('.side-link .nav-label');
  if (!l) return false;
  const cs = getComputedStyle(l);
  return parseFloat(cs.maxWidth) === 0 || cs.opacity === '0';
});
assert(labelHidden, 'برچسب لینک‌ها در ریل پنهان است');
const badge = await page.evaluate(() => {
  const b = document.querySelector('.side-link .badge-count');
  if (!b) return null;
  const r = b.getBoundingClientRect();
  const s = document.getElementById('sidebar').getBoundingClientRect();
  const vis = r.width > 0 && r.left >= s.left && r.right <= s.right;
  return { vis, x: Math.round(r.left), y: Math.round(r.top) };
});
assert(badge && badge.vis, `نشان پیام‌ها در ریل دیده می‌شود (${badge ? `${badge.x},${badge.y}` : 'ندارد'})`);
const ls = await page.evaluate(() => localStorage.getItem('madaar_side'));
assert(ls === '1', `localStorage = ${ls}`);
// هیچ اسکرول افقی نباید وجود داشته باشد (باگ نوار سفید)
const noH1 = await page.evaluate(() => {
  const s = document.getElementById('sidebar');
  const n = document.querySelector('.side-nav');
  return { s: s.scrollWidth - s.clientWidth, n: n.scrollWidth - n.clientWidth };
});
assert(noH1.s <= 0 && noH1.n <= 0, `بدون اسکرول افقی (sidebar=${noH1.s}, nav=${noH1.n})`);
const sbColor = await page.evaluate(() => getComputedStyle(document.getElementById('sidebar')).scrollbarColor);
assert(sbColor && sbColor !== 'auto', `رنگ اسکرول‌بار تیره تنظیم شده (${sbColor})`);
await page.screenshot({ path: `${SHOTS}/02_desktop_collapsed.png` });

// 3) هاور روی لینک → تولتیپ
await page.hover('.side-nav .side-link:nth-of-type(3)');
await page.waitForTimeout(350);
const tip = await page.evaluate(() => {
  const a = document.querySelectorAll('.side-nav .side-link')[2];
  const cs = getComputedStyle(a, '::after');
  return { content: cs.content, vis: cs.display !== 'none' && cs.content !== 'none' && cs.content !== 'normal' };
});
assert(tip.vis, `تولتیپ ریل فعال است (content=${tip.content})`);
// حتی با تولتیپ باز هم نباید اسکرول افقی ایجاد شود
const noH2 = await page.evaluate(() => {
  const s = document.getElementById('sidebar');
  const n = document.querySelector('.side-nav');
  return { s: s.scrollWidth - s.clientWidth, n: n.scrollWidth - n.clientWidth };
});
assert(noH2.s <= 0 && noH2.n <= 0, `با تولتیپ باز هم بدون اسکرول افقی (sidebar=${noH2.s}, nav=${noH2.n})`);
await page.screenshot({ path: `${SHOTS}/03_desktop_tooltip.png` });

// 4) رفرش → حالت پایدار (early script + localStorage)
await page.reload();
await page.waitForTimeout(400);
assert(await page.evaluate(() => document.documentElement.classList.contains('side-collapsed')), 'پس از رفرش همچنان جمع‌شده (بدون پرش)');

// 5) بازگشت به حالت باز
await page.click('[data-side-toggle]');
await page.waitForTimeout(500);
assert(!(await page.evaluate(() => document.documentElement.classList.contains('side-collapsed'))), 'بازگشت به حالت باز');
const sb3 = await page.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().width);
assert(Math.abs(sb3 - 300) < 2, `عرض دوباره = ${Math.round(sb3)} (انتظار 300)`);
await page.screenshot({ path: `${SHOTS}/05_desktop_reexpanded.png` });

// تولتیپ در حالت باز نباید نمایش داده شود (برچسب خود لینک دیده می‌شود)
await page.hover('.side-nav .side-link:nth-of-type(2)');
await page.waitForTimeout(300);
const tipOff = await page.evaluate(() => {
  const a = document.querySelectorAll('.side-nav .side-link')[1];
  return getComputedStyle(a, '::after').content;
});
assert(tipOff === 'none', `تولتیپ در حالت باز خاموش است (content=${tipOff})`);

// 5b) صفحه کوتاه (۶۰۰px) — اسکرول عمودی سایدبار باید تیره و بدون اسکرول افقی باشد
await page.setViewportSize({ width: 1440, height: 600 });
await page.click('[data-side-toggle]'); // جمع‌شده
await page.waitForTimeout(400);
const shortH = await page.evaluate(() => {
  const s = document.getElementById('sidebar');
  const n = document.querySelector('.side-nav');
  return {
    v: n.scrollHeight - n.clientHeight,
    h: Math.max(s.scrollWidth - s.clientWidth, n.scrollWidth - n.clientWidth),
  };
});
assert(shortH.h <= 0, `صفحه کوتاه: بدون اسکرول افقی (h=${shortH.h})`);
assert(shortH.v > 0, `صفحه کوتاه: اسکرول عمودی فهرست فعال است (v=${shortH.v}) — برای سنجش رنگ`);
await page.screenshot({ path: `${SHOTS}/04_short_rail_scrollbar.png` });
await page.setViewportSize({ width: 1440, height: 900 });
await page.click('[data-side-toggle]'); // برگشت به باز
await page.waitForTimeout(400);

// 6) هیچ خطای JS نباید باشد
assert(errors.length === 0, errors.length ? `خطاهای JS: ${errors.join(' | ')}` : 'بدون خطای JS در دسکتاپ');

// ── موبایل ──
const mctx = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
const mp = await mctx.newPage();
const merrors = [];
mp.on('pageerror', (e) => merrors.push(String(e)));
await mp.goto(URL);
await mp.waitForTimeout(400);
const mSb = await mp.evaluate(() => {
  const r = document.getElementById('sidebar').getBoundingClientRect();
  return { left: r.left, right: r.right, vw: innerWidth };
});
assert(mSb.left >= mSb.vw, `سایدبار موبایل بسته و خارج از صفحه است (left=${Math.round(mSb.left)} vw=${mSb.vw})`);
const toggleHidden = await mp.evaluate(() => getComputedStyle(document.querySelector('.side-collapse')).display === 'none');
assert(toggleHidden, 'دکمه جمع‌وجور در موبایل پنهان است');
const bn = await mp.evaluate(() => getComputedStyle(document.querySelector('.bottom-nav')).display);
assert(bn === 'flex', 'نوار پایین موبایل نمایان است');
const bnA = await mp.evaluate(() => {
  const a = document.querySelector('.bn-item.active');
  if (!a) return null;
  const ico = a.querySelector('.bn-ico');
  return {
    lbl: (a.querySelector('.bn-lbl') || {}).textContent || '',
    ind: getComputedStyle(a, '::before').content,
    bg: getComputedStyle(ico).backgroundImage.includes('gradient'),
  };
});
assert(!!bnA, `آیتم فعال نوار پایین وجود دارد (${bnA ? bnA.lbl : '-'})`);
assert(!!bnA && bnA.ind !== 'none', `نشانگر بالای آیتم فعال (content=${bnA ? bnA.ind : '-'})`);
assert(!!bnA && bnA.bg, 'پس‌زمینه آیتم فعال گرادیون است');
await mp.screenshot({ path: `${SHOTS}/06_mobile_closed.png` });

// باز کردن منوی موبایل
await mp.click('[data-side-open]');
await mp.waitForTimeout(500);
const mOpen = await mp.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().right >= innerWidth - 12);
assert(mOpen, 'منوی موبایل باز شد');
await mp.screenshot({ path: `${SHOTS}/07_mobile_open.png` });
// بستن با کلیک overlay
await mp.click('.sidebar-overlay', { position: { x: 10, y: 400 }, force: true });
await mp.waitForTimeout(500);
const mClosed = await mp.evaluate(() => document.getElementById('sidebar').getBoundingClientRect().left >= innerWidth);
assert(mClosed, 'منوی موبایل با overlay بسته شد');
assert(merrors.length === 0, merrors.length ? `خطاهای JS موبایل: ${merrors.join(' | ')}` : 'بدون خطای JS در موبایل');

await browser.close();
console.log(failed === 0 ? '\nهمه تست‌ها PASS ✅' : `\n${failed} تست FAILED ❌`);
process.exit(failed === 0 ? 0 : 1);
