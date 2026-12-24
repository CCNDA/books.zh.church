# -*- coding: utf-8 -*-
"""共用工具:禮貌抓取(節流+快取+重試)、JSONL 輸出、進度狀態。

設計原則:
- 每個已抓頁面以 gzip 快取到磁碟,重跑時直接讀快取 → 天然斷點續跑
- 單執行緒 + 隨機延遲,UA 註明 CCNDA 身分與聯絡方式
- 所有檔案 I/O 一律 UTF-8(Windows 請設 PYTHONUTF8=1 或用 -X utf8)
"""
from __future__ import annotations

import gzip
import hashlib
import json
import random
import re
import time
from pathlib import Path

import requests

USER_AGENT = (
    "CCNDA-BooksBot/1.0 (+https://books.zh.church; contact: cowork@ccnda.org; "
    "purpose: Christian bibliography aggregation, polite single-thread crawl)"
)


def make_session() -> requests.Session:
    s = requests.Session()
    s.headers.update({
        "User-Agent": USER_AGENT,
        "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
        "Accept-Language": "zh-TW,zh;q=0.9,en;q=0.5",
        "From": "cowork@ccnda.org",  # 機器人聯絡方式(即使 UA 換成瀏覽器式仍保留)
    })
    return s


def _cache_path(cache_dir: Path, url: str, post_data: dict | None) -> Path:
    key = url if not post_data else url + "|" + json.dumps(post_data, sort_keys=True, ensure_ascii=False)
    h = hashlib.sha1(key.encode("utf-8")).hexdigest()
    return cache_dir / h[:2] / (h + ".html.gz")


_META_UTF8 = re.compile(rb"<meta[^>]{0,200}charset\s*=\s*[\"']?\s*utf-?8", re.I)


def decode_body(resp: requests.Response, encoding: str | None = None) -> str:
    """把回應位元組轉成文字。

    順序:指定的 encoding → HTTP 標頭有寫 charset → 頁面 <meta> 宣告 UTF-8 → 整頁是合法 UTF-8
    → 才交給 apparent_encoding 猜。

    2026-12-12(Asana 1221434568133045):基道商品頁標頭只有「text/html」沒有 charset,
    requests 當成 ISO-8859-1,舊寫法就整頁交給 apparent_encoding(charset_normalizer)猜。
    頁面只要有一個壞掉的 UTF-8 位元組,它就放棄 UTF-8、改猜 cp866／ptcp154／cp775 這類單位元組編碼,
    整頁變亂碼(書名、作者、出版社、簡介全錯,書名前的「基道 BOOKFINDER - 」也因此去不掉)。
    頁面自己 <meta> 寫了 UTF-8 就照它解,壞的那一個位元組變成 U+FFFD,其他字都對。
    只對「宣告 UTF-8」的頁面改走這條;宣告 Big5 等其他編碼的頁面照舊交給 apparent_encoding
    (Big5 頁常混 cp950／HKSCS 字,硬照 meta 的 big5 解反而會掉字)。"""
    if encoding:
        resp.encoding = encoding
        return resp.text
    ctype = resp.headers.get("Content-Type", "") or ""
    # 標頭明寫 charset 就相信它;但 ISO-8859-1／US-ASCII 多半是伺服器預設值(天道 404、cosmiccare 503 頁就是),
    # 跟舊行為一樣不照單全收、往下走 meta／UTF-8／猜測(小布 12/15 審查建議 1)。
    if "charset" in ctype.lower() and resp.encoding and resp.encoding.lower() not in ("iso-8859-1", "latin-1", "us-ascii", "ascii"):
        return resp.text
    raw = resp.content
    if _META_UTF8.search(raw[:8192]):
        return raw.decode("utf-8", errors="replace")
    try:
        return raw.decode("utf-8")
    except UnicodeDecodeError:
        pass
    if not resp.encoding or resp.encoding.lower() == "iso-8859-1":
        resp.encoding = resp.apparent_encoding
    return resp.text


# 抓錯編碼時 charset_normalizer 常猜成的單位元組編碼(12/12 實際出現 cp866、ptcp154;重現時還有 cp775、cp850、cp437)
_MOJIBAKE_CODECS = ("cp866", "ptcp154", "cp1125", "cp775", "cp850", "cp437", "cp1251",
                    "koi8_r", "koi8_u", "mac_cyrillic", "cp1252", "latin-1")
_CJK = re.compile(r"[\u3000-\u303f\u3400-\u9fff\uff00-\uffef]")


def unmojibake(s: str) -> str | None:
    """s 若是「UTF-8 被當單位元組編碼解」的亂碼,回傳還原後的字串;不是亂碼回 None。

    判斷:用某個單位元組編碼編回位元組後,能以嚴格 UTF-8 解開,而且解出來有中日韓字。
    正常中文字串用這些編碼根本編不回去(UnicodeEncodeError),所以不會誤判。"""
    if not s or s.isascii():
        return None
    for codec in _MOJIBAKE_CODECS:
        try:
            fixed = s.encode(codec).decode("utf-8")
        except (UnicodeEncodeError, UnicodeDecodeError):
            continue
        if fixed != s and _CJK.search(fixed):
            return fixed
    return None


