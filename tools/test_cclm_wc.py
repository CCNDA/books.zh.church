# -*- coding: utf-8 -*-
"""橄欖華宣新站（WooCommerce）解析測試。不連網：商品頁用下面寫死的 HTML（照 2026-12-03 實看的版面）。
用法：crawler/venv/bin/python tools/test_cclm_wc.py     全過結束碼 0
Asana 1221123310163357
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "crawler"))
import cclm_wc as wc  # noqa: E402

ok = bad = 0


def check(name, got, want):
    global ok, bad
    if got == want:
        ok += 1
        print(f"  PASS {name}")
    else:
        bad += 1
        print(f"  FAIL {name}（預期 {want!r}，實際 {got!r}）")


PAGE = """<html><body>
<h1 class="product_title entry-title">福音書中歷史的耶穌</h1>
<div class="cclm-product-details">
 <div data-cclm-detail-key="sku" class="cclm-product-details__row"><span class="cclm-product-details__label">商品貨號：</span><span class="cclm-product-details__value">ELCCLM037</span></div>
 <div data-cclm-detail-key="author" class="cclm-product-details__row"><span class="cclm-product-details__label">作者：</span><span class="cclm-product-details__value"><a href="/a">克雷格‧季納</a></span></div>
 <div data-cclm-detail-key="translator" class="cclm-product-details__row"><span class="cclm-product-details__label">譯者：</span><span class="cclm-product-details__value">何德澤</span></div>
 <div data-cclm-detail-key="publisher" class="cclm-product-details__row"><span class="cclm-product-details__label">出版社：</span><span class="cclm-product-details__value"><a href="/p">聖經資源中心</a></span></div>
 <div data-cclm-detail-key="price" class="cclm-product-details__row"><span class="cclm-product-details__label">優惠價：</span><span class="cclm-product-details__value"><span class="sale-price"><del><span class="amount"><bdi>NT 1,200</bdi></span></del> <ins><span class="amount"><bdi>NT 948</bdi></span></ins></span></span></div>
</div>
<section class="cclm-product-content-panel"><h2>詳細資料</h2><dl class="cclm-product-extended-details">
 <div><dt>ISBN</dt><dd>9786269317752</dd></div><div><dt>新品日期</dt><dd>2026-12-01</dd></div>
 <div><dt>材質</dt><dd>{material}</dd></div><div><dt>尺寸</dt><dd>16.5 × 23 公分</dd></div><div><dt>重量</dt><dd>1210 公克</dd></div>
