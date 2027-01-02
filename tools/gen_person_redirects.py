"""被併掉的作者編號 301 轉址：從對照清單產出「寫入」與「還原」兩份 SQL（不連資料庫）。

用法：python3 tools/gen_person_redirects.py <清單 TSV> <輸出 寫入.sql> <輸出 還原.sql>
清單欄位：old_person_id、new_person_id（合併當時的保留編號）、source（哪一批合併紀錄）、old_name（只給人看）。

- 連續合併（A→B、B→C）在這裡攤平成 A→C，頁面只轉一次。
  中間的 B 如果還在資料庫（B→C 沒跑或被還原），A 就不寫，也列在最後的清單；等 B 真的併了再重跑。
- 同一個舊編號有兩列、自己轉自己、繞成一圈：整批停下來列出，不猜。
- 寫入時資料庫再擋一次：舊編號還在 persons（沒有真的被併）、或保留的那位已經不在 → 不寫，並列出來。
- 已經有轉址的舊編號不覆蓋（之後的合併可能已改指更新的編號），所以可以重跑。
"""
import csv, re, sys

CHUNK = 500
SAFE_SOURCE = re.compile(r"[0-9A-Za-z\u4e00-\u9fff（）、： -]+")


def load(path):
    rows, problems, seen = [], [], set()
    with open(path, encoding="utf-8") as f:
        for r in csv.DictReader(f, delimiter="\t", quoting=csv.QUOTE_NONE):
            old, new, src = int(r["old_person_id"]), int(r["new_person_id"]), r["source"]
            if old <= 0 or new <= 0 or old == new:
                problems.append(f"{old}→{new}：編號不對或轉到自己")
            if old in seen:
                problems.append(f"{old}：同一個舊編號有兩列")
            if not SAFE_SOURCE.fullmatch(src) or len(src) > 64:
                problems.append(f"{old}：source 空白、太長或有不收的字元")
            seen.add(old)
            rows.append((old, new, src))
    return rows, problems


def flatten(rows):
    to = {old: new for old, new, _ in rows}
    out, mids, problems = [], [], []
    for old, new, src in rows:
        path = {old}
        while new in to:
            if new in path:
                problems.append(f"{old}：繞成一圈（{new}）")
                break
            path.add(new)
            new = to[new]
        out.append((old, new, src))
        mids += [(old, m) for m in path if m != old]
    return out, sorted(mids), problems


def by_source(rows):
    groups = {}
    for old, new, src in rows:
        groups.setdefault(src, []).append((old, new))
    return sorted(groups.items())


def chunks(items):
    return [items[i:i + CHUNK] for i in range(0, len(items), CHUNK)]


def pairs_sql(pairs):
    return "\n  UNION ALL ".join(
        f"SELECT {o} AS old_id, {n} AS new_id" if i == 0 else f"SELECT {o}, {n}" for i, (o, n) in enumerate(pairs))


def mids_sql(pairs, mids):
    """這一段有連續合併時，多一個條件：中間人都要已經不在 persons。"""
    olds = {o for o, _ in pairs}
    rows = [(o, m) for o, m in mids if o in olds]
    if not rows:
        return ""
    union = "\n       UNION ALL ".join(
        (f"SELECT {o} AS old_id, {m} AS mid_id" if i == 0 else f"SELECT {o}, {m}") + " /* 中間 */" for i, (o, m) in enumerate(rows))
    return f"""
   AND m.old_id NOT IN (
     SELECT v.old_id FROM (
       {union}
     ) v JOIN persons mid_p ON mid_p.person_id = v.mid_id)"""


