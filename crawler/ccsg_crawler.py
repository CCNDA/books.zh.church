# -*- coding: utf-8 -*-
"""新加坡證主 cc-sg.org 爬蟲(單執行緒、節流 2-3 秒、快取續跑)。草稿 v2(小霏 2026-12-19;v1 加 s2tw 與簡繁標記,v2 照小芯審查:整欄簡體才轉、姓氏范、作者简介只收像人名的)

12/18 偵察結論(小霏實測):
 1. WordPress + WooCommerce。Store API 公開:/wp-json/wc/store/v1/products
    → 只列 364 件;wp-sitemap-posts-product-1.xml 列 578 件,另 214 件只在
    sitemap(多為缺貨/隱藏)⇒ 清單 = Store API ∪ sitemap,兩者都要走。
 2. 書目欄位只在商品頁「short-description」(作者／页数／国际书号／语文／出版),
    多數商品不寫 ISBN;ISBN 來源優先序:頁面「国际书号」> Store API
    global_unique_id > sku 本身是 978/979 13 碼。sku 多為自家代號(C060003)。
 3. 書名多為簡體,帶「(繁)／(繁体)／(简体中文/英文)」等版本標記;原樣入檔
    (name_raw),title 去掉結尾標記(strip_script_mark),再逐欄簡轉繁(to_tw)。
 4. 出版社幾乎不寫(578 件只 1 件有「出版」),publisher 預設留空,不硬填證主。
 5. 英文書(書名無中文字)與非書(無 ISBN 的紅包封／十字架／禮品)不進主檔,
    記進 data/ccsg_skipped.jsonl(skip_reason;小芯 12/19 試匯入,比照 ustiendao)。

用法(仿 graceph_crawler.py,需在 crawler/ 目錄執行以取用 common.py):
  python3 ccsg_crawler.py --probe
  nohup python3 ccsg_crawler.py > logs/ccsg.log 2>&1 &
  python3 ccsg_crawler.py --limit 30
"""
from __future__ import annotations

import argparse
import json
import re
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import unquote

from bs4 import BeautifulSoup

from common import JsonlWriter, _cache_path, make_session, polite_fetch

BASE = "https://cc-sg.org"
API_PRODUCTS = BASE + "/wp-json/wc/store/v1/products"
SITEMAP = BASE + "/wp-sitemap-posts-product-1.xml"
HERE = Path(__file__).parent
CACHE = HERE / "cache" / "ccsg"
DATA = HERE / "data"
THROTTLE = (2.0, 3.0)
PER_PAGE = 100
SOURCE = "ccsg"   # 小芯 12/18 定;顯示名稱在 app/lib/book_detail.php 對照表登記

try:
    from opencc import OpenCC
    _CC = OpenCC("s2tw")  # 照 wdbook_crawler.py:逐字轉台灣字形,簡體原文存 hans
except ImportError:
    _CC = None


_T2S = None
if _CC:
    _T2S = OpenCC("t2s")

_NAME_SEP = "、丶,，/／;；&＆ 　‧·・．.。("  # 人名分隔符＋譯名間隔號(「罗伯特‧范诺伊」「柯克.范土沃」,這站也用「。」)


def looks_hans(s: str | None) -> bool:
    """整欄是簡體才轉:t2s 不改(沒有繁體字)且 s2tw 會改(有簡體字)。
    ★ 已含繁體字的欄位不轉,否則「祕」會被 s2tw 改成「秘」(12/19 實測 578 筆中書名 3 筆)。
    ★ 逐欄判斷不逐筆:這站書名多簡體、作者多繁體,逐筆判斷會漏轉 70 本書名(12/19 實測)。"""
    return bool(_CC and s and _T2S.convert(s) == s and _CC.convert(s) != s)


def fix_surname_fan(orig: str, conv: str) -> str:
    """人名開頭的「范」不可轉「範」(OpenCC s2t／s2tw／s2twp／s2hk 都會轉錯)。
    用簡體原文判斷:原文該位置是「范」、且在欄首或分隔符後,轉完變「範」才改回。
    書名不套用(「模范→模範」是對的)。"""
    if len(orig) != len(conv):
        return conv
    out = list(conv)
    for i, ch in enumerate(orig):
        if ch == "范" and out[i] == "範" and (i == 0 or orig[i - 1] in _NAME_SEP):
            out[i] = "范"
    return "".join(out)


