<?php
declare(strict_types=1);
/**
 * 橄欖華宣換平台 → 書目網對帳：讀新爬蟲的 JSONL＋資料庫，產一支 SQL 檔（本程式不寫庫）
 * 規則 tools/lib_cclm_resync.php；Asana 1221123310163357（熊叔叔 2026-12-04「三題都照建議」）
 *
 * 用法（主機 SSH，在 /home/ubuntu/books 下）：
 *   php tools/cclm_resync.php <cclm_wc_books.jsonl> <輸出.sql> [人審.tsv]                       先看試算數字（不產 SQL，exit 3）
 *   php tools/cclm_resync.php <cclm_wc_books.jsonl> <輸出.sql> [人審.tsv] --expect-moved=N --expect-gone=N   數字一樣才產 SQL
 * 正式庫寫入一律：sudo ccnda-db-run <輸出.sql>（先試跑、筆數對）→ 再加 --commit
 * 做完這支（對得上的已經換成新網址）之後，新站才有的書才用 tools/import.php --source=cclm 匯入——順序不能反，
 *   不然對得上的那批會被 import.php 當成新書再建一次（它用 source_url 判斷匯過沒）。
 */
require __DIR__ . '/../app/lib/db.php';
require __DIR__ . '/lib_cclm_resync.php';

$pos = []; $expect = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--expect-(moved|gone)=(\d+)$/', $a, $m)) $expect[$m[1]] = (int) $m[2];
    elseif (str_starts_with($a, '--')) { fwrite(STDERR, "不認得的參數：$a\n"); exit(2); }
    else $pos[] = $a;
}
[$jsonl, $sqlPath] = $pos + [null, null];
$reviewPath = $pos[2] ?? ($sqlPath ? preg_replace('/\.sql$/', '', $sqlPath) . '_review.tsv' : null);
if (!$jsonl || !$sqlPath || !is_file($jsonl)) { fwrite(STDERR, "用法：php tools/cclm_resync.php <cclm_wc_books.jsonl> <輸出.sql> [人審.tsv] [--expect-moved=N --expect-gone=N]\n"); exit(2); }

