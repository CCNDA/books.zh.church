"""匯入器不得寫 persons.name_en（Asana 1221582668128110，小薇 12/24 選甲）
name_en 只由人工審過的一次性 SQL 寫入（12/23 已上正式站 93 列）；重匯或每日 import 若寫到這欄，
人工審過的值會被蓋掉。本測試靜態檢查「每日排程會跑到的 PHP」：
  入口 = tools/import.php ＋ crawler/daily_new.sh 裡出現的 tools/*.php，
  再沿 require／include 遞迴展開（lib_title、lib_person、lib_import… 都會被帶進來）。
只抓「寫入」：UPDATE … persons … SET … name_en =、INSERT／REPLACE INTO persons (… name_en …)；
讀取（SELECT p.name_en、CONCAT_WS(…, name_en)）放行，因為 build_search_text.php 等每日步驟本來就會讀。
限制：靠字面比對，欄名用變數組出來的（"name_" . $lang、"SET $col = ?"）抓不到。
另用合成片段與暫存檔做陰性對照：寫入句一定要被抓到、讀取一定要放行、寫在被 require 的 lib 裡也要被抓到。
用法：python3 tools/test_no_name_en_write.py   全過 exit 0（不連資料庫）"""
import pathlib, re, sys, tempfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
ENTRY = ["tools/import.php"]
DAILY = "crawler/daily_new.sh"
# 這幾支「一定要」在展開結果裡，確認展開真的有作用（import.php 直接 require 的 lib）
MUST_INCLUDE = ["tools/lib_title.php", "tools/lib_dupmatch.php", "tools/lib_person.php",
                "tools/lib_pubdate.php", "tools/lib_restock.php", "tools/lib_import.php"]
# 已知的動態 require（讀設定檔，不是程式路徑）；其他解不開的都算不過
DYNAMIC_OK = {("app/lib/db.php", "$local")}

REQ = re.compile(r"\b(?:require|include)(?:_once)?\s*\(?\s*([^;]+?)\s*\)?\s*;")
WRITES = [
    # UPDATE persons SET … name_en =（含別名、JOIN、跨行）
    re.compile(r"\bUPDATE\b[^;]*?\bpersons\b[^;]*?\bSET\b[^;]*?\bname_en\b\s*=", re.I | re.S),
    # INSERT／REPLACE INTO persons (… name_en …)
    re.compile(r"\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?persons`?\s*\([^)]*\bname_en\b", re.I | re.S),
    # INSERT／REPLACE INTO persons SET … name_en =
    re.compile(r"\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?persons`?\s+SET\b[^;]*?\bname_en\b\s*=", re.I | re.S),
    # INSERT INTO persons … ON DUPLICATE KEY UPDATE … name_en =
    re.compile(r"\bINSERT\s+(?:IGNORE\s+)?INTO\s+`?persons`?\b[^;]*?\bON\s+DUPLICATE\s+KEY\s+UPDATE\b[^;]*?\bname_en\b\s*=",
               re.I | re.S),
]


def strip_comments(text):
    """拿掉 /* … */ 與整行 // 、# 註解，免得檔頭說明裡的「require …」被當成程式。"""
    text = re.sub(r"/\*.*?\*/", lambda m: "\n" * m.group(0).count("\n"), text, flags=re.S)
    return re.sub(r"(?m)^\s*(?://|#).*$", "", text)


def resolve(src: pathlib.Path, expr: str, text: str = ""):
    """把 require 的參數解成檔案路徑；解不開回 None。"""
    e = expr.strip()
    # $root . '/x.php'，而且同檔有 $root = dirname(__DIR__);
    m = re.fullmatch(r"\$(\w+)\s*\.\s*['\"]([^'\"]+)['\"]", e)
    if m and re.search(r"\$" + m.group(1) + r"\s*=\s*dirname\(\s*__DIR__\s*\)\s*;", text):
        return (src.parent.parent / m.group(2).lstrip("/")).resolve()
    m = re.fullmatch(r"__DIR__\s*\.\s*['\"]([^'\"]+)['\"]", e)
    if m:
        return (src.parent / m.group(1).lstrip("/")).resolve()
    m = re.fullmatch(r"dirname\(\s*__DIR__\s*\)\s*\.\s*['\"]([^'\"]+)['\"]", e)
    if m:
        return (src.parent.parent / m.group(1).lstrip("/")).resolve()
    m = re.fullmatch(r"['\"]([^'\"]+\.php)['\"]", e)
    if m:
        return (ROOT / m.group(1)).resolve()
    return None


def expand(entries, root=ROOT):
    """從入口沿 require／include 遞迴展開；回傳 (檔案集合, 解不開的清單)。"""
    def rel(p):
        return p.relative_to(root).as_posix() if p.is_relative_to(root) else str(p)

    seen, unresolved = set(), []
    todo = [((root / e).resolve(), "入口") for e in entries]
    while todo:
        f, origin = todo.pop()
        if f in seen:
            continue
        if not f.is_file():
            # 路徑解得出來但檔案不在（打錯字、搬走）：也算不過，不能當作沒事
            unresolved.append(f"{origin} → {rel(f)} 不存在")
            continue
        seen.add(f)
        text = strip_comments(f.read_text(encoding="utf-8", errors="replace"))
        for m in REQ.finditer(text):
            p = resolve(f, m.group(1), text)
            if p is None:
                if (rel(f), m.group(1).strip()) not in DYNAMIC_OK:
                    unresolved.append(f"{rel(f)}: {m.group(1).strip()}")
                continue
            todo.append((p, rel(f)))
    return seen, unresolved