def s2t(s: str | None) -> str | None:
    """分類名稱等不入 hans 的欄位用;同樣只轉整欄簡體的。"""
    return _CC.convert(s) if looks_hans(s) else s


def to_tw(rec: dict) -> dict:
    """主欄位轉繁入庫,原文存 hans;設定 is_hans。(小芯 12/18:爬蟲端 s2tw、原文存 hans)"""
    hans: dict = {}
    for key in ("title", "authors_raw", "translators_raw", "publisher_raw", "language"):
        val = rec.get(key)
        if not looks_hans(val):
            continue
        conv = _CC.convert(val)
        if key in ("authors_raw", "translators_raw"):
            conv = fix_surname_fan(val, conv)
        if conv != val:
            hans[key] = val
            rec[key] = conv
    if hans:
        rec["hans"] = hans
    _lang = rec.get("language") or ""
    rec["is_hans"] = ("簡體" in _lang) if _lang else bool(hans)
    return rec


session = make_session()
session.headers["Accept"] = "application/json, text/html;q=0.9, */*;q=0.8"

LABELS: list[tuple[str, str]] = [
    ("authors_raw",   r"作\s*者(?:简介|簡介)?"),
    ("translators_raw", r"译\s*者|譯\s*者"),
    ("page_count",    r"页\s*数|頁\s*數"),
    ("isbn",          r"国际书号|國際書號|ISBN"),
    ("language",      r"语\s*文|語\s*文"),
    ("publisher_raw", r"出\s*版(?:社)?"),
]


def fetch(url: str, force: bool = False) -> str:
    return polite_fetch(session, url, CACHE, THROTTLE, force=force)


def norm_url(u: str) -> str:
    return unquote(u).replace("/zh/", "/").rstrip("/").lower()


def walk_api(force: bool = False, strict: bool = False) -> dict[str, dict]:
    """strict=True(每日新品用):任何一頁失敗就丟 RuntimeError。
    API 沒走完時,後面頁的書會被當成「只在 sitemap」、pid 改用網址 → 同一本書在主檔出現兩筆。"""
    out: dict[str, dict] = {}
    page = 1
    while True:
        try:
            data = json.loads(fetch(f"{API_PRODUCTS}?per_page={PER_PAGE}&page={page}", force=force))
        except (RuntimeError, json.JSONDecodeError) as e:
            print(f"[API] 第 {page} 頁失敗,停止(已收 {len(out)}):{e}", flush=True)
            if strict:
                raise RuntimeError(f"API 第 {page} 頁失敗") from e
            break
        if not data:
            break
        for p in data:
            out[norm_url(p["permalink"])] = p
        print(f"[API] 第 {page} 頁 {len(data)} 件,累計 {len(out)}", flush=True)
        if len(data) < PER_PAGE:
            break
        page += 1
    return out


def walk_sitemap() -> list[str]:
    xml = fetch(SITEMAP, force=True)
    return re.findall(r"<loc>([^<]+)</loc>", xml)


def parse_desc_lines(html: str) -> dict:
    soup = BeautifulSoup(html, "lxml")
    node = soup.select_one(".woocommerce-product-details__short-description")
    lines = [l.strip() for l in (node.get_text("\n") if node else "").splitlines() if l.strip()]
    out: dict = {}
    for i, line in enumerate(lines):
        for key, label in LABELS:
            if key in out:
                continue
            m = re.match(rf"(?:{label})[ \t　:：]*(.*)$", line)
            if m:
                val = m.group(1).strip(" \t　:：")
                if not val and key == "authors_raw" and i + 1 < len(lines):
                    nxt = lines[i + 1]   # 「作者简介」換行後才接人名
                    # ★ 下一行常是簡介內文(「潘朝伟牧师1951年出生于…」),像人名才收:≤30 字、沒有句讀。
                    #   不把「．」「.」「。」當句號:譯名「保羅．區普」、英文縮寫「G. I. Williamson」都用到;
                    #   這站還拿「。」當間隔號(「约拿单。威尔斯」,364 筆中 8 筆)
                    #   (12/19 實測 364 筆:簡介 13 筆全擋、人名 3 筆全收;原訂「≤12 字」會誤擋
                    #   「詹姆斯．杜布森 James Dobson」這類中英並列的人名)
                    if len(nxt) <= 30 and not re.search(r"[，,；;！!？?]", nxt):
                        val = nxt
                if val:
                    out[key] = val
    t = soup.select_one("h1.product_title")
    if t:
        out["_title"] = t.get_text(strip=True)
    sku = soup.select_one("[data-product_sku]")
    if sku:
        out["_sku"] = sku.get("data-product_sku", "")
    return out


