"use strict";
// 書目頁「各地心得與影片」區塊（M3-2；Asana 1221845261779889）
// 版權甲案：僅顯示標題＋來源名稱＋連結＋簡介（≤100 字），影片限 YouTube 官方隱私增強嵌入（youtube-nocookie.com）。
(function (root) {
  var YT_ID_RE = /^[A-Za-z0-9_-]{11}$/;
  var YT_EMBED_RE = /^https:\/\/www\.youtube-nocookie\.com\/embed\/([A-Za-z0-9_-]{11})$/;
  var YT_EMBED_PREFIX = "https://www.youtube-nocookie.com/embed/";
  var CTRL_RE = /[\x00-\x1f\x7f]/;

  function safeHttpUrl(u) {
    if (typeof u !== "string") return null;
    if (u === "" || CTRL_RE.test(u)) return null;
    return /^https?:\/\/[^\s<>"'\\]+$/i.test(u) ? u : null;
  }

  function safeYoutubeEmbedUrl(item) {
    if (!item || typeof item !== "object") return null;
    if (typeof item.video_id === "string" && YT_ID_RE.test(item.video_id)) {
      return YT_EMBED_PREFIX + item.video_id;
    }
    if (typeof item.embed_url === "string") {
      var m = item.embed_url.match(YT_EMBED_RE);
      if (m) return YT_EMBED_PREFIX + m[1];
    }
    return null;
  }

  function formatDate(s) {
    return typeof s === "string" ? s.slice(0, 10) : "";
  }

  function buildMetaRow(doc, type, sourceName, approvedAt) {
    var meta = doc.createElement("div");
    meta.className = "er-card-meta";

    var badge = doc.createElement("span");
    badge.className = "er-badge " + (type === "video" ? "er-badge-video" : "er-badge-article");
    badge.textContent = type === "video" ? "YouTube 影片" : "文章心得";
    meta.appendChild(badge);

    if (sourceName) {
      var src = doc.createElement("span");
      src.className = "er-source";
      src.textContent = "來源：" + sourceName;
      meta.appendChild(src);
    }

    var dateStr = formatDate(approvedAt);
    if (dateStr) {
      var dt = doc.createElement("time");
      dt.className = "er-date";
      dt.setAttribute("datetime", dateStr);
      dt.textContent = dateStr;
      meta.appendChild(dt);
    }
    return meta;
  }

  function buildExternalLink(doc, url, text) {
    var a = doc.createElement("a");
    a.setAttribute("href", url);
    a.setAttribute("target", "_blank");
    a.setAttribute("rel", "noopener noreferrer");
    a.textContent = text;
    return a;
  }

  function buildItemNode(doc, item) {
    if (!item || typeof item !== "object") return null;
    var type = item.type === "video" ? "video" : (item.type === "article" ? "article" : null);
    if (!type) return null;

    var title = typeof item.title === "string" ? item.title.trim() : "";
    var sourceName = typeof item.source_name === "string" ? item.source_name.trim() : "";
    var summary = typeof item.summary === "string" ? item.summary.trim() : "";
    var url = safeHttpUrl(item.url);

    if (type === "article") {
      if (!url || !title) return null;
    }

    var embedUrl = null;
    if (type === "video") {
      embedUrl = safeYoutubeEmbedUrl(item);
      if (!embedUrl || !title) return null;
    }

    var li = doc.createElement("li");
    li.className = "er-card " + (type === "video" ? "er-card-video" : "er-card-article");

    var article = doc.createElement("article");
    article.appendChild(buildMetaRow(doc, type, sourceName, item.approved_at));

    var h3 = doc.createElement("h3");
    h3.className = "er-title";
    if (url) {
      h3.appendChild(buildExternalLink(doc, url, title));
    } else {
      h3.textContent = title;
    }
    article.appendChild(h3);

    if (type === "video" && embedUrl) {
      var wrap = doc.createElement("div");
      wrap.className = "er-video-wrap";

      var iframe = doc.createElement("iframe");
      iframe.className = "er-iframe";
      iframe.setAttribute("src", embedUrl);
      iframe.setAttribute("title", "YouTube 影片：" + title);
      iframe.setAttribute("loading", "lazy");
      iframe.setAttribute("referrerpolicy", "strict-origin-when-cross-origin");
      iframe.setAttribute(
        "allow",
        "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
      );
      iframe.setAttribute("allowfullscreen", "");

      wrap.appendChild(iframe);
      article.appendChild(wrap);
    }

    if (summary) {
      var p = doc.createElement("p");
      p.className = "er-summary";
      p.textContent = summary;
      article.appendChild(p);
    }

    li.appendChild(article);
    return li;
  }

  function renderExternalReviews(doc, sec, box, data, onPage) {
    if (!sec || !box) return 0;
    while (box.firstChild) box.removeChild(box.firstChild);

    var rawItems = (data && Array.isArray(data.items)) ? data.items : [];
    var ul = doc.createElement("ul");
    ul.className = "er-list";

    var rendered = 0;
    for (var i = 0; i < rawItems.length; i++) {
      var node = buildItemNode(doc, rawItems[i]);
      if (node) {
        ul.appendChild(node);
        rendered++;
      }
    }

    var page = Number(data && data.page) || 1;
    var totalPages = Number(data && data.total_pages) || 1;
    var hasOtherPages = totalPages > 1 && typeof onPage === "function";

    if (rendered === 0 && !hasOtherPages) {
      sec.hidden = true;
      return 0;
    }

    if (rendered > 0) {
      box.appendChild(ul);
    } else {
      var emptyNote = doc.createElement("p");
      emptyNote.className = "er-empty";
      emptyNote.textContent = "本頁目前沒有可顯示的心得或影片，請切換其他頁碼。";
      box.appendChild(emptyNote);
    }

    if (hasOtherPages) {
      var pager = doc.createElement("nav");
      pager.className = "er-pager";
      pager.setAttribute("aria-label", "各地心得與影片分頁");

      var prev = doc.createElement("button");
      prev.type = "button";
      prev.className = "btn rv-sm";
      prev.textContent = "上一頁";
      prev.disabled = page <= 1;
      prev.addEventListener("click", function () {
        if (page > 1) onPage(page - 1);
      });

      var info = doc.createElement("span");
      info.className = "rv-cnt";
      info.textContent = "第 " + page + " / " + totalPages + " 頁";

      var next = doc.createElement("button");
      next.type = "button";
      next.className = "btn rv-sm";
      next.textContent = "下一頁";
      next.disabled = page >= totalPages;
      next.addEventListener("click", function () {
        if (page < totalPages) onPage(page + 1);
      });

      pager.appendChild(prev);
      pager.appendChild(info);
      pager.appendChild(next);
      box.appendChild(pager);
    }

    sec.hidden = false;
    return rendered;
  }

  var api = {
    safeHttpUrl: safeHttpUrl,
    safeYoutubeEmbedUrl: safeYoutubeEmbedUrl,
    renderExternalReviews: renderExternalReviews,
  };

  if (typeof module !== "undefined" && module.exports) {
    module.exports = api;
    return;
  }

  if (typeof document === "undefined" || typeof location === "undefined") return;
  var sec = document.getElementById("secExternalReviews");
  var box = document.getElementById("bExternalReviews");
  if (!sec || !box) return;

  var m = location.pathname.match(/\/book\/(\d+)/);
  var bookId = m ? m[1] : new URLSearchParams(location.search).get("id");
  if (!bookId || !/^\d+$/.test(bookId)) return;

  function loadPage(page) {
    var url = "/api/books/" + encodeURIComponent(bookId) + "/external-reviews?page=" + page;
    fetch(url, { headers: { Accept: "application/json" } })
      .then(function (r) {
        if (!r.ok) return null;
        return r.json().catch(function () { return null; });
      })
      .then(function (j) {
        if (!j || !j.data) {
          sec.hidden = true;
          return;
        }
        renderExternalReviews(document, sec, box, j.data, loadPage);
      })
      .catch(function () {
        sec.hidden = true;
      });
  }

  loadPage(1);
})(typeof window !== "undefined" ? window : globalThis);
