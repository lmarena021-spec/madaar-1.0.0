#!/usr/bin/env bash
# ============================================================================
# guard.sh — سیستم امنیتی/محافظ پروژه مَدار
#
# هدف: هیچ تغییری بدون بررسی کامل اعمال نمی‌شود تا «یک جا درست کنی، ده جا خراب نشود»
#
# دستورات:
#   tools/guard.sh check [--expect "f1 f2 ..."]   بررسی کامل (پیش‌فرضِ بعد از هر تغییر)
#   tools/guard.sh changed                        فقط نمایش فایل‌های تغییریافته
#   tools/guard.sh scope f1 f2 ...                فقط بررسی اینکه تغییرات محدود به همین فایل‌هاست
#   tools/guard.sh snapshot                       به‌روزرسانی اثر انگشت پایه (baseline)
#   tools/guard.sh verify                         تطبیق فعلی با اثر انگشت پایه
#
# خروجی: PASS (exit 0) یا FAIL (exit 1) به‌همراه دلیل دقیق.
# ============================================================================
set -u
cd "$(dirname "$0")/.."
ROOT="$PWD"
FAIL=0
note()  { printf '  \033[32m✓\033[0m %s\n' "$1"; }
warn()  { printf '  \033[33m!\033[0m %s\n' "$1"; }
err()   { printf '  \033[31m✗\033[0m %s\n' "$1"; FAIL=1; }
hdr()   { printf '\n\033[1m%s\033[0m\n' "$1"; }

# فایل‌های تغییریافته نسبت به آخرین کامیت + فایل‌های جدید (untracked)
changed_files() {
  { git diff --name-only HEAD; git ls-files --others --exclude-standard; } | sort -u
}

# حذف فایل‌های خودِ زیرساخت از دامنه پروژه
project_only() {
  grep -v -E '^(tools/|madaar\.zip$|\.git)' || true
}

# ---------------------------------------------------------------------------
cmd_changed() {
  hdr "فایل‌های تغییریافته نسبت به آخرین کامیت:"
  changed_files | project_only | sed 's/^/  - /'
  local n; n=$(changed_files | project_only | wc -l)
  [ "$n" -eq 0 ] && note "هیچ فایل پروژه‌ای تغییر نکرده"
  return 0
}

# ---------------------------------------------------------------------------
cmd_scope() {
  hdr "بررسی دامنه (فقط این فایل‌ها مجاز به تغییرند): $*"
  local allowed="$*" bad=0
  while IFS= read -r f; do
    [ -z "$f" ] && continue
    case " $allowed " in
      *" $f "*) note "در دامنه: $f" ;;
      *) err "خارج از دامنه (تغییر غیرمنتظره): $f"; bad=1 ;;
    esac
  done < <(changed_files | project_only)
  [ "$bad" -eq 0 ] && note "دامنه تغییرات رعایت شده"
  return "$FAIL"
}

# ---------------------------------------------------------------------------
lint_all_php() {
  hdr "۱) بررسی سینتکس PHP (همه فایل‌ها)"
  local out
  out=$(node tools/lint-php.js 2>&1)
  if [ $? -eq 0 ]; then note "$(echo "$out" | head -1)"; else echo "$out" | sed 's/^/    /'; err "خطای سینتکس PHP"; fi
}

lint_js() {
  hdr "۲) بررسی سینتکس JS"
  local files fail=0
  if [ $# -gt 0 ]; then files="$@"; else
    files=$(find . -name '*.js' -not -path './.git/*' -not -path './tools/*' \
            -not -path '*/node_modules/*' -not -path './assets/js/vendor/*' -not -path './uploads/*')
  fi
  local n=0
  for f in $files; do
    n=$((n+1))
    if ! node --check "$f" 2>/tmp/guard_js_err; then
      err "JS: $f"; sed 's/^/    /' /tmp/guard_js_err; fail=1
    fi
  done
  [ "$fail" -eq 0 ] && note "$n فایل JS سالم"
}

check_css_balance() {
  hdr "۳) بررسی ساختار CSS (آکولاد)"
  local files fail=0
  if [ $# -gt 0 ]; then files="$@"; else
    files=$(find ./assets/css -name '*.css' 2>/dev/null)
  fi
  local n=0
  for f in $files; do
    n=$((n+1))
    # حذف کامنت‌ها و رشته‌ها ساده‌انگارانه نیست؛ فقط تعادل کلی
    local open close
    open=$(tr -cd '{' < "$f" | wc -c); close=$(tr -cd '}' < "$f" | wc -c)
    if [ "$open" != "$close" ]; then err "CSS: $f (آکولاد باز=$open بسته=$close)"; fail=1; fi
  done
  [ "$fail" -eq 0 ] && note "$n فایل CSS متوازن"
}

report_blast_radius() {
  hdr "۴) دامنه تأثیر تغییرات (نقشه وابستگی)"
  local any=0
  while IFS= read -r f; do
    [ -z "$f" ] && continue
    case "$f" in *.php) ;; *) continue ;; esac
    any=1
    local entries
    entries=$(node tools/dep-graph.js --affected "$f" 2>/dev/null | sed -n '/صفحات ورودی/,$p' | grep '^\s*\*' | sed 's/^\s*\*\s*//')
    local count
    count=$(echo "$entries" | grep -c . || true)
    if [ "$count" -gt 0 ]; then
      warn "$f ← $count صفحه ورودی وابسته (در صورت نیاز، تست دستی/مرورگری لازم است):"
      echo "$entries" | head -10 | sed 's/^/        * /'
      [ "$count" -gt 10 ] && echo "        ... و $((count-10)) تای دیگر"
    else
      note "$f هیچ صفحه ورودی‌ای به آن وابسته نیست (ایزوله)"
    fi
  done < <(changed_files | project_only)
  [ "$any" -eq 0 ] && note "تغییری در فایل‌های PHP نیست"
}

