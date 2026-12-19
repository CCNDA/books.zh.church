#!/usr/bin/env bash
# 每日新品增量檢查 + 匯入(伺服器 cron 專用)。設定與部署見 deploy/cron-new-arrivals.md
#
# 流程:new_arrivals.py 抓十八站新品(校園/基道/以琳/天恩/微讀/衛理/格子外面/道聲/橄欖華宣/宇宙光/真哪噠/福音書房/教會公報社/天道書樓/突破機構/麥種傳道會/天道北美/浸信會出版社)→ 產生當日 delta jsonl
#      →(浸信會:匯入前守門 tools/check_new_books.php,書名在站上找得到的先擱置)
#      → tools/import.php 匯入(以 source_url 去重)→ 十六站套對映分類 → 其餘分類回填。
# 全程寫入當日 log;任一步驟失敗會記錄但不中斷另一來源。
set -uo pipefail

# ── 路徑設定(依主機實際站點調整;預設 /home/ubuntu/books)──────────
ROOT="${BOOKS_ROOT:-/home/ubuntu/books}"
CRAWLER_DIR="$ROOT/crawler"
IMPORT="$ROOT/tools/import.php"
VENV="$CRAWLER_DIR/venv"
LOG_DIR="$CRAWLER_DIR/logs"
TS="$(date +%Y%m%d-%H%M)"
LOG="$LOG_DIR/new-arrivals-$(date +%Y%m%d).log"

mkdir -p "$LOG_DIR" "$CRAWLER_DIR/data/new"
log() { echo "[$(date '+%F %T')] $*" | tee -a "$LOG"; }

# ── 同時只跑一輪(Asana 1217767336780488,11/2 cclm 卡 16 小時)──
# 上一輪還沒結束就略過這輪:不然下面清空 summary 會蓋掉上一輪的紀錄,兩輪也會同時寫同一個 delta／log。
# 要放在清空 summary 之前。用 flock -o 重新執行自己:鎖只在外層 flock 行程手上,不會傳給 python／php
# 子行程;就算子行程留下孤兒(例如瀏覽器),鎖也會在這支結束時放掉,不會之後每輪都被略過(小布 11/3)。
if [ "${DAILY_NEW_LOCKED:-}" != 1 ]; then
  DAILY_NEW_LOCKED=1 flock -n -o -E 75 "$LOG_DIR/daily_new.lock" bash "$0" "$@"
  rc=$?
  if [ "$rc" -eq 75 ]; then
    log "[警告] 上一輪還在跑,這輪略過(看 ps 有沒有卡住的 new_arrivals.py)"
    exit 0
  fi
  exit "$rc"
fi

# 每個來源最多跑多久(秒)。超過就停掉、記 fail、接著跑下一個來源,後面的步驟和摘要信照常。
# 正常最久的是 logos 約 2,130 秒;站方一直回 503 時每頁重試要 15 分鐘,沒有上限會一直卡住。
SOURCE_TIMEOUT="${SOURCE_TIMEOUT:-3600}"
# 基道（logos）一天要翻約 206 頁，平常 2,050～2,380 秒；站方時好時壞時（11/12 逾時重試 12 次、空殼頁 8 次）會超過 3600 被停掉。
# 熊叔叔 11/12 TG 按「甲 放寬到 90 分鐘」：只放寬基道，其他來源照舊 3600（某站卡住才不會整輪拖更久）。
LOGOS_TIMEOUT="${LOGOS_TIMEOUT:-5400}"

# 暫停名單（熊叔叔 11/3：cclm 網站維修中，先暫停、恢復再開；Asana 1217767336780488）：
# 一行一個「來源 原因」，# 開頭是註解。放在 crawler/data/（不進 git、部署不會動），
# 暫停／恢復都只要在主機上改這個檔，不用重新部署。暫停的來源記 skip（不算失敗步驟，摘要信會列出「略過：暫停…」）。
PAUSED_FILE="$CRAWLER_DIR/data/paused_sources.txt"

