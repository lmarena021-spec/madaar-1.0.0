<?php
/** لایه‌بندی پنل (سایدبار + توپ‌بار) برای مدیر و دانش‌آموز */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';

function avatar_letters(string $name): string
{
    $p = preg_split('/\s+/u', trim($name));
    $s = mb_substr($p[0] ?? '', 0, 1);
    if (count($p) > 1) $s .= mb_substr($p[1], 0, 1);
    return $s ?: 'م';
}

/**
 * @param string $role 'admin' | 'student'
 * @param string $active کلید آیتم فعال
 */
function panel_start(string $title, string $subtitle, string $role, string $active, array $extraCss = []): void
{
    $u = current_user();
    page_head($title, '', array_merge(['panel.css'], $extraCss));

    $items = $role === 'admin' ? [
        'main' => array_filter([
            ['dashboard','داشبورد','home','admin/dashboard.php'],
            ['students','دانش‌آموزان','users','admin/students.php'],
            ['plans','برنامه‌ها','calendar','admin/plans.php'],
            ['student_reports','گزارش حرفه‌ای','edit','admin/student_reports.php'],
            ['reports','گزارش عملکرد','chart','admin/reports.php'],
            ['exams','آزمون‌ساز','clipboard','admin/exams.php'],
            ['internal_exam','تحلیل آزمون','analysis','admin/internal_exam_reports.php'],
            ['meetings','جلسات','session','admin/schedule_meeting.php'],
            ['messages','پیام‌ها','message','admin/messages.php'],
            is_chief_advisor() ? ['chat_users','کاربران چت','chat','admin/chat_users.php'] : null,
            is_chief_advisor() ? ['advisors','مشاوران','advisor','admin/advisors.php'] : null,
        ]),
        'other' => [
            ['guide','راهنما','book','admin/guide.php'],
            ['achievements','دستاوردها','trophy','admin/achievements.php'],
            ['settings','تنظیمات','settings','admin/settings.php'],
        ],
    ] : [
        'main' => [
            ['dashboard','خانه','home','student/dashboard.php'],
            ['plan','برنامه','calendar','student/plan.php'],
            ['reports','گزارش','edit','student/reports.php?type=daily'],
            ['progress','پیشرفت','trend','student/progress.php'],
            ['ranks','رتبه‌ها','rank','student/ranks.php'],
            ['reviews','مرور','repeat','student/reviews.php'],
            ['exams','آزمون‌ها','clipboard','student/exams.php'],
            ['exam_analyses','تحلیل آزمون','analysis','student/exam_analyses.php'],
            ['meetings','جلسات','session','student/meetings.php'],
            ['messages','پیام‌ها','message','student/messages.php'],
        ],
        'other' => [
            ['guide','راهنما','book','student/guide.php'],
            ['achievements','دستاوردها','trophy','student/achievements.php'],
            ['profile','پروفایل','user','student/profile.php'],
        ],
    ];

    // فیلتر منو برای مشاورهایی که دسترسی صفحه‌ای محدود دارند.
    if ($role === 'admin' && ($u['role'] ?? '') === 'advisor' && advisor_has_custom_page_access((int)$u['id'])) {
        $items['main'] = array_values(array_filter($items['main'], fn($it) => advisor_can_access_page((int)$u['id'], $it[0])));
        $items['other'] = array_values(array_filter($items['other'], fn($it) => advisor_can_access_page((int)$u['id'], $it[0])));
    }

    $notifCount = unread_notif_count((int)$u['id']);
    $msgCount   = unread_msg_count((int)$u['id']);

    // ذخیره برای ساخت نوار پایین موبایل در panel_end
    $GLOBALS['_panel_ctx'] = ['items'=>$items, 'active'=>$active, 'role'=>$role, 'msg'=>$msgCount];
    ?>
<script>try{if(localStorage.getItem('madaar_side')==='1'){document.documentElement.classList.add('side-collapsed');document.documentElement.classList.add('side-narrow')}}catch(e){}</script>
<div class="app-shell">
  <div class="sidebar-overlay" data-side-close></div>
  <aside class="sidebar" id="sidebar">
    <?php
    // نمادهای خطی ۲۴px (طراحی مرجع) — فقط مخصوص سایدبار؛ داده‌ها از منوی پروژه می‌آیند.
    $sideSym = [
        'home'=>'i-home', 'calendar'=>'i-calendar', 'edit'=>'i-report', 'chart'=>'i-chart',
        'clipboard'=>'i-clipboard', 'message'=>'i-message', 'book'=>'i-help', 'trophy'=>'i-trophy',
        'settings'=>'i-settings', 'repeat'=>'i-repeat', 'user'=>'i-user', 'users'=>'i-users',
        'session'=>'i-session', 'analysis'=>'i-analysis', 'chat'=>'i-chat',
        'advisor'=>'i-advisor', 'rank'=>'i-rank', 'trend'=>'i-trend',
    ];
    $sideDefs = '<svg class="svg-defs" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"><defs>'
        . '<linearGradient id="logoPage" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#e8ffc8"/><stop offset="1" stop-color="#a4c66e"/></linearGradient>'
        . '<linearGradient id="logoOrbit" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f4c37a"/><stop offset="1" stop-color="#d7ff8f"/></linearGradient>'
        . '</defs>'
        . '<symbol id="i-home" viewBox="0 0 24 24"><path d="m3 11 9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/></symbol>'
        . '<symbol id="i-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/><path d="M8 15h.01M12 15h.01M16 15h.01M8 18h.01M12 18h.01"/></symbol>'
        . '<symbol id="i-report" viewBox="0 0 24 24"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/><path d="m8 15 2 2 5-5"/></symbol>'
        . '<symbol id="i-chart" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/></symbol>'
        . '<symbol id="i-trophy" viewBox="0 0 24 24"><path d="M8 4h8v5a4 4 0 0 1-8 0zM8 6H4v2a4 4 0 0 0 4 4M16 6h4v2a4 4 0 0 1-4 4M12 13v5M8 21h8M9 18h6"/></symbol>'
        . '<symbol id="i-repeat" viewBox="0 0 24 24"><path d="m17 2 4 4-4 4M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4M21 13v2a3 3 0 0 1-3 3H3"/></symbol>'
        . '<symbol id="i-clipboard" viewBox="0 0 24 24"><path d="M9 5H6a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3"/><rect x="9" y="2" width="6" height="5" rx="2"/><path d="M8 12h8M8 16h5"/></symbol>'
        . '<symbol id="i-analysis" viewBox="0 0 24 24"><path d="M3 21h18M5 21V11M11 21V5M17 21v-7M23 21H1"/><path d="m5 8 5-4 5 3 5-5"/></symbol>'
        . '<symbol id="i-session" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M16 3v4M8 3v4M3 11h18"/><circle cx="12" cy="15" r="3"/><path d="M12 13v2l1.5 1"/></symbol>'
        . '<symbol id="i-settings" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="7" cy="18" r="2"/></symbol>'
        . '<symbol id="i-help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.6 2.6 0 1 1 4.3 2c-1.1.8-1.8 1.3-1.8 2.5M12 17h.01"/></symbol>'
        . '<symbol id="i-logout" viewBox="0 0 24 24"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5M14 8l4 4-4 4M8 12h10"/></symbol>'
        . '<symbol id="i-chevron" viewBox="0 0 24 24"><path d="m9 5 7 7-7 7"/></symbol>'
        . '<symbol id="i-message" viewBox="0 0 24 24"><path d="M21 11.5a8.38 8.38 0 0 1-8.5 8.5 8.5 8.5 0 0 1-3.8-.9L3 21l1.9-5.7A8.5 8.5 0 1 1 21 11.5z"/></symbol>'
        . '<symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5"/><path d="M2 21c0-3.5 3-5.5 7-5.5s7 2 7 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M22 21c0-3-1.5-4.8-4-5.4"/></symbol>'
        . '<symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></symbol>'
        . '<symbol id="i-chat" viewBox="0 0 24 24"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5 8.5 8.5 0 0 1-3.8-.9L3 21l1.9-5.7A8.5 8.5 0 1 1 21 11.5z"/><circle cx="8.5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="15.5" cy="12" r="1"/></symbol>'
        . '<symbol id="i-advisor" viewBox="0 0 24 24"><path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2.5" y="13.5" width="4" height="6.5" rx="2"/><rect x="17.5" y="13.5" width="4" height="6.5" rx="2"/><path d="M20 20a3 3 0 0 1-3 3h-3.5"/></symbol>'
        . '<symbol id="i-rank" viewBox="0 0 24 24"><path d="M3 21h18"/><rect x="4" y="14" width="4.5" height="6" rx="1"/><rect x="9.75" y="8" width="4.5" height="12" rx="1"/><rect x="15.5" y="16" width="4.5" height="4" rx="1"/></symbol>'
        . '<symbol id="i-trend" viewBox="0 0 24 24"><path d="M3 17l6-6 4 4 7-7"/><path d="M15.5 8H20v4.5"/></symbol>'
        . '<symbol id="i-phone" viewBox="0 0 24 24"><rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2"/></symbol>'
        . '</svg>';
    $sideIcon = function (string $ic) use ($sideSym): string {
        return '<span class="nav-icon"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#' . ($sideSym[$ic] ?? 'i-home') . '"></use></svg></span>';
    };
    ?>
    <div class="sidebar-glass" aria-hidden="true"></div>
    <?= $sideDefs ?>
    <div class="side-head">
      <?= brand_block() ?>
      <button type="button" class="side-collapse" data-side-toggle data-tip="جمع کردن منو" aria-label="تغییر حالت منو" aria-expanded="true" aria-controls="sidebar"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="#i-chevron"></use></svg></button>
    </div>
    <div class="header-line" aria-hidden="true"></div>
    <div class="menu-caption"><span>منو اصلی</span></div>
    <nav class="side-nav" aria-label="ناوبری اصلی">
      <?php foreach ($items['main'] as [$key,$label,$ic,$href]):
        $cnt = $key==='messages' ? $msgCount : 0; ?>
      <a href="<?= url($href) ?>" class="side-link <?= $active===$key?'active':'' ?>" data-tip="<?= e($label) ?>">
        <?= $sideIcon($ic) ?><span class="nav-label"><?= e($label) ?></span>
        <?php if ($cnt>0): ?><span class="badge-count"><?= fa_num($cnt) ?></span><?php endif; ?>
      </a>
      <?php endforeach; ?>
      <span class="label"><span>حساب</span></span>
      <?php foreach ($items['other'] as [$key,$label,$ic,$href]): ?>
      <a href="<?= url($href) ?>" class="side-link <?= $active===$key?'active':'' ?>" data-tip="<?= e($label) ?>"><?= $sideIcon($ic) ?><span class="nav-label"><?= e($label) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="side-foot">
      <div class="side-user">
        <span class="ava"><?= e(avatar_letters($u['full_name'])) ?></span>
        <div class="su-txt">
          <div class="nm"><?= e($u['full_name']) ?></div>
          <div class="rl"><?= $role==='admin' ? 'مشاور' : (e($u['field'] ?? 'دانش‌آموز')) ?></div>
        </div>
      </div>
      <a href="<?= url('pwa_help.php') ?>" class="side-link muted" data-tip="نصب وب‌اپ" style="margin-top:6px"><?= $sideIcon('phone') ?><span class="nav-label">نصب وب‌اپ</span></a>
      <a href="<?= url('auth/logout.php') ?>" class="side-link danger" data-tip="خروج از حساب" style="margin-top:6px"><?= $sideIcon('logout') ?><span class="nav-label">خروج</span></a>
    </div>
  </aside>

  <div class="app-main">
    <header class="topbar">
      <div class="flex gap-3" style="align-items:center">
        <button class="tb-btn mobile-bar" data-side-open aria-label="منو"><?= icon('menu') ?></button>
        <div class="tb-title">
          <h1><?= e($title) ?></h1>
          <?php if ($subtitle): ?><p><?= e($subtitle) ?></p><?php endif; ?>
        </div>
      </div>
      <div class="tb-actions">
        <?php if ($role === 'admin' || $role === 'advisor'): ?>
      <?php if (($u['role'] ?? '') !== 'advisor' || advisor_can_access_page((int)$u['id'], 'guide')): ?>
      <a href="<?= url('admin/guide.php') ?>" class="tb-guide gold"><?= icon('book-open',17) ?><span>راهنما</span></a>
      <?php endif; ?>
        <?php else: ?>
      <a href="<?= url('student/guide.php') ?>" class="tb-guide sage"><?= icon('book-open',17) ?><span>راهنما</span></a>
        <?php endif; ?>
        <a href="<?= url($role==='admin'?'admin/messages.php':'student/messages.php') ?>" class="tb-btn" data-tip="پیام‌ها"><?= icon('message',20) ?><?php if($msgCount>0):?><span class="dot"></span><?php endif;?></a>
        <button class="tb-btn" id="notifBtn" data-tip="اعلان‌ها"><?= icon('bell',20) ?><?php if($notifCount>0):?><span class="dot"></span><?php endif;?></button>
        <span class="tb-streak"><?= icon('fire',16) ?><span data-live-streak><?= fa_num($u['streak'] ?? 0) ?></span><span>روز</span></span>
      </div>
    </header>
    <main class="content">
    <?php foreach (get_flashes() as $f): ?>
      <div class="alert alert-<?= $f['type']==='success'?'success':($f['type']==='error'?'error':'info') ?>" style="margin-bottom:18px"><?= icon('info',18) ?><span><?= e($f['msg']) ?></span></div>
    <?php endforeach; ?>
    <?php
      $globalPendingReports = [];
      if ($role === 'student') {
          try {
              require_once __DIR__ . '/reporting.php';
              $globalPendingReports = report_pending_items((int)$u['id']);
          } catch (Throwable $e) { $globalPendingReports = []; }
      }
      if ($globalPendingReports && $active !== 'reports'):
        $firstReport = $globalPendingReports[0];
        $isUrgentReport = !empty($firstReport['urgent']);
    ?>
      <div class="panel report-due-global <?= $isUrgentReport ? 'urgent' : '' ?>" style="margin-bottom:18px;border:1px solid <?= $isUrgentReport ? 'rgba(255,107,53,.45)' : 'var(--gold)' ?>;background:<?= $isUrgentReport ? 'linear-gradient(135deg,rgba(255,107,53,.13),rgba(12,21,18,.92))' : 'linear-gradient(135deg,rgba(203,172,128,.12),rgba(12,21,18,.92))' ?>;display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap">
        <div style="display:flex;align-items:center;gap:12px">
          <span style="font-size:1.6rem"><?= $isUrgentReport ? '⏰' : '📝' ?></span>
          <div>
            <b><?= $isUrgentReport ? 'کجایی؟ گزارش امروز هنوز ثبت نشده' : 'گزارش در انتظار تکمیل داری' ?></b>
            <div class="muted" style="font-size:.84rem;margin-top:3px">
              <?= e($firstReport['label']) ?> · <?= jalali_date($firstReport['start']) ?><?= $firstReport['start']!==$firstReport['end']?' تا '.jalali_date($firstReport['end']):'' ?>
              <?php if (count($globalPendingReports) > 1): ?> · <?= fa_num(count($globalPendingReports)) ?> گزارش در انتظار<?php endif; ?>
            </div>
          </div>
        </div>
        <a class="btn btn-gold btn-sm" href="<?= e($firstReport['url']) ?>" style="font-weight:900">تکمیل گزارش</a>
      </div>
    <?php endif; ?>
<?php
}

