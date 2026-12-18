# -*- coding: utf-8 -*-
"""橄欖華宣新站（WooCommerce）全量／試跑。解析在 cclm_wc.py。Asana 1221123310163357

用法（venv 沿用既有）：
  python3 cclm_wc_crawler.py --probe       # 抓分類、清單第一頁、各樣本商品頁，印出解析結果（先跑）
  python3 cclm_wc_crawler.py --limit 30    # 試跑 30 件
  nohup python3 cclm_wc_crawler.py > logs/cclm_wc.log 2>&1 &     # 全量（可中斷續跑；清單與商品頁都有快取）
輸出：data/cclm_wc_books.jsonl（一行一件；key=pid＝新站商品 id）。只寫檔，不碰資料庫。
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path

import cclm_wc as wc
from common import JsonlWriter

DATA = Path(__file__).parent / "data"


def probe():
    print("=== 探測模式 ===", flush=True)
    cats = wc.load_categories(force=True)
    print(f"[分類] 共 {len(cats)} 個；頂層檢查：", {cid: (cats.get(cid, {}).get("name"), cats.get(cid, {}).get("count")) for cid in wc.ROOT_CATS}, flush=True)
    for cid, name in wc.ROOT_CATS.items():
        if cats.get(cid, {}).get("name") != name:
            print(f"🔴 分類 id {cid} 不是「{name}」了（站方改過分類），ROOT_CATS 要重新對", flush=True)
    for cid, name in wc.ROOT_CATS.items():
        p1 = wc.list_page(cid, 1, force=True) or []
        p2 = wc.list_page(cid, 2, force=True) or []
        ids1, ids2 = [r["id"] for r in p1[:3]], [r["id"] for r in p2[:3]]
        print(f"[清單] {name}：第 1 頁 {len(p1)} 件、第 2 頁 {len(p2)} 件；第 1 頁前三 {ids1}、第 2 頁前三 {ids2}"
              f"（{'分頁有效' if not p2 or (ids1 and ids2 and ids1[0] != ids2[0]) else '🔴 兩頁相同，分頁失效'}）", flush=True)
        for r in (p1[:1] + p1[len(p1) // 2:len(p1) // 2 + 1] + p1[-1:]):
            rec = wc.parse_product(r, cats)
            print(f"\n--- 樣本（{name}，id {r['id']}）---", flush=True)
            if rec:
                slim = dict(rec)
                slim["summary"] = (rec.get("summary") or "")[:120]
                slim["spec_raw"] = (rec.get("spec_raw") or "")[:200]
                print(json.dumps(slim, ensure_ascii=False, indent=1)[:1800], flush=True)
            else:
                print("（解析不出來）", flush=True)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--probe", action="store_true")
    ap.add_argument("--limit", type=int, default=0)
    ap.add_argument("--force-lists", action="store_true", help="清單不走快取")
    args = ap.parse_args()
    if args.probe:
        probe()
        return
    DATA.mkdir(exist_ok=True)
    writer = JsonlWriter(DATA / "cclm_wc_books.jsonl", key_field="pid")
    cats = wc.load_categories(force=args.force_lists)
    items = wc.collect(force_lists=args.force_lists)
    todo = [(p, it) for p, it in items.items() if p not in writer.seen]
    print(f"共 {len(items)} 件，待抓 {len(todo)}", flush=True)
    done = fail = 0
    for pid, it in todo:
        rec = wc.parse_product(it, cats)
        if rec and writer.write(rec):
            done += 1
            if done % 50 == 0:
                print(f"  已入檔 {done}/{len(todo)}", flush=True)
        elif not rec:
            fail += 1
        if args.limit and done >= args.limit:
            print(f"到達 --limit {args.limit}，停止", flush=True)
            break
    print(f"完成：本次入檔 {done} 件、失敗 {fail} 件（檔案累計 {len(writer.seen)}）", flush=True)


if __name__ == "__main__":
    main()
