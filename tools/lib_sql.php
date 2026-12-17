<?php
declare(strict_types=1);
/**
 * 產給 sudo ccnda-db-run 的 SQL 用的字串字面值。Asana 1221501602963336（小布 12/15 審 PR #52）。
 *
 * 一律寫成 CONVERT(X'十六進位' USING utf8mb4)，不用 PDO::quote：
 *   PDO::quote 會把 ' " \ 跳脫成反斜線，正式庫的 ccnda-db-run 不收含反斜線的字串
 *   （12/14 換網址 SQL 30,880 個被擋；12/17 人名 B2 的 \n 也被擋）。十六進位不需要任何跳脫，值一個位元組都不變。
 * 比對：CONVERT(...) 的 coercibility 是 4、欄位是 2，WHERE col = sql_str(x) 以欄位 collation 為準（MariaDB 11.8 實測；
 *   日後拿到 MySQL 跑要重驗）。
 */
function sql_str(?string $v): string
{
    return $v === null ? 'NULL' : "CONVERT(X'" . strtoupper(bin2hex($v)) . "' USING utf8mb4)";
}
