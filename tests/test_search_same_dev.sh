#!/usr/bin/env bash
# 關鍵字搜尋改寫前後，API 回的東西要一模一樣（Asana 1219452076659635；開發庫 books_dev 唯讀，不寫入資料庫）
# ★ 會把開發機 MariaDB 的 general_log 打開約一秒（看實際送出的 SQL），跑完關掉並刪紀錄檔；只能在開發機跑
# 做法：同一個開發庫，起兩個 php 內建伺服器——<新版 repo> 和 <對照 repo>（通常是 origin/main 的 worktree），
#       同一批網址各打一次，比對回應的 data 整包（JSON 排序後逐字比）。
# 用法：bash tests/test_search_same_dev.sh <新版 repo 根目錄> <對照 repo 根目錄> [port，預設 8851；對照用 port+1]
set -u
NEW=$(cd "${1:?新版 repo}" && pwd); OLD=$(cd "${2:?對照 repo}" && pwd); P1=${3:-8851}; P2=$((P1 + 1))
# 這支會 SET GLOBAL general_log（整台生效）：只准在開發機跑。「有 books_dev 這個庫」不等於「這台是開發機」（小布 2026-12-05）
DEV_HOSTS="${BOOKS_DEV_HOSTS:-cora-lab}"
case " $DEV_HOSTS " in *" $(hostname) "*) ;; *) echo "這台是 $(hostname)，不在開發機名單（$DEV_HOSTS）裡，停"; exit 2 ;; esac
[ "$(sudo mariadb -N books_dev -e 'select database()' 2>/dev/null)" = books_dev ] || { echo "不是 books_dev，停"; exit 2; }
COPIED=()
for W in "$NEW" "$OLD"; do
  if [ ! -f "$W/config/app.local.php" ]; then mkdir -p "$W/config"; cp /srv/dev/books.zh.church/config/app.local.php "$W/config/app.local.php"; COPIED+=("$W/config/app.local.php"); fi
done
(cd "$NEW" && exec php -S 127.0.0.1:$P1 -t public public/api/index.php) > /tmp/ssame_$P1.log 2>&1 & S1=$!
(cd "$OLD" && exec php -S 127.0.0.1:$P2 -t public public/api/index.php) > /tmp/ssame_$P2.log 2>&1 & S2=$!
trap 'kill $S1 $S2 2>/dev/null; sudo mariadb -e "SET GLOBAL general_log=OFF;" 2>/dev/null; sudo rm -f /tmp/ssame_general_$$.log; for f in "${COPIED[@]:-}"; do [ -n "$f" ] && rm -f "$f"; done' EXIT
sleep 1
pass=0; fail=0
CAT=$(sudo mariadb -N books_dev -e "select category_id from books where is_published=1 and category_id is not null group by category_id order by count(*) desc limit 1")
PER=$(sudo mariadb -N books_dev -e "select person_id from book_persons group by person_id order by count(*) desc limit 1")
PUB=$(sudo mariadb -N books_dev -e "select publisher_id from editions where publisher_id is not null group by publisher_id order by count(*) desc limit 1")
URLS=(
  "/books?q=%E7%A5%9E"                              # 神：命中很多
  "/books?q=%E7%9A%84"                              # 的
  "/books?q=a"
  "/books?q=%25"                                    # %
  "/books?q=%E7%A6%B1%E5%91%8A"                     # 禱告
  "/books?q=%E7%A6%B1%E5%91%8A&page=2"
  "/books?q=%E7%A6%B1%E5%91%8A&page=9999"           # 超過最後一頁：走補 COUNT 那條
  "/books?q=zzqqxx-no-such"                         # 沒命中
  "/books?q=978-986"                                # 帶連字號
  "/books?q=%E7%A5%9E&category=$CAT"                # 關鍵字＋分類（WHERE 用到索引以外的欄位）
  "/books?q=%E7%A5%9E&person=$PER"
  "/books?q=%E7%A5%9E&publisher=$PUB"
  "/books?q=%E7%A5%9E&lang=zh-Hant"
  "/books?q=%E7%A5%9E&year_from=2015&year_to=2020"
  "/books?q=%E7%A5%9E&per_page=50"
  "/books?q=%E7%A6%B1%E5%91%8A&deep=1"              # deep 不走瘦表：不該受影響
  "/books"                                          # 沒有關鍵字：不該受影響
  "/books?category=$CAT"
)
for u in "${URLS[@]}"; do
  a=$(curl -s -w ' %{http_code}' "http://127.0.0.1:$P1/api$u" -o /tmp/ssame_a.json)
  b=$(curl -s -w ' %{http_code}' "http://127.0.0.1:$P2/api$u" -o /tmp/ssame_b.json)
  r=$(python3 - <<'PY'
import json
try:
    a = json.load(open('/tmp/ssame_a.json', encoding='utf-8')); b = json.load(open('/tmp/ssame_b.json', encoding='utf-8'))
except Exception as e:
    print('JSON 讀不了', e); raise SystemExit
da, db_ = a.get('data'), b.get('data')
n = len(da.get('items', da.get('books', []))) if isinstance(da, dict) else -1
same = json.dumps(da, sort_keys=True, ensure_ascii=False) == json.dumps(db_, sort_keys=True, ensure_ascii=False)
print(('SAME' if same and da is not None else 'DIFF'), 'total=%s 本頁=%s' % (da.get('total') if isinstance(da, dict) else '?', n))
PY
)
  if [ "$a" = " 200" ] && [ "$b" = " 200" ] && [ "${r%% *}" = SAME ]; then pass=$((pass+1)); echo "  PASS $u  $r"; else fail=$((fail+1)); echo "  FAIL $u  新$a 對照$b $r"; fi
