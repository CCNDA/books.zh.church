#!/bin/bash
# 公開 API 的 CORS 只開唯讀（Asana 1220496582843493；小布 11/13 附註）：
#   Access-Control-Allow-Methods 只有 GET, OPTIONS；Allow-Headers 不含 X-Api-Key、Authorization。
# 不需要資料庫：OPTIONS 在連資料庫之前就回 204；/version 只讀 VERSION 檔。
# 用法：bash tools/test_api_cors.sh [port]　（在 repo 根目錄跑；用 php -S 起 public/api/index.php）
set -u
ROOT=$(cd "$(dirname "$0")/.." && pwd); PORT=${1:-8797}; B="http://127.0.0.1:$PORT"
okn=0; ngn=0
ok(){ okn=$((okn+1)); echo "  ✓ $1"; }
ng(){ ngn=$((ngn+1)); echo "  ✗ $1 ${2:-}"; }
if curl -s -o /dev/null --max-time 2 "$B/"; then echo "port $PORT 已經有東西在跑，停"; exit 2; fi
LOG=$(mktemp)
php -S 127.0.0.1:$PORT "$ROOT/public/api/index.php" > "$LOG" 2>&1 &
PID=$!
trap 'kill $PID 2>/dev/null; rm -f "$LOG"' EXIT
for i in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null --max-time 1 -X OPTIONS "$B/api/books" && break; sleep 0.3; done

hdr(){ curl -s -o /dev/null -D - --max-time 5 "$@" | tr -d '\r'; }
val(){ echo "$1" | grep -i "^$2:" | head -1 | sed 's/^[^:]*: *//'; }

echo "1. 預檢（OPTIONS，別的網站想用 POST＋X-Api-Key）"
h=$(hdr -X OPTIONS -H "Origin: https://example.org" -H "Access-Control-Request-Method: POST" -H "Access-Control-Request-Headers: X-Api-Key" "$B/api/books")
echo "$h" | head -1 | grep -q " 204" && ok "回 204" || ng "不是 204" "[$(echo "$h" | head -1)]"
m=$(val "$h" "Access-Control-Allow-Methods")
[ "$m" = "GET, OPTIONS" ] && ok "Allow-Methods 只有 GET, OPTIONS" || ng "Allow-Methods 不對" "[$m]"
a=$(val "$h" "Access-Control-Allow-Headers")
echo "$a" | grep -qi "x-api-key\|authorization" && ng "Allow-Headers 還有金鑰類標頭" "[$a]" || ok "Allow-Headers 沒有 X-Api-Key、Authorization（$a）"
[ "$(val "$h" "Access-Control-Allow-Origin")" = "*" ] && ok "Allow-Origin 還是 *（公開唯讀 API）" || ng "Allow-Origin 不見了"
echo "$h" | grep -qi "^Access-Control-Allow-Credentials" && ng "不該有 Allow-Credentials" || ok "沒有 Allow-Credentials"

echo "2. 一般 GET（/api/version）"
h=$(hdr -H "Origin: https://example.org" "$B/api/version")
echo "$h" | head -1 | grep -q " 200" && ok "回 200" || ng "不是 200" "[$(echo "$h" | head -1)]"
[ "$(val "$h" "Access-Control-Allow-Methods")" = "GET, OPTIONS" ] && ok "GET 回應的 Allow-Methods 也只有 GET, OPTIONS" || ng "GET 回應的 Allow-Methods 不對" "[$(val "$h" "Access-Control-Allow-Methods")]"
[ "$(val "$h" "Access-Control-Allow-Origin")" = "*" ] && ok "別的網站仍然讀得到（Allow-Origin *）" || ng "Allow-Origin 不見了"

echo "3. 伺服器沒有 PHP 錯誤"
n=$(grep -ciE "PHP (Fatal|Warning|Parse)|Uncaught" "$LOG"); [ "$n" = 0 ] && ok "沒有 Fatal／Warning" || ng "有 $n 行錯誤" "$(grep -iE 'PHP (Fatal|Warning|Parse)|Uncaught' "$LOG" | head -2)"
echo "結果：通過 $okn、失敗 $ngn"
[ $ngn -eq 0 ]
