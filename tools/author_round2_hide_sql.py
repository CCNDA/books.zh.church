"""作者欄第二輪：把 plan.tsv「自動留一個」的其他寫法設成 display_hidden = 1（甲案，顯示層，不刪資料）。
Asana 1221186469359288；熊叔叔 2026-12-18 TG 按鈕「甲 顯示層只留一個」；計畫工具 tools/author_round2_plan.py（PR #61）。

用法：python3 tools/author_round2_hide_sql.py <plan.tsv> <資料庫> <輸出 .sql> <輸出還原 .sql>
  <資料庫> 要是產 plan.tsv 的同一份正式庫副本（當天的備份還原），指紋從它算。

產出的兩支 SQL 只能用 sudo ccnda-db-run 跑（先試跑、guard OK 才 --commit）；沒有 DDL、沒有交易控制、沒有反斜線。
字串只有兩處：role = 'author'（欄位跟常數比，欄位定序優先）和 CONCAT(person_id, ':', name) 算 CRC32（不比較字串）。
cora-lab 是 MariaDB 12.3、正式庫是 10.11，定序行為可能不同（#41／#59 踩過）：上線前一定要在正式庫用 ccnda-db-run
不帶 --commit 試跑一次，pre_guard 和 guard 都回 OK 才算驗過定序。
前提：2026-12-18_author_display_hidden.sql（加欄位＋檢視表）已經由熊叔叔跑過。

開頭守門（任何一項對不上就整支中止，一列都不改）：
  ① 要動到的每一列 book_persons（保留的＋要隱藏的）book_id／person_id／role／role_order 跟副本一模一樣、而且現在都還沒隱藏
  ② 這些列的 persons 名字跟副本一模一樣（SUM(CRC32(person_id:name))）
  ③ 每個位置保留的那一列不在隱藏名單裡
結尾 guard：實際改的列數 = 名單列數，而且全庫沒有「作者全部被隱藏」的書（CHECK_ALL_HIDDEN，以書為單位）。"""
import collections
import re
import subprocess
import sys
import zlib

CHUNK = 400
# 事後檢查（小布 12/18 建議）：某本書的作者列全部被隱藏，畫面會安靜退回 books.author 平面欄位。應回 0 筆。
# persons 清理（刪 persons 會連帶刪 book_persons）之後也要跑；有就把該書最早一列作者 display_hidden 改回 0。
# 2026-12-27 改成以書為單位（原本是 book_id, role_order）：12/30 cp4r1 起會刻意隱藏整個重複的作者位置
# （同書另一位置留著同一人），舊的檢查會誤報（小雙 cp4r1 審查；Asana 1221843817722999）。
CHECK_ALL_HIDDEN = ("SELECT book_id FROM book_persons WHERE role = 'author' "
                    "GROUP BY book_id HAVING SUM(display_hidden = 0) = 0")
CHECK_ALL_HIDDEN_COUNT = f"SELECT COUNT(*) FROM ({CHECK_ALL_HIDDEN}) AS x"
OTHER_RE = re.compile(r'(?:^| ｜ )(\d+):(\d+):')


def q(db, sql):
    out = subprocess.run(['sudo', '-n', 'mariadb', '--default-character-set=utf8mb4', '-N', '-B', db, '-e', sql],
                         capture_output=True, text=True, check=True).stdout
    return [line.split('\t') for line in out.splitlines()]


def read_plan(path):
    """→ [(book_id, role_order, keep_bpid, [hide_bpid...])]，只收「自動留一個」。"""
    out = []
    with open(path, encoding='utf-8-sig') as f:
        head = f.readline().rstrip('\n').split('\t')
        ix = {h: i for i, h in enumerate(head)}
        for line in f:
            c = line.rstrip('\n').split('\t')
            if c[ix['決定']] != '自動留一個':
                continue
            if c[ix['role']] != 'author':
                raise SystemExit(f'不是作者位置：{c[:3]}')
            keep = int(c[ix['保留_book_person_id']])
            hide = [int(m.group(1)) for m in OTHER_RE.finditer(c[ix['其他寫法(book_person_id:person_id:名字)']])]
            if not hide:
                raise SystemExit(f'自動留一個卻沒有其他寫法：{c[:3]}')
            out.append((int(c[ix['book_id']]), int(c[ix['role_order']]), keep, hide))
    return out


def chunks(xs, n=CHUNK):
    for i in range(0, len(xs), n):
        yield xs[i:i + n]


