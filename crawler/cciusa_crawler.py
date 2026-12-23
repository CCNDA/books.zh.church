# -*- coding: utf-8 -*-
"""休士頓證主(美國福音證主協會休士頓書室)cc-us.org 爬蟲(單執行緒、節流 2-3 秒、快取續跑)。

Asana 1221580746915272。12/18-19 偵察結論(小霏實測):
 1. WordPress + WooCommerce。Store API 公開:/wp-json/wc/store/v1/products
    x-wp-total 5,300＝sitemap(product-1/2/3.xml:2000+2000+1300)5,300 ⇒ 清單只走 API,
    但每次仍比一次 sitemap 總數,不一致就印警告(新加坡證主就是 API 少列 214 件)。
 2. 書目欄位全在 API 的 short_description(不必抓商品頁):
      書名<br>作者：…<br>出版社：…<br>出版日期：YYYY-MM<br>頁數：…<br>SKU：978…
    出版社另有 brands(WooCommerce 品牌)可當備援。
 3. sku＝「c」＋ISBN(c9789575569822);5,300 件中 4,683 件可得 ISBN(唯一 4,680),
    其餘多為 c962／c489／c471 商品碼(非書或港台內部碼)。
 4. 港台繁體為主,另有簡體(福音证主协会 89 件、大陸 9787 書號)⇒ 整筆字形是簡體才 s2tw,
    人名再過 fix_surname_fan(「范」是姓不轉「範」),原文存 hans(小芯 12/20)。
    書名開頭「(简)」這類版本標記去掉(5,300 件中 474 件在開頭、9 件在結尾),原樣留 name_raw。
 7. 不收、記 data/cciusa_skipped.jsonl(skip_reason):書名沒有中文字 → no_zh(51 件);
    沒有 ISBN 且分類是掛飾／金句卡紅包文具／桌上擺設／月曆日曆／磁貼／福音傳單／網路學習平台／電子書
    → not_book(105 件)。不看書名關鍵字:「十字架與己生命 (小冊子)」是書。
 8. 商品清單任何一頁抓不到 → 整輪停(SystemExit),不拿半份清單當全量。
 5. 每頁 100 件、回應約 500KB 且慢(實測 53 頁約 5 分鐘)。
 6. 12/19 對書目網:4,680 ISBN 已收 3,993、查無 687(14.7%)。

用法(仿 ccsg_crawler.py,需在 crawler/ 目錄執行以取用 common.py):
  python3 cciusa_crawler.py --probe
  nohup python3 cciusa_crawler.py > logs/cciusa.log 2>&1 &
  python3 cciusa_crawler.py --limit 30

SOURCE=cciusa,顯示名稱「休士頓證主」(地名＋證主,與「新加坡證主」一致;小芯 12/20)。
JsonlWriter 依 pid 去重:價格、庫存變動不會重寫(同 tecman、pbh;小芯 12/20 同意)。
"""
from __future__ import annotations

import argparse
import html as htmlmod
import json
import re
from datetime import datetime, timezone
from pathlib import Path

from common import (_CC, JsonlWriter, _cache_path, fix_surname_fan, looks_hans,  # noqa: F401
                    make_session, polite_fetch, s2t, to_tw)

BASE = "https://www.cc-us.org"
API_PRODUCTS = BASE + "/wp-json/wc/store/v1/products"
SITEMAPS = [BASE + f"/wp-sitemap-posts-product-{i}.xml" for i in (1, 2, 3, 4)]
HERE = Path(__file__).parent
CACHE = HERE / "cache" / "cciusa"
DATA = HERE / "data"
THROTTLE = (2.0, 3.0)
PER_PAGE = 100
SOURCE = "cciusa"

# 簡轉繁一律用 common.py（looks_hans／to_tw 逐欄判斷、fix_surname_fan）；小布 12/24 審 PR #88 擋 1：
# 原本自己複製一份、用「整筆」判斷，簡體書名配繁體出版社時書名不轉（ccsg 也踩過，漏轉 70 本）。


_MARK = r"[简簡繁](?:体|體)?(?:字)?(?:中文)?(?:版)?"   # 也收「(简体字版)」（小布 12/24）
_LEAD_MARK = re.compile(r"^\s*[（(【\[]\s*" + _MARK + r"\s*[）)】\]]\s*")
_TAIL_MARK = re.compile(r"\s*[（(【\[]\s*" + _MARK + r"\s*[）)】\]]\s*$")


def strip_script_mark(title: str) -> tuple[str, str | None]:
    """去掉書名開頭或結尾的簡繁版本標記,回 (書名, 標記)。這站多在開頭「(简) 活道…」。
    括號內只認 简／簡／繁(＋體／中文／版),「(不)可能」「(小冊子)」不動。"""
    for rx in (_LEAD_MARK, _TAIL_MARK):
        m = rx.search(title or "")
        if m:
            return (title[:m.start()] + title[m.end():]).strip(), m.group(0).strip()
    return title, None


