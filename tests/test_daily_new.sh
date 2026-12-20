# daily_new.sh 逾時＋鎖＋邊寫邊出 的測試：假 ROOT，不抓網路、不碰資料庫
# 用法（repo 根目錄）：bash tests/test_daily_new.sh [daily_new.sh] [common.py]，預設測 repo 裡的；Asana 1217767336780488
# 要 flock、timeout、php、python3。會在 /tmp/crawl_t 建暫存目錄、測完刪掉
set -u
set -- "${1:-crawler/daily_new.sh}" "${2:-crawler/common.py}"
T=/tmp/crawl_t; rm -rf $T; mkdir -p $T/crawler/data $T/tools
cp "$1" $T/crawler/daily_new.sh
cp "$2" $T/crawler/common.py
# 假爬蟲：用真的 common.JsonlWriter（含 tee，舊版沒有 tee 就照舊版整輪結束才寫 delta）
cat > $T/crawler/new_arrivals.py <<'PY'
import os, sys, time, json, signal, subprocess, inspect
from pathlib import Path
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import JsonlWriter
a = sys.argv; src = a[a.index("--source") + 1]; out = Path(a[a.index("--out") + 1])
mode = os.environ.get("MODE_" + src, "none")
kw = {"tee": out} if "tee" in inspect.signature(JsonlWriter.__init__).parameters else {}
w = JsonlWriter(Path(__file__).parent / "data" / f"{src}_books.jsonl", "id", **kw)
fresh = []
if mode in ("write2_hang", "write2_ok"):
    for i in (1, 2):
        r = {"id": f"{src}-{i}", "title": f"{src} 第{i}本", "source_url": f"https://x/{src}/{i}"}
        if w.write(r): fresh.append(r)
if mode == "write2_hang":
    print("  [503] 假裝一直 503…", flush=True); time.sleep(300)
if mode == "orphan":
    subprocess.Popen(["sleep", "300"], start_new_session=True, close_fds=False)   # 孤兒行程，繼承打開的 fd（像瀏覽器那樣）
if mode == "oom":
    time.sleep(1); os.kill(os.getpid(), signal.SIGKILL)
