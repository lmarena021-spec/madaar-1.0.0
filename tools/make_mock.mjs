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
  ['progress', 'پیشرفت', 'trend'],
  ['ranks', 'رتبه‌ها', 'rank'],
  ['reviews', 'مرور', 'repeat'],
  ['exams', 'آزمون‌ها', 'clipboard'],
  ['exam_analyses', 'تحلیل آزمون', 'analysis'],
  ['meetings', 'جلسات', 'session'],
  ['messages', 'پیام‌ها', 'message'],
];
const other = [
  ['guide', 'راهنما', 'book'],
  ['achievements', 'دستاوردها', 'trophy'],
  ['profile', 'پروفایل', 'user'],
];
const active = 'dashboard';
const msgCount = 3;

// ── نمادهای خطی سایدبار (آینه‌برداری از includes/panel_layout.php) ──
const sideSym = {
  home: 'i-home', calendar: 'i-calendar', edit: 'i-report', chart: 'i-chart',
  clipboard: 'i-clipboard', message: 'i-message', book: 'i-help', trophy: 'i-trophy',
  settings: 'i-settings', repeat: 'i-repeat', user: 'i-user', users: 'i-users',
  session: 'i-session', analysis: 'i-analysis', chat: 'i-chat',
  advisor: 'i-advisor', rank: 'i-rank', trend: 'i-trend',
};
const sideDefs = `<svg class="svg-defs" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="logoPage" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#e8ffc8"/><stop offset="1" stop-color="#a4c66e"/></linearGradient><linearGradient id="logoOrbit" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f4c37a"/><stop offset="1" stop-color="#d7ff8f"/></linearGradient></defs><symbol id="i-home" viewBox="0 0 24 24"><path d="m3 11 9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></symbol><symbol id="i-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/><path d="M8 15h.01M12 15h.01M16 15h.01M8 18h.01M12 18h.01"/></symbol><symbol id="i-report" viewBox="0 0 24 24"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/><path d="m8 15 2 2 5-5"/></symbol><symbol id="i-chart" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/></symbol><symbol id="i-trophy" viewBox="0 0 24 24"><path d="M8 4h8v5a4 4 0 0 1-8 0zM8 6H4v2a4 4 0 0 0 4 4M16 6h4v2a4 4 0 0 1-4 4M12 13v5M8 21h8M9 18h6"/></symbol><symbol id="i-repeat" viewBox="0 0 24 24"><path d="m17 2 4 4-4 4M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4M21 13v2a3 3 0 0 1-3 3H3"/></symbol><symbol id="i-clipboard" viewBox="0 0 24 24"><path d="M9 5H6a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3"/><rect x="9" y="2" width="6" height="5" rx="2"/><path d="M8 12h8M8 16h5"/></symbol><symbol id="i-analysis" viewBox="0 0 24 24"><path d="M3 21h18M5 21V11M11 21V5M17 21v-7M23 21H1"/><path d="m5 8 5-4 5 3 5-5"/></symbol><symbol id="i-session" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/><circle cx="12" cy="15" r="3"/><path d="M12 13v2l1.5 1"/></symbol><symbol id="i-settings" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="7" cy="18" r="2"/></symbol><symbol id="i-help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.6 2.6 0 1 1 4.3 2c-1.1.8-1.8 1.3-1.8 2.5M12 17h.01"/></symbol><symbol id="i-logout" viewBox="0 0 24 24"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5M14 8l4 4-4 4M8 12h10"/></symbol><symbol id="i-chevron" viewBox="0 0 24 24"><path d="m9 5 7 7-7 7"/></symbol><symbol id="i-message" viewBox="0 0 24 24"><path d="M21 11.5a8.38 8.38 0 0 1-8.5 8.5 8.5 8.5 0 0 1-3.8-.9L3 21l1.9-5.7A8.5 8.5 0 1 1 21 11.5z"/></symbol><symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2 21c0-3.5 3-5.5 7-5.5s7 2 7 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M22 21c0-3-1.5-4.8-4-5.4"/></symbol><symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></symbol><symbol id="i-chat" viewBox="0 0 24 24"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5 8.5 8.5 0 0 1-3.8-.9L3 21l1.9-5.7A8.5 8.5 0 1 1 21 11.5z"/><circle cx="8.5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="15.5" cy="12" r="1"/></symbol><symbol id="i-advisor" viewBox="0 0 24 24"><path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2.5" y="13.5" width="4" height="6.5" rx="2"/><rect x="17.5" y="13.5" width="4" height="6.5" rx="2"/><path d="M20 20a3 3 0 0 1-3 3h-3.5"/></symbol><symbol id="i-rank" viewBox="0 0 24 24"><path d="M3 21h18"/><rect x="4" y="14" width="4.5" height="6" rx="1"/><rect x="9.75" y="8" width="4.5" height="12" rx="1"/><rect x="15.5" y="16" width="4.5" height="4" rx="1"/></symbol><symbol id="i-trend" viewBox="0 0 24 24"><path d="M3 17l6-6 4 4 7-7"/><path d="M15.5 8H20v4.5"/></symbol><symbol id="i-phone" viewBox="0 0 24 24"><rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2"/></symbol></svg>`;
const sideIcon = (ic) => `<span class="nav-icon"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#${sideSym[ic] ?? 'i-home'}"></use></svg></span>`;

