#!/usr/bin/env node
/**
 * dep-graph.js — ساخت نقشه وابستگی include/require بین فایل‌های PHP
 *
 * استفاده:
 *   node tools/dep-graph.js                 # ساخت/به‌روزرسانی tools/dep-graph.json
 *   node tools/dep-graph.js --affected X.php   # نمایش صفحات ورودی‌ای که به X.php وابسته‌اند (transitive)
 *
 * خروجی affected: لیست صفحاتی که اگر X.php خراب شود، ممکن است آسیب ببینند.
 */
'use strict';
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const OUT = path.join(__dirname, 'dep-graph.json');
const SKIP_DIRS = new Set(['.git', 'node_modules', 'tools', 'uploads']);

function listPhpFiles(dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP_DIRS.has(entry.name)) continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) listPhpFiles(full, out);
    else if (entry.name.endsWith('.php')) out.push(full);
  }
  return out;
}

function rel(f) {
  return path.relative(ROOT, f).split(path.sep).join('/');
}

// استخراج includeهای استاتیک: require/include (once) با __DIR__ یا رشته ثابت
function extractIncludes(file) {
  const code = fs.readFileSync(file, 'utf8');
  const deps = [];
  // گروه 1: پیشوند __DIR__ (یا dirname) → مسیر نسبت به همین فایل
  // گروه 2: خود رشته مسیر
  const re =
    /\b(?:require|include)(?:_once)?\s*\(?\s*(?:(__DIR__|dirname\s*\([^()]*\))\s*\.\s*)?['"]([^'"]+)['"]/g;
  let m;
  while ((m = re.exec(code))) {
    const prefix = m[1] || null;
    const dep = m[2];
    deps.push({ prefix, dep });
  }
  return deps;
}

function normalize(fromFile, dep) {
  let resolved;
  if (dep.dep.startsWith('/') && !dep.prefix) {
    // مسیر مطلق نسبت به ریشه پروژه
    resolved = path.join(ROOT, dep.dep);
  } else {
    // نسبت به دایریتوری همین فایل (هم حالت __DIR__ هم رشته نسبی)
    // توجه: مسیرِ شروع‌شده با '/' باید اول slash اولیه‌اش گرفته شود
    // وگرنه path.resolve کل مسیر قبلی را دور می‌ریزد.
    const d = dep.dep.startsWith('/') ? dep.dep.slice(1) : dep.dep;
    resolved = path.resolve(path.dirname(fromFile), d);
  }
  const r = rel(resolved);
  if (!r.endsWith('.php')) return null;
  if (r.startsWith('..')) return null;
  return r;
}

function build() {
  const files = listPhpFiles(ROOT);
  const includes = {};
  const includedBy = {};
  const dynamicIncludes = {}; // includeهای پویا: الگوی مسیر با متغیر
  const unparsed = [];

  for (const f of files) {
    const r = rel(f);
    includes[r] = [];
    const deps = extractIncludes(f);
    for (const d of deps) {
      if (d.dep.includes('$')) {
        (dynamicIncludes[r] = dynamicIncludes[r] || []).push(d.dep);
        continue;
      }
      // نویز: match اشتباه داخل متن JS/رشته‌ها (چندخطی یا شامل {})
      if (/[\r\n{}]/.test(d.dep)) continue;
      const n = normalize(f, d);
      if (!n) {
        unparsed.push({ file: r, dep: d.dep });
        continue;
      }
      if (!fs.existsSync(path.join(ROOT, n))) {
        unparsed.push({ file: r, dep: d.dep, missing: true });
        continue;
      }
      if (!includes[r].includes(n)) includes[r].push(n);
      (includedBy[n] = includedBy[n] || []).push(r);
    }
  }

  // صفحات ورودی = فایل‌های php در ریشه، admin، student، auth، api (بدون _)
  const entryPoints = Object.keys(includes).filter(
    (f) =>
      !f.includes('/includes/') &&
      !f.startsWith('sql/') &&
      !path.basename(f).startsWith('_')
  );

  const graph = { includes, includedBy, entryPoints, dynamicIncludes, unparsed, generatedAt: new Date().toISOString() };
  fs.writeFileSync(OUT, JSON.stringify(graph, null, 2));
  return graph;
}

// آیا الگوی include پویا (مثل pages/$name.php) با فایل target مطابقت دارد؟
function dynamicMatches(pattern, fromFile, target) {
  try {
    const resolved = path.resolve(path.dirname(path.join(ROOT, fromFile)), pattern);
    const r = rel(resolved);
    const rx =
      '^' +
      r
        .split(/(\$[A-Za-z_][A-Za-z0-9_]*)/)
        .map((seg) =>
          seg.startsWith('$') ? '[^/]*' : seg.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
        )
        .join('') +
      '$';
    return new RegExp(rx).test(target);
  } catch {
    return false;
  }
}

function affected(graph, target) {
  // closure معکوس: همه فایل‌هایی که (مستقیم یا غیرمستقیم) target را include می‌کنند
  const seen = new Set();
  const queue = [target];
  while (queue.length) {
    const cur = queue.shift();
    for (const parent of graph.includedBy[cur] || []) {
      if (!seen.has(parent)) {
        seen.add(parent);
        queue.push(parent);
      }
    }
    // includeهای پویای والدین که الگوشان به cur می‌خورد
    for (const [parent, patterns] of Object.entries(graph.dynamicIncludes || {})) {
      if (seen.has(parent)) continue;
      if (patterns.some((p) => dynamicMatches(p, parent, cur))) {
        seen.add(parent);
        queue.push(parent);
      }
    }
  }
  const all = [...seen];
  const entries = all.filter((f) => graph.entryPoints.includes(f));
  return { all, entries };
}

function main() {
  const args = process.argv.slice(2);
  let graph;
  if (fs.existsSync(OUT) && !args.includes('--rebuild')) {
    graph = JSON.parse(fs.readFileSync(OUT, 'utf8'));
  } else {
    graph = build();
  }

  if (args[0] === '--affected') {
    let g = fs.existsSync(OUT) ? JSON.parse(fs.readFileSync(OUT, 'utf8')) : build();
    const target = path.normalize(args[1] || '').split(path.sep).join('/');
    if (!target) {
      console.error('Usage: node tools/dep-graph.js --affected <file.php>');
      process.exit(2);
    }
    const { all, entries } = affected(g, target);
    console.log(`فایل‌های وابسته به ${target} (${all.length} عدد):`);
    for (const f of all.sort()) console.log(`  - ${f}${g.entryPoints.includes(f) ? '   ← صفحه ورودی' : ''}`);
    console.log(`\nصفحات ورودی‌ای که باید بعد از تغییر ${target} بررسی شوند (${entries.length} عدد):`);
    for (const f of entries.sort()) console.log(`  * ${f}`);
    process.exit(0);
  }

  // حالت عادی: همیشه rebuild
  const graph2 = build();
  console.log(`dep-graph ساخته شد: ${Object.keys(graph2.includes).length} فایل، ${graph2.entryPoints.length} صفحه ورودی`);
  if (graph2.unparsed.length) {
    console.log(`\nincludeهای غیرقابل ردیابی/مفقود (${graph2.unparsed.length}):`);
    for (const u of graph2.unparsed.slice(0, 20)) console.log(`  ? ${u.file} → ${u.dep}${u.missing ? ' (مفقود!)' : ''}`);
  }
}

main();
