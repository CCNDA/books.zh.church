/* 書目頁：會員建議分類修改（Asana 1219954691392791）
 * 獨立於公開 HTML 快取之外：頁載入後以 same-origin 查詢 GET /api/books/{id}/category-suggestion，
 * 未登入只顯示登入提示連結；已登入可展開表單送出建議（防重複待審）。
 * 全程使用 DOM API 與 textContent，不使用 innerHTML，不寫樣板網址屬性。
 */
(function () {
  "use strict";

  var box = document.getElementById("catSuggestBox");
  if (!box) return;

  var m = location.pathname.match(/\/book\/(\d+)/);
  var bookId = m ? m[1] : new URLSearchParams(location.search).get("id");
  if (!bookId || !/^\d+$/.test(String(bookId))) return;

  var curCategoryId = null;
  var embedded = document.getElementById("bookData");
  if (embedded) {
    try {
      var parsed = JSON.parse(embedded.textContent || "null");
      if (parsed && parsed.category_id != null) {
        curCategoryId = Number(parsed.category_id);
      }
    } catch (_) {}
  }

  function clearEl(el) {
    while (el.firstChild) el.removeChild(el.firstChild);
  }

  function makeEl(tag, cls, text) {
    var el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text !== undefined && text !== null) el.textContent = text;
    return el;
  }

  function renderGuest() {
    clearEl(box);
    var p = makeEl("p", "cat-suggest-guest");
    p.appendChild(document.createTextNode("覺得這本書的分類不合適？"));
    var a = makeEl("a", "cat-suggest-login", "登入會員後可建議修改分類");
    a.href = "/login.php?return=" + encodeURIComponent("/book/" + bookId);
    p.appendChild(a);
    box.appendChild(p);
    box.hidden = false;
  }

  function renderPending(pending) {
    clearEl(box);
    var p = makeEl(
      "p",
      "cat-suggest-status",
      "已送出分類修改建議：改為「" + pending.suggested_category_name + "」（待管理員審核）"
    );
    p.setAttribute("role", "status");
    box.appendChild(p);
    box.hidden = false;
  }

  function renderMemberForm(state) {
    clearEl(box);
    var toggleBtn = makeEl("button", "cat-suggest-toggle", "✎ 建議修改分類");
    toggleBtn.type = "button";
    toggleBtn.setAttribute("aria-expanded", "false");
    toggleBtn.setAttribute("aria-controls", "catSuggestForm");

    var form = makeEl("form", "cat-suggest-form");
    form.id = "catSuggestForm";
    form.hidden = true;

    var row1 = makeEl("div", "cat-suggest-row");
    var lblCat = makeEl("label", "", "建議改為分類：");
    lblCat.htmlFor = "catSuggestSelect";
    var sel = document.createElement("select");
    sel.id = "catSuggestSelect";
    sel.name = "suggested_category_id";
    sel.required = true;

    var opt0 = document.createElement("option");
    opt0.value = "";
    opt0.textContent = "— 請選擇分類 —";
    sel.appendChild(opt0);

    var currentId = state.current_category_id != null ? Number(state.current_category_id) : curCategoryId;
    var cats = Array.isArray(state.categories) ? state.categories : [];
    for (var i = 0; i < cats.length; i++) {
      var c = cats[i];
      if (currentId !== null && Number(c.category_id) === currentId) continue;
      var opt = document.createElement("option");
      opt.value = String(c.category_id);
      opt.textContent = c.name;
      sel.appendChild(opt);
    }
    row1.appendChild(lblCat);
    row1.appendChild(sel);

    var row2 = makeEl("div", "cat-suggest-row");
    var lblReason = makeEl("label", "", "補充說明（選填，300 字內）：");
    lblReason.htmlFor = "catSuggestReason";
    var ta = document.createElement("textarea");
    ta.id = "catSuggestReason";
    ta.name = "reason";
    ta.rows = 2;
    ta.maxLength = 300;
    ta.placeholder = "例如：本書內容主要談職場見證與工作倫理，較適合歸入「職場工作」。";
    row2.appendChild(lblReason);
    row2.appendChild(ta);

    var actions = makeEl("div", "cat-suggest-actions");
    var submitBtn = makeEl("button", "btn primary cat-suggest-submit", "送出建議");
    submitBtn.type = "submit";
    var cancelBtn = makeEl("button", "btn cat-suggest-cancel", "取消");
    cancelBtn.type = "button";
    actions.appendChild(submitBtn);
    actions.appendChild(cancelBtn);

    var msg = makeEl("div", "cat-suggest-msg");
    msg.setAttribute("aria-live", "polite");

    form.appendChild(row1);
    form.appendChild(row2);
    form.appendChild(actions);
    form.appendChild(msg);

    toggleBtn.addEventListener("click", function () {
      var open = form.hidden;
      form.hidden = !open;
      toggleBtn.setAttribute("aria-expanded", open ? "true" : "false");
      if (open) sel.focus();
    });
    cancelBtn.addEventListener("click", function () {
      form.hidden = true;
      toggleBtn.setAttribute("aria-expanded", "false");
      msg.textContent = "";
      toggleBtn.focus();
    });

    form.addEventListener("submit", async function (ev) {
      ev.preventDefault();
      var chosen = Number(sel.value || 0);
      if (!chosen) {
        msg.textContent = "請先選擇要建議的分類。";
        sel.focus();
        return;
      }
      submitBtn.disabled = true;
      msg.textContent = "送出中…";
      try {
        var resp = await fetch("/api/books/" + encodeURIComponent(bookId) + "/category-suggestions", {
          method: "POST",
          credentials: "same-origin",
          headers: {
            "Content-Type": "application/json",
            "X-CSRF-Token": state.csrf || ""
          },
          body: JSON.stringify({
            suggested_category_id: chosen,
            reason: ta.value || "",
            csrf: state.csrf || ""
          })
        });
        var payload = await resp.json().catch(function () { return {}; });
        if (resp.ok && payload && payload.data) {
          renderPending({
            suggested_category_name: payload.data.suggested_category_name || sel.options[sel.selectedIndex].textContent
          });
          return;
        }
        msg.textContent = (payload && payload.error) ? payload.error : "送出失敗，請稍後再試。";
      } catch (_) {
        msg.textContent = "網路連線異常，請稍後再試。";
      } finally {
        submitBtn.disabled = false;
      }
    });

    box.appendChild(toggleBtn);
    box.appendChild(form);
    box.hidden = false;
  }

  async function init() {
    try {
      var r = await fetch("/api/books/" + encodeURIComponent(bookId) + "/category-suggestion", {
        credentials: "same-origin"
      });
      if (!r.ok) return;
      var j = await r.json();
      var d = j && j.data;
      if (!d || !d.enabled) return;
      if (!d.logged_in) {
        renderGuest();
        return;
      }
      if (d.pending) {
        renderPending(d.pending);
        return;
      }
      renderMemberForm(d);
    } catch (_) {
      // 網路或暫時異常時保持隱藏，不干擾書目主內容
    }
  }

  init();
})();
