<?php
/**
 * مَدار — اتاق کلاس آنلاین با Jitsi Meet IFrame API
 * ویدئو/صدا: Jitsi Meet (رایگان، HD، بدون مشکل NAT)
 * تخته سفید + چت مَدار: حفظ شده
 */
declare(strict_types=1);

header("Permissions-Policy: camera=(self \"https://meet.jit.si\"), microphone=(self \"https://meet.jit.si\"), display-capture=(self), fullscreen=(self)");
header("Feature-Policy: camera 'self' https://meet.jit.si; microphone 'self' https://meet.jit.si; display-capture 'self'; fullscreen 'self'");

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/online_sessions.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/icons.php';

boot_session();

$errorTitle = '';
$errorMessage = '';
$errorLink = 'auth/login.php';
$errorLinkText = 'ورود به حساب';
$session = null;
$participants = [];
$u = current_user();

try {
    if (!$u) {
        http_response_code(401);
        throw new RuntimeException('برای ورود به اتاق کلاس باید ابتدا وارد حساب کاربری خود شوید.');
    }
    online_sessions_schema_ready();
    $sessionId = (int)($_GET['session'] ?? 0);
    if ($sessionId <= 0) {
        http_response_code(400);
        $errorLink = (($u['role'] ?? '') === 'student') ? 'student/online_sessions.php' : 'admin/online_sessions.php';
        $errorLinkText = 'بازگشت به جلسات آنلاین';
        throw new RuntimeException('شناسه کلاس آنلاین نامعتبر است.');
    }
    $session = online_session_get($sessionId);
    if (!$session) {
        http_response_code(404);
        $errorLink = (($u['role'] ?? '') === 'student') ? 'student/online_sessions.php' : 'admin/online_sessions.php';
        $errorLinkText = 'بازگشت به جلسات آنلاین';
        throw new RuntimeException('این کلاس آنلاین وجود ندارد یا حذف شده است.');
    }
    $role = (string)($u['role'] ?? 'student');
    $isHost = online_session_is_host($session, (int)$u['id'], $role);
    if ($role === 'student' && !online_session_student_can_access($sessionId, (int)$u['id'])) {
        http_response_code(403);
        $errorLink = 'student/online_sessions.php';
        $errorLinkText = 'بازگشت به کلاس‌های من';
        throw new RuntimeException('شما به این کلاس دعوت نشده‌اید.');
    }
    if ($role === 'advisor' && !$isHost) {
        http_response_code(403);
        $errorLink = 'admin/online_sessions.php';
        $errorLinkText = 'بازگشت به جلسات آنلاین';
        throw new RuntimeException('فقط مشاور سازنده یا مدیر ارشد می‌تواند وارد این اتاق شود.');
    }
    if (in_array((string)$session['status'], ['ended','cancelled'], true)) {
        http_response_code(410);
        $errorLink = $role === 'student' ? 'student/online_sessions.php' : 'admin/online_sessions.php';
        $errorLinkText = 'بازگشت به جلسات آنلاین';
        throw new RuntimeException($session['status'] === 'cancelled' ? 'این کلاس لغو شده است.' : 'این کلاس پایان یافته است.');
    }
    $participants = online_session_participants($sessionId);
    $effectivePermissions = online_permission_effective_state($session, (int)$u['id'], $role);
    // ثبت حضور دانش‌آموز
    if ($role === 'student') {
        try {
            db()->prepare('UPDATE session_participants SET joined_at=COALESCE(joined_at,NOW()), is_present=1 WHERE session_id=? AND student_id=?')
                ->execute([$sessionId, (int)$u['id']]);
        } catch (Throwable $e) {}
    }
} catch (Throwable $e) {
    $errorTitle = 'ورود به کلاس ممکن نیست';
    $errorMessage = $e->getMessage();
}

