<?php
declare(strict_types=1);

/**
 * 本月熱門書目兩段式查詢與短快取單元測試（不連資料庫；Asana 1216468228001935）。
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

echo "== 2. 兩段式 SQL 結構守衛 ==\n";
$sql = popular_books_sql();
t_assert('存在內層子查詢 FROM ( ... ) top', preg_match('/FROM\s*\((.+?)\)\s*top/is', $sql, $m) === 1);
$sub = $m[1] ?? '';
$outer = preg_replace('/FROM\s*\(.+?\)\s*top/is', 'FROM () top', $sql) ?? '';

t_assert('子查詢以 book_clicks JOIN books（is_published = 1）聚合', str_contains($sub, 'FROM book_clicks k') && str_contains($sub, 'JOIN books b ON b.book_id = k.book_id AND b.is_published = 1'));
t_assert('子查詢絕不碰重量級檢視表 v_book_list', !str_contains($sub, 'v_book_list'));
t_assert('子查詢篩選本月 1 日起（走 idx_month_book）', str_contains($sub, "k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')"));
t_assert('子查詢僅依 k.book_id 分組並先 LIMIT :limit', str_contains($sub, 'GROUP BY k.book_id') && str_contains($sub, 'ORDER BY click_count DESC, k.book_id DESC') && str_contains($sub, 'LIMIT :limit'));
t_assert('外層拿 <=20 筆 JOIN v_book_list 與 categories', str_contains($outer, 'JOIN v_book_list v ON v.book_id = top.book_id AND v.is_published = 1') && str_contains($outer, 'LEFT JOIN categories c ON c.category_id = v.category_id'));
t_assert('外層保留最終排序且不再做多欄 GROUP BY', str_contains($outer, 'ORDER BY top.click_count DESC, v.book_id DESC') && !str_contains($outer, 'GROUP BY'));
t_assert('回傳欄位完整相容 finish_cards 與前端契約', str_contains($outer, 'top.click_count') && str_contains($outer, 'v.summary_short') && str_contains($outer, 'c.name AS category_name'));

echo "== 3. DB 指紋隔離與快取路徑安全 ==\n";
$fpProd = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books']);
$fpDev = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books_dev']);
t_assert('不同庫名產生不同快取指紋（防同主機污染）', $fpProd !== $fpDev && strlen($fpProd) === 12);
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'books_popular_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0777, true);
$dirtyPath = popular_books_cache_path(999, '../evil/../../abc', $tmpDir);
t_assert('異常指紋與超界 limit 仍鎖在指定目錄內', dirname($dirtyPath) === $tmpDir && str_ends_with($dirtyPath, '_20.json'));

echo "== 4. 短檔快取命中／逾期／跨月／壞檔降級 ==\n";
$cachePath = popular_books_cache_path(6, $fpProd, $tmpDir);
$calls = 0;
$loader = static function (int $n) use (&$calls): array {
    $calls++;
    return [['book_id' => 100 + $calls, 'limit_seen' => $n, 'click_count' => 42]];
};

$t0 = 1766966400; // 2026-12-29 00:00:00 UTC
$r1 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0, 'ym' => '2026-12', 'ttl' => 300]);
t_assert('首次 miss 呼叫 loader 並寫入快取', $calls === 1 && $r1[0]['book_id'] === 101 && is_file($cachePath));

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

echo "== 5. public/api/index.php 接線守衛 ==\n";
$apiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/index.php');
t_assert('api/index.php 載入 app/lib/popular_books.php', str_contains($apiSrc, "/app/lib/popular_books.php'"));
t_assert('get_books_popular 呼叫 popular_books_cached 與 popular_books_query', str_contains($apiSrc, 'popular_books_cached(') && str_contains($apiSrc, 'popular_books_query('));
t_assert('get_books_popular 輸出公開短快取標頭 Cache-Control', str_contains($apiSrc, "header('Cache-Control: public, max-age=' . POPULAR_CACHE_TTL);"));
t_assert('api/index.php 不再有舊版 book_clicks 直接 JOIN v_book_list', !preg_match('/FROM\s+book_clicks\s+k\s+JOIN\s+v_book_list/i', $apiSrc));

// 清理暫存測試檔
foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmpDir);

echo "\n結果：PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
