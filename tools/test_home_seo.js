// 首頁 seoSync() 的 canonical／robots 規則（不連網路、不連資料庫）。
// 2026-12-23 小芯（Asana 1221696867820294）：只篩一位作者／一家出版社、第 1 頁 → canonical 指向作者頁／出版社頁。
// 用法：node tools/test_home_seo.js
'use strict';
const fs = require('fs');
const path = require('path');

const html = fs.readFileSync(path.join(__dirname, '..', 'public', 'index.html'), 'utf8').replace(/\r\n/g, '\n');
const m = html.match(/function seoSync\(\)\{[\s\S]*?\n\}\n/);
if (!m) { console.error('找不到 seoSync()'); process.exit(1); }

function run(search) {
  const head = [];
  const document = {
    head: { appendChild(el) { head.push(el); } },
    createElement(tag) { return { tag, remove() { head.splice(head.indexOf(this), 1); } }; },
    querySelector(sel) {
      if (sel.startsWith('link')) return head.find(e => e.tag === 'link') || null;
      return head.find(e => e.tag === 'meta') || null;
    },
  };
  const location = { search };
  new Function('document', 'location', m[0] + '\nseoSync();')(document, location);
  const link = head.find(e => e.tag === 'link');
  const meta = head.find(e => e.tag === 'meta');
  return { canonical: link ? link.href : null, robots: meta ? meta.content : null };
}

const S = 'https://books.zh.church/';
const cases = [
  ['', S, null],
  ['?person=21503', S + 'person.php?id=21503', null],
  ['?publisher=3224', S + 'publisher.php?id=3224', null],
  ['?person=21503&utm_source=x', S + 'person.php?id=21503', null],   // 不認得的參數不算
  ['?person=21503&page=2', S + '?person=21503&page=2', null],        // 第 2 頁以後照舊指向自己
  ['?person=21503&category=5', S + '?category=5&person=21503', null], // 組合篩選照舊
  ['?person=21503&publisher=1', S + '?person=21503&publisher=1', null],
  ['?person=abc', S + '?person=abc', null],                           // 不是正整數就不轉
  ['?person=0', S + '?person=0', null],
  ['?person=21503&lang=en', S + '?person=21503&lang=en', 'noindex,follow'],
  ['?q=%E6%84%9B', S + '?q=%E6%84%9B', 'noindex,follow'],
  ['?category=5', S + '?category=5', null],
];

let fail = 0;
for (const [search, wantC, wantR] of cases) {
  const got = run(search);
  const ok = got.canonical === wantC && got.robots === wantR;
  if (!ok) fail++;
  console.log((ok ? 'ok   ' : 'FAIL ') + JSON.stringify(search) + ' → ' + got.canonical + ' / ' + got.robots +
              (ok ? '' : '（應為 ' + wantC + ' / ' + wantR + '）'));
}
console.log(fail ? `${fail} 項失敗` : `全部 ${cases.length} 項通過`);
process.exit(fail ? 1 : 0);
