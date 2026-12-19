"""新加坡證主 ccsg_crawler 的簡轉繁與「作者简介」規則（Asana 1221584442428995，小芯 12/19 審查）
用法：crawler/venv/bin/python tests/test_ccsg_parse.py   全過 exit 0
不連網：直接餵字串給 to_tw()／parse_desc_lines()。"""
import sys, pathlib
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import ccsg_crawler as c

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

def conv(**fields):
    rec = dict(fields)
    c.to_tw(rec)
    return rec

print("簡轉繁：整欄是簡體才轉")
r = conv(title="卓越领导格言")
check("純簡體書名 → 轉繁", r["title"], "卓越領導格言")
check("  原文存 hans", r["hans"], {"title": "卓越领导格言"})
r = conv(title="夫妻恩愛祕笈(1)– 如何化解衝突？")
check("已是繁體 → 不動（祕不變秘）", r["title"], "夫妻恩愛祕笈(1)– 如何化解衝突？")
check("  沒轉就沒有 hans", "hans" in r, False)
r = conv(title="卓越领导格言", authors_raw="比爾．海波斯（Bill Hybels）")
check("書名簡體、作者繁體 → 書名轉、作者不動", (r["title"], r["authors_raw"]), ("卓越領導格言", "比爾．海波斯（Bill Hybels）"))

print("姓氏「范」")
r = conv(authors_raw="范格恩")
check("作者 范格恩 → 范格恩（不是範）", r["authors_raw"], "范格恩")
check("  轉完和原文一樣 → 不存 hans", r.get("hans"), None)
check("書名 模范爸爸 → 模範爸爸（書名不套姓氏規則）", conv(title="模范爸爸 SO EASY")["title"], "模範爸爸 SO EASY")
check("作者 钟志邦 → 鍾志邦（其他姓照轉）", conv(authors_raw="钟志邦")["authors_raw"], "鍾志邦")
check("譯名間隔號後的范 → 范（罗伯特‧范诺伊）", conv(authors_raw="罗伯特‧范诺伊 (J. Robert Vannoy)")["authors_raw"], "羅伯特‧范諾伊 (J. Robert Vannoy)")
check("英文句點後的范 → 范（柯克.范土沃）", conv(authors_raw="柯克.范土沃 (Kirk E. Farnsworth)")["authors_raw"], "柯克.范土沃 (Kirk E. Farnsworth)")
check("這站「。」當間隔號 → 范", conv(authors_raw="约翰。范德")["authors_raw"], "約翰。范德")
check("「丶」當頓號 → 范（巴刻丶范胡撒）", conv(authors_raw="巴刻丶范胡撒")["authors_raw"], "巴刻丶范胡撒")
check("作者 范格恩、钟志邦 → 兩人都對", conv(authors_raw="范格恩、钟志邦")["authors_raw"], "范格恩、鍾志邦")

print("is_hans")
check("語文寫簡體 → True", conv(title="x", language="简体")["is_hans"], True)
check("沒語文、有轉 → True", conv(title="卓越领导格言")["is_hans"], True)
check("沒語文、沒轉 → False", conv(title="夫妻恩愛祕笈")["is_hans"], False)

def desc(*lines):
    html = '<div class="woocommerce-product-details__short-description"><p>' + "<br>".join(lines) + "</p></div>"
    return c.parse_desc_lines(html)

print("「作者简介」換行後取下一行")
check("下一行是人名 → 收", desc("作者简介", "钟志邦").get("authors_raw"), "钟志邦")
check("下一行是簡介內文 → 不收", desc("作者简介", "潘朝伟牧师1951年出生于新加坡，1967年悔改信主。1984年毕业于英国伦敦圣经学院").get("authors_raw"), None)
check("下一行 31 字以上 → 不收", desc("作者简介", "一二三四五六七八九十" * 3 + "一").get("authors_raw"), None)
check("譯名中間點不算句號 → 收", desc("作者简介", "保羅．區普").get("authors_raw"), "保羅．區普")
check("中英並列人名 → 收", desc("作者简介", "詹姆斯．杜布森 James Dobson").get("authors_raw"), "詹姆斯．杜布森 James Dobson")
check("這站拿「。」當間隔號的人名 → 收", desc("作者简介", "约拿单。威尔斯").get("authors_raw"), "约拿单。威尔斯")
check("簡介有分號 → 不收", desc("作者简介", "曾金发是亚洲最受欢迎的释经讲道者之一;他具有").get("authors_raw"), None)
check("同一行「作者：」照舊", desc("作者：鄧敏", "页数：232").get("authors_raw"), "鄧敏")

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
