// 頁尾廣告（Google Ad Manager／GPT；Asana 1221697650481812，熊哥 2026-12-21 照版位草案做）
// 只放在內容全部之後、頁尾之前（app/lib/ads.php 的 ads_block()；首頁 index.html 同一段標記）。
// 桌機兩個 300x250 並排、手機一個；捲到附近才載入 gpt.js 和要廣告，沒有廣告就整塊收起來。
(function () {
  'use strict';

  // ── 設定：版位代碼（網路 1002710；小秘 12/21 用 Ad Manager API 開好，信 1a295e16b832d344）──
  // 要暫停全站廣告：enabled 改 false（頁面上的區塊會一直保持隱藏，不載入任何 Google 程式）。
  var CONFIG = {
    enabled: true,
    network: '1002710',
    desktop: ['books_pc_300x250', 'books_pc_300x250_b'],
    mobile: ['books_m_300x250'],
    size: [300, 250],
    desktopQuery: '(min-width: 660px)', // 兩個 300 寬並排＋間距放得下才算桌機
    loadMargin: '600px', // 區塊離畫面多遠開始載 gpt.js
    giveUpMs: 8000 // 區塊進到畫面後等多久沒有任何回應就收起
  };

  var box = document.querySelector('[data-ads]');
  if (!CONFIG.enabled || !box || box.getAttribute('data-ads-init')) return;
  box.setAttribute('data-ads-init', '1');

  var desktop = window.matchMedia ? window.matchMedia(CONFIG.desktopQuery).matches : true;
  var units = desktop ? CONFIG.desktop : CONFIG.mobile;
  var row = box.querySelector('.ad-row');
  if (!row || !units.length) return;

  // 樣式跟著程式走：沒有這支程式就不會出現空框
  if (!document.getElementById('ads-style')) {
    var st = document.createElement('style');
    st.id = 'ads-style';
    st.textContent =
      '.ad-foot{max-width:1100px;margin:40px auto 0;padding:0 16px;text-align:center}' +
      '.ad-foot .ad-lbl{margin:0 0 8px;font-size:.75rem;letter-spacing:.1em;color:var(--ink-soft,#5c7482)}' +
      '.ad-foot .ad-row{display:flex;flex-wrap:wrap;justify-content:center;gap:24px}' +
      '.ad-foot .ad-slot{width:' + CONFIG.size[0] + 'px;min-height:' + CONFIG.size[1] + 'px}';
    document.head.appendChild(st);
  }

  var ids = [];
  units.forEach(function (unit, i) {
    var el = document.createElement('div');
    el.className = 'ad-slot';
    el.id = 'ad-slot-' + (i + 1);
    row.appendChild(el);
    ids.push({ id: el.id, path: '/' + CONFIG.network + '/' + unit });
  });
  box.hidden = false; // 先把高度留好（.ad-slot min-height），廣告回來時版面不跳
  // 收起整塊（連「廣告」字樣）：沒填滿、gpt.js 載不到（廣告阻擋、連不上）、或一直沒有回應時都走這裡，不留空白框（小布 12/21 審查）
  var filled = false; // 有任一格真的有廣告就不收
  var done = false; // 已經有結果（有廣告或已收起），保險計時不用再看
  function collapse() { box.hidden = true; done = true; }

  window.googletag = window.googletag || { cmd: [] };
  var googletag = window.googletag;
  googletag.cmd.push(function () {
    var pubads = googletag.pubads();
    var defined = 0;
    ids.forEach(function (s) {
      var slot = googletag.defineSlot(s.path, CONFIG.size, s.id);
      if (slot) { slot.addService(pubads); defined++; }
    });
    if (!defined) { collapse(); return; }
    var empty = 0;
    pubads.addEventListener('slotRenderEnded', function (e) {
      if (!e.isEmpty) { filled = true; done = true; }
      if (e.isEmpty && ++empty >= defined) collapse(); // 一個廣告都沒有：連「廣告」字樣一起收
    });
    // 舊寫法 enableSingleRequest／collapseEmptyDivs／enableLazyLoad 已不建議用（GPT 訊息 #170），改用 setConfig 同樣三項：
    // 一次要齊（同官網）；沒填滿就收起空框（ON_NO_FILL＝collapseEmptyDivs()）；捲到附近才要、才畫
    googletag.setConfig({
      singleRequest: true,
      collapseDiv: 'ON_NO_FILL',
      lazyLoad: { fetchMarginPercent: 100, renderMarginPercent: 50, mobileScaling: 2.0 }
    });
    googletag.enableServices();
    ids.forEach(function (s) { googletag.display(s.id); });
  });

  var loaded = false;
  function loadGpt() {
    if (loaded) return;
    loaded = true;
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';
    s.crossOrigin = 'anonymous';
    s.onerror = collapse;
    document.head.appendChild(s);
  }
  // 保險：區塊「一直待在畫面裡」CONFIG.giveUpMs 都沒有任何一格廣告（被阻擋程式換成空殼、某格卡住等）就收起。
  // 進畫面才起算、離開畫面就取消（小雙 12/21 審查：首頁書目還沒載入時區塊先出現在畫面裡、
  // 接著被書目推到很下面，原本的寫法會在讀者捲到之前就收掉）；有結果後不再看。
  if ('IntersectionObserver' in window) {
    var giveUp = null;
    var seen = new IntersectionObserver(function (entries) {
      if (done) { seen.disconnect(); return; }
      var visible = entries.some(function (en) { return en.isIntersecting; });
      if (visible && giveUp === null) {
        giveUp = setTimeout(function () { giveUp = null; if (!filled) { collapse(); seen.disconnect(); } }, CONFIG.giveUpMs);
      } else if (!visible && giveUp !== null) {
        clearTimeout(giveUp);
        giveUp = null;
      }
    });
    seen.observe(box);
  }
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (entries) {
      if (entries.some(function (en) { return en.isIntersecting; })) { io.disconnect(); loadGpt(); }
    }, { rootMargin: CONFIG.loadMargin });
    io.observe(box);
  } else {
    loadGpt();
  }
})();
