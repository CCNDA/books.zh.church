<?php
declare(strict_types=1);

/**
 * 本月熱門書目（GET /api/books/popular）三段式查詢與伺服器端短 TTL 快取（Asana 1216468228001935）。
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
 * - SQL 等價前提（已對照 database/migrations/2026-12-18_author_display_hidden.sql 與 005_book_clicks.sql）：
 *   1. v_book_list 定義為單表 `FROM books b` 搭配 SELECT 內純量相關子查詢，無 JOIN/WHERE/GROUP BY，與 books 嚴格 1:1；
 *   2. book_clicks.click_id 為 NOT NULL PRIMARY KEY，COUNT(*) 與 COUNT(k.click_id) 嚴格等價。
 * - 快取層級（僅保留伺服器端 5 分鐘／300 秒檔案快取，HTTP 回應明確下達 Cache-Control: no-store，避免瀏覽器／共用快取把過期或跨月資料再延 5 分鐘）：
 *   - 僅於可驗證本行程 POSIX UID（posix_geteuid）時啟用檔案快取；查不出擁有者時直接停用檔案快取、退回直查 DB。
 *   - 優先使用專案內已建立之私有 storage/cache，否則於系統暫存目錄獨占建立 0700 私有子目錄（books_popular_cache_<uid>），
 *     不對路徑執行事後 chmod；建立失敗或遭他帳號搶建／置換為符號連結即直接停用快取。
 *   - 讀取時先開檔再對 fd 執行 fstat 與 lstat inode 比對以防路徑競態；寫入一律透過同目錄 tempnam + chmod 0600 + 原子 rename；任何異常皆靜默退回直查資料庫（0.14 秒）。
 * - 單一時鐘來源與下架／跨月失效口徑：
 *   - 查詢月界（:month_start）與伺服器快取 ym／now 統一取自同一筆資料庫 NOW()（popular_books_db_clock），與 book_clicks.clicked_at（DB DEFAULT CURRENT_TIMESTAMP）嚴格同源，即使 PHP 與 MariaDB 時區不同，跨月仍立即失效。
 *   - 書籍下架後最多延遲一個伺服器快取 TTL（300 秒／5 分鐘）自熱門榜移除（已獲小秘確認可接受並明載於 PR 說明）。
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
        WHERE k.clicked_at >= :month_start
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

/**
 * 單一時鐘來源（以資料庫 NOW() 為準）：
 * book_clicks.clicked_at 使用資料庫 DEFAULT CURRENT_TIMESTAMP，因此查詢月界（month_start）
 * 與伺服器快取 ym／now 統一取自同一筆資料庫 NOW()，避免 PHP 與資料庫時區不同造成跨月不一致。
 *
 * @return array{ym: string, month_start: string, now: int}
 */
function popular_books_db_clock(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT DATE_FORMAT(NOW(), '%Y-%m') AS ym, DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00') AS month_start, UNIX_TIMESTAMP(NOW()) AS now_ts"
    );
    $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
    $ym = is_array($row) && isset($row['ym']) ? (string) $row['ym'] : '';
    $monthStart = is_array($row) && isset($row['month_start']) ? (string) $row['month_start'] : '';
    $nowTs = is_array($row) && isset($row['now_ts']) ? (int) $row['now_ts'] : 0;
    if (!preg_match('/^\d{4}-\d{2}$/', $ym) || !preg_match('/^\d{4}-\d{2}-01 00:00:00$/', $monthStart) || $nowTs <= 0) {
        throw new RuntimeException('無法從資料庫取得有效的當月時鐘（NOW()）');
    }
    return [
        'ym'          => $ym,
        'month_start' => $monthStart,
        'now'         => $nowTs,
    ];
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

/** 取得目前行程之 POSIX UID；若環境無 posix_geteuid 則回 null（停用檔案快取，fail-closed） */
function popular_books_self_uid(?callable $uidProvider = null): ?int
{
    if ($uidProvider !== null) {
        $uid = $uidProvider();
        return is_int($uid) && $uid >= 0 ? $uid : null;
    }
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    return null;
}

