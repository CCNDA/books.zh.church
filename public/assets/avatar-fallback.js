// 會員頭像載入失敗（例如外部圖檔 404）改顯示首字圓形佔位，避免破圖（Asana 1221829411305081）。
// 使用同源外部腳本而非行內 onerror，讓 /me.php、/login_confirm.php 維持 strict CSP（script-src 'self'，不開 unsafe-inline）。
(function () {
  document.querySelectorAll('img[data-avatar-fallback]').forEach(function (img) {
    function showFallback() {
      img.hidden = true;
      var ph = img.nextElementSibling;
      if (ph && ph.classList.contains('ph')) {
        ph.hidden = false;
      }
    }
    img.addEventListener('error', showFallback);
    if (img.complete && img.naturalWidth === 0) {
      showFallback();
    }
  });
})();
