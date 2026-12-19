/**
 * تست هم‌ترازی کارت‌های گرید (باگ «کارت اول بالاتر از همه»).
 * پیش‌نیاز: node tools/mock_students.mjs
 * اجرا: node tools/shot_cards.mjs — خروجی: /tmp/shots/05_cards_aligned.png
 */
import chromium from '@sparticuz/chromium';
import { chromium as pw } from 'playwright-core';
import fs from 'node:fs';

fs.mkdirSync('/tmp/shots', { recursive: true });
let failed = 0;
const assert = (cond, msg) => { if (cond) console.log('  ✓', msg); else { console.log('  ✗ FAIL:', msg); failed++; } };

const browser = await pw.launch({ executablePath: await chromium.executablePath(), args: chromium.args, headless: true });
const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(String(e)));
await page.goto('file:///tmp/mock/students.html');
await page.waitForTimeout(2500); // اتمام انیمیشن reveal

const d = await page.evaluate(() => {
  const cards = [...document.querySelectorAll('.student-card')].map(c => {
    const r = c.getBoundingClientRect();
    const cs = getComputedStyle(c);
    return { top: Math.round(r.top), h: Math.round(r.height), mt: cs.marginTop };
  });
  return cards;
});

// ردیف اول = سه کارت اول (سه ستونه)
const row1 = d.slice(0, 3);
assert(row1.every(c => c.top === row1[0].top), `کارت‌های ردیف اول هم‌تراز (tops=${row1.map(c => c.top).join(',')})`);
assert(row1.every(c => c.h === row1[0].h), `کارت‌های ردیف اول هم‌ارتفاع (h=${row1.map(c => c.h).join(',')})`);
assert(d.every(c => c.mt === '0px'), `هیچ کارتی margin-top ندارد (mt=${d.map(c => c.mt).join(',')})`);
assert(d[3].top > d[0].top + d[0].h, `ردیف دوم زیر ردیف اول است (${d[3].top} > ${d[0].top + d[0].h})`);
assert(errors.length === 0, errors.length ? `خطای JS: ${errors.join(' | ')}` : 'بدون خطای JS');

await page.screenshot({ path: '/tmp/shots/05_cards_aligned.png', fullPage: false });
await browser.close();
console.log(failed === 0 ? '\nهمه تست‌ها PASS ✅' : `\n${failed} تست FAILED ❌`);
process.exit(failed === 0 ? 0 : 1);