_CJK = re.compile(r"[\u3400-\u9fff]")
# 非書分類(12/19 實查 5,300 件的 API 分類;只在沒有 ISBN 時才擋,有 ISBN 的小冊子、月曆照收)
# 小霏 12/24 核 PR #89 再補：十字架/聖地禮品、Gift Card、汽車貼/手機環（都沒有 ISBN 才算）
_NONBOOK_CAT = re.compile(r"^(掛飾|金句卡|桌上擺設|月曆日曆|磁貼|福音傳單|網路學習平台|電子書|十字架/聖地禮品|Gift Card|汽車貼/手機環)")


def skip_reason(rec: dict) -> str | None:
    """不收的原因,收就回 None。記進 cciusa_skipped.jsonl,不進主檔。"""
    if not _CJK.search(rec.get("title") or ""):
        return "no_zh"
    if not rec.get("isbn") and any(_NONBOOK_CAT.match(n or "") for n in rec.get("cat_names") or []):
        return "not_book"
    return None


session = make_session()
session.headers["Accept"] = "application/json, text/xml;q=0.9, */*;q=0.8"

LABELS = {
    "作者": "authors_raw",
    "譯者": "translators_raw", "译者": "translators_raw",
    "出版社": "publisher_raw",
    "出版日期": "pub_date",
    "頁數": "page_count", "页数": "page_count",
    "SKU": "_sku_line",
}


def fetch(url: str, force: bool = False) -> str:
    return polite_fetch(session, url, CACHE, THROTTLE, force=force)


def walk_api(force: bool) -> list[dict]:
    """走完商品 API。任何一頁抓不到或不是 JSON → SystemExit:半份清單不可當全量
    (每日新品會把沒走到的書誤判成「沒有新書」;同 ccsg 小布 12/19 審查)。"""
    out: list[dict] = []
    page = 1
    while True:
        url = f"{API_PRODUCTS}?per_page={PER_PAGE}&page={page}"
        try:
            data = json.loads(fetch(url, force=force))
        except RuntimeError as e:
            raise SystemExit(f"[API] 第 {page} 頁抓不到,整輪停(已收 {len(out)},不寫檔):{e}")
        except json.JSONDecodeError as e:
            # 200 但不是 JSON(維護頁、驗證頁):polite_fetch 已寫進快取,先刪掉,
            # 不然下一輪不加 --force 會一直讀到同一份維護頁(同 ccsg,小布 12/19 審查)
            _cache_path(CACHE, url, None).unlink(missing_ok=True)
            raise SystemExit(f"[API] 第 {page} 頁不是 JSON,已刪快取、整輪停(已收 {len(out)}):{e}")
        if not isinstance(data, list):
            # 200、合法 JSON 但不是陣列（null、錯誤物件）：不能當「沒有下一頁」，也不能留在快取
            # （小布 12/24 審 PR #88 擋 2）；比照維護頁：刪快取、整輪停
            _cache_path(CACHE, url, None).unlink(missing_ok=True)
            raise SystemExit(f"[API] 第 {page} 頁不是商品陣列（{type(data).__name__}）,已刪快取、整輪停(已收 {len(out)})")
        if not data:
            break   # 只有空陣列才算走完
        out.extend(data)
        print(f"[API] 第 {page} 頁 {len(data)} 件,累計 {len(out)}", flush=True)
        if len(data) < PER_PAGE:
            break
        page += 1
    return out


def sitemap_count() -> int:
    n = 0
    for sm in SITEMAPS:
        try:
            n += len(re.findall(r"<loc>", fetch(sm, force=True)))
        except RuntimeError:
            break   # 沒有第 4 個 sitemap 是正常的
    return n


def parse_short_desc(sd: str) -> dict:
    """short_description 是「標籤：值」一行一個(<br> 分隔)。第一行是書名,不取。"""
    text = htmlmod.unescape(re.sub(r"<br\s*/?>", "\n", sd or ""))
    text = re.sub(r"<[^>]+>", "", text)
    out: dict = {}
    for line in text.splitlines():
        m = re.match(r"\s*([^：:]{1,6})[：:]\s*(.+?)\s*$", line)
        if m and m.group(1).strip() in LABELS:
            key = LABELS[m.group(1).strip()]
            out.setdefault(key, m.group(2))
    return out


def _isbn13_ok(s: str) -> bool:
    return s.isdigit() and sum(int(d) * (1 if i % 2 == 0 else 3) for i, d in enumerate(s)) % 10 == 0


def _isbn10_ok(s: str) -> bool:
    if not re.fullmatch(r"\d{9}[\dX]", s):
        return False
    return sum((10 - i) * (10 if d == "X" else int(d)) for i, d in enumerate(s)) % 11 == 0