# ── 結構化摘要(Asana 1217767344711740):每一步一行 TSV,給每日摘要信／警報信讀 ──
# 欄位:時間 步驟 狀態(ok/none/fail/skip) 件數 秒數 備註。同一天重跑會覆蓋(只留最後一輪)。
# 跑完寫 last_run.json(結束時間、失敗步驟數)—— 「排程本身沒跑」靠它的時間判斷。
SUMMARY="$LOG_DIR/summary-$(date +%Y%m%d).tsv"
printf 'time\tstep\tstatus\tcount\tsec\tnote\n' > "$SUMMARY"
rec() { printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$(date '+%F %T')" "$1" "$2" "${3:-0}" "${4:-0}" "${5:-}" >> "$SUMMARY"; }
# 跑一個 php 步驟:成功記 ok、失敗記 fail;檔案不在記 skip。回傳值同指令
step() {
  local name="$1" file="$2"; shift 2
  if [ ! -f "$file" ]; then rec "$name" skip 0 0 "找不到 $file"; return 2; fi
  local t0=$SECONDS
  if php "$file" "$@" >>"$LOG" 2>&1; then rec "$name" ok 0 $((SECONDS - t0)); return 0; fi
  rec "$name" fail 0 $((SECONDS - t0)); return 1
}

cd "$CRAWLER_DIR" || { echo "找不到 $CRAWLER_DIR"; exit 1; }
# 有 venv 就啟用;沒有(改用 pip --user/--break-system-packages 裝套件)則用系統 python3
# shellcheck disable=SC1091
if [ -f "$VENV/bin/activate" ]; then source "$VENV/bin/activate"; fi

log "=== 每日新品檢查開始 ==="

# ── 匯入前守門(tools/check_new_books.php;Asana 1219037200315460)──
# import.php 說的「新書」只代表「沒比對到」:來源書名少副標、作者帶英文原名時,站上明明有這本也會被當新書,
# 長出兩本一樣的書(9/22 浸信會:報新書 316,抽 30 本有 27 本站上搜得到)。
# 列在 GUARD_SOURCES 的來源,delta 先過守門:書名在站上找得到的切到 _hold(不匯入、列清單給人看),
# 其餘(ISBN 已在站上的＋書名也找不到的)才匯入。守門不改 import 的合併規則、不自動合併。
# ★ 擱置的書已經寫進 master,明天不會再被當新書 → 那份 _hold 清單是唯一的紀錄,所以有擱置就記 fail(會進警報信)。
# ★ 守門自己壞掉(工具不在、執行失敗、切檔對不上)＝不匯入:寧可晚一天,不要把該擱置的放進去。delta 留著可以重跑。
GUARD_SOURCES="${GUARD_SOURCES:-bappress}"
NEWGUARD="$ROOT/tools/check_new_books.php"
# guard_delta <來源> <delta 相對路徑>:回 0＝可以匯入 GUARD_FILE(沒有東西可匯入時是空檔);回 1＝守門失敗,不要匯入
guard_delta() {
  local src="$1" out="$2"
  GUARD_FILE="$CRAWLER_DIR/$out"; GUARD_HOLD=0
  case " $GUARD_SOURCES " in *" $src "*) ;; *) return 0 ;; esac
  local pre="$CRAWLER_DIR/${out%.jsonl}_guard" t0=$SECONDS
  rm -f "${pre}_ok.jsonl" "${pre}_hold.jsonl" "${pre}_hold.tsv"
  log "--- $src:匯入前守門 ---"
  if [ ! -f "$NEWGUARD" ]; then
    log "$src:[錯誤] 找不到 $NEWGUARD,沒有匯入(delta 保留於 $out)"
    rec "guard:dup:$src" fail 0 0 "找不到守門工具,沒有匯入"
    return 1
  fi
  if ! php "$NEWGUARD" --file="$CRAWLER_DIR/$out" --source="$src" --split="$pre" --out="${pre}_hold.tsv" >>"$LOG" 2>&1 \
     || [ ! -f "${pre}_ok.jsonl" ] || [ ! -f "${pre}_hold.jsonl" ]; then
    log "$src:[錯誤] 守門工具失敗,沒有匯入(delta 保留於 $out)"
    rec "guard:dup:$src" fail 0 $((SECONDS - t0)) "守門工具失敗,沒有匯入"
    return 1
  fi
  GUARD_HOLD="$(wc -l < "${pre}_hold.jsonl" | tr -d ' ')"
  GUARD_FILE="${pre}_ok.jsonl"
  if [ "$GUARD_HOLD" -gt 0 ]; then
    log "$src:[注意] 守門擱置 $GUARD_HOLD 本(書名在站上找得到,沒有匯入),對照表 ${pre}_hold.tsv"
    rec "guard:dup:$src" fail "$GUARD_HOLD" $((SECONDS - t0)) "擱置 $GUARD_HOLD 本待人工看:${out%.jsonl}_guard_hold.tsv"
  else
    rec "guard:dup:$src" ok 0 $((SECONDS - t0))
  fi
  return 0
}
# import_delta <來源> <delta 相對路徑>:守門(有設的來源)→ 匯入。回 0＝成功;其他＝沒有匯入成功。IMPORT_NOTE＝要寫進摘要的備註
import_delta() {
  local src="$1" out="$2"
  IMPORT_NOTE=""
  IMPORT_FAIL_WORD="匯入失敗"
  guard_delta "$src" "$out" || { IMPORT_NOTE="守門失敗"; IMPORT_FAIL_WORD="未匯入"; return 3; }   # 守門沒過就沒去匯入(小布 12/7)
  [ "$GUARD_HOLD" -gt 0 ] && IMPORT_NOTE="守門擱置 $GUARD_HOLD 本"
  [ -s "$GUARD_FILE" ] || return 0          # 全部擱置:沒有東西要匯入
  php "$IMPORT" --file="$GUARD_FILE" --source="$src" >>"$LOG" 2>&1
}

