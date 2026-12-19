/**
 * بازتولید باگ «کارت اول بالاتر» — کارت‌های دقیق admin/students.php با reveal.
 * خروجی: /tmp/mock/students.html
 */
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname), '..');
fs.mkdirSync('/tmp/mock', { recursive: true });

const iconsSrc = fs.readFileSync(path.join(ROOT, 'includes/icons.php'), 'utf8');
const pathsBlock = iconsSrc.match(/\$paths\s*=\s*\[([\s\S]*?)\];/);
const iconPaths = {};
for (const m of pathsBlock[1].matchAll(/'([^']+)'\s*=>\s*'([^']*)'/g)) iconPaths[m[1]] = m[2];
const icon = (name, size = 22) =>
  `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">${iconPaths[name] ?? ''}</svg>`;

const students = [
  { name: 'امید عباسپور', user: 'omid.ap', field: 'ریاضی', grade: 'دهم', streak: 1, pct: 40, done: 68, total: 129, status: 'active' },
  { name: 'Arena', user: 'lmarena021', field: 'تذکری', grade: 'دوازدهم', streak: 1, pct: 80, done: 90, total: 112, status: 'active' },
  { name: 'سارا محمدی', user: 'sara.m', field: 'تجربی', grade: 'یازدهم', streak: 5, pct: 62, done: 50, total: 80, status: 'active' },
  { name: 'علی رضایی', user: 'ali.r', field: 'ادبیات', grade: 'دهم', streak: 0, pct: 25, done: 20, total: 80, status: 'pending' },
];

const card = (s, i) => `
  <div class="panel card-glow student-card reveal" data-d="${Math.min(i + 1, 6)}">
    <div class="sc-top">
      <span class="u-ava ${s.status === 'pending' ? 'gold' : ''}" style="width:46px;height:46px">${s.name.split(' ').map(w => w[0]).join(' ').slice(0, 2)}</span>
      <div style="flex:1;min-width:0">
        <div style="font-weight:800;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${s.name}</div>
        <div class="muted" style="font-size:.78rem">@${s.user}</div>
      </div>
      <span class="badge ${s.status === 'pending' ? 'badge-gold' : 'badge-sage'}">${s.status === 'pending' ? 'در انتظار' : 'فعال'}</span>
    </div>
    <div class="sc-meta">
      <span class="badge">${s.field}</span>
      <span class="badge">${s.grade}</span>
      <span class="badge">${icon('fire', 12)} ${s.streak}</span>
    </div>
    <div>
      <div class="between" style="font-size:.78rem;margin-bottom:6px"><span class="muted">پیشرفت کل</span><span class="fw-700">${s.pct}٪ · ${s.done}/${s.total}</span></div>
      <div class="progress"><span data-w="${s.pct}" style="width:0"></span></div>
    </div>
    <div class="sc-actions">
      <a href="#" class="btn btn-gold btn-sm" style="flex:1">${icon('calendar', 15)} برنامه</a>
      <a href="#" class="btn btn-ghost btn-sm btn-icon">${icon('message', 16)}</a>
      <button type="button" class="btn btn-ghost btn-sm btn-icon">${icon('dots', 16)}</button>
    </div>
  </div>`;

const html = `<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تست کارت‌های دانش‌آموزان</title>
<link rel="stylesheet" href="file://${ROOT}/assets/css/app.css">
<link rel="stylesheet" href="file://${ROOT}/assets/css/panel.css">
</head>
<body>
<script>try{if(localStorage.getItem('madaar_side')==='1')document.documentElement.classList.add('side-collapsed')}catch(e){}</script>
<div class="app-shell">
  <div class="sidebar-overlay" data-side-close></div>
  <aside class="sidebar" id="sidebar">
    <div class="side-head">
      <a href="#" class="brand"><img class="brand-logo-img" src="file://${ROOT}/assets/img/logo.png" width="40" height="40"><span><span class="b-name gradient-text">مَدار</span><span class="b-sub">STUDY OS</span></span></a>
      <button type="button" class="side-collapse" data-side-toggle data-tip="جمع کردن منو" aria-label="تغییر حالت منو">${icon('chevron-right', 18)}</button>
    </div>
    <nav class="side-nav">
      <span class="label">منو اصلی</span>
      <a href="#" class="side-link active" data-tip="خانه">${icon('home', 20)} <span>خانه</span></a>
      <a href="#" class="side-link" data-tip="دانش‌آموزان">${icon('users', 20)} <span>دانش‌آموزان</span></a>
      <a href="#" class="side-link" data-tip="برنامه‌ها">${icon('calendar', 20)} <span>برنامه‌ها</span></a>
    </nav>
    <div class="side-foot">
      <div class="side-user"><span class="ava">س ص</span><div class="su-txt"><div class="nm">سجاد صیادی</div><div class="rl">مشاور</div></div></div>
      <a href="#" class="side-link" data-tip="خروج" style="margin-top:6px;color:var(--danger)">${icon('logout', 20)} <span>خروج</span></a>
    </div>
  </aside>
  <div class="app-main">
    <header class="topbar">
      <div class="flex gap-3" style="align-items:center">
        <button class="tb-btn mobile-bar" data-side-open aria-label="منو">${icon('menu')}</button>
        <div class="tb-title"><h1>دانش‌آموزان</h1><p>۴ دانش‌آموز</p></div>
      </div>
      <div class="tb-actions"></div>
    </header>
    <main class="content">
      <div class="panel reveal in" style="margin-bottom:18px">
        <div class="between wrap gap-3">
          <div class="flex gap-2 wrap">
            <a href="#" class="chip active">همه</a>
            <a href="#" class="chip">فعال</a>
            <a href="#" class="chip">در انتظار</a>
          </div>
          <div class="input-group" style="max-width:260px"><input class="input" placeholder="جستجوی نام…"></div>
        </div>
      </div>
      <div class="student-grid">${students.map(card).join('')}
      </div>
    </main>
  </div>
</div>
<script src="file://${ROOT}/assets/js/app.js"></script>
<script src="file://${ROOT}/assets/js/panel.js"></script>
</body>
</html>`;

fs.writeFileSync('/tmp/mock/students.html', html);
console.log('mock written: /tmp/mock/students.html');