def apply_sql(rows, mids, version):
    L = [f"""-- 被併掉的作者編號 301 轉址：補寫歷次合併的對照，共 {len(rows)} 筆
-- 由 tools/gen_person_redirects.py 產生，不要手改；要改先改清單再重產。還原檔：{version.replace('.sql', '_undo.sql')}
-- 先跑 2027-01-02_person_redirects.sql 建表。只寫 person_redirects 和 schema_migrations，不動 persons、book_persons。
-- 可重跑：已經有轉址的不覆蓋；舊編號還在、保留的那位不在、或連續合併的中間那位還在的不寫，最後一段會列出來。"""]
    for src, pairs in by_source(rows):
        L.append(f"\n-- {src}：{len(pairs)} 筆")
        for c in chunks(pairs):
            L.append(f"""INSERT INTO person_redirects (old_person_id, new_person_id, reason)
SELECT m.old_id, m.new_id, '{src}'
  FROM (
  {pairs_sql(c)}
  ) m
  JOIN persons keep_p ON keep_p.person_id = m.new_id
  LEFT JOIN persons old_p ON old_p.person_id = m.old_id
  LEFT JOIN person_redirects r ON r.old_person_id = m.old_id
 WHERE old_p.person_id IS NULL AND r.old_person_id IS NULL{mids_sql(c, mids)};""")
    L.append("\n-- 守門：轉址不可以指向另一個舊編號、不可以指向不存在的作者（不對就 1242，整批不算）")
    L.append("""SELECT IF((SELECT COUNT(*) FROM person_redirects a JOIN person_redirects b ON b.old_person_id = a.new_person_id) = 0,
          'OK', (SELECT 1 UNION ALL SELECT 2)) AS guard_no_chain;
SELECT IF((SELECT COUNT(*) FROM person_redirects a LEFT JOIN persons p ON p.person_id = a.new_person_id WHERE p.person_id IS NULL) = 0,
          'OK', (SELECT 1 UNION ALL SELECT 2)) AS guard_target_exists;""")
    L.append(f"\n-- 回查：清單裡沒有寫進去的舊編號（全部合併都已執行時應為 0 列；清單共 {len(rows)} 筆）")
    for c in chunks([(o, n) for o, n, _ in rows]):
        L.append(f"""SELECT m.old_id AS not_written_old_id, m.new_id AS keep_id
  FROM (
  {pairs_sql(c)}
  ) m LEFT JOIN person_redirects r ON r.old_person_id = m.old_id WHERE r.old_person_id IS NULL;""")
    L.append("SELECT COUNT(*) AS person_redirects_total FROM person_redirects;")
    L.append(f"""
INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('{version}', NOW(), '補寫歷次作者合併的 301 轉址')
ON DUPLICATE KEY UPDATE note = VALUES(note);""")
    return "\n".join(L) + "\n"


def undo_sql(rows, version):
    L = [f"""-- 還原 {version}：只刪這批補寫的轉址（用舊編號＋來源認），之後合併時自動寫的不動。
-- 刪掉後這些舊網址回到 404。空表留著，網站照常。可重跑。"""]
    for src, pairs in by_source(rows):
        L.append(f"\n-- {src}：{len(pairs)} 筆")
        for c in chunks(pairs):
            L.append(f"DELETE FROM person_redirects\n WHERE reason = '{src}' COLLATE utf8mb4_unicode_ci\n"
                     f"   AND old_person_id IN ({','.join(str(o) for o, _ in c)});")
    L.append(f"\nDELETE FROM schema_migrations WHERE version = '{version}' COLLATE utf8mb4_unicode_ci;")
    L.append("SELECT COUNT(*) AS person_redirects_left FROM person_redirects;")
    return "\n".join(L) + "\n"


def main(argv):
    if len(argv) != 4:
        sys.exit(__doc__)
    tsv, out, undo = argv[1:]
    rows, problems = load(tsv)
    if not problems:
        flat, mids, problems = flatten(rows)
    if problems:
        print("清單有問題，沒有產出：", *problems, sep="\n  ", file=sys.stderr)
        sys.exit(1)
    version = out.replace("\\", "/").rsplit("/", 1)[-1]
    with open(out, "w", encoding="utf-8", newline="\n") as f:
        f.write(apply_sql(flat, mids, version))
    with open(undo, "w", encoding="utf-8", newline="\n") as f:
        f.write(undo_sql(flat, version))
    changed = sum(1 for a, b in zip(rows, flat) if a[1] != b[1])
    print(f"ok：{len(flat)} 筆，其中 {changed} 筆是連續合併、已改指最後保留的編號")


if __name__ == "__main__":
    main(sys.argv)
