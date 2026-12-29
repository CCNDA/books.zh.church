<?php
declare(strict_types=1);

/**
 * 本月熱門書目三段式查詢與短快取單元測試（不連資料庫；Asana 1216468228001935）。
 * 用法：php tools/test_popular_books.php
 */

require dirname(__DIR__) . '/app/lib/popular_books.php';

$pass = 0;
$fail = 0;

function t_assert(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$label}\n";
    } else {
        $fail++;
        echo "  ✗ {$label}" . ($detail !== '' ? "（{$detail}）" : '') . "\n";
    }
}

echo "== 1. limit 邊界正規化 ==\n";
t_assert('limit=0 收斂至 1', popular_books_clamp_limit(0) === 1);
t_assert('limit=-5 收斂至 1', popular_books_clamp_limit(-5) === 1);
t_assert('limit=6 維持 6', popular_books_clamp_limit(6) === 6);
t_assert('limit=20 維持 20', popular_books_clamp_limit(20) === 20);
t_assert('limit=99 收斂至 20', popular_books_clamp_limit(99) === 20);

echo "== 2. 三段式 SQL 結構守衛（對齊 MariaDB 10.11 實測 0.14 秒寫法） ==\n";
$sql = popular_books_sql();
t_assert(
    '存在三段式結構：最內層 t → 中層 top → 外層 v_book_list',
    preg_match('/FROM\s*\(\s*SELECT\s+t\.book_id,\s*t\.click_count\s+FROM\s*\((.+?)\)\s*t\s+(.+?)\)\s*top/is', $sql, $m) === 1
);
$innerT = $m[1] ?? '';
$midTop = $m[2] ?? '';
$outer = preg_replace('/FROM\s*\(\s*SELECT\s+t\.book_id,\s*t\.click_count\s+FROM\s*\(.+?\)\s*t\s+.+?\)\s*top/is', 'FROM () top', $sql) ?? '';

t_assert('最內層 t 僅在 book_clicks 走 idx_month_book 聚合', str_contains($innerT, 'FROM book_clicks k') && str_contains($innerT, "k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')") && str_contains($innerT, 'GROUP BY k.book_id'));
t_assert('最內層 t 絕不 JOIN books 也不碰 v_book_list（避免 2.7 萬筆點擊先讀大列）', !preg_match('/\bJOIN\b/i', $innerT) && !str_contains($innerT, 'v_book_list'));
t_assert('中層 top 聚合後才 JOIN books 篩 is_published = 1 並先 LIMIT :limit', str_contains($midTop, 'JOIN books b ON b.book_id = t.book_id AND b.is_published = 1') && str_contains($midTop, 'ORDER BY t.click_count DESC, t.book_id DESC') && str_contains($midTop, 'LIMIT :limit'));
t_assert('中層 top 絕不碰重量級檢視表 v_book_list', !str_contains($midTop, 'v_book_list'));
t_assert('外層拿 <=20 筆 JOIN v_book_list 與 categories', str_contains($outer, 'JOIN v_book_list v ON v.book_id = top.book_id AND v.is_published = 1') && str_contains($outer, 'LEFT JOIN categories c ON c.category_id = v.category_id'));
t_assert('外層保留最終排序且不再做多欄 GROUP BY', str_contains($outer, 'ORDER BY top.click_count DESC, v.book_id DESC') && !str_contains($outer, 'GROUP BY'));
t_assert('回傳欄位完整相容 finish_cards 與前端契約', str_contains($outer, 'top.click_count') && str_contains($outer, 'v.summary_short') && str_contains($outer, 'c.name AS category_name'));

echo "== 3. DB 指紋隔離、優先使用 app storage/cache 與路徑安全 ==\n";
$fpProd = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books']);
$fpDev = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books_dev']);
t_assert('不同庫名產生不同快取指紋（防同主機污染）', $fpProd !== $fpDev && strlen($fpProd) === 12);

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'books_popular_test_' . bin2hex(random_bytes(4));
$appCacheDir = $tmpRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
mkdir($appCacheDir, 0777, true);
t_assert('專案內 storage/cache 存在且可寫時優先採用', popular_books_default_cache_dir($tmpRoot) === $appCacheDir);
t_assert('專案內無 storage/cache 時安全退回 sys_get_temp_dir()', popular_books_default_cache_dir($tmpRoot . '_missing') === sys_get_temp_dir());

$dirtyPath = popular_books_cache_path(999, '../evil/../../abc', $appCacheDir);
t_assert('異常指紋與超界 limit 仍鎖在指定目錄內', dirname($dirtyPath) === $appCacheDir && str_ends_with($dirtyPath, '_20.json'));

echo "== 4. 短檔快取命中／逾期／跨月／壞檔降級／擁有者守衛 ==\n";
$cachePath = popular_books_cache_path(6, $fpProd, $appCacheDir);
$calls = 0;
$loader = static function (int $n) use (&$calls): array {
    $calls++;
    return [['book_id' => 100 + $calls, 'limit_seen' => $n, 'click_count' => 42]];
};

$t0 = 1766966400; // 2026-12-29 00:00:00 UTC
$r1 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0, 'ym' => '2026-12', 'ttl' => 300]);
t_assert('首次 miss 呼叫 loader 並寫入快取', $calls === 1 && $r1[0]['book_id'] === 101 && popular_books_is_owned_by_self($cachePath));

$r2 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 299, 'ym' => '2026-12', 'ttl' => 300]);
t_assert('TTL 內（299s）命中快取不重查 DB', $calls === 1 && $r2 === $r1);

$r3 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 300, 'ym' => '2026-12', 'ttl' => 300]);
t_assert('滿 TTL（300s）自動重查並刷新快取', $calls === 2 && $r3[0]['book_id'] === 102);

$r4 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 310, 'ym' => '2027-01', 'ttl' => 300]);
t_assert('跨月（2026-12→2027-01）即使在 TTL 內亦立即失效重查', $calls === 3 && $r4[0]['book_id'] === 103);

file_put_contents($cachePath, '{broken json');
$r5 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 320, 'ym' => '2027-01', 'ttl' => 300]);
t_assert('壞 JSON 快取靜默降級重查 DB 並覆寫修復', $calls === 4 && $r5[0]['book_id'] === 104);

$r6 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 325, 'ym' => '2027-01', 'ttl' => 300]);
t_assert('修復後再次命中快取', $calls === 4 && $r6[0]['book_id'] === 104);
t_assert('不存在的路徑擁有者檢查回 false', popular_books_is_owned_by_self($cachePath . '.missing') === false);

echo "== 5. public/api/index.php 接線守衛 ==\n";
$apiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/index.php');
t_assert('api/index.php 載入 app/lib/popular_books.php', str_contains($apiSrc, "/app/lib/popular_books.php'"));
t_assert('get_books_popular 呼叫 popular_books_cached 與 popular_books_query', str_contains($apiSrc, 'popular_books_cached(') && str_contains($apiSrc, 'popular_books_query('));
t_assert('get_books_popular 輸出公開短快取標頭 Cache-Control', str_contains($apiSrc, "header('Cache-Control: public, max-age=' . POPULAR_CACHE_TTL);"));
t_assert('api/index.php 不再有舊版 book_clicks 直接 JOIN v_book_list', !preg_match('/FROM\s+book_clicks\s+k\s+JOIN\s+v_book_list/i', $apiSrc));

// 清理本測試建立之暫存目錄
foreach (glob($appCacheDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($appCacheDir);
@rmdir($tmpRoot . DIRECTORY_SEPARATOR . 'storage');
@rmdir($tmpRoot);

echo "\n結果：PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
