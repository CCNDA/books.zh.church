"""新加坡證主每日新品 collect_new（new_arrivals.py --source ccsg）
用法：crawler/venv/bin/python tests/test_ccsg_collect.py   全過 exit 0
不連網：fetch／walk_api／walk_sitemap 換成假的，DATA 換成暫存目錄。"""
import sys, pathlib, tempfile, json
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import ccsg_crawler as c
from common import JsonlWriter, _cache_path
REAL_WALK_API = c.walk_api

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

B = c.BASE
def prod(pid, slug, name):
    return {"id": pid, "permalink": f"{B}/product/{slug}/", "name": name, "sku": "",
            "prices": {}, "images": [], "categories": []}

# 真的商品頁：<body> 有 postid-<商品 id>；「相關商品」區塊有好幾個別的 data-product_id（不能拿來當 pid）
PAGE = ('<html><body class="product-template-default single-product postid-{id}">'
        '<h1 class="product_title">{t}</h1>'
        '<a data-product_id="23">x</a><a data-product_id="26">y</a></body></html>')
NO_TITLE = '<html><body class="single-product postid-{id}"><p>商品頁但沒有書名</p></body></html>'
MAINT = '<html><body class="page"><h1>網站維護中</h1></body></html>'   # 200 但不是商品版面
calls = []

def setup(api, sitemap, broken=(), no_title=(), maint=(), api_fail=False):
    """api: {商品id: (slug, 名稱)}；sitemap: {slug: 頁面上的商品id}（API 有的 slug 也要列，id 照 API）
    假 fetch 跟 polite_fetch 一樣：快取檔在就讀快取（calls 不記，因為沒發請求）、200 就寫快取"""
    calls.clear()
    def fake_fetch(url, force=False):
        cp = _cache_path(c.CACHE, url, None)
        if cp.exists() and not force:
            return cp.read_text(encoding="utf-8")
        html = _serve(url)
        cp.parent.mkdir(parents=True, exist_ok=True)
        cp.write_text(html, encoding="utf-8")
        return html
    def _serve(url):
        calls.append(url)
        slug = url.rstrip("/").rsplit("/", 1)[-1]
        if slug in broken:
            raise RuntimeError("HTTP 500")
        if slug in maint:
            return MAINT
        if slug in no_title:
            return NO_TITLE.format(id=sitemap[slug])
        return PAGE.format(id=sitemap[slug], t="書頁" + slug)   # 書頁要有中文，不然 skip_reason 當英文書
    def fake_api(force=False, strict=False):
        check("  每日用 force＋strict 抓 API", (force, strict), (True, True))
        if api_fail:
            raise RuntimeError("API 第 3 頁失敗")
        out = {}
        for pid, (slug, name) in api.items():
            p = prod(pid, slug, name)
            out[c.norm_url(p["permalink"])] = p
        return out
    c.fetch = fake_fetch
    c.walk_api = fake_api
    c.walk_sitemap = lambda: [f"{B}/product/{s}/" for s in sitemap]

tmp = pathlib.Path(tempfile.mkdtemp())
c.DATA = tmp
c.CACHE = tmp / "cache"
def writer():
    return JsonlWriter(tmp / "ccsg_books.jsonl", key_field="pid")
def lines(name):
    p = tmp / name
    return [json.loads(l) for l in p.read_text(encoding="utf-8").splitlines()] if p.exists() else []

print("第一輪：API 2 本書＋1 件禮品、只在 sitemap 1 本（缺貨書）")
SM1 = {"book-a": 11, "book-b": 12, "gift": 13, "only-sm": 501}
setup({11: ("book-a", "甲書"), 12: ("book-b", "乙書"), 13: ("gift", "紅色木十字架")}, SM1)
w = writer(); got = c.collect_new(w); w.close()
check("回 3 本新書", sorted(r["title"] for r in got), sorted(["乙書", "甲書", "書頁only-sm"]))
check("API 的書 pid 用商品 id", sorted(r["pid"] for r in got if r["in_store_api"]), ["11", "12"])
check("只在 sitemap 的 pid 也用商品 id（頁面 postid，不是相關商品的 data-product_id）",
      [r["pid"] for r in got if not r["in_store_api"]], ["501"])
check("禮品記進 skipped", [r["pid"] for r in lines("ccsg_skipped.jsonl")], ["13"])
check("主檔 3 筆", len(lines("ccsg_books.jsonl")), 3)

print("第二輪：沒有新東西 → 不抓任何書頁、回空清單（不是 None）")
calls.clear()
w = writer(); got = c.collect_new(w); w.close()
check("回 []", got, [])
check("書頁請求 0 次（禮品、只在 sitemap 的也不重抓）", calls, [])

print("補貨：只在 sitemap 的 501 回到商品 API → 不算新書、主檔不多一筆（小布 12/19 探針）")
setup({11: ("book-a", "甲書"), 12: ("book-b", "乙書"), 13: ("gift", "紅色木十字架"),
       501: ("only-sm", "書頁only-sm")}, SM1)
w = writer(); got = c.collect_new(w); w.close()
check("回 []", got, [])
check("不抓書頁", calls, [])
check("主檔還是 3 筆", len(lines("ccsg_books.jsonl")), 3)

print("缺貨：API 的 12 掉出 API、只剩 sitemap → 不重抓、不多一筆")
setup({11: ("book-a", "甲書"), 13: ("gift", "紅色木十字架"), 501: ("only-sm", "書頁only-sm")}, SM1)
w = writer(); got = c.collect_new(w); w.close()
check("回 []", got, [])
check("不抓書頁", calls, [])
check("主檔還是 3 筆", len(lines("ccsg_books.jsonl")), 3)

