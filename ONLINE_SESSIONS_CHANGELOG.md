# 🔧 تغییرات سیستم جلسات آنلاین مَدار

> **تاریخ**: ۲۰۲۶-۰۶-۲۹
> **نسخه**: ۱.۱ (تکمیل و رفع باگ)

---

## ✅ باگ‌های رفع‌شده

### 🔴 باگ بحرانی POST handler (`admin/online_sessions.php`)
- **مشکل**: اکشن‌های `create` و `update` داخل یک `if` مشترک بودند. بعد از `create` (که `os_flash_redirect` صدا می‌زد و در تئوری `exit` می‌کرد)، کد ادامه پیدا می‌کرد و سعی می‌کرد `update` هم بزنه. همچنین اکشن‌های `start/end/cancel/delete` بدون `elseif` بودن و همیشه اجرا میشدن.
- **اصلاح**: `create`، `update` و `start/end/cancel/delete` با `elseif` کامل جدا شدند.

### 🟡 اعلان‌ها (Notifications)
- **مشکل**: هنگام ساخت، شروع یا لغو کلاس آنلاین، هیچ اعلانی به دانش‌آموزان ارسال نمی‌شد.
- **اصلاح**: `notify()` برای هر سه حالت اضافه شد:
  - **ساخت**: «برای کلاس X دعوت شدید»
  - **شروع**: «کلاس X الان شروع شد. وارد شوید!»
  - **لغو**: «کلاس X لغو شده است»

### 🟡 متن پیامک (`includes/sms.php`)
- **مشکل**: `sms_build_meeting_message` همیشه «جلسه‌ی مشاوره» می‌نوشت، حتی برای `session_type='class'`.
- **اصلاح**: متغیر `$typeLabel` بر اساس `$sessionType` ساخته می‌شه: «کلاس درسی» یا «جلسه‌ی مشاوره».

### 🟡 پیش‌نمایش SMS (`admin/schedule_meeting.php`)
- **مشکل**: متن JS هم همیشه «جلسه‌ی مشاوره» می‌نوشت.
- **اصلاح**: نوع جلسه (`consultation`/`class`) از radio button خونده میشه.

### 🟡 CSRF Soft Mode (`api/online_room.php`)
- **مشکل**: تقریباً همه actionها (شامل `chat_send`, `whiteboard_save`, `permission_decide`, `start_session`, `end_session` و...) readOnly حساب شده بودن و CSRF لازم نداشتن.
- **اصلاح**: فقط actionهای واقعاً خواندنی (`chat_list`, `hand_list`, `whiteboard_load`, `reactions_list`, `permissions_state`, `permission_status`, `permission_list`, `session_state`) بدون CSRF مجازن.

### 🟡 کد مرده (`includes/meetings.php`)
- **مشکل**: تابع `meetings_confirm` دو بار `return $results;` داشت (خط دوم کد مرده).
- **اصلاح**: `return` تکراری حذف شد.

### 🟡 کوئری تکراری (`includes/meetings.php`)
- **مشکل**: `meetings_drafts_for_advisor` سه بار یک کوئری یکسان اجرا می‌کرد (دو تا بی‌استفاده).
- **اصلاح**: فقط یک بار اجرا میشه.

### 🟡 کد مرده (`admin/dashboard.php`)
- **مشکل**: حلقه `for` با `rand(0,0)` که هیچ کاری نمی‌کرد.
- **اصلاح**: حذف شد.

### 🟡 Viewport Accessibility (`online_room.php`)
- **مشکل**: `user-scalable=no` و `maximum-scale=1` باعث مشکل accessibility می‌شد.
- **اصلاح**: حذف شدن.

### 🟡 Whiteboard snapshot سایز (`api/online_room.php`)
- **مشکل**: `whiteboard_save` تا ۱۵MB snapshot می‌پذیرفت در حالی که `MAX_UPLOAD` ۲MB بود.
- **اصلاح**: محدودیت به ۵MB تنظیم شد.

### 🟡 مسیر kick (`assets/js/webrtc_p2p.js`)
- **مشکل**: بعد از kick، مسیر redirect به `student/online_sessions.php` hardcode بود (relative URL).
- **اصلاح**: از `this.room.exitUrl` استفاده میشه.

### 🟡 دانلود تخته (`assets/js/online_class.js`)
- **مشکل**: `downloadWB` بدون try/catch بود و در صورت نبود `toDataURL` کرش می‌کرد.
- **اصلاح**: try/catch اضافه شد با toast خطا.

---

## ✅ ویژگی‌های جدید

### 📊 داشبورد مشاور (`admin/dashboard.php`)
- بنر کلاس‌های آنلاین **LIVE** با لینک مستقیم «ورود به اتاق»
- بنر کلاس‌های **زمان‌بندی‌شده امروز** با لینک «مدیریت جلسات آنلاین»

### 📅 جلسات مشاوره دانش‌آموز (`student/meetings.php`)
- بنر کلاس‌های آنلاین **LIVE** با دکمه «ورود به اتاق کلاس»
- بنر کلاس‌های **زمان‌بندی‌شده** با وضعیت «منتظر شروع مشاور»

---

## 📝 وضعیت نهایی سیستم جلسات آنلاین

| بخش | وضعیت |
|---|---|
| بک‌اند (`includes/online_sessions.php`) | ✅ کامل |
| API اتاق (`api/online_room.php`) | ✅ کامل + اصلاح CSRF |
| API P2P (`api/online_p2p.php`) | ✅ کامل |
| اتاق آنلاین (`online_room.php`) | ✅ کامل + اصلاح viewport |
| JavaScript کلاس (`online_class.js`) | ✅ کامل + اصلاح download |
| WebRTC P2P (`webrtc_p2p.js`) | ✅ کامل + اصلاح kick URL |
| CSS (`online_class.css`) | ✅ کامل |
| پنل مشاور (`admin/online_sessions.php`) | ✅ کامل + رفع باگ POST |
| پنل دانش‌آموز (`student/online_sessions.php`) | ✅ کامل |
| داشبورد مشاور | ✅ بنر LIVE + امروز |
| داشبورد دانش‌آموز | ✅ بنر LIVE (قبلاً بود) |
| جلسات مشاوره دانش‌آموز | ✅ بنر کلاس آنلاین |
| اعلان‌ها | ✅ ساخت + شروع + لغو |
| SMS | ✅ اصلاح متن |
| لینک سایدبار | ✅ هم مشاور هم دانش‌آموز |
