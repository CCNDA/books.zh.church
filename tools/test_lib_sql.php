<?php
declare(strict_types=1);
// tools/lib_sql.php 的 sql_str，以及三支產 SQL 工具不再用 PDO::quote（不連資料庫）。用法：php tools/test_lib_sql.php（全過 exit 0）
// Asana 1221501602963336。CI 由 test_tecman_links.php 帶著跑（不用改 checks.yml）。
require_once __DIR__ . '/lib_sql.php';
require_once __DIR__ . '/tecman_links.php';

$fails = 0;
function sq_ok(string $name, bool $cond): void { global $fails; $fails += $cond ? 0 : 1; echo ($cond ? 'OK  ' : 'NG  ') . $name . "\n"; }

$nasty = "書名 \"引號\" 'O''Brien' \\反斜線\\ 換行\n分號; -- 註解 \0 結尾";
$s = sql_str($nasty);
sq_ok('★ 含 \' " \\ 換行的值產出來沒有反斜線', !str_contains($s, "\\"));
sq_ok('產出只有 CONVERT(X\'…\' USING utf8mb4) 這一種形狀', preg_match("/^CONVERT\\(X'[0-9A-F]*' USING utf8mb4\\)$/", $s) === 1);
sq_ok('十六進位轉回來一個位元組都不變', preg_match("/X'([0-9A-F]*)'/", $s, $m) === 1 && hex2bin($m[1]) === $nasty);
sq_ok("NULL 照舊是 NULL、空字串是 X''", sql_str(null) === 'NULL' && sql_str('') === "CONVERT(X'' USING utf8mb4)");

// cclm 那支照舊可用（改成轉呼叫共用的）
require_once __DIR__ . '/lib_cclm_resync.php';
sq_ok('cclm_sql_str 跟 sql_str 一樣', cclm_sql_str($nasty) === sql_str($nasty) && cclm_sql_str(null) === 'NULL');

// Tecman：用工具裡實際的 $q 產一列，網址帶 ' 和 \ 也不出現反斜線
$U = "https://www.tecman.com.sg/product-page/o'brien\\x";
$q = fn($v) => sql_str((string) $v);
$t = implode("\n", tecman_sql(['book_id' => 7, 'isbn13' => '9789623990820', 'price' => '9.9', 'how' => 'ISBN', 'url' => $U, 'name' => 'n'], $q));
sq_ok('Tecman SQL：網址含 \' 與 \\ 也沒有反斜線', !str_contains($t, "\\"));

// 三支工具的原始碼：產 SQL 的 $q 要走 sql_str，不可以再用 ->quote(
foreach (['tecman_links.php', 'title_stock_fix.php', 'ustiendao_writeback.php'] as $f) {
    $src = (string) file_get_contents(__DIR__ . '/' . $f);
    sq_ok("$f 沒有 ->quote(", !str_contains($src, '->quote('));
    sq_ok("$f 的 \$q 用 sql_str", preg_match('/\$q\s*=.*sql_str\(/', $src) === 1);
}

echo $fails ? "$fails 項失敗\n" : "全部通過\n";
exit($fails ? 1 : 0);
