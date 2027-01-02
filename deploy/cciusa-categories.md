# 套用休士頓證主官網分類：操作步驟（1.34.3）

程式 `tools/apply_cciusa_categories.php`，規則寫在檔頭。要熊叔叔同意才跑正式庫；在主機的 `~/books` 執行。
套用、還原的結束碼：0＝成功，1＝停下、沒有寫入，2＝結果不明。`--check` 的結束碼不一樣，看第 4 節。

## 1. 另外匯出三張表（只讀，約 30 秒、75 MB）

程式自己也會存備份檔，但主機剛好在存完的那一刻斷電，那份檔不一定留得住。所以先另外匯出一份，**放兩台機器**。
三張表要同一次匯出，才是同一個時間點的樣子。存成 `/tmp/dump3.sh`，用 `bash /tmp/dump3.sh` 跑（密碼由程式直接交給 mariadb-dump，不會寫進檔案或印出來）：

```bash
set -euo pipefail; umask 077; cd ~/books
D=~/backups/cciusa-$(date +%Y%m%d-%H%M%S); mkdir "$D"; F="$D/three.sql"
cnf(){ php -r 'require "app/lib/db.php"; $d=app_config()["db"]; printf("[client]\nhost=%s\nport=%d\nuser=\"%s\"\npassword=\"%s\"\n",$d["host"],$d["port"],$d["user"],addcslashes($d["pass"],"\\\""));'; }
DB=$(php -r 'require "app/lib/db.php"; echo app_config()["db"]["name"];')
mariadb-dump --defaults-file=<(cnf) --single-transaction --no-tablespaces --skip-extended-insert "$DB" books book_subjects book_category_locks > "$F"
tail -1 "$F" | grep -q 'Dump completed' || { echo "匯出沒有寫完，停"; exit 1; }
for t in books book_subjects book_category_locks; do
  a=$(grep -c "^INSERT INTO \`$t\` " "$F" || true); b=$(mariadb --defaults-file=<(cnf) -N "$DB" -e "SELECT COUNT(*) FROM $t")
  [ "$a" = "$b" ] && echo "$t 完整，$a 列" || { echo "$t 不完整（檔案 $a、資料庫 $b），停"; exit 1; }
done
gzip "$F"; gzip -t "$F.gz"; sync "$F.gz" "$D"; sha256sum "$F.gz"
echo "匯出在 $D"
```

三張都印「完整」，才把 `three.sql.gz` 複製到另一台機器，在那一台跑 `sha256sum three.sql.gz`。**兩邊的雜湊一樣，才往下做。**

## 2. 試跑

```bash
php tools/apply_cciusa_categories.php --dry-run --report=/tmp/cciusa-dry.tsv
```

看數字跟送審時差多少，「請人看」的清單逐本看過。

## 3. 套用

`匯出資料夾` 換成第 1 步最後一行印的那個。

```bash
php tools/apply_cciusa_categories.php --backup=匯出資料夾/apply.json --report=匯出資料夾/apply.tsv; echo "結束碼 $?"
```

- **0**：跑一次第 4 節的 `--check`，要是 0；抽查幾本，重建搜尋資料。匯出和備份檔留 30 天。
- **1**：沒有寫入，照訊息處理完從第 1 步再來。
- **2（結果不明）**：不要直接重跑、不要刪檔，做第 4 節。

## 4. 套用的結果不明：只查不改

拿備份檔逐本比對主要分類、上下架、每個標籤的編號和權重。不會寫入。

```bash
php tools/apply_cciusa_categories.php --check=匯出資料夾/apply.json; echo "結束碼 $?"
```

- **0**：每一本都是改之後的樣子＝已經寫入，接著做第 3 步「0」的事。
- **3**：每一本都是改之前的樣子＝沒有寫入，可以從第 1 步再來。
- **4**：混在一起，或有別的樣子。停下來問，不要套用也不要還原。
- **1**：查不了（備份檔讀不到、連不上資料庫）。停下來問。

## 5. 還原

```bash
php tools/apply_cciusa_categories.php --undo=匯出資料夾/apply.json --dry-run
php tools/apply_cciusa_categories.php --undo=匯出資料夾/apply.json; echo "結束碼 $?"
```

套用後有任何一本被改過、或有人定了分類，會整批停，不會蓋掉別人改的。

- **0**：還原好了，重建搜尋資料。
- **1**：沒有還原，照訊息處理。
- **2（結果不明）**：不要直接重跑。跑第 4 節的 `--check`，意思跟套用相反：**3＝已經還原好了**，**0＝還原沒有做成**、可以再還原一次，4 或 1 停下來問。

## 6. 備份檔不見了：用第 1 步的匯出

不要把匯出檔直接匯入正式庫：那是整張表，會蓋掉之後所有的修改。先匯入另一個空的資料庫（下面叫 `ccside`），再逐列比對、只改不一樣的。
匯入要包在同一個交易裡（前面加 `SET autocommit=0;`、最後 `COMMIT;`），不然一列存一次會跑好幾倍的時間；包好也要十幾分鐘。

下面的 SQL 2027-01-02 在開發機演練過，三張表每一列（含更新時間）都跟套用前一樣。**套用以後別人改過的書也會被它改回去，所以正式用之前要先查有沒有這種書、改好條件、送審。**

```sql
START TRANSACTION;
UPDATE books b JOIN ccside.books o USING (book_id) SET b.category_id=o.category_id, b.is_published=o.is_published, b.updated_at=o.updated_at WHERE NOT(b.category_id<=>o.category_id) OR b.is_published<>o.is_published;
DELETE b FROM book_subjects b LEFT JOIN ccside.book_subjects o USING (book_subject_id) WHERE o.book_subject_id IS NULL;
INSERT INTO book_subjects SELECT o.* FROM ccside.book_subjects o LEFT JOIN book_subjects b USING (book_subject_id) WHERE b.book_subject_id IS NULL;
UPDATE book_subjects b JOIN ccside.book_subjects o USING (book_subject_id) SET b.weight=o.weight WHERE b.weight<>o.weight;
COMMIT;
```
