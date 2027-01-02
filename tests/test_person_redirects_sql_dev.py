"""作者轉址的兩份 SQL 實跑：合併工具的 pn_redirect_sql()、補寫檔 _data.sql 的連續合併。全部包在交易裡，跑完 ROLLBACK。
用法：DB_NAME=…person301 [DB_CMD='sudo -n mariadb'] python3 tests/test_person_redirects_sql_dev.py
資料庫要有 persons、book_persons、schema_migrations 和 person_redirects；名字要含 person301（拋棄式）。"""
import csv, os, shlex, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DB = os.environ.get("DB_NAME", "")
if "person301" not in DB:
    sys.exit("DB_NAME 要含 person301，停")
CMD = shlex.split(os.environ.get("DB_CMD", "sudo -n mariadb")) + ["-N", DB]
passed = failed = 0


def check(name, got, want):
    global passed, failed
    ok = got == want
    print(f"  PASS {name}" if ok else f"  FAIL {name}：{str(got)[:300]}（要 {str(want)[:300]}）")
    passed, failed = passed + ok, failed + (not ok)


def run(sql):
    """在交易裡跑，回傳 ==R== 之後的列；SQL 出錯就整支停。"""
    r = subprocess.run(CMD, input=f"START TRANSACTION;\n{sql}\nROLLBACK;\n", capture_output=True, text=True, encoding="utf-8")
    if r.returncode:
        sys.exit("SQL 出錯：" + r.stderr[:500])
    return [tuple(map(int, l.split("\t"))) for l in r.stdout.split("==R==\n")[1].splitlines()]


def merge(drop, keep):
    redirect = subprocess.run(["php", "-r", f"require '{ROOT}/tools/lib_person.php'; echo pn_redirect_sql({drop}, {keep});"],
                              capture_output=True, text=True, encoding="utf-8", check=True).stdout
    return f"UPDATE IGNORE book_persons SET person_id = {keep} WHERE person_id = {drop};\nDELETE FROM persons WHERE person_id = {drop};\n{redirect}"


X, Y, Z, W = 900000001, 900000002, 900000003, 900000009
people = f"INSERT INTO persons (person_id, name) VALUES ({X}, 'test-x'), ({Y}, 'test-y'), ({Z}, 'test-z');\n"
show = "SELECT '==R==';\nSELECT old_person_id, new_person_id FROM person_redirects WHERE old_person_id >= 900000000 ORDER BY 1;"
old_w = f"INSERT INTO person_redirects (old_person_id, new_person_id, reason) VALUES ({W}, {X}, 'test');\n"
check("X 併進 Y：寫 X→Y，之前指向 X 的改指 Y", run(people + old_w + merge(X, Y) + show), [(X, Y), (W, Y)])
check("同一個 X 又出現在第二對（X、Z）：不蓋掉 X→Y", run(people + old_w + merge(X, Y) + merge(X, Z) + show), [(X, Y), (W, Y)])
check("X→Y 之後 Y→Z：都直接到 Z", run(people + old_w + merge(X, Y) + merge(Y, Z) + show), [(X, Z), (Y, Z), (W, Z)])
check("保留的那位已經不在：不寫", run(people + old_w + f"DELETE FROM persons WHERE person_id = {Y};\n" + merge(X, Y) + show), [(W, X)])
only_redirect = merge(X, Y).split("\n", 2)[2]
check("被併的那位還在：不寫，也不改指", run(people + old_w + only_redirect + show), [(W, X)])
check("重跑同一對：結果不變", run(people + old_w + merge(X, Y) + merge(X, Y) + show), [(X, Y), (W, Y)])

base = os.path.join(ROOT, "database/migrations/2027-01-02_person_redirects_data.sql")
data = open(base, encoding="utf-8").read()
with open(os.path.join(ROOT, "database/merge_lists/2027-01-02_person_redirects.tsv"), encoding="utf-8") as f:
    to = {int(r["old_person_id"]): int(r["new_person_id"]) for r in csv.DictReader(f, delimiter="\t", quoting=csv.QUOTE_NONE)}


def mids(old):
    out, cur = [], to[old]
    while cur in to:
        out.append(cur)
        cur = to[cur]
    return out


chained = {o: mids(o) for o in to if mids(o)}
print(f"  清單裡連續合併 {len(chained)} 筆，中間人 {len({m for v in chained.values() for m in v})} 位")
written = "SELECT '==R==';\nSELECT old_person_id, new_person_id FROM person_redirects ORDER BY 1;"
# 中間人一位一位放回去：經過他的舊編號、和他自己，都不該寫；其他照寫
full = dict(run("DELETE FROM person_redirects;\n" + data + written))
check("中間人都不在：全部寫入", set(full), set(to))
bad = []
for m in sorted({m for v in chained.values() for m in v}):
    got = dict(run(f"DELETE FROM person_redirects;\nINSERT INTO persons (person_id, name) VALUES ({m}, 'test-mid');\n" + data + written))
    want = set(to) - {m} - {o for o, v in chained.items() if m in v}
    if set(got) != want:
        bad.append((m, sorted(set(got) - want)))
check("中間人還在：經過他的都不寫（每一位各跑一次）", bad, [])
m = chained[min(chained)][0]
out = subprocess.run(CMD, input=f"START TRANSACTION;\nDELETE FROM person_redirects;\nINSERT INTO persons (person_id, name) VALUES ({m}, 'test-mid');\n{data}\nROLLBACK;\n",
                     capture_output=True, text=True, encoding="utf-8").stdout
listed = {int(l.split("\t")[0]) for l in out.splitlines() if "\t" in l}
check("沒寫的列在最後的清單", listed, {m} | {o for o, v in chained.items() if m in v})

print(f"{passed} 過、{failed} 沒過")
sys.exit(1 if failed else 0)
