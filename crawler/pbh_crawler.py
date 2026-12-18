# -*- coding: utf-8 -*-
"""人人書樓 PBH Book House(馬來西亞)peoplebookhouse.com.my 爬蟲。草稿 v1(小霏 2026-12-19)

Asana 1221582731865589。12/19 偵察結論(小霏實測):
 1. OpenCart。沒有 robots.txt、沒有 sitemap(404),沒有公開 API
    ⇒ 逐號列舉 index.php?route=product/product&product_id=N。
    12/19 實測 1–600:商品 496(＝站內空白搜尋 496)、不存在 104、被擋 0;最大 id 約 554。
    不存在的 id 回 HTTP 404 + 「Product not found」頁 —— 那是正常狀態,不是被擋。
    ⚠️ 停止條件只看 403/5xx/逾時;我第一次把 404 算失敗,前 20 號就誤停。
 2. 書目欄位在 #tab-description 內文,一行一個「標籤：值」:
      作者／编者、出版社、页数、出版日期、书号
    書號常是 ISBN-10(983-2114-95-6)⇒ 轉 13 碼要重算檢查碼;
    有 9 件書號欄填自家碼(MFB0057)或位數錯(98789881387806)⇒ 不合法就不填 isbn,原值留 isbn_raw。
 3. 書名取 <title>(頁面 <h1> 是站名「人人书楼」,不是書名)。
    書名常帶「 - 作者」或「: 規格」尾巴(「祂活著 : … - 莫家豪」),原樣存 name_raw,
    title 只去「 - 」後段且該段不含書名號;作者欄只有 164/496 有值,缺時用這段補 authors_raw_from_title。
 4. 內容以簡體為主(人人书楼出版有限公司自家出版 120 件)⇒ 整筆字形是簡體才 s2tw(同 cciusa 草稿,
    避免「范」被改「範」這類繁體人名誤轉)。
 5. Product Code(MB0077)是自家碼 → item_no;價格 RM。
 6. 12/19 對書目網:247 個 ISBN 已收 119、查無 128(51.8%)。

用法(需在 crawler/ 目錄執行以取用 common.py):
  python3 pbh_crawler.py --probe            # 抓 id 55 一筆看欄位
  nohup python3 pbh_crawler.py > logs/pbh.log 2>&1 &
  python3 pbh_crawler.py --gap 80           # 最後一筆有書後連續 80 個不存在就停

★ 不用 common.polite_fetch:它把 404 當連線錯誤重試 5 次(每個約 37 秒),
   這站 1–600 有 104 個不存在 id ⇒ 每輪多約 64 分鐘。小芯 12/19 定:不改 common.py(30 處在用),
   照 bappress_crawler._probe_category 自寫 fetch_product():404 不重試、429/5xx 退避、
   其他非 200 印出當不存在、200 才寫快取。12/19 實測不存在 id 回的是 HTTP 404(不是 200＋找不到頁)。
   測試:tests/test_pbh_fetch.py(假 session 數請求次數)。
⚠️ authors_raw_from_title 只是提示:聖經類「 - 」後段是出版者(「環球聖經公會」),不可直接當作者。
⚠️ 簡繁混寫的書名(「生命的球季-比赢更重要的事」)整筆判非簡體,不轉;字形不一致留給比對端。
"""
from __future__ import annotations

import argparse
import gzip
import html as htmlmod
import json
import random
import re
import time
from datetime import datetime, timezone
from pathlib import Path

from common import JsonlWriter, _cache_path, make_session

BASE = "https://www.peoplebookhouse.com.my"
PRODUCT = BASE + "/index.php?route=product/product&product_id={}"
HERE = Path(__file__).parent
CACHE = HERE / "cache" / "pbh"
DATA = HERE / "data"
THROTTLE = (2.0, 3.0)
SOURCE = "pbh"   # 小芯 12/19 定;顯示名稱「人人書樓（馬來西亞）」

try:
    from opencc import OpenCC
    _CC = OpenCC("s2tw")
    _T2S = OpenCC("t2s")
except ImportError:
    _CC = _T2S = None

session = make_session()

LABELS = {
    "作者": "authors_raw", "编者": "editors_raw", "編者": "editors_raw",
    "译者": "translators_raw", "譯者": "translators_raw",
    "出版社": "publisher_raw", "出版日期": "pub_date",
    "页数": "page_count", "頁數": "page_count",
    "书号": "isbn_raw", "書號": "isbn_raw", "ISBN": "isbn_raw",
}


