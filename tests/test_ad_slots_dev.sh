#!/usr/bin/env bash
# 頁尾廣告：開發庫 books_dev 唯讀實測，看「實際輸出的頁面」有沒有廣告、位置對不對（Asana 1221697650481812）
# 用法：bash tests/test_ad_slots_dev.sh <repo 根目錄> [port]
set -u
W=$(cd "${1:?worktree}" && pwd); PORT=${2:-8846}; cd "$W"
q(){ sudo mariadb -N books_dev -e "$1" 2>/dev/null; }
[ "$(q 'select database()')" = books_dev ] || { echo "不是 books_dev，停"; exit 2; }
CFG_COPIED=0
if [ ! -f config/app.local.php ]; then cp /srv/dev/books.zh.church/config/app.local.php config/app.local.php; CFG_COPIED=1; fi
pass=0; fail=0; ok(){ echo "  PASS $1"; pass=$((pass+1)); }; ng(){ echo "  FAIL $1"; fail=$((fail+1)); }
php -S 127.0.0.1:$PORT -t public tests/pp_router.php > /tmp/adslot_$PORT.log 2>&1 & SRV=$!; sleep 1
B=/tmp/adslot_body_$PORT
get(){ curl -s -o $B -w '%{http_code}' "http://127.0.0.1:$PORT$1"; }
# 有廣告：剛好一個 data-ads，位置在最後一個 </main> 之後、<footer> 之前
placed(){ python3 - "$B" <<'EOF'
import sys
s = open(sys.argv[1], encoding="utf-8").read()
n = s.count("data-ads")
a, m, f = s.find("data-ads"), s.rfind("</main>"), s.find("<footer>")
print("ok" if n == 1 and m != -1 and f != -1 and m < a < f and s.count("/assets/ads.js?v=") == 1 else f"bad n={n} a={a} main={m} foot={f}")
EOF
}
none(){ ! grep -qE 'data-ads|/assets/ads\.js' $B; }

BID=$(q "select book_id from books where is_published=1 order by book_id desc limit 1")
PID=$(q "select bp.person_id from book_persons bp join books b on b.book_id=bp.book_id and b.is_published=1 group by bp.person_id order by count(*) desc limit 1")
VID=$(q "select e.publisher_id from editions e join books b on b.book_id=e.book_id and b.is_published=1 group by e.publisher_id order by count(*) desc limit 1")
echo "書 $BID／作者 $PID／出版社 $VID"

for u in "/book.php?id=$BID" "/person/$PID" "/publisher/$VID" "/" "/index.html?q=%E7%A6%B1%E5%91%8A"; do
  c=$(get "$u"); r=$(placed)
  [ "$c" = 200 ] && [ "$r" = ok ] && ok "$u 有一個廣告、在 </main> 後 <footer> 前" || ng "$u（$c，$r）"
done
# 書頁：廣告在所有內容區（摘要、延伸連結、版本資訊）之後
get "/book.php?id=$BID" > /dev/null
python3 - "$B" <<'EOF' && ok "書頁廣告在版本資訊、延伸連結之後" || ng "書頁廣告插在內容中間"
import sys
s = open(sys.argv[1], encoding="utf-8").read()
a = s.find("data-ads")
sys.exit(0 if all(s.find(k) < a for k in ('id="secEditions"', 'id="secLinks"', 'id="bookData"')) else 1)
EOF

for u in "/book.php?id=999999999" "/person.php?id=999999999" "/login.php" "/me.php" "/about.html" "/api.html" "/changelog.php" "/api/version"; do
  c=$(get "$u")
  none && ok "$u（$c）沒有廣告" || ng "$u（$c）出現廣告"
done
c=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/assets/ads.js"); [ "$c" = 200 ] && ok "/assets/ads.js 200" || ng "/assets/ads.js $c"

kill $SRV 2>/dev/null; rm -f $B
[ $CFG_COPIED = 1 ] && rm -f config/app.local.php
grep -E 'PHP (Fatal|Warning|Notice|Deprecated)' /tmp/adslot_$PORT.log && ng "PHP 有錯誤／警告" || ok "PHP 沒有錯誤、警告"
rm -f /tmp/adslot_$PORT.log
echo "通過 $pass，失敗 $fail"; [ $fail = 0 ]