run_source() {
  local src="$1"; shift
  local out="data/new/${src}_${TS}.jsonl" t0=$SECONDS
  if [ -f "$PAUSED_FILE" ] && awk -v s="$src" '$1==s {f=1} END {exit !f}' "$PAUSED_FILE"; then
    local why; why="$(awk -v s="$src" '$1==s {$1=""; sub(/^[ \t]+/, ""); print; exit}' "$PAUSED_FILE")"
    log "--- $src:暫停中,這輪不抓(${why:-見 data/paused_sources.txt}) ---"
    rec "crawl:$src" skip 0 0 "暫停:${why:-見 data/paused_sources.txt}"
    return
  fi
  log "--- $src:抓取新品 ---"
  rm -f "$out" "${out%.jsonl}.scanned"   # delta 是邊寫邊出、沒新書就不建檔:同一分鐘重跑時不能讀到上一輪留下的同名檔
  local limit="$SOURCE_TIMEOUT"
  [ "$src" = "logos" ] && limit="$LOGOS_TIMEOUT"
  timeout --kill-after=60 "$limit" python3 -u new_arrivals.py --source "$src" --out "$out" "$@" >>"$LOG" 2>&1
  local rc=$?
  if [ "$rc" -eq 124 ] || [ "$rc" -eq 137 ]; then
    # 137 也可能是記憶體不足被系統殺掉:用跑了多久分辨
    local why="逾時 ${limit} 秒" sec=$((SECONDS - t0))
    if [ "$rc" -eq 137 ] && [ "$sec" -lt "$limit" ]; then why="被強制停(跑 ${sec} 秒,可能記憶體不足)"; fi
    log "$src:[錯誤] $why,已停掉"
    # 停掉前已寫進 master 的新書都在 delta 裡(writer 邊寫邊出):照樣匯入,不然它們會永久漏掉
    if [ -s "$out" ]; then
      local n; n="$(wc -l < "$out" | tr -d ' ')"
      if import_delta "$src" "$out"; then
        log "$src:停掉前已找到 $n 本,已匯入${IMPORT_NOTE:+($IMPORT_NOTE)}"
        rec "crawl:$src" fail "$n" "$sec" "$why,已匯入 $n 本${IMPORT_NOTE:+($IMPORT_NOTE)}"
      else
        log "$src:[錯誤] 停掉前找到的 $n 本${IMPORT_FAIL_WORD}${IMPORT_NOTE:+($IMPORT_NOTE)},delta 保留於 $out"
        rec "crawl:$src" fail "$n" "$sec" "$why,${IMPORT_FAIL_WORD}${IMPORT_NOTE:+($IMPORT_NOTE)}"
      fi
    else
      rec "crawl:$src" fail 0 "$sec" "$why"
    fi
    return
  fi
  if [ "$rc" -eq 0 ]; then
    if [ -s "$out" ]; then
      local n; n="$(wc -l < "$out" | tr -d ' ')"
      log "$src:偵測到 $n 本新書,匯入中…"
      if import_delta "$src" "$out"; then
        log "$src:匯入完成($n 本${IMPORT_NOTE:+,其中$IMPORT_NOTE})"
        rec "crawl:$src" ok "$n" $((SECONDS - t0)) "$IMPORT_NOTE"
      else
        log "$src:[錯誤] ${IMPORT_FAIL_WORD}${IMPORT_NOTE:+($IMPORT_NOTE)},delta 保留於 $out"
        rec "crawl:$src" fail "$n" $((SECONDS - t0)) "${IMPORT_FAIL_WORD}${IMPORT_NOTE:+($IMPORT_NOTE)}"
      fi
    else
      log "$src:無新書"
      # 清單讀到幾件(new_arrivals.py 寫的 .scanned):警報靠它分「沒新書」和「讀不到」(熊哥 11/15)
      local scanned=""; [ -f "${out%.jsonl}.scanned" ] && scanned="$(head -c 20 "${out%.jsonl}.scanned")"; [[ "$scanned" =~ ^[0-9]+$ ]] || scanned=""  # 只收純數字(-1 之類不收,小布 11/15)
      rec "crawl:$src" none 0 $((SECONDS - t0)) "${scanned:+清單 $scanned 件}"
    fi
  else
    log "$src:[錯誤] 抓取失敗(見上方 log),略過匯入"
    rec "crawl:$src" fail 0 $((SECONDS - t0)) "抓取失敗"
  fi
}

