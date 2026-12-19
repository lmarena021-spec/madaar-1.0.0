/**
 * ساخت HTML شبیه‌سازی‌شده پنل (بدون PHP) برای تست بصری سایدبار.
 * خروجی: /tmp/mock/mock.html — با مسیرهای مطلق به assets واقعی پروژه.
 * ساختار markup از includes/panel_layout.php آینه‌برداری شده است.
 */
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname), '..');
const OUT_DIR = '/tmp/mock';
fs.mkdirSync(OUT_DIR, { recursive: true });

// ── استخراج آیکون‌ها از includes/icons.php ──
const iconsSrc = fs.readFileSync(path.join(ROOT, 'includes/icons.php'), 'utf8');
const pathsBlock = iconsSrc.match(/\$paths\s*=\s*\[([\s\S]*?)\];/);
if (!pathsBlock) throw new Error('$paths پیدا نشد');
const iconPaths = {};
for (const m of pathsBlock[1].matchAll(/'([^']+)'\s*=>\s*'([^']*)'/g)) iconPaths[m[1]] = m[2];
const icon = (name, size = 22) =>
  `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${iconPaths[name] ?? ''}</svg>`;

// ── آیتم‌های منو (همان داده‌های panel_start برای دانش‌آموز) ──
const main = [
  ['dashboard', 'خانه', 'home'],
  ['plan', 'برنامه', 'calendar'],
  ['reports', 'گزارش', 'edit'],
  ['progress', 'پیشرفت', 'chart'],
  ['ranks', 'رتبه‌ها', 'trophy'],
  ['reviews', 'مرور', 'repeat'],
  ['exams', 'آزمون‌ها', 'clipboard'],
  ['exam_analyses', 'تحلیل آزمون', 'chart'],
  ['meetings', 'جلسات', 'calendar'],
  ['online_sessions', 'جلسات آنلاین', 'video'],
  ['messages', 'پیام‌ها', 'message'],
];
const other = [
  ['guide', 'راهنما', 'book'],
  ['achievements', 'دستاوردها', 'trophy'],
  ['profile', 'پروفایل', 'user'],
];
const active = 'dashboard';
const msgCount = 3;

const link = ([key, label, ic], cnt = 0) => `
      <a href="#" class="side-link ${key === active ? 'active' : ''}" data-tip="${label}">
        ${icon(ic, 20)} <span>${label}</span>
        ${cnt > 0 ? `<span class="badge-count">${cnt}</span>` : ''}
      </a>`;

const bnMain = main.slice(0, 5);
const bnItem = ([key, label, ic]) => `
  <a href="#" class="bn-item ${key === active ? 'active' : ''}">
    <span class="bn-ico">${icon(ic, 22)}${key === 'messages' ? '<span class="bn-dot"></span>' : ''}</span>
    <span class="bn-lbl">${label}</span>
  </a>`;

const logoImg = (size) =>
  `<img class="brand-logo-img" src="file://${ROOT}/assets/img/logo.png" alt="مَدار" width="${size}" height="${size}">`;