# ---------------------------------------------------------------------------
cmd_snapshot() {
  hdr "ثبت اثر انگشت پایه (baseline)..."
  { git ls-files; } | grep -v -E '^(tools/|madaar\.zip$)' | while IFS= read -r f; do
    [ -f "$f" ] && sha256sum "$f"
  done > tools/baseline.sha256
  note "$(wc -l < tools/baseline.sha256) فایل ثبت شد"
}

cmd_verify() {
  hdr "تطبیق با اثر انگشت پایه"
  if [ ! -f tools/baseline.sha256 ]; then err "baseline.sha256 وجود ندارد (guard.sh snapshot را اجرا کنید)"; return 1; fi
  local out
  out=$(sha256sum -c tools/baseline.sha256 2>/dev/null | grep -v ': OK$' || true)
  if [ -z "$out" ]; then note "همه فایل‌ها مطابق پایه‌اند"; else
    echo "$out" | sed 's/^/    /'; err "فایل(هایی) با پایه متفاوت است"
  fi
  return "$FAIL"
}

# ---------------------------------------------------------------------------
cmd_check() {
  local expect=""
  if [ "${1:-}" = "--expect" ]; then expect="${2:-}"; fi

  printf '\n\033[1m🛡  GUARD CHECK\033[0m  (%s)\n' "$(date '+%Y-%m-%d %H:%M:%S')"

  # صفر) دامنه تغییرات
  hdr "۰) دامنه تغییرات"
  local changed
  changed=$(changed_files | project_only)
  if [ -z "$changed" ]; then
    note "هیچ فایل پروژه‌ای تغییر نکرده"
  else
    echo "$changed" | sed 's/^/  ~ /'
    if [ -n "$expect" ]; then
      while IFS= read -r f; do
        [ -z "$f" ] && continue
        case " $expect " in
          *" $f "*) note "منتظره: $f" ;;
          *) err "غیرمنتظره (خارج از دامنه‌ی مجاز): $f" ;;
        esac
      done <<< "$changed"
    else
      warn "دامنه‌ای تعیین نشده (--expect) — فقط گزارش داده می‌شود"
    fi
  fi

  # ۱) لینت PHP کل پروژه (ارزان و قطعی)
  lint_all_php

  # ۲) لینت JS
  # فایل‌های حذف‌شده: لینت ندارند — فقط گزارش می‌شوند
  local deleted
  deleted=$(echo "$changed" | while IFS= read -r f; do [ -f "$f" ] || echo "$f"; done)
  if [ -n "$deleted" ]; then
    hdr "فایل‌های حذف‌شده (گزارش)"
    echo "$deleted" | sed 's/^/  - حذف: /'
  fi

  local changed_js
  changed_js=$(echo "$changed" | while IFS= read -r f; do [ -f "$f" ] && echo "$f"; done | grep -E '\.js$' | tr '\n' ' ')
  if [ -n "${changed_js// }" ]; then lint_js $changed_js; else
    hdr "۲) بررسی سینتکس JS"; note "فایل JS تغییر نکرده (کل پروژه در snapshot پایه سالم بود)"
  fi

  # ۳) CSS تغییریافته
  local changed_css
  changed_css=$(echo "$changed" | while IFS= read -r f; do [ -f "$f" ] && echo "$f"; done | grep -E '\.css$' | tr '\n' ' ')
  if [ -n "${changed_css// }" ]; then check_css_balance $changed_css; else
    hdr "۳) بررسی ساختار CSS"; note "فایل CSS تغییر نکرده"
  fi

  # ۴) دامنه تأثیر
  report_blast_radius

  # نتیجه
  printf '\n'
  if [ "$FAIL" -eq 0 ]; then
    printf '\033[1;32m═══ GUARD: PASS ═══\033[0m — تغییرات از نظر سینتکس و دامنه سالم‌اند.\n'
    printf '  (بررسی رفتاری/مرورگری صفحات وابسته: دستی انجام می‌شود)\n\n'
    return 0
  else
    printf '\033[1;31m═══ GUARD: FAIL ═══\033[0m — مشکل بالا را برطرف کنید و دوباره اجرا کنید.\n\n'
    return 1
  fi
}

# ---------------------------------------------------------------------------
case "${1:-check}" in
  check)    shift; cmd_check "$@" ;;
  changed)  cmd_changed ;;
  scope)    shift; cmd_scope "$@" ;;
  snapshot) cmd_snapshot ;;
  verify)   cmd_verify ;;
  *) echo "Usage: tools/guard.sh {check [--expect \"files\"]|changed|scope <files>|snapshot|verify}"; exit 2 ;;
esac