def polite_fetch(
    session: requests.Session,
    url: str,
    cache_dir: Path,
    throttle: tuple[float, float] = (3.0, 5.0),
    post_data: dict | None = None,
    encoding: str | None = None,
    max_retries: int = 5,
    force: bool = False,
) -> str:
    """抓取一頁(GET 或 POST),命中快取則不發請求、不延遲。

    429/500/502/503/504 視為主機忙碌/暫時故障:等 60 秒×次數再試
    (校園主機較弱,500 多為過載,給足喘息時間通常可過)。"""
    cp = _cache_path(cache_dir, url, post_data)
    if cp.exists() and not force:
        return gzip.decompress(cp.read_bytes()).decode("utf-8", errors="replace")

    last_err: Exception | None = None
    for attempt in range(1, max_retries + 1):
        time.sleep(random.uniform(*throttle) * attempt)  # 重試時加倍退避
        try:
            if post_data is None:
                resp = session.get(url, timeout=60)
            else:
                resp = session.post(url, data=post_data, timeout=60)
            if resp.status_code in (429, 500, 502, 503, 504):
                last_err = RuntimeError(f"HTTP {resp.status_code}")
                wait = 60 * attempt
                print(f"  [{resp.status_code}] 主機忙碌/暫時故障,等 {wait} 秒後重試 {attempt}/{max_retries}")
                time.sleep(wait)
                continue
            resp.raise_for_status()
            html = decode_body(resp, encoding)
            cp.parent.mkdir(parents=True, exist_ok=True)
            cp.write_bytes(gzip.compress(html.encode("utf-8")))
            return html
        except requests.RequestException as e:
            last_err = e
            print(f"  [重試 {attempt}/{max_retries}] {url} → {e}")
    raise RuntimeError(f"抓取失敗(已重試 {max_retries} 次):{url}\n{last_err}")


class _AskedSet(set):
    """跟 set 一樣，另外記下「被用 in 問過的不同 key」——每日新品用來算今天清單讀到幾件。

    各來源的 collect_* 都是拿清單上的商品一個一個問「見過嗎」（p in writer.seen／writer.has(p)），
    問過幾個不同的 key ≈ 今天清單讀到幾件。清單讀到 0 件（網站改版、被擋）就問 0 次。
    （熊哥 2026-11-15「讀不到才報」：小書房 14 天沒新書是常態，不該叫；Asana 1220550095018569）
    """

    def __init__(self, *a):
        super().__init__(*a)
        self.asked: set[str] = set()

    def __contains__(self, key) -> bool:
        self.asked.add(str(key))
        return super().__contains__(key)


class JsonlWriter:
    """附加式 JSONL 輸出;啟動時載入既有 key 避免重複。

    tee:另給一個路徑時,每筆「首次寫入 master」的紀錄也同時寫一行到 tee 並 flush(每日新品的 delta)。
    為什麼要邊寫邊出:master 一寫入那本書就算「見過」;delta 若等整輪結束才寫,中途被停掉
    (排程逾時、被 kill)那幾本就只在 master、不在 delta → 不會匯入、隔天也不會再當新書,永久漏掉
    (小布 11/3 審查 a0c3751;Asana 1217767336780488)。tee 檔第一次有紀錄才建立,沒新書就不產生檔案。
    """

    def __init__(self, path: Path, key_field: str, tee: Path | None = None):
        self.path = path
        self.key_field = key_field
        self.tee = tee
        self._tee_fh = None
        self.seen: set[str] = _AskedSet()
        if path.exists():
            with path.open("r", encoding="utf-8") as f:
                for line in f:
                    line = line.strip()
                    if not line:
                        continue
                    try:
                        self.seen.add(str(json.loads(line)[key_field]))
                    except (json.JSONDecodeError, KeyError):
                        pass
        path.parent.mkdir(parents=True, exist_ok=True)
        self._fh = path.open("a", encoding="utf-8")

    def has(self, key: str) -> bool:
        return str(key) in self.seen

    @property
    def asked_count(self) -> int:
        """今天清單上被問過「見過嗎」的不同商品數（見 _AskedSet）。"""
        return len(self.seen.asked) if isinstance(self.seen, _AskedSet) else -1

    def write(self, record: dict) -> bool:
        key = str(record[self.key_field])
        if key in self.seen:
            return False
        line = json.dumps(record, ensure_ascii=False) + "\n"
        self._fh.write(line)
        self._fh.flush()
        self.seen.add(key)
        if self.tee is not None:
            if self._tee_fh is None:
                self.tee.parent.mkdir(parents=True, exist_ok=True)
                self._tee_fh = self.tee.open("w", encoding="utf-8")
            self._tee_fh.write(line)
            self._tee_fh.flush()
        return True

    def close(self):
        self._fh.close()
        if self._tee_fh is not None:
            self._tee_fh.close()