# 校園:全館新書列表(量小,約 13 頁);遇 500 可加 --browser-ua
run_source campus --browser-ua
# 基道:年份錨 2021 起,**全掃列表不早停**(約 197 頁、約 8 分鐘;商品頁仍走快取,
# 成本與新書數成正比)。兩個站方特性導致必須這樣做:
#   1) 清單按「出版日期」而非上架日期排序 → 新上架的舊書落在清單深處,任何早停都會漏
#   2) 站方以 offset 分頁,排序鍵並列就會相鄰頁互相重複、有些列從不顯示
#      (日期排序實測涵蓋率僅 77.8%)→ 改用唯一鍵 sort=Code(new_arrivals.py 預設)
# log 結尾會印涵蓋率;若出現 [警告] 涵蓋率不足,跑 python3 logos_coverage.py 對帳。
# 另建議每月手動或另排一次深掃補年份較舊者:python3 new_arrivals.py --source logos --year 1
run_source logos --year 2021
# 以琳:逐分類增量(列表最新在前、無新品即停);紀錄自帶分類路徑
run_source elim
# 天恩:Store API 日期倒序增量(無新品即停);紀錄自帶完整分類清單
run_source grace
# 微讀書城:所有書籍列表增量(SSR 上架新→舊,無新品即停);全站電子書
run_source wdbook
# 衛理書房:導覽全分類日期倒序增量(無新品即停);紀錄自帶完整分類歸屬
run_source methodist
# 格子外面:全分類走訪增量(範圍=osb+聖經三分類+★新書到);紀錄自帶完整分類歸屬
run_source osb
# 道聲:Cyberbiz 全分類走訪增量(全站抓入,非書由對映表下架)
run_source taosheng
# 橄欖華宣:新站 WooCommerce(12/3 起;new_arrivals.py 走 cclm_wc)兩個頂層分類清單新→舊、整頁已見即停;範圍=書籍+聖經
run_source cclm
# 宇宙光:六大類彙整清單增量(聯集=全站);有新品才補走 Tag 取分類歸屬
run_source cosmiccare
# 真哪噠:新品上架/注目優惠清單增量(全站抓入,非書由對映表下架);有新品才補走 119 分類取歸屬
run_source mezu
run_source twgbr
run_source pctpress
# 天道書樓:每日只走 path=105「最新出版」(1 頁 64 件),偵測到新 pid 才走全分類
#   取主題分類歸屬 —— 只走 105 的話新書只會掛到 promo 分類(internal_name=NULL),
#   apply 無從歸類、那本書就沒有 primary。
# ★ 每週一改走全分類對帳(--full-scan):105 是站方**手動維護的推薦位**,不是自動
#   新品列表(9/2 離線檢定:105 共 64 件卻橫跨 1999-2026;全站出版日最新 30 本
#   100% 在 105 內,但最新 60 本只有 88.3%)。漏掉的是「上架日新、出版日舊」那類,
#   單靠 105 會永久漏而且 log 全綠看不出來 —— 就是 8/27 基道那次的形狀。
if [ "$(date +%u)" = "1" ]; then
  log "天道:今天是週一,改走全分類對帳(--full-scan)"
  run_source tiendao --full-scan
else
  run_source tiendao
fi

# 突破機構:每日走 type=new 前 2 頁(42 件、2 次請求),偵測到新 pid 才補走 cat/ser
#   取分類歸屬 —— 583 本裡有 19 本商品頁「分類」欄是空的,其中 11 本靠清單歸屬才有分類。
# ★ 每週三改走權威清單對帳(--full-scan):type=new 只有 298 件、是全站 583 的一半,
#   單靠它無法證明沒漏。本站**沒有 sitemap**,權威清單(product_key= 空查詢)vs
#   cat/ser 聯集的對帳是唯一的自我檢查。排週三避開週一天道全掃與週二基道分類重爬。
#   9/5 離線檢定 type=new 第 1 頁涵蓋率:出版日最新 10 本 100%、21 本 90.5%,
#   且第 1 頁無一落在最新 60 本之外(與天道 105 的手動推薦位性質相反,可信)。
if [ "$(date +%u)" = "3" ]; then
  log "突破機構:今天是週三,改走權威清單對帳(--full-scan)"
  run_source btproduct --full-scan
else
  run_source btproduct
fi

# 麥種傳道會:WooCommerce Store API orderby=date 倒序取最新兩頁。
# ★ 本站不需要天道/突破那種每週全掃對帳:sitemap 144 = Store API 144 = shop 頁 144,
#   URL 逐筆零差集(十七站唯一權威清單三方一致者),且全站僅 144 本、兩次請求就掃完,
#   全掃與增量成本幾乎相同。前提是 sitemap 仍等於全站量 —— 書目量長大時要回頭重驗。
run_source akow

# 天道北美網路書房(北美購書管道,2026-11):sitemap 差集,一輪最多 300 頁(約 20 分鐘)。
# ISBN 對到的書加一個購書連結;沒對到的中文書照一般流程收成新書(熊叔叔 11/10 選「新書也收」),
# 站方沒有分類 → 不跑 apply_map,由後面的 classify 關鍵字回填。第一次全量要先在主機另外跑。
run_source ustiendao

# 新加坡證主(2026-12;小霏爬蟲、小芯接每日):商品 API(12/19 實測 364 件、4 頁)＋只在 sitemap 的 214 件,一輪最多 300 本。
# 每天固定請求 = API 頁數＋sitemap 1 次＋新書頁;第一次全量要先在主機另外跑 ccsg_crawler.py。
run_source ccsg

# 浸信會出版社(2026-12 併入;Asana 1219037200315460):掃所有分類第 1 頁、先比 master、只抓新貨號。
# 平常約 80 次清單請求(約 4 分鐘);分類清單 7 天重探一次,那天多約 10 分鐘。
# ★ 這一站的 delta 匯入前要先過守門(見上面 guard_delta):9/23 第一次匯入時擋下的 129 本
#   已經在 master 裡、不會再被當新書;守門擋的是之後新上架、但書名在站上已經有的書。
run_source bappress

