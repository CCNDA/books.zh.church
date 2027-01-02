# -*- coding: utf-8 -*-
"""Tecman Christian Bookstore(新加坡)tecman.com.sg 爬蟲。v1(小霏 2026-12-18 草稿;12/22 加簡轉繁)

熊哥 12/18 TG 3769 選「照寫爬蟲每天跑」(票 1221580339963112)。

12/18 偵察結論(小霏實測,全店 1,419/1,419 頁):
 1. Wix 站,沒有公開 API。商品清單走 /store-products-sitemap.xml(每件有 <lastmod>)
    ⇒ 每日只抓 lastmod 比上次新的商品頁(state 記每件 lastmod)。
 2. 商品頁有 schema.org Product JSON-LD:name、sku(＝ISBN-13)、description、
    offers.price／availability。書目欄位(作者、出版社)沒有獨立欄位,作者多半寫在 name 裡。
 3. 全店約 96% 是英文書;華文只約 60 件。篩選(任一成立即入檔):
    ISBN 華文區(978-7／957／986／626／962／988)、name 標 Chinese／CUV／TCV／Bilingual、name 含漢字。
 4. ⚠️ 華文書 name 多為拼音(「HUN YIN DE YI YI TIMOTHY KELLER MEANING OF MARRIAGE」),
    商品頁上沒有中文書名 ⇒ name 原樣存 name_raw,title 只在含漢字時才填;
    純拼音者標 needs_zh_title=true,交 importer 只用 ISBN 合併既有書、新書不上架
    (中文書名另查後再補)。

每日增量(小芯 12/22 審 a53f0c5 擋項):已收過、lastmod 變了的商品 force 重抓(不吃快取),
並以 key＝pid|lastmod 寫一列 ⇒ 改價、缺貨會多一列;同一個 lastmod 重跑不重複寫。

robots.txt(小布 12/24 實查、小芯 12/26 複查):User-agent: * Allow: /,只擋 ?lightbox= ⇒ 商品頁與 sitemap 都可抓。

用法(在 crawler/ 目錄執行以取用 common.py):
  python3 tecman_crawler.py --probe
  python3 tecman_crawler.py            # 增量(只抓 lastmod 有變的)
  python3 tecman_crawler.py --full     # 全店重抓,不吃快取(約 1,419 頁,節流 2-3 秒,約 1 小時)
  python3 tecman_crawler.py --full --limit 20   # 試跑前 20 件;state 合併進舊的,不會只剩 20 筆
"""
from __future__ import annotations

import argparse
import json
import re
from datetime import datetime, timezone
from pathlib import Path

from common import _CC, JsonlWriter, make_session, polite_fetch, to_tw

BASE = "https://www.tecman.com.sg"
SITEMAP = BASE + "/store-products-sitemap.xml"
HERE = Path(__file__).parent
CACHE = HERE / "cache" / "tecman"
DATA = HERE / "data"
STATE = DATA / "tecman_lastmod.json"
THROTTLE = (2.0, 3.0)
SOURCE = "tecman"   # 小芯 12/22:book_detail.php 已登記「Tecman 書房(新加坡)」,照用
KEY_FIELD = "key"    # pid|lastmod:改價、缺貨多寫一列,importer 取每個 pid 最新那列(小芯 12/22 定)

ZH_PREFIX = ("9787", "978957", "978986", "978626", "978962", "978988")
ZH_NAME = re.compile(r"\bchinese\b|\bCUV\b|\bTCV\b|\bCNLT\b|bilingual", re.I)
HAN = re.compile(r"[一-鿿]")
# 商品名稱的簡繁標記(12/22 實測 60 件:SIMP 9、SIMPLIFIED 5、SIMPLIF 1、TRAD 4、TRADITIONAL 1、简体 1)
_SIMP = re.compile(r"\bSIMP(?:LIF\w*)?\b|简体|簡體", re.I)
_TRAD = re.compile(r"\bTRAD(?:ITIONAL)?\b|繁體|繁体", re.I)

session = make_session()


def fetch(url: str, force: bool = False) -> str:
    return polite_fetch(session, url, CACHE, THROTTLE, force=force)


def walk_sitemap() -> list[tuple[str, str]]:
    xml = fetch(SITEMAP, force=True)
    out = []
    for block in re.findall(r"<url>(.*?)</url>", xml, re.S):
        loc = re.search(r"<loc>([^<]+)</loc>", block)
        mod = re.search(r"<lastmod>([^<]+)</lastmod>", block)
        if loc and "/product-page/" in loc.group(1):
            out.append((loc.group(1), mod.group(1) if mod else ""))
    return out


def product_ld(html: str) -> dict | None:
    for m in re.finditer(r'<script type="application/ld\+json"[^>]*>(.*?)</script>', html, re.S):
        try:
            d = json.loads(m.group(1))
        except json.JSONDecodeError:
            continue
        if isinstance(d, dict) and d.get("@type") == "Product":
            return d
    return None


def isbn_of(s: str | None) -> str | None:
    d = re.sub(r"\D", "", s or "")
    return d if re.fullmatch(r"97[89]\d{10}", d) else None


def is_chinese(name: str, isbn: str | None) -> str | None:
    if HAN.search(name):
        return "han"
    if ZH_NAME.search(name):
        return "name_tag"
    if isbn and isbn.startswith(ZH_PREFIX):
        return "isbn_prefix"
    return None


