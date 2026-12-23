"""休士頓證主 cciusa_crawler（Asana 1221580746915272，小芯 12/20 R-faye-1219-01）
用法：cd crawler && python3 ../tests/test_cciusa.py   全過 exit 0（需 opencc-python-reimplemented）
不連網：HTTP 層用假的 session 依序回指定狀態碼；sleep 換成空函式。"""
import sys, pathlib, tempfile, json
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import common
import cciusa_crawler as c

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

common.time.sleep = lambda s: None
if c._CC is None:
    print("沒裝 OpenCC（opencc-python-reimplemented），簡轉繁測不了")
    sys.exit(1)


def prod(**kw):
    """API 商品的最小樣子。"""
    p = {"id": 1, "name": "書名", "sku": "", "permalink": "https://www.cc-us.org/shop/x/",
         "short_description": "", "is_in_stock": True, "prices": {}, "images": [],
         "categories": [], "brands": []}
    p.update(kw)
    return p


print("short_description 解析")
sd = "活出標竿人生<br>作者：華理克<br>出版社：基督使者協會<br>出版日期：2003-05<br>頁數：352頁<br>SKU：9789570491234"
r = c.build(prod(name="活出標竿人生", sku="c9789570491234", short_description=sd))
check("作者", r.get("authors_raw"), "華理克")
check("出版社", r.get("publisher_raw"), "基督使者協會")
check("出版日期", r.get("pub_date"), "2003-05")
check("頁數只留數字", r.get("page_count"), "352")
check("ISBN 從 sku 去掉 c", r.get("isbn"), "9789570491234")
check("沒有出版社欄 → 用 brands", c.build(prod(brands=[{"name": "證主"}])).get("publisher_raw"), "證主")
check("sku 是香港 ISBN-10（c962…，檢查碼對）→ 轉 ISBN-13（小布 12/24）", c.build(prod(sku="c9627409898")).get("isbn"), "9789627409892")
check("ISBN-10 檢查碼不對 → 無 isbn", "isbn" in c.build(prod(sku="c9620001234")), False)
check("ISBN-13 檢查碼不對 → 無 isbn", "isbn" in c.build(prod(sku="c9789570491235")), False)
check("978＋ISBN-10（尾碼 X）→ 重算成 ISBN-13", c.isbn_of("978962208107X"), "9789622081079")
check("ISBN-10 尾碼 X", c.isbn_of("962208107X"), "9789622081079")

print("簡轉繁（逐欄判斷 common.to_tw＋姓氏范；小布 12/24 審 PR #88 擋 1）")
r = c.build(prod(name="(简) 不一样的宣教", short_description="x<br>作者：范浩沙<br>出版社：福音证主协会"))
check("書名轉繁、去掉開頭 (简)", r["title"], "不一樣的宣教")
check("作者「范」是姓 → 不轉「範」", r["authors_raw"], "范浩沙")
check("出版社轉繁", r["publisher_raw"], "福音證主協會")
check("原文存 hans（書名含標記）", r["hans"]["title"], "(简) 不一样的宣教")
check("is_hans", r["is_hans"], True)
r = c.build(prod(name="婚姻與家庭", short_description="x<br>作者：范德恩夫婦"))
check("繁體筆（范德恩夫婦）→ 不轉", r["authors_raw"], "范德恩夫婦")
check("繁體筆 → 無 hans", "hans" in r, False)
r = c.build(prod(name="婚姻與家庭", short_description="x<br>出版社：范氏文化"))
check("繁體筆出版社的「范」不轉（測整筆判斷這道關）", r["publisher_raw"], "范氏文化")
r = c.build(prod(name="(簡) 簡樸生活真諦"))
check("標了 (簡) 但字形是繁體 → is_hans 照設、字不轉", (r["is_hans"], r["title"]), (True, "簡樸生活真諦"))
r = c.build(prod(name="属灵的人", short_description="x<br>出版社：基督教文藝出版社"))
check("簡體書名＋繁體出版社 → 書名照轉（逐欄，不整筆）", r["title"], "屬靈的人")
check("　出版社已是繁體 → 不動、不進 hans", (r["publisher_raw"], "publisher_raw" in r["hans"]), ("基督教文藝出版社", False))
check("　is_hans（有轉到字）", r["is_hans"], True)
r = c.build(prod(name="(简) 不一样的宣教", brands=[{"name": "福音證主協會"}]))
check("(简) 簡體書名＋繁體品牌 → 書名照轉", r["title"], "不一樣的宣教")
check("　原文留在 hans（含標記）", r["hans"]["title"], "(简) 不一样的宣教")
r = c.build(prod(name="婚姻與家庭", short_description="x<br>作者：范德恩"))
check("作者欄只有共用字＋范 → 仍是「范」、不進 hans", (r["authors_raw"], "hans" in r), ("范德恩", False))
for raw, want in (("于中旻", "于中旻"), ("余也鲁", "余也魯"), ("游斌", "游斌"), ("约翰、余也鲁", "約翰、余也魯")):
    check(f"姓氏「{raw[0] if raw[0] in '于余游' else raw[3]}」開頭不誤轉：{raw}", c.build(prod(name="书", short_description=f"x<br>作者：{raw}"))["authors_raw"], want)