# 註:基道官網分類對照的重爬不在本腳本內 —— 全站 64 類、9/3 實測 356 分鐘,會把 apply
#     與 classify 推到中午。改由 crawler/logos_cat_refresh.sh 於**每週二 22:00** 獨立排程,
#     06:30 這一輪的 apply_logos_categories.php 就一定吃到當週最新的 logos_code_categories.jsonl。
#     對照檔沒更新的期間,當週新書的基道分類會落回關鍵字猜測,下一次重爬後自動修正。

# ── 對映分類套用:scheme 存證 → *_category_map 對映站內分類 ──
# 冪等可重跑;需在 classify 之前跑,新書由對映表歸類(而非關鍵字猜測),
# category_id 就位後 classify(只處理 NULL)自然跳過它們。
apply_map() {
  local name="$1" tool="$2"
  if [ -f "$tool" ]; then
    log "--- ${name}分類套用(對映表)---"
    if step "map:$name" "$tool"; then
      log "${name}分類套用完成"
    else
      log "[錯誤] ${name}分類套用失敗(可手動重跑 php $tool)"
    fi
  else
    log "[警告] 找不到 $tool,略過${name}分類套用"
    rec "map:$name" skip 0 0 "找不到 $tool"
  fi
}
apply_map "基道" "$ROOT/tools/apply_logos_categories.php"
apply_map "以琳" "$ROOT/tools/apply_elim_categories.php"
apply_map "天恩" "$ROOT/tools/apply_grace_categories.php"
apply_map "微讀" "$ROOT/tools/apply_wdbook_categories.php"
apply_map "衛理" "$ROOT/tools/apply_methodist_categories.php"
apply_map "格子外面" "$ROOT/tools/apply_osb_categories.php"
apply_map "道聲" "$ROOT/tools/apply_taosheng_categories.php"
apply_map "橄欖華宣" "$ROOT/tools/apply_cclm_categories.php"
apply_map "宇宙光" "$ROOT/tools/apply_cosmiccare_categories.php"
apply_map "真哪噠" "$ROOT/tools/apply_mezu_categories.php"
apply_map "福音書房" "$ROOT/tools/apply_twgbr_categories.php"
apply_map "教會公報社" "$ROOT/tools/apply_pctpress_categories.php"
apply_map "天道書樓" "$ROOT/tools/apply_tiendao_categories.php"
apply_map "突破機構" "$ROOT/tools/apply_btproduct_categories.php"
apply_map "麥種傳道會" "$ROOT/tools/apply_akow_categories.php"
apply_map "浸信會出版社" "$ROOT/tools/apply_bappress_categories.php"

# ── 海天書樓:每週一全量重抓(不進每日新品)──
# ★ 熊哥 2026-10-12「可以」:全站只有 338 件(書 168),沒有新品頁 → 每週一重讀全站清單、只抓新商品、匯入、套分類。
#   清單 34 頁 × 3–5 秒 ≈ 2–3 分鐘;新商品才另外抓。v1.19.0(Asana 1217984724611028)。
if [ "$(date +%u)" = "1" ] && [ -f "$CRAWLER_DIR/rockhouse_crawler.py" ]; then
  log "--- 海天書樓(每週一)---"
  if (cd "$CRAWLER_DIR" && "$VENV/bin/python" -u rockhouse_crawler.py --refresh-list) >>"$LOG" 2>&1 \
     && php "$IMPORT" --file="$CRAWLER_DIR/data/rockhouse_books.jsonl" --source=rockhouse >>"$LOG" 2>&1; then
    log "海天書樓重抓＋匯入完成"
    rec "crawl:rockhouse" ok 0 0 "每週一全量,件數未計入偵測數"
    apply_map "海天書樓" "$ROOT/tools/apply_rockhouse_categories.php"
    # 海天書樓只有 http（https 憑證不符），https 頁面上的 http 圖片會被瀏覽器擋 → 封面一定要轉存 R2 才看得到
    if step "covers:rockhouse" "$ROOT/tools/covers_to_r2.php" --source=rockhouse; then
      log "海天書樓封面轉存 R2 完成"
    else
      log "[錯誤] 海天書樓封面轉存 R2 失敗(可手動重跑 tools/covers_to_r2.php --source=rockhouse)"
    fi
  else
    log "[錯誤] 海天書樓重抓或匯入失敗(可手動重跑 crawler/rockhouse_crawler.py --refresh-list 再 import)"
    rec "crawl:rockhouse" fail 0 0 "重抓或匯入失敗"
  fi
fi

# ── 分類回填:替本次新匯入(category_id 仍為 NULL)的書套用分類器 ──
# classify_categories.php 不加 --all 時只處理 category_id IS NULL 的書(即新品),
# 校園照來源代碼、基道/新品照關鍵字;不動既有已分類書。
CLASSIFY="$ROOT/tools/classify_categories.php"
if [ -f "$CLASSIFY" ]; then
  log "--- 分類回填:未分類新書 ---"
  if step "classify" "$CLASSIFY"; then
    log "分類回填完成"
  else
    log "[錯誤] 分類回填失敗(新書仍為未分類,可手動重跑 php tools/classify_categories.php)"
  fi
