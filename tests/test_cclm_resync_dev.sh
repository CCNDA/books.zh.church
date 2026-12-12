#!/usr/bin/env bash
# 橄欖華宣換平台對帳：開發庫 books_dev 實測（真的新站清單）→ 試算 → 產 SQL → 套用 → 回讀 → 再算一次要 0 句 → import.php 預演 → 還原
# 用法：bash tests/test_cclm_resync_dev.sh <worktree> [新站 jsonl]        KEEP=1 不還原（要在測試站看畫面時用，看完自己還原）
# Asana 1221123310163357
set -u
W=$(cd "${1:?worktree}" && pwd); cd "$W"
J=${2:-crawler/data/cclm_wc_books.jsonl}
[ "$(hostname)" = cora-lab ] || { echo "只在 cora-lab 跑，停"; exit 2; }
q(){ sudo mariadb -N books_dev -e "$1" 2>/dev/null; }
[ "$(q 'select database()')" = books_dev ] || { echo "不是 books_dev，停"; exit 2; }
[ "$(php -r 'require "app/lib/db.php"; echo db()->query("select database()")->fetchColumn();')" = books_dev ] || { echo "這個 worktree 的設定不是連 books_dev，停"; exit 2; }
ok=0; bad=0; t(){ if [ "$2" = "$3" ]; then ok=$((ok+1)); echo "  ✓ $1（$2）"; else bad=$((bad+1)); echo "  ✗ $1：拿到 $2、要 $3"; fi; }
T=$(mktemp -d); ts=$(date +%Y%m%d-%H%M%S); BK=/srv/dev/backup/books_dev_cclm_e2e_$ts.sql
sudo sh -c "mariadb-dump books_dev editions links formats_prices books > $BK" && echo "備份 $BK（$(sudo du -m $BK | cut -f1) MB）" || { echo "備份失敗，停"; exit 2; }
snap(){ q "select concat_ws('|', (select count(*) from editions where source='cclm'), (select count(*) from editions where source='cclm' and source_url regexp '/product/[0-9]+\$'), (select count(*) from links l join editions e using(edition_id) where e.source='cclm' and l.link_type='buy' and l.url regexp '/product/[0-9]+\$'), (select count(*) from books where buy_links regexp 'cclm[.]com[.]tw/product/[0-9]+\"'), (select count(*) from formats_prices f join editions e using(edition_id) where e.source='cclm' and f.availability='Discontinued'), (select count(*) from formats_prices where availability='Discontinued'), (select count(*) from editions))"; }
B0=$(snap); echo "套用前（橄欖 edition｜舊網址 edition｜舊網址連結｜平面欄有舊網址的書｜橄欖已下架格式｜全庫已下架格式｜全庫 edition）：$B0"

echo "== 1. 沒帶 --expect：只給試算、不產 SQL"
php tools/cclm_resync.php "$J" $T/run0.sql $T/review0.tsv > $T/out0.txt; rc=$?
grep "試算" $T/out0.txt
t "exit code" $rc 3; t "沒有產 SQL 檔" "$([ -e $T/run0.sql ] && echo 有 || echo 沒有)" 沒有
M=$(sed -E 's/.*--expect-moved=([0-9]+).*/\1/;t;d' $T/out0.txt); G=$(sed -E 's/.*--expect-gone=([0-9]+).*/\1/;t;d' $T/out0.txt)
R=$(( $(wc -l < $T/review0.tsv) - 1 ))
echo "== 2. 帶錯的數字：停"
php tools/cclm_resync.php "$J" $T/runx.sql $T/reviewx.tsv --expect-moved=$M --expect-gone=$((G+1)) > /dev/null; t "exit code" $? 3
echo "== 3. 帶對的數字：產 SQL、套用"
php tools/cclm_resync.php "$J" $T/run1.sql $T/review1.tsv --expect-moved=$M --expect-gone=$G | tee $T/out1.txt | grep -v "^人審"
N=$(grep -c '^UPDATE' $T/run1.sql)
t "SQL 裡沒有 DELETE／INSERT／DROP" "$(grep -c -i -E '^(delete|insert|drop|alter|truncate)' $T/run1.sql)" 0
t "「--」註解後面都有空格" "$(grep -c '^--[^ -]' $T/run1.sql)" 0
sudo mariadb books_dev < $T/run1.sql > $T/apply.txt 2>&1; t "套用 exit code" $? 0
t "實際列數＝預期（SQL 自己的檢查）" "$(grep -c "OK" $T/apply.txt)" 2
A1=$(snap); echo "套用後：$A1"
IFS='|' read -r b_ed b_oldE b_oldL b_oldB b_dc b_dcAll b_all <<< "$B0"; IFS='|' read -r a_ed a_oldE a_oldL a_oldB a_dc a_dcAll a_all <<< "$A1"
t "橄欖 edition 數沒變" $a_ed $b_ed; t "全庫 edition 數沒變" $a_all $b_all
t "舊網址 edition 少了「換新網址」那麼多" $((b_oldE - a_oldE)) $M
t "舊網址連結少了一樣多" $((b_oldL - a_oldL)) $M
t "橄欖已下架格式多了「已下架」那麼多" $((a_dc - b_dc)) $G
t "★ 別家的已下架格式沒被動到" $((a_dcAll - a_dc)) $((b_dcAll - b_dc))
t "★ 剩下還是舊網址的 edition＝已下架＋人審" $a_oldE $((G + R))
t "換過的 edition：連結網址都跟 source_url 一樣" "$(q "select count(*) from links l join editions e using(edition_id) where e.source='cclm' and l.link_type='buy' and l.url<>e.source_url")" 0
cat > $T/chk.php <<'PHP'
<?php  // 平面欄裡「還是舊網址」的橄欖華宣項目，扣掉本來就該留著的（已下架＋人審的 edition 網址）→ 要 0
require $argv[1] . '/app/lib/db.php'; $pdo = db(); $n = 0; $keep = [];
foreach ($pdo->query("select source_url from editions where source='cclm' and source_url regexp '/product/[0-9]+$'") as $r) $keep[$r['source_url']] = 1;
foreach ($pdo->query("select buy_links from books where buy_links like '%cclm.com.tw/product/%'") as $r)
    foreach (json_decode($r['buy_links'], true) ?: [] as $l) { $u = is_array($l) ? ($l['url'] ?? '') : $l; if (preg_match('#cclm[.]com[.]tw/product/[0-9]+$#', $u) && !isset($keep[$u])) $n++; }