check("書名裡的「于」照轉（不套姓氏修正）", c.build(prod(name="关于祷告"))["title"], "關於禱告")
check("范 修正只動人名開頭或分隔符後",
      c.fix_surname_fan("约翰、范浩沙", "約翰、範浩沙"), "約翰、范浩沙")
check("書名裡的「模范」照轉「模範」（書名不套用）",
      c.build(prod(name="模范丈夫"))["title"], "模範丈夫")

print("小霏 12/24 用 5,300 件快取實跑抓到的轉錯（PR #88 87117d5 之後）")
for name in ("沿路有祢", "除祢以外"):
    r = c.build(prod(name=name))
    check(f"「祢」不轉「禰」：{name}（書名不變、is_hans False）", (r["title"], r["is_hans"]), (name, False))
r = c.build(prod(name="祢是我的力量啊"))
check("簡體書名裡的「祢」也保留（其他字照轉）", r["title"], "祢是我的力量啊")
r = c.build(prod(name="与祢同行"))
check("　与→與、祢不動", (r["title"], r["is_hans"]), ("與祢同行", True))
for raw, want in (("布雷斯汀 (Dee Brestin)", "布雷斯汀 (Dee Brestin)"), ("朴同成", "朴同成"),
                  ("里克·约翰逊", "里克·約翰遜"), ("郁尼科", "郁尼科"), ("岳景梅", "岳景梅")):
    check(f"人名開頭「{raw[0]}」不誤轉：{raw}",
          c.build(prod(name="书", short_description=f"x<br>作者：{raw}"))["authors_raw"], want)
r = c.build(prod(name="學人(宣教2) 從聖經看宣教", short_description="x<br>作者：李秀全 林静芝"))
check("繁體書名配簡體作者 → 作者照轉、is_hans False", (r["authors_raw"], r["is_hans"]), ("李秀全 林靜芝", False))
r = c.build(prod(name="壞鬼比喻：馬太福音篇", short_description="x<br>譯者：曾景恒"))
check("繁體書名配簡體譯者 → is_hans False", r["is_hans"], False)
check("書名裡的「里」照轉（只套人名欄）", c.build(prod(name="家里的祷告"))["title"], "家裡的禱告")
print("小霏 12/24 核 PR #89")
for raw, want in (("弗雷德里克·李海", "弗雷德里克·李海"), ("格思里", "格思里"), ("约翰·厄里", "約翰·厄里")):
    check(f"人名欄「里」任何位置都不轉：{raw}", c.build(prod(name="书", short_description=f"x<br>作者：{raw}"))["authors_raw"], want)
check("　譯者欄也套", c.build(prod(name="书", short_description="x<br>譯者：弗雷德里克"))["translators_raw"], "弗雷德里克")
check("　出版社不套（里→裡照轉）", c.build(prod(name="书", short_description="x<br>出版社：家里出版社"))["publisher_raw"], "家裡出版社")
for cat in ("十字架/聖地禮品", "Gift Card", "汽車貼/手機環"):
    r = c.build(prod(name="十字架項鍊", categories=[{"id": 9, "name": cat}]))
    check(f"不是書的分類「{cat}」、沒有 ISBN → not_book", c.skip_reason(r), "not_book")
r = c.build(prod(name="聖地之旅", sku="c9789570491234", categories=[{"id": 9, "name": "十字架/聖地禮品"}]))
check("　有 ISBN 就照收", c.skip_reason(r), None)
r = c.build(prod(name="书", short_description="x<br>出版社：台湾福音书房"))
check("出版社「台」不轉「臺」：台湾福音书房", r["publisher_raw"], "台灣福音書房")
check("人名「朱台深」不變", c.build(prod(name="书", short_description="x<br>作者：朱台深"))["authors_raw"], "朱台深")
r = c.build(prod(name="台上台下Easy Talk"))
check("書名「台上台下」不變、is_hans False", (r["title"], r["is_hans"]), ("台上台下Easy Talk", False))

print("書名版本標記")
check("開頭 (简)", c.strip_script_mark("(简) 活道：出埃及记")[0], "活道：出埃及记")
check("開頭全形（簡）", c.strip_script_mark("（簡）真神？無神？")[0], "真神？無神？")
check("結尾 (簡)", c.strip_script_mark("重軛(簡)")[0], "重軛")
check("結尾 (简体字版)（小布 12/24）", c.strip_script_mark("标竿人生(简体字版)")[0], "标竿人生")
check("開頭【简】（小布 12/24）", c.strip_script_mark("【简】活道")[0], "活道")
check("書名本身的括號不動", c.strip_script_mark("(不)可能的復和")[0], "(不)可能的復和")
check("非簡繁括號不動", c.strip_script_mark("十字架與己生命 (小冊子)")[0], "十字架與己生命 (小冊子)")