else
  log "[警告] 找不到 $CLASSIFY,略過分類回填"
  rec "classify" skip 0 0 "找不到 $CLASSIFY"
fi

# ── 搜尋欄補值:替本次新匯入的書建 search_key / search_text ──
# ★★ 2026-09-19 補上(M1-B)。少了這一行會是**靜默失敗**:
#   API 的關鍵字搜尋查的是 book_search 瘦表(api/index.php get_books()),
#   新書若沒進瘦表,就「搜不到」,但書目頁、分類頁、首頁、cron log 全部正常 ——
#   沒有任何外部徵兆,只有有人剛好搜那本書才會發現。
# 預設即 --missing(只補空值,冪等可重跑);工具結尾會自行回查 DB 對帳,
#   book_search 筆數 ≠ books 筆數時印警告。
SEARCHTEXT="$ROOT/tools/build_search_text.php"
if [ -f "$SEARCHTEXT" ]; then
  log "--- 搜尋欄補值:新書 search_key/search_text ---"
  if step "search_text" "$SEARCHTEXT" --missing; then
    log "搜尋欄補值完成"
  else
    log "[錯誤] 搜尋欄補值失敗 —— **新書會搜不到**,請手動重跑 php tools/build_search_text.php --missing"
  fi
else
  log "[警告] 找不到 $SEARCHTEXT,略過搜尋欄補值(新書將搜不到)"
  rec "search_text" skip 0 0 "找不到 $SEARCHTEXT"
fi

# ── 語言分組：book_lang 小表全量重建（2026-11-26，M1-B 語言篩選；Asana 1220724721485985）──
# 搜尋頁「語言」篩選查的是 book_lang；新書沒分組只會在選了語言時看不到，不會搜不到，所以不列入 CRITICAL_RE。
# 全量重建約 6 秒（開發庫 64,022 本），冪等。
BOOKLANG="$ROOT/tools/build_book_lang.php"
if [ -f "$BOOKLANG" ]; then
  log "--- 語言分組：book_lang 重建 ---"
  if step "book_lang" "$BOOKLANG"; then
    log "語言分組完成"
  else
    log "[錯誤] 語言分組失敗 —— 新書選了語言篩選會看不到,請手動重跑 php tools/build_book_lang.php"
  fi
else
  rec "book_lang" skip 0 0 "找不到 $BOOKLANG"
fi

# ── 年份後備層守門:確認「有平面欄日期卻沒有任何 edition 日期」的書仍是 0 本 ──
# ★★ 2026-09-28 補上(v1.15.1,Asana 1218643959919910)。
#   API 的年份篩選改成只看 editions.publish_date(COUNT 5,140ms → 167ms),
#   **沒有 books.publish_date 那層後備**。它之所以等價,是因為現行 import.php
#   一律把日期同時寫進兩張表 —— 那是程式行為,不是資料庫約束。
#   哪天有工具只更新 books.publish_date,那些書會從年份篩選裡**靜默消失**:
#   網站照跑、書目頁照常顯示出版年,使用者看得到年份卻篩不到,不會有人回報。
#   這一行是那件事唯一的徵兆來源。
# 唯讀,不改任何資料;正常回 0 本並 exit 0,發現問題才 exit 1 並列出書目與來源分布。
YEARGUARD="$ROOT/tools/check_year_fallback.php"
if [ -f "$YEARGUARD" ]; then
  log "--- 年份後備層守門 ---"
  if step "guard:year" "$YEARGUARD"; then
    log "年份後備層守門:通過(0 本)"
  else
    log "[錯誤] 年份後備層守門:**發現後備層書,年份篩選會漏掉它們**,詳見上方清單"
  fi
else
  log "[警告] 找不到 $YEARGUARD,略過年份後備層守門"
  rec "guard:year" skip 0 0 "找不到 $YEARGUARD"
fi

# ── 非書籍守門:最近 26 小時新增的上架書,書名命中非書籍關鍵字就處理 ──
# ★★ 2026-10-11 補上(v1.16.1,Asana 1219384830498351)。
#   import.php 新書一律 is_published=1、沒有關鍵字層,下架過的 146 筆非書籍(貼紙、項鍊、播放器…)
#   隔天新品又會原樣上架。規則在 tools/lib_nonbook.php,分兩級:
#   A 級(上架書命中 0 本的詞)→ 先下架並記 hidden;B 級(真書名也會出現的詞)→ 不動,只記 flagged。
#   紀錄在 nonbook_guard_log,小芯每天讀這張表把清單傳熊哥確認;誤判就改回 is_published=1。
#   沒有紀錄表時工具 exit 1 且不下架(先跑 migration 2026-10-11_nonbook_guard_log.sql)。
NBGUARD="$ROOT/tools/guard_nonbook.php"
if [ -f "$NBGUARD" ]; then
  log "--- 非書籍守門 ---"
  if step "guard:nonbook" "$NBGUARD" --apply; then
    log "非書籍守門完成(A 級已下架、B 級已標記,清單見上方)"
  else
    log "[錯誤] 非書籍守門失敗 —— **新的非書籍可能已上架**,請確認 nonbook_guard_log 存在後手動重跑 php tools/guard_nonbook.php --apply"
  fi
