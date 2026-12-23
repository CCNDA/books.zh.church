"""匯入器不得寫 persons.name_en（Asana 1221582668128110，小薇 12/24 選甲）
name_en 只由人工審過的一次性 SQL 寫入（12/23 已上正式站 93 列）；重匯或每日 import 若寫到這欄，
人工審過的值會被蓋掉。本測試靜態檢查匯入路徑的三支檔案：只要出現 name_en 字樣就算不過
（現行三支都不讀也不寫 name_en，任何新出現都要先人工看過再改本測試）。
另用合成片段做陰性對照：寫入句一定要被抓到，沒提 name_en 的句子一定要放行。
用法：python3 tools/test_no_name_en_write.py   全過 exit 0（不連資料庫）"""
import pathlib, re, sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
GUARDED = ["tools/import.php", "tools/lib_person.php", "tools/lib_import.php"]
PAT = re.compile(r"name_en", re.IGNORECASE)

def hits(text):
    return [i for i, line in enumerate(text.splitlines(), 1) if PAT.search(line)]

fail = 0
def check(what, ok):
    global fail
    print(("  \u2713 " if ok else "  \u2717 ") + what)
    if not ok:
        fail += 1

print("陰性對照（合成片段）")
check("UPDATE persons SET name_en 會被抓到", hits("$pdo->exec(\"UPDATE persons SET name_en = :e WHERE id = :i\");") != [])
check("INSERT INTO persons (name, name_en) 會被抓到", hits("INSERT INTO persons (name, name_en) VALUES (:n, :e)") != [])
check("大小寫混用 Name_EN 也會被抓到", hits("'Name_EN' => $en,") != [])
check("沒提 name_en 的 INSERT INTO persons (name) 放行", hits("INSERT INTO persons (name) VALUES (:n)") == [])

print("匯入路徑實檔")
for rel in GUARDED:
    f = ROOT / rel
    if not f.exists():
        check(f"{rel} 存在", False)
        continue
    h = hits(f.read_text(encoding="utf-8"))
    check(f"{rel} 沒有 name_en" + ("" if not h else f"（第 {h} 行）"), not h)

print("全過" if not fail else f"{fail} 項不過")
sys.exit(1 if fail else 0)