def daily_entries():
    sh = (ROOT / DAILY).read_text(encoding="utf-8")
    return sorted(set(re.findall(r"tools/[A-Za-z0-9_]+\.php", sh)))


def write_lines(text):
    out = []
    for pat in WRITES:
        for m in pat.finditer(text):
            # 行號取 name_en 出現的那一行
            pos = m.start() + m.group(0).lower().rfind("name_en")
            out.append(text.count("\n", 0, pos) + 1)
    return sorted(set(out))


fail = 0
def check(what, ok):
    global fail
    print(("  ✓ " if ok else "  ✗ ") + what)
    if not ok:
        fail += 1


print("陰性對照（合成片段）")
check("UPDATE persons SET name_en 會被抓到", write_lines("$pdo->exec(\"UPDATE persons SET name_en = :e WHERE id = :i\");") != [])
check("INSERT INTO persons (name, name_en) 會被抓到", write_lines("INSERT INTO persons (name, name_en) VALUES (:n, :e)") != [])
check("大小寫混用 Name_EN 也會被抓到", write_lines("update Persons set Name_EN = ?") != [])
check("跨行 UPDATE persons … name_en = 會被抓到",
      write_lines("$sql = \"UPDATE persons\n   SET name = :n,\n       name_en = :e\n WHERE id = :i\";") == [3])
check("JOIN 別名 UPDATE … persons p SET p.name_en 會被抓到",
      write_lines("UPDATE book_persons bp JOIN persons p ON p.id = bp.person_id SET p.name_en = 'x'") != [])
check("INSERT INTO persons SET … name_en = 會被抓到",
      write_lines("INSERT INTO persons SET name = :n, name_en = :e") != [])
check("REPLACE INTO persons SET … name_en = 會被抓到",
      write_lines("REPLACE INTO persons SET name = :n, name_en = :e") != [])
check("INSERT … ON DUPLICATE KEY UPDATE name_en = 會被抓到",
      write_lines("INSERT INTO persons (name) VALUES (:n)\n ON DUPLICATE KEY UPDATE name_en = VALUES(name)") == [2])
check("讀取 CONCAT_WS(' ', p.name, p.name_en) 放行",
      write_lines("SELECT CONCAT_WS(' ', p.name, p.name_en) FROM persons p") == [])
check("沒提 name_en 的 INSERT INTO persons (name) 放行", write_lines("INSERT INTO persons (name) VALUES (:n)") == [])

print("陰性對照（遞迴展開）")
with tempfile.TemporaryDirectory() as d:
    t = pathlib.Path(d)
    (t / "tools").mkdir()
    (t / "tools/entry.php").write_text("<?php\nrequire_once __DIR__ . '/lib_a.php';\n", encoding="utf-8")
    (t / "tools/lib_a.php").write_text("<?php\nrequire_once __DIR__ . '/lib_b.php';\n", encoding="utf-8")
    (t / "tools/lib_b.php").write_text("<?php\n$pdo->exec(\"UPDATE persons SET name_en = 'x'\");\n", encoding="utf-8")
    files, _ = expand(["tools/entry.php"], root=t.resolve())
    hit = [f.name for f in files if write_lines(f.read_text(encoding="utf-8"))]
    check("寫在兩層 require 之下的 lib_b.php 會被抓到", hit == ["lib_b.php"])
    (t / "tools/entry2.php").write_text("<?php\nrequire_once __DIR__ . '/lib_typo.php';\n", encoding="utf-8")
    _, unres = expand(["tools/entry2.php"], root=t.resolve())
    check("require 的檔案不存在（lib_typo.php）會列為不過", any("lib_typo.php" in u for u in unres))

print("每日排程會跑到的 PHP")
entries = ENTRY + [e for e in daily_entries() if e not in ENTRY]
files, unresolved = expand(entries)
rels = sorted(f.relative_to(ROOT).as_posix() for f in files)
print(f"  入口 {len(entries)} 支（import.php ＋ {DAILY}），展開後共 {len(rels)} 支")
missing = [m for m in MUST_INCLUDE if m not in rels]
check("展開結果含 import.php require 的 6 支 lib" + (f"（缺 {', '.join(missing)}）" if missing else ""), not missing)
check("require／include 都解得開" + (f"（{'; '.join(unresolved)}）" if unresolved else ""), not unresolved)
writers = 0
for rel in rels:
    ln = write_lines((ROOT / rel).read_text(encoding="utf-8", errors="replace"))
    if ln:
        writers += 1
        check(f"{rel} 寫了 persons.name_en（第 {', '.join(map(str, ln))} 行）"
              "——name_en 只能由人工審過的一次性 SQL 寫，請改走 sql-run", False)
if not writers:
    check(f"{len(rels)} 支都沒有寫 persons.name_en", True)

print("全過" if not fail else f"{fail} 項不過")
sys.exit(1 if fail else 0)