</dl></section>
</body></html>"""

CATS = {
    19: {"id": 19, "name": "書籍", "path": "書籍", "depth": 0, "root": 19},
    40: {"id": 40, "name": "研經與註釋", "path": "書籍 > 研經與註釋", "depth": 1, "root": 19},
    41: {"id": 41, "name": "聖經背景", "path": "書籍 > 研經與註釋 > 聖經背景", "depth": 2, "root": 19},
    50: {"id": 50, "name": "信仰與生活", "path": "書籍 > 信仰與生活", "depth": 1, "root": 19},
    900: {"id": 900, "name": "十二月專案", "path": "活動 > 十二月專案", "depth": 1, "root": 800},   # 不在「書籍／聖經」兩枝底下
}
ITEM = {"id": 19291, "name": "福音書中歷史的耶穌", "sku": "ELCCLM037", "permalink": "https://www.cclm.com.tw/product/x/",
        "prices": {"regular_price": "1200", "price": "948"}, "description": "<p>內容簡介第一段</p><p>第二段</p>",
        "images": [{"src": "https://www.cclm.com.tw/wp-content/uploads/x.jpg"}], "is_in_stock": True,
        "categories": [{"id": 19}, {"id": 40}, {"id": 41}, {"id": 50}, {"id": 900}]}

print("== 一般商品頁（材質填的是真的裝訂）")
r = wc.parse_product(dict(ITEM), CATS, html=PAGE.replace("{material}", "平裝"))
check("pid 是新站商品 id（字串）", r["pid"], "19291")
check("書名", r["title"], "福音書中歷史的耶穌")
check("貨號", r.get("item_no"), "ELCCLM037")
check("ISBN 從「詳細資料」的 dl 讀到", r.get("isbn"), "9786269317752")
check("作者、譯者、出版社（連結裡的字也讀得到）", (r.get("authors_raw"), r.get("translators_raw"), r.get("publisher")), ("克雷格‧季納", "何德澤", "聖經資源中心"))
check("定價與優惠價（del／ins）", (r.get("price_list"), r.get("price_sale")), ("1200", "948"))
check("材質像裝訂 → binding", (r.get("binding"), r.get("supply_type")), ("平裝", None))
check("尺寸、重量、上架日", (r.get("dimensions"), r.get("weight"), r.get("listed_date")), ("16.5 × 23 公分", "1210 公克", "2026-12-01"))
check("封面、有貨", (r.get("cover_url"), r.get("in_stock")), ("https://www.cclm.com.tw/wp-content/uploads/x.jpg", True))
check("簡介有內容", "內容簡介第一段" in (r.get("summary") or ""), True)
check("來源代號、幣別", (r["source"], r["currency"]), ("cclm", "TWD"))
check("頁面沒有對不上", r.get("page_mismatch"), None)
paths = [c.get("path") if isinstance(c, dict) else c for c in r.get("categories") or []]
check("分類：有更深一層的就不重複列上層（剩 2 條）", len(r.get("categories") or []), 2)
check("分類：不在書籍／聖經底下的（活動專案）不收", any("專案" in (c.get("path") or "") for c in r.get("categories") or []), False)
check("分類文字是最深的那條", r.get("category_text"), "書籍 > 研經與註釋 > 聖經背景")

print("== 材質欄填的是供貨別（本版／寄售／代理）")
for word in ("本版", "寄售", "代理"):
    r = wc.parse_product(dict(ITEM), CATS, html=PAGE.replace("{material}", word))
    check(f"「{word}」不當成裝訂、放 supply_type", (r.get("binding"), r.get("supply_type")), (None, word))

print("== 沒有折扣（只有一個價）")
one = PAGE.replace("{material}", "平裝").replace('<del><span class="amount"><bdi>NT 1,200</bdi></span></del> <ins><span class="amount"><bdi>NT 948</bdi></span></ins>', '<span class="amount"><bdi>NT 350</bdi></span>')
r = wc.parse_product(dict(ITEM, prices={"regular_price": "350", "price": "350"}), CATS, html=one)
check("定價 350、沒有優惠價", (r.get("price_list"), r.get("price_sale")), ("350", None))

print("== 抓到的不是這件商品的頁（h1 跟 API 名稱對不上，例：組合商品回來的是商店首頁）")
shop = PAGE.replace("{material}", "平裝").replace(">福音書中歷史的耶穌</h1>", ">Shop</h1>")
r = wc.parse_product(dict(ITEM), CATS, html=shop)
check("書名用 API 的，不是 Shop", r["title"], "福音書中歷史的耶穌")
check("記下對不上的頁標題", r.get("page_mismatch"), "Shop")
check("那一頁的 ISBN、作者一律不採用", (r.get("isbn"), r.get("authors_raw"), r.get("publisher")), (None, None, None))
check("API 給的欄位還在（貨號、定價）", (r.get("item_no"), r.get("price_list")), ("ELCCLM037", "1200"))

print("== 書名只差全半形或空白不算對不上")
r = wc.parse_product(dict(ITEM, name="福音書中 歷史的耶穌（新版）"), CATS, html=PAGE.replace("{material}", "平裝").replace(">福音書中歷史的耶穌</h1>", ">福音書中歷史的耶穌(新版)</h1>"))
check("沒有被當成對不上", r.get("page_mismatch"), None)

print("== API 名稱裡的 HTML 跳脫")
r = wc.parse_product(dict(ITEM, name="A &amp; B 的 &#8211; 故事"), CATS, html=PAGE.replace("{material}", "平裝").replace(">福音書中歷史的耶穌</h1>", ">A &amp; B 的 – 故事</h1>"))
check("書名還原成字", r["title"], "A & B 的 – 故事")

print("== ISBN 欄填的不一定是 ISBN")
base = PAGE.replace("{material}", "平裝")
for code, want, why in (
    ("978-626-93177-5-2", ("9786269317752", None, None), "有連字號的 ISBN-13"),
    ("0-306-40615-2", ("0306406152", None, None), "合法的 ISBN-10"),
    ("080442957x", ("080442957X", None, None), "ISBN-10 最後一碼是 X（小寫也收）"),
    ("957556660X", (None, None, "957556660X"), "ISBN-10 檢查碼不對"),
    ("9786269317753", (None, None, "9786269317753"), "ISBN-13 檢查碼不對"),
    ("9789575566", (None, None, "9789575566"), "少幾碼（站上真的有）"),
    ("1040604001", (None, None, "1040604001"), "站方內部編號（10 碼、檢查碼不過）"),
    ("4711630562566", (None, "4711630562566", None), "471 開頭的商品條碼 → ean，不當 ISBN"),
):
    r = wc.parse_product(dict(ITEM), CATS, html=base.replace("<dd>9786269317752</dd>", f"<dd>{code}</dd>"))
    check(why, (r.get("isbn"), r.get("ean"), r.get("isbn_raw")), want)

print("作者中英並列只留中文名（strip_latin_alias）")
for raw, want in [
    ("史百克 T.Austin-Sparks", "史百克"),
    ("琳達．戴維斯 Linda Davis", "琳達．戴維斯"),
    ("迪亞哥．戈佐（Diego Goso）", "迪亞哥．戈佐"),
    ("大衛．里秋(David Richo)", "大衛．里秋"),
    ("考門夫人 Mrs. Charles E. Cowman", "考門夫人"),
    ("史蒂芬．葛潤蘭 Stephen A. Grunlan、密爾頓．雷馬 Milton Reimer", "史蒂芬．葛潤蘭、密爾頓．雷馬"),
    ("安妮塔･希格曼（Anita Higman） 瑪麗安･萊斯利（Marian Leslie）", "安妮塔･希格曼、瑪麗安･萊斯利"),
    ("貝納特夫婦（Art and Laraine Be", "貝納特夫婦"),                 # 站方截斷、沒有右括號
    ("羅特利基 D. Mason Rutledge", "羅特利基"),
    ("吉普森夫婦 Noel & Phyl Gibson", "吉普森夫婦"),
    ("查爾斯．狄更斯Charles Dickens", "查爾斯．狄更斯Charles Dickens"),   # 中間沒有空格：不猜、不動
    ("克雷格‧季納", "克雷格‧季納"),                                   # 只有中文：不動
    ("Raymond Bakke", "Raymond Bakke"),                              # 只有英文：不動（沒有中文名可留）
    ("David J. Bosch", "David J. Bosch"),
    ("陳俊偉（主編）", "陳俊偉（主編）"),                             # 括號裡是中文（角色）：不動
    ("C.S.路易斯", "C.S.路易斯"),                                    # 英文縮寫在前面、是名字的一部分：不動
    ("約翰．派博 John Piper／唐．卡森 D. A. Carson", "約翰．派博／唐．卡森"),
]:
    check(f"{raw} → {want}", wc.strip_latin_alias(raw), want)
check("空值不出錯", (wc.strip_latin_alias(None), wc.strip_latin_alias("")), (None, ""))
r = wc.parse_product(dict(ITEM), CATS, html=PAGE.replace('<a href="/a">克雷格‧季納</a>', '<a href="/a">史百克 T.Austin-Sparks</a>'))
check("商品頁：authors_raw 只留中文名、原字串放 authors_orig", (r.get("authors_raw"), r.get("authors_orig")), ("史百克", "史百克 T.Austin-Sparks"))
r = wc.parse_product(dict(ITEM), CATS, html=PAGE)
check("商品頁：本來就只有中文名的不多一個 authors_orig", (r.get("authors_raw"), "authors_orig" in r), ("克雷格‧季納", False))

print(f"\n結果：PASS {ok} / FAIL {bad}")
sys.exit(0 if bad == 0 else 1)
