"""浸信會出版社併入每日新品（Asana 1219037200315460）：先比 master、只抓新貨號；分類清單快取；什麼算失敗；標記。
不連網路：把 bappress_crawler 的 discover_categories／list_page／fetch_product 換成假的。
用法：python3 tools/test_bappress_daily.py（在 repo 根目錄）"""
import contextlib, io, json, os, sys, tempfile
from datetime import datetime, timedelta
from pathlib import Path
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "crawler"))
import new_arrivals as na
from common import JsonlWriter

ok = ng = 0
def check(cond, msg, extra=""):
    global ok, ng
    if cond: ok += 1; print("  ✓", msg)
    else: ng += 1; print("  ✗", msg, extra)

CATS = {10: "神學", 20: "靈修", 30: "門徒造就"}
MASTER = [{"pid": "A1", "title": "舊書一", "isbn": "9780000000011"},
          {"pid": "B1", "title": "超薄聖經-藍色", "isbn": "9780000000028"}]

class Fake:
    """假的站：pages＝分類 → 第 1 頁貨號；products＝貨號 → 商品紀錄（沒有的回 None）"""
    def __init__(self, pages, products, cats=None, broken=()):
        self.pages, self.products, self.cats, self.broken = pages, products, CATS if cats is None else cats, set(broken)
        self.discovered = 0; self.listed = []; self.fetched = []
    def discover_categories(self, *a, **k):
        self.discovered += 1; return dict(self.cats)
    def list_page(self, cid, page, force=False):
        self.listed.append((cid, page, force))
        if cid in self.broken: raise RuntimeError("假裝 503")
        return list(self.pages.get(cid, [])), 1, CATS.get(cid, "")
    def fetch_product(self, code, force=False):
        self.fetched.append(code)
        r = self.products.get(code)
        return dict(r) if r else None

def run(fake, d, master=MASTER, dry=False, cap=0, cache_at=None, cache_cats=None):
    """在暫存資料夾 d 跑一次 collect_bappress；回傳 (結果, 印出來的字, master 行數, delta 行, 這輪問過幾個貨號)"""
    mp, cp, dp = d / "bappress_books.jsonl", d / "bappress_cats.json", d / "delta.jsonl"
    if master is not None and not mp.exists():
        mp.write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in master), encoding="utf-8")
    if cache_at is not None:
        cp.write_text(json.dumps({"at": cache_at.isoformat(timespec="seconds"),
                                  "cats": {str(k): v for k, v in (cache_cats or CATS).items()}}, ensure_ascii=False), encoding="utf-8")
    if dp.exists(): dp.unlink()
    keep = (na.bap.discover_categories, na.bap.list_page, na.bap.fetch_product)
    na.bap.discover_categories, na.bap.list_page, na.bap.fetch_product = fake.discover_categories, fake.list_page, fake.fetch_product
    w = JsonlWriter(mp, "pid", tee=None if dry else dp)
    buf = io.StringIO()
    try:
        with contextlib.redirect_stdout(buf):
            got = na.collect_bappress(w, cap, dry, cache=cp, master=mp)
    finally:
        na.bap.discover_categories, na.bap.list_page, na.bap.fetch_product = keep
        asked = w.asked_count
        w.close()
    lines = [json.loads(l) for l in mp.read_text(encoding="utf-8").splitlines() if l.strip()]
    delta = [json.loads(l) for l in dp.read_text(encoding="utf-8").splitlines() if l.strip()] if dp.exists() else []
    return got, buf.getvalue(), lines, delta, asked

def tmp(): return Path(tempfile.mkdtemp())
def prod(pid, title, isbn="", cats=("靈修",)):
    return {"pid": pid, "source": "bappress", "source_url": f"https://shop.example/books/{pid}", "title": title, "isbn": isbn,
            "categories": [{"code": c, "path": c} for c in cats], "category_text": ",".join(cats)}

