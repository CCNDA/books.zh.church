<?php
declare(strict_types=1);

/**
 * 找 ISBN 撞號(同一個 isbn13 掛在兩本以上上架書)—— 唯讀,只產複核清單(2026-12-17)
 *
 * ═══ 為什麼需要這支工具 ═══
 * 基道補回 ISBN 後(Asana 1217969441137237)出現 2,213 組撞號(12/10 副本)。
 * merge_duplicate_books.php 模式一用「正規化書名＋第一作者」分組,作者或書名寫法不同就抓不到;
 * 小霏抽樣 80 組約一半要靠 ISBN 分組(R-faye-1215-01)。合併工具本身不改:
 * 這支產 --pairs 吃的 TSV,人看過再交 --pairs 合併(併的時候照樣寫 book_redirects 轉址)。
 *
 * ═══ 規則 ═══ 見 tools/lib_isbndup.php(同來源整組降人看;冊次／套書不同降人看;高信心預填「併入」;其餘留白給人看)
 *
 * ═══ 輸出 ═══
 * crawler/data/isbn_dup_review.tsv(UTF-8 with BOM,Excel 可直開),前 7 欄與 --pairs 相容。
 * 人看過後:
 *   php tools/merge_duplicate_books.php --pairs=crawler/data/isbn_dup_review.tsv --dry-run
 *   php tools/merge_duplicate_books.php --pairs=crawler/data/isbn_dup_review.tsv     # 寫入,沒有 undo,要熊叔叔按過
 *
 * 用法(唯讀,不寫資料庫):php tools/find_isbn_duplicates.php [--out=路徑]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__) . '/app/lib/db.php';
require_once __DIR__ . '/lib_isbndup.php';

$opt = getopt('', ['out::']);
$out = (string) ($opt['out'] ?? (dirname(__DIR__) . '/crawler/data/isbn_dup_review.tsv'));

$pdo = db();
$pdo->exec('SET NAMES utf8mb4');

// 只撈撞號的書(先用子查詢縮小範圍,不掃全部 editions)
$sql = "SELECT b.book_id, b.title, b.author, b.isbn13, b.source,
               (SELECT COUNT(*) FROM editions e WHERE e.book_id = b.book_id) AS ed_cnt
          FROM books b
          JOIN (SELECT isbn13 FROM books
                 WHERE is_published = 1 AND isbn13 IS NOT NULL AND isbn13 <> ''
                 GROUP BY isbn13 HAVING COUNT(*) > 1) d ON d.isbn13 = b.isbn13
         WHERE b.is_published = 1";
$books = $pdo->query($sql)->fetchAll();

['rows' => $rows, 'stat' => $s] = isbndup_build($books);

$fh = fopen($out, 'w');
if ($fh === false) exit("寫不進 {$out}\n");
fwrite($fh, "\xEF\xBB\xBF");
fwrite($fh, implode("\t", isbndup_header()) . "\n");
foreach ($rows as $r) {
    fwrite($fh, implode("\t", array_map(fn($x) => str_replace(["\t", "\n", "\r"], ' ', (string) $x), $r)) . "\n");
}
fclose($fh);

echo "ISBN 撞號:{$s['groups']} 組(2 本 {$s['g2']}、3 本以上 {$s['g3plus']})\n";
echo "同來源:{$s['same_source']} 組({$s['same_source_books']} 本)整組降人看 {$s['same_source_rows']} 列；跨來源:{$s['cross']} 組\n";
echo "逐筆:書名相同 {$s['書名相同']}、冊次或套書不同 {$s['冊次或套書不同']}、去括號後相同 {$s['去括號後相同']}、一方多副標或叢書名 {$s['一方多副標或叢書名']}、一方包含另一方 {$s['一方包含另一方']}、書名不同 {$s['書名不同']}、組內有同來源 {$s['組內有同來源']}\n";
echo "高(預填併入){$s['高']}、人看(留白){$s['人看']}；清單 " . count($rows) . " 列\n";
echo "清單:{$out}\n";
echo "人看過後:php tools/merge_duplicate_books.php --pairs={$out} --dry-run\n";
