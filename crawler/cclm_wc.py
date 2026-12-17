# -*- coding: utf-8 -*-
"""橄欖華宣 cclm.com.tw 新站（2026-12 起：WordPress＋WooCommerce）的清單與商品頁解析。

背景：2026-11-03 站方暫停營運做資安維護；12/3 恢復時整站換了平台——
  舊：自建商城，/product/{數字 id}、/{中文分類}?page=N（舊爬蟲 cclm_crawler.py 的 8/19 偵察）
  新：WooCommerce，/product/{書名 slug}、/product-category/書籍/…；舊網址 307 轉到 /shop/
所以清單改讀 WooCommerce 商店 API（公開、不用金鑰），明細才抓商品頁。Asana 1221123310163357。

12/3 偵察：
 1. 清單：GET /wp-json/wc/store/v1/products?category={id}&per_page=100&page=N&orderby=date&order=desc
    標頭 X-WP-Total／X-WP-TotalPages；每件有 id、name、slug、permalink、sku（＝商品貨號）、prices、images、
    categories（一書多分類全列）、is_in_stock、description（內容簡介，HTML）。沒有 ISBN、作者、出版社。
 2. 分類：GET /wp-json/wc/store/v1/products/categories?per_page=100&page=N（共 168 個；頂層 書籍 id 19、聖經 id 34）
 3. 商品頁（HTML）：標題下方「商品貨號：／作者：／譯者：／出版社：」；「詳細資料」表格有 ISBN、新品日期、材質、尺寸、重量。
    價格：有折扣時畫面是「原始價格／目前價格」，API 的 prices 不一定反映 → 現價以商品頁為準。
 4. 範圍沿用舊爬蟲：只抓「書籍」「聖經」兩枝；電子書專區、文具／禮品、節期與各月專案不抓。

這支只負責「抓與解析」，不寫資料庫；輸出欄位沿用舊爬蟲的紀錄格式（pid 改成新站的商品 id）。
"""
from __future__ import annotations

import json
import re
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import unquote

from bs4 import BeautifulSoup

from common import make_session, polite_fetch

BASE = "https://www.cclm.com.tw"
API = BASE + "/wp-json/wc/store/v1"
HERE = Path(__file__).parent
CACHE = HERE / "cache" / "cclm_wc"
THROTTLE = (2.0, 3.0)
ROOT_CATS = {19: "書籍", 34: "聖經"}          # 12/3 快照；站方改分類時 probe 會提醒

session = make_session()


def fetch(url: str, force: bool = False) -> str | None:
    try:
        return polite_fetch(session, url, CACHE, THROTTLE, force=force)
    except RuntimeError as e:
        print(f"  [抓取失敗] {url} → {str(e).splitlines()[0]}", flush=True)
        return None


# ── 1. 分類樹 ────────────────────────────────────────────────

def load_categories(force: bool = False) -> dict[int, dict]:
    """id → {id, name, parent, count, path}；path 是「書籍 > 研經與註釋 > …」。"""
    cats: dict[int, dict] = {}
    page = 1
    while True:
        txt = fetch(f"{API}/products/categories?per_page=100&page={page}", force=force)
        if txt is None:
            break
        rows = json.loads(txt)
        for c in rows:
            cats[int(c["id"])] = {"id": int(c["id"]), "name": c["name"], "parent": int(c.get("parent") or 0),
                                  "count": int(c.get("count") or 0)}
        if len(rows) < 100:
            break
        page += 1
    for c in cats.values():
        names, cur, guard = [c["name"]], c, 0
        while cur["parent"] and cur["parent"] in cats and guard < 10:
            cur = cats[cur["parent"]]
            names.append(cur["name"])
            guard += 1
        c["path"] = " > ".join(reversed(names))
        c["root"] = cur["id"]
    return cats


# ── 2. 清單（商店 API）──────────────────────────────────────

def list_page(cat_id: int, page: int, force: bool = False) -> list[dict] | None:
    txt = fetch(f"{API}/products?category={cat_id}&per_page=100&page={page}&orderby=date&order=desc", force=force)
    if txt is None:
        return None
    try:
        rows = json.loads(txt)
    except ValueError:
        print(f"  [清單不是 JSON] 分類 {cat_id} 第 {page} 頁", flush=True)
        return None
    return rows if isinstance(rows, list) else None


