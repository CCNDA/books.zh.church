"use strict";
// 書目頁讀者評分與短評（M2-3；Asana 1218125899210184）
(function () {
  var sec = document.getElementById("secReviews");
  if (!sec) return;
  var m = location.pathname.match(/\/book\/(\d+)/);
  var bookId = m ? m[1] : new URLSearchParams(location.search).get("id");
  if (!bookId || !/^\d+$/.test(bookId)) return;

  var API = "/api";
  var MIN_CHARS = 70;
  var MAX_CHARS = 500;
  var state = { sort: "helpful", page: 1, data: null, editing: false, reportingId: null, helpfulPending: {} };

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }

  function safeAvatar(u) {
    return typeof u === "string" && /^https:\/\/[^\s"<>]+$/i.test(u) ? u : "";
  }

  function countChars(text) {
    return String(text || "").replace(/[\s\u3000]+/g, "").length;
  }

  function starsText(n) {
    var k = Math.max(0, Math.min(5, Math.round(Number(n) || 0)));
    return "★".repeat(k) + "☆".repeat(5 - k);
  }

  function formatDate(s) {
    return String(s || "").slice(0, 10);
  }

  function csrfToken() {
    return (state.data && state.data.me && state.data.me.csrf) || "";
  }

  function apiFetch(url, opts) {
    opts = opts || {};
    opts.credentials = "same-origin";
    opts.headers = Object.assign({ "Accept": "application/json" }, opts.headers || {});
    if (opts.body !== undefined) {
      opts.headers["Content-Type"] = "application/json";
    }
    var tok = csrfToken();
    if (tok && opts.method && opts.method !== "GET") {
      opts.headers["X-CSRF-Token"] = tok;
    }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        return { ok: r.ok, status: r.status, json: j };
      });
    });
  }

  function errMsg(res, fallback) {
    if (res && res.json && res.json.error) {
      if (typeof res.json.error === "string") return res.json.error;
      if (res.json.error.message) return res.json.error.message;
    }
    return fallback || "操作失敗，請稍後再試";
  }

  function load() {
    var url = API + "/books/" + encodeURIComponent(bookId) + "/reviews?sort=" + encodeURIComponent(state.sort) + "&page=" + state.page;
    apiFetch(url).then(function (res) {
      if (!res.ok || !res.json || !res.json.data) {
        sec.hidden = true;
        return;
      }
      state.data = res.json.data;
      sec.hidden = false;
      render();
    }).catch(function () {
      sec.hidden = true;
    });
  }

  function renderSummary(d) {
    var count = Number(d.review_count) || 0;
    var avg = d.rating_avg;
    var left;
    if (avg !== null && avg !== undefined && count >= (d.rating_threshold || 3)) {
      left = '<div class="rv-avg"><span class="rv-avg-num">' + esc(Number(avg).toFixed(1)) + '</span>'
        + '<span class="rv-stars" aria-label="平均 ' + esc(avg) + ' 顆星">' + starsText(avg) + '</span>'
        + '<span class="rv-cnt">共 ' + esc(count) + ' 則短評</span></div>';
    } else if (count > 0) {
      left = '<div class="rv-avg"><span class="rv-cnt">已有 ' + esc(count) + ' 人評分（滿 ' + esc(d.rating_threshold || 3) + ' 則顯示平均星數）</span></div>';
    } else {
      left = '<div class="rv-avg"><span class="rv-cnt">尚無讀者短評，歡迎分享您的閱讀心得。</span></div>';
    }
    var sortBar = '<div class="rv-sort" role="group" aria-label="短評排序">'
      + '<button type="button" class="rv-sort-btn' + (state.sort === "helpful" ? " on" : "") + '" data-sort="helpful" aria-pressed="' + (state.sort === "helpful" ? "true" : "false") + '">最實用</button>'
      + '<button type="button" class="rv-sort-btn' + (state.sort === "new" ? " on" : "") + '" data-sort="new" aria-pressed="' + (state.sort === "new" ? "true" : "false") + '">最新</button>'
      + '</div>';
    return '<div class="rv-head">' + left + sortBar + '</div>';
  }

  function renderForm(ratingVal, bodyVal, isEdit) {
    var stars = "";
    for (var i = 1; i <= 5; i++) {
      var active = i <= ratingVal;
      stars += '<button type="button" class="rv-star-pick' + (active ? " on" : "") + '" data-star="' + i + '" aria-label="給 ' + i + ' 顆星" aria-pressed="' + (i === ratingVal ? "true" : "false") + '">' + (active ? "★" : "☆") + '</button>';
    }
    var cnt = countChars(bodyVal);
    var cntCls = (cnt >= MIN_CHARS && cnt <= MAX_CHARS) ? "rv-counter ok" : "rv-counter";
    return '<form class="rv-form" id="rvForm" novalidate>'
      + '<div class="rv-form-row"><span class="rv-label">我的評分：</span>'
      + '<div class="rv-star-group" id="rvStarGroup" role="radiogroup" aria-label="選擇星數">' + stars + '</div>'
      + '<input type="hidden" id="rvRating" value="' + esc(ratingVal || 0) + '"></div>'
      + '<label class="rv-label" for="rvBody">閱讀短評（70～500 字，空白不計，不可貼網址）</label>'
      + '<textarea id="rvBody" class="rv-textarea" rows="5" maxlength="1000" placeholder="請分享您對本書的閱讀心得、受幫助之處或適合的讀者群（至少 70 字，不含空白）…">' + esc(bodyVal) + '</textarea>'
      + '<div class="rv-form-foot">'
      + '<span id="rvCounter" class="' + cntCls + '">目前 ' + cnt + ' / ' + MIN_CHARS + '–' + MAX_CHARS + ' 字</span>'
      + '<div class="rv-form-actions">'
      + (isEdit ? '<button type="button" class="btn rv-sm" id="rvCancelEdit">取消</button>' : '')
      + '<button type="submit" class="btn primary rv-sm" id="rvSubmit">' + (isEdit ? '儲存修改' : '發表短評') + '</button>'
      + '</div></div>'
      + '<p class="rv-msg" id="rvFormMsg" role="status" aria-live="polite"></p>'
      + '</form>';
  }

  function renderComposer(d) {
    if (!d.me) {
      var ret = encodeURIComponent("/book/" + bookId);
      return '<div class="rv-guest"><a class="btn primary rv-sm" href="/login.php?r=' + ret + '">登入撰寫短評</a>'
        + '<span class="rv-hint">每本書可發表一則五星評分與 70–500 字短評</span></div>';
    }
    var mine = d.my_review;
    if (!mine) {
      return renderForm(0, "", false);
    }
    if (state.editing && mine.status !== "hidden") {
      return renderForm(mine.rating, mine.body, true);
    }
    var stBadge = mine.status === "hidden"
      ? '<span class="rv-badge hidden">已隱藏</span>'
      : (mine.status === "pending" ? '<span class="rv-badge pending">審核中</span>' : '<span class="rv-badge pub">公開中</span>');
    return '<div class="rv-mine">'
      + '<div class="rv-mine-hd"><strong>我的短評</strong> ' + stBadge
      + ' <span class="rv-stars" aria-label="' + esc(mine.rating) + ' 顆星">' + starsText(mine.rating) + '</span>'
      + ' <span class="rv-date">' + esc(formatDate(mine.updated_at || mine.created_at)) + '</span></div>'
      + (mine.status === "hidden" ? '<p class="rv-hint">此短評目前為隱藏狀態，無法編輯，您可選擇刪除。</p>' : '')
      + '<p class="rv-body">' + esc(mine.body) + '</p>'
      + '<div class="rv-mine-actions">'
      + (mine.status !== "hidden" ? '<button type="button" class="btn rv-sm" id="rvEditBtn">編輯</button>' : '')
      + '<button type="button" class="btn rv-sm rv-danger" id="rvDeleteBtn">刪除</button>'
      + '<span class="rv-msg" id="rvMineMsg" role="status" aria-live="polite"></span>'
      + '</div></div>';
  }

  function renderReportForm(rid) {
    return '<form class="rv-report-form" data-report-form="' + rid + '">'
      + '<label>檢舉原因：'
      + '<select name="reason" required>'
      + '<option value="ad">廣告</option>'
      + '<option value="abuse">人身攻擊</option>'
      + '<option value="off_topic">與本書無關</option>'
      + '<option value="other">其他</option>'
      + '</select></label>'
      + '<input type="text" name="note" maxlength="200" placeholder="補充說明（選填，200 字內）">'
      + '<button type="submit" class="btn primary rv-sm">送出檢舉</button>'
      + '<button type="button" class="btn rv-sm" data-cancel-report="1">取消</button>'
      + '<span class="rv-msg" data-report-msg="1" role="status" aria-live="polite"></span>'
      + '</form>';
  }

  function renderItems(d) {
    if (!d.items || !d.items.length) return "";
    var html = '<ul class="rv-list">';
    for (var i = 0; i < d.items.length; i++) {
      var it = d.items[i];
      var av = safeAvatar(it.avatar_url);
      var avHtml = av
        ? '<img class="rv-av" src="' + esc(av) + '" alt="" loading="lazy">'
        : '<span class="rv-av rv-av-ph" aria-hidden="true">' + esc((it.member_name || "會").charAt(0)) + '</span>';
      var actions = "";
      if (!it.is_mine) {
        actions += '<button type="button" class="rv-act' + (it.helpful_by_me ? ' on' : '') + '" data-helpful="' + it.review_id + '" aria-pressed="' + (it.helpful_by_me ? 'true' : 'false') + '"' + (state.helpfulPending[it.review_id] ? ' disabled' : '') + '>👍 實用（' + esc(it.helpful_cnt) + '）</button>';
        actions += '<button type="button" class="rv-act rv-act-report" data-report="' + it.review_id + '">檢舉</button>';
      } else {
        actions += '<span class="rv-cnt">👍 實用（' + esc(it.helpful_cnt) + '）</span>';
      }
      html += '<li class="rv-card" data-rid="' + it.review_id + '">'
        + '<div class="rv-card-hd">' + avHtml
        + '<span class="rv-author">' + esc(it.member_name) + '</span>'
        + '<span class="rv-stars" aria-label="' + esc(it.rating) + ' 顆星">' + starsText(it.rating) + '</span>'
        + '<span class="rv-date">' + esc(formatDate(it.created_at)) + '</span></div>'
        + '<p class="rv-body">' + esc(it.body) + '</p>'
        + '<div class="rv-card-ft">' + actions + '<span class="rv-msg" data-item-msg="' + it.review_id + '" role="status" aria-live="polite"></span></div>'
        + (state.reportingId === it.review_id ? renderReportForm(it.review_id) : '')
        + '</li>';
    }
    html += '</ul>';
    if (d.total_pages > 1) {
      html += '<div class="rv-pager">'
        + '<button type="button" class="btn rv-sm" data-page="' + (d.page - 1) + '"' + (d.page <= 1 ? ' disabled' : '') + '>上一頁</button>'
        + '<span class="rv-cnt">第 ' + esc(d.page) + ' / ' + esc(d.total_pages) + ' 頁</span>'
        + '<button type="button" class="btn rv-sm" data-page="' + (d.page + 1) + '"' + (d.page >= d.total_pages ? ' disabled' : '') + '>下一頁</button>'
        + '</div>';
    }
    return html;
  }

  function render() {
    var d = state.data;
    var box = document.getElementById("bReviews");
    if (!box || !d) return;
    box.innerHTML = renderSummary(d) + renderComposer(d) + renderItems(d);
    bindEvents(box);
  }

  function bindEvents(box) {
    box.querySelectorAll("[data-sort]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var s = btn.getAttribute("data-sort");
        if (s && s !== state.sort) {
          state.sort = s;
          state.page = 1;
          load();
        }
      });
    });

    box.querySelectorAll("[data-page]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        var p = parseInt(btn.getAttribute("data-page") || "1", 10);
        if (p >= 1) {
          state.page = p;
          load();
        }
      });
    });

    var form = document.getElementById("rvForm");
    if (form) {
      var ratingInput = document.getElementById("rvRating");
      var bodyInput = document.getElementById("rvBody");
      var counter = document.getElementById("rvCounter");
      var msgEl = document.getElementById("rvFormMsg");
      var submitBtn = document.getElementById("rvSubmit");

      form.querySelectorAll("[data-star]").forEach(function (sb) {
        sb.addEventListener("click", function () {
          var v = parseInt(sb.getAttribute("data-star") || "0", 10);
          ratingInput.value = String(v);
          form.querySelectorAll("[data-star]").forEach(function (b) {
            var k = parseInt(b.getAttribute("data-star") || "0", 10);
            var on = k <= v;
            b.classList.toggle("on", on);
            b.textContent = on ? "★" : "☆";
            b.setAttribute("aria-pressed", k === v ? "true" : "false");
          });
        });
      });

      bodyInput.addEventListener("input", function () {
        var c = countChars(bodyInput.value);
        counter.textContent = "目前 " + c + " / " + MIN_CHARS + "–" + MAX_CHARS + " 字";
        counter.className = (c >= MIN_CHARS && c <= MAX_CHARS) ? "rv-counter ok" : "rv-counter";
      });

      var cancelBtn = document.getElementById("rvCancelEdit");
      if (cancelBtn) {
        cancelBtn.addEventListener("click", function () {
          state.editing = false;
          render();
        });
      }

      form.addEventListener("submit", function (e) {
        e.preventDefault();
        var rating = parseInt(ratingInput.value || "0", 10);
        var body = bodyInput.value || "";
        var cnt = countChars(body);
        if (rating < 1 || rating > 5) {
          msgEl.textContent = "請先點選 1 到 5 顆星評分";
          return;
        }
        if (cnt < MIN_CHARS) {
          msgEl.textContent = "短評至少需 " + MIN_CHARS + " 字（不含空白，目前 " + cnt + " 字）";
          return;
        }
        if (cnt > MAX_CHARS) {
          msgEl.textContent = "短評上限 " + MAX_CHARS + " 字（不含空白，目前 " + cnt + " 字）";
          return;
        }
        submitBtn.disabled = true;
        msgEl.textContent = "送出中…";
        var isEdit = state.editing && state.data && state.data.my_review;
        var url = isEdit
          ? API + "/reviews/" + encodeURIComponent(state.data.my_review.review_id)
          : API + "/books/" + encodeURIComponent(bookId) + "/reviews";
        apiFetch(url, {
          method: isEdit ? "PUT" : "POST",
          body: JSON.stringify({ rating: rating, body: body })
        }).then(function (res) {
          if (!res.ok) {
            submitBtn.disabled = false;
            msgEl.textContent = errMsg(res, "送出失敗，請稍後再試");
            return;
          }
          state.editing = false;
          state.page = 1;
          load();
        }).catch(function () {
          submitBtn.disabled = false;
          msgEl.textContent = "網路連線異常，請稍後再試";
        });
      });
    }

    var editBtn = document.getElementById("rvEditBtn");
    if (editBtn) {
      editBtn.addEventListener("click", function () {
        state.editing = true;
        render();
      });
    }

    var delBtn = document.getElementById("rvDeleteBtn");
    if (delBtn && state.data && state.data.my_review) {
      delBtn.addEventListener("click", function () {
        if (!window.confirm("確定要刪除這則短評嗎？刪除後無法復原。")) return;
        delBtn.disabled = true;
        var mineMsg = document.getElementById("rvMineMsg");
        apiFetch(API + "/reviews/" + encodeURIComponent(state.data.my_review.review_id), {
          method: "DELETE",
          body: JSON.stringify({})
        }).then(function (res) {
          if (!res.ok) {
            delBtn.disabled = false;
            if (mineMsg) mineMsg.textContent = errMsg(res, "刪除失敗");
            return;
          }
          state.editing = false;
          load();
        }).catch(function () {
          delBtn.disabled = false;
          if (mineMsg) mineMsg.textContent = "網路連線異常，請稍後再試";
        });
      });
    }

    box.querySelectorAll("[data-helpful]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        if (!state.data || !state.data.me) {
          location.href = "/login.php?r=" + encodeURIComponent("/book/" + bookId);
          return;
        }
        var rid = btn.getAttribute("data-helpful");
        if (state.helpfulPending[rid]) return;
        state.helpfulPending[rid] = true;
        btn.disabled = true;
        // 等回應的時候，打開或取消檢舉會重畫卡片，原本那顆按鈕就不在畫面上了。
        // 所以回應回來時先寫回 state，再更新「現在畫面上」的那一顆（不整個重畫，免得清掉填到一半的檢舉）
        var done = function () {
          delete state.helpfulPending[rid];
          var live = box.querySelector('[data-helpful="' + rid + '"]');
          if (live) live.disabled = false;
          return live;
        };
        apiFetch(API + "/reviews/" + encodeURIComponent(rid) + "/helpful", {
          method: "POST",
          body: JSON.stringify({})
        }).then(function (res) {
          var live = done();
          var im = box.querySelector('[data-item-msg="' + rid + '"]');
          if (!res.ok) {
            if (im) im.textContent = errMsg(res, "操作失敗");
            return;
          }
          var rd = res.json && res.json.data;
          if (rd) {
            (state.data.items || []).forEach(function (it) {
              if (String(it.review_id) === String(rid)) {
                it.helpful_by_me = !!rd.helpful;
                it.helpful_cnt = rd.helpful_cnt;
              }
            });
            if (live) {
              live.classList.toggle("on", !!rd.helpful);
              live.setAttribute("aria-pressed", rd.helpful ? "true" : "false");
              live.textContent = "👍 實用（" + rd.helpful_cnt + "）";
            }
            if (im) im.textContent = "";
          }
        }).catch(done);
      });
    });

    box.querySelectorAll("[data-report]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        if (!state.data || !state.data.me) {
          location.href = "/login.php?r=" + encodeURIComponent("/book/" + bookId);
          return;
        }
        var rid = parseInt(btn.getAttribute("data-report") || "0", 10);
        state.reportingId = (state.reportingId === rid) ? null : rid;
        render();
      });
    });

    var cancelRep = box.querySelector("[data-cancel-report]");
    if (cancelRep) {
      cancelRep.addEventListener("click", function () {
        state.reportingId = null;
        render();
      });
    }

    var repForm = box.querySelector("[data-report-form]");
    if (repForm) {
      repForm.addEventListener("submit", function (e) {
        e.preventDefault();
        var rid = repForm.getAttribute("data-report-form");
        var reason = repForm.querySelector('[name="reason"]').value;
        var note = repForm.querySelector('[name="note"]').value;
        var rmsg = repForm.querySelector("[data-report-msg]");
        var sbtn = repForm.querySelector('[type="submit"]');
        sbtn.disabled = true;
        apiFetch(API + "/reviews/" + encodeURIComponent(rid) + "/report", {
          method: "POST",
          body: JSON.stringify({ reason: reason, note: note })
        }).then(function (res) {
          if (!res.ok) {
            sbtn.disabled = false;
            if (rmsg) rmsg.textContent = errMsg(res, "檢舉失敗");
            return;
          }
          state.reportingId = null;
          render();
          var im = document.querySelector('[data-item-msg="' + rid + '"]');
          if (im) im.textContent = "已收到您的檢舉，感謝回報。";
        }).catch(function () {
          sbtn.disabled = false;
          if (rmsg) rmsg.textContent = "網路連線異常，請稍後再試";
        });
      });
    }
  }

  load();
})();