w.close()
if fresh and not kw:   # 舊版：整輪結束才寫 delta
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in fresh), encoding="utf-8")
PY
# 假 import.php：把 delta 每行的 source_url 記進「資料庫」
cat > $T/tools/import.php <<'PHP'
<?php
$file = ''; foreach ($argv as $x) if (str_starts_with($x, '--file=')) $file = substr($x, 7);
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) file_put_contents(getenv('FAKE_DB'), json_decode($l, true)['source_url'] . "\n", FILE_APPEND);
PHP
for f in $(grep -o -E 'python3 (-u )?[a-z_]+\.py' "$1" | awk '{print $NF}' | sort -u); do [ -f $T/crawler/$f ] || echo 'import sys; sys.exit(0)' > $T/crawler/$f; done
ok=0; bad=0; check() { if [ "$2" = "$3" ]; then ok=$((ok+1)); echo "  PASS $1"; else bad=$((bad+1)); echo "  FAIL $1（預期 $3，實際 $2）"; fi; }
D=$(date +%Y%m%d); L=$T/crawler/logs/new-arrivals-$D.log; S=$T/crawler/logs/summary-$D.tsv
export FAKE_DB=$T/db.txt
run() { BOOKS_ROOT=$T "$@" timeout 200 bash $T/crawler/daily_new.sh >/dev/null 2>&1; }
reset() { rm -rf $T/crawler/logs $T/crawler/data/* $T/db.txt; touch $T/db.txt; }

echo "== 1. cclm 卡住：逾時要停掉、接著跑完"
reset; t0=$SECONDS
run env SOURCE_TIMEOUT=3 MODE_cclm=write2_hang
check "整支在 60 秒內跑完" "$([ $((SECONDS - t0)) -lt 60 ] && echo y)" y
check "summary 記 crawl:cclm fail 逾時" "$(awk -F'\t' '$2=="crawl:cclm" && $3=="fail" && $6 ~ /逾時/' $S | wc -l)" 1
check "cclm 之後的 akow 有跑" "$(grep -c 'crawl:akow' $S)" 1
check "跑到「每日新品檢查結束」" "$(grep -c '每日新品檢查結束' $L)" 1
check "沒有殘留的假 cclm" "$(pgrep -f "$T/crawler/new_arrivals.py --source cclm" | wc -l)" 0

echo "== 2. 小布要的：先寫兩筆進 master 再逾時 → 兩筆要進資料庫（不能永久漏掉）"
check "master 有 2 筆（已算見過）" "$(wc -l < $T/crawler/data/cclm_books.jsonl 2>/dev/null || echo 0)" 2
check "資料庫有 cclm 那 2 筆" "$(grep -c 'https://x/cclm/' $T/db.txt)" 2
check "summary 備註「已匯入 2 本」" "$(awk -F'\t' '$2=="crawl:cclm" && $6 ~ /已匯入 2 本/' $S | wc -l)" 1
echo "   隔天再跑一次（站方好了）：那 2 筆已見過不會再當新書，但已經在資料庫，所以沒漏"
run env SOURCE_TIMEOUT=3 MODE_cclm=write2_ok
check "資料庫還是那 2 筆、沒有重複匯入" "$(grep -c 'https://x/cclm/' $T/db.txt)" 2

echo "== 3. 正常有新書：delta 一筆一行、不重複"
reset; run env SOURCE_TIMEOUT=30 MODE_osb=write2_ok
check "osb 匯入 2 本" "$(grep -c 'https://x/osb/' $T/db.txt)" 2
check "osb summary ok 2" "$(awk -F'\t' '$2=="crawl:osb" && $3=="ok" && $4==2' $S | wc -l)" 1

echo "== 4. 137 但沒到時間（記憶體不足之類）→ 記「被強制停」不是「逾時」"
reset; run env SOURCE_TIMEOUT=30 MODE_elim=oom
check "summary 記 elim 被強制停" "$(awk -F'\t' '$2=="crawl:elim" && $3=="fail" && $6 ~ /被強制停/' $S | wc -l)" 1

echo "== 5. 鎖：第一輪還在跑，第二輪要略過、不能清掉第一輪的 summary"
reset
BOOKS_ROOT=$T SOURCE_TIMEOUT=20 MODE_cclm=write2_hang bash $T/crawler/daily_new.sh >/dev/null 2>&1 &
P1=$!
for i in $(seq 1 40); do grep -q -- '--- cclm' $L 2>/dev/null && break; sleep 0.5; done
before=$(wc -l < $S); t0=$SECONDS
run env SOURCE_TIMEOUT=20; rc=$?
check "第二輪 exit 0" "$rc" 0
check "第二輪馬上結束（< 5 秒）" "$([ $((SECONDS - t0)) -lt 5 ] && echo y)" y
check "log 有「上一輪還在跑,這輪略過」" "$(grep -c '上一輪還在跑' $L)" 1
check "第一輪的 summary 沒被清掉" "$([ "$(wc -l < $S)" -ge "$before" ] && [ "$before" -gt 1 ] && echo y)" y
wait $P1
check "第一輪自己跑完" "$(grep -c '每日新品檢查結束' $L)" 1

echo "== 6. 小布要的：子行程留下孤兒，鎖不能被占住"
reset; run env SOURCE_TIMEOUT=30 MODE_campus=orphan
check "孤兒行程真的還在（測試有效）" "$([ "$(pgrep -f '^sleep 300$' | wc -l)" -ge 1 ] && echo y)" y
run env SOURCE_TIMEOUT=30
check "下一輪沒被略過、有跑完" "$(grep -c '每日新品檢查結束' $L)" 2
check "沒有出現「這輪略過」" "$(grep -c '這輪略過' $L)" 0

echo "== 7. 暫停名單：cclm 暫停 → 不抓、記 skip、不算失敗步驟；註解那行不算數"
reset
printf '# 這行是註解\n# osb 註解掉的不算\ncclm 網站維修中（測試）\n' > $T/crawler/data/paused_sources.txt
run env SOURCE_TIMEOUT=3 MODE_cclm=write2_hang
check "cclm 記 skip、備註有暫停原因" "$(awk -F'\t' '$2=="crawl:cclm" && $3=="skip" && $6 ~ /暫停:網站維修中/' $S | wc -l)" 1
check "cclm 沒有被執行（master 沒有東西）" "$([ -s $T/crawler/data/cclm_books.jsonl ] && echo 有 || echo 沒有)" 沒有
check "log 寫「暫停中,這輪不抓」" "$(grep -c 'cclm:暫停中,這輪不抓' $L)" 1
check "註解掉的 osb 照常跑" "$(awk -F'\t' '$2=="crawl:osb" && $3!="skip"' $S | wc -l)" 1
check "cclm 之後的 akow 有跑" "$(grep -c 'crawl:akow' $S)" 1
want=$(awk -F'\t' 'NR>1 && ($3=="fail" || ($3=="skip" && ($2=="classify" || $2=="search_text" || $2=="guard:year" || $2=="guard:nonbook" || $2=="guard:promo")))' $S | wc -l)
check "暫停的 cclm 不算失敗步驟（fail_steps＝fail＋關鍵步驟 skip；假環境沒有 classify 等工具所以有 $want）" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["fail_steps"])' $T/crawler/logs/last_run.json 2>/dev/null)" "$want"
check "crawl:cclm 沒有記成 fail" "$(awk -F'\t' '$2=="crawl:cclm" && $3=="fail"' $S | wc -l)" 0
check "語言分組 book_lang 有跑到（假環境沒工具→記 skip，不算失敗步驟）" "$(awk -F'\t' '$2=="book_lang"' $S | wc -l)" 1
rm -f $T/crawler/data/paused_sources.txt

echo "== 8. 天道北美（2026-11 新來源；Asana 1220373285067379）：有跑、新書有匯入"
reset
run env MODE_ustiendao=write2_ok
check "ustiendao 有跑" "$(grep -c 'crawl:ustiendao' $S)" 1
check "summary 記 crawl:ustiendao ok 2 本" "$(awk -F'\t' '$2=="crawl:ustiendao" && $3=="ok" && $4==2' $S | wc -l)" 1
check "ustiendao 2 筆進資料庫" "$(grep -c 'https://x/ustiendao/' $T/db.txt)" 2

echo "== 8b. 新加坡證主（2026-12 新來源）：有跑、新書有匯入"
reset
run env MODE_ccsg=write2_ok
check "ccsg 有跑" "$(grep -c 'crawl:ccsg' $S)" 1
check "summary 記 crawl:ccsg ok 2 本" "$(awk -F'\t' '$2=="crawl:ccsg" && $3=="ok" && $4==2' $S | wc -l)" 1
check "ccsg 2 筆進資料庫" "$(grep -c 'https://x/ccsg/' $T/db.txt)" 2

echo "== 9. 基道單獨放寬（熊叔叔 11/12「甲 放寬到 90 分鐘」）：logos 用 LOGOS_TIMEOUT、其他來源用 SOURCE_TIMEOUT"
reset
run env SOURCE_TIMEOUT=3 LOGOS_TIMEOUT=6 MODE_logos=write2_hang MODE_cclm=write2_hang
check "logos 記「逾時 6 秒」（用自己的上限）" "$(awk -F'\t' '$2=="crawl:logos" && $3=="fail" && $6 ~ /逾時 6 秒/' $S | wc -l)" 1
check "logos 真的跑到 6 秒以上才停" "$(awk -F'\t' '$2=="crawl:logos" && $5>=6' $S | wc -l)" 1
check "cclm 還是「逾時 3 秒」" "$(awk -F'\t' '$2=="crawl:cclm" && $3=="fail" && $6 ~ /逾時 3 秒/' $S | wc -l)" 1
check "cclm 不會拖到 6 秒" "$(awk -F'\t' '$2=="crawl:cclm" && $5<6' $S | wc -l)" 1

echo "== 10. 浸信會:匯入前守門(Asana 1219037200315460)。假守門:id 尾巴是 -2 的擱置"
cat > $T/tools/check_new_books.php <<'PHP'
<?php
$o = getopt('', ['file:', 'source:', 'split::', 'out::']);
file_put_contents(getenv('FAKE_DB') . '.guard', $o['source'] . "\n", FILE_APPEND);
if (getenv('GUARD_BREAK')) exit(1);
$ok = fopen($o['split'] . '_ok.jsonl', 'w'); $hold = fopen($o['split'] . '_hold.jsonl', 'w');
foreach (file($o['file'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l)
    fwrite(str_ends_with(json_decode($l, true)['id'], '-2') ? $hold : $ok, $l . "\n");
file_put_contents($o['out'], "對照表\n");
PHP
reset; rm -f $T/db.txt.guard
run env MODE_bappress=write2_ok MODE_osb=write2_ok
check "bappress 只匯入沒被擱置的 1 本" "$(grep -c 'https://x/bappress/' $T/db.txt)" 1
check "被擱置的那本(-2)沒進資料庫" "$(grep -c 'https://x/bappress/2' $T/db.txt)" 0
check "summary:crawl:bappress ok、備註寫擱置 1 本" "$(awk -F'\t' '$2=="crawl:bappress" && $3=="ok" && $6 ~ /擱置 1 本/' $S | wc -l)" 1
check "summary:guard:dup:bappress 記 fail 1(會進警報)" "$(awk -F'\t' '$2=="guard:dup:bappress" && $3=="fail" && $4==1' $S | wc -l)" 1
check "擱置清單有留檔" "$(ls $T/crawler/data/new/bappress_*_guard_hold.jsonl 2>/dev/null | wc -l)" 1
check "守門只對 bappress 跑,osb 沒有被守門" "$(sort -u $T/db.txt.guard | tr '\n' ' ')" "bappress "
check "osb 照舊 2 本都匯入" "$(grep -c 'https://x/osb/' $T/db.txt)" 2
echo "   守門工具壞掉 → 一本都不匯入、delta 留著"
reset; rm -f $T/db.txt.guard
run env MODE_bappress=write2_ok GUARD_BREAK=1
check "守門失敗:資料庫沒有 bappress" "$(grep -c 'https://x/bappress/' $T/db.txt)" 0
check "守門失敗:crawl:bappress 記 fail" "$(awk -F'\t' '$2=="crawl:bappress" && $3=="fail" && $6 ~ /守門失敗/' $S | wc -l)" 1
check "守門失敗:備註寫未匯入、不寫匯入失敗" "$(awk -F'\t' '$2=="crawl:bappress" && $6 ~ /^未匯入/ && $6 !~ /匯入失敗/' $S | wc -l)" 1
check "守門失敗:delta 還在" "$(cat $T/crawler/data/new/bappress_*[0-9].jsonl 2>/dev/null | wc -l)" 2
echo "   守門工具不在 → 一樣不匯入"
reset; mv $T/tools/check_new_books.php $T/tools/check_new_books.php.off
run env MODE_bappress=write2_ok
check "工具不在:資料庫沒有 bappress" "$(grep -c 'https://x/bappress/' $T/db.txt)" 0
check "工具不在:guard:dup:bappress 記 fail" "$(awk -F'\t' '$2=="guard:dup:bappress" && $3=="fail" && $6 ~ /找不到守門工具/' $S | wc -l)" 1
mv $T/tools/check_new_books.php.off $T/tools/check_new_books.php
echo "   逾時那條路也要過守門"
reset
run env SOURCE_TIMEOUT=3 MODE_bappress=write2_hang
check "逾時:只匯入沒被擱置的 1 本" "$(grep -c 'https://x/bappress/' $T/db.txt)" 1
check "逾時:被擱置的沒進資料庫" "$(grep -c 'https://x/bappress/2' $T/db.txt)" 0
echo "   全部都被擱置 → 不呼叫匯入、不算匯入失敗"
reset
cat > $T/tools/check_new_books.php.all <<'PHP'
<?php
$o = getopt('', ['file:', 'source:', 'split::', 'out::']);
file_put_contents($o['split'] . '_ok.jsonl', ''); copy($o['file'], $o['split'] . '_hold.jsonl');
PHP
mv $T/tools/check_new_books.php $T/tools/check_new_books.php.one; cp $T/tools/check_new_books.php.all $T/tools/check_new_books.php
run env MODE_bappress=write2_ok
check "全擱置:資料庫沒有 bappress" "$(grep -c 'https://x/bappress/' $T/db.txt)" 0
check "全擱置:crawl:bappress 記 ok(不是匯入失敗)" "$(awk -F'\t' '$2=="crawl:bappress" && $3=="ok" && $6 ~ /擱置 2 本/' $S | wc -l)" 1
check "全擱置:guard:dup:bappress fail 2" "$(awk -F'\t' '$2=="guard:dup:bappress" && $3=="fail" && $4==2' $S | wc -l)" 1

pkill -f '^sleep 300$' 2>/dev/null; pkill -f "$T/crawler" 2>/dev/null; rm -rf $T
echo; echo "OK $ok / FAIL $bad"; [ "$bad" -eq 0 ]
