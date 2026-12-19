"""人人書樓 pbh_crawler.fetch_product 的 HTTP 層行為（Asana 1221582731865589，小芯 12/19 要求）
用法：crawler/venv/bin/python tests/test_pbh_fetch.py   全過 exit 0
不連網：假的 session 依序回指定狀態碼，數請求次數；sleep 換成空函式。"""
import sys, pathlib, tempfile
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent / "crawler"))
import pbh_crawler as c

fail = 0
def check(what, got, want):
    global fail
    ok = got == want
    print(("  ✓ " if ok else "  ✗ ") + what + ("" if ok else f"：得到 {got!r}，應為 {want!r}"))
    fail += not ok

class Resp:
    def __init__(self, code, text=""):
        self.status_code, self.text, self.encoding = code, text, "utf-8"
        self.apparent_encoding = "utf-8"

class FakeSession:
    def __init__(self, codes):
        self.codes, self.calls = list(codes), 0
    def get(self, url, timeout=None):
        self.calls += 1
        code = self.codes.pop(0)
        return Resp(code, "<html>Product Code: MB0077</html>" if code == 200 else "<html>Product not found</html>")

c.time.sleep = lambda s: None
OK_PAGE = "<html>Product Code: MB0077</html>"

def run(codes, pid=55):
    tmp = pathlib.Path(tempfile.mkdtemp())
    s = FakeSession(codes)
    try:
        got = c.fetch_product(pid, session=s, cache_dir=tmp)
    except RuntimeError:
        got = "RAISE"
    cached = any(tmp.rglob("*.html.gz"))
    return got, s.calls, cached

print("單一 product_id")
check("404 → None、只打 1 次、不寫快取", run([404]), (None, 1, False))
check("200 → 回頁面、打 1 次、寫快取", run([200]), (OK_PAGE, 1, True))
check("503 再 200 → 退避後成功、打 2 次", run([503, 200]), (OK_PAGE, 2, True))
check("429 再 200 → 同上", run([429, 200]), (OK_PAGE, 2, True))
check("5xx 連 3 次 → 不當不存在，raise 讓整輪停", run([503, 503, 503]), ("RAISE", 3, False))
check("403 → 回 FORBIDDEN（交給主迴圈數連續次數）、只打 1 次", run([403]), (c.FORBIDDEN, 1, False))

print("快取")
tmp = pathlib.Path(tempfile.mkdtemp())
c.fetch_product(55, session=FakeSession([200]), cache_dir=tmp)
s2 = FakeSession([])
check("第二次命中快取 → 0 次請求", (c.fetch_product(55, session=s2, cache_dir=tmp), s2.calls), (OK_PAGE, 0))

print("ISBN 檢查碼（小芯 12/19 審查第 1 點）")
check("ISBN-10 正確 → 轉 13 碼", c.isbn13("983-2114-95-0"), "9789832114956")
# 店上「真理之窗」寫 983-2114-95-6：這是 ISBN-13 去掉 978、留 13 碼檢查碼的寫法，當 10 碼不合法 ⇒ 照規則不收
check("店上 983-2114-95-6（10 碼檢查碼不合法）→ None", c.isbn13("983-2114-95-6"), None)
check("ISBN-10 檢查碼錯 → None", c.isbn13("9832114957"), None)
check("ISBN-13 正確 → 原樣", c.isbn13("9789832114956"), "9789832114956")
check("ISBN-13 檢查碼錯 → None", c.isbn13("9789832114957"), None)
check("ISBN-10 結尾 X 合法", c.isbn13("097522980X"), "9780975229804")
check("ISBN-10 X 不在最後 → None", c.isbn13("09752298X0"), None)
check("自家碼 → None", c.isbn13("MFB0057"), None)

print("整輪（小芯 12/19 審查第 2、3 點）")
def crawl(pages, **kw):
    """pages：id → 'ok'／None（404）／'403'／'bad'（200 但解析不了）"""
    got = []
    def fetch(pid):
        v = pages.get(pid)
        return c.FORBIDDEN if v == "403" else (None if v is None else v)
    def parse(pid, page):
        return {"pid": str(pid)} if page == "ok" else None
    try:
        st = c.crawl(fetch, parse, got.append, **kw)
    except RuntimeError as e:
        return "RAISE", len(got)
    return st, len(got)
st, n = crawl({1: "ok", 2: None, 3: "403", 4: "ok"}, max_id=10, gap=80)
check("單次 403 → 當不存在、照跑", (st["written"], st["missing"], st["forbidden"]), (2, 7, 1))
check("403 連 5 次 → raise", crawl({i: "403" for i in range(1, 11)}, max_id=10, gap=80), ("RAISE", 0))
check("403 夾在中間不連續 → 不 raise", crawl({1: "403", 2: "403", 3: "ok", 4: "403", 5: "403", 6: "ok"}, max_id=6, gap=80)[0]["forbidden"], 4)
st, n = crawl({1: "ok", 2: "bad", 3: "ok"}, max_id=3, gap=80)
check("200 解析不了 → 另計 parse_fail、不算不存在", (st["parse_fail"], st["missing"], n), (1, 0, 2))
check("連續 parse_fail 達上限 → raise", crawl({i: "bad" for i in range(1, 30)}, max_id=29, gap=80, parse_fail_limit=10), ("RAISE", 0))
st, n = crawl({1: "ok", 2: "ok"}, max_id=5000, gap=3)
check("最後有書後連續 gap 個不存在 → 提早停", (n, st["stopped_at"]), (2, 6))

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
