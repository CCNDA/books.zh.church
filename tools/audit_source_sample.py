# -*- coding: utf-8 -*-
"""檢核點 4：隨機抽 100 本，回來源頁核對 5 欄（書名、作者、出版社、ISBN、出版日）。只讀，不改資料。
Asana 1220535272819387（檢核點 4「書目資料校對完成（抽樣錯誤率 <5%）」）

做法（第一版，機器先篩、人再判）
 1. 抽樣：從抽樣名單檔（tab 分隔：book_id、edition_id、source、source_url；由資料庫依來源分層抽好）讀
 2. 站上的值：公開 API  GET {site}/api/books/{id}（線上使用者看到的就是這份）
 3. 來源頁：polite_fetch（限速；只試一次，403／404 不重試），取整頁可見文字
 4. 每一欄看「站上的值在來源頁找不找得到」（去空白、標點、全半形後比）：
      ok＝找得到｜miss＝找不到（要人看）｜empty＝站上沒有值｜empty_but_page_has＝站上沒有、來源頁看起來有（要人看）
    這是不依賴各站解析器的比法：解析器寫錯時，重跑同一支解析器驗不出來。
 5. 來源頁抓不到（已下架、轉址到首頁、擋爬）另外一類，不算資料錯也不算對。
miss 不等於錯：書是跨書房合併的，書名／作者用的是第一個來源的寫法。所以 miss 的要人看過再判（結果檔留欄位給人填）。

用法：crawler/venv/bin/python tools/audit_source_sample.py <抽樣名單.tsv> <輸出資料夾> [--site https://books.zh.church]
"""
import argparse
import csv
import html
import json
import re
import sys
import unicodedata
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent / "crawler"))
from common import make_session, polite_fetch  # noqa: E402

CACHE = HERE.parent / "crawler" / "cache" / "audit_sample"
THROTTLE = (3.0, 5.0)
try:
    from opencc import OpenCC
    _S2T = OpenCC("s2tw").convert      # 衛理、微讀是簡體站，站上存的是轉成正體的字
except Exception:  # noqa: BLE001
    _S2T = None
PUB_TAIL = r"(出版社|出版有限公司|出版公司|出版|文化事業基金會|文化事業|文化|書房|書樓|有限公司|基金會|機構)$"


def norm(s) -> str:
    """去空白與標點、全形轉半形、轉小寫——只用來比「找不找得到」"""
    s = unicodedata.normalize("NFKC", str(s or ""))
    return re.sub(r"[\s\W_]+", "", s, flags=re.UNICODE).lower()


def page_text(raw: str) -> str:
    raw = re.sub(r"(?is)<(style|noscript)\b.*?</\1>", " ", raw)   # script 留著：基道把書目資料寫在 document.write 裡
    meta = " ".join(re.findall(r'(?is)<meta[^>]+content="([^"]*)"', raw))   # 有些站把書名、ISBN 放在 meta
    return html.unescape(re.sub(r"(?s)<[^>]+>", " ", raw) + " " + meta)


def split_people(s: str) -> list[str]:
    out = []
    for p in re.split(r"[、,，;；/／&]|\s+and\s+", s or ""):
        p = re.sub(r"[（(].*?[)）]", "", p).strip()
        p = re.sub(r"(編著|合著|主編|著|編|譯|等)$", "", p).strip()
        if p:
            out.append(p)
    return out


def date_found(d: str, text: str) -> bool:
    """站上 YYYY-MM-DD／YYYY-MM／YYYY；來源頁可能寫 2004/6、2004年6月、2004.06、民國93年6月"""
    m = re.match(r"(\d{4})(?:-(\d{2}))?", d or "")
    if not m:
        return False
    y, mo = int(m.group(1)), m.group(2)
    t = unicodedata.normalize("NFKC", text)
    for ys in (str(y), str(y - 1911)):
        if mo is None or mo == "00":
            if re.search(rf"(?<!\d){ys}(?!\d)", t):
                return True
        elif re.search(rf"(?<!\d){ys}\s*[-/.年]\s*0?{int(mo)}(?!\d)", t) or re.search(rf"(?<!\d){ys}{int(mo):02d}\d{{2}}(?!\d)", t):   # 也收 20240320
            return True
    return False


