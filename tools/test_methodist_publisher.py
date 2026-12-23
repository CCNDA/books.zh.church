"""衛理書房：出版社欄不能吃進後面的「出版年月／出版年／原作名／書系…」（Asana 1221799352428616）
用法：python3 tools/test_methodist_publisher.py   全過 exit 0（不連網路）
商品頁樣本是 2026-12-24 用 polite_fetch 抓的原始 HTML（tests/fixtures/methodist_publisher/*.html.gz）：
  11083「基督教文藝出版社 出版年月： 2026-08」（12/01 抓、還在產生的那種）
  805  「甘肅人民美術出版社 原作名 : 比雪更白 出版年 : 2017-1」
  6313 「道風山基督教叢林出 版日期： 2006 年 3 月」（商品頁把「出版日期」斷開）
另加正式資料裡出現過的其他標籤字串，以及原本正常的寫法（不能被新標籤切壞）。"""
import gzip, pathlib, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "crawler"))
import methodist_crawler as m  # noqa: E402

FIX = ROOT / "tests" / "fixtures" / "methodist_publisher"

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"（得到 {got!r}，應為 {want!r}）"))
    fail += not ok


def page(pid: str) -> dict:
    html = gzip.decompress((FIX / f"{pid}.html.gz").read_bytes()).decode("utf-8")
    m.fetch = lambda url, force=False: html          # 不連網路
    return m.parse_product(pid, [], None)


print("商品頁樣本（整頁解析）")
r = page("11083")
check("11083 出版社", r.get("publisher"), "基督教文藝出版社")
check("11083 出版日期從「出版年月」取到", r.get("publish_date"), "2026-08")
check("11083 開度進尺寸", r.get("dimensions"), "148x210mm")
r = page("805")
check("805 出版社", r.get("publisher"), "甘肅人民美術出版社")
check("805 出版日期從「出版年」取到", r.get("publish_date"), "2017-01")
check("805 作者照常（s2tw 原本就轉成臺）", r.get("authors_raw"), "高臺")
r = page("6313")
check("6313 出版社（「出 版日期」斷開）", r.get("publisher"), "道風山基督教叢林")
check("6313 出版日期照常", r.get("publish_date"), "2006-03")

print("詳細資料字串（正式資料出現過的標籤）")
cases = [
    ("出版社：山東畫報出版社 副標題: 石與靈 出版年: 2017-5-1", "山東畫報出版社", "2017-05-01"),
    ("出版社：黑龍江教育出版社 出版年: 2017-5-1 頁數：120", "黑龍江教育出版社", "2017-05-01"),
    ("出版社：華夏出版社 出版日：2024/01/11", "華夏出版社", "2024-01-11"),
    ("出版社：四川大學出版社 出版年月： 2012.11", "四川大學出版社", "2012-11"),
    ("出版社：聖經公會 書系： 新標點和合本研讀本系列", "聖經公會", None),
    ("出版社：香港路德會文字部 產品編號： 9789623943291", "香港路德會文字部", None),
    ("出版社：馬來西亞基督教衛理公會砂拉越華人年議會文字事業部 發行者：衛理福音書局",
     "馬來西亞基督教衛理公會砂拉越華人年議會文字事業部", None),
    ("出版社：天道書樓 叢書：神學 定價：NT$300", "天道書樓", None),
    ("出版社：道聲代理 ISBN ： 9786260112134", "道聲代理", None),
    ("出版社：校園書房出版社 書號： 9786267233962", "校園書房出版社", None),
    # 12/24 小布審清理 SQL：與匯入端標籤清單對齊
    ("出版社：上海三聯書店 出版日： 2019/02/01 裝訂／", "上海三聯書店", "2019-02-01"),
    ("出版社：華文出版社 裝訂／", "華文出版社", None),
    ("出版社：上海辭書 出版時間：2021-04-01 印刷時間：2021-04-01 包裝：平裝", "上海辭書", "2021-04-01"),
    ("出版社：某出版社 印刷日期：2020-01 裝幀：精裝", "某出版社", None),
    ("出版社：某出版社 装订：平装", "某出版社", None),
]
for text, pub, pd in cases:
    d = m.parse_detail_panel(text)
    check(f"{pub[:12]} 出版社", d.get("publisher_page"), pub)
    if pd:
        check(f"{pub[:12]} 出版日期", m.iso_pub_date(d.get("publish_date") or ""), pd)

print("原本正常的寫法不變")
d = m.parse_detail_panel("作者：亨利．克勞德 譯者：鄭惟恩 出版社：校園書房出版社 出版日期：2019-01-01 語言：繁體中文")
check("出版社", d.get("publisher_page"), "校園書房出版社")
check("出版日期", d.get("publish_date"), "2019-01-01")
check("作者", d.get("authors_raw"), "亨利．克勞德")
check("語言", d.get("language"), "繁體中文")
d = m.parse_detail_panel("作者：陳恩明 ISBN ： 9789888562442 出版：突破 出版日期：2020-05-01")
check("「出版：」不當出版社", d.get("publisher_page"), None)
check("「出版：」之後的出版日期照常", d.get("publish_date"), "2020-05-01")
d = m.parse_detail_panel("出版社：校園書房出版社 裝訂方式：平裝 印刷方式：黑白")
check("「裝訂方式」照常進 binding（不被「裝訂」切短）", d.get("binding"), "平裝")
check("「印刷方式」照常", d.get("print_method"), "黑白")
d = m.parse_detail_panel("出版社：中國年鑑出版社 出版日期：2020")
check("出版社名稱裡有「年」不被切（沒接冒號）", d.get("publisher_page"), "中國年鑑出版社")

print("\n全部通過" if not fail else f"\n有 {fail} 條不過")
sys.exit(1 if fail else 0)
