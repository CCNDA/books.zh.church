# -*- coding: utf-8 -*-
"""crawler/source_list.py 與 elim_crawler.walk_categories 的截斷／重抓處理（不連網路）。
用法：python3 tools/test_source_list.py（要 crawler/requirements.txt 的套件；全過 exit 0）"""
import sys
import tempfile
import types
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "crawler"))
import elim_crawler as e  # noqa: E402
import source_list as sl  # noqa: E402

fails = 0


def ok(name, cond):
    global fails
    fails += 0 if cond else 1
    print(("OK  " if cond else "NG  ") + name)


# ── 以琳：用真的 walk_categories／fetch_list，只把網路那層（e.fetch）換掉 ──
def page_html(gids):
    return '<div class="view-product-list">' + "".join(f'<a href="shop.php?gid={g}">x</a>' for g in gids) + "</div>"


forces: list[bool] = []


def fake_site(pages, max_pages=400):
    """pages: {(分類, 頁): gid 清單 或 Exception}；沒列到的頁＝空頁（走完）。"""
    e.CATEGORIES = [("A", "甲"), ("B", "乙")]
    e.MAX_PAGES = max_pages
    by_url = {e.list_url(p, n): v for (p, n), v in pages.items()}
    forces.clear()

    def fetch(url, force=False):
        forces.append(force)
        v = by_url.get(url, [])
        if isinstance(v, Exception):
            raise v
        return page_html(v)

    e.fetch = fetch


fake_site({("A", 1): ["1", "2"], ("B", 1): ["2", "3"]})
rows, failures = sl.list_elim()
ok("以琳 正常：3 個 gid、0 失敗", sorted(r["key"] for r in rows) == ["1", "2", "3"] and not failures)
ok("以琳 跨分類保留兩個分類", next(r for r in rows if r["key"] == "2")["cats"] == ["A", "B"])
ok("以琳 清單每一頁都強制重抓（不用快取）", forces and all(forces))

fake_site({("A", 1): ["1"]})
e.walk_categories()
ok("以琳 每日流程預設照舊用快取（force 沒開）", forces and not any(forces))

fake_site({("A", 1): ["1", "2"], ("B", 1): RuntimeError("HTTP 503")})
rows, failures = sl.list_elim()
ok("以琳 第 1 頁抓失敗要記下來", failures == ["B 第 1 頁抓取失敗"])

fake_site({("A", 1): ["1", "2"], ("A", 2): RuntimeError("HTTP 503")})
rows, failures = sl.list_elim()
ok("以琳 中途抓失敗要記下來（不可以當成走完）", failures == ["A 第 2 頁抓取失敗"])

fake_site({("A", 1): ["1", "2"], ("A", 2): ["1", "2"]})
rows, failures = sl.list_elim()
ok("以琳 與前頁相同要記成截斷", len(failures) == 1 and "與前頁相同" in failures[0])

three = {("A", 1): ["1"], ("A", 2): ["2"], ("A", 3): ["3"]}
fake_site(three, max_pages=2)
got = []
e.walk_categories(on_fail=got.append)
ok("以琳 每日流程照舊用 MAX_PAGES 上限", len(got) == 1 and "上限 2 頁" in got[0])

fake_site(three, max_pages=2)
rows, failures = sl.list_elim()
ok("以琳 清單用自己的較高上限，超過 MAX_PAGES 也走完", not failures and len(rows) == 3)

fake_site(three, max_pages=400)
orig_cap, sl.ELIM_MAX_PAGES = sl.ELIM_MAX_PAGES, 2
rows, failures = sl.list_elim()
sl.ELIM_MAX_PAGES = orig_cap
ok("以琳 清單也碰到上限 → 記成截斷", len(failures) == 1 and "上限 2 頁" in failures[0])


# ── 天恩：假的 graceph_crawler 模組 ──
def fake_grace(batches):
    m = types.ModuleType("graceph_crawler")
    m.PER_PAGE = 2
    m.fetch_products_page = lambda page, force=False: batches[page - 1] if page <= len(batches) else []
    sys.modules["graceph_crawler"] = m


fake_grace([[{"id": 1, "permalink": "https://graceph.com/product/AB-1/", "sku": "X1", "name": "甲", "categories": [{"name": "c"}]},
             {"id": 2, "permalink": "https://graceph.com/product/%E4%B9%99/", "sku": "", "name": "乙", "categories": []}],
            [{"id": 3, "permalink": "https://graceph.com/product/ab-1/", "sku": "X1", "name": "甲", "categories": []}]])
rows, failures = sl.list_grace()
ok("天恩 正常：2 筆（重複網址去掉）", [r["key"] for r in rows] == ["ab-1", "乙"] and not failures)
ok("天恩 alt 放 sku（小寫）與 pid；沒 sku 只放 pid", rows[0]["alt"] == ["x1", "1"] and rows[1]["alt"] == ["2"])

fake_grace([[{"id": 1, "permalink": "https://graceph.com/product/a/"}, {"id": 2, "permalink": "https://graceph.com/product/b/"}], None])
rows, failures = sl.list_grace()
ok("天恩 第 2 頁失敗要記下來", failures == ["Store API 第 2 頁"])

# ── main：失敗不寫檔、舊清單保留 ──
tmp = Path(tempfile.mkdtemp())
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
