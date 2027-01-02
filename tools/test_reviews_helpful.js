"use strict";
// 短評「實用」：回應還沒到就打開／取消檢舉，畫面上的數字也要對（小鹿 2027-01-02 審 1.34.1）
// 跑法：node tools/test_reviews_helpful.js（不用瀏覽器、不連網；用最小的假 DOM 跑真的 reviews.js）
const fs = require("fs"), path = require("path"), vm = require("vm");
const SRC = fs.readFileSync(process.env.REVIEWS_JS || path.join(__dirname, "../public/assets/reviews.js"), "utf8");
let fail = 0;
function check(name, got, want) {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  if (!ok) fail++;
  console.log((ok ? "PASS " : "FAIL ") + name + (ok ? "" : "  得到 " + JSON.stringify(got) + "，要 " + JSON.stringify(want)));
}

class El {
  constructor(tag, attrs, text) {
    this.tag = tag; this.attrs = attrs; this.textContent = text; this.on = {}; this.disabled = "disabled" in attrs; this.hidden = false;
    const self = this;
    this.classList = { toggle(c, v) { const s = new Set((self.attrs.class || "").split(" ").filter(Boolean)); v ? s.add(c) : s.delete(c); self.attrs.class = [...s].join(" "); } };
  }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  addEventListener(t, f) { (this.on[t] = this.on[t] || []).push(f); }
  click() { if (!this.disabled) (this.on.click || []).forEach((f) => f({ preventDefault() {} })); }
  querySelector() { return new El("x", {}, ""); }
}
class Box extends El {
  constructor() { super("div", {}, ""); this.kids = []; }
  set innerHTML(h) {
    this.kids = [...h.matchAll(/<([a-z]+)((?:\s+[\w-]+(?:="[^"]*")?)*)\s*>([^<]*)/g)].map((m) => {
      const a = {}; for (const x of m[2].matchAll(/([\w-]+)(?:="([^"]*)")?/g)) a[x[1]] = x[2] || ""; return new El(m[1], a, m[3]);
    });
  }
  querySelectorAll(sel) { const m = sel.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/); return this.kids.filter((k) => m[1] in k.attrs && (m[2] === undefined || k.attrs[m[1]] === m[2])); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}
const tick = () => new Promise((r) => setTimeout(r, 0));

async function page() {
  const box = new Box(), sec = new El("section", {}, ""), posts = [];
  const data = { review_count: 1, rating_avg: null, me: { csrf: "x" }, my_review: null, page: 1, total_pages: 1,
    items: [{ review_id: 7, member_name: "甲", rating: 5, body: "b", created_at: "2027-01-02", helpful_cnt: 0, helpful_by_me: false, is_mine: false }] };
  const ctx = {
    document: { getElementById: (id) => (id === "secReviews" ? sec : id === "bReviews" ? box : null), querySelector: (s) => box.querySelector(s) },
    location: { pathname: "/book/1", search: "", href: "" }, URLSearchParams, window: {}, console,
    fetch(url, o) {
      if (!o.method) return Promise.resolve({ ok: true, status: 200, json: async () => ({ data }) });
      return new Promise((res, rej) => posts.push({ url, ok: (d) => res({ ok: true, status: 200, json: async () => ({ data: d }) }),
        err: () => res({ ok: false, status: 429, json: async () => ({ error: "太快了" }) }), drop: () => rej(new Error("斷線")) }));
    }
  };
  vm.runInNewContext(SRC, ctx); await tick(); await tick();
  const btn = () => box.querySelector('[data-helpful="7"]');
  return { box, posts, btn, view: () => [btn().textContent, btn().getAttribute("aria-pressed"), btn().disabled],
    report: () => box.querySelector('[data-report="7"]').click(), cancel: () => box.querySelector("[data-cancel-report]").click(), form: () => !!box.querySelector("[data-report-form]") };
}

(async () => {
  let p = await page();
  p.btn().click();
  check("按下去：送一次、按鈕先停用", [p.posts.length, p.btn().disabled], [1, true]);
  p.posts[0].ok({ helpful: true, helpful_cnt: 1 }); await tick(); await tick();
  check("正常回應：數字變 1", p.view(), ["👍 實用（1）", "true", false]);
  p.report(); check("之後打開檢舉：還是 1", p.view(), ["👍 實用（1）", "true", false]);
  p.cancel(); check("取消檢舉：還是 1", p.view(), ["👍 實用（1）", "true", false]);

  p = await page();
  p.btn().click(); p.report();
  check("回應還沒到就打開檢舉：按鈕還是停用", [p.form(), p.btn().disabled], [true, true]);
  p.btn().click(); check("這時再按不會重送", p.posts.length, 1);
  p.posts[0].ok({ helpful: true, helpful_cnt: 1 }); await tick(); await tick();
  check("回應到了：檢舉開著，數字就變 1", [p.form(), ...p.view()], [true, "👍 實用（1）", "true", false]);
  p.cancel(); check("取消檢舉：還是 1", p.view(), ["👍 實用（1）", "true", false]);

  p = await page();
  p.report(); p.btn().click(); p.cancel();
  p.posts[0].ok({ helpful: true, helpful_cnt: 1 }); await tick(); await tick();
  check("開著檢舉時按實用、回應前取消檢舉：數字變 1", p.view(), ["👍 實用（1）", "true", false]);

  for (const k of ["err", "drop"]) {
    p = await page();
    p.btn().click(); p.report(); p.posts[0][k](); await tick(); await tick();
    check("回應失敗（" + k + "）：數字不變、可以再按", p.view(), ["👍 實用（0）", "false", false]);
    p.btn().click(); check("再按會重新送出（" + k + "）", p.posts.length, 2);
  }
  console.log(fail ? "失敗 " + fail + " 項" : "全過"); process.exit(fail ? 1 : 0);
})();
