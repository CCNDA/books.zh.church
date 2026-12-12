"""回歸測試：天恩、衛理出版日（和天恩作者）漏登（Asana 1221434669549783；檢核點 4 第二輪 12/12）
用法：crawler/venv/bin/python tests/test_pubdate_tien_wesley.py   全過 exit 0
Fixture：tests/fixtures/pubdate_tien_wesley/*.html.gz 是 12/12 抽樣時快取的來源頁（cora-lab /srv/dev/cp4-r2/cache）。
  grace_29v001     天恩新版頁：沒有「資訊」頁籤，出版日 2020-12-15 只在「書籍資訊」區塊（站上 #83439 空白）
  grace_eb91s109   天恩電子書：作者、出版日「2025年04月初版」在簡短描述和書籍資訊區塊（站上 #83093 兩個都空）
  grace_07r025     天恩：作者欄是空的、只有譯者（空的作者不能吃到譯者）
  methodist_209    衛理：沒有「详细资料」標題，「出版日期：」換行「20161101」接在簡介後面（站上 #47424 空白）
  methodist_1093   衛理：來源頁真的沒有出版日（不能生出日期）
  methodist_3914   衛理：原本就有「详细资料」段的頁（舊路徑不變）
只測 parse_product()（舊版也有這個函式），陰性對照拿 origin/main 的爬蟲跑要紅在斷言上、不是匯入錯誤。"""
import gzip, sys, pathlib
ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "crawler"))
FIX = ROOT / "tests" / "fixtures" / "pubdate_tien_wesley"

import graceph_crawler as grace
import methodist_crawler as methodist

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"（得到 {got!r}，應為 {want!r}）"))
    fail += not ok

def page(name):
    return gzip.decompress((FIX / (name + ".html.gz")).read_bytes()).decode("utf-8", errors="replace")

def grace_rec(name, url, pid, title):
    html = page(name)
    grace.fetch = lambda u, force=False: html   # 不連網
    return grace.parse_product({"id": pid, "permalink": url, "name": title, "sku": ""}) or {}

def methodist_rec(name, pid):
    html = page(name)
    methodist.fetch = lambda u, force=False: html
    return methodist.parse_product(pid, []) or {}

print("出版日期寫法（pubdate_norm.iso_pub_date）")
try:
    from pubdate_norm import iso_pub_date
except ImportError:
    iso_pub_date = None
for raw, want in [("2025年04月初版", "2025-04"), ("2020-12-15", "2020-12-15"), ("20161101", "2016-11-01"),
                  ("2019/04", "2019-04"), ("2016 年 11 月 1 日", "2016-11-01"), ("4月2016", "2016-04"),
                  ("2016年11月第1版", "2016-11"), ("Jan, 2025 (First Edition)", "2025-01"),
                  ("19 Mar 2001", "2001-03-19"), ("2016", "2016"), ("1100801", "1100801"),
                  ("930501", "9305-01"), ("20 110701", "2011-07-01"), ("20 15. 0 4", "2015-04"), ("無", None), ("", None)]:
    check(f"{raw!r}", iso_pub_date(raw) if iso_pub_date else "（沒有 pubdate_norm）", want)

print("天恩")
r = grace_rec("grace_29v001", "https://graceph.com/product/29v001/", 22099, "標竿領導力（簡體版）")
check("29v001 出版日（書籍資訊區塊）", r.get("publish_date"), "2020-12-15")
check("29v001 作者（區塊裡兩個 <li>）", sorted((r.get("authors_raw") or "").split("、")), sorted(["郭振游", "楊國安"]))
r = grace_rec("grace_eb91s109", "https://graceph.com/product/eb91s109/", 57128, "职场挑战面面观(電子書)")
check("eb91s109 出版日「2025年04月初版」→ 2025-04", r.get("publish_date"), "2025-04")
check("eb91s109 作者", r.get("authors_raw"), "廖潔嫻")
r = grace_rec("grace_07r025", "https://graceph.com/product/07r025/", 1, "耶穌基督生平")
check("07r025 作者空白就是空白（不吃到譯者）", r.get("authors_raw"), None)
check("07r025 譯者", r.get("translators_raw"), "汪洵")
check("07r025 來源頁沒有出版日 → 不生日期", r.get("publish_date"), None)

print("衛理")
r = methodist_rec("methodist_209", "209")
check("209 出版日（簡介後面、值在下一行）", r.get("publish_date"), "2016-11-01")
check("209 頁數", r.get("page_count"), "61")
r = methodist_rec("methodist_1093", "1093")
check("1093 來源頁沒有出版日 → 不生日期", r.get("publish_date"), None)
r = methodist_rec("methodist_3914", "3914")
check("3914 原本有詳細資料段：出版日不變", r.get("publish_date"), "2019-10-01")
check("3914 原本有詳細資料段：作者不變", r.get("authors_raw"), "黃國倫")

print("衛理：簡介裡零星的「作者：」不算欄位")
dft = getattr(methodist, "detail_from_text", None)
check("只有一行作者 → 不取", dft("這本書很好。\n作者：說得很清楚\n大家都喜歡") if dft else "（沒有 detail_from_text）", {})
check("只有出版日期一行 → 取", (dft("簡介\n出版日期：\n2019/04") if dft else {}).get("publish_date"), "2019/04")

print("\n全部通過" if not fail else f"\n有 {fail} 條不過")
sys.exit(1 if fail else 0)
