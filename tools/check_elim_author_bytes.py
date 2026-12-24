# -*- coding: utf-8 -*-
"""以琳作者欄「?」亂碼檢查（Asana 1221814234670299）：是以琳原頁就這樣，還是我們爬蟲解析時截斷？

用法（cora-lab，不寫資料庫、只讀以琳公開商品頁，每頁間隔 2.5 秒）：
  python3 tools/check_elim_author_bytes.py <tsv>
  tsv 每行：book_id<TAB>以琳 source_url<TAB>我們存的 extra.elim.authors_raw

對每一本：抓原始 HTML bytes，取 `作者 : <a ...>…</a>` 的連結文字（不經 BeautifulSoup、不解碼前處理），
跟我們存的值比：
  same      原頁 bytes 就是這個值（含 ASCII 0x3F「?」）→ 來源資料錯，不是爬蟲
  differ    原頁跟我們存的不一樣 → 爬蟲解析有問題（印出兩邊）
  gone      商品頁沒有作者欄或抓不到
結尾印各類筆數；有 differ 時 exit 1。
"""
import re
import sys
import time
import urllib.request

PAT = re.compile(rb"<p>\s*\xe4\xbd\x9c\xe8\x80\x85\s*:\s*<a [^>]*>([^<]*)</a>")   # 「作者」
UA = "Mozilla/5.0 (compatible; books.zh.church audit)"


def fetch(url: str) -> bytes:
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.read()


def main(path: str) -> int:
    counts = {"same": 0, "differ": 0, "gone": 0}
    rows = [l.rstrip("\n").split("\t") for l in open(path, encoding="utf-8") if l.strip()]
    for i, (book_id, url, stored) in enumerate(rows):
        if i:
            time.sleep(2.5)
        try:
            raw = fetch(url)
        except Exception as e:  # noqa: BLE001
            print(f"gone   {book_id} 抓不到：{e}")
            counts["gone"] += 1
            continue
        m = PAT.search(raw)
        if not m:
            print(f"gone   {book_id} 頁面沒有作者欄 {url}")
            counts["gone"] += 1
            continue
        src = m.group(1).decode("utf-8", "backslashreplace").strip()
        # 以琳有些頁 href 屬性本身被 ? 截斷、少了收尾引號（書目網 79677「釩?>」、80931「曾慶?>」）：連結文字前面會多出「'>」，
        # 瀏覽器顯示的是最後一個「'>」之後的字，跟著取
        src = src.split("'>")[-1].strip()
        kind = "same" if src == stored.strip() else "differ"
        counts[kind] += 1
        q = m.group(1).count(b"?")
        print(f"{kind:6} {book_id} 原頁「{src}」(0x3F×{q}) 我們存「{stored}」")
    print("合計", counts)
    return 1 if counts["differ"] else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
