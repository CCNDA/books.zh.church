#!/usr/bin/env bash
# 被併掉的作者編號 301：實打作者頁（需要一個可以寫的拋棄式資料庫，會改 person_redirects，不要給正式庫或共用開發庫）
# 用法：DB_HOST=… DB_NAME=…_person301 DB_USER=… DB_PASS=… bash tests/test_person_redirects_dev.sh [port]
# 資料庫要先跑過 2027-01-02_person_redirects.sql 和 _data.sql。跑完會把測試列刪掉、表名改回來。
set -u
cd "$(dirname "$0")/.."; PORT=${1:-3072}
case "${DB_NAME:-}" in *person301*) ;; *) echo "DB_NAME 要含 person301，停"; exit 2;; esac
[ -e config/app.local.php ] && { echo "有 config/app.local.php 會蓋過環境變數，停"; exit 2; }
q(){ sudo -n mariadb -N "$DB_NAME" -e "$1"; }
B=$(mktemp); L=$(mktemp)
php -S 127.0.0.1:"$PORT" -t public tests/pp_router.php > "$L" 2>&1 & SRV=$!
clean(){ kill $SRV 2>/dev/null; q "RENAME TABLE person_redirects_off TO person_redirects" 2>/dev/null
  q "DELETE FROM person_redirects WHERE reason = 'test' COLLATE utf8mb4_unicode_ci"; rm -f "$B" "$L"; }
trap clean EXIT; sleep 1
pass=0; fail=0
# t 名稱 路徑 預期「狀態碼 轉址目的地」
t(){ local r; r=$(curl -s -o "$B" -w '%{http_code} %{redirect_url}' "http://127.0.0.1:$PORT$2")
  if [ "$r" = "$3" ]; then echo "  PASS $1"; pass=$((pass+1)); else echo "  FAIL $1：$2 → $r（要 $3）"; fail=$((fail+1)); fi; }
S=https://books.zh.church
add(){ q "INSERT INTO person_redirects (old_person_id,new_person_id,reason) VALUES ($1,$2,'test')"; }

for p in 41741:21094 59486:32376 55743:22721 44597:18632; do o=${p%:*}; n=${p#*:}
  t "例子 $o 轉到 $n" "/person/$o" "301 $S/person/$n"; t "　$n 是 200、不再轉" "/person/$n" "200 "
  t "　person.php?id=$o 一次到位" "/person.php?id=$o" "301 $S/person/$n"; done
t "舊頁碼不帶過去" "/person/41741?page=2" "301 $S/person/21094"
t "頁碼不是數字照舊 404" "/person/41741?page=abc" "404 "
t "不存在的編號 404" "/person/999999999" "404 "
t "非數字編號 404" "/person.php?id=abc" "404 "
t "負數 404" "/person.php?id=-41741" "404 "
t "陣列 404" "/person.php?id[]=41741" "404 "
t "沒帶編號 404" "/person.php" "404 "
t "還在的作者不轉" "/person/21094" "200 "
t "別種頁不受影響（出版社）" "/publisher/41741" "404 "
t "拆成兩位以上的維持 404" "/person/49566" "404 "

add 900000001 900000002; add 900000002 900000003; add 900000003 21094
t "漏攤平的連鎖仍一次到最後" "/person/900000001" "301 $S/person/21094"
add 900000011 900000012; add 900000012 900000011
t "繞成一圈 404" "/person/900000011" "404 "
add 900000021 900000022
t "保留的那位也不在 404" "/person/900000021" "404 "
add 900000031 900000031
t "轉到自己 404" "/person/900000031" "404 "
add 21094 32376
t "編號還在就不看轉址表" "/person/21094" "200 "
H=$(q "SELECT p.person_id FROM persons p WHERE NOT EXISTS (SELECT 1 FROM book_persons bp JOIN books b ON b.book_id=bp.book_id AND b.is_published=1 WHERE bp.person_id=p.person_id) ORDER BY 1 LIMIT 1")
add 900000041 "$H"
t "保留的那位沒有上架書：照轉" "/person/900000041" "301 $S/person/$H"
t "　那一頁 200" "/person/$H" "200 "
grep -q 'content="noindex,follow"' "$B" && { echo "  PASS 　而且 noindex"; pass=$((pass+1)); } || { echo "  FAIL 　沒有 noindex"; fail=$((fail+1)); }

q "RENAME TABLE person_redirects TO person_redirects_off"
t "轉址表還沒建：404，不是 500" "/person/41741" "404 "
t "轉址表還沒建：正常作者照常" "/person/21094" "200 "
q "RENAME TABLE person_redirects_off TO person_redirects"
t "建回來又會轉" "/person/41741" "301 $S/person/21094"
grep -qi 'PHP \(Warning\|Notice\|Fatal\|Deprecated\)' "$L" && { echo "  FAIL PHP 有警告"; grep -i 'PHP ' "$L" | head -3; fail=$((fail+1)); } || { echo "  PASS PHP 沒有警告"; pass=$((pass+1)); }
echo "$pass 過、$fail 沒過"; [ $fail -eq 0 ]
