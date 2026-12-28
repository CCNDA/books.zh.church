// 書目頁「各地心得與影片」前端安全與渲染單元測試（M3-2；Asana 1221845261779889）
// 不連網路、不連資料庫；驗證 URL 白名單、rel="noopener noreferrer"、youtube-nocookie.com 嵌入、防 XSS、空陣列隱藏與分頁。
// 用法：node tools/test_external_reviews_ui.js
'use strict';
const path = require('path');
const ui = require(path.join(__dirname, '..', 'public', 'assets', 'external-reviews.js'));

let pass = 0;
let fail = 0;
function check(cond, name) {
  if (cond) {
    pass++;
  } else {
    fail++;
    console.error('FAIL:', name);
  }
}

// 輕量模擬 DOM（記錄 tag、className、textContent、attributes、children、event listeners）
function makeEl(tag) {
  const node = {
    tagName: tag.toUpperCase(),
    className: '',
    textContent: '',
    hidden: false,
    disabled: false,
    type: '',
    attrs: {},
    children: [],
    listeners: {},
    get firstChild() { return this.children[0] || null; },
    appendChild(c) { this.children.push(c); return c; },
    removeChild(c) {
      const idx = this.children.indexOf(c);
      if (idx >= 0) this.children.splice(idx, 1);
      return c;
    },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; },
    addEventListener(ev, fn) { (this.listeners[ev] = this.listeners[ev] || []).push(fn); },
  };
  return node;
}

const mockDoc = { createElement: makeEl };

function findAll(node, pred, out = []) {
  if (!node) return out;
  if (pred(node)) out.push(node);
  for (const c of (node.children || [])) findAll(c, pred, out);
  return out;
}

// ── 1. safeHttpUrl 白名單測試 ──────────────────────────────────────────
check(ui.safeHttpUrl('https://bookclub.taiwanbible.com/2026/12/post.html') === 'https://bookclub.taiwanbible.com/2026/12/post.html', 'safeHttpUrl accepts https');
check(ui.safeHttpUrl('HTTP://example.org/review?id=1&lang=zh') === 'HTTP://example.org/review?id=1&lang=zh', 'safeHttpUrl accepts http');
for (const bad of [
  'javascript:alert(1)',
  'JavaScript:alert(document.cookie)',
  '  javascript:alert(1)',
  'data:text/html,<script>alert(1)</script>',
  'vbscript:msgbox(1)',
  '//evil.com/phish',
  'ftp://example.org/a',
  'https://example.org/a"onclick="alert(1)',
  "https://example.org/a'onmouseover=alert(1)",
  'https://example.org/<script>',
  'https://example.org/a\r\nb',
  '',
  null,
  123,
]) {
  check(ui.safeHttpUrl(bad) === null, 'safeHttpUrl blocks ' + JSON.stringify(bad));
}

