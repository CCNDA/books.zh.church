# 套用休士頓證主官網分類：操作步驟（1.34.3）

程式 `tools/apply_cciusa_categories.php`，規則寫在檔頭。要熊叔叔同意才跑正式庫；在主機的 `~/books` 執行。
三支指令的結束碼：0＝成功，1＝停下、沒有寫入，2＝結果不明。

## 1. 另外匯出三張表（只讀，約 30 秒、75 MB）

程式自己也會存備份檔，但主機剛好在存完的那一刻斷電，那份檔不一定留得住。所以先另外匯出一份，**三張都印「完整」、`gzip -t` 沒有錯誤，才往下做**。
存成 `/tmp/dump3.sh`，用 `bash /tmp/dump3.sh` 跑（密碼由程式直接交給 mariadb-dump，不會寫進檔案或印出來）：

```bash
set -euo pipefail; umask 077; cd ~/books
D=~/backups/cciusa-$(date +%Y%m%d-%H%M%S); mkdir "$D"
cnf(){ php -r 'require "app/lib/db.php"; $d=app_config()["db"]; printf("[client]\nhost=%s\nport=%d\nuser=\"%s\"\npassword=\"%s\"\n",$d["host"],$d["port"],$d["user"],addcslashes($d["pass"],"\\\""));'; }
DB=$(php -r 'require "app/lib/db.php"; echo app_config()["db"]["name"];')
for t in books book_subjects book_category_locks; do
  mariadb-dump --defaults-file=<(cnf) --single-transaction --no-tablespaces --skip-extended-insert "$DB" $t > "$D/$t.sql"
  a=$(grep -c '^INSERT INTO' "$D/$t.sql" || true); b=$(mariadb --defaults-file=<(cnf) -N "$DB" -e "SELECT COUNT(*) FROM $t")
  tail -1 "$D/$t.sql" | grep -q 'Dump completed' && [ "$a" = "$b" ] && echo "$t 完整，$a 列" || { echo "$t 不完整（檔案 $a、資料庫 $b），停"; exit 1; }
done
gzip "$D"/*.sql; gzip -t "$D"/*.gz; ls -l "$D"; echo "匯出在 $D"
```

## 2. 試跑

```bash
php tools/apply_cciusa_categories.php --dry-run --report=/tmp/cciusa-dry.tsv
```

看數字跟送審時差多少，「請人看」的清單逐本看過。

## 3. 正式跑

`匯出資料夾` 換成第 1 步最後一行印的那個。

```bash
php tools/apply_cciusa_categories.php --backup=匯出資料夾/apply.json --report=匯出資料夾/apply.tsv
```

## 4. 看結束碼 `echo $?`

- **0**：抽查幾本，重建搜尋資料。匯出和備份檔留 30 天。
- **1**：沒有寫入，照訊息處理完從第 1 步再來。
- **2（結果不明）**：不要直接重跑、不要刪檔。先跑一次第 2 步：印「主要分類會變 0 本」＝已經寫入；數字跟正式跑之前一樣＝沒有寫入。都不是就停下來問。

## 5. 還原

```bash
php tools/apply_cciusa_categories.php --undo=匯出資料夾/apply.json --dry-run
php tools/apply_cciusa_categories.php --undo=匯出資料夾/apply.json
```

套用後有任何一本被改過、或有人定了分類，會整批停，不會蓋掉別人改的。
備份檔不見了才用第 1 步的匯出：那是整張表，直接匯入會蓋掉之後所有的修改，要先寫逐本比對的 SQL 送審。