def walk_list(cat_id: int, force: bool = False, stop_on_seen: set[str] | None = None, max_pages: int = 60) -> list[dict]:
    """某個頂層分類的全部商品（新→舊）。stop_on_seen：整頁都見過就停（每日增量）。"""
    out: list[dict] = []
    for page in range(1, max_pages + 1):
        rows = list_page(cat_id, page, force=force)
        if not rows:
            break
        out.extend(rows)
        if stop_on_seen is not None and all(str(r["id"]) in stop_on_seen for r in rows):
            break
        if len(rows) < 100:
            break
    return out


def collect(force_lists: bool = False, stop_on_seen: set[str] | None = None) -> dict[str, dict]:
    """pid → 清單上的那一筆（兩個頂層分類合併；同一件出現在兩邊只留一筆）。"""
    items: dict[str, dict] = {}
    for cid, name in ROOT_CATS.items():
        rows = walk_list(cid, force=force_lists, stop_on_seen=stop_on_seen)
        print(f"[清單] {name}：{len(rows)} 件", flush=True)
        for r in rows:
            items.setdefault(str(r["id"]), r)
    return items


# ── 3. 商品頁解析 ────────────────────────────────────────────

_COLONS = "\uff1a:\u2236"
_HEAD_LABELS = ("商品貨號", "作者", "譯者", "繪者", "編者", "出版社", "出版日期", "頁數")
_HEAD_SPLIT = re.compile(r"(" + "|".join(_HEAD_LABELS) + r")\s*[" + _COLONS + r"]")
_HEAD_STOP = re.compile(r"優惠價|原始價格|目前價格|NT\s*\$?|加入購物車|數量|庫存|已售完")
_BINDING_RE = re.compile("裝|皮|線圈|騎馬釘|膠|布面|盒")
_TABLE_KEYS = {"ISBN": "isbn", "EAN": "ean", "新品日期": "listed_date", "材質": "binding", "裝訂": "binding",
               "尺寸": "dimensions", "重量": "weight", "頁數": "page_count", "出版日期": "publish_date",
               "語言": "language", "系列": "series", "作者": "authors_raw", "譯者": "translators_raw", "出版社": "publisher"}


def _digits(s: str | None) -> str:
    return "".join(ch for ch in (s or "") if ch.isdigit() or ch in "Xx").upper()


def norm_isbn(s: str | None) -> str | None:
    """只收檢查碼正確的 ISBN：13 碼要 978／979 開頭，10 碼要過 ISBN-10 檢查碼。
    站方 ISBN 欄也會填別的東西（12/4 實看：471 開頭的商品條碼 265 筆、內部編號 20 筆、少幾碼的 2 筆），那些不算 ISBN。"""
    d = _digits(s)
    if len(d) == 13 and d.isdigit() and d[:3] in ("978", "979"):
        return d if sum(int(c) * (1 if k % 2 == 0 else 3) for k, c in enumerate(d)) % 10 == 0 else None
    if len(d) == 10 and d[:9].isdigit():
        total = sum(int(c) * (10 - k) for k, c in enumerate(d[:9])) + (10 if d[9] == "X" else int(d[9]))
        return d if total % 11 == 0 else None
    return None


def norm_ean(s: str | None) -> str | None:
    """13 碼、檢查碼正確、但不是 978／979 的商品條碼（聖經、禮品常見）。"""
    d = _digits(s)
    if len(d) == 13 and d.isdigit() and d[:3] not in ("978", "979") and sum(int(c) * (1 if k % 2 == 0 else 3) for k, c in enumerate(d)) % 10 == 0:
        return d
    return None


def clean_person(s: str | None) -> str | None:
    if not s:
        return None
    s = re.sub(r"\s+", " ", s).strip(" ,，、/／;；")
    return s or None


