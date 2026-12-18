<?php
declare(strict_types=1);

/**
 * 天恩、衛理出版日回填：candidates.tsv → 套用 SQL＋還原 SQL（Asana 1221434669549783）
 *
 * 用法：php tools/pubdate_backfill_sql.php <candidates.tsv> <套用.sql> <還原.sql> <書現在空白.txt>
 *   <書現在空白.txt>：目標庫裡 books.publish_date IS NULL 的 book_id（一行一個；mariadb -N 輸出）。
 *   ★ 書只動這份名單裡的：12/12 副本實測，候選書 383 本裡 343 本原本就有日期（別的來源給的），
 *     還原若只看「值＝這次補的值」會把那些書原本的日期一起清掉（第一版就這樣錯了 287 本），所以書一定要先限定原本空白的。
 *   candidates.tsv 由 tools/pubdate_backfill_tien_wesley.py 產生（edition_id, book_id, source, method, value, source_url）。
 *
 * 值一律再過一次 tools/lib_pubdate.php 的 parse_date()（跟 import.php 匯入同一條路）：
 *   假日期（1900-01-01、1899-12-30…）→ 不補；民國年 → 西元；版本存完整、書存到月。
 * 只補空白：版本 publish_date IS NULL 才寫；書 publish_date IS NULL 才寫（值取這本書這次補的版本裡最早的）。
 * 還原：只把「現在的值＝這次補的值」的列改回 NULL（套用前這些列都是 NULL——產生時就只挑 NULL 的版本）。
 * SQL 字串只有數字與 - ，沒有引號、換行；檔案用 LF。
 */

require __DIR__ . '/lib_pubdate.php';

[$_, $in, $outApply, $outUndo, $nullBooksFile] = $argv + [null, null, null, null, null];
if (!$in || !$outApply || !$outUndo || !$nullBooksFile) {
    fwrite(STDERR, "用法：php tools/pubdate_backfill_sql.php <candidates.tsv> <套用.sql> <還原.sql> <書現在空白.txt>\n");
    exit(2);
}

$nullBooks = array_flip(array_map('intval', array_filter(array_map('trim', file($nullBooksFile)), 'strlen')));
$ed = [];      // edition_id => 值
$book = [];    // book_id => 最早的書用值
$src = [];
$skip = ['none' => 0, 'placeholder' => 0];
$fh = fopen($in, 'r');
fgets($fh);   // 表頭
while (($line = fgets($fh)) !== false) {
    [$eid, $bid, $source, $method, $value] = explode("\t", rtrim($line, "\n"));
    if ($method === 'none' || $value === '') { $skip['none']++; continue; }
    [$b, $e] = parse_date($value);
    if ($e === null) { $skip['placeholder']++; continue; }
    if (!preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $e) || !preg_match('/^\d{4}(-\d{2})?$/', (string) $b)) {
        fwrite(STDERR, "值格式不對，停：$eid $value → $e / $b\n");
        exit(1);
    }
    if (!in_array($source, ['grace', 'methodist'], true)) { fwrite(STDERR, "來源不對：$eid $source\n"); exit(1); }
    $ed[(int) $eid] = $e;
    $src[$source] = ($src[$source] ?? 0) + 1;
    if (!isset($nullBooks[(int) $bid])) continue;   // 書原本就有日期：不動
    if (!isset($book[(int) $bid]) || strcmp($b, $book[(int) $bid]) < 0) $book[(int) $bid] = $b;
}
fclose($fh);
ksort($ed);
ksort($book);

$caseE = fn(array $m, string $col) => "CASE $col\n" . implode("\n", array_map(
    fn($k, $v) => "  WHEN $k THEN '$v'", array_keys($m), $m)) . "\nEND";
$ids = fn(array $m) => implode(',', array_keys($m));
$nE = count($ed); $nB = count($book);
$by = implode('、', array_map(fn($k, $v) => "$k $v", array_keys($src), $src));
$today = gmdate('Y-m-d');

$head = "-- 書目網：天恩、衛理出版日回填（Asana 1221434669549783；檢核點 4 第二輪 12/12 抽到 #83093、#83439、#47424）\n"
    . "-- 產生：tools/pubdate_backfill_sql.php（{$today}）；來源：手上已有的爬蟲輸出／快取頁／簡介文字重新解析，沒有重爬。\n"
    . "-- 版本 {$nE} 筆（{$by}）、書 {$nB} 本（只限原本空白的書；書原本就有日期的不動）。只補 NULL、不蓋已有值；再跑一次是 0 筆。\n"
    . "-- ★ 只能用 sudo ccnda-db-run 跑（先試跑、數字對才 --commit）。本檔沒有 DDL。\n"
    . "-- ★ 守門數字是 books_prod1210（12/10 正式庫副本）的數字；正式庫若之後又有人補過，試跑會被擋，照印出來的數字改最後一行再試跑。\n"
    . "-- ★ 書的名單（只動原本空白的書）是產生當時目標庫的狀態；正式庫要跑，先用正式庫的 books.publish_date IS NULL 名單重產本檔與還原檔，還原才不會清到別的來源給的日期。\n";

$apply = $head
    . "SET @e = 0;\nSET @b = 0;\n\n"
    . "UPDATE editions SET publish_date = " . $caseE($ed, 'edition_id') . "\n"
    . " WHERE edition_id IN (" . $ids($ed) . ")\n   AND source IN ('grace', 'methodist') AND publish_date IS NULL;\n"
    . "SET @e = ROW_COUNT();\n\n"
    . "UPDATE books SET publish_date = " . $caseE($book, 'book_id') . "\n"
    . " WHERE book_id IN (" . $ids($book) . ")\n   AND publish_date IS NULL;\n"
    . "SET @b = ROW_COUNT();\n\n"
    . "SELECT @e AS editions_filled, @b AS books_filled;\n"
    . "SELECT IF(@e = {$nE} AND @b = {$nB}, 'OK', (SELECT 1 UNION SELECT 2)) AS guard;\n";

$undo = str_replace('回填（', '回填【還原】（', $head)
    . "SET @e = 0;\nSET @b = 0;\n\n"
    . "UPDATE editions SET publish_date = NULL\n WHERE edition_id IN (" . $ids($ed) . ")\n"
    . "   AND publish_date = " . $caseE($ed, 'edition_id') . ";\n"
    . "SET @e = ROW_COUNT();\n\n"
    . "UPDATE books SET publish_date = NULL\n WHERE book_id IN (" . $ids($book) . ")\n"
    . "   AND publish_date = " . $caseE($book, 'book_id') . ";\n"
    . "SET @b = ROW_COUNT();\n\n"
    . "SELECT @e AS editions_cleared, @b AS books_cleared;\n";

file_put_contents($outApply, $apply);
file_put_contents($outUndo, $undo);
fwrite(STDOUT, "editions={$nE} books_candidates={$nB} skip_none={$skip['none']} skip_placeholder={$skip['placeholder']} ({$by})\n");