_SCRIPT_MARK = re.compile(
    r"\s*[（(]\s*([^（）()]*?[简簡繁][^（）()]*?)\s*[）)]\s*$")
_MARK_OK = re.compile(r"^(?:[简簡繁]|体|體|字|中文|英文|[中英]|版|精装|精裝|平装|平裝|[/／、，, ])+$")   # 含「(中简、英文)」「(简中/英)」


def strip_script_mark(title: str) -> tuple[str, str | None]:
    """去掉書名「結尾」的簡繁版本標記,回 (書名, 標記內文)。小芯 12/19 試匯入:
    「進化論的聖像(簡)」「(不)可能的復和(簡體)」半形括號原本沒去乾淨。
    ★ 只動結尾:「(不)可能」的「(不)」是書名本身;括號內只能是簡繁／體／中文／英文／精平裝這類字,
      「(书+CD)」「（新版）」不動。半開全閉「(繁）」也認(這站常見)。"""
    m = _SCRIPT_MARK.search(title or "")
    if not m or not _MARK_OK.match(m.group(1)):
        return title, None
    return title[:m.start()].rstrip(), m.group(1)


_CJK = re.compile(r"[\u3400-\u9fff]")
# 非書:沒有 ISBN 且書名是這些品項(12/18 抓的 578 件實查:紅包封、木十字架、佳節禮品各 1)
# ★「十架」不算(「擁抱十架」是書),要「十字架」
_NONBOOK = re.compile(r"红包封|紅包封|十字架|礼品|禮品")
# 期刊:沒有 ISBN 且書名寫雜誌／期刊／季刊／月刊／週刊,或「第 N 期」(12/19 實查 578 件:新桥杂志 第28期、新桥-第九期)
# ★ 只有刊名沒期數的「新桥之友」不擋(分類是宣教／布道,不確定是雜誌)
_PERIODICAL = re.compile(r"杂志|雜誌|期刊|季刊|月刊|周刊|週刊|第\s*[0-9一二三四五六七八九十百]+\s*期")


def skip_reason(rec: dict) -> str | None:
    """不收的原因,收就回 None。比照 ustiendao:記進 ccsg_skipped.jsonl,不進主檔。
    ・no_zh:書名沒有任何中文字 → 英文書(書目網是華文書目),有 ISBN 也不收
    ・not_book:沒有 ISBN 且書名是紅包封／十字架／禮品 → 非書
    ・periodical:沒有 ISBN 且書名是雜誌／期刊或「第 N 期」→ 期刊(小芯 12/19 試匯入第二輪)
      (沒有 ISBN 的中文書 578 件裡有 433 件,多是真的書,所以不能只看 ISBN)"""
    title = rec.get("title") or ""
    if not _CJK.search(title):
        return "no_zh"
    if not rec.get("isbn") and _NONBOOK.search(title):
        return "not_book"
    if not rec.get("isbn") and _PERIODICAL.search(title):
        return "periodical"
    return None


def isbn_of(*cands: str) -> str | None:
    for c in cands:
        s = re.sub(r"[^0-9Xx]", "", c or "").upper()
        if len(s) == 13 and s[:3] in ("978", "979"):
            return s
        if len(s) == 10:
            return s
    return None


_POSTID = re.compile(r"<body[^>]*\bclass=\"[^\"]*\bpostid-(\d+)")


