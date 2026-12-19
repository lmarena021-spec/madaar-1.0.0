<?php
/**
 * مَدار — به‌روزرسان امن و دستی
 * این فایل را کنار index.php قرار دهید و پس از ورود به پنل مدیر باز کنید.
 * config/, uploads/, local/ و دیتابیس هرگز از ریپو جایگزین نمی‌شوند.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
boot_session();
require_login();
$updaterUser = current_user();
if (($updaterUser['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('فقط مدیر سامانه اجازهٔ اجرای به‌روزرسان را دارد.');
}

const UPDATER_REPO = 'lmarena021-spec/madaar-1.0.0';
const UPDATER_BRANCH = 'main';
const UPDATER_STATE = __DIR__ . '/local-update.json';
const UPDATER_BACKUPS = __DIR__ . '/_backup';
const UPDATER_MAX_ZIP_BYTES = 100 * 1024 * 1024;
const UPDATER_MAX_FILE_BYTES = 30 * 1024 * 1024;
const UPDATER_MAX_TOTAL_BYTES = 256 * 1024 * 1024;
const UPDATER_MAX_INCREMENTAL_FILES = 40;
const UPDATER_MAX_PARALLEL_BLOBS = 8;

// فایل‌ها و داده‌های نصب محلی در هیچ به‌روزرسانی دست‌کاری نمی‌شوند.
const UPDATER_GUARDED_FILES = [
    'config/config.php', 'config/local.php', '.htaccess', '.gitignore', '.dockerignore', 'storage/.gitkeep',
    'updater.php', 'local-update.json',
];
const UPDATER_GUARDED_DIRS = [
    'uploads', 'storage', '_backup', '.git', '.github', '.devcontainer', 'node_modules', 'harness', 'local', 'scripts',
];

function updater_branch(): string
{
    $candidate = trim((string)(getenv('MADAR_UPDATER_BRANCH') ?: ''));
    if ($candidate !== '' && preg_match('~^[A-Za-z0-9._/-]{1,100}$~', $candidate)
        && !str_contains($candidate, '..') && !str_contains($candidate, '//')
        && !str_starts_with($candidate, '/') && !str_ends_with($candidate, '/')) {
        return $candidate;
    }
    return UPDATER_BRANCH;
}

/** مخزن هدف (قابل تنظیم با متغیر محیطی MADAR_UPDATER_REPO) */
function updater_repo(): string
{
    $candidate = trim((string)(getenv('MADAR_UPDATER_REPO') ?: ''));
    if ($candidate !== '' && preg_match('~^[A-Za-z0-9._-]{1,100}/[A-Za-z0-9._-]{1,100}$~', $candidate)
        && !str_contains($candidate, '..')) {
        return $candidate;
    }
    return UPDATER_REPO;
}

function updater_atomic_replace(string $temp, string $target): bool
{
    if (@rename($temp, $target)) return true;
    if (is_dir($target)) return false;
    $swap = $target . '.madaar-swap-' . bin2hex(random_bytes(4));
    if (!file_exists($target) && !is_link($target)) return false;
    if (!@rename($target, $swap)) return false;
    if (@rename($temp, $target)) { @unlink($swap); return true; }
    @rename($swap, $target);
    return false;
}

function updater_progress_path(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'madaar-updater-' . hash('sha256', __DIR__) . '.json';
}

function updater_progress_read(): array
{
    $data = json_decode((string)@file_get_contents(updater_progress_path()), true);
    return is_array($data) ? $data : ['status'=>'idle','phase'=>'idle','percent'=>0,'message'=>'آمادهٔ به‌روزرسانی','downloaded_bytes'=>0,'files_done'=>0,'files_total'=>0];
}

function updater_progress_set(array $patch, bool $force = false): void
{
    static $current = null;
    static $lastWrite = 0.0;
    if ($current === null) $current = updater_progress_read();
    $oldPhase = (string)($current['phase'] ?? '');
    $newPhase = (string)($patch['phase'] ?? $oldPhase);
    if ($oldPhase === $newPhase && isset($patch['percent'], $current['percent'])) $patch['percent'] = max((float)$current['percent'], (float)$patch['percent']);
    $current = array_merge($current, $patch);
    $now = microtime(true);
    if (!$force && $now - $lastWrite < 0.25) return;
    $current['updated_at'] = gmdate(DATE_ATOM);
    $json = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return;
    $tmp = @tempnam(sys_get_temp_dir(), 'madaar-progress-');
    if ($tmp === false) return;
    if (file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return; }
    @chmod($tmp, 0600);
    if (!updater_atomic_replace($tmp, updater_progress_path())) @unlink($tmp);
    $lastWrite = $now;
}

function updater_progress_bytes(int $delta): void
{
    static $downloaded = null;
    if ($delta <= 0) return;
    if ($downloaded === null) $downloaded = (int)(updater_progress_read()['downloaded_bytes'] ?? 0);
    $downloaded += $delta;
    updater_progress_set(['downloaded_bytes'=>$downloaded]);
}

function updater_job_lock()
{
    $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'madaar-updater-' . hash('sha256', __DIR__) . '.lock';
    $handle = @fopen($path, 'c');
    if (!$handle) return false;
    if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return false; }
    return $handle;
}

function updater_save_state(array $state): void
{
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = @tempnam(__DIR__, '.madaar-state-');
    if ($tmp === false || !is_string($json) || file_put_contents($tmp, $json, LOCK_EX) === false) {
        if ($tmp !== false) @unlink($tmp);
        throw new RuntimeException('ذخیرهٔ وضعیت updater ناموفق بود.');
    }
    @chmod($tmp, 0600);
    if (!updater_atomic_replace($tmp, UPDATER_STATE)) { @unlink($tmp); throw new RuntimeException('ثبت وضعیت updater ناموفق بود.'); }
}