def isbn_of(*cands: str | None) -> str | None:
    """取 ISBN-13。檢查碼要對；ISBN-10（香港舊書 sku「c962…」）檢查碼對就轉成 978 開頭的 ISBN-13
    （小布 12/24 審 PR #88：原本不驗檢查碼、不收 ISBN-10，5,300 件快取裡 c962 開頭 167 件）。"""
    for c in cands:
        s = re.sub(r"[^0-9Xx]", "", c or "").upper()
        if len(s) == 13 and s[:3] in ("978", "979") and _isbn13_ok(s):
            return s
        if len(s) == 13 and s[:3] == "978" and _isbn10_ok(s[3:]):
            s = s[3:]   # 店家把 978 接在 ISBN-10（含尾碼 X）前面：「978962881012X」
        if len(s) == 10 and _isbn10_ok(s):
            body = "978" + s[:9]
            chk = (10 - sum(int(d) * (1 if i % 2 == 0 else 3) for i, d in enumerate(body)) % 10) % 10
            return body + str(chk)
    return None


def build(p: dict) -> dict | None:
    name = htmlmod.unescape(re.sub(r"<[^>]+>", "", p.get("name") or "")).strip()
    if not name:
        return None
    f = parse_short_desc(p.get("short_description") or "")
    sku = (p.get("sku") or "").strip()
    title, mark = strip_script_mark(name)
    rec: dict = {
        "pid": str(p["id"]),
        "item_no": sku or None,
        "source": SOURCE,
        "source_url": p.get("permalink"),
        "title": title,
        "name_raw": name,
        "in_stock": bool(p.get("is_in_stock")),
        "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "currency": "USD",
    }
    isbn = isbn_of(sku[1:] if sku[:1].lower() == "c" else sku, f.get("_sku_line"))
    if isbn:
        rec["isbn"] = isbn
    for k in ("authors_raw", "translators_raw", "publisher_raw", "pub_date"):
        if f.get(k):
            rec[k] = f[k]
    if not rec.get("publisher_raw"):
        brands = [b.get("name") for b in p.get("brands") or [] if b.get("name")]
        if brands:
            rec["publisher_raw"] = htmlmod.unescape(brands[0])
    if f.get("page_count"):
        m = re.search(r"\d+", f["page_count"])
        if m:
            rec["page_count"] = m.group(0)
    pr = p.get("prices") or {}
    unit = int(pr.get("currency_minor_unit") or 0)
    if pr.get("price"):
        rec["price_list"] = str(int(pr["price"]) / 10 ** unit)
    imgs = p.get("images") or []
    if imgs:
        rec["cover_url"] = imgs[0].get("src")
    cats = [htmlmod.unescape(c["name"]) for c in p.get("categories") or []]
    rec["cat_names"] = cats
    rec["categories"] = [{"code": str(c["id"]), "path": s2t(n)}
                         for c, n in zip(p.get("categories") or [], cats)]
    # 逐欄判斷轉繁（common.to_tw）：書名、作者、譯者、出版社各自看是不是整欄簡體；人名與出版社開頭的「范」不轉「範」
    to_tw(rec)
    if "title" in rec.get("hans", {}):
        rec["hans"]["title"] = name   # 書名原文連版本標記一起留（「(简) 不一样的宣教」）
    # 店家在書名前標「(簡)」「(简)」表示簡體版;有些標了但書名本身打繁體字(「(簡) 簡樸生活真諦」)
    # is_hans 只看書名有沒有轉到字或版本標記：繁體書配簡體作者／譯者不算簡體版
    # （小霏 12/24：bool(hans) 讓 56 本繁體書被標成簡體版，例「壞鬼比喻：馬太福音篇」譯者「曾景恒」）
    rec["is_hans"] = "title" in rec.get("hans", {}) or bool(mark and re.search(r"[簡简]", mark))
    return rec


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--probe", action="store_true")
    ap.add_argument("--limit", type=int, default=0)
    ap.add_argument("--force", action="store_true", help="不用快取,重抓 API(每日跑時用)")
    args = ap.parse_args()

    if _CC is None:
        print("[警告] 未安裝 OpenCC,簡體欄位將原樣入檔", flush=True)
    if args.probe:
        data = json.loads(fetch(f"{API_PRODUCTS}?per_page=5&page=1", force=True))
        for p in data[:3]:
            print(json.dumps(build(p), ensure_ascii=False, indent=1)[:1200], flush=True)
        return

    prods = walk_api(args.force)
    sm = sitemap_count()
    print(f"API {len(prods)} 件;sitemap {sm} 件", flush=True)
    if sm and sm != len(prods):
        print(f"[警告] API 與 sitemap 件數不同(差 {sm - len(prods)}),清單可能有缺口,請人工看", flush=True)

    DATA.mkdir(exist_ok=True)
    writer = JsonlWriter(DATA / f"{SOURCE}_books.jsonl", key_field="pid")
    skipped = JsonlWriter(DATA / f"{SOURCE}_skipped.jsonl", key_field="pid")
    done = 0
    for p in prods:
        rec = build(p)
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