if ($errorMessage):
?><!DOCTYPE html>
<html lang="fa" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($errorTitle) ?> · مَدار</title><link rel="stylesheet" href="<?= asset('css/app.css') ?>"><style>body{min-height:100vh;display:grid;place-items:center;background:#0b0d10;color:#f0f2f5;font-family:Vazirmatn,Tahoma,sans-serif;padding:20px}.box{width:min(520px,100%);background:#12151a;border:1px solid rgba(255,255,255,.08);border-radius:24px;padding:28px;text-align:center;box-shadow:0 24px 80px rgba(0,0,0,.4)}.box h1{font-size:1.2rem;color:#ff9a9a}.box p{color:#a0a8b4;line-height:1.9}.box a{display:inline-flex;align-items:center;gap:8px;margin-top:12px;background:linear-gradient(135deg,#6ee7a0,#48a86c);color:#0b0d10;border-radius:12px;padding:11px 18px;text-decoration:none;font-weight:900}</style></head><body><div class="box"><h1><?= e($errorTitle) ?></h1><p><?= e($errorMessage) ?></p><a href="<?= url($errorLink) ?>"><?= icon('arrow-right',16) ?> <?= e($errorLinkText) ?></a></div></body></html><?php exit; endif;

$sessionId = (int)$session['id'];
$role = (string)$u['role'];
$isHost = online_session_is_host($session, (int)$u['id'], $role);
$jitsiRoom = (string)$session['jitsi_room_name'];
$jitsiPassword = (string)($session['jitsi_password'] ?? '');
$displayName = (string)$u['full_name'];
$exitUrl = $role === 'student' ? 'student/online_sessions.php' : 'admin/online_sessions.php';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title><?= e($session['title']) ?> · کلاس آنلاین مَدار</title>
<meta name="theme-color" content="#0b0d10">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<style>
@font-face{font-family:Vazirmatn;src:url('<?= asset('fonts/Vazirmatn.woff2') ?>') format('woff2');font-display:swap}
*{margin:0;padding:0;box-sizing:border-box}
:root{
--b0:#0b0d10;--b1:#12151a;--b2:#1a1e25;--b3:#232830;
--g1:#6ee7a0;--g2:#5ac583;--g3:#48a86c;
--t1:#f0f2f5;--t2:#a0a8b4;--t3:#636b78;
--bd:rgba(255,255,255,.06);--red:#f44;
--tr:all .28s cubic-bezier(.4,0,.2,1);
}
body{font-family:'Vazirmatn',sans-serif;background:var(--b0);color:var(--t1);overflow:hidden;height:100vh;height:100dvh;width:100vw}

/* ═══ HEADER ═══ */
.hdr{height:50px;background:var(--b1);border-bottom:1px solid var(--bd);display:flex;align-items:center;justify-content:space-between;padding:0 14px;z-index:100;position:relative}
.hdr-r,.hdr-l{display:flex;align-items:center;gap:8px}
.logo{display:flex;align-items:center;gap:7px;text-decoration:none;cursor:pointer}
.logo-i{width:30px;height:30px;background:linear-gradient(135deg,var(--g1),var(--g3));border-radius:8px;display:flex;align-items:center;justify-content:center;box-shadow:0 0 12px rgba(110,231,160,.2)}
.logo-i svg{width:16px;height:16px}
.logo-t{font-size:17px;font-weight:900;background:linear-gradient(135deg,var(--g1),var(--g2));-webkit-background-clip:text;-webkit-text-fill-color:transparent}
.stitle{font-size:13px;color:var(--t2);font-weight:700;margin:0 12px}
.tmr{font-size:12px;color:var(--g1);font-weight:700;font-variant-numeric:tabular-nums;background:var(--b2);border:1px solid var(--bd);border-radius:50px;padding:3px 10px;display:flex;align-items:center;gap:5px}
.tmr::before{content:'';width:6px;height:6px;border-radius:50%;background:var(--red);animation:pulse 1.5s infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.3}}
.hb{width:36px;height:36px;border-radius:8px;background:transparent;border:1px solid transparent;color:var(--t2);cursor:pointer;display:flex;align-items:center;justify-content:center;transition:var(--tr)}
.hb:hover{background:var(--b2);border-color:rgba(255,255,255,.1);color:var(--t1)}
.hb svg{width:18px;height:18px}
.lv-btn{padding:6px 14px;background:linear-gradient(135deg,var(--red),#d32);color:#fff;border:none;border-radius:8px;font-family:Vazirmatn;font-size:11px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:5px;transition:var(--tr)}
.lv-btn:hover{transform:translateY(-1px)}
.lv-btn svg{width:14px;height:14px}

/* ═══ LAYOUT ═══ */
.room-wrap{display:flex;height:calc(100vh - 50px);height:calc(100dvh - 50px)}
.jitsi-area{flex:1;min-width:0;position:relative;background:#000}
.jitsi-area iframe{width:100%;height:100%;border:0}
.wb-toggle{position:fixed;bottom:20px;left:20px;z-index:200;background:linear-gradient(135deg,var(--g1),var(--g3));color:var(--b0);border:none;border-radius:14px;padding:10px 18px;font-family:Vazirmatn;font-size:12px;font-weight:900;cursor:pointer;display:flex;align-items:center;gap:7px;box-shadow:0 6px 24px rgba(110,231,160,.3);transition:var(--tr)}
.wb-toggle:hover{transform:translateY(-2px);box-shadow:0 10px 30px rgba(110,231,160,.4)}
.wb-toggle svg{width:18px;height:18px}
.wb-panel{position:fixed;top:50px;left:0;bottom:0;width:0;background:var(--b1);border-right:1px solid var(--bd);z-index:150;overflow:hidden;transition:width .35s cubic-bezier(.4,0,.2,1)}
.wb-panel.open{width:min(520px,100vw)}
.wb-inner{width:min(520px,100vw);height:100%;display:flex;flex-direction:column}
.wb-hdr{height:44px;display:flex;align-items:center;justify-content:space-between;padding:0 12px;border-bottom:1px solid var(--bd);flex-shrink:0}
.wb-hdr h3{font-size:13px;font-weight:900;color:var(--g1);display:flex;align-items:center;gap:6px}
.wb-hdr h3 svg{width:16px;height:16px}
.wb-close{width:28px;height:28px;border:none;background:transparent;color:var(--t3);cursor:pointer;border-radius:6px;display:flex;align-items:center;justify-content:center;transition:var(--tr)}
.wb-close:hover{background:var(--b3);color:var(--red)}
.wb-close svg{width:14px;height:14px}
.wb-toolbar{display:flex;flex-wrap:wrap;gap:4px;padding:8px;border-bottom:1px solid var(--bd);background:var(--b2)}
.wb-toolbar .wt{width:32px;height:32px;border:1px solid var(--bd);background:var(--b1);color:var(--t2);border-radius:8px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:var(--tr)}
.wb-toolbar .wt.on{background:var(--g1);color:var(--b0);border-color:var(--g1)}
.wb-toolbar .wt:hover{border-color:var(--g1)}
.wb-toolbar .wt svg{width:14px;height:14px}
.wb-toolbar .wd{width:1px;height:24px;background:var(--bd);margin:0 2px;align-self:center}
.wb-toolbar .cd{width:18px;height:18px;border-radius:50%;cursor:pointer;border:2px solid transparent;transition:var(--tr)}
.wb-toolbar .cd.on{border-color:var(--g1);box-shadow:0 0 8px rgba(110,231,160,.3)}
.wb-toolbar .sd{border-radius:50%;background:var(--t3);cursor:pointer;transition:var(--tr)}
.wb-toolbar .sd.on{background:var(--g1)}
.wb-toolbar .sd.ss1{width:6px;height:6px}.wb-toolbar .sd.ss2{width:9px;height:9px}.wb-toolbar .sd.ss3{width:12px;height:12px}.wb-toolbar .sd.ss4{width:16px;height:16px}
.wb-canvas-wrap{flex:1;position:relative;overflow:hidden;background:#fff}
.wb-canvas-wrap canvas{position:absolute;top:0;left:0;width:100%;height:100%;cursor:crosshair}
.wb-status{position:absolute;bottom:8px;right:8px;background:rgba(18,21,26,.9);color:var(--g1);border:1px solid var(--bd);border-radius:50px;padding:4px 10px;font-size:10px;z-index:10}
.pdf-bar{display:none;padding:6px 8px;background:var(--b2);border-top:1px solid var(--bd);gap:6px;align-items:center;justify-content:center}
.pdf-bar.on{display:flex}
.pdf-bar button{width:30px;height:30px;border:1px solid var(--bd);background:var(--b1);color:var(--t2);border-radius:6px;cursor:pointer;display:flex;align-items:center;justify-content:center;font-family:Vazirmatn;font-size:12px}
.pdf-bar span{font-size:11px;color:var(--t2);min-width:40px;text-align:center}

/* ═══ LEAVE MODAL ═══ */
.mdl-bg{position:fixed;inset:0;background:rgba(0,0,0,.55);backdrop-filter:blur(6px);z-index:500;display:none;align-items:center;justify-content:center}
.mdl-bg.on{display:flex}
.mdl{background:var(--b1);border:1px solid var(--bd);border-radius:20px;padding:22px;max-width:380px;width:90%;animation:mdI .35s cubic-bezier(.34,1.56,.64,1)}
@keyframes mdI{from{transform:scale(.8);opacity:0}to{transform:none;opacity:1}}
.mdl h3{font-size:15px;margin-bottom:8px;display:flex;align-items:center;gap:8px}
.mdl p{font-size:12px;color:var(--t2);margin-bottom:18px;line-height:1.7}
.mdl-bt{display:flex;gap:6px}
.mb{padding:8px 20px;border-radius:8px;border:none;font-family:Vazirmatn;font-size:12px;font-weight:700;cursor:pointer;transition:var(--tr)}
.mb.rd{background:var(--red);color:#fff}
.mb.cn{background:var(--b3);color:var(--t1)}

/* ═══ TOAST ═══ */
.tts{position:fixed;top:60px;left:50%;transform:translateX(-50%);z-index:1000;display:flex;flex-direction:column;gap:6px;pointer-events:none}
.tt{background:var(--b1);border:1px solid var(--bd);border-radius:14px;padding:8px 14px;display:flex;align-items:center;gap:8px;box-shadow:0 8px 28px rgba(0,0,0,.4);pointer-events:auto;min-width:200px;animation:tI .4s cubic-bezier(.34,1.56,.64,1)}
.tt.out{animation:tO .3s ease forwards}
@keyframes tI{from{transform:translateY(-12px) scale(.9);opacity:0}to{transform:none;opacity:1}}
@keyframes tO{to{transform:translateY(-12px) scale(.9);opacity:0}}

@media(max-width:768px){
  .hdr{height:44px;padding:0 8px}
  .stitle{display:none}
  .lv-btn span{display:none}
  .room-wrap{height:calc(100vh - 44px);height:calc(100dvh - 44px)}
  .wb-panel.open{width:100vw}
  .wb-inner{width:100vw}
  .wb-toggle{bottom:12px;left:12px;padding:8px 14px;font-size:11px}
}
</style>
</head>
<body>

<header class="hdr">
  <div class="hdr-r">
    <a class="logo" href="<?= url($exitUrl) ?>">
      <div class="logo-i"><svg viewBox="0 0 24 24" fill="none" stroke="#0b0d10" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v4M12 18v4M2 12h4M18 12h4"/></svg></div>
      <span class="logo-t">مَدار</span>
    </a>
    <span class="stitle"><?= e($session['title']) ?></span>
    <span class="tmr" id="tmr">00:00</span>
  </div>
  <div class="hdr-l">
    <button class="hb" id="wbBtn" type="button" title="تخته سفید"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5z"/></svg></button>
    <button class="lv-btn" id="leaveBtn" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg><span>خروج</span></button>
  </div>
</header>

<div class="room-wrap">
  <div class="jitsi-area" id="jitsiWrap"></div>
</div>

<!-- تخته سفید -->
<button class="wb-toggle" id="wbToggle" type="button">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5z"/></svg>
  تخته سفید
</button>

<div class="wb-panel" id="wbPanel">
  <div class="wb-inner">
    <div class="wb-hdr">
      <h3><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5z"/></svg> تخته سفید</h3>
      <button class="wb-close" id="wbClose" type="button"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg></button>
    </div>
    <div class="wb-toolbar" id="wbTools">
      <button class="wt on" data-tool="pen" title="قلم"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M17 3a2.83 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5z"/></svg></button>
      <button class="wt" data-tool="er" title="پاک‌کن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M20 20H7L3 16c-.4-.4-.4-1 0-1.4l9.6-9.6a2 2 0 0 1 2.8 0l5.2 5.2a2 2 0 0 1 0 2.8L15 18"/></svg></button>
      <button class="wt" data-tool="ln" title="خط"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="5" y1="19" x2="19" y2="5"/></svg></button>
      <button class="wt" data-tool="rc" title="مستطیل"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="3" width="18" height="18" rx="2"/></svg></button>
      <button class="wt" data-tool="ci" title="دایره"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/></svg></button>
      <div class="wd"></div>
      <div class="cd on" style="background:#333" data-color="#333"></div>
      <div class="cd" style="background:#ef5350" data-color="#ef5350"></div>
      <div class="cd" style="background:#42a5f5" data-color="#42a5f5"></div>
      <div class="cd" style="background:#66bb6a" data-color="#66bb6a"></div>
      <div class="cd" style="background:#fff;border:1px solid #ccc" data-color="#fff"></div>
      <div class="wd"></div>
      <div class="sd ss1 on" data-size="2"></div>
      <div class="sd ss2" data-size="4"></div>
      <div class="sd ss3" data-size="7"></div>
      <div class="wd"></div>
      <button class="wt" id="wbUndo" title="برگشت"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg></button>
      <button class="wt" id="wbClear" title="پاک کردن"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/></svg></button>
      <div class="wd"></div>
      <button class="wt" id="wbPdfBtn" title="افزودن PDF"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></button>
      <button class="wt" id="wbDl" title="دانلود"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg></button>
    </div>
    <div class="wb-canvas-wrap" id="wbCa">
      <canvas id="pC"></canvas>
      <canvas id="dC"></canvas>
      <div class="wb-status" id="wbStatus">آماده</div>
      <input type="file" id="pdfF" accept="application/pdf,.pdf" hidden>
    </div>
    <div class="pdf-bar" id="pdfNav">
      <button id="pdfPrev" type="button">‹</button>
      <span id="pgI">1/1</span>
      <button id="pdfNext" type="button">›</button>
      <button id="pdfClose" type="button" style="color:var(--red)">×</button>
    </div>
  </div>
</div>

<!-- Leave Modal -->
<div class="mdl-bg" id="lvMdl">
  <div class="mdl">
    <h3>خروج از کلاس</h3>
    <p><?= $isHost ? 'برای همه پایان داده شود یا فقط خارج می‌شوید؟' : 'از کلاس خارج می‌شوید؟' ?></p>
    <div class="mdl-bt">
      <?php if($isHost): ?><button class="mb rd" id="endAll" type="button">پایان برای همه</button><?php endif; ?>
      <button class="mb cn" id="leaveOnly" type="button">خروج</button>
      <button class="mb cn" id="cancelLeave" type="button">انصراف</button>
    </div>
  </div>
</div>
<div class="tts" id="tts"></div>

<script>
const ROOM = {
  sessionId: <?= $sessionId ?>,
  jitsiRoom: <?= json_encode($jitsiRoom, JSON_UNESCAPED_UNICODE) ?>,
  jitsiPassword: <?= json_encode($jitsiPassword, JSON_UNESCAPED_UNICODE) ?>,
  displayName: <?= json_encode($displayName, JSON_UNESCAPED_UNICODE) ?>,
  isHost: <?= $isHost ? 'true' : 'false' ?>,
  exitUrl: <?= json_encode(url($exitUrl), JSON_UNESCAPED_UNICODE) ?>,
  apiBase: <?= json_encode(url('api'), JSON_UNESCAPED_UNICODE) ?>,
  assetBase: <?= json_encode(url('assets').'/', JSON_UNESCAPED_UNICODE) ?>,
  csrf: <?= json_encode(csrf_token(), JSON_UNESCAPED_UNICODE) ?>
};

/* ═══ JITSI MEET ═══ */
let jitsiApi = null;
const startTs = Date.now();

function loadJitsi(){
  const script = document.createElement('script');
  script.src = 'https://meet.jit.si/external_api.js';
  script.onload = initJitsi;
  script.onerror = () => toast('بارگذاری Jitsi ناموفق بود. لطفاً صفحه را رفرش کنید.','er');
  document.head.appendChild(script);
}

function initJitsi(){
  if(!window.JitsiMeetExternalAPI){ toast('Jitsi API بارگذاری نشد','er'); return; }
  jitsiApi = new JitsiMeetExternalAPI('meet.jit.si', {
    roomName: ROOM.jitsiRoom,
    parentNode: document.getElementById('jitsiWrap'),
    width: '100%',
    height: '100%',
    lang: 'fa',
    userInfo: {
      displayName: ROOM.displayName,
    },
    configOverwrite: {
      // کیفیت بالای تصویر
      resolution: 720,
      constraints: {
        video: {
          height: { ideal: 720, max: 1080, min: 360 },
          width: { ideal: 1280, max: 1920, min: 640 },
          frameRate: { ideal: 30, max: 30 }
        }
      },
      // صدای بدون اکو و نویز
      disableAP: false,
      disableAEC: false,
      disableNS: false,
      disableAGC: false,
      disableHPF: false,
      enableNoisyMicDetection: true,
      stereo: false,
      // عملکرد
      enableLayerSuspension: true,
      channelLastN: 6,
      startWithAudioMuted: false,
      startWithVideoMuted: false,
      // ظاهر
      disableDeepLinking: true,
      hideConferenceSubject: true,
      disableInviteFunctions: true,
      disableProfile: true,
      disablePolls: true,
      disableReactions: false,
      disableSelfViewSettings: false,
      disableThirdPartyRequests: true,
      enableClosePage: false,
      enableWelcomePage: false,
      prejoinPageEnabled: false,
      // P2P فقط برای ۲ نفر (بقیه SFU)
      p2p: {
        enabled: true,
        stunServers: [
          { urls: 'stun:stun.l.google.com:19302' },
          { urls: 'stun:stun1.l.google.com:19302' }
        ]
      },
      // تنظیمات شبکه
      enableForcedReload: true,
      testing: {
        enableAv1Support: false
      }
    },
    interfaceConfigOverwrite: {
      SHOW_JITSI_WATERMARK: false,
      SHOW_WATERMARK_FOR_GUESTS: false,
      SHOW_BRAND_WATERMARK: false,
      BRAND_WATERMARK_LINK: '',
      SHOW_POWERED_BY: false,
      GENERATE_ROOMNAMES_ON_WELCOME_PAGE: false,
      DISPLAY_WELCOME_PAGE_CONTENT: false,
      DISPLAY_WELCOME_FOOTER: false,
      TOOLBAR_BUTTONS: [
        'camera', 'microphone', 'desktop', 'fullscreen',
        'hangup', 'chat', 'raisehand',
        'videoquality', 'filmstrip', 'tileview',
        'settings', 'select-background',
        'mute-everyone', 'mute-video-everyone',
        'toggle-camera'
      ],
      SETTINGS_SECTIONS: ['devices', 'language', 'moderator', 'sounds'],
      DEFAULT_BACKGROUND: '#0b0d10',
      filmStripOnly: false,
      VERTICAL_FILMSTRIP: true,
      CLOSE_PAGE_GUEST_HINT: false,
      SHOW_PROMOTIONAL_CLOSE_PAGE: false,
      RECENT_LIST_ENABLED: false,
      HIDE_INVITE_MORE_HEADER: true,
      DISABLE_JOIN_LEAVE_NOTIFICATIONS: false,
      DISABLE_FOCUS_INDICATOR: false,
      DEFAULT_REMOTE_DISPLAY_NAME: 'دانش‌آموز',
      DEFAULT_LOCAL_DISPLAY_NAME: 'شما'
    }
  });

  // پسورد اتاق اگه مشاور باشه
  if(ROOM.isHost && ROOM.jitsiPassword){
    jitsiApi.addEventListener('participantRoleChanged', function(e){
      if(e.role === 'moderator'){
        jitsiApi.executeCommand('password', ROOM.jitsiPassword);
      }
    });
  } else if(ROOM.jitsiPassword){
    jitsiApi.on('passwordRequired', function(){
      jitsiApi.executeCommand('password', ROOM.jitsiPassword);
    });
  }

  // رویدادها
  jitsiApi.addEventListener('readyToClose', function(){
    leaveRoom(false);
  });

  jitsiApi.addEventListener('videoConferenceJoined', function(){
    toast('به کلاس آنلاین خوش آمدید! 🎓','ok');
  });

  jitsiApi.addEventListener('videoConferenceLeft', function(){
    leaveRoom(false);
  });
}

/* ═══ TIMER ═══ */
function updateTimer(){
  const s = Math.floor((Date.now() - startTs)/1000);
  const m = Math.floor(s/60), sec = s%60;
  const h = Math.floor(m/60), min = m%60;
  document.getElementById('tmr').textContent = h > 0
    ? String(h).padStart(2,'0')+':'+String(min).padStart(2,'0')+':'+String(sec).padStart(2,'0')
    : String(min).padStart(2,'0')+':'+String(sec).padStart(2,'0');
}
setInterval(updateTimer, 1000);

/* ═══ LEAVE / END ═══ */
function leaveRoom(endForAll){
  if(endForAll && ROOM.isHost){
    fetch(ROOM.apiBase+'/online_room.php?action=end_session',{
      method:'POST',
      headers:{'Content-Type':'application/json','X-CSRF-Token':ROOM.csrf},
      credentials:'include',
      body:JSON.stringify({session_id:ROOM.sessionId,_csrf:ROOM.csrf})
    }).catch(()=>{});
  }
  if(jitsiApi){ try{jitsiApi.dispose()}catch(e){} }
  location.href = ROOM.exitUrl;
}

document.getElementById('leaveBtn').onclick = () => document.getElementById('lvMdl').classList.add('on');
document.getElementById('cancelLeave').onclick = () => document.getElementById('lvMdl').classList.remove('on');
document.getElementById('leaveOnly').onclick = () => leaveRoom(false);
if(document.getElementById('endAll')) document.getElementById('endAll').onclick = () => leaveRoom(true);

/* ═══ TOAST ═══ */
function toast(m,t='in'){
  const c=document.getElementById('tts'); if(!c)return;
  const d=document.createElement('div'); d.className='tt';
  const ic={ok:'✓',wn:'!',er:'×',in:'ℹ'};
  d.innerHTML=`<span style="font-weight:900;font-size:14px">${ic[t]||'ℹ'}</span><span style="font-size:12px">${m}</span>`;
  c.appendChild(d);
  setTimeout(()=>{d.classList.add('out');setTimeout(()=>d.remove(),300)},3500);
}

/* ═══ WHITEBOARD (ساده‌شده) ═══ */
const wbState = {tool:'pen', color:'#333', size:2, drawing:false, hist:[], open:false};
let pC,dC,px,dx;

function initWhiteboard(){
  pC=document.getElementById('pC'); dC=document.getElementById('dC');
  if(!pC||!dC)return;
  const wrap=document.getElementById('wbCa');
  const w=wrap.clientWidth, h=wrap.clientHeight;
  [pC,dC].forEach(c=>{c.width=w;c.height=h});
  px=pC.getContext('2d'); dx=dC.getContext('2d');
  px.fillStyle='#fff'; px.fillRect(0,0,w,h);

  dC.addEventListener('pointerdown',wbDown);
  dC.addEventListener('pointermove',wbMove);
  ['pointerup','pointercancel','pointerleave'].forEach(e=>dC.addEventListener(e,wbUp));

  // Tools
  document.querySelectorAll('#wbTools [data-tool]').forEach(b=>b.onclick=()=>{
    document.querySelectorAll('#wbTools [data-tool]').forEach(x=>x.classList.remove('on'));
    b.classList.add('on'); wbState.tool=b.dataset.tool;
  });
  document.querySelectorAll('#wbTools [data-color]').forEach(c=>c.onclick=()=>{
    document.querySelectorAll('#wbTools [data-color]').forEach(x=>x.classList.remove('on'));
    c.classList.add('on'); wbState.color=c.dataset.color;
  });
  document.querySelectorAll('#wbTools [data-size]').forEach(s=>s.onclick=()=>{
    document.querySelectorAll('#wbTools [data-size]').forEach(x=>x.classList.remove('on'));
    s.classList.add('on'); wbState.size=+s.dataset.size;
  });
  document.getElementById('wbUndo').onclick=wbUndo;
  document.getElementById('wbClear').onclick=()=>{if(confirm('تخته پاک شود؟')){saveHist();px.fillStyle='#fff';px.fillRect(0,0,pC.width,pC.height);dx.clearRect(0,0,dC.width,dC.height)}};
  document.getElementById('wbDl').onclick=()=>{try{const a=document.createElement('a');a.download='madar-board.png';const c2=document.createElement('canvas');c2.width=pC.width;c2.height=pC.height;const x2=c2.getContext('2d');x2.drawImage(pC,0,0);x2.drawImage(dC,0,0);a.href=c2.toDataURL('image/png');a.click()}catch(e){toast('دانلود تخته انجام نشد','er')}};
  document.getElementById('wbPdfBtn').onclick=()=>document.getElementById('pdfF').click();
  document.getElementById('pdfF').onchange=e=>{const f=e.target.files[0];if(f)loadPdf(f);e.target.value=''};
  document.getElementById('pdfPrev')&&(document.getElementById('pdfPrev').onclick=()=>pdfGo(wbState.pdfPage-1));
  document.getElementById('pdfNext')&&(document.getElementById('pdfNext').onclick=()=>pdfGo(wbState.pdfPage+1));
  document.getElementById('pdfClose')&&(document.getElementById('pdfClose').onclick=pdfClose);

  // Save/load whiteboard via API
  setInterval(saveBoard, 3000);
  setInterval(loadBoard, 2000);
}

function saveHist(){try{wbState.hist.push(dC.toDataURL('image/png'));if(wbState.hist.length>30)wbState.hist.shift()}catch(e){}}
function wbUndo(){if(!wbState.hist.length)return;const img=new Image();img.onload=()=>{dx.clearRect(0,0,dC.width,dC.height);dx.drawImage(img,0,0)};img.src=wbState.hist.pop()}

function pos(e){const r=dC.getBoundingClientRect();return{x:e.clientX-r.left,y:e.clientY-r.top}}
function wbDown(e){e.preventDefault();wbState.drawing=true;wbState.start=pos(e);saveHist();const p=pos(e);if(wbState.tool==='pen'||wbState.tool==='er'){dx.beginPath();dx.moveTo(p.x,p.y)}}
function wbMove(e){if(!wbState.drawing)return;e.preventDefault();const p=pos(e);if(wbState.tool==='pen'){dx.strokeStyle=wbState.color;dx.lineWidth=wbState.size;dx.lineCap='round';dx.lineJoin='round';dx.lineTo(p.x,p.y);dx.stroke()}else if(wbState.tool==='er'){dx.clearRect(p.x-wbState.size*3,p.y-wbState.size*3,wbState.size*6,wbState.size*6)}}
function wbUp(){if(!wbState.drawing)return;wbState.drawing=false;scheduleSave()}

let saveTimer=null;
function scheduleSave(){if(saveTimer)clearTimeout(saveTimer);saveTimer=setTimeout(saveBoard,500)}
async function saveBoard(){
  if(!pC||!dC)return;
  try{
    const c=document.createElement('canvas');c.width=pC.width;c.height=pC.height;
    const x=c.getContext('2d');x.drawImage(pC,0,0);x.drawImage(dC,0,0);
    const data=c.toDataURL('image/webp',.8);
    const snap=JSON.stringify({type:'image',data,ts:Date.now()});
    if(snap.length>5*1024*1024)return;
    const r=await fetch(ROOM.apiBase+'/online_room.php?action=whiteboard_save',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':ROOM.csrf},credentials:'include',body:JSON.stringify({session_id:ROOM.sessionId,snapshot:snap,_csrf:ROOM.csrf})}).then(r=>r.json()).catch(()=>null);
    if(r?.ok)document.getElementById('wbStatus').textContent='ذخیره شد';
  }catch(e){}
}
let wbVersion=0;
async function loadBoard(){
  if(wbState.drawing)return;
  try{
    const r=await fetch(ROOM.apiBase+'/online_room.php?action=whiteboard_load',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':ROOM.csrf},credentials:'include',body:JSON.stringify({session_id:ROOM.sessionId,_csrf:ROOM.csrf})}).then(r=>r.json()).catch(()=>null);
    if(!r?.ok||!r.snapshot||+r.version<=wbVersion)return;
    const o=JSON.parse(r.snapshot);
    const im=new Image();im.onload=()=>{px.fillStyle='#fff';px.fillRect(0,0,pC.width,pC.height);px.drawImage(im,0,0,pC.width,pC.height);dx.clearRect(0,0,dC.width,dC.height);wbVersion=+r.version;document.getElementById('wbStatus').textContent='همگام'};
    im.src=o.data;
  }catch(e){}
}

async function loadPdf(file){
  try{
    const pdfjs=await import(ROOM.assetBase+'js/vendor/pdf.min.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc=ROOM.assetBase+'js/vendor/pdf.worker.min.mjs';
    wbState.pdfDoc=await pdfjs.getDocument({data:await file.arrayBuffer()}).promise;
    wbState.pdfTotal=wbState.pdfDoc.numPages;wbState.pdfPage=1;
    document.getElementById('pdfNav').classList.add('on');
    await renderPdfPage(1);toast('PDF روی تخته قرار گرفت','ok');
  }catch(e){toast('PDF خوانده نشد','er')}
}
async function renderPdfPage(n){
  if(!wbState.pdfDoc)return;
  n=Math.max(1,Math.min(wbState.pdfTotal,n));wbState.pdfPage=n;
  const page=await wbState.pdfDoc.getPage(n),vp0=page.getViewport({scale:1});
  const scale=Math.min(pC.width/vp0.width,pC.height/vp0.height)*.94;
  const vp=page.getViewport({scale});
  const off=document.createElement('canvas');off.width=Math.ceil(vp.width);off.height=Math.ceil(vp.height);
  await page.render({canvasContext:off.getContext('2d'),viewport:vp}).promise;
  px.fillStyle='#fff';px.fillRect(0,0,pC.width,pC.height);
  px.drawImage(off,(pC.width-off.width)/2,(pC.height-off.height)/2);
  dx.clearRect(0,0,dC.width,dC.height);
  document.getElementById('pgI').textContent=wbState.pdfPage+'/'+wbState.pdfTotal;
}
function pdfGo(n){renderPdfPage(n)}
function pdfClose(){wbState.pdfDoc=null;document.getElementById('pdfNav').classList.remove('on');px.fillStyle='#fff';px.fillRect(0,0,pC.width,pC.height)}

// Toggle whiteboard
function toggleWB(open){
  const panel=document.getElementById('wbPanel');
  if(open===undefined) open=!panel.classList.contains('open');
  panel.classList.toggle('open',open);
  wbState.open=open;
  if(open){
    setTimeout(()=>{
      const wrap=document.getElementById('wbCa');
      const w=wrap.clientWidth, h=wrap.clientHeight;
      if(pC.width!==w||pC.height!==h){[pC,dC].forEach(c=>{c.width=w;c.height=h});px.fillStyle='#fff';px.fillRect(0,0,w,h)}
    },400);
  }
}
document.getElementById('wbToggle').onclick=()=>toggleWB();
document.getElementById('wbClose').onclick=()=>toggleWB(false);
document.getElementById('wbBtn').onclick=()=>toggleWB();

/* ═══ INIT ═══ */
loadJitsi();
initWhiteboard();
</script>
</body>
</html>
