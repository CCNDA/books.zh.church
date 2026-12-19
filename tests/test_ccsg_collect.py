"""新加坡證主每日新品 collect_new（new_arrivals.py --source ccsg）
用法：crawler/venv/bin/python tests/test_ccsg_collect.py   全過 exit 0
不連網：fetch／walk_api／walk_sitemap 換成假的，DATA 換成暫存目錄。"""
import sys, pathlib, tempfile, json
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import ccsg_crawler as c
from common import JsonlWriter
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

PAGE = '<html><body><h1 class="product_title">{t}</h1></body></html>'
EMPTY = '<html><body><p>找不到商品</p></body></html>'
calls = []

def setup(api, sitemap, broken=(), empty=(), api_fail=False):
    """api: {pid: (slug, name)}；sitemap: [slug]；broken: 抓不到的 slug"""
    calls.clear()
    def fake_fetch(url, force=False):
        calls.append(url)
        for s in broken:
            if f"/{s}/" in url:
                raise RuntimeError("HTTP 500")
        if any(f"/{s}/" in url for s in empty):
            return EMPTY
        return PAGE.format(t="書頁" + url.rstrip("/").rsplit("/", 1)[-1])   # 書頁要有中文，不然 skip_reason 當英文書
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
def writer():
    return JsonlWriter(tmp / "ccsg_books.jsonl", key_field="pid")
def lines(name):
    p = tmp / name
    return [json.loads(l) for l in p.read_text(encoding="utf-8").splitlines()] if p.exists() else []

print("第一輪：API 2 本書＋1 件禮品、只在 sitemap 1 本")
setup({11: ("book-a", "甲書"), 12: ("book-b", "乙書"), 13: ("gift", "紅色木十字架")},
      ["book-a", "book-b", "gift", "only-sm"])
w = writer(); got = c.collect_new(w); w.close()
check("回 3 本新書", sorted(r["title"] for r in got), sorted(["乙書", "甲書", "書頁only-sm"]))
check("API 的書 pid 用商品 id", sorted(r["pid"] for r in got if r["in_store_api"]), ["11", "12"])
check("只在 sitemap 的 pid 用網址", [r["pid"] for r in got if not r["in_store_api"]], [c.norm_url(f"{B}/product/only-sm/")])
check("禮品記進 skipped", [r["pid"] for r in lines("ccsg_skipped.jsonl")], ["13"])
check("主檔 3 筆", len(lines("ccsg_books.jsonl")), 3)

print("第二輪：沒有新東西 → 不抓任何書頁、回空清單（不是 None）")
calls.clear()
w = writer(); got = c.collect_new(w); w.close()
check("回 []", got, [])
check("書頁請求 0 次（禮品也不重抓）", calls, [])

print("第三輪：新上架 1 本、cap=1 只做 1 本")
setup({11: ("book-a", "甲書"), 12: ("book-b", "乙書"), 13: ("gift", "紅色木十字架"),
       14: ("book-c", "丙書"), 15: ("book-d", "丁書")}, ["book-a"])
w = writer(); got = c.collect_new(w, cap=1); w.close()
check("只回 1 本", len(got), 1)
check("書頁只抓 1 頁", len(set(calls)), 1)

print("dry_run：回新書但不寫主檔、不寫 skipped")
setup({16: ("book-e", "戊書"), 17: ("gift2", "佳節禮品＿NX-Gift (20)")}, ["book-e"])
before_b, before_s = len(lines("ccsg_books.jsonl")), len(lines("ccsg_skipped.jsonl"))
w = writer(); got = c.collect_new(w, dry_run=True); w.close()
check("回 1 本", [r["title"] for r in got], ["戊書"])
check("主檔沒變", len(lines("ccsg_books.jsonl")), before_b)
check("skipped 沒變", len(lines("ccsg_skipped.jsonl")), before_s)

print("抓得到但沒書名的頁 → 記 skipped no_title、下一輪不再抓")
setup({}, ["not-a-book"], empty=("not-a-book",))
w = writer(); got = c.collect_new(w); w.close()
check("回 []（不是 None）", got, [])
check("skipped 有 no_title", [r["reason"] for r in lines("ccsg_skipped.jsonl") if r["source_url"].endswith("/not-a-book/")], ["no_title"])
setup({}, ["not-a-book"], empty=("not-a-book",))
w = writer(); c.collect_new(w); w.close()
check("下一輪不再抓", calls, [])

print("失敗要回 None，不能記成「成功、0 本」")
setup({}, [], api_fail=True)
w = writer(); check("API 沒走完 → None", c.collect_new(w), None); w.close()
check("  API 失敗不抓書頁", calls, [])
setup({}, [])
w = writer(); check("sitemap 0 頁 → None", c.collect_new(w), None); w.close()
setup({18: ("x1", "子書"), 19: ("x2", "丑書")}, ["x1"], broken=("x1", "x2"))
w = writer(); check("這輪每本都抓不到 → None", c.collect_new(w), None); w.close()
check("  抓不到的不記 skipped（下次補抓）", any(r["pid"] in ("18", "19") for r in lines("ccsg_skipped.jsonl")), False)
setup({18: ("x1", "子書"), 19: ("x2", "丑書")}, ["x1"], broken=("x1",))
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
    return PAGE.format(t="書頁")
c.fetch = api_fetch
c.walk_api = REAL_WALK_API
c.walk_sitemap = lambda: [f"{B}/product/p1/", f"{B}/product/p3/"]
w = writer(); check("回 None", c.collect_new(w), None); w.close()
check("  API 每頁都 force 重抓", all(f for u, f in seen_force if "wp-json" in u), True)
check("  沒有去抓書頁", [u for u, f in seen_force if "wp-json" not in u], [])
print("真的 walk_api 非 strict（全量 main 用）：第 2 頁失敗照舊回第 1 頁")
check("回 2 件", len(REAL_WALK_API()), 2)

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
