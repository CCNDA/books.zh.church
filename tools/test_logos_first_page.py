"""基道列表「首頁」回空殼頁時要多試幾次才放棄（2026-12-01 警報：14:30 首頁空殼、只重抓一次就整個來源略過）。
不連網路：把 logos.fetch_list 和等待換成假的。用法：python3 tools/test_logos_first_page.py（在 repo 根目錄）"""
import os, sys
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "crawler"))
import new_arrivals as na

ok = ng = 0
def check(cond, msg, extra=""):
    global ok, ng
    if cond: ok += 1; print("  ✓", msg)
    else: ng += 1; print("  ✗", msg, extra)

def run(seq):
    calls, waits = [], []
    it = iter(seq)
    def fake_fetch_list(url, force=False):
        calls.append((url, force)); return next(it)
    orig = na.logos.fetch_list
    na.logos.fetch_list = fake_fetch_list
    try:
        got = na.fetch_first_list_page("https://example.invalid/list", sleep=waits.append)
    finally:
        na.logos.fetch_list = orig
    return got, calls, waits

print("1. 第一次就正常：不等、只抓一次")
got, calls, waits = run(["<html>ok</html>"])
check(got == "<html>ok</html>" and len(calls) == 1 and waits == [], "抓 1 次、沒有等待", f"[{len(calls)} {waits}]")
check(calls[0][1] is True, "列表頁一律 force 重抓（不吃快取）")

print("2. 前兩次空殼、第三次正常：等兩次後成功")
got, calls, waits = run([None, None, "<html>ok</html>"])
check(got == "<html>ok</html>" and len(calls) == 3, "抓 3 次後拿到內容", f"[{len(calls)}]")
check(waits == list(na.LOGOS_FIRST_PAGE_WAITS[:2]) and waits[0] < waits[1], "等待時間照設定、越等越久", f"[{waits}]")

print("3. 一直空殼：試完設定的次數才放棄")
n = len(na.LOGOS_FIRST_PAGE_WAITS)
got, calls, waits = run([None] * (n + 1))
check(got is None and len(calls) == n + 1 and waits == list(na.LOGOS_FIRST_PAGE_WAITS), f"共抓 {n + 1} 次、等 {n} 次後回 None", f"[{len(calls)} {waits}]")
check(n >= 3 and sum(na.LOGOS_FIRST_PAGE_WAITS) <= 600, "至少多試 3 次、總等待不超過 10 分鐘（不會把基道的時間上限吃掉）", f"[{na.LOGOS_FIRST_PAGE_WAITS}]")

print(f"結果：通過 {ok}、失敗 {ng}")
sys.exit(0 if ng == 0 else 1)