else
  log "[警告] 找不到 $NBGUARD,略過非書籍守門"
  rec "guard:nonbook" skip 0 0 "找不到 $NBGUARD"
fi

# ── 促銷詞守門:最近 26 小時新增的書,書名還留著促銷詞就列出來(Asana 1219012798642816)──
# import.php 會剝掉 lib_title.php 規則吃得到的促銷尾註;剩下的(規則吃不到、站方換新寫法「下殺」「破盤」…)
# 會靜默流入,這一行是唯一的徵兆。放在非書籍守門後面:被它下架的商品不再重複列。
#唯讀,不改書名;命中時 exit 1 → 這一步記 fail,清單在 log 裡。
PROMOGUARD="$ROOT/tools/check_title_promo.php"
if [ -f "$PROMOGUARD" ]; then
  log "--- 促銷詞守門 ---"
  if step "guard:promo" "$PROMOGUARD" --guard; then
    log "促銷詞守門:通過(0 本)"
  else
    log "[錯誤] 促銷詞守門沒有通過:新書名還留著促銷詞(清單見上方),或工具本身出錯(見上方訊息)"
  fi
else
  log "[警告] 找不到 $PROMOGUARD,略過促銷詞守門"
  rec "guard:promo" skip 0 0 "找不到 $PROMOGUARD"
fi

# ── 對帳守門員:站上有、庫裡沒有(漏抓)超過門檻就響(Asana 1221430047093478)──
# log 全綠不代表書都收到了(基道曾漏 22.8%,沒有任何外部徵兆)。放在匯入、守門之後:今天新匯入的書也算進去。
# 權威清單:天恩每天重產(Store API,約 2 分鐘);以琳每週四重產(全站分類列表,約 65 分鐘,避開週一天道、週三突破全掃),
#   清單不存在或滿 7 天也重產。
# 對帳本身每天兩站都跑(只讀資料庫,幾秒)。
# 清單沒產成(站方暫時連不上)記 skip,沿用舊清單;舊清單超過 8 天 reconcile_source.php 會帶 [警告] → 記 fail 進警報信。
# 漏抓率超過 5%、清單不完整、找不到清單也是 [警告] → fail。補救:手動跑 php tools/reconcile_source.php --site=<site> 產 crawler/data/<site>_recover_keys.txt 再補抓。
RECONCILE="$ROOT/tools/reconcile_source.php"
reconcile_site() {
  local site="$1" make_list="$2" limit="$3" t0=$SECONDS
  if [ "$make_list" = "1" ]; then
    log "--- 對帳:$site 重產權威清單 ---"
    if ! timeout --kill-after=60 "$limit" python3 -u source_list.py --site "$site" >>"$LOG" 2>&1; then
      log "[警告] $site 權威清單沒產成(見上方),沿用舊清單"
      rec "reconcile:list:$site" skip 0 $((SECONDS - t0)) "清單沒產成,沿用舊清單"
    fi
  fi
  local line
  line="$(php "$RECONCILE" --site="$site" --summary 2>>"$LOG")"
  log "$line"
  local missing; missing="$(printf '%s' "$line" | sed -n 's/.*庫裡缺 \([0-9][0-9]*\).*/\1/p')"
  case "$line" in
    "[警告]"*) rec "reconcile:$site" fail "${missing:-0}" $((SECONDS - t0)) "$line" ;;
    "[對帳]"*) rec "reconcile:$site" ok "${missing:-0}" $((SECONDS - t0)) "$line" ;;
    *)         rec "reconcile:$site" fail 0 $((SECONDS - t0)) "對帳工具沒有輸出摘要(見 log)" ;;
  esac
}
if [ -f "$RECONCILE" ] && [ -f "$CRAWLER_DIR/source_list.py" ]; then
  reconcile_site grace 1 600
  # 以琳:週四、或清單不存在、或清單滿 7 天就重產(小布 12/13:某個週四站方連不上時,隔天就自己補回,
  #   不會等下一個週四、中間天天警報;部署後第一輪也會自己產,不用手動先跑)
  ELIM_LIST="$CRAWLER_DIR/data/elim_source_list.jsonl"
  if [ "$(date +%u)" = "4" ] || [ ! -f "$ELIM_LIST" ] || [ -n "$(find "$ELIM_LIST" -mtime +6 2>/dev/null)" ]; then
    reconcile_site elim 1 7200
  else
    reconcile_site elim 0 0
  fi
else
  log "[警告] 找不到對帳工具,略過對帳守門員"
  rec "reconcile" skip 0 0 "找不到 $RECONCILE 或 source_list.py"
fi

