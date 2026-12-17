<?php
declare(strict_types=1);
/**
 * 既有書名的庫存備註修正：產 SQL（不寫入）。Asana 1221191350167065，熊叔叔 2026-12-06 按 stock-note-A。
 *
 * 讀目前資料庫（唯讀），對書名帶「缺貨／售完／絕版／斷版」的上架書套 strip_title_stock()：
 *   - books.title 改成剝完的書名（WHERE 帶現值，別人改過就不動）
 *   - 這本書裡「自己的原始書名也帶同一個庫存備註」的那幾個版本（books.extra[來源].title），
 *     formats_prices.availability 寫 OutOfStock／Discontinued —— 只寫原本是 NULL 的列；
 *     已經有值、而且不一樣的（例：天道北美寫回的 InStock）不蓋，列進報表給人看
 *   - 別的書房的版本不動（例 #80829：以琳寫「---斷版」，天恩那一版照舊）
 * 產出（--out 資料夾）：
 *   fix.sql      給 sudo ccnda-db-run 跑（先試跑、看守門數字、對了才 --commit）
 *   revert.sql   還原（書名改回、availability 改回 NULL；同樣帶現值條件）
 *   report.tsv   每本書的結果（strip／hold／衝突／沒有價格列）
 *   book_ids.txt 改了書名的書，commit 後跑 build_search_text.php --book=<id> 重建搜尋欄
 *
 * 用法：php tools/title_stock_fix.php --out=/tmp/title_stock
 */
require __DIR__ . '/../app/lib/db.php';
require_once __DIR__ . '/lib_title.php';
require_once __DIR__ . '/lib_sql.php';

$opt = getopt('', ['out:']);
$out = rtrim($opt['out'] ?? '', '/');
if ($out === '') { fwrite(STDERR, "用法：php tools/title_stock_fix.php --out=<資料夾>\n"); exit(2); }
@mkdir($out, 0700, true);

$pdo = db();
$books = $pdo->query("SELECT book_id, title, extra FROM books
                      WHERE is_published = 1 AND title REGEXP '缺貨|售完|絕版|斷版' ORDER BY book_id")->fetchAll();
$edSt = $pdo->prepare("SELECT e.edition_id, e.source, fp.format_id, fp.media_type, fp.availability
                       FROM editions e LEFT JOIN formats_prices fp ON fp.edition_id = e.edition_id
                       WHERE e.book_id = ? ORDER BY e.edition_id, fp.format_id");

$q = static fn (?string $s): string => sql_str($s);   // 不用 PDO::quote：書名含 ' " \ 會產生反斜線，ccnda-db-run 擋
$fix = $rev = $rep = $ids = [];
$n = ['books' => 0, 'formats' => 0, 'hold' => 0, 'conflict' => 0, 'no_price' => 0, 'no_source_edition' => 0, 'ebook_skip' => 0];
$rep[] = "book_id\t結果\tstock\t原書名\t新書名\t說明";

foreach ($books as $b) {
    $r = strip_title_stock($b['title']);
    if ($r['hold']) {
        $n['hold']++;
        $rep[] = "{$b['book_id']}\thold\t\t{$b['title']}\t\t" . implode('；', $r['hold']);
        continue;
    }
    $extra = json_decode((string) $b['extra'], true) ?: [];
    $edSt->execute([$b['book_id']]);
    $notes = [];
    $marked = 0;
    foreach ($edSt->fetchAll() as $e) {
        $srcTitle = $extra[$e['source']]['title'] ?? null;
        // 小布 12/8 審 PR #39 ④：跟 import.php map_record 同順序，先剝促銷詞再判庫存備註
        $sr = strip_title_stock(is_string($srcTitle) ? strip_title_promo($srcTitle)["clean"] : null);
        if ($sr['stock'] !== $r['stock']) {
            continue;                                  // 這個書房的原始書名沒寫同一個庫存備註 → 不動
        }
        $marked++;
        if ($e['format_id'] === null) {
            $n['no_price']++;
            $notes[] = "版本 {$e['edition_id']}（{$e['source']}）沒有價格列，availability 寫不進去";
        } elseif ($e['media_type'] === 'ebook') {
            // 小布 12/8 審 PR #39 ②：同書房紙本、電子書共用 extra[來源]，備註只代表紙本 → 電子書不寫
            $n['ebook_skip']++;
            $notes[] = "價格列 {$e['format_id']}（{$e['source']}）是電子書，不寫 availability";
        } elseif ($e['availability'] === null) {
            $fix[] = "UPDATE formats_prices SET availability = {$q($r['stock'])} WHERE format_id = {$e['format_id']} AND availability IS NULL; SET @f = @f + ROW_COUNT();";
            $rev[] = "UPDATE formats_prices SET availability = NULL WHERE format_id = {$e['format_id']} AND availability = {$q($r['stock'])};";
            $n['formats']++;
        } elseif ($e['availability'] !== $r['stock']) {
            $n['conflict']++;
            $notes[] = "價格列 {$e['format_id']}（{$e['source']}）已經是 {$e['availability']}，不蓋";
        }
    }
    if ($marked === 0) {
        $n['no_source_edition']++;
        $notes[] = '找不到原始書名帶同一個備註的版本，只改書名';
    }
    $fix[] = "UPDATE books SET title = {$q($r['clean'])} WHERE book_id = {$b['book_id']} AND title = {$q($b['title'])}; SET @b = @b + ROW_COUNT();";
    $rev[] = "UPDATE books SET title = {$q($b['title'])} WHERE book_id = {$b['book_id']} AND title = {$q($r['clean'])};";
    $ids[] = $b['book_id'];
    $n['books']++;
    $rep[] = "{$b['book_id']}\tstrip\t{$r['stock']}\t{$b['title']}\t{$r['clean']}\t" . implode('；', $notes);
}

$head = "-- 書名庫存備註修正（Asana 1221191350167065）。由 tools/title_stock_fix.php 於 " . date('Y-m-d H:i') . " 產生，不要手改內容。\n"
      . "-- ★ 只能用 sudo ccnda-db-run 跑：先試跑，守門數字對了才 --commit。commit 後對 book_ids.txt 每本跑 build_search_text.php --book=<id>。\n"
      . "-- 還原：revert.sql（同樣用 ccnda-db-run）。還原 commit 後，同樣對 book_ids.txt 每本跑 build_search_text.php --book=<id> 重建搜尋欄。\n";
file_put_contents("$out/fix.sql", $head . "SET @b = 0, @f = 0;\n" . implode("\n", $fix) . "\n"
    . "SELECT @b AS books_changed, @f AS formats_changed;\n"
    . "SELECT IF(@b = {$n['books']} AND @f = {$n['formats']}, 'OK', (SELECT 1 UNION SELECT 2)) AS guard;\n");
file_put_contents("$out/revert.sql", $head . implode("\n", $rev) . "\n");
file_put_contents("$out/report.tsv", implode("\n", $rep) . "\n");
file_put_contents("$out/book_ids.txt", implode("\n", $ids) . "\n");
echo json_encode($n, JSON_UNESCAPED_UNICODE), "\n";
