<?php
declare(strict_types=1);
// tools/tecman_links.php 的檢查與 SQL 形狀（不連資料庫）。用法：php tools/test_tecman_links.php（全過 exit 0）
require __DIR__ . '/tecman_links.php';

$fails = 0;
function ok(string $name, bool $cond): void { global $fails; $fails += $cond ? 0 : 1; echo ($cond ? 'OK  ' : 'NG  ') . $name . "\n"; }
function tsv(array $lines): string { $p = tempnam(sys_get_temp_dir(), 'tm'); file_put_contents($p, implode("\n", $lines) . "\n"); return $p; }
$H = "book_id\tisbn13\tprice_sgd\tmatched_by\turl\ttecman_name";
$U = 'https://www.tecman.com.sg/product-page/abc-123';

[$rows, $errs] = tecman_read(__DIR__ . '/tecman_links.tsv');
ok('正式清單：0 錯、19 列', !$errs && count($rows) === 19);
ok('正式清單：有 ISBN 的 11 列', count(array_filter($rows, fn($r) => $r['isbn13'] !== '')) === 11);

[$r, $e] = tecman_read(tsv([$H, "1\t\t9.9\tx\t$U\tn"]));
ok('一列正常', !$e && $r[0]['book_id'] === 1 && $r[0]['price'] === '9.9');
[, $e] = tecman_read(tsv(["book_id\turl", "1\t$U"]));
ok('表頭不對 → 錯', in_array('表頭不對', $e, true));
[, $e] = tecman_read(tsv([$H, "x1\t\t9.9\tx\t$U\tn"]));
ok('book_id 不是數字 → 錯', (bool) $e);
[, $e] = tecman_read(tsv([$H, "1\t978123\t9.9\tx\t$U\tn"]));
ok('ISBN 格式錯 → 錯', (bool) $e);
[, $e] = tecman_read(tsv([$H, "1\t\tS$9\tx\t$U\tn"]));
ok('價格不是數字 → 錯', (bool) $e);
[, $e] = tecman_read(tsv([$H, "1\t\t9.9\tx\thttps://evil.example/product-page/a\tn"]));
ok('不是 Tecman 網址 → 錯', (bool) $e);
[, $e] = tecman_read(tsv([$H, "1\t\t9.9\tx\t$U\tn", "2\t\t8\tx\t$U\tm"]));
ok('網址重複 → 錯', (bool) array_filter($e, fn($m) => str_contains($m, '網址重複')));
[, $e] = tecman_read(tsv([$H, "1\t\t9.9\tx\t$U"]));
ok('欄數不對 → 錯', (bool) $e);

$q = fn($v) => "'" . str_replace("'", "''", (string) $v) . "'";
$s = tecman_sql(['book_id' => 7, 'isbn13' => '9789623990820', 'price' => '9.9', 'how' => 'ISBN', 'url' => $U, 'name' => "a\nb"], $q);
$ins = array_values(array_filter($s, fn($x) => str_starts_with($x, 'INSERT')));
ok('有 ISBN：4 句 INSERT', count($ins) === 4);
ok('每句 INSERT 都有 NOT EXISTS（冪等）', count(array_filter($ins, fn($x) => str_contains($x, 'NOT EXISTS'))) === 4);
ok('掛在 @e 的三句都擋 @e IS NULL', count(array_filter($ins, fn($x) => str_contains($x, '@e IS NOT NULL'))) === 3);
ok('註解列不斷行（名字裡的換行換成空白）', !str_contains($s[0], "\n") && str_starts_with($s[0], '-- '));
ok('價格幣別 SGD、平台名稱', str_contains(implode(' ', $s), "'SGD'") && str_contains(implode(' ', $s), TECMAN_PLATFORM));
$s2 = tecman_sql(['book_id' => 7, 'isbn13' => '', 'price' => '9.9', 'how' => 'x', 'url' => $U, 'name' => 'n'], $q);
ok('沒 ISBN：3 句 INSERT', count(array_filter($s2, fn($x) => str_starts_with($x, 'INSERT'))) === 3);

// 共用 sql_str 與三支工具不再用 PDO::quote（Asana 1221501602963336）；放這裡跑，CI 不用改 checks.yml
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/test_lib_sql.php'), $rcSql);
ok('test_lib_sql.php 全過', $rcSql === 0);

echo $fails ? "$fails 項失敗\n" : "全部通過\n";
exit($fails ? 1 : 0);
