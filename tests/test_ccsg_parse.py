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

print("書名去版本標記（小芯 12/19 試匯入第 3 點）")
st = lambda t: c.strip_script_mark(t)[0]
check("半形 (簡)", st("進化論的聖像(簡)"), "進化論的聖像")
check("半形 (簡體)，書名開頭的 (不) 保留", st("(不)可能的復和(簡體)"), "(不)可能的復和")
check("全形（繁體）", st("超越自我（繁體）"), "超越自我")
check("半開全閉 (繁）", st("彻底翻身的旅程(繁）"), "彻底翻身的旅程")
check("前面有空白 （繁体）", st("属灵门徒 （繁）"), "属灵门徒")
check("(简体中文/英文)", st("参孙的秘密(简体中文/英文)"), "参孙的秘密")
check("(中简、英文)", st("非祢莫属上下册套装(中简、英文)"), "非祢莫属上下册套装")
check("(简中/英)", st("幼儿圣诞故事My First Christmas (简中/英)"), "幼儿圣诞故事My First Christmas")
check("(繁体精装)", st("扎根于信(繁体精装)"), "扎根于信")
check("書名中間的標記不動", st("《进化论的圣像》(简) +《 揭开生命的奥 秘、恩宠之星》DVD"), "《进化论的圣像》(简) +《 揭开生命的奥 秘、恩宠之星》DVD")
check("非簡繁的括號不動 (書+CD)", st("十架路旁的溪水(书+CD)"), "十架路旁的溪水(书+CD)")
check("標記另存", c.strip_script_mark("重軛(簡)")[1], "簡")
check("沒有標記 → 原樣、標記 None", c.strip_script_mark("属灵模范生"), ("属灵模范生", None))

print("跳過英文書、非書（小芯 12/19 試匯入第 1、2 點）")
sk = c.skip_reason
check("無中文字 → no_zh", sk({"title": "Essential Guide to Becoming a Disciple"}), "no_zh")
check("英文書有 ISBN 也不收", sk({"title": "Living By The Book (defective copies)", "isbn": "9780802407344"}), "no_zh")
check("紅包封、無 ISBN → not_book", sk({"title": "證主紅包封(10個入)"}), "not_book")
check("十字架、無 ISBN → not_book", sk({"title": "紅色木十字架"}), "not_book")
check("禮品、無 ISBN → not_book", sk({"title": "佳節禮品＿NX-Gift (20)"}), "not_book")
check("書名有「十架」的書 → 收", sk({"title": "擁抱十架-鐵釘下的應許"}), None)
check("無 ISBN 的一般中文書 → 收", sk({"title": "生命更新系列-活出智慧：箴言"}), None)
check("中英並列書名 → 收", sk({"title": "簡約力 Simplify"}), None)
check("雜誌、無 ISBN → periodical", sk({"title": "新橋雜誌 第28期"}), "periodical")
check("「第N期」、無 ISBN → periodical", sk({"title": "新橋-第九期"}), "periodical")
check("只有刊名沒寫期數 → 收（新橋之友 分類是宣教，不確定是雜誌）", sk({"title": "新橋之友"}), None)
check("有 ISBN 的「第N期」→ 收（可能是叢書）", sk({"title": "教牧期刊 第3期", "isbn": "9789628998524"}), None)

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
