#!/usr/bin/env bash
# 用「真的 nginx」載 deploy/nginx-books.conf，實打每一頁看 CSP 標頭（Asana 1221697650481812）
# 只換掉跟主機有關的部分：root 指到這個 worktree、listen 改本機高位埠、拿掉 ssl／cora-blocks include、log 寫到暫存目錄。
# 不用 sudo、不動系統 nginx。用法：bash tests/test_nginx_csp_dev.sh <repo 根目錄> [port]
set -u
W=$(cd "${1:?worktree}" && pwd); PORT=${2:-8848}
T=$(mktemp -d /tmp/ngxcsp.XXXX); mkdir -p "$T/logs"
# 設定檔裡的相對 include（fastcgi.conf、snippets/fastcgi-php.conf）從 -p 目錄找；這兩個是 Ubuntu nginx 套件的檔，
# 12/21 從正式機原樣複製到 tests/nginx-ubuntu/（cora-lab 的 nginx.org 版沒有）
cp -r "$W/tests/nginx-ubuntu/." "$T/"
NGX=(/usr/sbin/nginx -p "$T" -e "$T/logs/error.log" -c "$T/nginx.conf")
CFG_COPIED=0
if [ ! -f "$W/config/app.local.php" ]; then cp /srv/dev/books.zh.church/config/app.local.php "$W/config/app.local.php"; CFG_COPIED=1; fi
python3 - "$W" "$T" "$PORT" <<'EOF'
import re, sys
w, t, port = sys.argv[1:4]
s = open(w + "/deploy/nginx-books.conf", encoding="utf-8").read()
s = s.replace("/home/ubuntu/books", w)
s = re.sub(r"\n\s*listen [^\n]*", "", s)
s = s.replace("server_name books.zh.church;", "listen 127.0.0.1:%s;\n    server_name books.zh.church;" % port)
s = re.sub(r"\n\s*ssl_certificate[^\n]*", "", s)
s = re.sub(r"\n\s*include /etc/nginx/cora-blocks/[^\n]*", "", s)
s = re.sub(r"/var/log/nginx/", t + "/logs/", s)
# 系統 php-fpm 的 socket 這個帳號連不到：改接下面自己開的 php-fpm
s = s.replace("unix:/run/php/php8.3-fpm.sock", "unix:" + t + "/fpm.sock")
main = ("pid %s/nginx.pid;\nerror_log %s/logs/error.log;\nevents {}\nhttp {\n include /etc/nginx/mime.types;\n"
        " client_body_temp_path %s/cb; proxy_temp_path %s/px; fastcgi_temp_path %s/fc; uwsgi_temp_path %s/uw; scgi_temp_path %s/sc;\n"
        " access_log %s/logs/access.log;\n%s\n}\n") % ((t,) * 8 + (s,))
open(t + "/nginx.conf", "w", encoding="utf-8").write(main)
EOF
# 自己開一個 php-fpm（同一版 8.3，只聽暫存目錄的 socket）
printf "[global]\npid=%s/fpm.pid\nerror_log=%s/logs/fpm.log\n[www]\nlisten=%s/fpm.sock\npm=static\npm.max_children=2\n" "$T" "$T" "$T" > "$T/fpm.conf"
/usr/sbin/php-fpm8.3 -y "$T/fpm.conf" -p "$T" 2>>"$T/logs/fpm.log"; sleep 0.5
pass=0; fail=0; ok(){ echo "  PASS $1"; pass=$((pass+1)); }; ng(){ echo "  FAIL $1"; fail=$((fail+1)); }
"${NGX[@]}" -t 2>&1 | tail -1 | grep -q "successful" && ok "nginx -t 通過" || { ng "nginx -t 失敗"; "${NGX[@]}" -t; }
"${NGX[@]}" 2>/dev/null; sleep 0.5
csp(){ curl -s -o /dev/null -D - -H "Host: books.zh.church" "http://127.0.0.1:$PORT$1" | tr -d '\r' | sed -n 's/^[Cc]ontent-[Ss]ecurity-[Pp]olicy: //p'; }
code(){ curl -s -o /dev/null -w '%{http_code}' -H "Host: books.zh.church" "http://127.0.0.1:$PORT$1"; }
relaxed(){ grep -q "frame-src https:" <<< "$1" && grep -qE "script-src [^;]*https:;" <<< "$1"; }
strict(){ grep -q "frame-src 'none'" <<< "$1" && ! grep -qE "script-src [^;]*https:;" <<< "$1"; }
for u in "/" "/?q=%E7%A6%B1%E5%91%8A" "/index.html" "/book/105876" "/book.php?id=105876" "/person/16856" "/publisher/2259"; do
  c=$(csp "$u"); s=$(code "$u"); [ "$s" = 200 ] && relaxed "$c" && ok "$u（$s）放寬版" || ng "$u（$s）不是 200 或不是放寬版：${c:0:80}"
done
for u in "/login.php" "/me.php" "/about.html" "/api.html" "/changelog.php" "/api/version" "/admin/" "/sso_callback.php" "/assets/ads.js?v=1" "/no-such-page"; do
  c=$(csp "$u"); s=$(code "$u"); [ "${s:0:1}" != 5 ] && [ -n "$c" ] && strict "$c" && ok "$u（$s）嚴格版" || ng "$u（$s）5xx 或不是嚴格版：${c:0:80}"
done
# 2026-12-29（Asana 1221869054782067）：作者／出版社頁直接打 .php 會 301 到短網址
for u in "/person.php?id=16856" "/publisher.php?id=2259"; do s=$(code "$u"); [ "$s" = 301 ] && ok "$u 301" || ng "$u 不是 301（$s）"; done
n=$(curl -s -o /dev/null -D - -H "Host: books.zh.church" "http://127.0.0.1:$PORT/book/105876" | grep -ci '^content-security-policy:'); [ "$n" = 1 ] && ok "書頁只有一條 CSP 標頭" || ng "書頁 CSP 標頭 $n 條"
"${NGX[@]}" -s stop 2>/dev/null; kill "$(cat "$T/fpm.pid" 2>/dev/null)" 2>/dev/null; sleep 0.3
grep -E "PHP (Fatal|Warning)" "$T/logs/"*.log 2>/dev/null | head -3
[ $CFG_COPIED = 1 ] && rm -f "$W/config/app.local.php"
rm -rf "$T"
echo "通過 $pass，失敗 $fail"; [ $fail = 0 ]