function updater_apply_self_update(array $release, array &$state): array
{
    $url = 'https://api.github.com/repos/' . updater_repo() . '/contents/local-update.php?ref=' . rawurlencode((string)$release['sha']);
    $response = updater_http_retry($url, null, 2 * 1024 * 1024, static function (int $delta): void { updater_progress_bytes($delta); }, [38,35]);
    if ($response['status'] !== 200 || $response['error'] !== '') {
        $details = (string)($response['error'] ?: ((json_decode($response['body'], true)['message'] ?? '') ?: ''));
        throw new RuntimeException('دریافت کد updater از commit پین‌شده ناموفق بود (HTTP ' . $response['status'] . ')' . ($details !== '' ? ': ' . $details : '.'));
    }
    $blob = json_decode($response['body'], true);
    if (!is_array($blob) || ($blob['encoding'] ?? '') !== 'base64') throw new RuntimeException('پاسخ updater از GitHub معتبر نیست.');
    $content = base64_decode((string)preg_replace('/\s+/', '', (string)($blob['content'] ?? '')), true);
    if (!is_string($content) || strlen($content) > UPDATER_MAX_FILE_BYTES) throw new RuntimeException('فایل updater خراب یا بزرگ‌تر از حد مجاز است.');
    $actualSha = sha1('blob ' . strlen($content) . "\0" . $content);
    $expectedSha = strtolower((string)($blob['sha'] ?? ''));
    if (!preg_match('/^[a-f0-9]{40}$/', $expectedSha) || !hash_equals($expectedSha, $actualSha)) throw new RuntimeException('تأیید SHA نسخهٔ جدید updater ناموفق بود.');
    updater_preflight_paths(['local-update.php'], true); // خودِ updater: استثنا از لیست محافظت برای self-update
    $currentSha = is_file(__FILE__) ? sha1('blob ' . filesize(__FILE__) . "\0" . (string)file_get_contents(__FILE__)) : '';
    $backupStamp = '';
    if (!hash_equals($currentSha, $actualSha)) {
        $backupStamp = gmdate('Y-m-d_His') . '_' . bin2hex(random_bytes(3));
        $backupDir = UPDATER_BACKUPS . '/' . $backupStamp;
        if (!@mkdir($backupDir, 0750, true) && !is_dir($backupDir)) throw new RuntimeException('ساخت مسیر پشتیبان updater ناموفق بود.');
        if (!@copy(__FILE__, $backupDir . '/local-update.php')) throw new RuntimeException('پشتیبان updater فعلی ساخته نشد؛ فایل فعلی دست‌نخورده ماند.');
        file_put_contents($backupDir . '/_manifest.json', json_encode(['created_at'=>gmdate(DATE_ATOM),'type'=>'updater-self-update','from_sha'=>$currentSha,'to_sha'=>$actualSha,'commit'=>$release['sha']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        try { updater_write_file('local-update.php', $content); }
        catch (Throwable $e) { @copy($backupDir . '/local-update.php', __FILE__); throw new RuntimeException('جایگزینی updater شکست خورد؛ نسخهٔ پشتیبان بازگردانده شد: ' . $e->getMessage(), 0, $e); }
    }
    $state['updater_commit'] = (string)$release['sha'];
    $state['updater_blob_sha'] = $actualSha;
    $state['updater_last_run'] = gmdate(DATE_ATOM);
    updater_save_state($state);
    return ['changed'=>!hash_equals($currentSha, $actualSha),'bytes'=>(int)($response['bytes'] ?? 0),'backup'=>$backupStamp,'sha'=>$actualSha];
}

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['progress'])) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(updater_progress_read(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$state = [];
if (is_file(UPDATER_STATE)) {
    $decoded = json_decode((string)file_get_contents(UPDATER_STATE), true);
    if (is_array($decoded)) $state = $decoded;
}
$installedVersion = trim((string)@file_get_contents(__DIR__ . '/VERSION')) ?: 'نامشخص';
$latestVersion = 'در حال بررسی GitHub…';
$latestCommit = '';
$syncStatus = 'وضعیت نامشخص';
$syncStatusClass = '';
$action = (string)($_POST['action'] ?? '');
$logs = [];
$error = '';
$checkError = '';
$release = null;
$applySuccess = false;
$latestMessage = '';
$latestDate = '';
$latestAuthor = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (!in_array($action, ['preview', 'apply', 'self_update'], true)) {
        http_response_code(400);
        exit('درخواست نامعتبر است.');
    }
    $jobLock = null;
    if (in_array($action, ['apply', 'self_update'], true)) {
        $jobLock = updater_job_lock();
        if ($jobLock === false) {
            $error = 'یک عملیات به‌روزرسانی دیگر در حال اجراست؛ کمی صبر کنید و دوباره تلاش کنید.';
        } else {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            updater_progress_set(['status'=>'running','phase'=>'starting','percent'=>2,'message'=>'شروع عملیات امن به‌روزرسانی','downloaded_bytes'=>0,'download_total_bytes'=>0,'files_done'=>0,'files_total'=>0,'target_version'=>'','target_commit'=>''], true);
        }
    }
    if (!function_exists('curl_init')) {
        $error = 'افزونهٔ cURL در PHP فعال نیست. در php.ini گزینهٔ extension=curl را فعال و وب‌سرور را راه‌اندازی مجدد کنید.';
        if ($jobLock) { updater_progress_set(['status'=>'failed','phase'=>'failed','message'=>$error], true); if (is_resource($jobLock)) { @flock($jobLock, LOCK_UN); @fclose($jobLock); } }
    } elseif ($error === '') {
        try {
            if ($action === 'self_update') {
                updater_progress_set(['phase'=>'metadata','percent'=>8,'message'=>'بررسی نسخه و commit هدف برای updater'], true);
                $release = updater_fetch_release((string)($state['last_commit'] ?? ''), false);
                $latestVersion = $release['version'];
                $latestCommit = $release['sha'];
                updater_progress_set(['phase'=>'download','percent'=>38,'message'=>'دریافت فایل updater و تأیید SHA'], true);
                $selfResult = updater_apply_self_update($release, $state);
                $logs[] = $selfResult['changed'] ? 'کد updater با SHA معتبر جایگزین شد.' : 'کد updater از قبل با همین نسخه هماهنگ بود؛ اطلاعات نسخه تازه‌سازی شد.';
                $logs[] = 'نسخهٔ هدف updater: ' . $release['version'] . ' · commit ' . substr($release['sha'], 0, 12);
                $logs[] = 'حجم پاسخ دریافت‌شده: ' . number_format($selfResult['bytes']) . ' بایت';
                if ($selfResult['backup'] !== '') $logs[] = 'نسخهٔ قبلی updater در _backup/' . $selfResult['backup'] . '/local-update.php نگهداری شد.';
                $logs[] = 'برای بارگذاری کامل کد تازه، صفحه پس از اتمام دوباره باز می‌شود.';
            } else {
                $release = updater_fetch_release((string)($state['last_commit'] ?? ''), $action === 'apply');
                $latestVersion = $release['version'];
                $latestCommit = $release['sha'];
                $logs[] = 'نسخهٔ نصب‌شده: ' . $installedVersion . '  ←  نسخهٔ GitHub: ' . $release['version'];
                $logs[] = 'Commit مقصد: ' . substr($release['sha'], 0, 12);
                if ($release['base_sha'] !== '') $logs[] = 'مبنای ثبت‌شده: ' . substr($release['base_sha'], 0, 12);

                if ($release['mode'] === 'current') {
                    $logs[] = 'همین commit از قبل نصب است؛ هیچ فایلی دریافت نشد.';
                } elseif ($action === 'preview') {
                    if ($release['mode'] === 'full') {
                        $logs[] = 'همگام‌سازی کامل لازم است؛ اجرای تأییدشده یک بستهٔ فشرده دانلود می‌کند.';
                        $logs[] = 'پیش‌نمایش سبک بود؛ هنوز بسته یا فایل برنامه دانلود نشده است.';
                    } else {
                        $updates = $release['updates'];
                        $deletions = $release['deletions'];
                        $logs[] = 'حالت افزایشی: فقط ' . count($updates) . ' فایل تغییرکرده/جدید و ' . count($deletions) . ' حذفِ ثبت‌شده بررسی می‌شود؛ ZIP کامل دانلود نمی‌شود.';
                        if ($release['protected']) $logs[] = 'مسیرهای محافظت‌شدهٔ نادیده‌گرفته‌شده: ' . count($release['protected']);
                        foreach (array_slice($updates, 0, 60) as $item) $logs[] = ($item['status'] === 'added' ? '+ ' : '~ ') . $item['path'];
                        foreach (array_slice($deletions, 0, 40) as $rel) $logs[] = '− ' . $rel;
                        if (count($updates) + count($deletions) > 100) $logs[] = '… فهرست برای نمایش کوتاه شده است.';
                    }
                    if (!empty($release['history'])) {
                        $logs[] = '— تغییرات اخیر شاخهٔ ' . updater_branch() . ' —';
                        foreach (array_slice($release['history'], 0, 8) as $h) {
                            $logs[] = '• ' . substr((string)$h['sha'], 0, 7) . ' · ' . $h['message'] . ($h['author'] !== '' ? ' — ' . $h['author'] : '');
                        }
                    }
                    if (in_array('local-update.php', (array)($release['protected'] ?? []), true)) {
                        $logs[] = 'نکته: خود فایل updater هم در این تغییرات هست؛ بعد از این به‌روزرسانی، دکمهٔ «به‌روزرسانی خود updater» را بزنید.';
                    }
                    $logs[] = 'پیش‌نمایش است؛ هیچ فایلی تغییر نکرد.';
                } else {
                    if ($release['mode'] === 'full' && !class_exists('ZipArchive')) {
                        throw new RuntimeException('این نصب به همگام‌سازی کامل نیاز دارد اما افزونهٔ ZIP فعال نیست. extension=zip را فعال کنید؛ به‌روزرسانی افزایشی به ZIP وابسته نیست.');
                    }
                    $result = updater_apply_release($release, $state);
                    $applySuccess = true;
                    $installedVersion = $release['version'];
                    $logs[] = 'فایل جدید: ' . $result['new'] . ' · تغییرکرده: ' . $result['changed'] . ' · حذف‌شده طبق GitHub: ' . $result['deleted'];
                    $logs[] = 'حجم فایل‌های دریافتی: ' . number_format($result['bytes']) . ' بایت';
                    $logs[] = 'به‌روزرسانی موفق بود؛ commit نصب‌شده اکنون ' . substr($release['sha'], 0, 12) . ' است.';
                    if (!empty($release['message'])) $logs[] = 'تغییرات این نسخه: ' . mb_substr((string)$release['message'], 0, 180);
                    if ($result['backup'] !== '') $logs[] = 'نسخهٔ قبلی در _backup/' . $result['backup'] . '/ پشتیبان‌گیری شد.';
                    $logs[] = 'در صورت نیاز به تغییر ساختار دیتابیس، راهنمای انتشار را بخوانید و install.php را اجرا کنید.';
                }
            }
            if ($jobLock) updater_progress_set(['status'=>'done','phase'=>'complete','percent'=>100,'message'=>$action === 'self_update' ? 'updater با موفقیت تازه‌سازی شد' : 'به‌روزرسانی برنامه با موفقیت کامل شد'], true);
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
            if ($jobLock) updater_progress_set(['status'=>'failed','phase'=>'failed','message'=>'عملیات ناموفق بود: ' . $error], true);
        } finally {
            if (is_resource($jobLock)) { @flock($jobLock, LOCK_UN); @fclose($jobLock); }
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && function_exists('curl_init')) {
    try {
        // بررسی فقط metadata/فهرست تغییرات است؛ در بازکردن صفحه هیچ فایل یا ZIP دانلود نمی‌شود.
        $release = updater_fetch_release((string)($state['last_commit'] ?? ''), false);
        $latestVersion = $release['version'];
        $latestCommit = $release['sha'];
    } catch (Throwable $ex) {
        $checkError = $ex->getMessage();
        $latestVersion = 'بررسی ناموفق';
    }
}

if ($release !== null) {
    $latestMessage = (string)($release['message'] ?? '');
    $latestDate = (string)($release['committed_at'] ?? '');
    $latestAuthor = (string)($release['author'] ?? '');
}
if ($release !== null && $error === '' && $checkError === '') {
    if ($applySuccess) {
        $syncStatus = 'به‌روز شد';
        $syncStatusClass = 'good';
    } elseif ($release['mode'] === 'current') {
        $syncStatus = 'همگام و به‌روز';
        $syncStatusClass = 'good';
    } elseif ($release['mode'] === 'full') {
        $syncStatus = 'همگام‌سازی کامل لازم';
        $syncStatusClass = 'pending';
    } else {
        $pendingCount = count($release['updates']) + count($release['deletions']);
        $syncStatus = $pendingCount . ' تغییر آماده';
        $syncStatusClass = 'pending';
    }
} elseif ($checkError !== '' || $error !== '') {
    $syncStatus = 'بررسی/به‌روزرسانی ناموفق';
    $syncStatusClass = 'failed';
}


function updater_http(string $url, ?string $saveTo = null, ?int $maxBytes = null, ?callable $onProgress = null, ?array $progressRange = null, string $accept = 'application/vnd.github+json'): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('افزونهٔ cURL در PHP فعال نیست.');
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('آماده‌سازی اتصال امن به GitHub ناموفق بود.');
    $headers = ['User-Agent: Madar-Updater', 'Accept: ' . $accept, 'X-GitHub-Api-Version: 2022-11-28'];
    $options = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TCP_KEEPALIVE => 1,
    ];
    if (defined('CURL_HTTP_VERSION_2TLS')) $options[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
    $handle = null;
    $written = 0;
    $tooLarge = false;
    if ($saveTo !== null) {
        $handle = @fopen($saveTo, 'wb');
        if (!$handle) { curl_close($ch); throw new RuntimeException('فایل موقت برای دانلود ساخته نشد.'); }
        $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use ($handle, &$written, &$tooLarge, $maxBytes, $onProgress): int {
            $length = strlen($chunk);
            if ($maxBytes !== null && $length > $maxBytes - $written) {
                $tooLarge = true;
                return 0;
            }
            $count = fwrite($handle, $chunk);
            if ($count === false) return 0;
            $written += $count;
            if ($onProgress) $onProgress($count);
            return $count;
        };
    } elseif ($maxBytes !== null) {
        $memoryBody = '';
        $tooLarge = false;
        $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use (&$memoryBody, &$tooLarge, $maxBytes, $onProgress): int {
            if (strlen($memoryBody) + strlen($chunk) > $maxBytes) { $tooLarge = true; return 0; }
            $memoryBody .= $chunk;
            if ($onProgress) $onProgress(strlen($chunk));
            return strlen($chunk);
        };
    } else {
        $options[CURLOPT_RETURNTRANSFER] = true;
    }
    if ($progressRange !== null && defined('CURLOPT_XFERINFOFUNCTION')) {
        $rangeStart = (float)($progressRange[0] ?? 0);
        $rangeSpan = (float)($progressRange[1] ?? 0);
        $options[CURLOPT_NOPROGRESS] = false;
        $options[CURLOPT_XFERINFOFUNCTION] = static function ($curl, $downloadTotal, $downloadNow) use ($rangeStart, $rangeSpan): int {
            if ($downloadTotal > 0) updater_progress_set(['percent'=>$rangeStart + $rangeSpan * min(1, $downloadNow / $downloadTotal),'download_total_bytes'=>(int)$downloadTotal]);
            return 0;
        };
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorText = curl_error($ch);
    $errorCode = curl_errno($ch);
    curl_close($ch);
    if (is_resource($handle)) fclose($handle);
    if ($tooLarge) $errorText = 'پاسخ GitHub از سقف اندازهٔ مجاز عبور کرد.';
    elseif ($errorCode !== 0 && $errorText === '') $errorText = 'خطای شبکه هنگام اتصال به GitHub.';
    $responseBody = isset($memoryBody) ? $memoryBody : (is_string($body) ? $body : '');
    $transferredBytes = $saveTo !== null ? $written : strlen($responseBody);
    return ['status' => $status, 'body' => $responseBody, 'error' => $errorText, 'bytes' => $transferredBytes];
}

function updater_http_retry(string $url, ?string $saveTo = null, ?int $maxBytes = null, ?callable $onProgress = null, ?array $progressRange = null, string $accept = 'application/vnd.github+json'): array
{
    $result = ['status'=>0,'body'=>'','error'=>'اتصال به GitHub برقرار نشد.','bytes'=>0];
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $result = updater_http($url, $saveTo, $maxBytes, $onProgress, $progressRange, $accept);
        $status = (int)$result['status'];
        $transient = $status === 0 || $status === 429 || $status >= 500;
        if (!$transient || $attempt === 2) return $result;
        usleep(($attempt + 1) * 350000);
    }
    return $result;
}

/** @return array<string,mixed> */
function updater_fetch_release(string $baseSha = '', bool $withContent = false): array
{
    if ($withContent) updater_progress_set(['phase'=>'metadata','percent'=>4,'message'=>'در حال دریافت شناسهٔ دقیق نسخه از GitHub','downloaded_bytes'=>0,'files_done'=>0,'files_total'=>0], true);
    $ref = rawurlencode(updater_branch());
    $meta = updater_http_retry('https://api.github.com/repos/' . updater_repo() . '/commits/' . $ref);
    if ($meta['status'] !== 200 || $meta['error'] !== '') {
        $details = (string)($meta['error'] ?: ((json_decode($meta['body'], true)['message'] ?? '') ?: ''));
        throw new RuntimeException('دریافت اطلاعات نسخه از GitHub ناموفق بود (HTTP ' . $meta['status'] . ')' . ($details !== '' ? ': ' . $details : '.'));
    }
    $commit = json_decode($meta['body'], true);
    $sha = strtolower((string)($commit['sha'] ?? ''));
    if (!preg_match('/^[a-f0-9]{40}$/', $sha)) throw new RuntimeException('پاسخ نسخهٔ GitHub معتبر نیست.');
    // اطلاعات «زنده» آخرین کامیت برای نمایش در رابط کاربری (بدون درخواست اضافه)
    $headInfo = is_array($commit['commit'] ?? null) ? $commit['commit'] : [];
    $headMessage = preg_replace('/\s+/u', ' ', trim((string)($headInfo['message'] ?? ''))) ?: 'بدون پیام';
    $headDate = (string)($headInfo['author']['date'] ?? ($headInfo['committer']['date'] ?? ''));
    $headAuthor = (string)($headInfo['author']['name'] ?? ($headInfo['committer']['name'] ?? ''));

    if ($withContent) updater_progress_set(['phase'=>'metadata','percent'=>10,'message'=>'نسخهٔ مقصد پیدا شد؛ در حال بررسی VERSION','target_commit'=>$sha], true);
    $versionResponse = updater_http_retry('https://api.github.com/repos/' . updater_repo() . '/contents/VERSION?ref=' . $sha);
    if ($versionResponse['status'] !== 200 || $versionResponse['error'] !== '') {
        $details = (string)($versionResponse['error'] ?: ((json_decode($versionResponse['body'], true)['message'] ?? '') ?: ''));
        throw new RuntimeException('خواندن نسخه از GitHub ناموفق بود (HTTP ' . $versionResponse['status'] . ')' . ($details !== '' ? ': ' . $details : '.'));
    }
    $versionData = json_decode($versionResponse['body'], true);
    $encodedVersion = is_array($versionData) ? (string)($versionData['content'] ?? '') : '';
    $version = trim((string)base64_decode(preg_replace('/\s+/', '', $encodedVersion), true));
    if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version)) {
        throw new RuntimeException('فایل VERSION در GitHub وجود ندارد یا قالب آن معتبر نیست.');
    }

    if ($withContent) updater_progress_set(['phase'=>'compare','percent'=>16,'message'=>'در حال مقایسهٔ فایل‌های نصب با مقصد','target_version'=>$version,'target_commit'=>$sha], true);
    $baseSha = strtolower(trim($baseSha));
    $baseValid = preg_match('/^[a-f0-9]{40}$/', $baseSha) === 1;
    $mode = 'full';
    $changeList = [];
    $history = [];
    if ($baseValid && hash_equals($baseSha, $sha)) {
        return ['version'=>$version,'sha'=>$sha,'base_sha'=>$baseSha,'mode'=>'current','updates'=>[],'deletions'=>[],'protected'=>[],'files'=>[],'download_bytes'=>0,'message'=>$headMessage,'committed_at'=>$headDate,'author'=>$headAuthor,'history'=>[]];
    }

    if ($baseValid) {
        $compare = updater_http_retry('https://api.github.com/repos/' . updater_repo() . '/compare/' . $baseSha . '...' . $sha);
        if ($compare['status'] === 200 && $compare['error'] === '') {
            $compareData = json_decode($compare['body'], true);
            if (!is_array($compareData) || !is_array($compareData['files'] ?? null)) {
                throw new RuntimeException('فهرست تغییرات GitHub ناقص یا نامعتبر است.');
            }
            $compareStatus = (string)($compareData['status'] ?? '');
            $changeList = $compareData['files'];
            foreach (array_slice(is_array($compareData['commits'] ?? null) ? $compareData['commits'] : [], 0, 12) as $hc) {
                if (!is_array($hc)) continue;
                $history[] = [
                    'sha' => strtolower((string)($hc['sha'] ?? '')),
                    'message' => preg_replace('/\s+/u', ' ', trim((string)($hc['commit']['message'] ?? ''))) ?: 'بدون پیام',
                    'date' => (string)($hc['commit']['author']['date'] ?? ''),
                    'author' => (string)($hc['commit']['author']['name'] ?? ''),
                ];
            }
            if (in_array($compareStatus, ['ahead', 'identical'], true)
                && count($changeList) < 300
                && count($changeList) <= UPDATER_MAX_INCREMENTAL_FILES) {
                $mode = 'incremental';
            }
        } elseif (!in_array($compare['status'], [404, 422], true)) {
            $details = (string)($compare['error'] ?: ((json_decode($compare['body'], true)['message'] ?? '') ?: ''));
            throw new RuntimeException('مقایسهٔ نسخه‌ها در GitHub ناموفق بود (HTTP ' . $compare['status'] . ')' . ($details !== '' ? ': ' . $details : '.'));
        }
        // تاریخچهٔ مبنا در دسترس نیست/شاخه بازنویسی شده/فهرست بسیار بزرگ است:
        // یک بستهٔ کامل و پین‌شده جایگزین می‌شود تا هیچ تغییر جا نماند.
    }

    $updates = [];
    $deletions = [];
    $protected = [];
    if ($mode === 'incremental') {
        foreach ($changeList as $change) {
            if (!is_array($change)) throw new RuntimeException('یکی از رکوردهای تغییر GitHub معتبر نیست.');
            $status = (string)($change['status'] ?? '');
            $rel = (string)($change['filename'] ?? '');
            if (!updater_valid_path($rel)) throw new RuntimeException('GitHub یک مسیر فایل ناامن یا نامعتبر برگرداند.');
            if ($status === 'renamed') {
                $previous = (string)($change['previous_filename'] ?? '');
                if ($previous !== '' && !updater_valid_path($previous)) throw new RuntimeException('مسیر قبلی فایل تغییرنام‌یافته نامعتبر است.');
                if ($previous !== '') {
                    if (updater_is_protected($previous)) $protected[] = $previous;
                    else $deletions[] = $previous;
                }
            }
            if ($status === 'removed') {
                if (updater_is_protected($rel)) $protected[] = $rel;
                else $deletions[] = $rel;
                continue;
            }
            if (updater_is_protected($rel)) { $protected[] = $rel; continue; }
            $blobSha = strtolower((string)($change['sha'] ?? ''));
            if (!preg_match('/^[a-f0-9]{40}$/', $blobSha)) throw new RuntimeException('شناسهٔ محتوای یکی از فایل‌های GitHub نامعتبر است: ' . $rel);
            $updates[] = ['path'=>$rel,'sha'=>$blobSha,'status'=>$status === 'added' ? 'added' : 'modified'];
        }
        $deletions = array_values(array_unique($deletions));
        $protected = array_values(array_unique($protected));
        $files = [];
        $downloadBytes = 0;
        if ($withContent && $updates) {
            [$files, $downloadBytes] = updater_fetch_blobs($updates, $sha);
        }
        return ['version'=>$version,'sha'=>$sha,'base_sha'=>$baseSha,'mode'=>'incremental','updates'=>$updates,'deletions'=>$deletions,'protected'=>$protected,'files'=>$files,'download_bytes'=>$downloadBytes,'message'=>$headMessage,'committed_at'=>$headDate,'author'=>$headAuthor,'history'=>$history];
    }

    if (!$withContent) {
        return ['version'=>$version,'sha'=>$sha,'base_sha'=>$baseValid ? $baseSha : '', 'mode'=>'full','updates'=>[],'deletions'=>[],'protected'=>[],'files'=>[],'download_bytes'=>0,'message'=>$headMessage,'committed_at'=>$headDate,'author'=>$headAuthor,'history'=>$history];
    }
    if (!class_exists('ZipArchive')) throw new RuntimeException('برای همگام‌سازی کامل، افزونهٔ ZIP در PHP فعال نیست. extension=zip را فعال کنید.');

    $zipPath = tempnam(sys_get_temp_dir(), 'madaar-update-');
    if ($zipPath === false) throw new RuntimeException('فایل موقت دانلود ساخته نشد.');
    try {
        updater_progress_set(['phase'=>'download','percent'=>20,'message'=>'در حال دریافت بستهٔ کامل نسخه؛ حجم دریافتی زنده محاسبه می‌شود'], true);
        $download = updater_http_retry('https://api.github.com/repos/' . updater_repo() . '/zipball/' . $sha, $zipPath, UPDATER_MAX_ZIP_BYTES, static function (int $delta): void { updater_progress_bytes($delta); }, [20,58]);
        $size = @filesize($zipPath) ?: 0;
        if ($download['status'] !== 200 || $download['error'] !== '' || $size < 100 || $size > UPDATER_MAX_ZIP_BYTES) {
            $details = (string)($download['error'] ?: '');
            throw new RuntimeException('دانلود بستهٔ کامل GitHub ناموفق بود (HTTP ' . $download['status'] . ', ' . $size . ' بایت)' . ($details !== '' ? ': ' . $details : '.'));
        }
        [$archiveFiles, $archiveVersion] = updater_read_zip($zipPath);
        if (!hash_equals($version, $archiveVersion)) throw new RuntimeException('نسخهٔ ZIP با فایل VERSION همان commit یکسان نیست؛ هیچ فایلی اعمال نشد.');
        $files = [];
        foreach ($archiveFiles as $rel => $content) {
            if (updater_is_protected($rel)) { $protected[] = $rel; continue; }
            $target = __DIR__ . '/' . $rel;
            if (is_file($target) && hash_file('sha256', $target) === hash('sha256', $content)) continue;
            $files[$rel] = $content;
            $updates[] = ['path'=>$rel,'sha'=>sha1('blob ' . strlen($content) . "\0" . $content),'status'=>is_file($target) ? 'modified' : 'added'];
        }
        return ['version'=>$version,'sha'=>$sha,'base_sha'=>$baseValid ? $baseSha : '', 'mode'=>'full','updates'=>$updates,'deletions'=>[],'protected'=>array_values(array_unique($protected)),'files'=>$files,'download_bytes'=>$size,'message'=>$headMessage,'committed_at'=>$headDate,'author'=>$headAuthor,'history'=>$history];
    } finally {
        @unlink($zipPath);
    }
}

/** @return array{0:array<string,string>,1:int} */
function updater_fetch_blobs(array $updates, string $ref): array
{
    // CDN خام گیت‌هاب: بدون سقف نرخ درخواست API و با اتصال سریع‌تر.
    // اگر دانلود خام شکست بخورد، همان فایل به‌صورت خودکار از API رسمی گرفته می‌شود.
    $rawBase = 'https://raw.githubusercontent.com/' . updater_repo() . '/' . rawurlencode($ref) . '/';
    $rawUrl = static function (array $spec) use ($rawBase): string {
        return $rawBase . implode('/', array_map('rawurlencode', explode('/', (string)$spec['path'])));
    };
    $apiBlobUrl = static function (array $spec): string {
        return 'https://api.github.com/repos/' . updater_repo() . '/git/blobs/' . $spec['sha'];
    };
    $files = [];
    $filesTotal = count($updates);
    $filesDone = 0;
    updater_progress_set(['phase'=>'download','percent'=>20,'message'=>'آماده‌سازی دریافت افزایشی فایل‌ها','files_done'=>0,'files_total'=>$filesTotal], true);
    $totalBytes = 0;
    $receivedBytes = 0;
    $responseLimit = UPDATER_MAX_FILE_BYTES;
    if (!function_exists('curl_multi_init')) {
        // Compatibility fallback for hosting environments compiled without cURL multi support.
        foreach ($updates as $spec) {
            updater_progress_set(['percent'=>20 + (int)(55 * $filesDone / max(1, $filesTotal)),'message'=>'دریافت ' . $spec['path'] . ' · فایل ' . ($filesDone + 1) . ' از ' . $filesTotal], true);
            $progressRange = [20 + (55 * $filesDone / max(1,$filesTotal)), 55 / max(1,$filesTotal)];
            $response = updater_http_retry($rawUrl($spec), null, $responseLimit, static function (int $delta): void { updater_progress_bytes($delta); }, $progressRange, 'application/vnd.github.raw');
            if ($response['status'] !== 200 || $response['error'] !== '') {
                $response = updater_http_retry($apiBlobUrl($spec), null, $responseLimit, static function (int $delta): void { updater_progress_bytes($delta); }, $progressRange, 'application/vnd.github.raw');
            }
            if ($response['status'] !== 200 || $response['error'] !== '') {
                $details = (string)($response['error'] ?: ((json_decode($response['body'], true)['message'] ?? '') ?: ''));
                throw new RuntimeException('دریافت فایل ' . $spec['path'] . ' ناموفق بود (HTTP ' . $response['status'] . ')' . ($details !== '' ? ': ' . $details : '.'));
            }
            $files[$spec['path']] = updater_decode_blob($response['body'], $spec, $totalBytes);
            $receivedBytes += strlen($response['body']);
            $filesDone++;
            updater_progress_set(['percent'=>20 + (int)(55 * $filesDone / max(1, $filesTotal)),'files_done'=>$filesDone,'message'=>'دریافت شد: ' . $spec['path'] . ' · فایل ' . $filesDone . ' از ' . $filesTotal], true);
        }
        return [$files, $receivedBytes];
    }
    $overallExpectedBytes = 0;
    $overallTransferBytes = 0;
    foreach (array_chunk($updates, UPDATER_MAX_PARALLEL_BLOBS) as $batch) {
        $batchStartDone = $filesDone;
        $batchCount = count($batch);
        $batchBasePercent = 20 + 55 * $batchStartDone / max(1,$filesTotal);
        $batchPercentSpan = 55 * $batchCount / max(1,$filesTotal);
        $batchTransferBytes = 0;
        $batchTransferTotal = 0;
        $multi = curl_multi_init();
        if ($multi === false) throw new RuntimeException('راه‌اندازی دانلود هم‌زمان فایل‌ها ناموفق بود.');
        $handles = [];
        try {
            foreach ($batch as $spec) {
                $sha = (string)$spec['sha'];
                $url = $rawUrl($spec);
                $ch = curl_init($url);
                if ($ch === false) throw new RuntimeException('آماده‌سازی دانلود فایل ناموفق بود: ' . $spec['path']);
                $buffer = (object)['body'=>'','too_large'=>false,'path'=>(string)$spec['path'],'received'=>0,'total'=>0];
                updater_progress_set(['percent'=>20 + (int)(55 * $filesDone / max(1, $filesTotal)),'message'=>'دریافت هم‌زمان فایل‌ها · ' . $spec['path'] . ' · تکمیل ' . $filesDone . ' از ' . $filesTotal]);
                $options = [
                    CURLOPT_FOLLOWLOCATION=>true, CURLOPT_MAXREDIRS=>4,
                    CURLOPT_CONNECTTIMEOUT=>20, CURLOPT_TIMEOUT=>180,
                    CURLOPT_HTTPHEADER=>['User-Agent: Madar-Updater','Accept: application/vnd.github.raw','X-GitHub-Api-Version: 2022-11-28'],
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_NOPROGRESS=>false,
                    CURLOPT_XFERINFOFUNCTION=>static function ($curl, $downloadTotal, $downloadNow) use ($buffer, &$handles, &$batchTransferBytes, &$batchTransferTotal, &$overallExpectedBytes, &$overallTransferBytes, $batchBasePercent, $batchPercentSpan, $filesDone, $filesTotal): int {
                        $buffer->total = max(0, (int)$downloadTotal);
                        $buffer->received = max(0, (int)$downloadNow);
                        $knownTotal = $overallExpectedBytes + $batchTransferTotal; $knownReceived = $overallTransferBytes + $batchTransferBytes;
                        foreach ($handles as $active) { $knownTotal += (int)$active['buffer']->total; $knownReceived += (int)$active['buffer']->received; }
                        if ($knownTotal > 0) {
                            $fraction = min(1, $knownReceived / $knownTotal);
                            updater_progress_set(['percent'=>$batchBasePercent + ($batchPercentSpan * $fraction),'download_total_bytes'=>$knownTotal,'message'=>'دریافت هم‌زمان فایل‌ها · ' . $filesDone . ' از ' . $filesTotal . ' فایل']);
                        }
                        return 0;
                    },
                    CURLOPT_WRITEFUNCTION=>static function ($curl, string $chunk) use ($buffer, $responseLimit): int {
                        if (strlen($buffer->body) + strlen($chunk) > $responseLimit) { $buffer->too_large = true; return 0; }
                        $buffer->body .= $chunk;
                        updater_progress_bytes(strlen($chunk));
                        return strlen($chunk);
                    },
                ];
                if (defined('CURL_HTTP_VERSION_2TLS')) $options[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2TLS;
                $options[CURLOPT_TCP_KEEPALIVE] = 1;
                curl_setopt_array($ch, $options);
                $multiResult = curl_multi_add_handle($multi, $ch);
                if ($multiResult !== CURLM_OK) { curl_close($ch); throw new RuntimeException('افزودن فایل به صف دانلود ناموفق بود.'); }
                $handles[] = ['handle'=>$ch,'buffer'=>$buffer,'spec'=>$spec];
            }
            do {
                $multiStatus = curl_multi_exec($multi, $running);
                if ($multiStatus !== CURLM_OK) throw new RuntimeException('ارتباط هم‌زمان با GitHub قطع شد: ' . curl_multi_strerror($multiStatus));
                if ($running > 0) {
                    $selected = curl_multi_select($multi, 1.0);
                    if ($selected === -1) usleep(10000);
                }
            } while ($running > 0);

            $failed = [];
            foreach ($handles as $entry) {
                $ch = $entry['handle'];
                $spec = $entry['spec'];
                $buffer = $entry['buffer'];
                $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                $curlCode = curl_errno($ch);
                if ($buffer->too_large) $curlError = 'پاسخ یکی از فایل‌ها از سقف اندازهٔ مجاز عبور کرد.';
                if ($status === 200 && $curlCode === 0 && $curlError === '') {
                    $files[(string)$spec['path']] = updater_decode_blob($buffer->body, $spec, $totalBytes);
                    $receivedBytes += strlen($buffer->body);
                    $batchTransferBytes += strlen($buffer->body);
                    $batchTransferTotal += strlen($buffer->body);
                    $filesDone++;
                    updater_progress_set(['percent'=>20 + (int)(55 * $filesDone / max(1, $filesTotal)),'files_done'=>$filesDone,'message'=>'تأیید SHA و دریافت شد: ' . $spec['path'] . ' · فایل ' . $filesDone . ' از ' . $filesTotal], true);
                    continue;
                }
                $failed[] = ['spec'=>$spec, 'status'=>$status, 'error'=>$curlError, 'body'=>$buffer->body];
            }
            // فالبک امن: اگر دانلود خام (CDN) ناموفق بود، همان فایل از API رسمی گیت‌هاب گرفته می‌شود.
            foreach ($failed as $fail) {
                $spec = $fail['spec'];
                $response = updater_http_retry($apiBlobUrl($spec), null, $responseLimit, static function (int $delta): void { updater_progress_bytes($delta); }, null, 'application/vnd.github.raw');
                if ($response['status'] !== 200 || $response['error'] !== '') {
                    $details = (string)($fail['error'] ?: ($response['error'] ?: ((json_decode((string)$response['body'], true)['message'] ?? ((json_decode((string)$fail['body'], true)['message'] ?? ''))) ?: '')));
                    throw new RuntimeException('دریافت فایل ' . $spec['path'] . ' ناموفق بود (HTTP ' . (($response['status'] ?: 0) ?: $fail['status']) . ')' . ($details !== '' ? ': ' . $details : '.'));
                }
                $content = $response['body'];
                $files[(string)$spec['path']] = updater_decode_blob($content, $spec, $totalBytes);
                $receivedBytes += strlen($content);
                $batchTransferBytes += strlen($content);
                $batchTransferTotal += strlen($content);
                $filesDone++;
                updater_progress_set(['percent'=>20 + (int)(55 * $filesDone / max(1, $filesTotal)),'files_done'=>$filesDone,'message'=>'دریافت از مسیر جایگزین: ' . $spec['path'] . ' · فایل ' . $filesDone . ' از ' . $filesTotal], true);
            }
            $overallExpectedBytes += $batchTransferTotal;
            $overallTransferBytes += $batchTransferBytes;
            updater_progress_set(['download_total_bytes'=>$overallExpectedBytes,'downloaded_bytes'=>$overallTransferBytes,'percent'=>20 + (55 * $filesDone / max(1,$filesTotal))], true);
        } finally {
            foreach ($handles as $entry) {
                @curl_multi_remove_handle($multi, $entry['handle']);
                @curl_close($entry['handle']);
            }
            curl_multi_close($multi);
        }
    }
    return [$files, $receivedBytes];
}

function updater_decode_blob(string $content, array $spec, int &$totalBytes): string
{
    if (strlen($content) > UPDATER_MAX_FILE_BYTES || (isset($spec['size']) && (int)$spec['size'] !== strlen($content))) {
        throw new RuntimeException('اندازهٔ فایل با اطلاعات GitHub همخوان نیست: ' . $spec['path']);
    }
    $totalBytes += strlen($content);
    if ($totalBytes > UPDATER_MAX_TOTAL_BYTES) throw new RuntimeException('حجم فایل‌های تغییرکرده از سقف امن updater بیشتر است.');
    $actualSha = sha1('blob ' . strlen($content) . "\0" . $content);
    if (!hash_equals((string)$spec['sha'], $actualSha)) throw new RuntimeException('تأیید صحت SHA فایل ناموفق بود؛ فایل اعمال نشد: ' . $spec['path']);
    return $content;
}

function updater_apply_release(array $release, array &$state): array
{
    $files = $release['files'];
    $writePaths = array_keys($files);
    $deletions = [];
    foreach ($release['deletions'] as $rel) if (is_file(__DIR__ . '/' . $rel)) $deletions[] = $rel;
    $newCount = 0;
    $changedCount = 0;
    foreach ($writePaths as $rel) {
        if (is_file(__DIR__ . '/' . $rel)) $changedCount++;
        else $newCount++;
    }
    if (in_array('local-update.php', $writePaths, true)) {
        $writePaths = array_values(array_diff($writePaths, ['local-update.php']));
        $writePaths[] = 'local-update.php'; // خود updater همیشه آخرین فایل نوشته می‌شود.
    }
    $operations = array_values(array_unique(array_merge($writePaths, $deletions)));
    $operationTotal = count($operations);
    $operationDone = 0;
    if ($operationTotal > 0) updater_progress_set(['phase'=>'apply','percent'=>78,'message'=>'دانلود و تأیید فایل‌ها تمام شد؛ آماده‌سازی پشتیبان','files_done'=>0,'files_total'=>$operationTotal], true);
    if ($operations) updater_preflight_paths($operations);

    $stamp = '';
    $backupMap = [];
    if ($operations) {
        $stamp = gmdate('Y-m-d_His') . '_' . bin2hex(random_bytes(3));
        $backupDir = UPDATER_BACKUPS . '/' . $stamp;
        if (!@mkdir($backupDir, 0750, true) && !is_dir($backupDir)) throw new RuntimeException('پوشهٔ پشتیبان ساخته نشد؛ دسترسی نوشتن پوشهٔ اصلی را بررسی کنید.');
        foreach ($operations as $rel) {
            $src = __DIR__ . '/' . $rel;
            if (!is_file($src)) continue;
            $dst = $backupDir . '/' . $rel;
            if (!@mkdir(dirname($dst), 0750, true) && !is_dir(dirname($dst))) throw new RuntimeException('ساخت مسیر پشتیبان ناموفق بود: ' . $rel);
            if (!@copy($src, $dst)) throw new RuntimeException('پشتیبان‌گیری ناموفق بود؛ هیچ فایلی تغییر نکرد: ' . $rel);
            $backupMap[$rel] = $dst;
        }
        $backupManifest = [
            'created_at'=>gmdate(DATE_ATOM),'repository'=>UPDATER_REPO,'branch'=>updater_branch(),
            'from_commit'=>(string)($state['last_commit'] ?? ''),'to_commit'=>$release['sha'],'version'=>$release['version'],
            'written_files'=>$writePaths,'deleted_files'=>$deletions,'backed_up_files'=>array_keys($backupMap),
        ];
        $json = json_encode($backupManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($backupDir . '/_manifest.json', $json, LOCK_EX) === false) throw new RuntimeException('فهرست پشتیبان ذخیره نشد؛ به‌روزرسانی لغو شد.');

        $attempted = [];
        try {
            foreach ($writePaths as $rel) {
                $attempted[] = $rel;
                updater_write_file($rel, $files[$rel]);
                $operationDone++;
                updater_progress_set(['phase'=>'apply','percent'=>78 + (int)(19 * $operationDone / max(1,$operationTotal)),'files_done'=>$operationDone,'files_total'=>$operationTotal,'message'=>'اعمال فایل: ' . $rel . ' · ' . $operationDone . ' از ' . $operationTotal], true);
            }
            foreach ($deletions as $rel) {
                $attempted[] = $rel;
                if (is_file(__DIR__ . '/' . $rel) && !@unlink(__DIR__ . '/' . $rel)) throw new RuntimeException('حذف فایل حذف‌شده در GitHub ناموفق بود: ' . $rel);
                $operationDone++;
                updater_progress_set(['phase'=>'apply','percent'=>78 + (int)(19 * $operationDone / max(1,$operationTotal)),'files_done'=>$operationDone,'files_total'=>$operationTotal,'message'=>'اعمال حذف: ' . $rel . ' · ' . $operationDone . ' از ' . $operationTotal], true);
            }
        } catch (Throwable $writeError) {
            foreach (array_reverse(array_unique($attempted)) as $rel) {
                $target = __DIR__ . '/' . $rel;
                if (isset($backupMap[$rel])) {
                    $old = @file_get_contents($backupMap[$rel]);
                    if (is_string($old)) { try { updater_write_file($rel, $old); } catch (Throwable $ignored) {} }
                } elseif (is_file($target)) {
                    @unlink($target);
                }
            }
            throw new RuntimeException('اعمال تغییرات کامل نشد؛ فایل‌های نوشته‌شده تا حد امکان rollback شدند. علت: ' . $writeError->getMessage(), 0, $writeError);
        }
    }

    $state['previous_commit'] = (string)($state['last_commit'] ?? '');
    $state['previous_version'] = (string)($state['last_version'] ?? '');
    $state['last_run'] = gmdate(DATE_ATOM);
    $state['last_commit'] = $release['sha'];
    $state['last_version'] = $release['version'];
    $stateJson = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stateTemp = @tempnam(__DIR__, '.madaar-state-');
    if ($stateTemp === false || !is_string($stateJson) || file_put_contents($stateTemp, $stateJson, LOCK_EX) === false) {
        if ($stateTemp !== false) @unlink($stateTemp);
        throw new RuntimeException('فایل‌ها اعمال شدند اما ثبت commit نصب‌شده ناموفق بود؛ اجرای بعدی امن است ولی ممکن است دوباره همگام‌سازی کامل لازم شود.');
    }
    @chmod($stateTemp, 0600);
    if (!updater_atomic_replace($stateTemp, UPDATER_STATE)) {
        @unlink($stateTemp);
        throw new RuntimeException('فایل‌ها اعمال شدند اما ثبت وضعیت updater ناموفق بود؛ اجرای بعدی امن است ولی ممکن است دوباره همگام‌سازی کامل لازم شود.');
    }
    return ['new'=>$newCount,'changed'=>$changedCount,'deleted'=>count($deletions),'bytes'=>(int)$release['download_bytes'],'backup'=>$stamp];
}

function updater_valid_path(string $rel): bool
{
    if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, "\0") || str_contains($rel, '\\') || str_contains($rel, ':')) return false;
    $parts = explode('/', $rel);
    foreach ($parts as $part) if ($part === '' || $part === '.' || $part === '..') return false;
    return true;
}

