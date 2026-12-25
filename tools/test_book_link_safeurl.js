// 書目頁前端 render() 的購書鈕、延伸連結只輸出 http／https 網址（不連網路、不連資料庫）。
// 2026-12-25 小芯（Asana 1221826515921283）：伺服器端早就用 preg_match('#^https?://#i') 擋，
// 但頁面載入後前端 render() 會用同一份資料重畫，原本沒擋 → javascript: 之類的網址會變成可點的連結。
// 用法：node tools/test_book_link_safeurl.js
'use strict';
const fs = require('fs');
const path = require('path');

const php = fs.readFileSync(path.join(__dirname, '..', 'public', 'book.php'), 'utf8').replace(/\r\n/g, '\n');
// 取頁面腳本從 "use strict" 到 main() 之前：常數、esc、各個小函式和 render()
const m = php.match(/<script>\n"use strict";\n([\s\S]*?)\nasync function main\(\)\{/);
if (!m) { console.error('找不到書目頁腳本（"use strict" … async function main）'); process.exit(1); }

function el() {
  return { innerHTML: '', textContent: '', hidden: true, addEventListener() {} };
}

function renderBook(book) {
  const els = { bBtns: el(), bLinks: el(), secLinks: el() };   // 沒被 render 碰到的也要在（例如延伸連結全被擋掉）
  const document = {
    title: '',
    getElementById(id) { return els[id] || (els[id] = el()); },
    querySelector() { return { href: 'https://books.zh.church/book/1' }; },
  };
  const location = { pathname: '/book/1', search: '' };
  new Function('document', 'location', 'navigator', '__book', m[1] + '\nrender(__book);')(document, location, {}, book);
  return els;
}

// 從 HTML 字串取出所有 href（先把 esc 產生的實體還原，比照瀏覽器看到的值）
function hrefs(html) {
  const out = [];
  const re = /href="([^"]*)"/g;
  let x;
  while ((x = re.exec(html))) {
    out.push(x[1].replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
  }
  return out;
}

const OK = 'https://shop.campus.org.tw/product/1?a=1&b=2';
const OK_HTTP = 'HTTP://example.org/x';
const BAD = [
  'javascript:alert(1)',
  'JavaScript:alert(1)',
  '  javascript:alert(1)',
  'data:text/html,<script>alert(1)</script>',
  'vbscript:msgbox(1)',
  '//evil.com/x',
  '  https://shop.campus.org.tw/lead-space',   // 伺服器端也不收前置空白（不 trim）
  'ftp://example.org/x',
  '',
];

const base = { book_id: 1, title: '測試書', category_name: null, editions: [], subjects: [] };
let fail = 0, total = 0;
function check(name, got, want) {
  total++;
  const ok = JSON.stringify(got) === JSON.stringify(want);
  if (!ok) fail++;
  console.log((ok ? 'ok   ' : 'FAIL ') + name + ' → ' + JSON.stringify(got) + (ok ? '' : '（應為 ' + JSON.stringify(want) + '）'));
}

// 1. 購書鈕：物件格式，每個網址單獨一本書
for (const u of [OK, OK_HTTP, ...BAD]) {
  const els = renderBook({ ...base, buy_links: [{ platform: 'campus', label: '校園書房', url: u }] });
  const want = (u === OK || u === OK_HTTP) ? [u] : [];
  check('購書鈕 ' + JSON.stringify(u), hrefs(els.bBtns.innerHTML), want);
}
// 2. 購書鈕：舊格式字串
for (const u of [OK, ...BAD]) {
  const els = renderBook({ ...base, buy_links: [u] });
  check('購書鈕（字串格式）' + JSON.stringify(u), hrefs(els.bBtns.innerHTML), u === OK ? [u] : []);
}
// 3. 購書鈕：已下架＋網址不合格 → 伺服器端整顆不出（連「已下架」也不出），前端要一樣
{
  const els = renderBook({ ...base, buy_links: [{ platform: 'campus', label: '校園書房', url: 'javascript:alert(1)', status: 'discontinued' }] });
  check('已下架＋javascript: 不出「已下架」', els.bBtns.innerHTML.includes('已下架'), false);
  const els2 = renderBook({ ...base, buy_links: [{ platform: 'campus', label: '校園書房', url: OK, status: 'discontinued' }] });
  check('已下架＋https 照出「已下架」', els2.bBtns.innerHTML.includes('已下架'), true);
}
// 4. 購書鈕：混在一起只留合格的、順序不變；複製本頁連結鈕一定在
{
  const els = renderBook({ ...base, buy_links: [
    { platform: 'campus', url: 'javascript:alert(1)' }, { platform: 'logos', url: OK }, '  javascript:x', OK_HTTP] });
  check('購書鈕混合', hrefs(els.bBtns.innerHTML), [OK, OK_HTTP]);
  check('複製本頁連結鈕還在', els.bBtns.innerHTML.includes('id="copyBtn"'), true);
}
// 5. 延伸連結：每個網址單獨一本書；不合格整條不出，全部不合格整段隱藏
for (const u of [OK, OK_HTTP, ...BAD]) {
  const els = renderBook({ ...base, links: [{ platform: 'youtube', link_type: 'video', url: u, note: '說明' }] });
  const good = u === OK || u === OK_HTTP;
  check('延伸連結 ' + JSON.stringify(u), hrefs(els.bLinks.innerHTML), good ? [u] : []);
  check('延伸連結區塊 ' + (good ? '顯示 ' : '隱藏 ') + JSON.stringify(u), els.secLinks.hidden, !good);
}
// 6. 延伸連結：混在一起只留合格的
{
  const els = renderBook({ ...base, links: [
    { platform: 'youtube', url: 'JavaScript:alert(1)' }, { platform: 'blog', url: OK }, { url: 'data:text/html,x' }] });
  check('延伸連結混合', hrefs(els.bLinks.innerHTML), [OK]);
  check('延伸連結混合只剩 1 條', (els.bLinks.innerHTML.match(/<li>/g) || []).length, 1);
}

console.log(fail ? `${fail}／${total} 項失敗` : `全部 ${total} 項通過`);
process.exit(fail ? 1 : 0);
