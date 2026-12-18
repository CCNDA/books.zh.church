#!/usr/bin/env bash
# 書目網搜尋 API：關鍵字裡的萬用字元與只有連字號（Asana 1221216228609436、PR #36）
# 開發庫 books_dev 唯讀實測，數字跟直接查庫比對；不寫入資料庫
# 用法：bash tests/test_search_api_dev.sh <repo 根目錄> [port]
set -u
W=$(cd "${1:?worktree}" && pwd); PORT=${2:-8845}; cd "$W"
q(){ sudo mariadb -N books_dev -e "$1" 2>/dev/null; }
[ "$(q 'select database()')" = books_dev ] || { echo "不是 books_dev，停"; exit 2; }
CFG_COPIED=0
if [ ! -f config/app.local.php ]; then cp /srv/dev/books.zh.church/config/app.local.php config/app.local.php; CFG_COPIED=1; fi
pass=0; fail=0; ok(){ echo "  PASS $1"; pass=$((pass+1)); }; ng(){ echo "  FAIL $1"; fail=$((fail+1)); }
php -S 127.0.0.1:$PORT -t public public/api/index.php > /tmp/searchapi_$PORT.log 2>&1 & SRV=$!; sleep 1
trap 'kill $SRV 2>/dev/null; [ $CFG_COPIED = 1 ] && rm -f config/app.local.php' EXIT
total(){ curl -s "http://127.0.0.1:$PORT/api/books?per_page=1&q=$1" | python3 -c "import json,sys;print(json.load(sys.stdin)['data']['total'])"; }
ALL=$(total "")
echo "全部上架 $ALL 本"
# 搜尋欄（book_search.search_key）裡真的含這個字的上架書數
# 用跟 API 一樣的 LIKE 跳脫比對（utf8mb4_unicode_ci 下全形 ％ 也算 %，例 #89054，這是想要的）
has(){ local e; e=$(printf '%s' "$1" | sed -e 's/[%_]/\\&/g'); q "select count(*) from book_search bs join books b on b.book_id=bs.book_id and b.is_published=1 where bs.search_key like concat('%', '$e', '%')"; }

N=$(total "%25"); E=$(has '%')
[ "$N" -lt "$ALL" ] && [ "$N" = "$E" ] && ok "q=% 只配到真的含 % 的 $N 本（不是全部 $ALL）" || ng "q=% 回 $N，庫裡含 % 的 $E"
N=$(total "_"); E=$(has '_')
[ "$N" -lt "$ALL" ] && [ "$N" = "$E" ] && ok "q=_ 只配到真的含 _ 的 $N 本" || ng "q=_ 回 $N，庫裡含 _ 的 $E"
N=$(total "-"); E=$(has '-')
[ "$N" -lt "$ALL" ] && [ "$N" = "$E" ] && ok "q=- 只配到真的含 - 的 $N 本（以前是全部）" || ng "q=- 回 $N，庫裡含 - 的 $E，全部 $ALL"
N=$(total "--"); E=$(has '--')
[ "$N" -lt "$ALL" ] && [ "$N" = "$E" ] && ok "q=-- 只配到含 -- 的 $N 本" || ng "q=-- 回 $N，庫裡含 -- 的 $E"
# 帶連字號的 ISBN 照舊找得到（q2 拿掉連字號那條路還在）
ISBN=$(q "select isbn13 from books where is_published=1 and isbn13 like '978%' limit 1")
H="${ISBN:0:3}-${ISBN:3:3}-${ISBN:6}"
N=$(total "$H")
[ "$N" -ge 1 ] && ok "帶連字號的 ISBN $H 找得到（$N 本）" || ng "帶連字號的 ISBN $H 找不到"
N=$(total "%E7%A5%9E")
[ "$N" -gt 1000 ] && ok "一般關鍵字「神」照舊 $N 本" || ng "「神」只有 $N 本"

echo "== $pass passed, $fail failed"; [ $fail = 0 ]