function panel_end(array $extraJs = []): void
{
    $ctx = $GLOBALS['_panel_ctx'] ?? null;
    ?>
    </main>
  </div>
</div>
<?php if ($ctx):
    // نوار ناوبری پایین (فقط موبایل) — ۵ آیتم اصلی
    $bn = array_slice($ctx['items']['main'], 0, 5);
?>
<nav class="bottom-nav">
  <?php foreach ($bn as [$key,$label,$ic,$href]):
    $cnt = $key==='messages' ? $ctx['msg'] : 0; ?>
  <a href="<?= url($href) ?>" class="bn-item <?= $ctx['active']===$key?'active':'' ?>">
    <span class="bn-ico"><?= icon($ic,22) ?><?php if($cnt>0):?><span class="bn-dot"></span><?php endif;?></span>
    <span class="bn-lbl"><?= e($label) ?></span>
  </a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<!-- notifications drawer -->
<div class="modal-backdrop" id="notifModal">
  <div class="modal">
    <div class="modal-head"><h3><?= icon('bell',20) ?> اعلان‌ها</h3><button class="modal-close" data-close><?= icon('close',18) ?></button></div>
    <div id="notifList"><div class="empty-state"><span class="spinner"></span></div></div>
  </div>
</div>
<script>
  window.NOTIF_URL = window.NOTIF_URL || '<?= url('api/notifications.php') ?>';
  window.NOTIF_READ_URL = window.NOTIF_READ_URL || '<?= url('api/notifications.php?read=1') ?>';
  window.PANEL_LIVE_URL = window.PANEL_LIVE_URL || '<?= url('api/live.php') ?>';
</script>
<?php
  $finalJs = ['panel.js'];
  page_foot(array_merge($finalJs, $extraJs));
}
