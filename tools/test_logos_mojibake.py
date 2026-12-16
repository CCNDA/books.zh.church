# -*- coding: utf-8 -*-
"""基道商品頁亂碼(UTF-8 被當 cp866／ptcp154 解)回歸測試。Asana 1221434568133045,2026-12-12。

原因:基道回應標頭只有「Content-Type: text/html」(沒有 charset),requests 當 ISO-8859-1,
舊的 polite_fetch 就整頁交給 apparent_encoding(charset_normalizer)猜;頁面裡只要有一個壞掉的
UTF-8 位元組,它就改猜單位元組編碼,整頁亂碼,書名前的「基道 BOOKFINDER - 」也去不掉。

fixture:tools/fixtures/logos_mojibake/*.html.gz 是 12/12 實抓 5 本(正式庫亂碼的那 5 本)商品頁的
原始位元組,削成檔頭+meta 那段。測試時在簡介的全形標點切掉一個位元組,做出「一個壞位元組」的頁。
另留 #61087 整頁(9789864061655.full.html.gz,約 44 萬位元組):削過的小頁 charset_normalizer
猜不出編碼、舊寫法反而碰巧用 UTF-8 解;整頁才會被猜成單位元組編碼,重現得出亂碼(第 0 段)。

不連網路。用法(repo 根目錄):python3 tools/test_logos_mojibake.py
"""
import gzip
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, "..", "crawler"))

import requests  # noqa: E402

import common  # noqa: E402
import logos_crawler as L  # noqa: E402

FIX = os.path.join(HERE, "fixtures", "logos_mojibake")
# 期望值:12/12 實抓頁面用 logos_crawler.parse_product 解出來的值(書名、作者、出版社)
EXPECT = {
    "9789863571926": ("手足成為一生的朋友：做個平和的父母，教出快樂的小孩", "蘿拉．馬克罕", "心靈工坊"),
    "9781939251565": ("應許與拯救（上、下冊套裝）", "狄葛拉弗", "麥種傳道會"),
    "9789864061655": ("適度依賴：懂得示弱，學會從信任出發的勇敢", "羅勃．伯恩斯坦、瑪麗．朗古蘭", "寶瓶文化"),
    "TC1147": ("解經講道注釋叢書27：馬太福音", "Douglas R. A. Hare", "台灣教會公報社"),
    "9789570388688": ("2025無齡世代：迎接你我的超高齡社會", "陳亮恭、楊惠君", "天下生活"),
}

ok = ng = 0


def check(cond, msg, extra=""):
    global ok, ng
    if cond:
        ok += 1
        print("  ✓", msg)
    else:
        ng += 1
        print("  ✗", msg, extra)


def raw(code):
    with open(os.path.join(FIX, code + ".html.gz"), "rb") as f:
        return gzip.decompress(f.read())


def break_one_byte(b):
    """把簡介(meta description)裡第一個全形標點的 3 個位元組切成 2 個 → 頁面只剩一個壞位元組。"""
    t = b.index(b"name='description'")
    for ch in ("，", "。", "：", "、"):
        c = ch.encode("utf-8")
        i = b.find(c, t)
        if i > 0:
            return b[:i] + c[:2] + b[i + 3:]
    # 沒有全形標點(英文書):在 </head> 前塞一個壞位元組
    i = b.index(b"</head>")
    return b[:i] + b"\x96" + b[i:]


def response(b, ctype="text/html"):
    """仿基道的回應:標頭沒有 charset → requests 會把 encoding 設成 ISO-8859-1。"""
    r = requests.Response()
    r.status_code = 200
    r._content = b
    r.headers["Content-Type"] = ctype
    r.encoding = requests.utils.get_encoding_from_headers(r.headers)
    return r


def parse_with(code, pages):
    """parse_product,但 fetch 依序吐 pages(不連網路),回傳 (rec, 呼叫紀錄)。"""
    calls = []

    def fake_fetch(url, force=False):
        calls.append(force)
        return pages[min(len(calls), len(pages)) - 1]   # 給的頁用完就一直回最後一頁

    orig = L.fetch
    L.fetch = fake_fetch
    try:
        return L.parse_product(code), calls
    finally:
        L.fetch = orig


print("0. #61087 整頁、簡介裡一個壞位元組、標頭沒 charset(就是正式庫那次的形狀)")
full = gzip.decompress(open(os.path.join(FIX, "9789864061655.full.html.gz"), "rb").read())
bad_full = break_one_byte(full)
r = response(bad_full)
print(f"  (參考)apparent_encoding 猜:{r.apparent_encoding}")  # 12/12 實測 cp775;程式庫改版可能不同,只印不驗
html = common.decode_body(response(bad_full))
title, author, pub = EXPECT["9789864061655"]
check("基道 BOOKFINDER - " + title in html and author in html and pub in html,
      "decode_body 解出正確的書名、作者、出版社", repr(html[300:360]))
