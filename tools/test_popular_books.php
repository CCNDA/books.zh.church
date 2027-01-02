<?php
declare(strict_types=1);

/**
 * 本月熱門書目三段式查詢、新舊 SQL 等價比對與伺服器端短快取單元測試（Asana 1216468228001935）。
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

t_assert('最內層 t 僅在 book_clicks 走 idx_month_book 聚合並以 :month_start 篩月界', str_contains($innerT, 'FROM book_clicks k') && str_contains($innerT, 'k.clicked_at >= :month_start') && str_contains($innerT, 'GROUP BY k.book_id'));
t_assert('最內層 t 絕不 JOIN books 也不碰 v_book_list（避免 2.7 萬筆點擊先讀大列）', !preg_match('/\bJOIN\b/i', $innerT) && !str_contains($innerT, 'v_book_list'));
t_assert('中層 top 聚合後才 JOIN books 篩 is_published = 1 並先 LIMIT :limit', str_contains($midTop, 'JOIN books b ON b.book_id = t.book_id AND b.is_published = 1') && str_contains($midTop, 'ORDER BY t.click_count DESC, t.book_id DESC') && str_contains($midTop, 'LIMIT :limit'));
t_assert('中層 top 絕不碰重量級檢視表 v_book_list', !str_contains($midTop, 'v_book_list'));
t_assert('外層拿 <=20 筆 JOIN v_book_list 與 categories', str_contains($outer, 'JOIN v_book_list v ON v.book_id = top.book_id AND v.is_published = 1') && str_contains($outer, 'LEFT JOIN categories c ON c.category_id = v.category_id'));
t_assert('外層保留最終排序且不再做多欄 GROUP BY', str_contains($outer, 'ORDER BY top.click_count DESC, v.book_id DESC') && !str_contains($outer, 'GROUP BY'));
t_assert('回傳欄位完整相容 finish_cards 與前端契約', str_contains($outer, 'top.click_count') && str_contains($outer, 'v.summary_short') && str_contains($outer, 'c.name AS category_name'));

echo "== 3. 實跑 SQL 等價比對（依 v_book_list 實際定義建立離線資料庫，涵蓋同分／未上架／多筆數／跨月／多作者與隱藏／下架） ==\n";
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$fakeNow = '2026-12-31 23:59:50';
$fakeTzOffsetSec = 8 * 3600; // 模擬資料庫時區 UTC+8（台北時間）
$pdo->sqliteCreateFunction('NOW', static function () use (&$fakeNow): string {
    return $fakeNow;
}, 0);
$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static function (?string $dt) use (&$fakeTzOffsetSec): int {
    if ($dt === null || $dt === '') {
        return 0;
    }
    $utcTs = strtotime($dt . ' UTC');
    return is_int($utcTs) ? ($utcTs - $fakeTzOffsetSec) : 0;
}, 1);
$pdo->sqliteCreateFunction('DATE_FORMAT', static function (?string $dt, ?string $fmt): ?string {
    if ($dt === null || $fmt === null) {
        return null;
    }
    $ym = substr($dt, 0, 7);
    return match ($fmt) {
        '%Y-%m' => $ym,
        '%Y-%m-01' => $ym . '-01',
        '%Y-%m-01 00:00:00' => $ym . '-01 00:00:00',
        default => $dt,
    };
}, 2);

// 依 2026-12-18_author_display_hidden.sql 與 005_book_clicks.sql 建立表與 v_book_list 檢視表（嚴格 1:1 於 books）
$pdo->exec(<<<'SQL'
CREATE TABLE categories (
    category_id INTEGER PRIMARY KEY,
    name TEXT NOT NULL
);
CREATE TABLE books (
    book_id INTEGER PRIMARY KEY,
    title TEXT NOT NULL,
    subtitle TEXT,
    original_title TEXT,
    author TEXT,
    translator TEXT,
    publisher TEXT,
    publish_date TEXT,
    isbn13 TEXT,
    cover_url TEXT,
    summary_short TEXT,
    summary TEXT,
    category_id INTEGER,
    source TEXT,
    is_published INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL
);
CREATE TABLE persons (
    person_id INTEGER PRIMARY KEY,
    name TEXT NOT NULL
);
CREATE TABLE book_persons (
    book_person_id INTEGER PRIMARY KEY,
    book_id INTEGER NOT NULL,
    person_id INTEGER NOT NULL,
    role TEXT NOT NULL,
    role_order INTEGER NOT NULL DEFAULT 0,
    display_hidden INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE publishers (
    publisher_id INTEGER PRIMARY KEY,
    name_zh TEXT NOT NULL,
    canonical_id INTEGER
);
CREATE TABLE editions (
    edition_id INTEGER PRIMARY KEY,
    book_id INTEGER NOT NULL,
    publisher_id INTEGER NOT NULL,
    publish_date TEXT
);
CREATE TABLE identifiers (
    identifier_id INTEGER PRIMARY KEY,
    edition_id INTEGER NOT NULL,
    id_type TEXT NOT NULL,
    id_value TEXT NOT NULL
);
CREATE TABLE media (
    media_id INTEGER PRIMARY KEY,
    edition_id INTEGER NOT NULL,
    media_type TEXT NOT NULL,
    url_or_path TEXT NOT NULL,
    is_primary INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE book_clicks (
    click_id INTEGER PRIMARY KEY AUTOINCREMENT,
    book_id INTEGER NOT NULL,
    clicked_at TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'list',
    q TEXT
);
CREATE VIEW v_book_list AS
SELECT
  b.book_id       AS book_id,
  b.title         AS title,
  b.subtitle      AS subtitle,
  b.original_title AS original_title,
  coalesce((select group_concat(name, '、') from (
              select p.name from book_persons bp join persons p on p.person_id = bp.person_id
              where bp.book_id = b.book_id and bp.role = 'author' and bp.display_hidden = 0
              order by bp.role_order)), b.author) AS author,
  coalesce((select group_concat(name, '、') from (
              select p.name from book_persons bp join persons p on p.person_id = bp.person_id
              where bp.book_id = b.book_id and bp.role = 'translator' and bp.display_hidden = 0
              order by bp.role_order)), b.translator) AS translator,
  coalesce((select cano.name_zh
            from editions e
            join publishers pub  on pub.publisher_id  = e.publisher_id
            join publishers cano on cano.publisher_id = coalesce(pub.canonical_id, pub.publisher_id)
            where e.book_id = b.book_id order by e.edition_id limit 1), b.publisher) AS publisher,
  coalesce((select e.publish_date from editions e
            where e.book_id = b.book_id and e.publish_date is not null
            order by e.publish_date desc limit 1), b.publish_date) AS publish_date,
  coalesce((select i.id_value from identifiers i join editions e on e.edition_id = i.edition_id
            where e.book_id = b.book_id and i.id_type = 'ISBN13'
            order by i.identifier_id limit 1), b.isbn13) AS isbn13,
  coalesce((select m.url_or_path from media m join editions e2 on e2.edition_id = m.edition_id
            where e2.book_id = b.book_id and m.media_type = 'cover'
            order by m.is_primary desc, m.media_id limit 1), b.cover_url) AS cover_url,
  b.summary_short AS summary_short,
  b.summary       AS summary,
  b.category_id   AS category_id,
  b.source        AS source,
  b.is_published  AS is_published,
  b.created_at    AS created_at
FROM books b;
SQL);

$pdo->exec("INSERT INTO categories VALUES (1, '神學'), (2, '靈修')");
$pdo->exec("INSERT INTO publishers VALUES (10, '校園書房', NULL), (11, '校園', 10)");
$pdo->exec("INSERT INTO persons VALUES (1, '作者甲'), (2, '作者乙'), (3, '隱藏重名')");
$pdo->exec(<<<'SQL'
INSERT INTO books (book_id, title, subtitle, author, translator, publisher, publish_date, cover_url, summary_short, summary, category_id, is_published, created_at) VALUES
  (101, '書101-多作者多版本', '副標A', '平面甲', NULL, '平面社', '2020-01-01', '/c1.jpg', '短1', '詳1', 1, 1, '2026-01-01 00:00:00'),
  (102, '書102-同分高ID',     NULL,    '作者102', NULL, '社B',    '2021-01-01', '/c2.jpg', '短2', '詳2', 2, 1, '2026-01-02 00:00:00'),
  (103, '書103-同分低ID',     NULL,    '作者103', NULL, '社C',    '2022-01-01', '/c3.jpg', '短3', '詳3', 1, 1, '2026-01-03 00:00:00'),
  (104, '書104-未上架高點擊', NULL,    '作者104', NULL, '社D',    '2023-01-01', '/c4.jpg', '短4', '詳4', 1, 0, '2026-01-04 00:00:00'),
  (105, '書105-無分類跨月書', NULL,    '作者105', NULL, '社E',    '2024-01-01', '/c5.jpg', '短5', '詳5', NULL, 1, '2026-01-05 00:00:00'),
  (106, '書106-僅上月點擊',   NULL,    '作者106', NULL, '社F',    '2024-05-01', '/c6.jpg', '短6', '詳6', 2, 1, '2026-01-06 00:00:00'),
  (107, '書107-本月低點擊',   NULL,    '作者107', NULL, '社G',    '2025-01-01', '/c7.jpg', '短7', '詳7', 1, 1, '2026-01-07 00:00:00');
-- 書101 有兩位可見作者＋一位隱藏作者、兩個版本（正規社名）、兩張封面，檢驗 v_book_list 仍為 1:1 不重列
INSERT INTO book_persons VALUES (1, 101, 1, 'author', 1, 0), (2, 101, 2, 'author', 2, 0), (3, 101, 3, 'author', 1, 1);
INSERT INTO editions VALUES (1, 101, 11, '2021-05-01'), (2, 101, 10, '2024-09-01');
INSERT INTO media VALUES (1, 1, 'cover', '/old.jpg', 0), (2, 2, 'cover', '/primary.jpg', 1);
SQL);

// 點擊測試資料：
// - 104（未上架）：2026-12 共 10 筆（必須排除、不得佔 LIMIT）
// - 101（已上架）：2026-12 共 4 筆（含 12-01 00:00:00 邊界）＋ 2026-11-30 23:59:59 1 筆（排除）
// - 103（已上架）：2026-12 共 3 筆（與 102 同分）
// - 102（已上架）：2026-12 共 3 筆（與 103 同分，103 > 102 應排前）
// - 105（已上架，無分類）：2026-12 共 2 筆，2027-01-01 00:00:00 3 筆（跨月後奪冠）
// - 106（已上架）：僅 2026-11 共 5 筆（2026-12 應不出現）
// - 107（已上架）：2026-12 共 1 筆，2027-01-01 00:00:01 1 筆
$clickStmt = $pdo->prepare('INSERT INTO book_clicks (book_id, clicked_at, source) VALUES (?, ?, ?)');
for ($i = 0; $i < 10; $i++) { $clickStmt->execute([104, '2026-12-15 10:00:00', 'list']); }
$clickStmt->execute([101, '2026-11-30 23:59:59', 'list']);
$clickStmt->execute([101, '2026-12-01 00:00:00', 'list']);
for ($i = 0; $i < 3; $i++) { $clickStmt->execute([101, '2026-12-20 12:00:00', 'home']); }
for ($i = 0; $i < 3; $i++) { $clickStmt->execute([102, '2026-12-10 08:00:00', 'list']); }
for ($i = 0; $i < 3; $i++) { $clickStmt->execute([103, '2026-12-11 09:00:00', 'list']); }
for ($i = 0; $i < 2; $i++) { $clickStmt->execute([105, '2026-12-31 23:59:59', 'detail']); }
for ($i = 0; $i < 3; $i++) { $clickStmt->execute([105, '2027-01-01 00:00:00', 'detail']); }
for ($i = 0; $i < 5; $i++) { $clickStmt->execute([106, '2026-11-29 18:00:00', 'list']); }
$clickStmt->execute([107, '2026-12-25 10:00:00', 'search']);
$clickStmt->execute([107, '2027-01-01 00:00:01', 'search']);

$oldSql = <<<'SQL'
SELECT v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
       v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id,
       c.name AS category_name, COUNT(k.click_id) AS click_count
FROM book_clicks k
JOIN v_book_list v ON v.book_id = k.book_id AND v.is_published = 1
LEFT JOIN categories c ON c.category_id = v.category_id
WHERE k.clicked_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
GROUP BY v.book_id, v.title, v.subtitle, v.author, v.translator, v.publisher,
         v.publish_date, v.cover_url, v.summary_short, v.summary, v.category_id, c.name
ORDER BY click_count DESC, v.book_id DESC
LIMIT :limit
SQL;

$runOld = static function (PDO $db, int $lim) use ($oldSql): array {
    $st = $db->prepare($oldSql);
    $st->bindValue(':limit', $lim, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
};

// 確認 v_book_list 嚴格 1:1 於 books
$booksCnt = (int) $pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();
$viewCnt = (int) $pdo->query('SELECT COUNT(*) FROM v_book_list')->fetchColumn();
t_assert('v_book_list 與 books 筆數嚴格 1:1（多作者／多版本／多封面皆不重複）', $booksCnt === 7 && $viewCnt === 7);

// 2026-12 比較：不同 limit（1, 2, 3, 6, 20）
// 註：2026-12 時未設上界（既有行為），105 在 2027-01 有 3 筆故 105=5、101=4、103=3、102=3、107=2；新舊兩版應逐欄完全一致
foreach ([1, 2, 3, 6, 20] as $lim) {
    $oldRows = $runOld($pdo, $lim);
    $newRows = popular_books_query($pdo, $lim);
    t_assert("2026-12 limit={$lim} 新舊查詢結果逐欄逐列完全相同", $oldRows === $newRows, json_encode(['old' => array_column($oldRows, 'book_id'), 'new' => array_column($newRows, 'book_id')]));
}
$dec6 = popular_books_query($pdo, 6);
t_assert(
    '2026-12 排序正確（排除未上架 104、排除僅上月 106；同分 103 排在 102 前）',
    array_map(fn($r) => (int) $r['book_id'], $dec6) === [105, 101, 103, 102, 107]
    && array_map(fn($r) => (int) $r['click_count'], $dec6) === [5, 4, 3, 3, 2]
);
$book101 = $dec6[1];
t_assert(
    '書101 經 v_book_list 正確呈現正規社名／主封面／隱藏作者排除',
    $book101['publisher'] === '校園書房' && $book101['cover_url'] === '/primary.jpg' && !str_contains((string) $book101['author'], '隱藏重名')
);

// 跨月切換到 2027-01-01 00:00:05
$fakeNow = '2027-01-01 00:00:05';
foreach ([1, 3, 6, 20] as $lim) {
    $oldJan = $runOld($pdo, $lim);
    $newJan = popular_books_query($pdo, $lim);
    t_assert("跨月 2027-01 limit={$lim} 新舊查詢結果逐欄逐列完全相同", $oldJan === $newJan);
}
$jan6 = popular_books_query($pdo, 6);
t_assert(
    '跨月 2027-01 僅計入 2027-01-01 00:00:00 起點擊（105=3、107=1，上月 101/102/103 歸零）',
    array_map(fn($r) => (int) $r['book_id'], $jan6) === [105, 107]
    && array_map(fn($r) => (int) $r['click_count'], $jan6) === [3, 1]
);

// 模擬書 105 下架：直查應立即排除 105
$pdo->exec('UPDATE books SET is_published = 0 WHERE book_id = 105');
$janAfterUnpub = popular_books_query($pdo, 6);
t_assert(
    '書籍下架（is_published=0）後直查立即自熱門榜移除且與舊版一致',
    $janAfterUnpub === $runOld($pdo, 6) && array_map(fn($r) => (int) $r['book_id'], $janAfterUnpub) === [107]
);

echo "== 4. DB 指紋隔離、私有快取目錄、無 POSIX 停用與安全開檔守衛 ==\n";
$fpProd = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books']);
$fpDev = popular_books_db_fingerprint(['host' => '127.0.0.1', 'port' => 3306, 'name' => 'books_dev']);
t_assert('不同庫名產生不同快取指紋（防同主機污染）', $fpProd !== $fpDev && strlen($fpProd) === 12);

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'books_popular_test_' . bin2hex(random_bytes(4));
$appCacheDir = $tmpRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache';
mkdir($appCacheDir, 0700, true);
@chmod($appCacheDir, 0700);

// 跨平台安全 stat 模擬器（Linux 上可直接用真實 POSIX；Windows 無 posix_geteuid，亦透過可注入 provider 完整覆蓋所有分支）
$myUid = function_exists('posix_geteuid') ? posix_geteuid() : 1000;
$safeOpts = [
    'uid_provider' => static fn(): int => $myUid,
    'lstat_fn' => static function (string $p) use ($myUid): array|false {
        $st = @lstat($p);
        if (!is_array($st)) {
            return false;
        }
        $type = is_link($p) ? 0120000 : (is_dir($p) ? 0040000 : 0100000);
        $perm = is_dir($p) ? 0700 : 0600;
        return ['dev' => $st['dev'], 'ino' => $st['ino'], 'uid' => $myUid, 'mode' => $type | $perm];
    },
    'fstat_fn' => static function ($fh, string $p) use ($myUid): array|false {
        $st = @fstat($fh);
        if (!is_array($st)) {
            return false;
        }
        return ['dev' => $st['dev'], 'ino' => $st['ino'], 'uid' => $myUid, 'mode' => 0100600];
    },
];

// 4-1 無 POSIX 時查不出擁有者 → 必須停用檔案快取（fail-closed）
$noPosixOpts = ['uid_provider' => static fn(): ?int => null];
t_assert('無 POSIX（uid=null）時 default_cache_dir 回空字串（停用檔案快取）', popular_books_default_cache_dir($tmpRoot, $noPosixOpts) === '');
t_assert('無 POSIX（uid=null）時 cache_path 不指定目錄回空字串', popular_books_cache_path(6, $fpProd, null, $noPosixOpts) === '');

$noPosixPath = popular_books_cache_path(6, $fpProd, $appCacheDir, $safeOpts);
t_assert('無 POSIX（uid=null）時 write_cache 拒絕寫檔', popular_books_write_cache($noPosixPath, [['book_id' => 1]], 1766966400, '2026-12', $noPosixOpts) === false && !file_exists($noPosixPath));
file_put_contents($noPosixPath, json_encode(['ym' => '2026-12', 'cached_at' => 1766966400, 'items' => [['book_id' => 999]]]));
t_assert('無 POSIX（uid=null）時 read_cache 拒絕讀取既有人造快取檔', popular_books_read_cache($noPosixPath, 1766966410, '2026-12', 300, $noPosixOpts) === null);
$noPosixCalls = 0;
$noPosixRes = popular_books_cached(6, static function (int $n) use (&$noPosixCalls): array {
    $noPosixCalls++;
    return [['book_id' => 500 + $noPosixCalls]];
}, ['cache_path' => $noPosixPath, 'now' => 1766966410, 'ym' => '2026-12', 'ttl' => 300] + $noPosixOpts);
t_assert('無 POSIX 時 popular_books_cached 忽略快取檔並直查 loader', $noPosixCalls === 1 && $noPosixRes[0]['book_id'] === 501);
@unlink($noPosixPath);

// 4-2 目錄安全選擇（storage/cache vs 私有 per-UID 子目錄 vs 建立失敗／搶建符號連結／無 chmod）
$libSrc = (string) file_get_contents(dirname(__DIR__) . '/app/lib/popular_books.php');
$dirFnSrc = preg_match('/^function popular_books_default_cache_dir\(.*?^}/ms', $libSrc, $dm) ? $dm[0] : '';
t_assert('popular_books_default_cache_dir 不對暫存目錄路徑執行事後 chmod', $dirFnSrc !== '' && !str_contains($dirFnSrc, 'chmod('));

t_assert('專案內安全 storage/cache 存在時優先採用', popular_books_default_cache_dir($tmpRoot, $safeOpts) === $appCacheDir);
$privTmpBase = $tmpRoot . DIRECTORY_SEPARATOR . 'priv_tmp';
mkdir($privTmpBase, 0700, true);
$chosenPriv = popular_books_default_cache_dir($tmpRoot . '_missing', $safeOpts + ['tmp_base' => $privTmpBase]);
t_assert('無 storage/cache 時獨占建立並採用專屬 per-UID 私有子目錄', $chosenPriv === $privTmpBase . DIRECTORY_SEPARATOR . 'books_popular_cache_' . $myUid && is_dir($chosenPriv));
$hijackedOpts = $safeOpts;
$hijackedOpts['lstat_fn'] = static fn(string $p): array => ['dev' => 1, 'ino' => 1, 'uid' => $myUid + 1, 'mode' => 0040700];
t_assert('若目錄屬其他 UID（搶先建目錄）則停用檔案快取回空字串', popular_books_default_cache_dir($tmpRoot . '_missing', $hijackedOpts + ['tmp_base' => $privTmpBase]) === '');

// 建立失敗（例如他帳號競態搶建）必須直接停用快取、不重用也不 chmod
$mkdirFailTmp = $tmpRoot . DIRECTORY_SEPARATOR . 'mkdir_fail_tmp';
mkdir($mkdirFailTmp, 0700, true);
$mkdirFailCalled = 0;
$mkdirFailRes = popular_books_default_cache_dir(
    $tmpRoot . '_missing',
    $safeOpts + [
        'tmp_base' => $mkdirFailTmp,
        'mkdir_fn' => static function (string $dir, int $mode) use (&$mkdirFailCalled): bool {
            $mkdirFailCalled++;
            return false;
        },
    ]
);
t_assert('mkdir 建立失敗時立即回空字串停用快取', $mkdirFailCalled === 1 && $mkdirFailRes === '');

// 預先存在同名一般檔（模擬被搶佔路徑）：不呼叫 mkdir、直接停用快取
$fileCollisionTmp = $tmpRoot . DIRECTORY_SEPARATOR . 'file_collision_tmp';
mkdir($fileCollisionTmp, 0700, true);
$collisionTarget = $fileCollisionTmp . DIRECTORY_SEPARATOR . 'books_popular_cache_' . $myUid;
file_put_contents($collisionTarget, 'occupied');
$collisionMkdirCalled = 0;
$collisionRes = popular_books_default_cache_dir(
    $tmpRoot . '_missing',
    $safeOpts + [
        'tmp_base' => $fileCollisionTmp,
        'mkdir_fn' => static function () use (&$collisionMkdirCalled): bool {
            $collisionMkdirCalled++;
            return true;
        },
    ]
);
t_assert('暫存路徑已被一般檔佔用時不呼叫 mkdir 並直接停用快取', $collisionMkdirCalled === 0 && $collisionRes === '' && file_get_contents($collisionTarget) === 'occupied');

// 模擬競態：mkdir 失敗瞬間路徑已被置換成符號連結，不得改動目標檔案權限
$raceLinkTmp = $tmpRoot . DIRECTORY_SEPARATOR . 'race_link_tmp';
mkdir($raceLinkTmp, 0700, true);
$victimFile = $raceLinkTmp . DIRECTORY_SEPARATOR . 'victim.txt';
file_put_contents($victimFile, 'keep-perms');
@chmod($victimFile, 0644);
$raceLinkPath = $raceLinkTmp . DIRECTORY_SEPARATOR . 'books_popular_cache_' . $myUid;
$raceLinkRes = popular_books_default_cache_dir(
    $tmpRoot . '_missing',
    $safeOpts + [
        'tmp_base' => $raceLinkTmp,
        'mkdir_fn' => static function (string $dir, int $mode) use ($victimFile): bool {
            @symlink($victimFile, $dir);
            return false; // 模擬競態下 mkdir 因 EEXIST 失敗
        },
    ]
);
t_assert(
    'mkdir 競態遭搶建符號連結時直接停用快取且不更動目標檔',
    $raceLinkRes === '' && (!function_exists('posix_geteuid') || (fileperms($victimFile) & 0777) === 0644)
);

$dirtyPath = popular_books_cache_path(999, '../evil/../../abc', $appCacheDir, $safeOpts);
t_assert('異常指紋與超界 limit 仍鎖在指定目錄內', dirname($dirtyPath) === $appCacheDir && str_ends_with($dirtyPath, '_20.json'));

echo "== 5. 伺服器端短檔快取命中／接近逾期／真實月底跨月＋時區不一致／下架＋快取串測／安全拒絕 ==\n";
$cachePath = popular_books_cache_path(6, $fpProd, $appCacheDir, $safeOpts);
$calls = 0;
$loader = static function (int $n) use (&$calls): array {
    $calls++;
    return [['book_id' => 100 + $calls, 'limit_seen' => $n, 'click_count' => 42]];
};

// 5-0 月中 TTL 邊界（2026-12-15 12:00:00 UTC，確保 +299s 與 +300s 皆仍在同月 2026-12）
$t0 = 1765800000; // 2026-12-15 12:00:00 UTC
$r1 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('首次 miss 呼叫 loader 並寫入快取', $calls === 1 && $r1[0]['book_id'] === 101 && popular_books_is_owned_by_self($cachePath, $safeOpts));

$r2 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 299, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('接近逾期（299s，同月）仍命中伺服器快取不重查 DB', $calls === 1 && $r2 === $r1);

$r3 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 300, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('滿 TTL（300s，同月）自動重查並刷新（無瀏覽器快取可再延 300s）', $calls === 2 && $r3[0]['book_id'] === 102);

file_put_contents($cachePath, '{broken json');
$r5 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 320, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('壞 JSON 快取靜默降級重查 DB 並覆寫修復', $calls === 3 && $r5[0]['book_id'] === 103);

$r6 = popular_books_cached(6, $loader, ['cache_path' => $cachePath, 'now' => $t0 + 325, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('修復後再次命中快取', $calls === 3 && $r6[0]['book_id'] === 103);

// 5-0b 真實月底跨月＋PHP／DB 時區不一致測試（全程以 popular_books_db_clock($pdo) 單一時鐘驅動快取與 SQL，不手塞 ym）
$pdo->exec('UPDATE books SET is_published = 1 WHERE book_id = 105'); // 還原書 105 以利跨月與下架串測
$origPhpTz = date_default_timezone_get();
date_default_timezone_set('UTC'); // 刻意將 PHP 設為 UTC，與模擬 DB（UTC+8）差 8 小時
$rolloverPath = popular_books_cache_path(6, $fpDev, $appCacheDir, $safeOpts);
@unlink($rolloverPath);
$dbQueryCount = 0;
$runPopularWithDbClock = static function () use ($pdo, $rolloverPath, $safeOpts, &$dbQueryCount): array {
    $clk = popular_books_db_clock($pdo);
    return popular_books_cached(
        6,
        static function (int $n) use ($pdo, $clk, &$dbQueryCount): array {
            $dbQueryCount++;
            return popular_books_query($pdo, $n, $clk['month_start']);
        },
        ['cache_path' => $rolloverPath, 'now' => $clk['now'], 'ym' => $clk['ym'], 'ttl' => 300] + $safeOpts
    );
};

// (a) DB 2026-12-31 23:59:50 (UTC+8) = 2026-12-31 15:59:50 UTC：首查寫入 2026-12 榜
$fakeNow = '2026-12-31 23:59:50';
$clkBefore = popular_books_db_clock($pdo);
$decCached = $runPopularWithDbClock();
t_assert(
    '月底前 10 秒（DB 2026-12-31 23:59:50）快取寫入 12 月榜',
    $dbQueryCount === 1 && $clkBefore['ym'] === '2026-12' && array_map(fn($r) => (int) $r['book_id'], $decCached) === [105, 101, 103, 102, 107]
);

// (b) DB 2026-12-31 23:59:59 (+9s，尚未跨月)：應命中 12 月快取，不重查 DB
$fakeNow = '2026-12-31 23:59:59';
$decHit = $runPopularWithDbClock();
t_assert('月底最後 1 秒（+9s 未跨月）命中伺服器快取不重查 DB', $dbQueryCount === 1 && $decHit === $decCached);

// (c) DB 2027-01-01 00:00:00 (+10s，DB 已跨月，但 PHP 對應時間為 2026-12-31 16:00:00 UTC 仍是 12 月！)
$fakeNow = '2027-01-01 00:00:00';
$clkCross = popular_books_db_clock($pdo);
$phpYmAtCross = date('Y-m', $clkCross['now']); // UTC 下仍是 2026-12
$janCross = $runPopularWithDbClock();
t_assert(
    '真正月底跨月且 PHP(UTC=2026-12)與 DB(UTC+8=2027-01) 時區不同時，單一 DB 時鐘使快取立即失效並回傳 1 月榜',
    $phpYmAtCross === '2026-12'
    && $clkCross['ym'] === '2027-01'
    && $dbQueryCount === 2
    && array_map(fn($r) => (int) $r['book_id'], $janCross) === [105, 107]
    && array_map(fn($r) => (int) $r['click_count'], $janCross) === [3, 1]
);

// (d) 下架與真實快取 TTL 串測：跨月後書 105 下架 → TTL 內暫留快取 → 滿 300 秒自動重查移除
$pdo->exec('UPDATE books SET is_published = 0 WHERE book_id = 105');
$fakeNow = '2027-01-01 00:01:40'; // +100s（TTL 300s 內）
$stillCached = $runPopularWithDbClock();
t_assert('書籍下架後在 TTL（300 秒）內暫由伺服器快取回傳（最多延遲 5 分鐘）', $dbQueryCount === 2 && array_map(fn($r) => (int) $r['book_id'], $stillCached) === [105, 107]);
$fakeNow = '2027-01-01 00:05:00'; // +300s（滿 TTL）
$afterTtl = $runPopularWithDbClock();
t_assert('滿 300 秒 TTL 後自動重查 DB，下架書 105 自熱門榜移除', $dbQueryCount === 3 && array_map(fn($r) => (int) $r['book_id'], $afterTtl) === [107]);
date_default_timezone_set($origPhpTz);
@unlink($rolloverPath);

// 5-1 其他 UID、寬鬆權限、符號連結、inode 競態、寫入失敗測試
$otherUidOpts = $safeOpts;
$otherUidOpts['fstat_fn'] = static fn($fh, string $p): array => ['dev' => 1, 'ino' => 10, 'uid' => $myUid + 99, 'mode' => 0100600];
$otherUidOpts['lstat_fn'] = static fn(string $p): array => is_dir($p)
    ? ['dev' => 1, 'ino' => 1, 'uid' => $myUid, 'mode' => 0040700]
    : ['dev' => 1, 'ino' => 10, 'uid' => $myUid + 99, 'mode' => 0100600];
t_assert('其他 UID 預建之快取檔：read_cache 拒絕讀取', popular_books_read_cache($cachePath, $t0 + 326, '2027-01', 300, $otherUidOpts) === null);
t_assert('其他 UID 預建之快取檔：write_cache 拒絕覆寫', popular_books_write_cache($cachePath, [['book_id' => 888]], $t0 + 326, '2027-01', $otherUidOpts) === false);

$worldWriteOpts = $safeOpts;
$worldWriteOpts['fstat_fn'] = static fn($fh, string $p): array => ['dev' => 1, 'ino' => 10, 'uid' => $myUid, 'mode' => 0100666];
$worldWriteOpts['lstat_fn'] = static fn(string $p): array => ['dev' => 1, 'ino' => 10, 'uid' => $myUid, 'mode' => 0100666];
t_assert('群組／其他人可寫之快取檔（0666）：read_cache 拒絕讀取', popular_books_read_cache($cachePath, $t0 + 326, '2027-01', 300, $worldWriteOpts) === null);

$raceOpts = $safeOpts;
$raceOpts['fstat_fn'] = static fn($fh, string $p): array => ['dev' => 1, 'ino' => 10, 'uid' => $myUid, 'mode' => 0100600];
$raceOpts['lstat_fn'] = static fn(string $p): array => ['dev' => 1, 'ino' => 99, 'uid' => $myUid, 'mode' => 0100600];
t_assert('開檔後路徑被置換（fstat/lstat inode 不符）：read_cache 拒絕讀取', popular_books_read_cache($cachePath, $t0 + 326, '2027-01', 300, $raceOpts) === null);

$symlinkOpts = $safeOpts;
$symlinkOpts['lstat_fn'] = static fn(string $p): array => ['dev' => 1, 'ino' => 10, 'uid' => $myUid, 'mode' => 0120777];
t_assert('符號連結路徑（lstat S_IFLNK）：read_cache 與 write_cache 均拒絕', popular_books_read_cache($cachePath, $t0 + 326, '2027-01', 300, $symlinkOpts) === null && popular_books_write_cache($cachePath, [['book_id' => 1]], $t0 + 326, '2027-01', $symlinkOpts) === false);

// 寫入失敗（不存在之目錄）：靜默退回直查 loader，不影響回傳結果
$badDirPath = $tmpRoot . DIRECTORY_SEPARATOR . 'nonexistent_dir' . DIRECTORY_SEPARATOR . 'books_popular_test_6.json';
t_assert('目標目錄不存在時 write_cache 回 false', popular_books_write_cache($badDirPath, [['book_id' => 1]], $t0 + 330, '2026-12', $safeOpts) === false);
$rFailWrite = popular_books_cached(6, $loader, ['cache_path' => $badDirPath, 'now' => $t0 + 330, 'ym' => '2026-12', 'ttl' => 300] + $safeOpts);
t_assert('寫入快取失敗時 popular_books_cached 仍正常回傳 loader 結果', $calls === 4 && $rFailWrite[0]['book_id'] === 104);

// Linux POSIX 真實檔案檢查（若本機具備 posix_geteuid 則不帶 mock 直接驗真實 lstat/fstat/symlink 與目錄搶建）
if (function_exists('posix_geteuid')) {
    $realPath = popular_books_cache_path(6, $fpDev, $appCacheDir);
    $realCalls = 0;
    $realLoader = static function (int $n) use (&$realCalls): array {
        $realCalls++;
        return [['book_id' => 700 + $realCalls]];
    };
    $rr1 = popular_books_cached(6, $realLoader, ['cache_path' => $realPath, 'now' => $t0, 'ym' => '2026-12', 'ttl' => 300]);
    $rr2 = popular_books_cached(6, $realLoader, ['cache_path' => $realPath, 'now' => $t0 + 10, 'ym' => '2026-12', 'ttl' => 300]);
    t_assert('Linux POSIX 真實權限與 fstat/lstat 命中快取', $realCalls === 1 && $rr1 === $rr2 && (fileperms($realPath) & 0777) === 0600);
    $symPath = $appCacheDir . DIRECTORY_SEPARATOR . 'sym_popular_6.json';
    @symlink($realPath, $symPath);
    t_assert('Linux 真實符號連結：read/write 均拒絕', is_link($symPath) && popular_books_read_cache($symPath, $t0 + 10, '2026-12', 300) === null && popular_books_write_cache($symPath, [['book_id' => 1]], $t0 + 10, '2026-12') === false);
    @unlink($symPath);
    @unlink($realPath);

    // Linux 真實符號連結預先佔據 books_popular_cache_<uid>：不觸發 chmod、目標檔權限不變、停用快取
    $realSymTmp = $tmpRoot . DIRECTORY_SEPARATOR . 'real_sym_dir_tmp';
    mkdir($realSymTmp, 0700, true);
    $realVictim = $realSymTmp . DIRECTORY_SEPARATOR . 'victim_0644.txt';
    file_put_contents($realVictim, 'untouched');
    chmod($realVictim, 0644);
    $realHijackLink = $realSymTmp . DIRECTORY_SEPARATOR . 'books_popular_cache_' . posix_geteuid();
    symlink($realVictim, $realHijackLink);
    $realSymDirRes = popular_books_default_cache_dir($tmpRoot . '_missing', ['tmp_base' => $realSymTmp]);
    t_assert(
        'Linux 真實符號連結搶建暫存目錄名：回空字串且目標檔權限維持 0644',
        $realSymDirRes === '' && (fileperms($realVictim) & 0777) === 0644
    );
    @unlink($realHijackLink);
    @unlink($realVictim);
    @rmdir($realSymTmp);
}

t_assert('不存在的路徑擁有者檢查回 false', popular_books_is_owned_by_self($cachePath . '.missing', $safeOpts) === false);

echo "== 6. public/api/index.php 接線與快取標頭守衛 ==\n";
$apiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/index.php');
$popularFn = preg_match('/^function get_books_popular\(.*?^}/ms', $apiSrc, $pm) ? $pm[0] : '';
t_assert('api/index.php 載入 app/lib/popular_books.php', str_contains($apiSrc, "/app/lib/popular_books.php'"));
t_assert('get_books_popular 呼叫 popular_books_db_clock、popular_books_cached 與 popular_books_query', str_contains($popularFn, 'popular_books_db_clock(') && str_contains($popularFn, 'popular_books_cached(') && str_contains($popularFn, 'popular_books_query('));
t_assert('get_books_popular 將 DB 時鐘傳入快取與查詢（不混用 PHP date()）', str_contains($popularFn, "\$clock['ym']") && str_contains($popularFn, "\$clock['now']") && str_contains($popularFn, "\$clock['month_start']"));
t_assert('get_books_popular 移除瀏覽器快取、僅保留伺服器端快取（輸出 Cache-Control: no-store）', str_contains($popularFn, "header('Cache-Control: no-store');") && !str_contains($popularFn, 'max-age'));
t_assert('api/index.php 不再有舊版 book_clicks 直接 JOIN v_book_list', !preg_match('/FROM\s+book_clicks\s+k\s+JOIN\s+v_book_list/i', $apiSrc));

// 清理本測試建立之暫存目錄
foreach ([$appCacheDir, $chosenPriv, $privTmpBase, $mkdirFailTmp, $fileCollisionTmp, $raceLinkTmp] as $d) {
    if ($d !== '' && is_dir($d)) {
        foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($d);
    }
}
@rmdir($tmpRoot . DIRECTORY_SEPARATOR . 'storage');
@rmdir($tmpRoot);

echo "\n結果：PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
