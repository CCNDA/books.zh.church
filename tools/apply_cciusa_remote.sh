#!/bin/bash
# 從第二台機器帶著正式主機套用休士頓證主的分類（tools/apply_cciusa_categories.php）。步驟和結束碼的意思見 deploy/cciusa-categories.md
#   主機存好備份檔 → 抄到這台、寫進硬碟、讀回來對雜湊 → 回主機「可以」→ 主機才 COMMIT。抄不成主機就整批退回。
# 用法（在第二台跑）：
#   VIA="ssh <連主機的參數>" bash tools/apply_cciusa_remote.sh --dry-run      試跑，不寫入
#   VIA="ssh <連主機的參數>" bash tools/apply_cciusa_remote.sh --apply        真的寫入（要熊叔叔同意）
# 結束碼：0＝完成並核對過（或沒有要改的）；1＝停下、沒有寫入；其他一律是「停下來問」，不要重跑、不要還原
set -uo pipefail; umask 077
MODE=${1:-}; : "${VIA:?要給 VIA（怎麼連到主機）}"; BOOKS=${BOOKS:-'~/books'}; RBAK=${RBAK:-'~/backups'}; COPY=${COPY:-$HOME/cciusa-copy}
case "$MODE" in --dry-run|--apply) ;; *) echo "要給 --dry-run 或 --apply"; exit 1 ;; esac
at() { $VIA "$1" </dev/null; }
D=cciusa-$(date +%Y%m%d-%H%M%S)

# 匯入或合併正在跑就先不要（撞到只會互相等，但等太久兩邊都可能失敗）
busy=$(at 'pgrep -af "[t]ools/import\.php|[d]aily_new\.sh|[t]ools/merge_dup|[t]ools/apply_[a-z]*_categ" || [ $? = 1 ]') || { echo "連不上主機，停"; exit 1; }
[ -z "$busy" ] || { echo "主機上有別的程式在改書，停："; echo "$busy"; exit 1; }
if [ "$MODE" = --dry-run ]; then at "cd $BOOKS && php tools/apply_cciusa_categories.php --dry-run --report=/tmp/$D.tsv"; exit $?; fi

mkdir -p "$COPY/$D" && R=$(at "umask 077; mkdir -p $RBAK && cd $RBAK && mkdir $D && cd $D && pwd -P") && [ -n "$R" ] || { echo "建不了備份資料夾，停"; exit 1; }
L=$COPY/$D; seen=""
coproc T { $VIA "cd $BOOKS && php tools/apply_cciusa_categories.php --backup=$R/apply.json --report=$R/apply.tsv 2>&1"; }
pid=$T_PID; exec {in}<&"${T[0]}" {out}>&"${T[1]}"
eval "exec ${T[1]}>&-"
while IFS= read -r line <&"$in"; do
    printf '%s\n' "$line" | tee -a "$L/apply.log"
    [[ "$line" =~ ^BACKUP\ ([0-9a-f]{64})\ (.+)$ ]] || continue
    want=${BASH_REMATCH[1]}; got=""
    if at "cat '$R/apply.json'" > "$L/apply.json" && sync "$L/apply.json" "$L" "$COPY"; then got=$(sha256sum < "$L/apply.json" | cut -c1-64); fi
    if [ "$got" = "$want" ]; then seen=$want; echo "第二台存好了，雜湊一樣：$L/apply.json"; echo "COPIED $got" >&"$out"
    else echo "第二台沒有存好，叫主機退回"; echo "NO" >&"$out"; fi
done
exec {out}>&-; wait "$pid"; rc=$?
echo "主機的結束碼 $rc"
if [ "$rc" = 1 ]; then echo "停下，沒有寫入"; exit 1; fi
if [ "$rc" = 0 ] && [ -z "$seen" ]; then echo "沒有要改的"; exit 0; fi
if [ -z "$seen" ]; then echo "還沒有到寫入那一步就斷了（第二台沒有說可以，主機不會 COMMIT）。停下來問"; exit 2; fi
# 連線斷了，主機那支可能還沒跑完：等它結束再查，不然會查到 COMMIT 之前的樣子
for i in $(seq 1 75); do
    run=$(at 'pgrep -af "[t]ools/apply_cciusa_categories\.php --backup" || [ $? = 1 ]') || { echo "連不上主機，沒辦法核對。停下來問"; exit 2; }
    [ -z "$run" ] && break; sleep 2
done
[ -z "$run" ] || { echo "主機那支一直沒結束，沒辦法核對。停下來問"; exit 2; }
at "cd $BOOKS && php tools/apply_cciusa_categories.php --check=$R/apply.json"; ck=$?
echo "--check 的結束碼 $ck"
if [ "$rc" = 0 ] && [ "$ck" = 0 ]; then echo "✓ 寫入完成，每一本都核對過"; exit 0; fi
echo "停下來問：主機 $rc、核對 $ck。意思見 deploy/cciusa-categories.md 第 3 節，不要重跑、不要還原"; exit 2