def looks_hans(text: str) -> bool:
    if not (_CC and _T2S and text):
        return False
    return _T2S.convert(text) == text and _CC.convert(text) != text


def isbn13(raw: str | None) -> str | None:
    """書號轉 13 碼。★ 10 碼、13 碼都先驗檢查碼,不合格回 None(原值留 isbn_raw)。
    小芯 12/19 審查:不驗的話 ISBN-10 檢查碼錯也會被轉成「看起來合法」的 13 碼,
    匯入端用 ISBN 配對既有書,錯的書號可能把書併到別本上。"""
    d = re.sub(r"[^0-9Xx]", "", raw or "").upper()
    if len(d) == 13 and d[:3] in ("978", "979") and d.isdigit():
        chk = (10 - sum(int(x) * (1 if i % 2 == 0 else 3) for i, x in enumerate(d[:12])) % 10) % 10
        return d if chk == int(d[12]) else None
    if len(d) == 10 and d[:9].isdigit() and (d[9].isdigit() or d[9] == "X"):   # X 只能在最後一位
        total = sum((10 - i) * int(x) for i, x in enumerate(d[:9])) + (10 if d[9] == "X" else int(d[9]))
        if total % 11:
            return None
        body = "978" + d[:9]
        chk = (10 - sum(int(x) * (1 if i % 2 == 0 else 3) for i, x in enumerate(body)) % 10) % 10
        return body + str(chk)
    return None


FORBIDDEN = "__403__"   # fetch_product 遇 403 回這個;連續幾次算被擋由 crawl() 判斷


def fetch_product(pid: int, session=session, cache_dir: Path = CACHE, max_retries: int = 3) -> str | None:
    """抓一個 product_id。回 HTML;回 None 表示確定不存在。
    429/5xx 連 max_retries 次都失敗 → raise(★ 不可當成不存在,會靜默漏書;同 bappress 分類 33 的教訓)。"""
    url = PRODUCT.format(pid)
    cp = _cache_path(cache_dir, url, None)
    if cp.exists():
        return gzip.decompress(cp.read_bytes()).decode("utf-8", errors="replace")
    for attempt in range(1, max_retries + 1):
        time.sleep(random.uniform(*THROTTLE) * attempt)
        try:
            r = session.get(url, timeout=60)
        except Exception as e:   # requests.RequestException;測試用假 session 不帶 requests
            print(f"    [連線錯誤 {attempt}/{max_retries}] id={pid} → {e}", flush=True)
            continue
        if r.status_code == 404:
            return None                      # 確定不存在,不重試
        if r.status_code in (429, 500, 502, 503, 504):
            print(f"    [{r.status_code}] id={pid} 主機忙碌,退避重試 {attempt}/{max_retries}", flush=True)
            time.sleep(30 * attempt)
            continue
        if r.status_code == 403:
            print(f"    [HTTP 403] id={pid}", flush=True)
            return FORBIDDEN                 # 單次當不存在;連續 403 多半是被擋(Cloudflare),由 crawl() 停
        if r.status_code != 200:
            print(f"    [HTTP {r.status_code}] id={pid},視為不存在", flush=True)
            return None
        if not r.encoding or r.encoding.lower() == "iso-8859-1":
            r.encoding = r.apparent_encoding
        cp.parent.mkdir(parents=True, exist_ok=True)
        cp.write_bytes(gzip.compress(r.text.encode("utf-8")))
        return r.text
    raise RuntimeError(f"id={pid} 連 {max_retries} 次都失敗,停止本輪(不當成不存在),請稍後重跑")