print("不收（記 skipped）")
cat = lambda n: [{"id": 9, "name": n}]
check("書名沒中文字 → no_zh", c.skip_reason({"title": "Discipleship Essentials", "isbn": "9781"}), "no_zh")
check("無 ISBN＋分類是掛飾 → not_book", c.skip_reason({"title": "布軸：愛是凡事包容", "cat_names": ["掛飾/掛畫/布軸"]}), "not_book")
check("有 ISBN 的月曆 → 收", c.skip_reason({"title": "證主 2027 年掛牆月曆", "isbn": "9781965570418", "cat_names": ["月曆日曆/記事本/其他"]}), None)
check("書名有「十字架」的小冊子 → 收（不看書名關鍵字）", c.skip_reason({"title": "十字架與己生命 (小冊子)", "cat_names": ["小本書門徒生活"]}), None)
check("無 ISBN 的一般中文書 → 收", c.skip_reason({"title": "健康的教會", "cat_names": ["牧養/事工"]}), None)
r = c.build(prod(name="布軸：愛是凡事包容", categories=cat("掛飾/掛畫/布軸")))
check("build 帶出 cat_names 給 skip_reason 用", c.skip_reason(r), "not_book")

print("HTTP 層（商品清單 API）")
class Resp:
    def __init__(self, code, body):
        self.status_code, self.text, self.encoding, self.apparent_encoding = code, body, "utf-8", "utf-8"
        self.content, self.headers = body.encode(), {}
    def raise_for_status(self):
        if self.status_code >= 400:
            raise common.requests.HTTPError(f"HTTP {self.status_code}")

class FakeSession:
    def __init__(self, seq):
        self.seq, self.calls, self.headers = list(seq), 0, {}
    def get(self, url, timeout=None):
        self.calls += 1
        code, n = self.seq.pop(0)
        if n == "html":
            return Resp(code, "<html>維護中</html>")
        if n == "null":
            return Resp(code, "null")
        if n == "obj":
            return Resp(code, json.dumps({"code": "rest_error", "message": "x"}))
        return Resp(code, json.dumps([prod(id=i) for i in range(n)]) if code == 200 else "busy")

def walk(seq, per=3, cache=None):
    c.CACHE = cache or pathlib.Path(tempfile.mkdtemp())
    c.PER_PAGE = per
    c.session = s = FakeSession(seq)
    try:
        got = len(c.walk_api(force=False))
    except SystemExit:
        got = "STOP"
    return got, s.calls

check("3＋3＋1 → 7 件、打 3 次", walk([(200, 3), (200, 3), (200, 1)]), (7, 3))
check("剛好整頁 → 多打一次拿到空頁才停", walk([(200, 3), (200, 0)]), (3, 2))
check("第 2 頁 503 後成功 → 照常", walk([(200, 3), (503, 0), (200, 1)]), (4, 3))
check("第 2 頁一直失敗 → 整輪停（不可拿半份清單當全量）",
      walk([(200, 3)] + [(503, 0)] * 5)[0], "STOP")
check("第 1 頁就 403 → 整輪停", walk([(403, 0)] * 5)[0], "STOP")
tmp = pathlib.Path(tempfile.mkdtemp())
check("200 但不是 JSON（維護頁）→ 整輪停", walk([(200, "html")], cache=tmp), ("STOP", 1))
check("下一輪不加 --force 也要重打那一頁（維護頁不可留在快取）", walk([(200, 1)], cache=tmp), (1, 1))

# 小布 12/24 審 PR #88 擋 2：合法 JSON 但不是陣列
tmp = pathlib.Path(tempfile.mkdtemp())
check("第 2 頁回 null → 整輪停（不可當成走完、截斷清單）", walk([(200, 3), (200, "null")], cache=tmp), ("STOP", 2))
check("　下一輪不加 --force：第 1 頁讀快取、第 2 頁要重打", walk([(200, 1)], cache=tmp), (4, 1))
tmp = pathlib.Path(tempfile.mkdtemp())
check("第 1 頁回 JSON 物件（錯誤訊息）→ 整輪停、不丟 AttributeError", walk([(200, "obj")], cache=tmp), ("STOP", 1))
check("　下一輪不加 --force 也要重打那一頁", walk([(200, 1)], cache=tmp), (1, 1))
# 小布 12/24 建議的兩項
tmp = pathlib.Path(tempfile.mkdtemp())
walk([(200, 3), (200, 1)], cache=tmp)
check("快取都在、不加 --force → 打網路 0 次", walk([], cache=tmp), (4, 0))
check("第 2 頁一直 503 → 共打 6 次（第 1 頁 1＋重試 5）後停",
      walk([(200, 3)] + [(503, 0)] * 5), ("STOP", 6))

print()
print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