const html = `<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>تست سایدبار · مَدار</title>
  <link rel="stylesheet" href="file://${ROOT}/assets/css/app.css">
  <link rel="stylesheet" href="file://${ROOT}/assets/css/panel.css">
</head>
<body>
<script>try{if(localStorage.getItem('madaar_side')==='1')document.documentElement.classList.add('side-collapsed')}catch(e){}</script>
<div class="app-shell">
  <div class="sidebar-overlay" data-side-close></div>
  <aside class="sidebar" id="sidebar">
    <div class="side-head">
      <a href="#" class="brand">${logoImg(40)}<span><span class="b-name gradient-text">مَدار</span><span class="b-sub">STUDY OS</span></span></a>
      <button type="button" class="side-collapse" data-side-toggle data-tip="جمع کردن منو" aria-label="تغییر حالت منو" aria-expanded="true" aria-controls="sidebar">${icon('chevron-right', 18)}</button>
    </div>
    <nav class="side-nav">
      <span class="label">منو اصلی</span>${main.map((it) => link(it, it[0] === 'messages' ? msgCount : 0)).join('')}
      <span class="label">حساب</span>${other.map((it) => link(it)).join('')}
    </nav>
    <div class="side-foot">
      <div class="side-user">
        <span class="ava">س ص</span>
        <div class="su-txt">
          <div class="nm">سجاد صیادی</div>
          <div class="rl">دانش‌آموز</div>
        </div>
      </div>
      <a href="#" class="side-link" data-tip="نصب وب‌اپ" style="margin-top:6px;font-size:.82rem;color:var(--text-3)">${icon('phone', 18)} <span>نصب وب‌اپ</span></a>
      <a href="#" class="side-link" data-tip="خروج از حساب" style="margin-top:6px;color:var(--danger)">${icon('logout', 20)} <span>خروج</span></a>
    </div>
  </aside>

  <div class="app-main">
    <header class="topbar">
      <div class="flex gap-3" style="align-items:center">
        <button class="tb-btn mobile-bar" data-side-open aria-label="منو">${icon('menu')}</button>
        <div class="tb-title">
          <h1>داشبورد</h1>
          <p>خلاصه برنامه و پیشرفت امروز</p>
        </div>
      </div>
      <div class="tb-actions">
        <a href="#" class="btn btn-ghost btn-sm flex items-center gap-1.5" style="font-weight: 900; border: 1px solid var(--gold); border-radius: 12px; height: 38px; color: var(--gold-light);">📖 <span>راهنما</span></a>
        <a href="#" class="tb-btn" data-tip="پیام‌ها">${icon('message', 20)}<span class="dot"></span></a>
        <button class="tb-btn" id="notifBtn" data-tip="اعلان‌ها">${icon('bell', 20)}<span class="dot"></span></button>
        <span class="badge badge-sage" style="padding:8px 12px">${icon('fire', 15)} <span data-live-streak>۱۲</span> روز</span>
      </div>
    </header>
    <main class="content">
      <div class="stat-cards">
        <div class="panel stat"><div class="icon-tile" style="background:var(--sage-glass);color:var(--sage-light);display:grid;place-items:center">${icon('chart', 24)}</div><div><div class="v">۶٫۵</div><div class="k">ساعت مطالعه امروز</div><div class="trend up">▲ ۱۲٪ نسبت به دیروز</div></div></div>
        <div class="panel stat"><div class="icon-tile" style="background:rgba(224,197,149,.14);color:var(--gold-light);display:grid;place-items:center">${icon('check-circle', 24)}</div><div><div class="v">۸۴٪</div><div class="k">اجرای برنامه</div><div class="trend up">▲ ۳٪</div></div></div>
        <div class="panel stat"><div class="icon-tile" style="background:rgba(127,179,150,.14);color:var(--sage-light);display:grid;place-items:center">${icon('repeat', 24)}</div><div><div class="v">۴۷</div><div class="k">مرور امروز</div><div class="trend down">▼ ۵٪</div></div></div>
        <div class="panel stat"><div class="icon-tile" style="background:rgba(224,197,149,.14);color:var(--gold-light);display:grid;place-items:center">${icon('trophy', 24)}</div><div><div class="v">۱۲</div><div class="k">روز پیوسته</div><div class="trend up">▲ رکورد جدید</div></div></div>
      </div>
      <div class="panel">
        <div class="panel-head"><h3>برنامه امروز</h3><span class="badge badge-sage">۵ مورد</span></div>
        <table class="tbl">
          <thead><tr><th>درس</th><th>بازه</th><th>وضعیت</th></tr></thead>
          <tbody>
            <tr><td>ریاضی — فصل ۴</td><td>۸:۰۰ تا ۱۰:۰۰</td><td><span class="badge badge-sage">انجام شد</span></td></tr>
            <tr><td>فیزیک — تست</td><td>۱۰:۳۰ تا ۱۲:۰۰</td><td><span class="badge badge-gold">در حال اجرا</span></td></tr>
            <tr><td>ادبیات — حفظ</td><td>۱۴:۰۰ تا ۱۵:۰۰</td><td><span class="badge">برنامه‌ریزی شد</span></td></tr>
          </tbody>
        </table>
      </div>
      <div class="panel">
        <div class="panel-head"><h3>یادآوری گزارش</h3></div>
        <p class="muted">گزارش روزانه امروز هنوز ثبت نشده است.</p>
        <a class="btn btn-gold btn-sm" href="#" style="font-weight:900;margin-top:10px">تکمیل گزارش</a>
      </div>
    </main>
  </div>
</div>
<nav class="bottom-nav">${bnMain.map(bnItem).join('')}
</nav>
<div class="modal-backdrop" id="notifModal">
  <div class="modal">
    <div class="modal-head"><h3>${icon('bell', 20)} اعلان‌ها</h3><button class="modal-close" data-close>${icon('close', 18)}</button></div>
    <div id="notifList"><div class="empty-state"><span class="spinner"></span></div></div>
  </div>
</div>
<script>window.NOTIF_URL='#';window.NOTIF_READ_URL='#';window.PANEL_LIVE_URL='';</script>
<script src="file://${ROOT}/assets/js/app.js"></script>
<script src="file://${ROOT}/assets/js/panel.js"></script>
</body>
</html>`;

fs.writeFileSync(path.join(OUT_DIR, 'mock.html'), html);
console.log('mock written:', path.join(OUT_DIR, 'mock.html'));