def parse(pid: int, page: str) -> dict | None:
    if "Product not found" in page or "Product Code" not in page:
        return None
    body = re.sub(r"<script.*?</script>|<style.*?</style>", "", page, flags=re.S)
    m = re.search(r"<title>(.*?)</title>", body, re.S)
    name = htmlmod.unescape(m.group(1)).strip() if m else ""
    if not name:
        return None
    d = re.search(r'id="tab-description"(.*?)(?:id="tab-review"|$)', body, re.S)
    text = htmlmod.unescape(re.sub(r"<[^>]+>", "\n", d.group(1) if d else ""))
    f: dict = {}
    for line in text.splitlines():
        mm = re.match(r"\s*(作者|编者|編者|译者|譯者|出版社|出版日期|页数|頁數|书号|書號|ISBN)\s*[：:]\s*(.+?)\s*$", line)
        if mm:
            f.setdefault(LABELS[mm.group(1)], mm.group(2))
    code = re.search(r"Product Code:\s*([^<\n]+)", body)
    # 價格要取 Product Code 之後那個(頁首購物車也有「RM0.00」)
    after = body[code.end():] if code else body
    price = re.search(r"RM\s*([\d,]+\.\d{2})", after)
    rec: dict = {
        "pid": str(pid),
        "item_no": code.group(1).strip() if code else None,
        "source": SOURCE,
        "source_url": PRODUCT.format(pid),
        "name_raw": name,
        "title": name,
        "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "currency": "MYR",
    }
    # 「書名 - 作者」:後段沒有書名號才拆
    parts = name.rsplit(" - ", 1)
    if len(parts) == 2 and not re.search(r"[《》「」]", parts[1]):
        rec["title"] = parts[0].strip()
        if not f.get("authors_raw") and not f.get("editors_raw"):
            rec["authors_raw_from_title"] = parts[1].strip()
    for k in ("authors_raw", "editors_raw", "translators_raw", "publisher_raw", "pub_date", "isbn_raw"):
        if f.get(k):
            rec[k] = f[k]
    isbn = isbn13(f.get("isbn_raw"))
    if isbn:
        rec["isbn"] = isbn
    if f.get("page_count"):
        mm = re.search(r"\d+", f["page_count"])
        if mm:
            rec["page_count"] = mm.group(0)
    if price:
        rec["price_list"] = price.group(1).replace(",", "")
    keys = ("title", "authors_raw", "editors_raw", "translators_raw", "publisher_raw", "authors_raw_from_title")
    rec["is_hans"] = looks_hans("".join(rec.get(k) or "" for k in keys))
    if rec["is_hans"]:
        hans = {}
        for k in keys:
            v = rec.get(k)
            if v and _CC.convert(v) != v:
                hans[k] = v
                rec[k] = _CC.convert(v)
        if hans:
            rec["hans"] = hans
    return rec


def crawl(fetch, parse, write, max_id: int = 5000, gap: int = 80,
          forbid_limit: int = 5, parse_fail_limit: int = 20) -> dict:
    """逐號抓。回統計;遇到下列狀況 raise 讓整輪停,不當成「抓完了、只是書少」:
    ・連續 forbid_limit 個 403(多半被擋)
    ・連續 parse_fail_limit 個「200 但解析不了」(多半網站改版)
    小芯 12/19 審查:兩者原本都算進「不存在」,被擋或改版時會照 gap 安靜停掉、看起來正常。"""
    st = {"written": 0, "missing": 0, "forbidden": 0, "parse_fail": 0, "stopped_at": None}
    last_hit = run403 = run_pf = 0
    for pid in range(1, max_id + 1):
        page = fetch(pid)
        if page == FORBIDDEN:
            st["forbidden"] += 1
            run403 += 1
            if run403 >= forbid_limit:
                raise RuntimeError(f"連續 {run403} 個 403(到 id={pid}),多半被擋,停止本輪")
            continue
        run403 = 0
        if page is None:
            st["missing"] += 1
            if last_hit and pid - last_hit > gap:
                st["stopped_at"] = pid
                break
            continue
        rec = parse(pid, page)
        if rec is None:
            st["parse_fail"] += 1
            run_pf += 1
            if run_pf >= parse_fail_limit:
                raise RuntimeError(f"連續 {run_pf} 個 200 頁解析不了(到 id={pid}),網站可能改版,停止本輪")
            continue
        run_pf = 0
        last_hit = pid
        write(rec)
        st["written"] += 1
    return st


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--probe", action="store_true")
    ap.add_argument("--max-id", type=int, default=5000, help="上限;實際靠 --gap 提早停(12/19 最大 id 約 554)")
    ap.add_argument("--gap", type=int, default=80, help="最後一筆有書之後連續這麼多個不存在就停")
    args = ap.parse_args()

    if args.probe:
        print(json.dumps(parse(55, fetch_product(55) or ""), ensure_ascii=False, indent=1))
        return

    DATA.mkdir(exist_ok=True)
    writer = JsonlWriter(DATA / f"{SOURCE}_books.jsonl", key_field="pid")

    def write(rec):
        if rec["pid"] not in writer.seen:
            writer.write(rec)

    st = crawl(fetch_product, parse, write, max_id=args.max_id, gap=args.gap)
    print(f"完成:入檔 {st['written']}、不存在 {st['missing']}、403 {st['forbidden']}、"
          f"200 但解析不了 {st['parse_fail']}、停在 id={st['stopped_at']}(檔案累計 {len(writer.seen)})", flush=True)


if __name__ == "__main__":
    main()