print("1. 平常的一天：只抓新貨號的商品頁")
d = tmp()
f = Fake({10: ["A1", "N1"], 20: ["N1", "B1"], 62: ["A1"]}, {"N1": prod("N1", "新書一", "9780000000035", ("靈修", "門徒造就", "站上沒有的分類"))})
got, out, lines, delta, asked = run(f, d)
check(got is not None and [r["pid"] for r in got] == ["N1"], "新書只有 N1", repr(got))
check(f.fetched == ["N1"], "商品頁只抓 N1（見過的 A1、B1 不抓）", repr(f.fetched))
check(sorted(c for c, _, _ in f.listed) == [10, 20, 30, 62] and all(p == 1 and force for _, p, force in f.listed), "每個分類＋最新產品各抓第 1 頁一次、都帶 force", repr(f.listed))
check([r["pid"] for r in lines] == ["A1", "B1", "N1"], "N1 寫進 master")
check([r["pid"] for r in delta] == ["N1"], "N1 寫進 delta")
check(delta and delta[0].get("cat_ids") == "10;20;30", "分類用數字 id：第 1 頁看到的 10、20＋商品頁分類欄對回來的 30", repr(delta and delta[0].get("cat_ids")))
check(delta and [c["code"] for c in delta[0]["categories"]] == ["10", "20", "30"], "categories 的 code 也是數字（對映表才對得到）")
check(asked == 3, "清單讀到 3 個貨號（給 .scanned 用）", str(asked))
check(f.discovered == 1 and (d / "bappress_cats.json").exists(), "沒有快取 → 探一次分類、存快取")

print("2. 隔天：快取沒過期不重探；沒有新貨號就不抓商品頁")
f2 = Fake({10: ["A1", "N1"], 20: ["N1", "B1"]}, {})
got, out, lines, delta, asked = run(f2, d)
check(got == [], "回空清單（不是 None）", repr(got))
check(f2.discovered == 0, "沒有重探分類")
check(f2.fetched == [] and delta == [], "沒抓商品頁、沒有 delta")

print("3. 快取過期：重探；探到的少兩成以上就沿用舊的")
d = tmp(); old_at = datetime.now() - timedelta(days=8)
f = Fake({10: ["A1"], 20: ["B1"], 30: ["A1"]}, {}, cats={10: "神學"})
got, out, lines, delta, asked = run(f, d, cache_at=old_at)
check(f.discovered == 1, "過期 → 有重探")
check(sorted(c for c, _, _ in f.listed) == [10, 20, 30, 62], "只探到 1 個（原本 3 個）→ 還是用舊的 3 個分類去掃", repr(f.listed))
check(json.loads((d / "bappress_cats.json").read_text(encoding="utf-8"))["at"] == old_at.isoformat(timespec="seconds"), "快取時間沒更新（明天會再探）")
check("不可信" in out, "log 有寫這次探測不可信")
d = tmp(); f = Fake({10: ["A1"], 40: ["B1"]}, {}, cats={10: "神學", 20: "靈修", 40: "新分類"})
got, out, lines, delta, asked = run(f, d, cache_at=old_at)
check(sorted(json.loads((d / "bappress_cats.json").read_text(encoding="utf-8"))["cats"]) == ["10", "20", "40"], "探到的數量正常 → 快取換成新的")