/** 驗證快取目錄安全：非符號連結、實體目錄、可寫、屬本行程 UID 且不可由群組／其他人寫入 */
function popular_books_dir_safe(string $dir, ?int $selfUid, ?callable $lstatFn = null): bool
{
    if ($selfUid === null || $dir === '' || is_link($dir) || !is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    $st = $lstatFn !== null ? $lstatFn($dir) : @lstat($dir);
    if (!is_array($st)) {
        return false;
    }
    $mode = (int) ($st['mode'] ?? 0);
    if (($mode & 0170000) !== 0040000) {
        return false;
    }
    if (($st['uid'] ?? null) !== $selfUid) {
        return false;
    }
    if (($mode & 0022) !== 0) {
        return false;
    }
    return true;
}

/**
 * 預設快取目錄：
 * - 無可驗證 POSIX UID 時回空字串（停用檔案快取）。
 * - 優先使用專案內已建立且權限安全之 storage/cache；
 * - 否則於系統暫存目錄檢查或獨占建立僅限本 UID 存取的 0700 私有子目錄（books_popular_cache_<uid>）；
 * - 絕不對路徑執行事後 chmod；若目錄建立失敗、已是符號連結或遭他帳號搶建，立即回空字串（停用檔案快取，退回直查 DB）。
 */
function popular_books_default_cache_dir(?string $appRoot = null, array $opts = []): string
{
    $selfUid = popular_books_self_uid($opts['uid_provider'] ?? null);
    if ($selfUid === null) {
        return '';
    }
    $lstatFn = $opts['lstat_fn'] ?? null;
    $root = $appRoot !== null && $appRoot !== '' ? rtrim($appRoot, '/\\') : dirname(__DIR__, 2);
    $appCache = $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
    if (popular_books_dir_safe($appCache, $selfUid, $lstatFn)) {
        return $appCache;
    }

    $tmpBase = isset($opts['tmp_base']) ? rtrim((string) $opts['tmp_base'], '/\\') : rtrim(sys_get_temp_dir(), '/\\');
    if ($tmpBase === '' || !is_dir($tmpBase)) {
        return '';
    }
    $privDir = $tmpBase . DIRECTORY_SEPARATOR . 'books_popular_cache_' . $selfUid;
    if (popular_books_dir_safe($privDir, $selfUid, $lstatFn)) {
        return $privDir;
    }
    if (is_link($privDir) || file_exists($privDir)) {
        return '';
    }
    $mkdirFn = $opts['mkdir_fn'] ?? null;
    $created = $mkdirFn !== null ? (bool) $mkdirFn($privDir, 0700) : @mkdir($privDir, 0700, false);
    if (!$created) {
        return '';
    }
    if (popular_books_dir_safe($privDir, $selfUid, $lstatFn)) {
        return $privDir;
    }
    return '';
}

function popular_books_cache_path(int $limit, string $dbFingerprint, ?string $cacheDir = null, array $opts = []): string
{
    $limit = popular_books_clamp_limit($limit);
    $fp = preg_replace('/[^a-f0-9]/', '', strtolower($dbFingerprint)) ?: 'default';
    $fp = substr($fp, 0, 16);
    $dir = $cacheDir !== null
        ? rtrim($cacheDir, '/\\')
        : popular_books_default_cache_dir(null, $opts);
    if ($dir === '') {
        return '';
    }
    return $dir . DIRECTORY_SEPARATOR . "books_popular_{$fp}_{$limit}.json";
}

/** 確認既有快取檔為非符號連結之一般檔、屬本行程 UID 且不可由群組／其他人寫入；查不出 UID 一律回 false */
function popular_books_is_owned_by_self(string $path, array $opts = []): bool
{
    $selfUid = popular_books_self_uid($opts['uid_provider'] ?? null);
    if ($selfUid === null || $path === '' || is_link($path) || !is_file($path)) {
        return false;
    }
    $lstatFn = $opts['lstat_fn'] ?? null;
    $st = $lstatFn !== null ? $lstatFn($path) : @lstat($path);
    if (!is_array($st)) {
        return false;
    }
    $mode = (int) ($st['mode'] ?? 0);
    if (($mode & 0170000) !== 0100000) {
        return false;
    }
    if (($st['uid'] ?? null) !== $selfUid) {
        return false;
    }
    if (($mode & 0022) !== 0) {
        return false;
    }
    return true;
}

/**
 * 讀取伺服器端快取檔：
 * - 無可驗證 UID 時立即回 null（停用檔案快取）。
 * - 先開啟檔案控制代碼再對實際 fd 執行 fstat，並比對 lstat 的 dev/ino 與非符號連結／擁有者／權限，避免檢查與讀取間路徑競態。
 */
function popular_books_read_cache(string $path, int $now, string $ym, int $ttl = POPULAR_CACHE_TTL, array $opts = []): ?array
{
    $selfUid = popular_books_self_uid($opts['uid_provider'] ?? null);
    if ($ttl <= 0 || $selfUid === null || $path === '' || is_link($path)) {
        return null;
    }
    $fh = @fopen($path, 'rb');
    if (!is_resource($fh)) {
        return null;
    }
    try {
        $fstatFn = $opts['fstat_fn'] ?? null;
        $lstatFn = $opts['lstat_fn'] ?? null;
        $fst = $fstatFn !== null ? $fstatFn($fh, $path) : @fstat($fh);
        $lst = $lstatFn !== null ? $lstatFn($path) : @lstat($path);
        if (!is_array($fst) || !is_array($lst)) {
            return null;
        }
        $fMode = (int) ($fst['mode'] ?? 0);
        $lMode = (int) ($lst['mode'] ?? 0);
        if (($fMode & 0170000) !== 0100000 || ($lMode & 0170000) !== 0100000) {
            return null;
        }
        if (($fst['dev'] ?? -1) !== ($lst['dev'] ?? -2) || ($fst['ino'] ?? -1) !== ($lst['ino'] ?? -2)) {
            return null;
        }
        if (($fst['uid'] ?? null) !== $selfUid || ($fMode & 0022) !== 0) {
            return null;
        }
        $raw = stream_get_contents($fh);
    } finally {
        fclose($fh);
    }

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

/**
 * 原子寫入伺服器端快取檔：
 * - 無可驗證 UID 或目錄／目標檔安全性不符時直接拒絕（回 false），不覆寫非自己擁有之檔案。
 * - 確認 tempnam 產出位於目標目錄內，設定 0600 後原子 rename；rename 失敗即刪暫存檔回 false，不再直接覆寫目標路徑。
 */
function popular_books_write_cache(string $path, array $items, int $now, string $ym, array $opts = []): bool
{
    $selfUid = popular_books_self_uid($opts['uid_provider'] ?? null);
    if ($selfUid === null || $path === '' || is_link($path)) {
        return false;
    }
    $dir = dirname($path);
    if (!popular_books_dir_safe($dir, $selfUid, $opts['lstat_fn'] ?? null)) {
        return false;
    }
    if (file_exists($path) && !popular_books_is_owned_by_self($path, $opts)) {
        return false;
    }
    $json = json_encode(
        ['ym' => $ym, 'cached_at' => $now, 'items' => array_values($items)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if (!is_string($json)) {
        return false;
    }
    $realDir = realpath($dir);
    if (!is_string($realDir) || $realDir === '') {
        return false;
    }
    $tmp = @tempnam($realDir, 'bpop_');
    if (!is_string($tmp) || $tmp === '' || realpath(dirname($tmp)) !== $realDir) {
        if (is_string($tmp) && $tmp !== '') {
            @unlink($tmp);
        }
        return false;
    }
    @chmod($tmp, 0600);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function popular_books_query(PDO $pdo, int $limit, ?string $monthStart = null): array
{
    $limit = popular_books_clamp_limit($limit);
    if ($monthStart === null || $monthStart === '') {
        $monthStart = popular_books_db_clock($pdo)['month_start'];
    }
    $stmt = $pdo->prepare(popular_books_sql());
    $stmt->bindValue(':month_start', $monthStart, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * 帶伺服器端短檔快取取得熱門書目；快取命中時不呼叫 $loader，無 POSIX UID 或讀寫失敗時自動靜默退回 $loader。
 * 實際線上應由 popular_books_db_clock($pdo) 提供 now 與 ym，確保快取與 SQL 共用同一資料庫時鐘。
 *
 * @param callable(int): array $loader 接收正規化後的 $limit，回傳已 finish_cards() 處理之陣列
 * @param array{cache_path?: string, now?: int, ym?: string, ttl?: int, uid_provider?: callable, lstat_fn?: callable, fstat_fn?: callable} $opts
 */
function popular_books_cached(int $limit, callable $loader, array $opts = []): array
{
    $limit = popular_books_clamp_limit($limit);
    $now = isset($opts['now']) ? (int) $opts['now'] : time();
    $ym = isset($opts['ym']) ? (string) $opts['ym'] : date('Y-m', $now);
    $ttl = isset($opts['ttl']) ? (int) $opts['ttl'] : POPULAR_CACHE_TTL;
    $cachePath = isset($opts['cache_path']) ? (string) $opts['cache_path'] : '';

    if ($cachePath !== '' && $ttl > 0) {
        $hit = popular_books_read_cache($cachePath, $now, $ym, $ttl, $opts);
        if ($hit !== null) {
            return $hit;
        }
    }

    $items = $loader($limit);
    if ($cachePath !== '' && $ttl > 0) {
        popular_books_write_cache($cachePath, $items, $now, $ym, $opts);
    }
    return $items;
}