def page_postid(html: str) -> str | None:
    """商品頁 <body class="... postid-57049 ..."> 就是 API 的商品 id(小布 12/19 實查)。
    ⚠️ 不能用 data-product_id:同一頁有好幾個,是「相關商品」的 id。
    沒有 → 不是商品頁(維護頁、驗證頁、改版)。"""
    m = _POSTID.search(html)
    return m.group(1) if m else None


def build(url: str, prod: dict | None) -> dict | None:
    try:
        html = fetch(url)
    except RuntimeError as e:
        print(f"  [跳過,下次補抓] {url}:{e}", flush=True)
        return None
    f = parse_desc_lines(html)
    name = BeautifulSoup((prod or {}).get("name") or f.get("_title") or "", "lxml").get_text().strip()
    if not name:
        return None
    sku = ((prod or {}).get("sku") or f.get("_sku") or "").strip()
    rec: dict = {
        # 只在 sitemap 的書也用商品 id(頁面 postid):缺貨→補貨回到 API 時 pid 不會換(小布 12/19 審查)
        "pid": str((prod or {}).get("id") or page_postid(html) or norm_url(url)),
        "item_no": sku or None,
        "source": SOURCE,
        "source_url": url,
        "title": strip_script_mark(name.strip(" 《》"))[0],   # 結尾簡繁標記去掉,原樣留 name_raw(小芯 12/19)
        "name_raw": name,
        "in_store_api": prod is not None,
        "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "currency": "SGD",
    }
    isbn = isbn_of(f.get("isbn"), (prod or {}).get("global_unique_id"),
                   sku if re.fullmatch(r"97[89]\d{10}", sku) else "")
    if isbn:
        rec["isbn"] = isbn
    for k in ("authors_raw", "translators_raw", "language", "publisher_raw"):
        if f.get(k):
            rec[k] = f[k]
    if f.get("page_count"):
        m = re.search(r"\d+", f["page_count"])
        if m:
            rec["page_count"] = m.group(0)
    if prod:
        pr = prod.get("prices") or {}
        unit = int(pr.get("currency_minor_unit") or 0)
        if pr.get("price"):
            rec["price_list"] = str(int(pr["price"]) / 10 ** unit)
        imgs = prod.get("images") or []
        if imgs:
            rec["cover_url"] = imgs[0].get("src")
        rec["categories"] = [{"code": str(c["id"]), "path": s2t(c["name"])} for c in prod.get("categories") or []]
    to_tw(rec)
    return rec


def _seen_urls(*paths: Path) -> set[str]:
    """主檔＋skipped 裡已經有的 source_url(正規化)。只在 sitemap 的書抓頁面前不知道商品 id,先用網址判斷看過沒。"""
    out: set[str] = set()
    for path in paths:
        if not path.exists():
            continue
        with path.open(encoding="utf-8") as fh:
            for line in fh:
                try:
                    u = json.loads(line).get("source_url")
                except json.JSONDecodeError:
                    continue
                if u:
                    out.add(norm_url(u))
    return out


