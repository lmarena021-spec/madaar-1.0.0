#!/usr/bin/env node
/**
 * lint-php.js — بررسی سینتکس تمام فایل‌های PHP پروژه با php-parser
 *
 * استفاده:
 *   node tools/lint-php.js              # لینت همه فایل‌ها
 *   node tools/lint-php.js file1.php …  # لینت فایل‌های مشخص‌شده
 *
 * خروجی: لیست خطاها با فایل و خط. exit code 1 اگر خطایی باشد.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const Engine = require('php-parser');

const ROOT = path.resolve(__dirname, '..');

const parser = new Engine({
  parser: { extractDoc: false, php7: true, suppressErrors: false },
  ast: { withPositions: true },
});

function listPhpFiles(dir, out = []) {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    if (entry.name === '.git' || entry.name === 'node_modules' || entry.name === 'tools' || entry.name === 'uploads') continue;
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) listPhpFiles(full, out);
    else if (entry.name.endsWith('.php')) out.push(full);
  }
  return out;
}

function lintFile(file) {
  const rel = path.relative(ROOT, file);
  let code;
  try {
    code = fs.readFileSync(file, 'utf8');
  } catch (e) {
    return [{ file: rel, line: 0, message: `unreadable: ${e.message}` }];
  }
  // BOM
  if (code.charCodeAt(0) === 0xfeff) code = code.slice(1);
  try {
    parser.parseCode(code, rel);
    return [];
  } catch (e) {
    return [{ file: rel, line: e.line || (e.location && e.location.start.line) || 0, message: e.message }];
  }
}

function main() {
  const args = process.argv.slice(2);
  const files = args.length ? args.map((f) => path.resolve(ROOT, f)) : listPhpFiles(ROOT);
  let errorCount = 0;
  const results = [];
  for (const f of files) {
    const errs = lintFile(f);
    if (errs.length) {
      errorCount += errs.length;
      for (const e of errs) results.push(e);
    }
  }
  if (errorCount === 0) {
    console.log(`PHP LINT OK — ${files.length} فایل، بدون خطای سینتکس`);
    process.exit(0);
  }
  console.log(`PHP LINT FAILED — ${errorCount} خطا در ${new Set(results.map((r) => r.file)).size} فایل:\n`);
  for (const e of results) console.log(`  ✗ ${e.file}:${e.line}  ${e.message}`);
  process.exit(1);
}

main();