class State:
    """簡單進度狀態(JSON 檔):記錄已完成的分類/年份等工作單位。"""

    def __init__(self, path: Path):
        self.path = path
        self.data: dict = {}
        if path.exists():
            try:
                self.data = json.loads(path.read_text(encoding="utf-8"))
            except json.JSONDecodeError:
                bak = path.with_suffix(".corrupt.bak")
                path.replace(bak)
                print(f"[警告] 狀態檔 JSON 損毀,已改名為 {bak.name},狀態重新開始")

    def is_done(self, unit: str) -> bool:
        return unit in self.data.get("done", [])

    def mark_done(self, unit: str):
        self.data.setdefault("done", [])
        if unit not in self.data["done"]:
            self.data["done"].append(unit)
        self.save()

    def save(self):
        """原子寫入:先寫 .tmp 再 replace,避免中斷時截斷 JSON(7/12 事故)。"""
        self.path.parent.mkdir(parents=True, exist_ok=True)
        tmp = self.path.with_suffix(".tmp")
        tmp.write_text(
            json.dumps(self.data, ensure_ascii=False, indent=1), encoding="utf-8"
        )
        tmp.replace(self.path)


# ── 簡轉繁(ccsg、tecman 共用;小芯 12/22:從 ccsg_crawler 搬來,別直接 import 爬蟲模組,它一載入就建 session)──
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


# 簡體原文 → OpenCC 會轉錯的繁體；人名開頭是姓時改回（小布 12/24 審 PR #88：于中旻→於中旻、余也鲁→餘也魯、游斌→遊斌；
# 小霏 12/24 用 5,300 件快取實跑再補：布雷斯汀→佈、朴同成→樸、里克→裡、郁尼科→鬱、岳景梅→嶽）
_SURNAME_KEEP = {"范": "範", "于": "於", "余": "餘", "游": "遊",
                 "布": "佈", "朴": "樸", "里": "裡", "郁": "鬱", "岳": "嶽"}
# 不論位置都不轉的字：「祢」是台灣教會通用的繁體字，s2tw 會轉成「禰」（小霏 12/24：「沿路有祢」→「沿路有禰」）；
# 「台」s2tw 會轉「臺」，台灣出版社名多用「台」、人名「朱台深」也會轉錯（小霏 12/24：快取 8 處，颱／檯影響 0）
_KEEP_ANYWHERE = "祢台"


# 人名欄（作者、譯者）任何位置都不轉的字：譯名「弗雷德里克」「格思里」「厄里」的「里」s2tw 會轉「裡」
# （小霏 12/24 核 PR #89：cciusa 快取 10 筆）。書名、出版社不套（「家里」→「家裡」是對的）。
_KEEP_IN_NAME = "里"


def keep_anywhere(orig: str, conv: str, chars: str = _KEEP_ANYWHERE) -> str:
    """原文是 chars 的位置改回原字（預設 _KEEP_ANYWHERE，書名也套）。長度不同就不動。"""
    if len(orig) != len(conv):
        return conv
    return "".join(o if o in chars else c for o, c in zip(orig, conv))


def fix_surname_fan(orig: str, conv: str) -> str:
    """人名開頭的「范」不可轉「範」(OpenCC s2t／s2tw／s2twp／s2hk 都會轉錯)。
    用簡體原文判斷:原文該位置是「范」、且在欄首或分隔符後,轉完變「範」才改回。
    書名不套用(「模范→模範」是對的)。"""
    if len(orig) != len(conv):
        return conv
    out = list(conv)
    for i, ch in enumerate(orig):
        if _SURNAME_KEEP.get(ch) == out[i] and (i == 0 or orig[i - 1] in _NAME_SEP):
            out[i] = ch
    return "".join(out)


def s2t(s: str | None) -> str | None:
    """分類名稱等不入 hans 的欄位用;同樣只轉整欄簡體的。"""
    return keep_anywhere(s, _CC.convert(s)) if looks_hans(s) else s


def to_tw(rec: dict) -> dict:
    """主欄位轉繁入庫,原文存 hans;設定 is_hans。(小芯 12/18:爬蟲端 s2tw、原文存 hans)"""
    hans: dict = {}
    for key in ("title", "authors_raw", "translators_raw", "publisher_raw", "language"):
        val = rec.get(key)
        if not looks_hans(val):
            continue
        conv = keep_anywhere(val, _CC.convert(val))
        if key in ("authors_raw", "translators_raw"):
            conv = keep_anywhere(val, conv, _KEEP_IN_NAME)
        if key in ("authors_raw", "translators_raw", "publisher_raw"):
            conv = fix_surname_fan(val, conv)   # 出版社也會以姓開頭（「范氏文化」；小布 12/24 審 PR #88）
        if conv != val:
            hans[key] = val
            rec[key] = conv
    if hans:
        rec["hans"] = hans
    _lang = rec.get("language") or ""
    rec["is_hans"] = ("簡體" in _lang) if _lang else bool(hans)
    return rec