done
# 新版那一句真的用到窄索引（開發庫本來就會選它；這裡確認語法寫對、索引名字存在）
grep -q "FORCE INDEX (idx_id_pub_created)" "$NEW/public/api/index.php" && { pass=$((pass+1)); echo "  PASS 新版有 FORCE INDEX (idx_id_pub_created)"; } || { fail=$((fail+1)); echo "  FAIL 新版沒有 FORCE INDEX"; }
# 只有「只有關鍵字」時才套用（帶分類時正式庫實測反而慢 8～19 倍）：打開一般查詢紀錄，看實際送出去的 SQL
GL=/tmp/ssame_general_$$.log
sudo mariadb -e "SET GLOBAL general_log_file='$GL'; SET GLOBAL general_log=ON;" 2>/dev/null
curl -s -o /dev/null "http://127.0.0.1:$P1/api/books?q=ssamekwonly"
curl -s -o /dev/null "http://127.0.0.1:$P1/api/books?q=ssamewithcat&category=$CAT"
curl -s -o /dev/null "http://127.0.0.1:$P1/api/books?q=ssamewithyear&year_from=2015"
sudo mariadb -e "SET GLOBAL general_log=OFF;" 2>/dev/null
# 紀錄裡一句 SQL 會跨好幾行：先把整份紀錄切成一句一句（以「序號 Execute／Prepare／Query」開頭），再找帶記號的那一句
stmt_has() {   # stmt_has <記號>：印「看到幾句帶這個記號的 Execute」「其中幾句有 FORCE INDEX」
  sudo cat "$GL" | python3 -c '
import re, sys
mark = sys.argv[1]
log = sys.stdin.buffer.read().decode("utf-8", "replace")
parts = re.split(r"\n(?=(?:\d{6}\s+\d+:\d+:\d+)?\s*\d+ (?:Execute|Prepare|Query|Close stmt|Connect|Quit|Init DB)\t)", log)
ex = [p for p in parts if re.match(r"(?:\d{6}\s+\d+:\d+:\d+)?\s*\d+ Execute\t", p) and mark in p]
print(len(ex), sum("FORCE INDEX (idx_id_pub_created)" in p for p in ex))
' "$1"
}
read kw_n kw <<<"$(stmt_has ssamekwonly)"
read ct_n ct <<<"$(stmt_has ssamewithcat)"
read yr_n yr <<<"$(stmt_has ssamewithyear)"
seen=$((ct_n + yr_n)); sudo rm -f "$GL"
[ "${kw_n:-0}" -ge 1 ] && [ "$kw" = "$kw_n" ] && { pass=$((pass+1)); echo "  PASS 只有關鍵字：送出去的 SQL 有 FORCE INDEX（$kw／$kw_n 句）"; } || { fail=$((fail+1)); echo "  FAIL 只有關鍵字卻沒有 FORCE INDEX（${kw:-?}／${kw_n:-?} 句）"; }
[ "$ct" = 0 ] && [ "$yr" = 0 ] && [ "$seen" -ge 2 ] && { pass=$((pass+1)); echo "  PASS 帶分類、帶年份：送出去的 SQL 沒有 FORCE INDEX（看了 $seen 句）"; } || { fail=$((fail+1)); echo "  FAIL 帶其他篩選不該有 FORCE INDEX（分類 $ct、年份 $yr、看到 $seen 句）"; }
[ "$(sudo mariadb -N books_dev -e "select count(*) from information_schema.statistics where table_schema='books_dev' and table_name='books' and index_name='idx_id_pub_created'")" = 3 ] && { pass=$((pass+1)); echo "  PASS 開發庫有 idx_id_pub_created（3 欄）"; } || { fail=$((fail+1)); echo "  FAIL 開發庫沒有這個索引"; }
grep -c -i "fatal\|warning\|exception" /tmp/ssame_$P1.log | { read n; [ "$n" = 0 ] && echo "  PASS 新版伺服器 log 沒有錯誤" || { echo "  FAIL 新版伺服器 log 有 $n 行錯誤"; exit 1; }; } && pass=$((pass+1)) || fail=$((fail+1))
rm -f /tmp/ssame_a.json /tmp/ssame_b.json
echo; echo "OK $pass / FAIL $fail"; [ "$fail" -eq 0 ]