def script_mark(name: str) -> bool | None:
    """商品名稱標了簡體回 True、繁體回 False;沒標或兩種都標回 None。"""
    simp, trad = bool(_SIMP.search(name)), bool(_TRAD.search(name))
    return simp if simp != trad else None


def apply_script(rec: dict) -> dict:
    """title 照 ccsg 規則轉繁(原文存 hans,name_raw 不動),再用名稱標記蓋過 is_hans。
    小芯 12/22:沒有 language 欄時 to_tw 用「有沒有轉到字」判斷,拼音書名轉不到字,
    簡體版會被當成不是簡體 ⇒ 名稱有 SIMP／TRAD 就以標記為準。"""
    to_tw(rec)
    mark = script_mark(rec.get("name_raw") or "")
    if mark is not None:
        rec["is_hans"] = mark
    return rec


def needs_refetch(state: dict, url: str, lastmod: str) -> bool:
    """已收過且 lastmod 變了才重抓;新上架照用快取(快取是第一次抓的,本來就是最新)。"""
    return url in state and state[url] != lastmod


def want_force(full: bool, state: dict, url: str, lastmod: str) -> bool:
    """--full 一律重抓(不吃快取);否則只重抓已收過且 lastmod 變了的。"""
    return full or needs_refetch(state, url, lastmod)


def load_state(path: Path) -> dict:
    return json.loads(path.read_text(encoding="utf-8")) if path.exists() else {}


def save_state(path: Path, state: dict) -> None:
    path.write_text(json.dumps(state, ensure_ascii=False), encoding="utf-8")


RETRY = "retry"   # state 裡的這個值=上次沒抓成功,下次一定重抓(不用空字串:sitemap 沒寫 lastmod 的商品也是空字串)


def final_state(old: dict, new: dict, full: bool, limit: int) -> dict:
    """要寫回的 state。--full --limit 只看過前 N 件:合併進舊 state,不然存檔只剩 N 筆、
    下次增量會把其他件全當新上架重讀(Asana 1221801827803904)。--full 不帶 --limit 才整份換新。"""
    if full and limit:
        return {**old, **new}
    return new


def build(url: str, lastmod: str, force: bool = False) -> dict | None:
    try:
        html = fetch(url, force=force)
    except RuntimeError as e:
        print(f"  [跳過,下次補抓] {url}:{e}", flush=True)
        return None
    ld = product_ld(html)
    if not ld:
        return None
    name = (ld.get("name") or "").strip()
    isbn = isbn_of(ld.get("sku"))
    why = is_chinese(name, isbn)
    if not why:
        return {"_skip": True}
    off = ld.get("offers") or {}
    rec = {
        "pid": url.rsplit("/", 1)[-1],
        "key": f"{url.rsplit('/', 1)[-1]}|{lastmod}",
        "item_no": (ld.get("sku") or "").strip() or None,
        "source": SOURCE,
        "source_url": url,
        "name_raw": name,
        "zh_reason": why,
        "needs_zh_title": not HAN.search(name),
        "lastmod": lastmod,
        "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "currency": "SGD",
    }
    if HAN.search(name):
        rec["title"] = name
    if isbn:
        rec["isbn"] = isbn
    if isinstance(off, dict):
        if off.get("price") not in (None, ""):
            rec["price_list"] = str(off["price"])
        if off.get("availability"):
            rec["availability"] = off["availability"].rsplit("/", 1)[-1]
    if ld.get("description"):
        rec["summary"] = ld["description"].strip()
    img = ld.get("image")
    if isinstance(img, list) and img and isinstance(img[0], dict):
        rec["cover_url"] = img[0].get("contentUrl")
    return apply_script(rec)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--probe", action="store_true")
    ap.add_argument("--full", action="store_true")
    ap.add_argument("--limit", type=int, default=0)
    args = ap.parse_args()
    if _CC is None:
        print("[警告] 未安裝 OpenCC,簡體書名將原樣入檔", flush=True)

    items = walk_sitemap()
    print(f"sitemap 商品 {len(items)} 件", flush=True)
    if args.probe:
        pick = [u for u in items if "huang-mo-gan-quan" in u[0] or "hun-yin" in u[0]][:2] or items[:2]
        for u, m in pick:
            print(json.dumps(build(u, m), ensure_ascii=False, indent=1)[:1000], flush=True)
        return

    DATA.mkdir(exist_ok=True)
    old_state = load_state(STATE)
    state = {} if args.full else dict(old_state)
    todo = [(u, m) for u, m in items if args.full or state.get(u) != m]
    print(f"待抓 {len(todo)} 件(lastmod 有變或新上架)", flush=True)
    writer = JsonlWriter(DATA / f"{SOURCE}_books.jsonl", key_field=KEY_FIELD)
    n_zh = n_seen = 0
    for u, m in todo:
        rec = build(u, m, force=want_force(args.full, state, u, m))
        if rec is None:
            # 重抓失敗(或頁面沒有商品資料):--full 時記成 RETRY。合併舊 state 時蓋掉舊值,
            # 下次增量才會再抓,而且因為網址還在 state 裡,會真的發請求、不吃舊快取(小鹿 1/2 審 1.34.1)
            if args.full:
                state[u] = RETRY
            continue
        n_seen += 1
        state[u] = m
        if not rec.get("_skip"):
            writer.write(rec)
            n_zh += 1
        if args.limit and n_seen >= args.limit:
            break
    save_state(STATE, final_state(old_state, state, args.full, args.limit))
    print(f"完成:看過 {n_seen} 件,華文入檔 {n_zh}", flush=True)


if __name__ == "__main__":
    main()
