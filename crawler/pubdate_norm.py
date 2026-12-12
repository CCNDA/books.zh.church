# -*- coding: utf-8 -*-
"""爬蟲端的出版日期整理：來源頁寫法 → YYYY / YYYY-MM / YYYY-MM-DD（2026-12-12，Asana 1221434669549783）。

天恩、衛理原本各寫一條 regex（(\\d{4})\\D{0,2}(\\d{1,2})?…），會把「2016年11月第1版」的「1」當成日、
「4月2016」只認到年。這裡集中處理，給 graceph_crawler.py、methodist_crawler.py 共用。

輸出交給 tools/import.php 的 parse_date()（tools/lib_pubdate.php）再處理：民國年、假日期、未來年份的防呆在那邊，
所以這裡認不出的寫法回「去掉非數字的原字串」（例如民國「1100801」），讓 parse_date() 判斷，不在這裡丟掉。
"""
from __future__ import annotations

import re

_MONTHS = {m: i for i, m in enumerate(
    ["jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"], 1)}

# 2025年04月、2020-12-15、2019/04、2016 年 11 月 1 日、2016.5（日只在緊接分隔字後才收，「月第1版」的 1 不是日）
_YMD_SEP = re.compile(r"(?<!\d)(\d{4})\s*[年./\-]\s*(\d{1,2})(?!\d)(?:\s*[月./\-]\s*(\d{1,2})(?!\d))?")
# 20161101、201611（連寫）
_YMD_RUN = re.compile(r"(?<!\d)(\d{4})(\d{2})(\d{2})?(?!\d)")
# 4月2016、4 月, 2016
_M_Y = re.compile(r"(?<!\d)(\d{1,2})\s*月\s*[,，]?\s*(\d{4})(?!\d)")
# Jan, 2025 / 19 Mar 2001 / Jul 2025
_EN = re.compile(r"(?:(?<!\d)(\d{1,2})\s+)?\b(" + "|".join(_MONTHS) + r")[a-z]*\.?,?\s+(\d{4})(?!\d)", re.IGNORECASE)
_Y = re.compile(r"(?<!\d)(\d{4})(?!\d)")


def _fmt(y: str, m: str | int | None = None, d: str | int | None = None) -> str:
    mi = int(m) if m not in (None, "") else 0
    if not 1 <= mi <= 12:
        return y
    di = int(d) if d not in (None, "") else 0
    return f"{y}-{mi:02d}" + (f"-{di:02d}" if 1 <= di <= 31 else "")


def iso_pub_date(raw: str | None) -> str | None:
    """來源頁出版日期 → YYYY[-MM[-DD]]；沒有數字回 None。"""
    if not raw:
        return None
    # 衛理詳細資料的 inline 標籤併回後，數字中間會夾空白（「20 110701」「20 15. 0 4」）→ 先接回
    s = re.sub(r"(?<=\d)\s+(?=\d)", "", str(raw).strip())
    m = _YMD_SEP.search(s)
    if m:
        return _fmt(m.group(1), m.group(2), m.group(3))
    m = _YMD_RUN.search(s)
    if m:
        return _fmt(m.group(1), m.group(2), m.group(3))
    m = _M_Y.search(s)
    if m:
        return _fmt(m.group(2), m.group(1))
    m = _EN.search(s)
    if m:
        return _fmt(m.group(3), _MONTHS[m.group(2)[:3].lower()], m.group(1))
    m = _Y.search(s)
    if m:
        return m.group(1)
    digits = re.sub(r"\D", "", s)
    return digits if len(digits) >= 4 else None
