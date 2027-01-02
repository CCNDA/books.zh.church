"""Tecman（新加坡）爬蟲的簡轉繁與簡繁標記（Asana 1221580339963112，小芯 12/22 回 R-faye-1218-03）
用法（在 crawler/ 目錄）：python3 ../tests/test_tecman_parse.py   全過 exit 0；沒裝 OpenCC 時 exit 1
不連網：直接餵字串給 common.to_tw()／tecman_crawler.apply_script()。"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import common
import tecman_crawler as t

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

if common._CC is None:
    print("  ✗ 沒裝 OpenCC，簡轉繁測不了")
    sys.exit(1)

print("共用函式搬到 common（小芯：不要 import ccsg_crawler，它一載入就建 session）")
for fn in ("looks_hans", "fix_surname_fan", "s2t", "to_tw"):
    check(f"common.{fn} 存在", callable(getattr(common, fn, None)), True)
import ccsg_crawler as c
check("ccsg_crawler.to_tw 就是 common.to_tw（只留一份）", c.to_tw is common.to_tw, True)
check("tecman_crawler.to_tw 就是 common.to_tw", t.to_tw is common.to_tw, True)

def rec_of(name):
    r = {"name_raw": name}
    if t.HAN.search(name):
        r["title"] = name
    return t.apply_script(r)

print("商品名稱的簡繁標記決定 is_hans")
check("SIMP（拼音書名）⇒ 簡體", rec_of("CUV CHINESE BIBLE 793 SIMP BLUE")["is_hans"], True)
check("Simplif 截斷 ⇒ 簡體", rec_of("CUV Chinese Study Bible Qi Dao Ben Simplif 820")["is_hans"], True)
check("(Simplified Script) ⇒ 簡體", rec_of("CUV (Simplified Script), NIV, Chinese/English Bilingual Bible")["is_hans"], True)
check("TRAD ⇒ 繁體", rec_of("CUV GIANT TRAD HC CROSS REF CSB112-LR  QI DAO BEN FORMAT")["is_hans"], False)
check("Traditional ⇒ 繁體", rec_of("CUV Qi Dao Index Traditional 520")["is_hans"], False)
check("SIMP、TRAD 都有 ⇒ 不靠標記（拼音轉不到字 ⇒ 否）", rec_of("CUV SIMP TRAD PARALLEL")["is_hans"], False)
check("TRADE 不算 TRAD", rec_of("CUV CHINESE BIBLE TRADE EDITION")["is_hans"], False)
check("SIMPLE 不算 SIMP", rec_of("SIMPLE CHINESE PRAYERS")["is_hans"], False)

print("有漢字的書名照 ccsg 規則轉繁，原文存 hans")
r = rec_of("圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
check("簡體書名轉繁", r["title"], "聖經．新普及譯本．新舊約全書．精裝．簡體 Chinese Hardcover Bible")
check("原文存 hans", r.get("hans", {}).get("title"), "圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
check("「简体」標記 ⇒ 簡體", r["is_hans"], True)
check("name_raw 保留原文不轉", r["name_raw"], "圣经．新普及译本．新旧约全书．精装．简体 Chinese Hardcover Bible")
r = rec_of("标 竿人生 RICK WARREN THE PURPOSE DRIVEN LIFE (CHINESE)")
check("沒標記但書名簡體 ⇒ 轉繁", r["title"], "標 竿人生 RICK WARREN THE PURPOSE DRIVEN LIFE (CHINESE)")
check("沒標記但書名簡體 ⇒ 簡體", r["is_hans"], True)
r = rec_of("怎麼辦? - Billy Graham 葛培理 (Paperback)")
check("繁體書名不動", r["title"], "怎麼辦? - Billy Graham 葛培理 (Paperback)")
check("繁體書名 ⇒ 不是簡體", r["is_hans"], False)
check("繁體書名不留 hans", "hans" in r, False)

print("拼音書名沒標記：原樣留著")
r = rec_of("HUN YIN DE YI YI TIMOTHY KELLER MEANING OF MARRIAGE")
check("沒有 title", "title" in r, False)
check("不是簡體", r["is_hans"], False)

print("每日增量：lastmod 變了要重抓，每個 lastmod 寫一列（小芯 12/22 審 a53f0c5 擋項）")
import gzip, json, tempfile, requests
from pathlib import Path
from common import JsonlWriter, _cache_path

def page(price):
    ld = {"@type": "Product", "name": "CUV CHINESE BIBLE 793 SIMP BLUE", "sku": "9789622932767",
          "offers": {"price": price, "availability": "https://schema.org/InStock"}}
    return f'<html><script type="application/ld+json">{json.dumps(ld)}</script></html>'

class FakeSession:
    def __init__(self, html): self.html, self.calls = html, 0
    def get(self, url, timeout=60):
        self.calls += 1
        r = requests.Response(); r.status_code = 200; r.url = url
        r._content = self.html.encode("utf-8"); r.headers["Content-Type"] = "text/html; charset=utf-8"
        return r

tmp = Path(tempfile.mkdtemp())
t.CACHE, t.THROTTLE = tmp / "cache", (0, 0)
url = "https://www.tecman.com.sg/product-page/cuv-793"
cp = _cache_path(t.CACHE, url, None); cp.parent.mkdir(parents=True)
cp.write_bytes(gzip.compress(page("10.00").encode("utf-8")))

t.session = FakeSession(page("12.50"))
state = {url: "2026-12-18T00:00:00Z"}
check("lastmod 沒變 ⇒ 不重抓", t.needs_refetch(state, url, "2026-12-18T00:00:00Z"), False)
check("新上架 ⇒ 不用重抓（照用快取）", t.needs_refetch(state, url + "-new", "2026-12-22T00:00:00Z"), False)
check("lastmod 變了 ⇒ 要重抓", t.needs_refetch(state, url, "2026-12-22T00:00:00Z"), True)
r_old = t.build(url, "2026-12-18T00:00:00Z", force=t.needs_refetch(state, url, "2026-12-18T00:00:00Z"))
check("lastmod 沒變：0 次請求", t.session.calls, 0)
check("lastmod 沒變：快取舊價", r_old["price_list"], "10.00")
r_new = t.build(url, "2026-12-22T00:00:00Z", force=t.needs_refetch(state, url, "2026-12-22T00:00:00Z"))
check("lastmod 變了：發 1 次請求", t.session.calls, 1)
check("lastmod 變了：拿到新價", r_new["price_list"], "12.50")
check("key＝pid|lastmod", r_new["key"], "cuv-793|2026-12-22T00:00:00Z")

out = tmp / "tecman_books.jsonl"
w = JsonlWriter(out, key_field=t.KEY_FIELD); w.write(r_old); w.write(r_new); w.close()
w = JsonlWriter(out, key_field=t.KEY_FIELD); w.write(r_new); w.close()   # 同一個 lastmod 重跑
rows = [json.loads(l) for l in out.read_text(encoding="utf-8").splitlines() if l.strip()]
check("改價多一列、同 lastmod 重跑不重複（共 2 列）", len(rows), 2)
check("兩列價格依序為舊、新", [x["price_list"] for x in rows], ["10.00", "12.50"])

print("--full 一律重抓（小芯 12/22 複審：原本 --full 只是用快取重讀）")
t.session = FakeSession(page("15.00"))
check("--full、state 空 ⇒ 要重抓", t.want_force(True, {}, url, "2026-12-22T00:00:00Z"), True)
check("不帶 --full、state 空 ⇒ 不重抓（新上架用快取）", t.want_force(False, {}, url, "2026-12-22T00:00:00Z"), False)
check("不帶 --full、lastmod 變了 ⇒ 重抓", t.want_force(False, state, url, "2026-12-22T00:00:00Z"), True)
r_full = t.build(url, "2026-12-22T00:00:00Z", force=t.want_force(True, {}, url, "2026-12-22T00:00:00Z"))
check("--full：發請求", t.session.calls, 1)
check("--full：拿到新價", r_full["price_list"], "15.00")
w = JsonlWriter(out, key_field=t.KEY_FIELD); wrote = w.write(r_full); w.close()
rows = [json.loads(l) for l in out.read_text(encoding="utf-8").splitlines() if l.strip()]
check("--full 同一個 lastmod 重跑：key 擋住不多寫", (wrote, len(rows)), (False, 2))

print("--full --limit 不覆寫舊 state（Asana 1221801827803904 第 2 項，小布 12/24）")
old = {"u1": "m1", "u2": "m2", "u3": "m3"}
new = {"u1": "m1b"}
fs = getattr(t, "final_state", None)
check("有 final_state()", callable(fs), True)
if callable(fs):
    check("--full --limit：合併舊 state，新的蓋舊的", fs(old, new, True, 1), {"u1": "m1b", "u2": "m2", "u3": "m3"})
    check("--full 不帶 --limit：整份換新（下架的會清掉）", fs(old, new, True, 0), {"u1": "m1b"})
    check("增量：照用（本來就從舊 state 起算）", fs(old, {**old, "u4": "m4"}, False, 5), {**old, "u4": "m4"})
    check("合併不改到傳入的舊 state", old, {"u1": "m1", "u2": "m2", "u3": "m3"})

print("main()：--full --limit 有一件失敗，下次增量要補抓（小鹿 1/2）")
import contextlib, io
def run_main(argv, items, answers, stf):
    """假 sitemap＋假抓取跑 main()，回 (抓了哪些, 有沒有 force, 跑完的 state)"""
    got = []
    def fake_build(u, m, force=False):
        got.append((u, force)); return {"_skip": True} if answers.get(u) else None
    keep = {k: getattr(t, k) for k in ("walk_sitemap", "build", "DATA", "STATE")}; av = sys.argv
    try:
        t.walk_sitemap, t.build, t.DATA, t.STATE = (lambda: list(items)), fake_build, tmp, stf
        sys.argv = ["tecman_crawler.py", *argv]
        with contextlib.redirect_stdout(io.StringIO()):
            t.main()
    finally:
        sys.argv = av
        for k, v in keep.items(): setattr(t, k, v)
    return got, json.loads(stf.read_text(encoding="utf-8"))
stf = tmp / "main_state.json"
items3 = [("a", "m1"), ("b", "m1"), ("c", "m1")]
stf.write_text(json.dumps({"a": "m1", "b": "m1", "c": "m1"}), encoding="utf-8")
got, st = run_main(["--full", "--limit", "1"], items3, {"b": True}, stf)
check("第一次：a 失敗、b 成功、c 沒輪到", got, [("a", True), ("b", True)])
check("c 沒輪到，舊紀錄還在", st.get("c"), "m1")
got, st = run_main([], items3, {"a": True}, stf)
check("下次增量：只補抓 a，而且不吃舊快取", got, [("a", True)])
check("補抓成功後 a 記成現在的 lastmod", st.get("a"), "m1")
got, _ = run_main([], items3, {}, stf)
check("再下一次：沒有要抓的", got, [])
stf.write_text(json.dumps({"a": "m1", "b": "m1", "c": "m1"}), encoding="utf-8")
run_main(["--full"], items3, {"b": True, "c": True}, stf)
got, _ = run_main([], items3, {"a": True}, stf)
check("--full 不帶 --limit 失敗的，下次也補抓、不吃舊快取", got, [("a", True)])

stf.write_text(json.dumps({"d": ""}), encoding="utf-8")
run_main(["--full"], [("d", "")], {}, stf)
got, _ = run_main([], [("d", "")], {"d": True}, stf)
check("sitemap 沒寫 lastmod 的商品失敗了，下次也補抓", got, [("d", True)])

print("state 檔讀寫指定 utf-8（第 4 項，小雙 12/24）")
import ast
src = (pathlib.Path(t.__file__)).read_text(encoding="utf-8")
bad = [n.lineno for n in ast.walk(ast.parse(src))
       if isinstance(n, ast.Call) and isinstance(n.func, ast.Attribute)
       and n.func.attr in ("read_text", "write_text")
       and not any(k.arg == "encoding" for k in n.keywords)]
check("tecman_crawler.py 的 read_text／write_text 都帶 encoding", bad, [])
sp = tmp / "state.json"
t.save_state(sp, {"https://x/中文": "2026"}) if hasattr(t, "save_state") else None
check("save_state 寫出 UTF-8（中文網址不變成 \\u 跳脫以外的編碼）",
      sp.read_bytes().decode("utf-8") if sp.exists() else None, json.dumps({"https://x/中文": "2026"}, ensure_ascii=False))
check("load_state 讀回一樣", t.load_state(sp) if hasattr(t, "load_state") else None, {"https://x/中文": "2026"})
check("load_state 檔案不在 ⇒ 空", t.load_state(tmp / "nope.json") if hasattr(t, "load_state") else None, {})

print("docstring 註明 robots.txt 實查結果（第 1 項）")
check("docstring 提到 robots.txt", "robots.txt" in (t.__doc__ or ""), True)

print(f"\n{'全過' if not fail else f'失敗 {fail} 項'}")
sys.exit(1 if fail else 0)