const link = ([key, label, ic], cnt = 0) => `
      <a href="#" class="side-link ${key === active ? 'active' : ''}" data-tip="${label}">
        ${sideIcon(ic)}<span class="nav-label">${label}</span>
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
<script>try{if(localStorage.getItem('madaar_side')==='1'){document.documentElement.classList.add('side-collapsed');document.documentElement.classList.add('side-narrow')}}catch(e){}</script>
<div class="app-shell">
  <div class="sidebar-overlay" data-side-close></div>
  <aside class="sidebar" id="sidebar">
    ${sideDefs}
    <div class="sidebar-glass" aria-hidden="true"></div>
    <div class="side-head">
      <a href="#" class="brand">${logoImg(40)}<span class="brand-copy"><span class="b-name gradient-text">مَدار</span><span class="b-sub">STUDY OS</span></span></a>
      <button type="button" class="side-collapse" data-side-toggle data-tip="جمع کردن منو" aria-label="تغییر حالت منو" aria-expanded="true" aria-controls="sidebar"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#i-chevron"></use></svg></button>
    </div>
    <div class="header-line" aria-hidden="true"></div>
    <div class="menu-caption"><span>منو اصلی</span></div>
    <nav class="side-nav" aria-label="ناوبری اصلی">${main.map((it) => link(it, it[0] === 'messages' ? msgCount : 0)).join('')}
      <span class="label"><span>حساب</span></span>${other.map((it) => link(it)).join('')}
    </nav>
    <div class="side-foot">
      <div class="side-user">
        <span class="ava">س ص</span>
        <div class="su-txt">
          <div class="nm">سجاد صیادی</div>
          <div class="rl">دانش‌آموز</div>
        </div>
      </div>
      <a href="#" class="side-link muted" data-tip="نصب وب‌اپ" style="margin-top:6px">${sideIcon('phone')}<span class="nav-label">نصب وب‌اپ</span></a>
      <a href="#" class="side-link danger" data-tip="خروج از حساب" style="margin-top:6px">${sideIcon('logout')}<span class="nav-label">خروج</span></a>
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
        <a href="#" class="tb-guide gold">${icon('book-open',17)}<span>راهنما</span></a>
        <a href="#" class="tb-btn" data-tip="پیام‌ها">${icon('message', 20)}<span class="dot"></span></a>
        <button class="tb-btn" id="notifBtn" data-tip="اعلان‌ها">${icon('bell', 20)}<span class="dot"></span></button>
        <span class="tb-streak">${icon('fire',16)}<span data-live-streak>۱۲</span><span>روز</span></span>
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