def collect_new(writer, cap: int = 300, dry_run: bool = False) -> list[dict] | None:
    """每日新品(new_arrivals.py --source ccsg 呼叫):重抓商品 API 與 sitemap,只做主檔和 skipped 都沒見過的書。

    - 一輪最多 cap 本(其餘下一輪接著做);第一次全量先在主機另外跑 `python3 ccsg_crawler.py`。
    - 商品 API 任何一頁失敗 → 回 None(沒走完會把 API 的書當成只在 sitemap、換 pid 重複入檔)。
    - sitemap 0 頁 → 回 None(站方改版或被擋,不能當成「沒新書」)。
    - 非書(skip_reason)記進 skipped,不然每天重抓。
    - 這輪每一本都抓不到 → 回 None(不能記成「成功、0 本」)。
    """
    try:
        api = walk_api(force=True, strict=True)
        urls = walk_sitemap()
    except RuntimeError as e:
        print(f"[ccsg] 商品 API／sitemap 抓不到,視為失敗:{e}", flush=True)
        return None
    if not urls:
        print("[ccsg] sitemap 0 頁 —— 站方可能改版或擋了,視為失敗", flush=True)
        return None
    sk = JsonlWriter(DATA / f"{SOURCE}_skipped.jsonl", key_field="pid")
    fresh: list[dict] = []
    tried = errors = 0
    try:
        only_sm = [u for u in urls if norm_url(u) not in api]
        seen_u = _seen_urls(writer.path, sk.path)
        # API 的書看商品 id;只在 sitemap 的看網址(sitemap 與 API 網址字串相同,小布實查 578 筆)
        todo = [(p["permalink"], p) for p in api.values()
                if not writer.has(str(p["id"])) and not sk.has(str(p["id"]))]
        todo += [(u, None) for u in only_sm if norm_url(u) not in seen_u]
        print(f"[ccsg] API {len(api)}、只在 sitemap {len(only_sm)}、還沒看過 {len(todo)}、這輪做 {min(cap, len(todo))}", flush=True)
        for u, p in todo[:cap]:
            tried += 1
            try:
                html = fetch(u)   # 先抓一次分出「抓不到」;build() 再讀同一份快取
            except RuntimeError as e:
                print(f"  [跳過,下次補抓] {u}:{e}", flush=True)
                errors += 1
                continue
            postid = page_postid(html)
            if not postid:
                # 200 但不是商品版面(維護頁、驗證頁、改版)→ 當抓不到,不記 skipped(記了就永遠不再抓)。
                # polite_fetch 200 就寫快取 → 要刪掉,不然下一輪讀到同一份維護頁、永遠補不到(小布 12/19 複審)
                _cache_path(CACHE, u, None).unlink(missing_ok=True)
                print(f"  [跳過,下次補抓] {u}:頁面沒有商品版面(postid),已刪快取", flush=True)
                errors += 1
                continue
            rec = build(u, p)
            if not rec:
                # 商品頁卻沒書名 → 記 skipped,不然每天重抓
                if not dry_run:
                    sk.write({"pid": str((p or {}).get("id") or postid), "source_url": u,
                              "title": None, "reason": "no_title"})
                continue
            why = skip_reason(rec)
            if why:
                if not dry_run:
                    sk.write({"pid": rec["pid"], "source_url": rec["source_url"],
                              "title": rec["title"], "reason": why})
                continue
            if dry_run:
                fresh.append(rec)
            elif writer.write(rec):
                fresh.append(rec)
    finally:
        sk.close()
    if tried and errors == tried and not fresh:
        print(f"[ccsg] 這輪 {tried} 本全部抓不到,視為失敗", flush=True)
        return None
    return fresh


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--probe", action="store_true")
    ap.add_argument("--limit", type=int, default=0)
    args = ap.parse_args()

    api = walk_api()
    urls = walk_sitemap()
    only_sm = [u for u in urls if norm_url(u) not in api]
    print(f"API {len(api)} 件;sitemap {len(urls)} 件,其中只在 sitemap {len(only_sm)}", flush=True)

    if _CC is None:
        print("[警告] 未安裝 OpenCC,簡體欄位將原樣入檔", flush=True)
    if args.probe:
        samples = [(p["permalink"], p) for p in list(api.values())[:2]] + [(u, None) for u in only_sm[:2]]
        for u, p in samples:
            print(json.dumps(build(u, p), ensure_ascii=False, indent=1)[:1200], flush=True)
        return

    DATA.mkdir(exist_ok=True)
    writer = JsonlWriter(DATA / f"{SOURCE}_books.jsonl", key_field="pid")
    skipped = JsonlWriter(DATA / f"{SOURCE}_skipped.jsonl", key_field="pid")
    todo = [(p["permalink"], p) for p in api.values()] + [(u, None) for u in only_sm]
    done = 0
    for u, p in todo:
        rec = build(u, p)
        if not rec:
            continue
        why = skip_reason(rec)
        if why:
            if rec["pid"] not in skipped.seen:
                skipped.write({"pid": rec["pid"], "source_url": rec["source_url"],
                               "title": rec["title"], "reason": why})
            continue
        if rec["pid"] not in writer.seen:
            writer.write(rec)
            done += 1
        if args.limit and done >= args.limit:
            break
    print(f"完成:本次入檔 {done}(檔案累計 {len(writer.seen)})", flush=True)


if __name__ == "__main__":
    main()