_CJK = "\u3400-\u9fff"
_ALIAS_PAREN_NEXT = re.compile(rf"\s*[（(][^（()）{_CJK}]*[)）]\s*(?=[{_CJK}])")   # （英文原名）後面緊接下一位中文名
_ALIAS_PAREN = re.compile(rf"\s*[（(][^（()）{_CJK}]*(?:[)）]|$)")                 # （英文原名），含站方截斷、沒有右括號的
_ALIAS_TAIL = re.compile(rf"^(.*[{_CJK}])\s+[A-Za-z][A-Za-z0-9 &.,'’\-]*$")       # 中文名後面空一格接英文原名
_PERSON_SEP = re.compile(r"([、，;；/／])")


def strip_latin_alias(s: str | None) -> str | None:
    """新站的作者常寫成「史百克 T.Austin-Sparks」「迪亞哥．戈佐（Diego Goso）」——中文名後面掛英文原名。
    書目網跨書房比對用「書名＋第一作者」，別家只寫中文名，帶著英文原名就對不上、會長出重複書
    （2026-12-05 開發庫預演：150 本「新書」有 44 本站上其實已經有）。
    所以有中文名時只留中文名；整串只有英文（沒有中文名）的原樣不動。原字串另外存在 authors_orig。
    半形逗號不當分隔（英文原名裡會有 "Jr., "）。"""
    if not s or not re.search(rf"[{_CJK}]", s) or not re.search(r"[A-Za-z]{2,}", s):
        return s
    t = _ALIAS_PAREN_NEXT.sub("、", s)
    t = _ALIAS_PAREN.sub("", t)
    parts = _PERSON_SEP.split(t)
    for i in range(0, len(parts), 2):
        seg = parts[i].strip()
        m = _ALIAS_TAIL.match(seg)
        parts[i] = m.group(1).strip() if m else seg
    out = "".join(parts).strip(" ,，、/／;；")
    return out if re.search(rf"[{_CJK}]", out) else s


def _amount(text: str | None) -> str | None:
    if not text:
        return None
    m = re.search(r"\d[\d,]*(?:\.\d+)?", text)
    return m.group(0).replace(",", "") if m else None


def html_to_text(html: str | None) -> str | None:
    if not html:
        return None
    t = BeautifulSoup(html, "lxml").get_text("\n", strip=True)
    t = re.sub(r"\n{3,}", "\n\n", t).strip()
    return t or None


def parse_head(text: str) -> dict:
    """標題下方那一段「商品貨號：…作者：…譯者：…出版社：…」→ dict。"""
    text = re.sub(r"\s+", " ", text)
    parts = _HEAD_SPLIT.split(text)
    out: dict = {}
    for i in range(1, len(parts) - 1, 2):
        label, val = parts[i], parts[i + 1]
        val = _HEAD_STOP.split(val)[0].strip(" |｜")
        if val and label not in out:
            out[label] = val[:200]
    return out


def parse_table(soup: BeautifulSoup) -> dict:
    """「詳細資料」（12/3 實看是 dl.cclm-product-extended-details 的 dt／dd；也收 WooCommerce 標準的屬性表）→ {欄位: 值}，同時回原文存證。"""
    out: dict = {}
    raw: list[str] = []
    pairs: list[list[str]] = []
    for dt in soup.select("dl.cclm-product-extended-details dt, dl.woocommerce-product-attributes dt"):
        dd = dt.find_next_sibling("dd")
        if dd is not None:
            pairs.append([dt.get_text(" ", strip=True), dd.get_text(" ", strip=True)])
    for tr in soup.select("table.woocommerce-product-attributes tr, table.shop_attributes tr"):
        pairs.append([c.get_text(" ", strip=True) for c in tr.find_all(["th", "td"])])
    for cells in pairs:
        if len(cells) < 2:
            continue
        label = cells[0].strip(" " + _COLONS)
        val = re.sub(r"\s+", " ", cells[1]).strip()
        if not label or not val or len(label) > 12:
            continue
        raw.append(f"{label}：{val}")
        key = _TABLE_KEYS.get(label)
        if key and key not in out:
            out[key] = val[:200]
    if raw:
        out["_raw"] = "\n".join(raw)[:1500]
    return out