// ── 2. safeYoutubeEmbedUrl 嚴格白名單測試 ──────────────────────────────
check(
  ui.safeYoutubeEmbedUrl({ video_id: 'dQw4w9WgXcQ' }) === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
  'safeYoutubeEmbedUrl builds youtube-nocookie URL from 11-char video_id'
);
check(
  ui.safeYoutubeEmbedUrl({ embed_url: 'https://www.youtube-nocookie.com/embed/AbC_123-xyz' }) === 'https://www.youtube-nocookie.com/embed/AbC_123-xyz',
  'safeYoutubeEmbedUrl accepts valid nocookie embed_url fallback'
);
for (const badItem of [
  { video_id: 'short123' },
  { video_id: 'too_long_1234' },
  { video_id: 'dQw4w9WgXcQ"><script>' },
  { embed_url: 'https://www.youtube.com/embed/dQw4w9WgXcQ' }, // 非 nocookie
  { embed_url: 'https://evil.com/embed/dQw4w9WgXcQ' },
  { embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1' },
  { embed_url: 'javascript:alert(1)' },
  null,
]) {
  check(ui.safeYoutubeEmbedUrl(badItem) === null, 'safeYoutubeEmbedUrl rejects ' + JSON.stringify(badItem));
}

// ── 3. 文章卡片與 YouTube 影片卡片渲染（含 XSS 載荷與混合濾除）──────────
{
  const sec = makeEl('section');
  sec.hidden = true;
  const box = makeEl('div');
  const count = ui.renderExternalReviews(mockDoc, sec, box, {
    page: 1,
    total_pages: 1,
    items: [
      {
        id: 1,
        type: 'article',
        title: '<img src=x onerror=alert(1)>《認識神》心得',
        source_name: '網協讀書會<script>',
        url: 'https://bookclub.taiwanbible.com/2026/12/knowing-god.html',
        summary: '只放簡介 <b>不解析 HTML</b>',
        approved_at: '2026-12-28 10:00:00',
      },
      {
        id: 2,
        type: 'video',
        title: '《認識神》導讀影片',
        source_name: '讀書會 Online',
        url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        video_id: 'dQw4w9WgXcQ',
        embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
        summary: '本集介紹全書重點。',
        approved_at: '2026-12-28 12:30:00',
      },
      {
        id: 3,
        type: 'article',
        title: '惡意文章連結',
        source_name: '壞站',
        url: 'javascript:alert(1)',
        summary: '不應出現',
      },
      {
        id: 4,
        type: 'video',
        title: '惡意影片嵌入',
        source_name: '壞站',
        url: 'https://evil.example/v',
        video_id: 'bad<id>',
        embed_url: 'https://evil.example/embed/123',
      },
    ],
  });

  check(count === 2, 'renders only 2 safe items and drops 2 unsafe items');
  check(sec.hidden === false, 'section becomes visible when valid items exist');

  const links = findAll(box, n => n.tagName === 'A');
  check(links.length === 2, 'renders 2 external links');
  for (const a of links) {
    check(a.getAttribute('target') === '_blank', 'external link sets target=_blank');
    check(a.getAttribute('rel') === 'noopener noreferrer', 'external link sets rel="noopener noreferrer"');
    check(/^https?:\/\//i.test(a.getAttribute('href') || ''), 'external link href is http/https');
  }

  // XSS 字串僅存在於 textContent，不會建立 <img> 或 <script> 或 <b> DOM 節點
  check(findAll(box, n => n.tagName === 'IMG' || n.tagName === 'SCRIPT' || n.tagName === 'B').length === 0, 'XSS payloads in title/source/summary stay pure textContent');
  check(links[0].textContent === '<img src=x onerror=alert(1)>《認識神》心得', 'article title preserved literally as textContent');

  const iframes = findAll(box, n => n.tagName === 'IFRAME');
  check(iframes.length === 1, 'renders exactly 1 YouTube iframe');
  check(iframes[0].getAttribute('src') === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'iframe src uses youtube-nocookie.com');
  check(iframes[0].getAttribute('loading') === 'lazy', 'iframe uses loading=lazy');
  check(iframes[0].getAttribute('referrerpolicy') === 'strict-origin-when-cross-origin', 'iframe sets strict-origin-when-cross-origin');
  check((iframes[0].getAttribute('title') || '').includes('《認識神》導讀影片'), 'iframe has accessible title');
}

// ── 4. 空清單或全遭過濾 → 區塊維持隱藏 ────────────────────────────────
{
  const sec = makeEl('section');
  sec.hidden = false;
  const box = makeEl('div');
  const c1 = ui.renderExternalReviews(mockDoc, sec, box, { page: 1, total_pages: 1, items: [] });
  check(c1 === 0 && sec.hidden === true, 'empty items hides section');

  const c2 = ui.renderExternalReviews(mockDoc, sec, box, {
    page: 1,
    total_pages: 1,
    items: [{ type: 'article', title: 'bad', url: 'data:text/html,x' }],
  });
  check(c2 === 0 && sec.hidden === true, 'all-invalid items hides section');
}

// ── 5. 分頁控制與首頁／中間空頁可到達安全項目 ──────────────────────────
{
  const sec = makeEl('section');
  const box = makeEl('div');
  let requestedPage = null;
  ui.renderExternalReviews(
    mockDoc,
    sec,
    box,
    {
      page: 1,
      total_pages: 3,
      items: [{ type: 'article', title: '第 1 篇', source_name: '讀書會', url: 'https://example.org/p1' }],
    },
    p => { requestedPage = p; }
  );
  const btns = findAll(box, n => n.tagName === 'BUTTON');
  check(btns.length === 2, 'pager renders prev and next buttons when total_pages > 1');
  check(btns[0].disabled === true && btns[1].disabled === false, 'page 1 disables prev and enables next');
  btns[1].listeners.click[0]();
  check(requestedPage === 2, 'clicking next requests page 2');
}

// 5a. 首頁全遭過濾或為空，但 total_pages=2 → 不可隱藏整區，必須保留分頁鈕讓讀者翻到第 2 頁安全項目
{
  const sec = makeEl('section');
  sec.hidden = true;
  const box = makeEl('div');
  const pages = {
    1: {
      page: 1,
      total_pages: 2,
      items: [{ type: 'article', title: '惡意舊資料', source_name: '壞站', url: 'javascript:alert(1)' }],
    },
    2: {
      page: 2,
      total_pages: 2,
      items: [{ type: 'article', title: '第二頁安全文章', source_name: '網協讀書會', url: 'https://bookclub.taiwanbible.com/p2' }],
    },
  };
  let renderedP2 = 0;
  function load(p) {
    renderedP2 = ui.renderExternalReviews(mockDoc, sec, box, pages[p], load);
  }
  const c1 = ui.renderExternalReviews(mockDoc, sec, box, pages[1], load);
  const btns1 = findAll(box, n => n.tagName === 'BUTTON');
  check(c1 === 0 && sec.hidden === false, 'empty first page with total_pages=2 keeps section visible');
  check(btns1.length === 2 && btns1[0].disabled === true && btns1[1].disabled === false, 'empty first page keeps next button enabled');
  btns1[1].listeners.click[0]();
  const links2 = findAll(box, n => n.tagName === 'A');
  check(renderedP2 === 1 && sec.hidden === false && links2.length === 1 && links2[0].textContent === '第二頁安全文章',
    'clicking next from empty first page reaches safe item on page 2');
}

// 5b. 中間頁（第 2/3 頁）全為空或全被濾除 → 保留前後翻頁鈕，皆可點擊前往第 1 與第 3 頁
{
  const sec = makeEl('section');
  sec.hidden = true;
  const box = makeEl('div');
  const visited = [];
  const cMid = ui.renderExternalReviews(
    mockDoc,
    sec,
    box,
    { page: 2, total_pages: 3, items: [] },
    p => { visited.push(p); }
  );
  const btns = findAll(box, n => n.tagName === 'BUTTON');
  check(cMid === 0 && sec.hidden === false, 'empty middle page with total_pages=3 keeps section visible');
  check(btns.length === 2 && btns[0].disabled === false && btns[1].disabled === false, 'empty middle page enables both prev and next buttons');
  btns[0].listeners.click[0]();
  btns[1].listeners.click[0]();
  check(JSON.stringify(visited) === JSON.stringify([1, 3]), 'empty middle page prev/next navigate to page 1 and page 3');
}

console.log(`PASS ${pass} / FAIL ${fail}`);
process.exit(fail > 0 ? 1 : 0);