def build(plan, rows, names):
    """plan：read_plan 的結果；rows：{bpid: (book_id, person_id, role, role_order, hidden)}；names：{person_id: name}。
    回傳 (apply_sql, undo_sql, stats)。對不上就 SystemExit，不猜。"""
    keep_ids, hide_ids, problems = [], [], []
    for book_id, order, keep, hide in plan:
        for bpid in [keep] + hide:
            r = rows.get(bpid)
            if r is None:
                problems.append(f'{book_id}/{order} book_person_id {bpid} 副本裡沒有')
            elif (r[0], r[2], r[3]) != (book_id, 'author', order):
                problems.append(f'{book_id}/{order} book_person_id {bpid} 位置不對：{r}')
            elif r[4] != 0:
                problems.append(f'{book_id}/{order} book_person_id {bpid} 已經是隱藏')
        if keep in hide:
            problems.append(f'{book_id}/{order} 保留的 {keep} 也在隱藏名單')
        keep_ids.append(keep)
        hide_ids += hide
    if len(set(hide_ids)) != len(hide_ids) or set(hide_ids) & set(keep_ids):
        problems.append('隱藏名單有重複，或跟別的位置保留的列重疊')
    if problems:
        raise SystemExit('對不上，沒有產出：\n  ' + '\n  '.join(problems[:50]))

    all_ids = sorted(set(keep_ids) | set(hide_ids))
    hide_ids = sorted(hide_ids)
    pids = sorted({rows[b][1] for b in all_ids})
    crc = sum(zlib.crc32(f'{p}:{names[p]}'.encode('utf-8')) for p in pids)
    tuples = ','.join(f'({b},{rows[b][0]},{rows[b][1]},{rows[b][3]})' for b in all_ids)
    keep_list = ','.join(map(str, sorted(keep_ids)))
    pid_list = ','.join(map(str, pids))
    fail = '(SELECT 1 UNION SELECT 2)'

    def guard_pre(hidden_now):
        return (f"SELECT IF((SELECT COUNT(*) FROM book_persons WHERE role = 'author' AND "
                f"(book_person_id, book_id, person_id, role_order) IN ({tuples})"
                f" AND display_hidden = {hidden_now}) = {len(all_ids) if hidden_now == 0 else 0}"
                f" AND (SELECT COUNT(*) FROM persons WHERE person_id IN ({pid_list})) = {len(pids)}"
                f" AND (SELECT SUM(CRC32(CONCAT(person_id, ':', name))) FROM persons WHERE person_id IN ({pid_list})) = {crc}"
                f" AND (SELECT COUNT(*) FROM book_persons WHERE book_person_id IN ({keep_list}) AND display_hidden = 0) = {len(keep_ids)}"
                f", 'OK', {fail}) AS pre_guard;")

    head = ('-- 由 tools/author_round2_hide_sql.py 產生（Asana 1221186469359288，甲案顯示層）。\n'
            '-- ★ 只能用 sudo ccnda-db-run 跑：先試跑、看最後 guard 是 OK 才 --commit。\n'
            '-- ★ 前提：2026-12-18_author_display_hidden.sql 已跑（book_persons 有 display_hidden）。\n'
            f'-- 位置 {len(plan)} 個；保留 {len(keep_ids)} 列；隱藏 {len(hide_ids)} 列；person {len(pids)} 個。\n')
    ap = [head + '-- 套用：其他寫法設成隱藏。', 'SET @n = 0;', guard_pre(0)]
    for ch in chunks(hide_ids):
        ap.append(f"UPDATE book_persons SET display_hidden = 1 WHERE display_hidden = 0 AND role = 'author'"
                  f" AND book_person_id IN ({','.join(map(str, ch))});")
        ap.append('SET @n = @n + ROW_COUNT();')
    ap.append(f"SELECT IF(@n = {len(hide_ids)} AND ({CHECK_ALL_HIDDEN_COUNT}) = 0, 'OK', {fail}) AS guard;")

    un = [head + '-- 還原：把這支隱藏的列設回顯示（只動這份名單裡、目前是隱藏的列）。', 'SET @n = 0;',
          f"SELECT IF((SELECT COUNT(*) FROM book_persons WHERE book_person_id IN ({','.join(map(str, hide_ids))})"
          f" AND display_hidden = 1) = {len(hide_ids)}, 'OK', {fail}) AS pre_guard;"]
    for ch in chunks(hide_ids):
        un.append(f"UPDATE book_persons SET display_hidden = 0 WHERE display_hidden = 1"
                  f" AND book_person_id IN ({','.join(map(str, ch))});")
        un.append('SET @n = @n + ROW_COUNT();')
    un.append(f"SELECT IF(@n = {len(hide_ids)}, 'OK', {fail}) AS guard;")
    stats = {'positions': len(plan), 'keep': len(keep_ids), 'hide': len(hide_ids), 'persons': len(pids),
             'books': len({p[0] for p in plan})}
    return '\n'.join(ap) + '\n', '\n'.join(un) + '\n', stats


def load_db(db, bpids):
    rows, names = {}, {}
    for ch in chunks(sorted(bpids), 2000):
        for b, book, pid, role, order, hidden in q(db, 'SELECT book_person_id, book_id, person_id, role, role_order, '
                                                       'display_hidden FROM book_persons WHERE book_person_id IN ('
                                                       + ','.join(map(str, ch)) + ')'):
            rows[int(b)] = (int(book), int(pid), role, int(order), int(hidden))
    pids = sorted({r[1] for r in rows.values()})
    for ch in chunks(pids, 2000):
        for pid, name in q(db, 'SELECT person_id, name FROM persons WHERE person_id IN (' + ','.join(map(str, ch)) + ')'):
            names[int(pid)] = name
    return rows, names


def main(plan_path, db, out_apply, out_undo):
    plan = read_plan(plan_path)
    bpids = {b for _, _, k, h in plan for b in [k] + h}
    rows, names = load_db(db, bpids)
    ap, un, st = build(plan, rows, names)
    open(out_apply, 'w', encoding='utf-8', newline='\n').write(ap)
    open(out_undo, 'w', encoding='utf-8', newline='\n').write(un)
    print('位置 {positions}／書 {books}／保留 {keep}／隱藏 {hide}／person {persons}'.format(**st))


if __name__ == '__main__':
    if len(sys.argv) != 5:
        raise SystemExit(__doc__)
    main(*sys.argv[1:])
