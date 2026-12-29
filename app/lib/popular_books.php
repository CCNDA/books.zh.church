<?php
declare(strict_types=1);

/**
 * 本月熱門書目（GET /api/books/popular）三段式查詢與短 TTL 快取（Asana 1216468228001935）。
 *
 * 效能根因與改法（經 2026-12-29 正式庫唯讀 cora_ro 實測，本月 27,679 筆點擊）：
 * - 舊查詢把 book_clicks 直接 JOIN 重量級檢視表 v_book_list 再做 12 欄 GROUP BY，耗時 10～16 秒。
 * - 兩段式（內層 book_clicks JOIN books 再 GROUP BY）在 MariaDB 10.11 會被轉為 LATERAL DERIVED
 *   並逐筆點擊 eq_ref books，仍耗時 12.73 秒。
 * - 改為三段式：
 *   1. 最內層 t：純對 book_clicks 走覆蓋索引 idx_month_book (clicked_at, book_id) 自己 GROUP BY k.book_id；
 *   2. 中層 top：聚合後（筆數大幅縮減）才 JOIN books 篩 is_published = 1 並 ORDER BY + LIMIT :limit（<= 20）；
 *   3. 外層：僅以 <= 20 筆主鍵 JOIN v_book_list 與 categories 補齊顯示欄位並保留排序（正式庫實測 0.14 秒，
 *      前 20 名 book_id 與順序與舊版完全一致，免動 schema）。
 * - 短快取（5 分鐘／300 秒）：優先寫入 app 自己的 storage/cache（由 .gitignore 排除、不進版控），
 *   若目錄不存在／不可寫才退回 sys_get_temp_dir()，並於讀寫前後檢查非符號連結與 POSIX 檔案擁有者（防多帳號主機
 *   /tmp 搶先建檔污染）；任何異常皆靜默退回直查資料庫。
 * - 註：快取 ym 取 PHP date('Y-m')、SQL 採 MariaDB NOW()；跨月若兩端時區不同，5 分鐘 TTL 內自動對齊。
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
    SELECT t.book_id, t.click_count
    FROM (
        SELECT k.book_id, COUNT(*) AS click_count
        FROM book_clicks k
        WHERE k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')
        GROUP BY k.book_id
    ) t
    JOIN books b ON b.book_id = t.book_id AND b.is_published = 1
    ORDER BY t.click_count DESC, t.book_id DESC
    LIMIT :limit
) top
JOIN v_book_list v ON v.book_id = top.book_id AND v.is_published = 1
LEFT JOIN categories c ON c.category_id = v.category_id
ORDER BY top.click_count DESC, v.book_id DESC
SQL;
}

/** 依 DB 連線設定產出短指紋，避免同主機不同庫（正式／測試／隔離站）共用快取檔 */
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

/** 預設快取目錄：優先使用專案內 storage/cache（若已存在且可寫），否則退回系統暫存目錄 */
function popular_books_default_cache_dir(?string $appRoot = null): string
{
    $root = $appRoot !== null && $appRoot !== '' ? rtrim($appRoot, '/\\') : dirname(__DIR__, 2);
    $appCache = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
    if (is_dir($appCache) && !is_link($appCache) && is_writable($appCache)) {
        return $appCache;
    }
    return sys_get_temp_dir();
}

function popular_books_cache_path(int $limit, string $dbFingerprint, ?string $cacheDir = null): string
{
    $limit = popular_books_clamp_limit($limit);
    $fp = preg_replace('/[^a-f0-9]/', '', strtolower($dbFingerprint)) ?: 'default';
    $fp = substr($fp, 0, 16);
    $dir = rtrim($cacheDir !== null && $cacheDir !== '' ? $cacheDir : popular_books_default_cache_dir(), '/\\');
    return $dir . DIRECTORY_SEPARATOR . "books_popular_{$fp}_{$limit}.json";
}

/** 確認既有快取檔不是符號連結，且在 POSIX 主機上屬於目前行程 UID（防 /tmp 搶建檔污染） */
function popular_books_is_owned_by_self(string $path): bool
{
    if ($path === '' || is_link($path) || !is_file($path)) {
        return false;
    }
    if (function_exists('posix_geteuid')) {
        $owner = @fileowner($path);
        if ($owner === false || $owner !== posix_geteuid()) {
            return false;
        }
    }
    return true;
}

function popular_books_read_cache(string $path, int $now, string $ym, int $ttl = POPULAR_CACHE_TTL): ?array
{
    if ($ttl <= 0 || !popular_books_is_owned_by_self($path)) {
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
    if ($path === '' || is_link($path)) {
        return false;
    }
    if (file_exists($path) && !popular_books_is_owned_by_self($path)) {
        // 目標檔已存在但非本行程擁有（例如多帳號主機 /tmp 被搶建），拒絕覆寫，靜默退回直查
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
    if (!is_dir($dir) || is_link($dir) || !is_writable($dir)) {
        return false;
    }
    $tmp = @tempnam($dir, 'bpop_');
    if (!is_string($tmp) || $tmp === '') {
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        // 僅於非 POSIX（Windows）或已確認目標屬本行程擁有時才允許退回覆寫
        $canOverwrite = !file_exists($path) || popular_books_is_owned_by_self($path);
        $ok = $canOverwrite && (@file_put_contents($path, $json, LOCK_EX) !== false);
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