$news = [];
foreach (file($jsonl, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $n => $line) {
    $r = json_decode($line, true);
    if (!is_array($r)) { fwrite(STDERR, "第 " . ($n + 1) . " 行不是 JSON，停\n"); exit(2); }
    $news[] = $r;
}

$pdo = db();
$eds = []; $bookIds = [];
foreach ($pdo->query("SELECT edition_id, book_id, source_url FROM editions WHERE source = 'cclm'") as $r) {
    $eds[(int) $r['edition_id']] = ['book_id' => (int) $r['book_id'], 'url' => $r['source_url'], 'isbn13' => null, 'store' => null, 'formats' => [], 'links' => []];
    $bookIds[(int) $r['book_id']] = true;
}
foreach ($pdo->query("SELECT i.edition_id, i.id_type, i.id_value FROM identifiers i JOIN editions e ON e.edition_id = i.edition_id
                       WHERE e.source = 'cclm' AND i.id_type IN ('ISBN13', 'STORE')") as $r) {
    $eds[(int) $r['edition_id']][$r['id_type'] === 'ISBN13' ? 'isbn13' : 'store'] = $r['id_value'];
}
foreach ($pdo->query("SELECT f.format_id, f.edition_id, f.availability FROM formats_prices f
                       JOIN editions e ON e.edition_id = f.edition_id WHERE e.source = 'cclm'") as $r) {
    $eds[(int) $r['edition_id']]['formats'][(int) $r['format_id']] = ['availability' => $r['availability']];
}
foreach ($pdo->query("SELECT l.link_id, l.edition_id, l.url FROM links l JOIN editions e ON e.edition_id = l.edition_id
                       WHERE e.source = 'cclm' AND l.link_type = 'buy'") as $r) {
    $eds[(int) $r['edition_id']]['links'][(int) $r['link_id']] = ['url' => $r['url']];
}
$books = [];
foreach (array_chunk(array_keys($bookIds), 1000) as $chunk) {
    foreach ($pdo->query('SELECT book_id, buy_links FROM books WHERE book_id IN (' . implode(',', $chunk) . ')') as $r) {
        $books[(int) $r['book_id']] = $r['buy_links'];
    }
}

$plan = cclm_plan($news, $eds, $books, $expect);
$s = $plan['stat'];
printf("新站 %d 件；資料庫橄欖華宣 edition %d 個\n", $s['news'], $s['editions']);
printf("試算：換新網址 %d（用 ISBN 對上 %d、用貨號對上 %d）｜已經是新網址 %d｜新站找不到→標已下架 %d｜人審 %d｜新站才有（之後用 import.php 匯）約 %d\n",
    $s['moved'], $s['by_isbn'], $s['by_store'], $s['already'], $s['gone'], count($plan['review']), $s['new_only']);

if ($reviewPath) {
    $fh = fopen($reviewPath, 'w');
    fwrite($fh, "why\tedition_id\told_url\tnew_url\n");
    foreach ($plan['review'] as $r) {
        fwrite($fh, implode("\t", array_map(static fn ($v) => str_replace(["\t", "\n", "\r"], ' ', (string) $v), [$r['why'], $r['edition_id'], $r['old_url'], $r['new_url']])) . "\n");
    }
    fclose($fh);
    echo "人審清單 → $reviewPath\n";
}
if ($plan['halt'] !== null) {
    echo "🔴 停：{$plan['halt']}\n   沒有產 SQL。數字看過沒問題的話，加 --expect-moved={$s['moved']} --expect-gone={$s['gone']} 再跑一次。\n";
    exit(3);
}

// SQL：每句都帶舊值條件、剛好 1 列；跑第二次（用當下的庫重產）會是 0 句
$q = static fn ($v) => cclm_sql_str($v === null ? null : (string) $v);   // 不用 PDO::quote：會產生反斜線，ccnda-db-run 擋（12/14）
$eq = static fn ($col, $v) => $v === null ? "$col IS NULL" : "$col = " . $q($v);
$n = count($plan['ops']);
$cnt = ' SET @cclm_n = @cclm_n + ROW_COUNT();';
$sql = ['-- 橄欖華宣換平台對帳（' . basename($jsonl) . "；換新網址 {$s['moved']}、標已下架 {$s['gone']}）",
        '-- 產生：tools/cclm_resync.php；Asana 1221123310163357；冪等（每句帶舊值條件）',
        '-- 先 sudo ccnda-db-run 試跑看筆數，對了再加 --commit',
        sprintf('-- 預期 %d 列（每句剛好 1 列；試跑少於這個數就不 commit、重產）', $n),
        'SET @cclm_n = 0;'];
foreach ($plan['ops'] as $o) {
    $sql[] = match ($o['type']) {
        'edition_url'  => "UPDATE editions SET source_url = {$q($o['new'])} WHERE edition_id = {$o['edition_id']} AND source = 'cclm' AND {$eq('source_url', $o['old'])};$cnt",
        'link_url'     => "UPDATE links SET url = {$q($o['new'])} WHERE link_id = {$o['link_id']} AND link_type = 'buy' AND {$eq('url', $o['old'])};$cnt",
        'book_links'   => "UPDATE books SET buy_links = {$q($o['new'])} WHERE book_id = {$o['book_id']} AND {$eq('buy_links', $o['old'])};$cnt",
        'availability' => "UPDATE formats_prices SET availability = {$q($o['new'])} WHERE format_id = {$o['format_id']} AND {$eq('availability', $o['old'])};$cnt",
    };
}
$sql[] = sprintf("SELECT @cclm_n AS actual_rows, %d AS expected_rows, IF(@cclm_n = %d, 'OK', 'MISMATCH') AS result;", $n, $n);
$sql[] = sprintf("SELECT IF(@cclm_n = %d, 'OK', (SELECT 1 UNION SELECT 2)) AS guard;", $n);   // 不符就出錯（1242），沒看結果就 --commit 也會中止
file_put_contents($sqlPath, implode("\n", $sql) . "\n");

printf("產生 %d 句 UPDATE → %s\n", $n, $sqlPath);
foreach ($plan['counts'] as $k => $c) echo "  $k $c\n";