/** @return array{0:array<string,string>,1:string} */
function updater_read_zip(string $zipPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) throw new RuntimeException('بستهٔ ZIP خراب یا ناخواناست.');
    try {
        if ($zip->numFiles < 1 || $zip->numFiles > 20000) throw new RuntimeException('تعداد فایل‌های بسته نامعتبر است.');
        $root = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            if (str_contains($entry, '/')) { $root = substr($entry, 0, strpos($entry, '/') + 1); break; }
        }
        if ($root === '') throw new RuntimeException('ساختار ZIP گیت‌هاب شناخته نشد.');
        $files = [];
        $totalBytes = 0;
        foreach (range(0, $zip->numFiles - 1) as $i) {
            $entry = (string)$zip->getNameIndex($i);
            if (!str_starts_with($entry, $root)) throw new RuntimeException('مسیر فایل خارج از پوشهٔ اصلی بسته است.');
            $rel = substr($entry, strlen($root));
            if ($rel === '' || str_ends_with($rel, '/')) continue;
            $rel = str_replace('\\', '/', $rel);
            if (!updater_valid_path($rel)) throw new RuntimeException('بسته شامل مسیر فایل ناامن است.');
            $opsys = 0; $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
                $kind = ($attributes >> 16) & 0170000;
                if ($kind === 0120000) throw new RuntimeException('لینک نمادین در بسته پذیرفته نمی‌شود.');
            }
            $stat = $zip->statIndex($i);
            $entrySize = (int)($stat['size'] ?? 0);
            $totalBytes += $entrySize;
            if ($entrySize > UPDATER_MAX_FILE_BYTES || $totalBytes > UPDATER_MAX_TOTAL_BYTES) {
                throw new RuntimeException('اندازهٔ بازشدهٔ بسته از سقف ایمن بیشتر است.');
            }
            $content = $zip->getFromIndex($i);
            if (!is_string($content)) throw new RuntimeException('خواندن فایل ZIP ناموفق بود: ' . $rel);
            $files[$rel] = $content;
        }
        $version = trim((string)($files['VERSION'] ?? ''));
        if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version)) {
            throw new RuntimeException('فایل VERSION در نسخهٔ GitHub وجود ندارد یا قالب آن معتبر نیست.');
        }
        return [$files, $version];
    } finally {
        $zip->close();
    }
}