print("新上架 2 本、cap=1 只做 1 本")
SM3 = dict(SM1, **{"book-c": 14, "book-d": 15})
setup({11: ("book-a", "甲書"), 12: ("book-b", "乙書"), 13: ("gift", "紅色木十字架"),
       14: ("book-c", "丙書"), 15: ("book-d", "丁書")}, SM3)
w = writer(); got = c.collect_new(w, cap=1); w.close()
check("只回 1 本", len(got), 1)
check("書頁只抓 1 頁", len(calls), 1)

print("dry_run：回新書但不寫主檔、不寫 skipped")
setup({16: ("book-e", "戊書"), 17: ("gift2", "佳節禮品＿NX-Gift (20)")}, {"book-e": 16, "gift2": 17})
before_b, before_s = len(lines("ccsg_books.jsonl")), len(lines("ccsg_skipped.jsonl"))
w = writer(); got = c.collect_new(w, dry_run=True); w.close()
check("回 1 本", [r["title"] for r in got], ["戊書"])
check("主檔沒變", len(lines("ccsg_books.jsonl")), before_b)
check("skipped 沒變", len(lines("ccsg_skipped.jsonl")), before_s)

print("商品頁但沒書名 → 記 skipped no_title、下一輪不再抓")
setup({}, {"not-a-book": 601, "ok-book": 602}, no_title=("not-a-book",))
w = writer(); got = c.collect_new(w); w.close()
check("回另一本（不是 None）", [r["pid"] for r in got], ["602"])
check("skipped 有 no_title、pid 用 postid",
      [(r["pid"], r["reason"]) for r in lines("ccsg_skipped.jsonl") if r["source_url"].endswith("/not-a-book/")], [("601", "no_title")])
setup({}, {"not-a-book": 601, "ok-book": 602}, no_title=("not-a-book",))
w = writer(); c.collect_new(w); w.close()
check("下一輪不再抓", calls, [])

print("200 但不是商品版面（維護頁、驗證頁、改版）→ 當抓不到：不記 skipped、下一輪再抓")
setup({}, {"maint-1": 701, "good-1": 702}, maint=("maint-1",))
w = writer(); got = c.collect_new(w); w.close()
check("回抓到的那本", [r["pid"] for r in got], ["702"])
check("沒記 skipped", any(r["source_url"].endswith("/maint-1/") for r in lines("ccsg_skipped.jsonl")), False)
check("維護頁的快取刪掉了", _cache_path(c.CACHE, f"{B}/product/maint-1/", None).exists(), False)
setup({}, {"maint-1": 701, "good-1": 702})
w = writer(); got = c.collect_new(w); w.close()
check("下一輪真的重新請求維護頁那一頁", calls, [f"{B}/product/maint-1/"])
check("站方恢復 → 補抓到", [r["pid"] for r in got], ["701"])
setup({}, {"m2": 801, "m3": 802}, maint=("m2", "m3"))
w = writer(); check("這輪全是維護頁 → None（排程記失敗）", c.collect_new(w), None); w.close()

print("失敗要回 None，不能記成「成功、0 本」")
setup({}, {}, api_fail=True)
w = writer(); check("API 沒走完 → None", c.collect_new(w), None); w.close()
check("  API 失敗不抓書頁", calls, [])
setup({}, {})
w = writer(); check("sitemap 0 頁 → None", c.collect_new(w), None); w.close()
setup({18: ("x1", "子書"), 19: ("x2", "丑書")}, {"x1": 18, "x2": 19}, broken=("x1", "x2"))
w = writer(); check("這輪每本都抓不到 → None", c.collect_new(w), None); w.close()
check("  抓不到的不記 skipped（下次補抓）", any(r["pid"] in ("18", "19") for r in lines("ccsg_skipped.jsonl")), False)
setup({18: ("x1", "子書"), 19: ("x2", "丑書")}, {"x1": 18, "x2": 19}, broken=("x1",))
w = writer(); got = c.collect_new(w); w.close()
check("部分抓不到 → 回抓到的那本", [r["title"] for r in got], ["丑書"])

print("真的 walk_api：第 1 頁滿、第 2 頁失敗 → 整輪 None（不能只用第 1 頁繼續）")
c.PER_PAGE = 2
seen_force = []
def api_fetch(url, force=False):
    seen_force.append((url, force))
    if "page=1" in url:
        return json.dumps([prod(21, "p1", "頁一書"), prod(22, "p2", "頁二書")])
    if "page=2" in url:
        raise RuntimeError("HTTP 502")
    return PAGE.format(id=99, t="書頁")
c.fetch = api_fetch
c.walk_api = REAL_WALK_API
c.walk_sitemap = lambda: [f"{B}/product/p1/", f"{B}/product/p3/"]
w = writer(); check("回 None", c.collect_new(w), None); w.close()
check("  API 每頁都 force 重抓", all(f for u, f in seen_force if "wp-json" in u), True)
check("  沒有去抓書頁", [u for u, f in seen_force if "wp-json" not in u], [])
print("真的 walk_api 非 strict（全量 main 用）：第 2 頁失敗照舊回第 1 頁")
check("回 2 件", len(REAL_WALK_API()), 2)

print("page_postid：只認 <body> 的 postid，不認相關商品的 data-product_id")
check("body postid", c.page_postid(PAGE.format(id=57049, t="x")), "57049")
check("只有 data-product_id → None", c.page_postid('<body class="page"><a data-product_id="23"></a>'), None)
check("維護頁 → None", c.page_postid(MAINT), None)

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
