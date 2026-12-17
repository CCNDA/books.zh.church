"""天恩、衛理出版日回填：不重爬，從手上已有的資料重新解析（Asana 1221434669549783）。

用法（cora-lab；只讀，輸出 TSV 給 tools/pubdate_backfill_sql.php 產 SQL）：
  crawler/venv/bin/python tools/pubdate_backfill_tien_wesley.py <空白版本.tsv> <輸出.tsv> \
      [--jsonl 爬蟲 data/*.jsonl ...] [--cache 快取資料夾 ...]

<空白版本.tsv>（mariadb -N -B -r）欄位：edition_id, book_id, source, source_url, books.publish_date, books.extra 裡該來源那一段 JSON
  SELECT e.edition_id, e.book_id, e.source, e.source_url, IFNULL(b.publish_date,''),
         IFNULL(JSON_EXTRACT(b.extra, CONCAT('$.', e.source)),'')
    FROM editions e JOIN books b USING (book_id)
   WHERE e.source IN ('grace','methodist') AND b.is_published = 1 AND e.publish_date IS NULL

依序找（找到就停）：
  jsonl   爬蟲輸出（vm10 crawler/data/<來源>_books.jsonl）同網址那筆已經有 publish_date（匯入只建新版本、不回頭補舊版本）
  html    快取頁（polite_fetch 的 sha1 快取）用新版解析重跑：天恩 page_fields()、衛理 parse_product()
  text    衛理：簡介文字（jsonl 與 books.extra 存的 summary／hans.summary）用 detail_from_text() 切出出版日期
都沒有 → 輸出 method=none（要重爬或來源頁本來就沒有）。
"""
from __future__ import annotations

import argparse
import gzip
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "crawler"))

from bs4 import BeautifulSoup  # noqa: E402

import graceph_crawler as grace  # noqa: E402
import methodist_crawler as methodist  # noqa: E402
from common import _cache_path  # noqa: E402
from pubdate_norm import iso_pub_date  # noqa: E402


def cached_html(caches: list[Path], url: str) -> str | None:
    for c in caches:
        for sub in (c, c / "grace", c / "methodist"):
            p = _cache_path(sub, url, None)
            if p.exists():
                return gzip.decompress(p.read_bytes()).decode("utf-8", errors="replace")
    return None


def from_html(src: str, url: str, html: str) -> str | None:
    if src == "grace":
        raw = grace.page_fields(BeautifulSoup(html, "lxml")).get("publish_date")
        return iso_pub_date(raw) if raw else None
    pid = url.rsplit("product_id=", 1)[-1]
    methodist.fetch = lambda u, force=False: html
    rec = methodist.parse_product(pid, []) or {}
    return rec.get("publish_date")


def from_text(rec: dict) -> str | None:
    for t in (rec.get("summary"), (rec.get("hans") or {}).get("summary")):
        raw = methodist.detail_from_text(t).get("publish_date") if t else None
        if raw and iso_pub_date(raw):
            return iso_pub_date(raw)
    return None


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("empty_tsv")
    ap.add_argument("out_tsv")
    ap.add_argument("--jsonl", nargs="*", default=[])
    ap.add_argument("--cache", nargs="*", default=[])
    a = ap.parse_args()

    jl: dict[str, dict] = {}
    for f in a.jsonl:
        with open(f, encoding="utf-8") as fh:
            for line in fh:
                r = json.loads(line)
                if r.get("source_url"):
                    jl[r["source_url"]] = r          # 後面的（較新）蓋前面
    caches = [Path(c) for c in a.cache]

    stats: dict[tuple[str, str], int] = {}
    with open(a.empty_tsv, encoding="utf-8") as fin, open(a.out_tsv, "w", encoding="utf-8", newline="\n") as out:
        out.write("edition_id\tbook_id\tsource\tmethod\tvalue\tsource_url\n")
        for line in fin:
            eid, bid, src, url, _bpd, extra = line.rstrip("\n").split("\t")
            ex = json.loads(extra) if extra else {}
            j = jl.get(url) or {}
            val, how = None, "none"
            if j.get("publish_date"):
                val, how = iso_pub_date(j["publish_date"]), "jsonl"
            if not val:
                html = cached_html(caches, url)
                if html:
                    val, how = from_html(src, url, html), "html"
            if not val and src == "methodist":
                val, how = (from_text(j) or from_text(ex)), "text"
            if not val:
                val, how = None, "none"
            stats[src, how] = stats.get((src, how), 0) + 1
            out.write(f"{eid}\t{bid}\t{src}\t{how}\t{val or ''}\t{url}\n")
    for k in sorted(stats):
        print(f"{k[0]}\t{k[1]}\t{stats[k]}")


if __name__ == "__main__":
    main()
