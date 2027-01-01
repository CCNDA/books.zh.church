#!/usr/bin/env bash
# 分類頁 category.php／作者頁 person.php／出版社頁 publisher.php：開發庫 books_dev 唯讀實測
# 2026-11-27（Asana 1220588345978224）；2026-12-17 擴充分類頁、可索引短網址 canonical 與 50 本分頁（Asana 1221344504318212）
# 2026-12-29（Asana 1221869054782067）：直接打 .php?id=N 會 301 到短網址；內容改走短網址（tests/pp_router.php 模擬 nginx rewrite）；沒書的頁 noindex,follow
# 用法：bash tests/test_pp_pages_dev.sh <repo 根目錄> [port]
set -u
W=$(cd "${1:?worktree}" && pwd); PORT=${2:-8844}; cd "$W"
q(){ sudo mariadb -N books_dev -e "$1" 2>/dev/null; }
[ "$(q 'select database()')" = books_dev ] || { echo "不是 books_dev，停"; exit 2; }
CFG_COPIED=0
if [ ! -f config/app.local.php ]; then cp /srv/dev/books.zh.church/config/app.local.php config/app.local.php; CFG_COPIED=1; fi
pass=0; fail=0; ok(){ echo "  PASS $1"; pass=$((pass+1)); }; ng(){ echo "  FAIL $1"; fail=$((fail+1)); }
php -S 127.0.0.1:$PORT -t public tests/pp_router.php > /tmp/pppage_$PORT.log 2>&1 & SRV=$!; sleep 1
# 數字 id 的 .php?id=N[&page=M] 換成短網址 /T/N[?page=M]（跟正式站 nginx 一樣）；非數字的照打 .php（應 404）
short(){ echo "$1" | sed -E 's#^/(person|publisher|category)\.php\?id=([0-9]+)(&page=(.*))?$#/\1/\2?page=\4#; s#\?page=$##'; }
get(){ curl -s -o /tmp/pppage_body -w '%{http_code}' "http://127.0.0.1:$PORT$(short "$1")"; }
raw(){ curl -s -o /tmp/pppage_body -w '%{http_code} %{redirect_url}' "http://127.0.0.1:$PORT$1"; }
has(){ grep -qF -- "$1" /tmp/pppage_body; }

PID=$(q "select bp.person_id from book_persons bp join books b on b.book_id=bp.book_id and b.is_published=1 group by bp.person_id order by count(distinct bp.book_id) desc limit 1")
PNAME=$(q "select name from persons where person_id=$PID")
N=$(q "select count(distinct bp.book_id) from book_persons bp join books b on b.book_id=bp.book_id and b.is_published=1 where bp.person_id=$PID")
echo "作者 $PID（$N 本）"
[ "$(get "/person.php?id=$PID")" = 200 ] && ok "200" || ng "不是 200"
has "<h1 class=\"serif\">$PNAME</h1>" && ok "h1 是作者名（伺服器端輸出）" || ng "h1 不對"
has "<b>$N</b> 本書" && ok "書數 $N" || ng "書數不對"
has "<link rel=\"canonical\" href=\"https://books.zh.church/person/$PID\">" && ok "canonical 指向 /person/$PID" || ng "canonical 不對"
has '"@type":"Person"' && ok "JSON-LD Person" || ng "沒有 JSON-LD"
C=$(grep -o 'href="/book/[0-9]*"' /tmp/pppage_body | wc -l); [ "$C" -ge 1 ] && [ "$C" -le 50 ] && ok "列出 $C 本（≤50）" || ng "書單筆數 $C"
has "href=\"/?person=$PID\">" && ok "保留連到首頁篩選" || ng "沒有首頁篩選連結"
has 'href="/person/' && ok "合作者連到 /person/ 短網址" || ng "沒有合作者連結"
has '簡介' && ng "出現簡介字樣" || ok "沒有簡介區塊"
if [ "$N" -gt 50 ]; then
  has "<link rel=\"next\" href=\"https://books.zh.church/person/$PID?page=2\">" && ok "第 1 頁有 rel=next" || ng "缺少 rel=next"
  [ "$(get "/person.php?id=$PID&page=2")" = 200 ] && ok "第 2 頁 200" || ng "第 2 頁不是 200"
  has "<link rel=\"canonical\" href=\"https://books.zh.church/person/$PID?page=2\">" && ok "第 2 頁 canonical" || ng "第 2 頁 canonical 不對"
  has "<link rel=\"prev\" href=\"https://books.zh.church/person/$PID\">" && ok "第 2 頁 rel=prev 回第 1 頁" || ng "第 2 頁缺少 rel=prev"
