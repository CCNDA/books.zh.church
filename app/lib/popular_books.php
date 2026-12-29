<?php
declare(strict_types=1);

/**
 * 本月熱門書目（GET /api/books/popular）兩段式查詢與短 TTL 快取（Asana 1216468228001935）。
 *
 * 效能根因與改法：
 * - 舊查詢把整張 book_clicks 直接 JOIN 重量級檢視表 v_book_list 後，再對 12 欄（含 summary）
 *   做 GROUP BY 才 LIMIT 6，實測 10～16 秒。
 * - 改為兩段式：子查詢先用 idx_month_book (clicked_at, book_id) 針對 book_clicks JOIN books
 *   （is_published = 1）彙總出前 :limit 筆（最多 20 筆）book_id 與 click_count；外層再以這
 *   <= 20 筆主鍵去 JOIN v_book_list 與 categories 補齊顯示欄位，零 schema 變更。
 * - 另加 5 分鐘（300 秒）本機短檔快取（鍵含 DB 指紋與 limit，並核對 YYYY-MM 防跨月殘留），
 *   讀寫失敗一律靜默退回直查資料庫，不影響 API 可用性。
 */

const POPULAR_CACHE_TTL = 300;
const POPULAR_MIN_LIMIT = 1;
const POPULAR_MAX_LIMIT = 20;

function popular_books_clamp_limit(int $limit): int
{
    return min(POPULAR_MAX_LIMIT, max(POPULAR_MIN_LIMIT, $limit));
}

function popular_books_sql(): string
{
    return <<<'SQL'
SELECT v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
       v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id,
       c.name AS category_name, top.click_count
FROM (
    SELECT k.book_id, COUNT(*) AS click_count
    FROM book_clicks k
    JOIN books b ON b.book_id = k.book_id AND b.is_published = 1
    WHERE k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')
    GROUP BY k.book_id
    ORDER BY click_count DESC, k.book_id DESC
    LIMIT :limit
) top
JOIN v_book_list v ON v.book_id = top.book_id AND v.is_published = 1
LEFT JOIN categories c ON c.category_id = v.category_id
ORDER BY top.click_count DESC, v.book_id DESC
SQL;
}

/** 依 DB 連線設定產出短指紋，避免同主機不同庫（正式／測試／隔離站）共用 /tmp 快取檔 */
function popular_books_db_fingerprint(array $dbConfig): string
{
    $raw = sprintf(
        '%s|%s|%s',
        (string) ($dbConfig['host'] ?? ''),
        (string) ($dbConfig['port'] ?? ''),
        (string) ($dbConfig['name'] ?? '')
    );
    return substr(hash('sha256', $raw), 0, 12);
}

function popular_books_cache_path(int $limit, string $dbFingerprint, ?string $cacheDir = null): string
{
    $limit = popular_books_clamp_limit($limit);
    $fp = preg_replace('/[^a-f0-9]/', '', strtolower($dbFingerprint)) ?: 'default';
    $fp = substr($fp, 0, 16);
    $dir = rtrim($cacheDir !== null && $cacheDir !== '' ? $cacheDir : sys_get_temp_dir(), '/\\');
    return $dir . DIRECTORY_SEPARATOR . "books_popular_{$fp}_{$limit}.json";
}

function popular_books_read_cache(string $path, int $now, string $ym, int $ttl = POPULAR_CACHE_TTL): ?array
{
    if ($ttl <= 0 || $path === '' || !is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return null;
    }
    $cachedAt = $decoded['cached_at'] ?? null;
    $cachedYm = $decoded['ym'] ?? null;
    $items = $decoded['items'] ?? null;
    if (!is_int($cachedAt) || $cachedYm !== $ym || !is_array($items)) {
        return null;
    }
    if ($cachedAt > $now + 60 || ($now - $cachedAt) >= $ttl) {
        return null;
    }
    return $items;
}

function popular_books_write_cache(string $path, array $items, int $now, string $ym): bool
{
    if ($path === '') {
        return false;
    }
    $json = json_encode(
        ['ym' => $ym, 'cached_at' => $now, 'items' => array_values($items)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if (!is_string($json)) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $tmp = @tempnam($dir, 'bpop_');
    if (!is_string($tmp) || $tmp === '') {
        return @file_put_contents($path, $json, LOCK_EX) !== false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        // Windows 目標檔已存在時 rename 偶有競爭，改以覆寫並清暫存檔
        $ok = @file_put_contents($path, $json, LOCK_EX) !== false;
        @unlink($tmp);
        return $ok;
    }
    return true;
}

function popular_books_query(PDO $pdo, int $limit): array
{
    $limit = popular_books_clamp_limit($limit);
    $stmt = $pdo->prepare(popular_books_sql());
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * 帶短檔快取取得熱門書目；快取命中時不呼叫 $loader，讀寫失敗自動靜默退回 $loader。
 *
 * @param callable(int): array $loader 接收正規化後的 $limit，回傳已 finish_cards() 處理之陣列
 * @param array{cache_path?: string, now?: int, ym?: string, ttl?: int} $opts
 */
function popular_books_cached(int $limit, callable $loader, array $opts = []): array
{
    $limit = popular_books_clamp_limit($limit);
    $now = isset($opts['now']) ? (int) $opts['now'] : time();
    $ym = isset($opts['ym']) ? (string) $opts['ym'] : date('Y-m', $now);
    $ttl = isset($opts['ttl']) ? (int) $opts['ttl'] : POPULAR_CACHE_TTL;
    $cachePath = isset($opts['cache_path']) ? (string) $opts['cache_path'] : '';

    if ($cachePath !== '' && $ttl > 0) {
        $hit = popular_books_read_cache($cachePath, $now, $ym, $ttl);
        if ($hit !== null) {
            return $hit;
        }
    }

    $items = $loader($limit);
    if ($cachePath !== '' && $ttl > 0) {
        popular_books_write_cache($cachePath, $items, $now, $ym);
    }
    return $items;
}