rec, _ = parse_with("9789864061655", [html])
check(rec is not None and (rec["title"], rec.get("authors_raw"), rec.get("publisher")) == (title, author, pub),
      "parse_product 書名不帶站名前綴、作者、出版社正確", repr(rec and rec.get("title")))

print("1. 一個壞位元組、標頭沒 charset:decode_body 照 meta 的 UTF-8 解,不整頁亂碼")
for code, (title, author, pub) in EXPECT.items():
    b = break_one_byte(raw(code))
    try:
        b.decode("utf-8")
        check(False, f"{code} fixture 真的有壞位元組")
    except UnicodeDecodeError:
        pass
    html = common.decode_body(response(b))
    check(author in html and pub in html and "基道 BOOKFINDER" in html,
          f"{code} 解出來有作者、出版社、站名", repr(html[300:360]))

print("2. 解出來交給 parse_product:書名不帶站名前綴、作者、出版社正確")
for code, (title, author, pub) in EXPECT.items():
    html = common.decode_body(response(break_one_byte(raw(code))))
    rec, calls = parse_with(code, [html])
    got = (rec or {}).get("title"), (rec or {}).get("authors_raw"), (rec or {}).get("publisher")
    check(rec is not None and got == (title, author, pub) and "\ufffd" in (rec.get("summary") or "") + html,
          f"{code} 書名／作者／出版社", repr(got))

print("3. 頁面沒問題時照舊(沒壞位元組、標頭有 charset、標頭沒 charset 都一樣)")
for code, (title, author, pub) in EXPECT.items():
    b = raw(code)
    for ctype in ("text/html", "text/html; charset=utf-8"):
        rec, _ = parse_with(code, [common.decode_body(response(b, ctype))])
        check(rec is not None and (rec["title"], rec.get("authors_raw"), rec.get("publisher")) == (title, author, pub),
              f"{code} [{ctype}]", repr(rec and rec.get("title")))

print("4. 快取裡留著舊的亂碼頁:重抓一次;重抓還亂碼就略過,不寫亂碼進資料")
for code, (title, author, pub) in EXPECT.items():
    good = raw(code).decode("utf-8")
    for codec in ("cp866", "ptcp154"):
        bad = good.encode("utf-8").decode(codec)
        rec, calls = parse_with(code, [bad, good])
        check(rec is not None and rec["title"] == title and calls == [False, True],
              f"{code} {codec} 亂碼 → 重抓拿到正確頁", repr((rec and rec.get("title"), calls)))
        rec, calls = parse_with(code, [bad, bad])
        check(rec is None and calls == [False, True], f"{code} {codec} 重抓還是亂碼 → 略過",
              repr((rec and rec.get("title"), calls)))

print("5. unmojibake:正式庫那兩種亂碼還原得回來,正常字串不誤判")
for s in ("еҹәйҒ“ BOOKFINDER - жүӢи¶іжҲҗзӮәдёҖз”ҹзҡ„жңӢеҸӢ", "ч╛ЕхЛГя╝Оф╝пцБйцЦпхЭжуАБчСкщ║Чя╝ОцЬЧхПдшШн"):
    check(common.unmojibake(s) in ("基道 BOOKFINDER - 手足成為一生的朋友", "羅勃．伯恩斯坦、瑪麗．朗古蘭"),
          f"還原 {s[:8]}…", repr(common.unmojibake(s)))
for s in ("適度依賴：懂得示弱", "Douglas R. A. Hare", "Café Église", "Москва", "", "狄葛拉弗 (S. G. De Graaf)"):
    check(common.unmojibake(s) is None, f"不誤判 {s!r}", repr(common.unmojibake(s)))

print("6. 標頭明寫 ISO-8859-1／US-ASCII(多半是伺服器預設值)時不照單全收:跟舊行為一樣改猜,UTF-8 中文頁不整頁亂碼(小布 12/15 建議 1)")
_zh = "<html><head><title>測試</title></head><body>手足成為一生的朋友</body></html>".encode("utf-8")
for ctype in ("text/html; charset=ISO-8859-1", "text/html; charset=iso-8859-1", "text/html; charset=us-ascii"):
    html = common.decode_body(response(_zh, ctype))
    check("手足成為一生的朋友" in html, f"[{ctype}] UTF-8 中文頁照樣解對", repr(html[-40:]))
_big5 = "<html><head><title>x</title></head><body>天道書樓出版社</body></html>".encode("big5")
html = common.decode_body(response(_big5, "text/html; charset=big5"))
check("天道書樓出版社" in html, "[charset=big5] 標頭明寫非 latin-1 的 charset 照舊相信標頭", repr(html[-30:]))
_l1 = "<html><body>Café Église naïve</body></html>".encode("latin-1")
html = common.decode_body(response(_l1, "text/html; charset=ISO-8859-1"))
check("Café Église" in html, "[charset=ISO-8859-1] 真的 latin-1 頁仍解對", repr(html[-40:]))

print(f"結果：通過 {ok}、失敗 {ng}")
sys.exit(0 if ng == 0 else 1)
