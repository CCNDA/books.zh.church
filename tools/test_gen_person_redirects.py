"""gen_person_redirects.py 離線測試（不連資料庫）；順便驗 repo 裡的清單跟 SQL 是同一份。用法：python3 tools/test_gen_person_redirects.py"""
import os, re, subprocess, sys, tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
GEN = os.path.join(HERE, "gen_person_redirects.py")
passed = failed = 0


def check(name, ok):
    global passed, failed
    print(("  PASS " if ok else "  FAIL ") + name)
    passed, failed = passed + bool(ok), failed + (not ok)


def run(rows, d):
    tsv, a, u = (os.path.join(d, n) for n in ("in.tsv", "out.sql", "out_undo.sql"))
    for p in (a, u):
        if os.path.exists(p):
            os.remove(p)
    with open(tsv, "w", encoding="utf-8") as f:
        f.write("old_person_id\tnew_person_id\tsource\told_name\n" + "".join("\t".join(map(str, r)) + "\n" for r in rows))
    r = subprocess.run([sys.executable, GEN, tsv, a, u], capture_output=True, text=True, encoding="utf-8",
                       env={**os.environ, "PYTHONIOENCODING": "utf-8"})
    return r, (open(a, encoding="utf-8").read() if os.path.exists(a) else None), (open(u, encoding="utf-8").read() if os.path.exists(u) else None)


def pairs(sql):
    body = sql.split("-- 守門")[0]
    return {int(o): int(n) for o, n in re.findall(r"SELECT (\d+)(?: AS old_id)?, (\d+)(?: AS new_id)?(?=\n)", body)}


with tempfile.TemporaryDirectory() as d:
    r, a, u = run([(1, 2, "甲批", "a"), (2, 3, "乙批", 'b "x'), (3, 4, "乙批", ""), (9, 4, "甲批", "")], d)
    check("A→B→C→D 攤平成直接到 D", r.returncode == 0 and pairs(a) == {1: 4, 2: 4, 3: 4, 9: 4})
    check("連續合併的每一位中間人都帶進檢查（2、3）", set(re.findall(r"SELECT (\d+)(?: AS old_id)?, (\d+)(?: AS mid_id)? /\* 中間 \*/", a)) == {("1", "2"), ("1", "3"), ("2", "3")})
    check("還原檔只列這批的舊編號", set(re.findall(r"IN \(([\d,]+)\)", u)) == {"1,9", "2,3"})
    for name, rows in {
        "繞成一圈就停": [(1, 2, "甲", ""), (2, 1, "甲", "")],
        "尾巴接到圈也停": [(5, 1, "甲", ""), (1, 2, "甲", ""), (2, 1, "甲", "")],
        "同一個舊編號兩列就停": [(1, 2, "甲", ""), (1, 3, "甲", "")],
        "轉到自己就停": [(1, 1, "甲", "")],
        "來源夾引號就停": [(1, 2, "甲'批", "")],
        "沒寫來源就停": [(1, 2, "", "")],
    }.items():
        r, a, u = run(rows, d)
        check(name, r.returncode == 1 and a is None and u is None)

    # gen_scoped_person_sql.py 要認得 check_person_names.php 的 B 段（含 pn_redirect_sql 那兩句），整組搬過去
    redirect = subprocess.run(["php", "-r", f"require '{HERE}/lib_person.php'; echo pn_redirect_sql(11, 22);"],
                              capture_output=True, text=True, encoding="utf-8", check=True).stdout
    block = "UPDATE IGNORE book_persons SET person_id = 22 WHERE person_id = 11;\nDELETE FROM persons WHERE person_id = 11;  -- 甲著 → 甲 (22)\n" + redirect
    tsv, allsql, out = (os.path.join(d, n) for n in ("s.tsv", "all.sql", "scoped.sql"))
    with open(tsv, "w", encoding="utf-8") as f:
        f.write("person_id\t處理\t併入 person_id\t切完\n11\t併到既有同名列\t22\t\n")
    with open(allsql, "w", encoding="utf-8") as f:
        f.write("-- ═══ A. ═══\n-- ═══ B. ═══\n" + block + "-- ═══ C. ═══\n")
    r = subprocess.run([sys.executable, os.path.join(HERE, "gen_scoped_person_sql.py"), tsv, allsql, out], capture_output=True,
                       text=True, encoding="utf-8", env={**os.environ, "PYTHONIOENCODING": "utf-8"})
    check("挑單筆的產生器連轉址兩句一起帶走", r.returncode == 0 and block in open(out, encoding="utf-8").read())

    base = os.path.join(ROOT, "database/migrations/2027-01-02_person_redirects_data")
    out, undo = os.path.join(d, "2027-01-02_person_redirects_data.sql"), os.path.join(d, "u.sql")
    subprocess.run([sys.executable, GEN, os.path.join(ROOT, "database/merge_lists/2027-01-02_person_redirects.tsv"), out, undo],
                   check=True, capture_output=True, env={**os.environ, "PYTHONIOENCODING": "utf-8"})
    read = lambda p: open(p, encoding="utf-8").read()
    check("repo 的寫入檔＝清單重產的結果", read(out) == read(base + ".sql"))
    check("repo 的還原檔＝清單重產的結果", read(undo) == read(base + "_undo.sql"))
    sql = read(base + ".sql")
    p = pairs(sql)
    check("目標都不是另一個舊編號", p and not set(p.values()) & set(p))
    check("四個例子都在", p.get(41741) == 21094 and p.get(59486) == 32376 and p.get(55743) == 22721 and p.get(44597) == 18632)
    check("沒有反斜線、沒有交易控制", "\\" not in sql + read(undo) and not re.search(r"\b(COMMIT|ROLLBACK|START TRANSACTION)\b", sql + read(undo)))
    check("「--」後面都有空格", not re.search(r"^--[^ \n]", sql + read(undo), re.M))

print(f"{passed} 過、{failed} 沒過")
sys.exit(1 if failed else 0)
