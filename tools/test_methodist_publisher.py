"""衛理書房：出版社欄不能吃進後面的「出版年月／出版年／原作名／書系…」（Asana 1221799352428616）
用法：python3 tools/test_methodist_publisher.py   全過 exit 0（不連網路）
商品頁樣本是 2026-12-24 用 polite_fetch 抓的原始 HTML（tests/fixtures/methodist_publisher/*.html.gz）：
  11083「基督教文藝出版社 出版年月： 2026-08」（12/01 抓、還在產生的那種）
  805  「甘肅人民美術出版社 原作名 : 比雪更白 出版年 : 2017-1」
  6313 「道風山基督教叢林出 版日期： 2006 年 3 月」（商品頁把「出版日期」斷開）
另加正式資料裡出現過的其他標籤字串，以及原本正常的寫法（不能被新標籤切壞）。"""
import gzip, pathlib, re, sys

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
    # 12/24 小布審 PR #80：跨測試案例（與 tools/test_lib_import.php 同一批）
    ("出版社：群言出版社 印刷时间：2014-01", "群言出版社", None),
    ("出版社：新星出版社 出品方: 理想国", "新星出版社", None),
    ("出版社：某出版社 丛书名：新知文库", "某出版社", None),
    ("出版社：某出版社 叢書名：聖經研究", "某出版社", None),
    ("出版社：某出版社 出版年份：2014", "某出版社", None),
    ("出版社：某出版社 isbn: 9787100000000", "某出版社", None),
    ("出版社：某出版社 ISBN13：9787100000000", "某出版社", None),
    ("出版社：某出版社 ISBN-13: 9787100000000", "某出版社", None),
    ("出版社：某出版社 定價\ufe55NT$300", "某出版社", None),
    ("出版社：某出版社\u00a0出版年：2020", "某出版社", "2020"),
    ("出版社：浸信會出版社貨號：B11R125分類：本社書籍", "浸信會出版社", None),
    ("出版社：某出版社 装订／", "某出版社", None),
    ("出版社：某出版社 裝 訂／", "某出版社", None),
]
# 共用標籤表（tools/pub_tail_labels.txt，PR #78 匯入端同一份）：每個標籤接冒號都要切開出版社
for lab in (ROOT / "tools" / "pub_tail_labels.txt").read_text(encoding="utf-8").split("\n"):
    lab = lab.strip()
    if lab and not lab.startswith("#"):
        cases.append((f"出版社：某出版社 {lab}：x", "某出版社", None))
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

print("誤砍探針（社名含標籤字、後面沒冒號，小布 12/24）")
for name in ["中華福音神學院出版社", "校園書房出版社", "道聲出版社", "天恩出版社", "主流出版", "中國出版年鑑社",
             "橄欖書系出版", "福音證主協會發行部", "基督教叢書社", "開度文化", "平定價書局", "出版日報社",
             "作者出版社", "中國ISBN中心", "出品方文化", "裝訂廠出版社"]:
    d = m.parse_detail_panel(f"出版社：{name} 出版日期：2020-01-01")
    check(f"不切「{name}」", d.get("publisher_page"), name)

print("截短防護（小霏第二審 12/24：與匯入端 NEED_SPACE、括號規則一致）")
for text, pub in [
    ("出版社：道聲出版社：台北 出版日期：2020-01-01", "道聲出版社：台北"),
    ("出版社：主流出版：主流 出版日期：2020-01-01", "主流出版：主流"),
    ("出版社：中國基督教兩會出版：上海", "中國基督教兩會出版：上海"),
    ("出版社：某書房初版：2019", "某書房初版：2019"),
    ("出版社：天道書樓(分類：神學) 出版日期：2020-01-01", "天道書樓(分類：神學)"),
    ("出版社：天道書樓（分類：神學） 出版日期：2020-01-01", "天道書樓（分類：神學）"),
    ("出版社：校園書房（ISBN：957） 頁數：100", "校園書房（ISBN：957）"),
]:
    check(f"不截短「{pub}」", m.parse_detail_panel(text).get("publisher_page"), pub)
d = m.parse_detail_panel("出版社：天道書樓(分類：神學) 出版日期：2020-01-01")
check("括號後面的出版日期照常", d.get("publish_date"), "2020-01-01")
# 前面有空白的「出版：」「初版：」照常切（同匯入端）
d = m.parse_detail_panel("作者：陳恩明 出版：突破 出版日期：2020-05-01")
check("空白後的「出版：」照常切（不當出版社）", (d.get("authors_raw"), d.get("publisher_page")), ("陳恩明", None))
d = m.parse_detail_panel("出版社：某出版社 初版：2019")
check("空白後的「初版：」照常切", d.get("publisher_page"), "某出版社")
# 不需要空白的標籤緊接也照切（浸信會那筆已在上面）；括號已配對照切
d = m.parse_detail_panel("出版社：基督教(香港)出版 出版日期：2020")
check("括號配對完後照常切", (d.get("publisher_page"), d.get("publish_date")), ("基督教(香港)出版", "2020"))
# _split_detail 與 _DETAIL_SPLIT.split 在一般字串上結果相同
t = "作者：甲 譯者：乙 出版社：丙 出版日期：2020 頁數：1"
check("一般字串與 re.split 相同", m._split_detail(t), m._DETAIL_SPLIT.split(t))

print("標籤清單與共用基準檔一致")
shared = {l.strip() for l in (ROOT / "tools" / "pub_tail_labels.txt").read_text(encoding="utf-8").split("\n")
          if l.strip() and not l.strip().startswith("#")}
alts = set(re.sub(r"\\s\*", "", m._DETAIL_SPLIT.pattern.split("(", 1)[1].rsplit(")", 1)[0]
                  .replace("(?i:ISBN)(?:-?1[03])?", "ISBN")).replace("\n", "").split("|")) - {""}
check("_DETAIL_SPLIT 標籤＝pub_tail_labels.txt", (sorted(alts - shared), sorted(shared - alts)), ([], []))

print("\n全部通過" if not fail else f"\n有 {fail} 條不過")
sys.exit(1 if fail else 0)