def parse_prices(soup: BeautifulSoup) -> tuple[str | None, str | None]:
    """(定價, 現價)。WooCommerce：<p class="price"><del>原價</del><ins>現價</ins></p>；沒折扣時只有一個金額。"""
    box = soup.select_one('div.cclm-product-details__row[data-cclm-detail-key="price"] .cclm-product-details__value, div.summary p.price, .summary .price, p.price')
    if box is None:
        return None, None
    old_el, new_el = box.select_one("del"), box.select_one("ins")
    old = _amount(old_el.get_text(" ", strip=True) if old_el else None)
    new = _amount(new_el.get_text(" ", strip=True) if new_el else None)
    if old is None and new is None:
        amounts = [_amount(a.get_text(" ", strip=True)) for a in box.select(".amount, bdi")]
        amounts = [a for a in amounts if a]
        if amounts:
            old = amounts[0]
            new = amounts[-1] if len(set(amounts)) > 1 else None
    return (old or new), (new if old and new else None)


def _squash(text: str) -> str:
    """比書名用：全半形統一、去掉空白與標點、轉小寫。"""
    import unicodedata
    return "".join(ch for ch in unicodedata.normalize("NFKC", text).lower() if ch.isalnum())


def parse_product(item: dict, cats: dict[int, dict], html: str | None = None, retried: bool = False) -> dict | None:
    """item：清單 API 的那一筆。html 不給就自己抓商品頁。"""
    pid = str(item["id"])
    url = item["permalink"]
    if html is None:
        html = fetch(url, force=retried)
    if html is None:
        return None
    soup = BeautifulSoup(html, "lxml")
    h1 = soup.select_one("h1.product_title, h1")
    h1_text = " ".join(h1.get_text(" ", strip=True).split()) if h1 else ""
    api_name = " ".join(BeautifulSoup(item.get("name") or "", "lxml").get_text(" ", strip=True).split())
    # 書名以清單 API 為準。商品頁的 h1 跟 API 的名稱對不上，表示抓到的不是這件商品的頁
    # （12/4 實看：組合商品 17529 的網址回來的是商店首頁，h1 是「Shop」）→ 那一頁的內容整個不用，只留 API 給的欄位
    name = api_name or h1_text
    if not name:
        return None
    page_mismatch = bool(api_name and h1_text and _squash(api_name) != _squash(h1_text))
    if page_mismatch:
        soup = BeautifulSoup("", "lxml")

    rec: dict = {
        "pid": pid,
        "source": "cclm",
        "source_url": url,
        "title": re.sub(r"\s+", " ", BeautifulSoup(name, "lxml").get_text(" ", strip=True)).strip(),
        "is_ebook": False,
        "currency": "TWD",
        "page_mismatch": h1_text if page_mismatch else None,
        "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    }
    sku = (item.get("sku") or "").strip()

    head = {}
    for row in soup.select("div.cclm-product-details__row"):
        lab, val = row.select_one(".cclm-product-details__label"), row.select_one(".cclm-product-details__value")
        if lab is None or val is None or row.get("data-cclm-detail-key") == "price":
            continue
        k = lab.get_text(" ", strip=True).strip(" " + _COLONS)
        v = re.sub(r"\s+", " ", val.get_text(" ", strip=True)).strip()
        if k in _HEAD_LABELS and v and k not in head:
            head[k] = v[:200]
    if not head:                               # 版型改了的退路：整段文字用「標籤＋冒號」切
        summary_el = soup.select_one("div.summary, .entry-summary")
        head = parse_head(summary_el.get_text(" ", strip=True) if summary_el else soup.get_text(" ", strip=True)[:4000])
    table = parse_table(soup)

    item_no = head.get("商品貨號") or sku
    if item_no:
        rec["item_no"] = item_no[:30]
    isbn = norm_isbn(table.get("isbn")) or norm_isbn(table.get("ean")) or (norm_isbn(sku) if re.fullmatch(r"97[89]\d{10}", sku) else None)
    if isbn:
        rec["isbn"] = isbn
    else:
        raw_code = (table.get("isbn") or table.get("ean") or "").strip()
        ean = norm_ean(raw_code)
        if ean:
            rec["ean"] = ean
        elif raw_code:
            rec["isbn_raw"] = raw_code[:40]      # 站方 ISBN 欄填了東西但不是合法 ISBN／條碼：原樣留著給人看，不拿去比對
    authors = clean_person(head.get("作者") or table.get("authors_raw"))
    if authors:
        rec["authors_raw"] = strip_latin_alias(authors)
        if rec["authors_raw"] != authors:
            rec["authors_orig"] = authors          # 站方原字串（含英文原名）留著，不拿去比對
    tr = clean_person(head.get("譯者") or table.get("translators_raw"))
    if tr:
        rec["translators_raw"] = strip_latin_alias(tr)
        if rec["translators_raw"] != tr:
            rec["translators_orig"] = tr
    il = clean_person(head.get("繪者"))
    if il:
        rec["illustrators_raw"] = il
    pub = head.get("出版社") or table.get("publisher")
    if pub:
        rec["publisher"] = pub
    pc = head.get("頁數") or table.get("page_count")
    if pc:
        m = re.search(r"[\d,]+", pc)
        if m:
            rec["page_count"] = m.group(0).replace(",", "")
    pd = head.get("出版日期") or table.get("publish_date")
    if pd:
        m = re.search(r"(\d{4})\D?(\d{1,2})?\D?(\d{1,2})?", pd)
        if m:
            rec["publish_date"] = (m.group(1) + (f"-{int(m.group(2)):02d}" if m.group(2) else "")
                                   + (f"-{int(m.group(3)):02d}" if m.group(2) and m.group(3) else ""))
    for key in ("dimensions", "weight", "binding", "language", "series", "listed_date"):
        if table.get(key):
            rec[key] = table[key]      # listed_date＝站方的「新品日期」（上架日，不是出版日期）
    # 站方的「材質」欄多數填的是供貨別（本版／寄售／代理），不是裝訂 → 像裝訂的才留在 binding，其餘放 supply_type
    if rec.get("binding") and not _BINDING_RE.search(rec["binding"]):
        rec["supply_type"] = rec.pop("binding")
    if table.get("_raw"):
        rec["spec_raw"] = table["_raw"]

    price_list, price_sale = parse_prices(soup)
    api_p = item.get("prices") or {}
    if price_list is None:
        price_list = api_p.get("regular_price") or api_p.get("price")
    if price_list is not None:
        rec["price_list"] = str(price_list)
        try:
            if price_sale is not None and float(price_sale) < float(price_list):
                rec["price_sale"] = str(price_sale)
        except ValueError:
            pass

    summary = html_to_text(item.get("description")) or html_to_text(item.get("short_description"))
    if summary:
        rec["summary"] = summary
    imgs = item.get("images") or []
    if imgs and imgs[0].get("src"):
        rec["cover_url"] = imgs[0]["src"]
    else:
        og = soup.find("meta", attrs={"property": "og:image"})
        if og and og.get("content"):
            rec["cover_url"] = og["content"]
    rec["in_stock"] = bool(item.get("is_in_stock", True))

    # 分類歸屬：只留「書籍」「聖經」兩枝底下的；月份專案、推薦閱讀等彙整分類排最後（選第一個當主要分類）
    mine = []
    for c in item.get("categories") or []:
        info = cats.get(int(c["id"]))
        if not info or info.get("root") not in ROOT_CATS:
            continue
        mine.append({"code": f"wc{info['id']}", "path": info["path"], "depth": info["path"].count(" > "), "id": info["id"]})
    paths = [c["path"] for c in mine]
    mine = [c for c in mine if not any(o != c["path"] and o.startswith(c["path"] + " > ") for o in paths)]
    mine.sort(key=lambda c: (-c["depth"], c["id"]))
    rec["categories"] = [{"code": c["code"], "path": c["path"]} for c in mine]
    if mine:
        rec["category_source"] = mine[0]["code"]
        rec["category_text"] = mine[0]["path"]
    rec["slug"] = unquote(item.get("slug") or "")[:120]
    return rec
