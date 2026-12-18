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
check("403 → 印出來、當不存在、只打 1 次", run([403]), (None, 1, False))

print("快取")
tmp = pathlib.Path(tempfile.mkdtemp())
c.fetch_product(55, session=FakeSession([200]), cache_dir=tmp)
s2 = FakeSession([])
check("第二次命中快取 → 0 次請求", (c.fetch_product(55, session=s2, cache_dir=tmp), s2.calls), (OK_PAGE, 0))

print("全過" if not fail else f"✗ {fail} 項失敗")
sys.exit(1 if fail else 0)
