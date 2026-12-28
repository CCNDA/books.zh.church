<?php
declare(strict_types=1);

/**
 * 書目網 M3-1 各地讀書心得與影片單元測試（SQLite :memory:，不碰正式庫；Asana 1221671980210643）。
 * 執行：php tools/test_external_reviews.php
 */

require_once dirname(__DIR__) . '/app/lib/external_reviews.php';

$pass = 0;
$fail = 0;

function check(bool $cond, string $name): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$name}\n");
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('
    CREATE TABLE books (
        book_id INTEGER PRIMARY KEY,
        title TEXT NOT NULL,
        is_published INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE book_external_reviews (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        book_id INTEGER NOT NULL,
        type TEXT NOT NULL,
        title TEXT NOT NULL,
        source_name TEXT NOT NULL,
        url TEXT NOT NULL,
        url_hash TEXT NOT NULL UNIQUE,
        video_id TEXT NULL,
        summary TEXT NULL,
        submitted_by TEXT NULL,
        status TEXT NOT NULL DEFAULT "pending",
        reviewed_by TEXT NULL,
        reviewed_at TEXT NULL,
        reject_reason TEXT NULL,
        created_at TEXT NOT NULL,
        approved_at TEXT NULL,
        FOREIGN KEY (book_id) REFERENCES books(book_id)
    );
');

$pdo->exec("INSERT INTO books (book_id, title, is_published) VALUES
    (101, '認識神', 1),
    (102, '標竿人生', 1),
    (103, '已下架商品', 0),
    (201, '主檔書', 1),
    (202, '副檔書', 1)");

// ── 1. YouTube URL 解析與官方安全嵌入白名單（正向）────────────────────
check(ext_review_parse_youtube_id('https://www.youtube.com/watch?v=dQw4w9WgXcQ') === 'dQw4w9WgXcQ', 'YT standard watch URL');
check(ext_review_parse_youtube_id('http://youtube.com/watch?v=abc_DEF-012&t=42s&list=PL123') === 'abc_DEF-012', 'YT watch URL with extra query params');
check(ext_review_parse_youtube_id('https://m.youtube.com/watch?v=0123456789_') === '0123456789_', 'YT mobile watch URL');
check(ext_review_parse_youtube_id('https://youtu.be/dQw4w9WgXcQ?si=abcdef123') === 'dQw4w9WgXcQ', 'YT youtu.be short URL');
check(ext_review_parse_youtube_id('https://www.youtube.com/shorts/AbCdEfGhIjK') === 'AbCdEfGhIjK', 'YT shorts URL');
check(ext_review_parse_youtube_id('https://www.youtube.com/shorts/AbCdEfGhIjK/?feature=share') === 'AbCdEfGhIjK', 'YT shorts URL with trailing slash & query');
check(ext_review_parse_youtube_id('https://www.youtube.com/live/ZyXwVuTsRqP?feature=shared') === 'ZyXwVuTsRqP', 'YT live URL');
check(ext_review_parse_youtube_id('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ') === 'dQw4w9WgXcQ', 'YT nocookie embed URL');
check(ext_review_embed_url('dQw4w9WgXcQ') === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'embed URL uses youtube-nocookie.com');

// ── 2. YouTube URL 陰性對照（非法 ID、XSS、偽造網域、非 YT 平台）────────
check(ext_review_parse_youtube_id('https://youtu.be/1234567890') === null, 'reject 10-char YT ID');
check(ext_review_parse_youtube_id('https://youtu.be/123456789012') === null, 'reject 12-char YT ID');
check(ext_review_parse_youtube_id('https://www.youtube.com/watch?v=abc<script>') === null, 'reject XSS in YT watch query');
check(ext_review_parse_youtube_id('https://youtu.be/dQw4w9WgXcQ"onload=1') === null, 'reject quote XSS in youtu.be path');
check(ext_review_parse_youtube_id('https://www.youtube.com/watch?v[]=dQw4w9WgXcQ') === null, 'reject array v[] query param');
check(ext_review_parse_youtube_id('https://evil-youtube.com/watch?v=dQw4w9WgXcQ') === null, 'reject lookalike evil-youtube.com');
check(ext_review_parse_youtube_id('https://youtube.com.evil.com/watch?v=dQw4w9WgXcQ') === null, 'reject subdomain spoof youtube.com.evil.com');
check(ext_review_parse_youtube_id('https://youtube.com@evil.com/watch?v=dQw4w9WgXcQ') === null, 'reject userinfo spoof youtube.com@evil.com');
check(ext_review_parse_youtube_id('https://vimeo.com/123456789') === null, 'reject non-YouTube Vimeo video');
check(ext_review_parse_youtube_id('https://www.bilibili.com/video/BV1xx411c7mD') === null, 'reject non-YouTube Bilibili video');
check(ext_review_parse_youtube_id('javascript:alert(1)//youtube.com/watch?v=dQw4w9WgXcQ') === null, 'reject javascript: scheme on video');
check(ext_review_parse_youtube_id('//www.youtube.com/watch?v=dQw4w9WgXcQ') === null, 'reject protocol-relative YT URL');
check(ext_review_parse_youtube_id('https://www.youtube.com/channel/UC1234567890123456789012') === null, 'reject YT channel URL without video ID');
check(ext_review_embed_url('dQw4w9WgXcQ"><script>alert(1)</script>') === null, 'embed_url blocks XSS payload directly');
check(ext_review_embed_url('../dQw4w9Wg') === null, 'embed_url blocks path traversal');

// ── 3. 文章 URL 驗證與內網／私有 IP／危險協定阻斷 ────────────────────────
$artOk = ext_review_validate_url('article', 'https://BookClub.TaiwanBible.com:443/2026/05/post.html#sec1');
check($artOk['ok'] && $artOk['url'] === 'https://bookclub.taiwanbible.com/2026/05/post.html' && $artOk['video_id'] === null, 'article URL canonicalized (lowercase host, strip :443 & fragment)');

// 小鹿 12/27 初審要求：非根路徑尾斜線保留原樣，/story/ 與 /story 各自保留路徑與不同 hash
$artSlash = ext_review_validate_url('article', 'https://example.com/story/#sec');
$artNoSlash = ext_review_validate_url('article', 'https://example.com/story#sec');
check($artSlash['ok'] && $artSlash['url'] === 'https://example.com/story/', 'article URL preserves meaningful trailing slash on path');
check($artNoSlash['ok'] && $artNoSlash['url'] === 'https://example.com/story', 'article URL without trailing slash kept as-is');
check($artSlash['url_hash'] !== $artNoSlash['url_hash'], '/story/ and /story produce distinct url_hash');
$artRoot1 = ext_review_validate_url('article', 'https://example.com/');
$artRoot2 = ext_review_validate_url('article', 'https://example.com');
check($artRoot1['ok'] && $artRoot2['ok'] && $artRoot1['url_hash'] === $artRoot2['url_hash'], 'origin root / and empty path normalize consistently');

$blockedArticleUrls = [
    'javascript:alert(1)',
    'JAVASCRIPT:alert(document.cookie)',
    'data:text/html,<script>alert(1)</script>',
    'file:///etc/passwd',
    'ftp://example.org/review.txt',
    '//example.org/protocol-relative',
    'https://user:pass@example.org/review',
    'http://localhost/admin',
    'http://sub.localhost/test',
    'http://printer.local/status',
    'http://metadata.google.internal/computeMetadata/v1/',
    'http://intranet/doc',
    'http://127.0.0.1/secret',
    'http://10.0.0.5/internal',
    'http://172.16.0.1/internal',
    'http://192.168.1.10/router',
    'http://169.254.169.254/latest/meta-data/',
    'http://100.64.0.1/cgnat',
    'http://0.0.0.0/',
    'http://[::1]/loopback',
    'http://[fc00::1]/ula',
    'http://[fe80::1]/linklocal',
    'http://[::ffff:127.0.0.1]/mapped-loopback',
    'http://[::ffff:169.254.169.254]/mapped-meta',
    'http://2130706433/',
    'http://0x7f000001/',
    'http://0177.0.0.1/',
    'http://127.1/',
];
foreach ($blockedArticleUrls as $badUrl) {
    $res = ext_review_validate_url('article', $badUrl);
    check(!$res['ok'], "block unsafe/private article URL: {$badUrl}");
}

// ── 4. 欄位長度與基本驗證 ───────────────────────────────────────────────
$rBadType = ext_review_create($pdo, 101, [
    'type' => 'podcast', 'title' => '節目', 'source_name' => '讀書會', 'url' => 'https://example.org/ep1',
]);
check(!$rBadType['ok'] && $rBadType['status'] === 400 && $rBadType['code'] === 'bad_type', 'reject invalid type');

$rTitleLong = ext_review_create($pdo, 101, [
    'type' => 'article', 'title' => str_repeat('書', 201), 'source_name' => '網協', 'url' => 'https://example.org/t1',
]);
check(!$rTitleLong['ok'] && $rTitleLong['code'] === 'title_too_long', 'reject title > 200 chars');

$rSrcLong = ext_review_create($pdo, 101, [
    'type' => 'article', 'title' => '好書分享', 'source_name' => str_repeat('源', 101), 'url' => 'https://example.org/s1',
]);
check(!$rSrcLong['ok'] && $rSrcLong['code'] === 'source_name_too_long', 'reject source_name > 100 chars');

$rSumLong = ext_review_create($pdo, 101, [
    'type' => 'article', 'title' => '好書分享', 'source_name' => '網協讀書會',
    'url' => 'https://example.org/sum1', 'summary' => str_repeat('心', 101),
]);
check(!$rSumLong['ok'] && $rSumLong['code'] === 'summary_too_long', 'reject summary > 100 chars');

$rUnpubBook = ext_review_create($pdo, 103, [
    'type' => 'article', 'title' => '下架書心得', 'source_name' => '部落格', 'url' => 'https://example.org/unpub',
]);
check(!$rUnpubBook['ok'] && $rUnpubBook['status'] === 404 && $rUnpubBook['code'] === 'book_not_found', 'reject unpublished book 404');

$rNoBook = ext_review_create($pdo, 99999, [
    'type' => 'article', 'title' => '無此書', 'source_name' => '部落格', 'url' => 'https://example.org/nobook',
]);
check(!$rNoBook['ok'] && $rNoBook['status'] === 404, 'reject nonexistent book 404');

$rNonYtVideo = ext_review_create($pdo, 101, [
    'type' => 'video', 'title' => '非 YT 影片', 'source_name' => 'Vimeo', 'url' => 'https://vimeo.com/123456789',
]);
check(!$rNonYtVideo['ok'] && $rNonYtVideo['status'] === 400 && $rNonYtVideo['code'] === 'invalid_youtube_url', 'create rejects non-YouTube video URL');

// ── 5. 建立待審、重複提報阻擋、前台不可見 ───────────────────────────────
$t1 = 1798272000; // 2026-12-26 16:00:00+08
$cArt = ext_review_create($pdo, 101, [
    'type'         => 'article',
    'title'        => str_repeat('讀', 200), // 邊界：剛好 200 字應通過
    'source_name'  => '網協讀書會 Blogger',
    'url'          => 'https://bookclub.taiwanbible.com/2026/12/knowing-god.html',
    'summary'      => str_repeat('簡', 100), // 邊界：剛好 100 字應通過
    'submitted_by' => 'member:42',
    'status'       => 'approved', // 惡意帶入 status 必須被忽略，強制 pending
], $t1);
check($cArt['ok'] && $cArt['status'] === 201 && $cArt['data']['status'] === 'pending' && $cArt['data']['approved_at'] === null,
    'create article succeeds at exact length boundary & forces pending');

// 同文章 URL 變體（大寫網域＋預設埠＋fragment，同路徑）應被視為重複 409
$cArtDup = ext_review_create($pdo, 102, [
    'type'        => 'article',
    'title'       => '不同書重複連結',
    'source_name' => '其他來源',
    'url'         => 'https://BOOKCLUB.taiwanbible.com:443/2026/12/knowing-god.html#top',
], $t1 + 10);
check(!$cArtDup['ok'] && $cArtDup['status'] === 409 && $cArtDup['code'] === 'duplicate_url', 'duplicate article URL variant returns 409');

// 建立 YouTube 影片提報（留空 summary，待後台補寫）
$cVid = ext_review_create($pdo, 101, [
    'type'         => 'video',
    'title'        => '《認識神》導讀分享',
    'source_name'  => '讀書會 Online',
    'url'          => 'https://youtu.be/dQw4w9WgXcQ?si=sharetoken',
    'summary'      => '',
    'submitted_by' => 'guest:王弟兄',
], $t1 + 20);
check(
    $cVid['ok']
    && $cVid['data']['video_id'] === 'dQw4w9WgXcQ'
    && $cVid['data']['url'] === 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'
    && $cVid['data']['embed_url'] === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'
    && $cVid['data']['summary'] === null,
    'create YouTube video canonicalizes URL & builds nocookie embed URL'
);

// 同一支 YouTube 影片改用 shorts 或 watch 形式重提 → 必須被 409 擋下
$cVidDup = ext_review_create($pdo, 101, [
    'type'        => 'video',
    'title'       => '同影片改 shorts 重提',
    'source_name' => '讀書會 Online',
    'url'         => 'https://www.youtube.com/shorts/dQw4w9WgXcQ',
], $t1 + 30);
check(!$cVidDup['ok'] && $cVidDup['status'] === 409 && $cVidDup['code'] === 'duplicate_url', 'duplicate YouTube video via different URL format returns 409');

// 尚在 pending，前台查詢必須看不到
$pubBefore = ext_review_list_approved_for_book($pdo, 101);
check($pubBefore !== null && $pubBefore['total'] === 0 && $pubBefore['items'] === [], 'pending items hidden from public list');
check(ext_review_list_approved_for_book($pdo, 103) === null, 'unpublished book public list returns null');
check(ext_review_pending_count($pdo) === 2, 'pending count is 2 before review');

// ── 6. 審核狀態機：核准（含補寫簡介）、退回（必填原因）、不可重審 ─────────
$artId = (int) $cArt['data']['id'];
$vidId = (int) $cVid['data']['id'];

// 核准時補寫超長簡介 → 400 且狀態維持 pending
$apBadSum = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', ['summary' => str_repeat('長', 101)], $t1 + 50);
check(!$apBadSum['ok'] && $apBadSum['status'] === 400 && $apBadSum['code'] === 'summary_too_long', 'approve rejects summary > 100 chars');
check(ext_review_get($pdo, $vidId)['status'] === 'pending', 'failed approve leaves status pending');

// 核准影片並由小秘補寫 100 字內簡介
$apVid = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', [
    'summary' => '本集讀書會導讀巴刻經典《認識神》，整理全書核心觀點與實踐反思。',
], $t1 + 60);
check(
    $apVid['ok']
    && $apVid['data']['status'] === 'approved'
    && $apVid['data']['reviewed_by'] === 'mira@ccnda.org'
    && $apVid['data']['reviewed_at'] !== null
    && $apVid['data']['approved_at'] === $apVid['data']['reviewed_at']
    && $apVid['data']['reject_reason'] === null
    && str_contains((string) $apVid['data']['summary'], '巴刻經典'),
    'approve video transitions to approved with summary & audit fields'
);

// 已核准不可重複核准，也不可改判退回
$apAgain = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', null, $t1 + 70);
check(!$apAgain['ok'] && $apAgain['status'] === 409 && $apAgain['code'] === 'already_reviewed', 'cannot re-approve approved item');
$rejApproved = ext_review_reject($pdo, $vidId, 'mira@ccnda.org', '反悔', $t1 + 75);
check(!$rejApproved['ok'] && $rejApproved['status'] === 409 && $rejApproved['code'] === 'already_reviewed', 'cannot reject already approved item');

// 退回未填原因或僅空白 → 400
$rejEmpty = ext_review_reject($pdo, $artId, 'mira@ccnda.org', '   ', $t1 + 80);
check(!$rejEmpty['ok'] && $rejEmpty['status'] === 400 && $rejEmpty['code'] === 'reject_reason_required', 'reject requires non-empty reason');
$rejLong = ext_review_reject($pdo, $artId, 'mira@ccnda.org', str_repeat('因', 256), $t1 + 85);
check(!$rejLong['ok'] && $rejLong['status'] === 400 && $rejLong['code'] === 'reject_reason_too_long', 'reject blocks reason > 255 chars');

// 正常退回文章
$rejOk = ext_review_reject($pdo, $artId, 'mira@ccnda.org', '連結內容與本書無關', $t1 + 90);
check(
    $rejOk['ok']
    && $rejOk['data']['status'] === 'rejected'
    && $rejOk['data']['reviewed_by'] === 'mira@ccnda.org'
    && $rejOk['data']['reviewed_at'] !== null
    && $rejOk['data']['approved_at'] === null
    && $rejOk['data']['reject_reason'] === '連結內容與本書無關',
    'reject transitions to rejected with reason & null approved_at'
);

// 已退回不可再核准，也不可重複退回
$apRejected = ext_review_approve($pdo, $artId, 'mira@ccnda.org', null, $t1 + 95);
check(!$apRejected['ok'] && $apRejected['status'] === 409 && $apRejected['code'] === 'already_reviewed', 'cannot approve already rejected item');
$rejAgain = ext_review_reject($pdo, $artId, 'mira@ccnda.org', '再退一次', $t1 + 100);
check(!$rejAgain['ok'] && $rejAgain['status'] === 409 && $rejAgain['code'] === 'already_reviewed', 'cannot re-reject rejected item');

// 不存在的 ID 審核 → 404
check(ext_review_approve($pdo, 999999, 'mira@ccnda.org')['status'] === 404, 'approve nonexistent returns 404');
check(ext_review_reject($pdo, 999999, 'mira@ccnda.org', '找不到')['status'] === 404, 'reject nonexistent returns 404');

// ── 7. 前台清單與後台管理清單驗證 ───────────────────────────────────────
$pubAfter = ext_review_list_approved_for_book($pdo, 101);
check($pubAfter !== null && $pubAfter['total'] === 1 && count($pubAfter['items']) === 1 && $pubAfter['items'][0]['id'] === $vidId,
    'public list shows only approved item');
$pubItem = $pubAfter['items'][0];
check(
    !array_key_exists('reviewed_by', $pubItem)
    && !array_key_exists('submitted_by', $pubItem)
    && !array_key_exists('reject_reason', $pubItem)
    && $pubItem['embed_url'] === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
    'public list omits internal reviewer/submitter fields and exposes safe embed_url'
);

// 再加一筆待審，檢查後台統計與篩選
$cArt2 = ext_review_create($pdo, 102, [
    'type'        => 'article',
    'title'       => '《標竿人生》四十天靈修心得',
    'source_name' => '網協讀書會',
    'url'         => 'https://bookclub.taiwanbible.com/2026/12/purpose-driven.html',
    'summary'     => '整理四十天閱讀重點與小組討論提問。',
], $t1 + 110);
check($cArt2['ok'], 'create second article succeeds');

$admPending = ext_review_list_admin($pdo, 'pending');
check(
    $admPending['total'] === 1
    && $admPending['counts']['pending'] === 1
    && $admPending['counts']['approved'] === 1
    && $admPending['counts']['rejected'] === 1
    && $admPending['items'][0]['book_title'] === '標竿人生',
    'admin list returns accurate status counts and joined book_title'
);
$admVidOnly = ext_review_list_admin($pdo, 'all', 1, 20, 'video');
check($admVidOnly['total'] === 1 && $admVidOnly['items'][0]['type'] === 'video', 'admin list filters by type=video');
check(ext_review_pending_count($pdo) === 1, 'pending count updated to 1');

// ── 8. 重複書合併搬移與外鍵保護 ─────────────────────────────────────────
$cDupBook = ext_review_create($pdo, 202, [
    'type'        => 'article',
    'title'       => '副檔書讀書筆記',
    'source_name' => '教會部落格',
    'url'         => 'https://example.org/dup-book-note',
], $t1 + 120);
check($cDupBook['ok'], 'create item on dup book 202');
$moved = ext_review_merge_book($pdo, 201, 202);
check($moved === 1, 'ext_review_merge_book moves 1 item from 202 to 201');
$pdo->exec('DELETE FROM books WHERE book_id = 202'); // FK ON：若未搬移乾淨這裡會拋錯
check(ext_review_get($pdo, (int) $cDupBook['data']['id'])['book_id'] === 201, 'merged item now belongs to primary book 201 and dup book deleted cleanly');

// ext_review_table_exists() 正反測試＋merge_duplicate_books.php 接線檢查（刪副檔前搬移、表未建略過）
check(ext_review_table_exists($pdo) === true, 'ext_review_table_exists returns true when table exists');
$emptyPdo = new PDO('sqlite::memory:');
check(ext_review_table_exists($emptyPdo) === false, 'ext_review_table_exists returns false when table not yet migrated');
$mergeSrc = (string) file_get_contents(dirname(__DIR__) . '/tools/merge_duplicate_books.php');
$posExtMerge = strpos($mergeSrc, 'ext_review_merge_book($pdo,');
$posDelBook  = strpos($mergeSrc, '$stDelBook->execute(');
check(
    str_contains($mergeSrc, "/app/lib/external_reviews.php'")
    && str_contains($mergeSrc, 'ext_review_table_exists($pdo)')
    && $posExtMerge !== false
    && $posDelBook !== false
    && $posExtMerge < $posDelBook,
    'merge_duplicate_books.php checks ext_review_table_exists and calls ext_review_merge_book before deleting dup book'
);

// 驗證 /story/ 與 /story 可同時收錄不誤判重複，且各自保留原始路徑
$cStorySlash = ext_review_create($pdo, 201, [
    'type'        => 'article',
    'title'       => '心得頁（帶尾斜線）',
    'source_name' => '測試部落格',
    'url'         => 'https://example.com/story/',
], $t1 + 125);
$cStoryNoSlash = ext_review_create($pdo, 201, [
    'type'        => 'article',
    'title'       => '心得頁（無尾斜線）',
    'source_name' => '測試部落格',
    'url'         => 'https://example.com/story',
], $t1 + 126);
check($cStorySlash['ok'] && $cStorySlash['data']['url'] === 'https://example.com/story/', 'create preserves /story/ trailing slash in DB');
check($cStoryNoSlash['ok'] && $cStoryNoSlash['data']['url'] === 'https://example.com/story', 'create allows /story alongside /story/ without false duplicate 409');

// ── 9. Migration SQL 靜態契約檢查 ───────────────────────────────────────
$migPath = dirname(__DIR__) . '/database/migrations/2026-12-26_book_external_reviews.sql';
$migSql = is_file($migPath) ? (string) file_get_contents($migPath) : '';
check($migSql !== '', 'migration SQL file exists');
check(str_contains($migSql, 'CREATE TABLE IF NOT EXISTS book_external_reviews'), 'migration is idempotent (IF NOT EXISTS)');
check(str_contains($migSql, "ENUM('article','video')") && str_contains($migSql, "ENUM('pending','approved','rejected')"), 'migration defines type & status ENUMs');
check(str_contains($migSql, 'UNIQUE KEY uq_ber_url_hash (url_hash)'), 'migration enforces unique url_hash');
check(str_contains($migSql, 'FOREIGN KEY (book_id) REFERENCES books(book_id)'), 'migration defines FK to books without cascade delete');
check(str_contains($migSql, 'INSERT INTO schema_migrations') && str_contains($migSql, 'ON DUPLICATE KEY UPDATE'), 'migration registers schema_migrations idempotently');

// ── 10. M3-2 唯讀 API 優雅降級、欄位過濾、輸出防禦、匿名快取與 CSP 契約 ───
// 10a. 表未建時：上架書優雅降級回空陣列，下架／不存在書仍回 null（404）
$noExtPdo = new PDO('sqlite::memory:');
$noExtPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$noExtPdo->exec('CREATE TABLE books (book_id INTEGER PRIMARY KEY, title TEXT NOT NULL, is_published INTEGER NOT NULL DEFAULT 1)');
$noExtPdo->exec("INSERT INTO books (book_id, title, is_published) VALUES (101, '認識神', 1), (103, '下架書', 0)");
$degraded = ext_review_list_approved_for_book($noExtPdo, 101, 2, 10);
check(
    is_array($degraded)
    && $degraded['book_id'] === 101
    && $degraded['total'] === 0
    && $degraded['page'] === 2
    && $degraded['per_page'] === 10
    && $degraded['total_pages'] === 1
    && $degraded['items'] === [],
    'M3-2: missing table gracefully degrades to empty items array for published book'
);
check(ext_review_list_approved_for_book($noExtPdo, 103) === null, 'M3-2: missing table still returns null for unpublished book');
check(ext_review_list_approved_for_book($noExtPdo, 999) === null, 'M3-2: missing table still returns null for nonexistent book');

// 10b. 縱深防禦：資料庫若遭手動寫入不安全 URL 或非法 video_id，公開清單先過濾再計 total／分頁，確保 total 與分頁一致且安全項目可到達
$pdo->exec("INSERT INTO book_external_reviews
    (book_id, type, title, source_name, url, url_hash, video_id, summary, submitted_by, status, reviewed_by, reviewed_at, created_at, approved_at)
    VALUES
    (101, 'article', '惡意文章', '測試', 'javascript:alert(1)', 'bad_hash_1', NULL, 'bad', 'u1', 'approved', 'admin', '2026-12-29 01:00:00', '2026-12-29 01:00:00', '2026-12-29 01:00:00'),
    (101, 'video', '惡意影片', '測試', 'https://www.youtube.com/watch?v=bad', 'bad_hash_2', '../evil1234', 'bad', 'u1', 'approved', 'admin', '2026-12-29 00:30:00', '2026-12-29 00:30:00', '2026-12-29 00:30:00')");
$pubSafe = ext_review_list_approved_for_book($pdo, 101, 1, 2);
check(
    $pubSafe !== null
    && $pubSafe['total'] === 1
    && $pubSafe['total_pages'] === 1
    && count($pubSafe['items']) === 1
    && $pubSafe['items'][0]['id'] === $vidId,
    'M3-2: public list filters unsafe rows before total/pagination so page 1 reaches safe item with consistent total'
);

// 再加一筆較早核准的安全文章，驗證跨不安全列的多頁分頁（perPage=1）total=2、total_pages=2、第 1 與第 2 頁皆為安全項目
$pdo->exec("INSERT INTO book_external_reviews
    (book_id, type, title, source_name, url, url_hash, video_id, summary, submitted_by, status, reviewed_by, reviewed_at, created_at, approved_at)
    VALUES
    (101, 'article', '安全文章二', '測試讀書會', 'https://bookclub.taiwanbible.com/2026/12/safe-page2.html', 'safe_hash_2', NULL, '第二頁安全項目', 'u2', 'approved', 'admin', '2026-12-25 10:00:00', '2026-12-25 10:00:00', '2026-12-25 10:00:00')");
$pubP1 = ext_review_list_approved_for_book($pdo, 101, 1, 1);
$pubP2 = ext_review_list_approved_for_book($pdo, 101, 2, 1);
check(
    $pubP1 !== null && $pubP1['total'] === 2 && $pubP1['total_pages'] === 2 && count($pubP1['items']) === 1 && $pubP1['items'][0]['id'] === $vidId
    && $pubP2 !== null && $pubP2['total'] === 2 && $pubP2['total_pages'] === 2 && count($pubP2['items']) === 1 && $pubP2['items'][0]['title'] === '安全文章二',
    'M3-2: multi-page pagination over mixed unsafe/safe rows keeps total=2, total_pages=2 and both pages reachable'
);
$allowedPublicKeys = ['id', 'book_id', 'type', 'title', 'source_name', 'url', 'video_id', 'embed_url', 'summary', 'approved_at'];
$actualKeys = array_keys($pubSafe['items'][0]);
sort($allowedPublicKeys);
sort($actualKeys);
check($actualKeys === $allowedPublicKeys, 'M3-2: public list exposes strictly whitelisted public keys only');

// 10c. public/api/index.php 端點、匿名快取契約（無 session／cookie）與 public/book.php 區塊位置
$apiSrc = (string) file_get_contents(dirname(__DIR__) . '/public/api/index.php');
$posExtRoute = strpos($apiSrc, "#^/books/(\\d+)/external-reviews\$#");
$posBookRoute = strpos($apiSrc, "#^/books/(\\d+)\$#");
check(
    str_contains($apiSrc, "/app/lib/external_reviews.php'")
    && $posExtRoute !== false
    && $posBookRoute !== false
    && $posExtRoute < $posBookRoute,
    'M3-2: API registers GET /books/{id}/external-reviews before /books/{id}'
);
$fnStart = strpos($apiSrc, 'function get_book_external_reviews(');
$fnBody = $fnStart !== false ? substr($apiSrc, $fnStart) : '';
check(
    $fnBody !== ''
    && str_contains($fnBody, 'Cache-Control: public')
    && !str_contains($fnBody, 'member_current')
    && !str_contains($fnBody, '$_COOKIE')
    && !str_contains($fnBody, '$_SESSION')
    && !str_contains($fnBody, 'session_start'),
    'M3-2: GET /books/{id}/external-reviews is anonymous-cacheable with zero session/cookie usage'
);

$bookSrc = (string) file_get_contents(dirname(__DIR__) . '/public/book.php');
$posReviewsSec = strpos($bookSrc, 'id="secReviews"');
$posExtSec = strpos($bookSrc, 'id="secExternalReviews"');
check(
    $posReviewsSec !== false
    && $posExtSec !== false
    && $posExtSec > $posReviewsSec
    && str_contains($bookSrc, "asset_url('/assets/external-reviews.js')"),
    'M3-2: book.php places secExternalReviews below secReviews and loads external-reviews.js via asset_url()'
);
check(
    !str_contains($bookSrc, 'session_start') && !str_contains($bookSrc, 'member_current'),
    'M3-2: book.php preserves anonymous HTML caching contract (no PHP session)'
);

// 10d. deploy/nginx-books.conf CSP frame-src 允許書目頁嵌入 youtube-nocookie.com，預設／後台維持嚴格
$nginxConf = (string) file_get_contents(dirname(__DIR__) . '/deploy/nginx-books.conf');
check(
    (bool) preg_match('/~\^\/\(book\\\.php\|book\/\[0-9\]\+[^"]+"\s*([^;]*;)*[^"]*frame-src\s+https:/', $nginxConf)
    || (str_contains($nginxConf, 'book\\.php|book/[0-9]+') && str_contains($nginxConf, 'frame-src https:')),
    'M3-2: nginx CSP allows https: frame-src on book.php / /book/{id} for youtube-nocookie.com embed'
);
check(
    str_contains($nginxConf, "default \"default-src 'self';") && str_contains($nginxConf, "frame-src 'none'"),
    'M3-2: nginx CSP default keeps frame-src none on non-public/admin pages'
);

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
