# -*- coding: utf-8 -*-
"""crawler/source_list.py 的失敗處理（不連網路：用假的爬蟲模組）。用法：python3 tools/test_source_list.py（全過 exit 0）"""
import sys
import tempfile
import types
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "crawler"))
import source_list as sl  # noqa: E402

fails = 0


def ok(name, cond):
    global fails
    fails += 0 if cond else 1
    print(("OK  " if cond else "NG  ") + name)


def fake_elim(pages):
    """pages: {(path, page): html 或 None}；walk_categories 照真的那支的規則：None 當作走完。"""
    m = types.ModuleType("elim_crawler")
    m.fetch_list = lambda path, page: pages.get((path, page))

    def walk_categories():
        out = {}
        for path in ("A", "B"):
            page = 1
            while True:
                html = m.fetch_list(path, page)
                if not html:
                    break
                for g in html.split(","):
                    out.setdefault(g, []).append(path)
                page += 1
        return out

    m.walk_categories = walk_categories
    sys.modules["elim_crawler"] = m


def fake_grace(batches):
    m = types.ModuleType("graceph_crawler")
    m.PER_PAGE = 2
    m.fetch_products_page = lambda page, force=False: batches[page - 1] if page <= len(batches) else []
    sys.modules["graceph_crawler"] = m


tmp = Path(tempfile.mkdtemp())

# 以琳：全部抓到（每分類最後回空字串＝走完）
fake_elim({("A", 1): "1,2", ("A", 2): "", ("B", 1): "2,3", ("B", 2): ""})
rows, failures = sl.list_elim()
ok("以琳 正常：3 個 gid、0 失敗", sorted(r["key"] for r in rows) == ["1", "2", "3"] and not failures)
ok("以琳 跨分類保留兩個分類", next(r for r in rows if r["key"] == "2")["cats"] == ["A", "B"])
ok("以琳 跑完還原 fetch_list", sys.modules["elim_crawler"].fetch_list("A", 1) == "1,2")

# 以琳：B 第 1 頁抓失敗（None）→ 要記成失敗，不可以當成走完
fake_elim({("A", 1): "1,2", ("A", 2): "", ("B", 1): None})
rows, failures = sl.list_elim()
ok("以琳 抓失敗要記下來", failures == ["B 第 1 頁"])

# 天恩：sku 當 alt、網址取最後一段小寫、重複網址只留一筆
fake_grace([[{"id": 1, "permalink": "https://graceph.com/product/AB-1/", "sku": "X1", "name": "甲", "categories": [{"name": "c"}]},
             {"id": 2, "permalink": "https://graceph.com/product/%E4%B9%99/", "sku": "", "name": "乙", "categories": []}],
            [{"id": 3, "permalink": "https://graceph.com/product/ab-1/", "sku": "X1", "name": "甲", "categories": []}]])
rows, failures = sl.list_grace()
ok("天恩 正常：2 筆（重複網址去掉）", [r["key"] for r in rows] == ["ab-1", "乙"] and not failures)
ok("天恩 sku 小寫放 alt、沒 sku 就空", rows[0]["alt"] == ["x1"] and rows[1]["alt"] == [])

fake_grace([[{"id": 1, "permalink": "https://graceph.com/product/a/"}, {"id": 2, "permalink": "https://graceph.com/product/b/"}], None])
rows, failures = sl.list_grace()
ok("天恩 第 2 頁失敗要記下來", failures == ["Store API 第 2 頁"])

# main：失敗不寫檔、舊清單保留
out = tmp / "grace_source_list.jsonl"
out.write_text("舊清單\n", encoding="utf-8")
sys.argv = ["source_list.py", "--site", "grace", "--out", str(out)]
ok("main 失敗 → 結束碼 1", sl.main() == 1)
ok("main 失敗 → 舊清單沒被蓋掉", out.read_text(encoding="utf-8") == "舊清單\n")

fake_grace([[{"id": 1, "permalink": "https://graceph.com/product/a/", "sku": "s"}]])
ok("main 成功 → 結束碼 0", sl.main() == 0)
lines = out.read_text(encoding="utf-8").splitlines()
ok("main 成功 → 第一列 _meta、count 對", '"_meta"' in lines[0] and '"count": 1' in lines[0] and '"complete": true' in lines[0] and len(lines) == 2)
ok("main 成功 → 沒留下暫存檔", not (tmp / "grace_source_list.jsonl.tmp").exists())

print(f"\n{fails} 個失敗" if fails else "\n全部通過")
sys.exit(1 if fails else 0)