def check(book: dict, ed: dict, text: str) -> dict:
    if _S2T:
        text = text + " " + _S2T(text)      # 原文＋轉正體的都拿來找
    n = norm(text)
    digits = re.sub(r"[^0-9Xx]", "", unicodedata.normalize("NFKC", re.sub(r"(?<=\d)[-\s](?=\d)", "", text)))
    r = {}
    title = book.get("title") or ""
    r["書名"] = "ok" if norm(title) and norm(title) in n else "miss"
    if r["書名"] == "miss":   # 主書名（冒號、破折號、括號前）找得到算半對，交人看
        main = re.split(r"[:：\-—–（(]", title)[0]
        if len(norm(main)) >= 2 and norm(main) in n:
            r["書名"] = "miss_main_ok"
    people = split_people(book.get("author") or "")
    if not people:
        r["作者"] = "empty_but_page_has" if re.search(r"作\s*者\s*[:：]\s*\S", text) else "empty"
    else:
        hit = [p for p in people if norm(p) and norm(p) in n]
        r["作者"] = "ok" if hit else "miss"
    pub = ed.get("publisher_name") or book.get("publisher") or ""
    if not pub:
        r["出版社"] = "empty_but_page_has" if re.search(r"出\s*版\s*(社|者|商)?\s*[:：]\s*\S", text) else "empty"
    else:
        core = re.sub(PUB_TAIL, "", pub.strip())   # 「天恩出版社」來源頁只寫「天恩」也算對得上
        r["出版社"] = "ok" if norm(pub) in n or (len(norm(core)) >= 2 and norm(core) in n) else "miss"
    isbns = [i["value"] for i in ed.get("identifiers") or [] if i.get("type") in ("ISBN13", "ISBN10")]
    page_isbn = re.findall(r"(?<!\d)97[89]\d{10}(?!\d)", digits)
    if not isbns:
        r["ISBN"] = "empty_but_page_has" if page_isbn and re.search(r"ISBN", text, re.I) else "empty"
    else:
        r["ISBN"] = "ok" if any(i in digits for i in isbns) else "miss"
    d = ed.get("publish_date") or ""
    if not d:
        r["出版日"] = "empty_but_page_has" if re.search(r"出\s*版\s*(日期|年月|日|時間)\s*[:：]?\s*\d", text) else "empty"
    else:
        r["出版日"] = "ok" if date_found(d, text) else "miss"
    return r


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("sample")
    ap.add_argument("outdir")
    ap.add_argument("--site", default="https://books.zh.church")
    args = ap.parse_args()
    out = Path(args.outdir)
    out.mkdir(parents=True, exist_ok=True)
    session = make_session()
    rows = []
    for line in open(args.sample, encoding="utf-8"):
        bid, eid, src, url = (line.rstrip("\n").split("\t") + [""] * 4)[:4]
        if not bid.isdigit():
            continue
        row = {"book_id": bid, "edition_id": eid, "source": src, "source_url": url, "狀態": "", "書名": "", "作者": "", "出版社": "", "ISBN": "", "出版日": "",
               "站上書名": "", "站上作者": "", "站上出版社": "", "站上ISBN": "", "站上出版日": "", "人判": "", "備註": ""}
        try:
            api = polite_fetch(session, f"{args.site}/api/books/{bid}", CACHE, (0.3, 0.6), max_retries=1)
            book = json.loads(api)["data"]
        except Exception as e:  # noqa: BLE001
            row["狀態"] = "站上查不到（可能已下架）"
            row["備註"] = str(e).splitlines()[0][:80]
            rows.append(row)
            continue
        ed = next((e for e in book.get("editions") or [] if str(e.get("edition_id")) == eid), None)
        if ed is None:
            row["狀態"] = "站上這本書沒有這個版本了（可能被合併）"
            rows.append(row)
            continue
        row.update({"站上書名": book.get("title") or "", "站上作者": book.get("author") or "", "站上出版社": ed.get("publisher_name") or book.get("publisher") or "",
                    "站上ISBN": ",".join(i["value"] for i in ed.get("identifiers") or [] if i.get("type") in ("ISBN13", "ISBN10")), "站上出版日": ed.get("publish_date") or ""})
        try:
            raw = polite_fetch(session, ed.get("source_url") or url, CACHE, THROTTLE, max_retries=1)
        except Exception as e:  # noqa: BLE001
            row["狀態"] = "來源頁抓不到"
            row["備註"] = str(e).splitlines()[0][:80]
            rows.append(row)
            print(f"  {src} {bid} 來源頁抓不到：{row['備註']}", flush=True)
            continue
        text = page_text(raw)
        if len(norm(text)) < 200:
            row["狀態"] = "來源頁沒有內容（可能要跑 JavaScript）"
            rows.append(row)
            continue
        res = check(book, ed, text)
        row.update(res)
        bad = [k for k, v in res.items() if v in ("miss", "empty_but_page_has")]
        if res["書名"] == "miss" and res["ISBN"] in ("miss", "empty"):   # 書名、ISBN 都找不到：這一頁多半不是這本書
            row["狀態"] = "來源頁不是這本書（可能轉到首頁或已下架）"
        else:
            row["狀態"] = "要人看：" + "、".join(bad) if bad else ("五欄都對得上" if res["書名"] == "ok" else "要人看：書名（主書名對得上）")
        rows.append(row)
        print(f"  {src} {bid} {row['狀態']}", flush=True)
    with open(out / "audit_result.tsv", "w", encoding="utf-8-sig", newline="") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0].keys()), delimiter="\t")
        w.writeheader()
        w.writerows(rows)
    from collections import Counter
    c = Counter(re.sub(r"：.*", "", r["狀態"]) for r in rows)
    print(f"\n共 {len(rows)} 本")
    for k, v in c.most_common():
        print(f"  {v:3d} {k}")
    fc = Counter(k for r in rows for k in ("書名", "作者", "出版社", "ISBN", "出版日") if r[k] in ("miss", "empty_but_page_has"))
    print("  要人看的欄位：", dict(fc))


if __name__ == "__main__":
    main()