echo $n;
PHP
t "平面欄裡沒有「換過新網址、平面欄還是舊網址」的項目" "$(php $T/chk.php "$W")" 0
t "平面欄 JSON 都還讀得出來" "$(q "select count(*) from books where buy_links is not null and buy_links<>'' and not json_valid(buy_links)")" 0
ONE="e.book_id in (select book_id from editions where source='cclm' group by book_id having count(*)=1)"   # 樣本挑「這本書只有一個橄欖華宣版本」的
E_MOVED=$(q "select e.book_id from editions e where e.source='cclm' and e.source_url not regexp '/product/[0-9]+\$' and $ONE order by e.edition_id limit 1")
E_GONE=$(q "select e.book_id from editions e join formats_prices f using(edition_id) where e.source='cclm' and f.availability='Discontinued' and $ONE order by e.edition_id limit 1")
echo "樣本：換新網址的書 $E_MOVED｜已下架的書 $E_GONE"
cat > $T/btn.php <<'PHP'
<?php  // 書目頁資料（app/lib/book_detail.php，前台與 API 共用）裡橄欖華宣購買鈕的狀態
require $argv[1] . '/app/lib/db.php'; require $argv[1] . '/app/lib/book_detail.php';
$b = book_detail((int) $argv[2]); $st = [];
foreach ($b['buy_links'] ?? [] as $l) if (($l['platform'] ?? '') === 'cclm' || ($l['label'] ?? '') === '橄欖華宣') $st[] = $l['status'] . (preg_match('#/product/[0-9]+$#', $l['url']) ? ':舊網址' : ':新網址');
sort($st); echo implode(',', $st);
PHP
t "★ 換新網址的書：購買鈕 available、是新網址、只有一個" "$(php $T/btn.php "$W" "$E_MOVED")" "available:新網址"
t "★ 已下架的書：購買鈕 discontinued（前台不給按）" "$(php $T/btn.php "$W" "$E_GONE")" "discontinued:舊網址"

echo "== 4. 用套用後的庫再算一次：0 句"
php tools/cclm_resync.php "$J" $T/run2.sql $T/review2.tsv --expect-moved=0 --expect-gone=$G > $T/out2.txt; t "exit code" $? 0
t "UPDATE 句數" "$(grep -c '^UPDATE' $T/run2.sql)" 0
grep "試算" $T/out2.txt

echo "== 5. 新站才有的：import.php 預演（--dry-run，不寫庫）"
php tools/import.php --file="$J" --source=cclm --dry-run > $T/imp.txt 2>&1; echo "  exit $?"
grep -E "完成:|合併明細|新書清單" $T/imp.txt | cut -c1-300

if [ "${KEEP:-0}" = 1 ]; then echo "== KEEP=1：沒有還原。還原指令：sudo sh -c 'mariadb books_dev < $BK'"; else
  echo "== 還原備份"; sudo sh -c "mariadb books_dev < $BK" && t "還原後跟套用前一樣" "$(snap)" "$B0"; fi
echo "SQL $N 句；人審 $R 筆"; cp $T/run1.sql /tmp/cclm_resync_dev_last.sql 2>/dev/null; cp $T/review1.tsv /tmp/cclm_resync_dev_last_review.tsv 2>/dev/null; cp $T/imp.txt /tmp/cclm_import_dryrun_last.txt 2>/dev/null
rm -rf $T
echo; echo "結果：通過 $ok、失敗 $bad"; exit $((bad > 0))