function updater_is_protected(string $rel): bool
{
    if (in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), ['db', 'sqlite', 'sqlite3'], true)) return true;
    if (in_array($rel, UPDATER_GUARDED_FILES, true)) return true;
    foreach (UPDATER_GUARDED_DIRS as $dir) {
        if ($rel === $dir || str_starts_with($rel, $dir . '/')) return true;
    }
    return false;
}

function updater_preflight_paths(array $paths, bool $allowGuarded = false): void
{
    $root = realpath(__DIR__);
    if ($root === false || !is_writable($root)) throw new RuntimeException('پوشهٔ اصلی برنامه قابل نوشتن نیست.');
    foreach ($paths as $rel) {
        if (!updater_valid_path($rel)) throw new RuntimeException('مسیر مقصد نامعتبر است: ' . $rel);
        if (!$allowGuarded && updater_is_protected($rel)) throw new RuntimeException('تلاش برای جایگزینی مسیر محافظت‌شده رد شد.');
        $parts = explode('/', $rel);
        $walk = $root;
        foreach ($parts as $index => $part) {
            $walk .= DIRECTORY_SEPARATOR . $part;
            if (is_link($walk)) throw new RuntimeException('مسیر دارای symlink است و برای ایمنی به‌روزرسانی لغو شد: ' . $rel);
            if ($index < count($parts) - 1 && file_exists($walk) && !is_dir($walk)) {
                throw new RuntimeException('در مسیر فایل، یک فایل به‌جای پوشه وجود دارد: ' . $rel);
            }
        }
        $parent = dirname($root . DIRECTORY_SEPARATOR . $rel);
        if (is_dir($parent) && !is_writable($parent)) throw new RuntimeException('دسترسی نوشتن این پوشه کافی نیست: ' . $rel);
        $target = $root . DIRECTORY_SEPARATOR . $rel;
        if (file_exists($target) && !is_file($target)) throw new RuntimeException('مسیر مقصد فایل نیست یا قابل‌استفاده نیست: ' . $rel);
        if (is_file($target) && !is_writable($target)) throw new RuntimeException('دسترسی نوشتن فایل کافی نیست: ' . $rel);
    }
}

