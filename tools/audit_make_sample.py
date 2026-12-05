# 檢核點 4 抽樣名單：上架書的 edition 依來源分層，每個來源至少 3 本、共 100 本，其餘按來源本數比例；固定亂數種子可重現。
# 抽樣母體用開發庫 books_dev（這台沒有正式庫帳號）；站上的值之後由公開 API 取，正式站沒有的那本會標出來。
# python3 make_sample.py <輸出.tsv> [種子]
import subprocess, sys

out, seed = sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 20261205
TOTAL, FLOOR = 100, 3


def q(sql):
    p = subprocess.run(['sudo', 'mariadb', '-N', '-B', 'books_dev', '-e', sql], capture_output=True, text=True, check=True)
    return [l.split('\t') for l in p.stdout.splitlines()]


WHERE = "b.is_published = 1 AND e.source_url IS NOT NULL AND e.source_url <> ''"
cnt = {s: int(n) for s, n in q(f"SELECT e.source, COUNT(*) FROM editions e JOIN books b USING(book_id) WHERE {WHERE} GROUP BY 1")}
quota = {s: min(FLOOR, n) for s, n in cnt.items()}
rest = TOTAL - sum(quota.values()); tot = sum(cnt.values())
frac = sorted(((rest * n / tot, s) for s, n in cnt.items()), reverse=True)
for f, s in frac:
    quota[s] += int(f)
left = TOTAL - sum(quota.values())
for f, s in sorted(((f - int(f), s) for f, s in frac), reverse=True)[:left]:
    quota[s] += 1
per = {}
for s, k in quota.items():
    per[s] = q(f"SELECT e.book_id, e.edition_id, e.source, e.source_url FROM editions e JOIN books b USING(book_id) WHERE {WHERE} AND e.source = '{s}' ORDER BY RAND({seed}) LIMIT {k}")
rows = []
while any(per.values()):          # 各來源輪流排，不連續打同一個書房
    for s in sorted(per):
        if per[s]:
            rows.append(per[s].pop(0))
with open(out, 'w', encoding='utf-8') as f:
    for r in rows:
        f.write('\t'.join(r) + '\n')
print('母體', tot, '個上架版本；抽', len(rows), '；各來源：', ' '.join(f'{s}{quota[s]}' for s in sorted(quota, key=lambda x: -cnt[x])))