fi
[ "$(get "/person.php?id=$PID&page=99999")" = 404 ] && ok "分頁超界 404" || ng "分頁超界不是 404"
has 'noindex' && ok "超界頁 noindex" || ng "超界頁沒 noindex"
[ "$(get "/person.php?id=$PID&page=abc")" = 404 ] && ok "非數字頁碼 404" || ng "非數字頁碼不是 404"
[ "$(get "/person.php?id=999999999")" = 404 ] && ok "不存在 404" || ng "不存在不是 404"
has 'noindex' && ok "404 頁 noindex" || ng "404 頁沒 noindex"
[ "$(get "/person.php?id=abc")" = 404 ] && ok "非數字 404" || ng "非數字不是 404"
# 舊網址 301
[ "$(raw "/person.php?id=$PID")" = "301 https://books.zh.church/person/$PID" ] && ok "person.php?id=$PID 301 到 /person/$PID" || ng "person.php 沒 301（$(raw "/person.php?id=$PID")）"
if [ "$N" -gt 50 ]; then [ "$(raw "/person.php?id=$PID&page=2")" = "301 https://books.zh.church/person/$PID?page=2" ] && ok "第 2 頁 301 帶 page" || ng "第 2 頁 301 不對"; fi
[ "$(raw "/person.php?id=999999999")" = "404 " ] && ok "不存在的舊網址照舊 404、不轉" || ng "不存在的舊網址不是 404"
[ "$(raw "/person.php?id=$PID&page=99999")" = "404 " ] && ok "超界舊網址 404、不轉" || ng "超界舊網址不是 404"
get "/person/$PID" >/dev/null; has 'name="robots"' && ng "有書的作者頁不該有 robots" || ok "有書的作者頁沒有 noindex"
# 沒有上架書的作者：200、canonical、noindex,follow
TID=$(q "select p.person_id from persons p where not exists (select 1 from book_persons bp join books b on b.book_id=bp.book_id and b.is_published=1 where bp.person_id=p.person_id) order by p.person_id limit 1")
if [ -n "$TID" ]; then
  [ "$(get "/person/$TID")" = 200 ] && ok "沒書的作者 $TID 200" || ng "沒書的作者不是 200"
  has '<meta name="robots" content="noindex,follow">' && ok "沒書的作者 noindex,follow" || ng "沒書的作者沒 noindex"
  has "<link rel=\"canonical\" href=\"https://books.zh.church/person/$TID\">" && ok "沒書的作者 canonical 指自己" || ng "沒書的作者 canonical 不對"
else echo "  (開發庫沒有沒書的作者，跳過)"; fi

