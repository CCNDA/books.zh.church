# -*- coding: utf-8 -*-
"""產生站方權威清單，給 tools/reconcile_source.php 對帳（Asana 1221430047093478）。

用法（主機，沿用 crawler 的 venv）：
  python3 -u source_list.py --site elim    # 以琳：走全站分類列表收 gid（約 55 分鐘）
  python3 -u source_list.py --site grace   # 天恩：Store API 全站清單（約 2 分鐘）

產出 data/<site>_source_list.jsonl（先寫暫存檔再換名，失敗不會蓋掉舊清單）：
  第一列 {"_meta": {"site", "complete", "generated_at", "count"}}
  其餘每列 {"key", "alt", "name", "cats"}
走訪中只要有一頁抓失敗就不寫檔、結束碼 1 —— 不完整的清單會讓漏抓「看起來變少」，比沒有清單更糟。
清單一律重新抓（force），不用快取；只讀列表，不抓商品頁。
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import unquote, urlparse

HERE = Path(__file__).parent
DATA = HERE / "data"


def grace_slug(url: str) -> str:
    """天恩商品網址 → 路徑最後一段（解碼、小寫）；要跟 lib_reconcile.php 的 reconcile_url_key 一致。"""
    p = unquote(urlparse(url or "").path).strip("/").lower()
    return p.split("/")[-1] if p else ""


def list_elim() -> tuple[list[dict], list[str]]:
    import elim_crawler as e
    failures: list[str] = []
    orig = e.fetch_list

    def fetch_list(path: str, page: int):
        html = orig(path, page)
        if html is None:  # walk_categories 把 None 當成「走完」，這裡要記下來
            failures.append(f"{path} 第 {page} 頁")
        return html

    e.fetch_list = fetch_list
    try:
        gids = e.walk_categories()
    finally:
        e.fetch_list = orig
    rows = [{"key": g, "alt": [], "name": "", "cats": cats} for g, cats in gids.items()]
    return rows, failures


def list_grace() -> tuple[list[dict], list[str]]:
    import graceph_crawler as g
    failures: list[str] = []
    prods: dict[str, dict] = {}
    page = 1
    while True:
        batch = g.fetch_products_page(page, force=True)
        if batch is None:
            failures.append(f"Store API 第 {page} 頁")
            break
        for p in batch:
            prods.setdefault(str(p.get("id")), p)
        print(f"[清單] 第 {page} 頁 {len(batch)} 件，累計 {len(prods)}", flush=True)
        if len(batch) < g.PER_PAGE:
            break
        page += 1
    rows, seen = [], set()
    for p in prods.values():
        key = grace_slug(p.get("permalink") or "")
        if not key or key in seen:
            continue
        seen.add(key)
        sku = (p.get("sku") or "").strip().lower()
        rows.append({"key": key, "alt": [sku] if sku else [], "name": p.get("name") or "",
                     "cats": [c.get("name") or "" for c in p.get("categories") or []]})
    return rows, failures


SITES = {"elim": list_elim, "grace": list_grace}


def write_list(site: str, rows: list[dict], out: Path) -> None:
    out.parent.mkdir(parents=True, exist_ok=True)
    tmp = out.with_suffix(out.suffix + ".tmp")
    meta = {"site": site, "complete": True, "count": len(rows),
            "generated_at": datetime.now(timezone.utc).isoformat(timespec="seconds")}
    with tmp.open("w", encoding="utf-8") as f:
        f.write(json.dumps({"_meta": meta}, ensure_ascii=False) + "\n")
        for r in rows:
            f.write(json.dumps(r, ensure_ascii=False) + "\n")
    os.replace(tmp, out)


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--site", required=True, choices=sorted(SITES))
    ap.add_argument("--out", help="輸出路徑（預設 data/<site>_source_list.jsonl）")
    a = ap.parse_args()
    rows, failures = SITES[a.site]()
    if failures:
        print(f"[失敗] 有 {len(failures)} 頁抓不到，不寫清單：{'、'.join(failures[:10])}", flush=True)
        return 1
    if not rows:
        print("[失敗] 清單是空的，不寫檔", flush=True)
        return 1
    out = Path(a.out) if a.out else DATA / f"{a.site}_source_list.jsonl"
    write_list(a.site, rows, out)
    print(f"done {a.site} {len(rows)} 筆 → {out}", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