# ── sitemap：上架書有增減就重產（tools/build_sitemap.php；Asana 1219388780554980）──
# 放在最後：前面的守門、後台保護都跑完，上架狀態才是今天的最終結果。產出檔不進版控。
SITEMAP="$ROOT/tools/build_sitemap.php"
if [ -f "$SITEMAP" ]; then
  log "--- sitemap ---"
  if step "sitemap" "$SITEMAP"; then
    log "sitemap 更新完成"
  else
    log "[錯誤] sitemap 更新失敗(搜尋引擎會讀到舊的 sitemap,可手動重跑 php tools/build_sitemap.php)"
  fi
else
  log "[警告] 找不到 $SITEMAP,略過 sitemap"
  rec "sitemap" skip 0 0 "找不到 $SITEMAP"
fi

# 關鍵步驟(分類回填、搜尋欄補值、三個守門)被略過也算失敗:工具被刪掉時只記 skip 的話,
# last_ok.json 會天天更新,「超過 26 小時沒有成功」的警報永遠不會響
# ⚠️ tools/send_alert.php 直接讀這一行(「關鍵步驟被略過」的警報),格式請維持 CRITICAL_RE='^(a|b|c)$'
CRITICAL_RE='^(classify|search_text|guard:year|guard:nonbook|guard:promo)$'
if [ -f "$SUMMARY" ] && [ -r "$SUMMARY" ] && [ -s "$SUMMARY" ]; then
  FAILS="$(awk -F'\t' -v re="$CRITICAL_RE" 'NR>1 && ($3=="fail" || ($3=="skip" && $2 ~ re)) {n++} END {print n+0}' "$SUMMARY")"
  SKIPS="$(awk -F'\t' 'NR>1 && $3=="skip" {n++} END {print n+0}' "$SUMMARY")"
  DETECTED="$(awk -F'\t' 'NR>1 && $2 ~ /^crawl:/ && $3=="ok" {n+=$4} END {print n+0}' "$SUMMARY")"
else
  # 摘要寫不進或讀不到:不能當成全部成功(否則 last_ok.json 假綠),記 -1
  FAILS=-1; SKIPS=0; DETECTED=0
fi
FAILS="${FAILS:--1}"; SKIPS="${SKIPS:-0}"; DETECTED="${DETECTED:-0}"
# last_run.json＝上次「跑完」(不論成敗);last_ok.json＝上次「全部步驟沒有失敗」——
# 「超過 26 小時沒有成功紀錄」要看 last_ok.json,否則每天都失敗也不會警報
printf '{"finished_at":"%s","summary":"%s","log":"%s","fail_steps":%s,"skip_steps":%s,"detected":%s}\n' \
  "$(date -Iseconds)" "$SUMMARY" "$LOG" "$FAILS" "$SKIPS" "$DETECTED" > "$LOG_DIR/last_run.json"
if [ "$FAILS" = "0" ]; then cp "$LOG_DIR/last_run.json" "$LOG_DIR/last_ok.json"; fi
log "摘要:各站偵測到 $DETECTED 本(匯入時會與既有書合併)、失敗步驟 $FAILS 個($SUMMARY)"

# ── 每日摘要信(tools/send_daily_report.php;Asana 1217767336780488)──
# 放在 last_run.json 之後:摘要信要讀它。寄信成敗不改 FAILS(信寄不出去不代表排程失敗),只寫進 log。
# 回傳 0＝寄出、2＝設定不全(例如沒設 daily_report.to)略過、其他＝重試後仍寄不出去
REPORT="$ROOT/tools/send_daily_report.php"
if [ -f "$REPORT" ]; then
  php "$REPORT" >>"$LOG" 2>&1
  case $? in
    0) log "摘要信已寄出" ;;
    2) log "摘要信略過(設定不全,見上一行)" ;;
    *) log "[警告] 摘要信沒有寄出(見 crawler/logs/mail-$(date +%Y%m%d).log)" ;;
  esac
fi

# ── 警報信(tools/send_alert.php;Asana 1217767377517110):有狀況才寄,標題帶【警報】,同一狀況 20 小時只寄一次 ──
# 「超過 26 小時沒有全部成功」這一種要靠另外的排程才叫得出來(排程整個沒跑時,這裡也不會跑):
#   主機 crontab 另加一行(見 deploy/cron-new-arrivals.md「警報」那段)
ALERT="$ROOT/tools/send_alert.php"
if [ -f "$ALERT" ]; then
  php "$ALERT" >>"$LOG" 2>&1
  case $? in
    0) log "警報檢查完成(有狀況才寄)" ;;
    2) log "[警告] 警報信沒有寄:收件人或寄信設定不全(alert.to、daily_report.to 都空?見上一行)" ;;
    *) log "[警告] 警報信沒有寄出(見 crawler/logs/mail-$(date +%Y%m%d).log)" ;;
  esac
fi
log "=== 每日新品檢查結束 ==="
# 註:匯入的新書預設 is_published=1、封面仍指來源站;分類已於匯入後自動回填(見上)。非書籍由上方守門處理(A 級先下架、B 級只標記)。