function updater_write_file(string $rel, string $content): void
{
    $target = __DIR__ . '/' . $rel;
    $parent = dirname($target);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
        throw new RuntimeException('ساخت پوشهٔ مقصد ناموفق بود: ' . $rel);
    }
    $tmp = @tempnam($parent, '.madaar-update-');
    if ($tmp === false) throw new RuntimeException('ساخت فایل موقت ناموفق بود: ' . $rel);
    try {
        if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) throw new RuntimeException('نوشتن فایل ناموفق بود: ' . $rel);
        $mode = is_file($target) ? (fileperms($target) & 0777) : 0644;
        @chmod($tmp, $mode);
        if (!@rename($tmp, $target)) {
            if (is_file($target) && !@unlink($target)) throw new RuntimeException('جایگزینی فایل ناموفق بود: ' . $rel);
            if (!@rename($tmp, $target)) throw new RuntimeException('جایگزینی فایل ناموفق بود: ' . $rel);
        }
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="dark">
<title>به‌روزرسان مَدار</title>
<style>
@font-face{font-family:'Vazirmatn';src:url('assets/fonts/Vazirmatn.woff2') format('woff2');font-weight:100 900;font-style:normal;font-display:swap}
:root{color-scheme:dark;--bg:#0a0f16;--card:#121a25;--card2:#0e151f;--line:#243141;--text:#eef3f8;--muted:#93a3b4;--gold:#e2b84b;--gold2:#f4d988;--green:#5bce91;--red:#ff7d7d;--blue:#7cc0f5;--sage:#7fb79a;--rlg:20px;--rmd:14px;--shadow:0 22px 60px rgba(0,0,0,.35)}
*{box-sizing:border-box}
body{margin:0;padding:28px 18px;min-height:100vh;background:radial-gradient(1000px 520px at 88% -12%,rgba(226,184,75,.11),transparent 60%),radial-gradient(900px 520px at 8% -4%,rgba(124,192,245,.10),transparent 55%),radial-gradient(760px 700px at 50% 122%,rgba(127,183,154,.08),transparent 62%),var(--bg);color:var(--text);font:15px/1.85 'Vazirmatn',system-ui,-apple-system,'Segoe UI',Tahoma,sans-serif}
.wrap{width:min(900px,100%);margin:0 auto}
header.top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:18px;flex-wrap:wrap;animation:fadeDown .5s ease both}
.brand{display:flex;align-items:center;gap:14px}
.brand img{width:48px;height:48px;filter:drop-shadow(0 5px 16px rgba(226,184,75,.35))}
.brand h1{margin:0;font-size:clamp(1.35rem,3vw,1.9rem);font-weight:900;letter-spacing:-.01em}
.brand .sub{color:var(--muted);font-size:.85rem}
.badge{border:1px solid #6d5c31;background:linear-gradient(135deg,#3a3018,#2c2512);color:var(--gold2);border-radius:999px;padding:6px 15px;font-size:.8rem;font-weight:800;white-space:nowrap;box-shadow:0 0 20px rgba(226,184,75,.14)}
.card{background:linear-gradient(155deg,rgba(255,255,255,.04),transparent 45%),var(--card);border:1px solid var(--line);border-radius:var(--rlg);padding:20px 22px;margin:14px 0;box-shadow:var(--shadow);position:relative;overflow:hidden;animation:fadeUp .5s ease both}
.card:nth-of-type(2){animation-delay:.06s}.card:nth-of-type(3){animation-delay:.12s}.card:nth-of-type(4){animation-delay:.18s}
.card::before{content:"";position:absolute;inset:0 0 auto 0;height:1px;background:linear-gradient(90deg,transparent,rgba(255,255,255,.16),transparent)}
.card h2{margin:0 0 12px;font-size:1rem;display:flex;align-items:center;gap:8px;font-weight:900}
.versions{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.version{border:1px solid var(--line);background:var(--card2);border-radius:var(--rmd);padding:13px 15px;min-width:0;transition:border-color .2s}
.version:hover{border-color:#33465c}
.version span{display:block;color:var(--muted);font-size:.76rem;margin-bottom:2px}
.version strong{font-size:1.12rem;font-weight:900;display:block;overflow-wrap:anywhere}
.version code{direction:ltr;display:block;color:#c7d6e4;font-size:.7rem;overflow-wrap:anywhere;margin-top:3px}
.sync.good{color:var(--green)}.sync.pending{color:var(--gold)}.sync.failed{color:var(--red)}
.live{display:flex;gap:14px;align-items:flex-start;border-color:rgba(124,192,245,.30);background:linear-gradient(120deg,rgba(124,192,245,.09),rgba(255,255,255,.015))}
.live .lic{flex:0 0 auto;width:42px;height:42px;border-radius:13px;display:grid;place-items:center;background:rgba(124,192,245,.14);border:1px solid rgba(124,192,245,.32);font-size:1.15rem}
.live .msg{font-weight:800;font-size:.97rem;line-height:1.75;overflow-wrap:anywhere}
.live .meta{color:var(--muted);font-size:.78rem;display:flex;gap:14px;flex-wrap:wrap;margin-top:5px;align-items:center}
.live .meta code{direction:ltr;color:#9fc6e8;background:#0d1520;border:1px solid var(--line);border-radius:7px;padding:1px 8px;font-size:.72rem}
.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:6px}
.btn{border:0;border-radius:12px;padding:12px 20px;font:inherit;font-weight:800;cursor:pointer;transition:transform .15s,filter .15s,box-shadow .15s;display:inline-flex;align-items:center;justify-content:center;gap:9px}
.btn:hover{transform:translateY(-2px);filter:brightness(1.08)}
.btn:active{transform:translateY(0)}
.btn:disabled{opacity:.65;cursor:wait;transform:none;filter:saturate(.6)}
.btn:focus-visible{outline:3px solid #fff7;outline-offset:2px}
.primary{background:linear-gradient(135deg,#f3d574,var(--gold));color:#241a05;box-shadow:0 10px 26px rgba(226,184,75,.22)}
.secondary{background:#253345;color:var(--text);border:1px solid #33465c}
.ghost{background:transparent;color:#bcd0e2;border:1px solid var(--line)}
.self{background:linear-gradient(135deg,#1f3d4d,#162a36);color:#c9eaff;border:1px solid rgba(124,192,245,.30)}
.btn svg{width:18px;height:18px}
.danger-note{border-right:3px solid var(--gold);padding:10px 14px;background:rgba(226,184,75,.07);border-radius:10px;font-size:.87rem;color:#e8dcc0;margin:14px 0 4px;line-height:1.9}
.note,.small{color:var(--muted);font-size:.82rem}
.log{margin:10px 0 0;white-space:pre-wrap;overflow-wrap:anywhere;background:#0a1017;border:1px solid var(--line);border-radius:12px;padding:14px 16px;font:12.5px/1.85 ui-monospace,SFMono-Regular,monospace;direction:ltr;text-align:left;color:#d6e2ee;max-height:360px;overflow:auto}
.log.error{border-color:#7a3c44;color:#ffd9d9}
.ok{color:var(--green)}
a{color:var(--blue)}
.timeline{display:grid;gap:9px}
.tl-row{display:flex;gap:12px;align-items:center;background:var(--card2);border:1px solid var(--line);border-radius:12px;padding:11px 14px;font-size:.84rem;flex-wrap:wrap}
.tl-row .dot{width:9px;height:9px;border-radius:50%;background:var(--sage);box-shadow:0 0 0 4px rgba(127,183,154,.13);flex:0 0 auto}
.tl-row b{font-weight:800}
.tl-row code{direction:ltr;color:#a9c3d8;font-size:.74rem}
.tl-row .when{margin-inline-start:auto;color:var(--muted);font-size:.75rem;white-space:nowrap}
.progress-card{margin-top:14px;padding:18px;border:1px solid rgba(124,192,245,.30);border-radius:16px;background:linear-gradient(145deg,rgba(31,64,86,.38),rgba(12,19,27,.94));box-shadow:inset 0 1px rgba(255,255,255,.04);transition:box-shadow .3s,border-color .3s}
.progress-card[hidden]{display:none!important}
.progress-card[data-state=done]{border-color:rgba(91,206,145,.45);box-shadow:0 0 0 1px rgba(91,206,145,.18),0 14px 40px rgba(91,206,145,.10)}
.progress-card[data-state=failed]{border-color:rgba(255,125,125,.45)}
.progress-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}
.progress-title{display:flex;align-items:center;gap:9px;font-weight:900}
.progress-pulse{width:10px;height:10px;border-radius:50%;background:#70cfff;box-shadow:0 0 0 5px rgba(112,207,255,.12);animation:pulse 1.3s ease-in-out infinite}
.progress-card[data-state=done] .progress-pulse{background:var(--green);animation:none;box-shadow:0 0 0 5px rgba(91,206,145,.14)}
.progress-card[data-state=failed] .progress-pulse{background:var(--red);animation:none;box-shadow:0 0 0 5px rgba(255,125,125,.14)}
.progress-percent{font-variant-numeric:tabular-nums;color:#bfe9ff;font-weight:900;font-size:.95rem}
.progress-track{height:11px;overflow:hidden;border:1px solid rgba(255,255,255,.07);border-radius:999px;background:#080e14;box-shadow:inset 0 2px 5px #0008}
.progress-fill{width:0;height:100%;border-radius:inherit;background:linear-gradient(90deg,#53a9d0,#72d7d1 55%,#e6c471);box-shadow:0 0 16px rgba(92,200,225,.35);transition:width .3s cubic-bezier(.2,.75,.25,1);background-size:200% 100%;animation:flow 2.2s linear infinite}
.progress-card[data-state=done] .progress-fill{background:linear-gradient(90deg,#3fae76,#5bce91);animation:none}
.progress-message{margin:10px 0 0;color:#d4e2eb;font-size:.84rem}
.progress-details{display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px;margin-top:6px;color:var(--muted);font-size:.73rem;font-variant-numeric:tabular-nums}
.progress-error{color:#ffb0b0}
.progress-card[data-state=failed] .progress-message{color:var(--red)}
.action-result{margin-top:12px;white-space:pre-wrap;font-size:.86rem;line-height:1.9}
.action-result:empty{display:none}
.meta-line{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0 2px}
@keyframes pulse{50%{opacity:.4;transform:scale(.8)}}
@keyframes flow{to{background-position:-200% 0}}
@keyframes fadeUp{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}
@keyframes fadeDown{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:none}}
@media(max-width:640px){body{padding:16px 12px}.versions{grid-template-columns:repeat(2,minmax(0,1fr))}.card{padding:16px}.actions .btn{width:100%}.tl-row .when{margin-inline-start:0;width:100%}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style>
</head>
<body>
<main class="wrap">
  <header class="top">
    <div class="brand">
      <img src="assets/img/logo.svg" alt="" onerror="this.style.display='none'">
      <div><h1>به‌روزرسان مَدار</h1><div class="sub">دریافت امن و سریع از GitHub · فقط برای مدیر سامانه</div></div>
    </div>
    <span class="badge">نسخهٔ <?= $e($installedVersion) ?></span>
  </header>

  <section class="card">
    <div class="versions">
      <div class="version"><span>نسخهٔ نصب‌شده</span><strong><?= $e($installedVersion) ?></strong></div>
      <div class="version"><span>نسخهٔ آمادهٔ دریافت</span><strong><?= $e($latestVersion) ?></strong></div>
      <div class="version"><span>وضعیت همگام‌سازی</span><strong class="sync <?= $e($syncStatusClass) ?>"><?= $e($syncStatus) ?></strong><code>نصب: <?= $e(substr((string)($state['last_commit'] ?? 'ثبت‌نشده'),0,12)) ?></code><code>هدف: <?= $e($latestCommit !== '' ? substr($latestCommit,0,12) : '—') ?></code></div>
      <div class="version"><span>کانال انتشار</span><strong style="font-size:.95rem">GitHub</strong><code><?= $e(updater_repo()) ?></code><code><?= $e(updater_branch()) ?></code></div>
    </div>
    <div class="meta-line">
      <span class="chip"><i></i> بررسی خودکار از GitHub</span>
      <span class="chip">کد updater: <?= $e(substr((string)($state['updater_blob_sha'] ?? 'ثبت‌نشده'),0,12)) ?></span>
      <button class="btn ghost" type="button" style="padding:6px 14px;font-size:.8rem" onclick="location.reload()">بررسی دوباره ↻</button>
    </div>
    <p class="danger-note">ابتدا «پیش‌نمایش تغییرات» را ببینید، سپس به‌روزرسانی کنید. دریافت افزایشی فقط فایل‌های تغییرکرده را می‌گیرد (از CDN سریع گیت‌هاب) و همه چیز با SHA تأیید می‌شود. پیکربندی، دیتابیس و uploads هرگز دست نمی‌خورند و نسخهٔ قبلی هر فایل پشتیبان می‌شود.</p>
    <div class="actions">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="preview"><button class="btn secondary" type="submit">پیش‌نمایش تغییرات</button></form>
      <form method="post" data-async-update onsubmit="return confirm('فایل‌های برنامه با نسخهٔ GitHub جایگزین شوند؟ قبل از ادامه مطمئن شوید پشتیبان دیتابیس دارید.');"><?= csrf_field() ?><input type="hidden" name="action" value="apply"><button class="btn primary" type="submit">دریافت و به‌روزرسانی برنامه</button></form>
      <form method="post" data-async-update><?= csrf_field() ?><input type="hidden" name="action" value="self_update"><button class="btn self" type="submit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7v5h-5"/><path d="M4 17v-5h5"/><path d="M6.1 9A7 7 0 0 1 18 6l2 2M4 16l2 2a7 7 0 0 0 11.9-3"/></svg>به‌روزرسانی خود updater</button></form>
    </div>
    <div class="progress-card" id="operationProgress" data-state="running" role="status" aria-live="polite" hidden>
      <div class="progress-head"><div class="progress-title"><i class="progress-pulse" aria-hidden="true"></i><span id="progressTitle">عملیات به‌روزرسانی</span></div><span class="progress-percent" id="progressPercent">۰٪</span></div>
      <div class="progress-track" role="progressbar" aria-label="پیشرفت به‌روزرسانی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="progress-fill" id="progressFill"></div></div>
      <p class="progress-message" id="progressMessage">آماده‌سازی…</p>
      <div class="progress-details"><span id="progressBytes">۰ بایت دریافت‌شده</span><span id="progressSpeed"></span><span id="progressFiles"></span></div>
    </div>
    <div class="action-result" id="actionResult" aria-live="polite"></div>
  </section>

  <?php if ($latestMessage !== ''): ?>
  <section class="card live">
    <div class="lic">🚀</div>
    <div style="min-width:0">
      <div class="msg"><?= $e($latestMessage) ?></div>
      <div class="meta">
        <?php if ($latestAuthor !== ''): ?><span>✍ <?= $e($latestAuthor) ?></span><?php endif ?>
        <?php if ($latestDate !== ''): ?><span class="when" data-ts="<?= $e($latestDate) ?>"></span><?php endif ?>
        <code><?= $e(substr((string)$latestCommit,0,10)) ?></code>
      </div>
    </div>
  </section>
  <?php endif ?>

  <?php if (!empty($state['last_run'])): ?>
  <section class="card">
    <h2>🕐 تاریخچهٔ به‌روزرسانی</h2>
    <div class="timeline">
      <div class="tl-row"><span class="dot"></span><span>آخرین به‌روزرسانی برنامه: <b><?= $e((string)($state['last_version'] ?? '')) ?></b></span><code><?= $e(substr((string)($state['last_commit'] ?? ''),0,12)) ?></code><span class="when" data-ts="<?= $e((string)$state['last_run']) ?>"></span></div>
      <?php if (!empty($state['previous_version'])): ?><div class="tl-row"><span class="dot" style="background:#7cc0f5;box-shadow:0 0 0 4px rgba(124,192,245,.13)"></span><span>نسخهٔ قبلی: <b><?= $e((string)$state['previous_version']) ?></b></span><code><?= $e(substr((string)($state['previous_commit'] ?? ''),0,12)) ?></code></div><?php endif ?>
      <?php if (!empty($state['updater_last_run'])): ?><div class="tl-row"><span class="dot" style="background:#e2b84b;box-shadow:0 0 0 4px rgba(226,184,75,.13)"></span><span>تازه‌سازی خود updater</span><code><?= $e(substr((string)($state['updater_commit'] ?? ''),0,12)) ?></code><span class="when" data-ts="<?= $e((string)$state['updater_last_run']) ?>"></span></div><?php endif ?>
    </div>
  </section>
  <?php endif ?>

  <?php if ($checkError !== ''): ?><section class="card" role="status"><b style="color:var(--red)">بررسی GitHub ناموفق بود</b><pre class="log error"><?= $e($checkError) ?></pre></section><?php endif ?>
  <?php if ($error !== ''): ?><section class="card" role="alert" data-server-error><b style="color:var(--red)">به‌روزرسانی انجام نشد</b><pre class="log error"><?= $e($error) ?></pre></section><?php endif ?>
  <?php if ($logs): ?><section class="card" data-server-log><b><?= $action === 'preview' ? 'گزارش پیش‌نمایش' : 'گزارش به‌روزرسانی' ?></b><pre class="log"><?= $e(implode("\n", $logs)) ?></pre></section><?php endif ?>

  <p class="small" style="text-align:center;margin:22px 0 6px">نسخه و commit هدف از GitHub پین می‌شوند · حذف فقط برای فایل‌های صراحتاً حذف‌شده در تاریخچهٔ commit است · فایل‌های شخصی شما حفظ می‌شوند</p>
</main>
<script>
(() => {
  'use strict';
  const card = document.getElementById('operationProgress');
  const fill = document.getElementById('progressFill');
  const bar = card?.querySelector('[role="progressbar"]');
  const percent = document.getElementById('progressPercent');
  const message = document.getElementById('progressMessage');
  const bytesEl = document.getElementById('progressBytes');
  const speedEl = document.getElementById('progressSpeed');
  const filesEl = document.getElementById('progressFiles');
  const title = document.getElementById('progressTitle');
  const result = document.getElementById('actionResult');
  const fmt = new Intl.NumberFormat('fa-IR');
  const byteLabel = value => {
    const n = Number(value || 0);
    if (n < 1024) return fmt.format(n) + ' بایت';
    if (n < 1024 * 1024) return (n / 1024).toLocaleString('fa-IR',{maximumFractionDigits:1}) + ' کیلوبایت';
    return (n / (1024 * 1024)).toLocaleString('fa-IR',{maximumFractionDigits:2}) + ' مگابایت';
  };
  // سرعت لحظه‌ای دانلود
  let speedBytes = 0, speedTs = performance.now(), lastSpeed = 0;
  const updateSpeed = value => {
    const now = performance.now();
    const n = Number(value || 0);
    if (n < speedBytes) { speedBytes = n; speedTs = now; }
    if (n > speedBytes && now - speedTs > 500) {
      lastSpeed = (n - speedBytes) / ((now - speedTs) / 1000);
      speedBytes = n; speedTs = now;
      if (speedEl) speedEl.textContent = lastSpeed > 1024 ? byteLabel(lastSpeed) + '/ثانیه' : '';
    }
  };
  // زمان نسبی فارسی
  const relTime = iso => {
    const t = Date.parse(iso);
    if (isNaN(t)) return iso;
    const s = Math.round((Date.now() - t) / 1000);
    const rtf = new Intl.RelativeTimeFormat('fa-IR', {numeric:'auto'});
    if (s < 60) return rtf.format(-s, 'second');
    if (s < 3600) return rtf.format(-Math.round(s/60), 'minute');
    if (s < 86400) return rtf.format(-Math.round(s/3600), 'hour');
    if (s < 2592000) return rtf.format(-Math.round(s/86400), 'day');
    return new Date(t).toLocaleDateString('fa-IR');
  };
  const fillTimes = () => document.querySelectorAll('[data-ts]').forEach(el => { el.textContent = relTime(el.dataset.ts); });
  fillTimes(); setInterval(fillTimes, 30000);
  function renderProgress(p) {
    if (!card || !p) return;
    card.hidden = false;
    card.dataset.state = p.status === 'failed' ? 'failed' : (p.status === 'done' ? 'done' : 'running');
    const value = Math.max(0, Math.min(100, Number(p.percent || 0)));
    if (fill) fill.style.width = value + '%';
    if (bar) bar.setAttribute('aria-valuenow', String(Math.round(value)));
    if (percent) percent.textContent = fmt.format(Math.round(value)) + '٪';
    if (message) message.textContent = p.message || 'در حال انجام…';
    if (bytesEl) { const sent=Number(p.downloaded_bytes||0), total=Number(p.download_total_bytes||0); bytesEl.textContent = byteLabel(sent) + (total > sent ? ' از ' + byteLabel(total) : '') + ' دریافت‌شده'; }
    updateSpeed(p.downloaded_bytes);
    if (p.status === 'done' && speedEl) speedEl.textContent = '';
    if (filesEl) filesEl.textContent = Number(p.files_total || 0) > 0 ? fmt.format(p.files_done || 0) + ' از ' + fmt.format(p.files_total) + ' فایل' : '';
    if (title) title.textContent = p.phase === 'download' ? 'دریافت از GitHub' : (p.phase === 'apply' ? 'اعمال امن تغییرات' : (p.phase === 'complete' ? 'عملیات کامل شد ✓' : (p.phase === 'failed' ? 'عملیات ناموفق بود' : 'بررسی و آماده‌سازی')));
  }
  document.querySelectorAll('form[data-async-update]').forEach(form => {
    form.addEventListener('submit', event => {
      if (event.defaultPrevented) return;
      event.preventDefault();
      if (form.dataset.busy === '1') return;
      form.dataset.busy = '1';
      result.textContent = '';
      card.hidden = false;
      card.dataset.state = 'running';
      speedBytes = 0; speedTs = performance.now(); lastSpeed = 0;
      renderProgress({status:'running',phase:'starting',percent:2,message:'در حال اتصال امن به GitHub',downloaded_bytes:0,files_done:0,files_total:0});
      const button = form.querySelector('button[type="submit"]');
      const oldHtml = button?.innerHTML;
      if (button) { button.disabled = true; button.textContent = 'در حال انجام…'; }
      let keepPolling = true;
      const poll = async () => {
        while (keepPolling) {
          try {
            const response = await fetch(location.pathname + '?progress=1&_=' + Date.now(), {credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json'}});
            if (response.ok) renderProgress(await response.json());
          } catch (_) {}
          await new Promise(resolve => setTimeout(resolve, 350));
        }
      };
      const pollTask = poll();
      fetch(location.pathname, {method:'POST',body:new FormData(form),credentials:'same-origin',cache:'no-store',headers:{'Accept':'text/html','X-Requested-With':'fetch'}})
        .then(async response => {
          const html = await response.text();
          const doc = new DOMParser().parseFromString(html, 'text/html');
          const errorBox = doc.querySelector('[data-server-error]');
          const report = doc.querySelector('[data-server-log]');
          if (!response.ok || errorBox) {
            const text = errorBox?.innerText || ('درخواست ناموفق بود (HTTP ' + response.status + ')');
            result.className = 'action-result progress-error';
            result.textContent = text;
            renderProgress({status:'failed',phase:'failed',percent:0,message:text,downloaded_bytes:0});
            return;
          }
          result.className = 'action-result ok';
          result.textContent = report?.innerText || 'عملیات با موفقیت انجام شد.';
          renderProgress({status:'done',phase:'complete',percent:100,message:'موفقیت‌آمیز؛ در حال بارگذاری وضعیت تازه',downloaded_bytes:Number((await (await fetch(location.pathname+'?progress=1&_='+Date.now(),{credentials:'same-origin',cache:'no-store'})).json()).downloaded_bytes||0)});
          setTimeout(() => location.assign(location.pathname), 900);
        })
        .catch(error => {
          result.className = 'action-result progress-error';
          result.textContent = error?.message || 'ارتباط با updater قطع شد. وضعیت را تازه‌سازی و دوباره بررسی کنید.';
          renderProgress({status:'failed',phase:'failed',percent:0,message:result.textContent,downloaded_bytes:0});
        })
        .finally(() => {
          keepPolling = false;
          pollTask.catch(() => {});
          if (button && card.dataset.state === 'failed') { button.disabled = false; button.innerHTML = oldHtml || 'تلاش دوباره'; }
        });
    });
  });
})();
</script>
</body>
</html>