read -r VID CID <<< "$(q "select v.publisher_id, v.canonical_id from publishers v join editions e on e.publisher_id=v.publisher_id join books b on b.book_id=e.book_id and b.is_published=1 where v.canonical_id is not null and v.canonical_id<>v.publisher_id group by v.publisher_id order by count(*) desc limit 1")"
CNAME=$(q "select name_zh from publishers where publisher_id=$CID")
echo "出版社 變體 $VID → 正規 $CID"
[ "$(raw "/publisher.php?id=$VID")" = "301 https://books.zh.church/publisher/$CID" ] && ok "變體 publisher.php 301 到正規社短網址" || ng "變體 publisher.php 沒 301 到 /publisher/$CID"
[ "$(get "/publisher.php?id=$VID")" = 200 ] && ok "200" || ng "不是 200"
has "<h1 class=\"serif\">$CNAME</h1>" && ok "h1 是正規社名" || ng "h1 不對"
has "<link rel=\"canonical\" href=\"https://books.zh.church/publisher/$CID\">" && ok "變體頁 canonical 指向正規社 /publisher/$CID" || ng "canonical 不對"
has "href=\"/?publisher=$CID&amp;category=" && ok "常出分類連到首頁篩選" || ng "分類連結不對"
has '出版年份 <b>' && ok "有出版年份" || ng "沒有出版年份"
has '"@type":"Organization"' && ok "JSON-LD Organization" || ng "沒有 JSON-LD"

CATID=$(q "select b.category_id from books b where b.is_published=1 and b.category_id is not null group by b.category_id order by count(*) desc limit 1")
CATNAME=$(q "select name from categories where category_id=$CATID")
CATN=$(q "select count(*) from books where is_published=1 and category_id=$CATID")
echo "分類 $CATID（$CATNAME，$CATN 本）"
[ "$(get "/category.php?id=$CATID")" = 200 ] && ok "分類頁 200" || ng "分類頁不是 200"
has "<h1 class=\"serif\">$CATNAME</h1>" && ok "h1 是分類名" || ng "分類 h1 不對"
has "<link rel=\"canonical\" href=\"https://books.zh.church/category/$CATID\">" && ok "分類 canonical 指向 /category/$CATID" || ng "分類 canonical 不對"
has '"@type":"CollectionPage"' && ok "JSON-LD CollectionPage" || ng "沒有 CollectionPage JSON-LD"
CC=$(grep -o 'href="/book/[0-9]*"' /tmp/pppage_body | wc -l); [ "$CC" -ge 1 ] && [ "$CC" -le 50 ] && ok "分類頁列出 $CC 本（≤50）" || ng "分類頁書單筆數 $CC"
if [ "$CATN" -gt 50 ]; then
  has "<link rel=\"next\" href=\"https://books.zh.church/category/$CATID?page=2\">" && ok "分類第 1 頁有 rel=next" || ng "分類缺少 rel=next"
  [ "$(get "/category.php?id=$CATID&page=2")" = 200 ] && ok "分類第 2 頁 200" || ng "分類第 2 頁不是 200"
  has "<link rel=\"canonical\" href=\"https://books.zh.church/category/$CATID?page=2\">" && ok "分類第 2 頁 canonical" || ng "分類第 2 頁 canonical 不對"
fi
[ "$(get "/category.php?id=999999999")" = 404 ] && ok "分類不存在 404" || ng "分類不存在不是 404"
[ "$(raw "/category.php?id=$CATID")" = "301 https://books.zh.church/category/$CATID" ] && ok "category.php 301 到 /category/$CATID" || ng "category.php 沒 301"

# 逃逸：名字含 HTML 的作者（開發庫找不到就跳過，不寫入）
XID=$(q "select person_id from persons where name like '%<%' or name like '%&%' or name like '%\"%' limit 1")
if [ -n "$XID" ]; then get "/person.php?id=$XID" >/dev/null; grep -q '<h1 class="serif">[^<]*[<"][^<]*</h1>' /tmp/pppage_body && ng "名字沒逃逸" || ok "名字有逃逸（person $XID）"; else echo "  (開發庫沒有含 < & \" 的作者名，逃逸靠 ent_e)"; fi

kill $SRV 2>/dev/null
[ $CFG_COPIED = 1 ] && rm -f config/app.local.php
echo "結果：PASS $pass／FAIL $fail"
[ $fail -eq 0 ]