print("4. 這些都算失敗（回 None），不能當成沒新書")
d = tmp(); f = Fake({10: ["X1", "X2"]}, {"X1": prod("X1", "甲"), "X2": prod("X2", "乙")})
got, out, lines, delta, asked = run(f, d, master=[])
check(got is None and f.fetched == [] and f.listed == [], "master 是空的 → 失敗、連清單都不抓", repr(got))
d = tmp(); f = Fake({}, {}, cats={})
got, *_ = run(f, d)
check(got is None, "分類探不到、也沒有快取 → 失敗")
d = tmp(); f = Fake({10: [], 20: [], 30: []}, {})
got, *_ = run(f, d)
check(got is None, "一個貨號都沒讀到 → 失敗")
d = tmp(); f = Fake({10: ["A1"], 20: ["B1"], 30: ["A1"]}, {}, broken=(20, 30))
got, *_ = run(f, d)
check(got is None, "過半分類抓不到 → 失敗")
d = tmp(); f = Fake({10: ["A1"], 20: ["A1"]}, {}, cats={10: "神學", 20: "靈修", 30: "新分類"}, broken=(30, na.bap.NEW_CAT_ID))
got, *_ = run(f, d)
check(got == [], "3 個分類壞 1 個、「最新產品」也壞 → 1/3 不算過半(「最新產品」不算進分子;小布 12/7)", repr(got))
d = tmp(); f = Fake({10: ["A1"], 20: ["B1"], 30: ["A1", "N1"]}, {"N1": prod("N1", "新書一")}, broken=(10,))
got, out, lines, delta, asked = run(f, d)
check(got is not None and [r["pid"] for r in got] == ["N1"] and "[警告]" in out, "只有 1 個分類抓不到 → 照做、log 有警告")
d = tmp(); many = [f"M{i}" for i in range(5)]
f = Fake({10: ["A1"] + many}, {m: prod(m, "書" + m) for m in many})
got, out, lines, delta, asked = run(f, d, cap=3)
check(got is None and f.fetched == [] and len(lines) == 2, "新貨號超過上限 → 失敗、一筆都不抓不寫", repr((got, f.fetched)))
f = Fake({10: ["A1"] + many}, {m: prod(m, "書" + m) for m in many})
got, *_ = run(f, d, cap=10)
check(got is not None and len(got) == 5, "上限調高就照抓")

print("5. 商品頁抓不到：不寫 master，明天還會再試")
d = tmp(); f = Fake({10: ["A1", "N1", "N2"]}, {"N2": prod("N2", "新書二")})
got, out, lines, delta, asked = run(f, d)
check([r["pid"] for r in got] == ["N2"] and "N1" not in [r["pid"] for r in lines], "N1 抓不到 → 沒進 master；N2 照常")
f = Fake({10: ["A1", "N1", "N2"]}, {"N1": prod("N1", "新書一")})
got, *_ = run(f, d)
check(got is not None and [r["pid"] for r in got] == ["N1"] and f.fetched == ["N1"], "隔天 N1 好了 → 補進來；N2 不重抓")

print("6. 重複建檔／同 ISBN 版本的標記")
d = tmp(); f = Fake({10: ["A1-D1", "R1", "Z9-D2"]}, {"A1-D1": prod("A1-D1", "舊書一", "9780000000011"),
                                                 "R1": prod("R1", "超薄聖經-紅色", "9780000000028"), "Z9-D2": prod("Z9-D2", "只有這一筆")})
got, out, lines, delta, asked = run(f, d)
by = {r["pid"]: r for r in delta}
check(by["A1-D1"].get("is_dup_listing") is True and by["A1-D1"].get("dup_of") == "A1", "A1-D1：主貨號 A1 在 master → 標重複建檔")
check(not by["Z9-D2"].get("is_dup_listing"), "Z9-D2：主貨號不存在 → 不標（它是唯一一筆）")
check(by["R1"].get("variant_tag") == "紅色", "R1：跟 master 的藍色版同 ISBN → 標「紅色」", repr(by["R1"].get("variant_tag")))
check("[需人工看] 既有商品 B1" in out, "既有的藍色版該補標註 → log 印 [需人工看]（這裡改不到已匯入的）")
check("variant_tag" not in next(r for r in lines if r["pid"] == "B1"), "master 裡既有的 B1 沒被改")

print("7. dry-run：不寫 master、不寫快取")
d = tmp(); f = Fake({10: ["A1", "N1"]}, {"N1": prod("N1", "新書一")})
got, out, lines, delta, asked = run(f, d, dry=True)
check(got is not None and [r["pid"] for r in got] == ["N1"] and len(lines) == 2 and not (d / "bappress_cats.json").exists(), "有列出 N1，但 master 還是 2 筆、沒有快取檔")

print(f"\nOK {ok} / FAIL {ng}")
sys.exit(1 if ng else 0)
