<?php
declare(strict_types=1);
require_once __DIR__ . '/lib_sql.php';
/**
 * Tecman（新加坡）中文書購書連結：讀 tools/tecman_links.tsv，產一支 SQL 檔（本程式不寫庫）
 * Asana 1220591860639661；熊叔叔 12/11 21:57 TG 按「乙 只替幾十本中文書補購書連結」（不做完整 Tecman 爬蟲）
 *
 * 每一列＝人工對好的「書目網 book_id ↔ Tecman 商品頁」（ISBN／聖經貨號／書名＋作者，小芯 12/12 對照）。
 * 每本書新增一個 source='tecman' 的 edition，掛：購書連結（links buy）、新幣價格（formats_prices print SGD）、有 ISBN 就掛 ISBN13。
 * 跟天道北美一樣：Tecman 是購書管道，不覆蓋書目網既有的書名／作者／出版社。
 *
 * 用法（主機 SSH，在 /home/ubuntu/books 下）：
 *   php tools/tecman_links.php tools/tecman_links.tsv /tmp/tecman_links.sql
 * 正式庫寫入一律：sudo ccnda-db-run /tmp/tecman_links.sql（先試跑、筆數對）→ 再加 --commit
 * 冪等：同一個商品網址已經有 tecman edition 就整列跳過；跑第二次全部 0 列。
 * 檢查不過（book_id 不存在／已下架、網址不是 Tecman 商品頁、價格不是數字、ISBN 格式錯、網址重複）就不產 SQL，exit 3。
 */
require __DIR__ . '/../app/lib/db.php';

const TECMAN_PLATFORM = 'Tecman 書房(新加坡)';

/** 讀 TSV → 列；格式錯回 [列, 錯誤清單] */
function tecman_read(string $path): array
{
    $rows = []; $errs = [];
    $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
    $head = explode("\t", (string) array_shift($lines));
    if ($head !== ['book_id', 'isbn13', 'price_sgd', 'matched_by', 'url', 'tecman_name']) $errs[] = '表頭不對';
    $seen = [];
    foreach ($lines as $i => $ln) {
        if (trim($ln) === '') continue;
        $c = explode("\t", $ln);
        $n = $i + 2;
        if (count($c) !== 6) { $errs[] = "第 $n 列欄數不是 6"; continue; }
        [$bid, $isbn, $price, $how, $url, $name] = $c;
        if (!ctype_digit($bid)) $errs[] = "第 $n 列 book_id 不是數字";
        if ($isbn !== '' && !preg_match('/^97[89]\d{10}$/', $isbn)) $errs[] = "第 $n 列 ISBN13 格式錯";
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $price)) $errs[] = "第 $n 列價格不是數字";
        if (!preg_match('#^https://www\.tecman\.com\.sg/product-page/[^\s/]+$#', $url)) $errs[] = "第 $n 列不是 Tecman 商品頁網址";
        if (isset($seen[$url])) $errs[] = "第 $n 列網址重複（第 {$seen[$url]} 列）";
        $seen[$url] = $n;
        $rows[] = ['book_id' => (int) $bid, 'isbn13' => $isbn, 'price' => $price, 'how' => $how, 'url' => $url, 'name' => $name];
    }
    return [$rows, $errs];
}

/** 一列 → SQL 句子（帶 NOT EXISTS，冪等） */
function tecman_sql(array $r, callable $q): array
{
    $u = $q($r['url']);
    $find = "(SELECT edition_id FROM editions WHERE source = 'tecman' AND source_url = $u)";
    $s = ["-- book {$r['book_id']}｜{$r['how']}｜" . str_replace(["\n", "\r"], ' ', $r['name']),
          "INSERT INTO editions (book_id, source, source_url) SELECT {$r['book_id']}, 'tecman', $u FROM DUAL"
          . " WHERE NOT EXISTS (SELECT 1 FROM editions WHERE source = 'tecman' AND source_url = $u);",
          "SET @e = $find;",
          "INSERT INTO links (edition_id, link_type, platform, url) SELECT @e, 'buy', " . $q(TECMAN_PLATFORM) . ", $u FROM DUAL"
          . " WHERE @e IS NOT NULL AND NOT EXISTS (SELECT 1 FROM links WHERE edition_id = @e AND link_type = 'buy');",
          "INSERT INTO formats_prices (edition_id, media_type, price, currency) SELECT @e, 'print', {$r['price']}, 'SGD' FROM DUAL"
          . " WHERE @e IS NOT NULL AND NOT EXISTS (SELECT 1 FROM formats_prices WHERE edition_id = @e);"];
    if ($r['isbn13'] !== '') {
        $s[] = "INSERT INTO identifiers (edition_id, id_type, id_value) SELECT @e, 'ISBN13', " . $q($r['isbn13']) . " FROM DUAL"
             . " WHERE @e IS NOT NULL AND NOT EXISTS (SELECT 1 FROM identifiers WHERE edition_id = @e AND id_type = 'ISBN13');";
    }
    return $s;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;   // 給測試 require 用

[$_, $tsv, $out] = $argv + [null, null, null];
if (!$tsv || !$out) { fwrite(STDERR, "用法：php tools/tecman_links.php <tecman_links.tsv> <輸出.sql>\n"); exit(2); }
[$rows, $errs] = tecman_read($tsv);
$pdo = db();
if ($rows) {
    $ids = array_column($rows, 'book_id');
    $st = $pdo->prepare('SELECT book_id FROM books WHERE is_published = 1 AND book_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $ok = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    foreach ($rows as $r) if (!isset($ok[$r['book_id']])) $errs[] = "book_id {$r['book_id']} 不存在或沒上架";
    $have = (int) $pdo->query("SELECT COUNT(*) FROM editions WHERE source = 'tecman'")->fetchColumn();
    printf("TSV %d 列；資料庫現有 tecman edition %d 個\n", count($rows), $have);
}
if ($errs) { echo "🔴 檢查不過，不產 SQL：\n  - " . implode("\n  - ", $errs) . "\n"; exit(3); }
$q = fn($v) => sql_str((string) $v);   // 不用 PDO::quote：會產生反斜線，ccnda-db-run 擋（Asana 1221501602963336）
$sql = ['-- Tecman（新加坡）中文書購書連結；產生：tools/tecman_links.php；Asana 1220591860639661；冪等（NOT EXISTS）',
        '-- 先 sudo ccnda-db-run 試跑看筆數，對了再加 --commit'];
foreach ($rows as $r) array_push($sql, ...tecman_sql($r, $q));
file_put_contents($out, implode("\n", $sql) . "\n");
$nIsbn = count(array_filter($rows, fn($r) => $r['isbn13'] !== ''));
printf("寫出 %s：edition %d、購書連結 %d、價格 %d、ISBN13 %d（第一次跑的預期筆數；跑第二次全部 0）\n", $out, count($rows), count($rows), count($rows), $nIsbn);
