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

// ── 3b. URL 驗證邊界：不解析 DNS（明示非伺服器端 SSRF 防護）────────────
// 僅作瀏覽器點擊外連之語法與字面私網檢查；一般網域（如 example.com）在語法層通過，
// 不可被當作伺服器端發起 HTTP 抓取之 SSRF 許可依據。
$artSyntaxOnly = ext_review_validate_url('article', 'http://example.com/');
check($artSyntaxOnly['ok'] && $artSyntaxOnly['url'] === 'http://example.com', 'article URL syntax check allows syntactically valid public domain (no DNS lookup)');

// ── 4. 欄位長度、純文字 HTML 拒絕與輸出轉義契約 ──────────────────────────
$xssPayloads = [
    '<img src=x onerror=alert(1)>',
    '<script>alert(1)</script>',
    '<svg/onload=alert(1)>',
    '<b>粗體</b>',
    '<img src=x onerror=alert(1)',
    '標題含 > 符號',
    '標題含 < 符號',
];
foreach ($xssPayloads as $idx => $payload) {
    $rXssTitle = ext_review_create($pdo, 101, [
        'type'        => 'article',
        'title'       => $payload,
        'source_name' => '網協讀書會',
        'url'         => "https://example.org/xss-title-{$idx}",
    ]);
    check(!$rXssTitle['ok'] && $rXssTitle['status'] === 400 && $rXssTitle['code'] === 'title_html_not_allowed', "create rejects HTML in title: {$payload}");

    $rXssSrc = ext_review_create($pdo, 101, [
        'type'        => 'article',
        'title'       => '合法純文字標題',
        'source_name' => $payload,
        'url'         => "https://example.org/xss-src-{$idx}",
    ]);
    check(!$rXssSrc['ok'] && $rXssSrc['status'] === 400 && $rXssSrc['code'] === 'source_name_html_not_allowed', "create rejects HTML in source_name: {$payload}");

    $rXssSum = ext_review_create($pdo, 101, [
        'type'        => 'article',
        'title'       => '合法純文字標題',
        'source_name' => '網協讀書會',
        'url'         => "https://example.org/xss-sum-{$idx}",
        'summary'     => $payload,
    ]);
    check(!$rXssSum['ok'] && $rXssSum['status'] === 400 && $rXssSum['code'] === 'summary_html_not_allowed', "create rejects HTML in summary: {$payload}");
}

$rXssSub = ext_review_create($pdo, 101, [
    'type'         => 'article',
    'title'        => '合法標題',
    'source_name'  => '網協讀書會',
    'url'          => 'https://example.org/xss-sub',
    'submitted_by' => 'guest:<img src=x onerror=alert(1)>',
]);
check(!$rXssSub['ok'] && $rXssSub['status'] === 400 && $rXssSub['code'] === 'bad_submitted_by', 'create rejects HTML in submitted_by');

// 輸出轉義契約（縱深防禦：即使面對舊資料含 HTML 標籤，渲染輸出亦必為惰性純文字）
$escaped = ext_review_escape_html('<img src=x onerror="alert(\'xss\')">&');
check(
    $escaped === '&lt;img src=x onerror=&quot;alert(&#039;xss&#039;)&quot;&gt;&amp;'
    && !str_contains($escaped, '<')
    && !str_contains($escaped, '>'),
    'ext_review_escape_html encodes tags, quotes, and ampersand into inert HTML text'
);
check(ext_review_escape_html(null) === '', 'ext_review_escape_html handles null safely');

// ── 4b. 欄位長度與基本驗證 ──────────────────────────────────────────────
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

// 核准修訂與退回原因亦拒絕 HTML 標記，且失敗後狀態維持 pending
$apXssTitle = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', ['title' => '<img src=x onerror=alert(1)>'], $t1 + 51);
check(!$apXssTitle['ok'] && $apXssTitle['status'] === 400 && $apXssTitle['code'] === 'title_html_not_allowed', 'approve rejects HTML in edited title');
$apXssSrc = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', ['source_name' => '<script>alert(1)</script>'], $t1 + 52);
check(!$apXssSrc['ok'] && $apXssSrc['status'] === 400 && $apXssSrc['code'] === 'source_name_html_not_allowed', 'approve rejects HTML in edited source_name');
$apXssSum = ext_review_approve($pdo, $vidId, 'mira@ccnda.org', ['summary' => '<b>強調</b>'], $t1 + 53);
check(!$apXssSum['ok'] && $apXssSum['status'] === 400 && $apXssSum['code'] === 'summary_html_not_allowed', 'approve rejects HTML in edited summary');
$rejXssReason = ext_review_reject($pdo, $artId, 'mira@ccnda.org', '<svg/onload=alert(1)>', $t1 + 54);
check(!$rejXssReason['ok'] && $rejXssReason['status'] === 400 && $rejXssReason['code'] === 'reject_reason_html_not_allowed', 'reject rejects HTML in reject_reason');
check(ext_review_get($pdo, $vidId)['status'] === 'pending' && ext_review_get($pdo, $artId)['status'] === 'pending', 'failed HTML edits/reject leave both rows pending');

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

// ── 9. Migration 與 Rollback SQL 契約檢查 ────────────────────────────────
$migPath = dirname(__DIR__) . '/database/migrations/2026-12-26_book_external_reviews.sql';
$migSql = is_file($migPath) ? (string) file_get_contents($migPath) : '';
check($migSql !== '', 'migration SQL file exists');
check(str_contains($migSql, 'CREATE TABLE IF NOT EXISTS book_external_reviews'), 'migration is idempotent (IF NOT EXISTS)');
check(str_contains($migSql, "ENUM('article','video')") && str_contains($migSql, "ENUM('pending','approved','rejected')"), 'migration defines type & status ENUMs');
check(str_contains($migSql, 'UNIQUE KEY uq_ber_url_hash (url_hash)'), 'migration enforces unique url_hash');
check(str_contains($migSql, 'FOREIGN KEY (book_id) REFERENCES books(book_id)'), 'migration defines FK to books without cascade delete');
check(str_contains($migSql, 'INSERT INTO schema_migrations') && str_contains($migSql, 'ON DUPLICATE KEY UPDATE'), 'migration registers schema_migrations idempotently');

$rbPath = dirname(__DIR__) . '/database/migrations/2026-12-26_book_external_reviews_rollback.sql';
$rbSql = is_file($rbPath) ? (string) file_get_contents($rbPath) : '';
check($rbSql !== '', 'rollback SQL file exists');
check(str_contains($rbSql, 'mysqldump'), 'rollback SQL documents data backup before drop');
check(str_contains($rbSql, 'DROP TABLE IF EXISTS book_external_reviews;'), 'rollback SQL drops book_external_reviews safely');
check(
    str_contains($rbSql, 'DELETE FROM schema_migrations')
    && str_contains($rbSql, "version = '2026-12-26_book_external_reviews.sql'"),
    'rollback SQL removes matching schema_migrations row'
);
check(
    !str_contains($rbSql, '/tmp/bak_') && str_contains($rbSql, 'umask 077') && str_contains($rbSql, 'chmod 700'),
    'rollback SOP uses restricted private backup directory with umask 077 (never /tmp)'
);
check(
    str_contains($rbSql, '30 天') && str_contains($rbSql, 'shred -u'),
    'rollback SOP documents backup retention period and secure deletion'
);
$posStop = strpos($rbSql, '先停用所有寫入者');
$posDump = strpos($rbSql, 'mysqldump --single-transaction');
$posVerify = strpos($rbSql, '隔離暫存庫');
$posDrop = strpos($rbSql, 'DROP TABLE IF EXISTS book_external_reviews;');
check(
    $posStop !== false && $posDump !== false && $posVerify !== false && $posDrop !== false
    && $posStop < $posDump && $posDump < $posVerify && $posVerify < $posDrop,
    'rollback SOP enforces order: stop writers -> backup -> isolated restore verify -> DROP TABLE'
);
check(
    str_contains($migSql, '先停用所有寫入者並等在途交易完成'),
    'main migration header matches rollback SOP safe order'
);

// ── 10. 遷移生命週期測試（首次建表 → 重跑 → 寫入多狀態資料 → 備份 → 回退 → 恢復 → 逐欄比對）─────
// 同時內建「隔離暫存庫安全守衛」（拒絕任何含 dbname 的 DSN、拒絕既有非空目標庫）並實跑反證測試。
const EXT_REVIEWS_TEMP_DB_PREFIX = 'tmp_ext_reviews_test_';

/**
 * 驗證選用 MariaDB 測試 DSN：只允許未指定既有 dbname 的 mysql 伺服器連線，
 * 讓測試程式自行建立全新隨機暫存庫（tmp_ext_reviews_test_*），防止連錯正式庫或既有測試庫。
 *
 * @return array{ok:bool,reason?:string}
 */
function ext_review_validate_test_mysql_dsn(string $dsn): array
{
    $trimmed = trim($dsn);
    if ($trimmed === '' || !str_starts_with($trimmed, 'mysql:')) {
        return ['ok' => false, 'reason' => 'DSN 必須以 mysql: 開頭'];
    }
    if (preg_match('/(?:^|;)\s*dbname\s*=/i', substr($trimmed, 6)) === 1) {
        return ['ok' => false, 'reason' => '拒絕執行：EXT_REVIEWS_TEST_MYSQL_DSN 不可指定既有 dbname，程式只允許自行建立全新暫存測試庫'];
    }
    return ['ok' => true];
}

/**
 * 執行破壞性遷移／回退測試前的目標庫守衛：
 * 1. 若指定預期暫存庫名，必須具 tmp_ext_reviews_test_ 前綴，且（在 MySQL 下）與 SELECT DATABASE() 一致；
 * 2. 目標資料庫必須為完全空庫（0 張資料表），只要已存在任何表或資料即立刻拒絕執行，不刪任何表。
 */
function ext_review_assert_empty_isolated_db(PDO $db, string $expectedTempDb): void
{
    if (!str_starts_with($expectedTempDb, EXT_REVIEWS_TEMP_DB_PREFIX) || !preg_match('/^[a-z0-9_]+$/', $expectedTempDb)) {
        throw new RuntimeException("拒絕執行：目標庫名稱 {$expectedTempDb} 非程式建立之隔離暫存測試庫");
    }
    $driver = (string) $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $currentDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
        if ($currentDb !== $expectedTempDb) {
            throw new RuntimeException("拒絕執行：目前連線資料庫（{$currentDb}）與預期隔離暫存庫（{$expectedTempDb}）不符");
        }
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    }
    if (count($tables) > 0) {
        throw new RuntimeException('拒絕執行：目標資料庫已存在資料表（' . implode(', ', $tables) . '），禁止執行破壞性測試');
    }
}

/** 將單份 .sql 檔去除 -- 註解並逐句執行（供隔離 MariaDB 暫存庫使用）。 */
function ext_review_exec_sql_script(PDO $db, string $sql): void
{
    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $ln) {
        if (!preg_match('/^\s*--/', $ln)) {
            $clean[] = $ln;
        }
    }
    $stmts = array_filter(array_map('trim', explode(';', implode("\n", $clean))), static fn (string $s): bool => $s !== '');
    foreach ($stmts as $stmt) {
        $db->exec($stmt);
    }
}

// 10-guard. 反證測試：驗證連錯資料庫（指定既有 dbname／非暫存庫名／庫內已有表與資料）一律被拒絕且不刪資料
$badDsn1 = ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;dbname=books;charset=utf8mb4');
check(!$badDsn1['ok'] && str_contains($badDsn1['reason'] ?? '', 'dbname'), 'guard negtest: DSN specifying dbname=books is rejected');
$badDsn2 = ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;DBNAME=books_prod');
check(!$badDsn2['ok'], 'guard negtest: DSN specifying uppercase DBNAME is rejected');
$badDsn3 = ext_review_validate_test_mysql_dsn('sqlite:/tmp/prod.db');
check(!$badDsn3['ok'], 'guard negtest: non-mysql DSN is rejected');
$okDsn = ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;charset=utf8mb4');
check($okDsn['ok'], 'guard: server-level mysql DSN without dbname passes validation');

// 目標庫名不具暫存前綴 → 拒絕
$emptyGuardPdo = new PDO('sqlite::memory:');
$emptyGuardPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$rejectedBadName = false;
try {
    ext_review_assert_empty_isolated_db($emptyGuardPdo, 'books');
} catch (RuntimeException $e) {
    $rejectedBadName = str_contains($e->getMessage(), '拒絕執行');
}
check($rejectedBadName, 'guard negtest: non-ephemeral DB name "books" is rejected');

// 空的合法暫存庫 → 通過
$emptyPass = true;
try {
    ext_review_assert_empty_isolated_db($emptyGuardPdo, EXT_REVIEWS_TEMP_DB_PREFIX . '20270102_000000_abcd1234');
} catch (RuntimeException $e) {
    $emptyPass = false;
}
check($emptyPass, 'guard: empty ephemeral DB passes safety check');

// 目標庫已有資料表與資料 → 拒絕執行且原有資料 100% 未被更動
$populatedGuardPdo = new PDO('sqlite::memory:');
$populatedGuardPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$populatedGuardPdo->exec('CREATE TABLE book_external_reviews (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
$populatedGuardPdo->exec("INSERT INTO book_external_reviews (id, title) VALUES (1, '正式資料不可刪除')");
$rejectedPopulated = false;
try {
    ext_review_assert_empty_isolated_db($populatedGuardPdo, EXT_REVIEWS_TEMP_DB_PREFIX . '20270102_000000_abcd1234');
} catch (RuntimeException $e) {
    $rejectedPopulated = str_contains($e->getMessage(), '已存在資料表');
}
check(
    $rejectedPopulated
    && (int) $populatedGuardPdo->query('SELECT COUNT(*) FROM book_external_reviews')->fetchColumn() === 1
    && $populatedGuardPdo->query('SELECT title FROM book_external_reviews WHERE id = 1')->fetchColumn() === '正式資料不可刪除',
    'guard negtest: target DB with existing tables/data is rejected without dropping or altering data'
);

// 10a. SQLite :memory: 等效生命週期（覆蓋 pending／approved／rejected 與全部審核欄位逐欄比對）
$lifecyclePdo = new PDO('sqlite::memory:');
$lifecyclePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$lifecyclePdo->exec('PRAGMA foreign_keys = ON');
$lifecyclePdo->exec('
    CREATE TABLE books (book_id INTEGER PRIMARY KEY, title TEXT NOT NULL, is_published INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL, note TEXT NULL);
    INSERT INTO books (book_id, title, is_published) VALUES (301, "門徒的代價", 1);
');
$applySqliteMigration = static function (PDO $db): void {
    $db->exec('
        CREATE TABLE IF NOT EXISTS book_external_reviews (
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
    $db->exec("
        INSERT INTO schema_migrations (version, applied_at, note)
        VALUES ('2026-12-26_book_external_reviews.sql', '2026-12-26 16:00:00', 'M3-1')
        ON CONFLICT(version) DO UPDATE SET note = excluded.note;
    ");
};

// 首次建表 + 同版冪等重跑
$applySqliteMigration($lifecyclePdo);
$applySqliteMigration($lifecyclePdo);
check(ext_review_table_exists($lifecyclePdo) === true, 'lifecycle: table exists after create + idempotent rerun');
check((int) $lifecyclePdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1, 'lifecycle: schema_migrations has exactly 1 row after rerun');

// 10b. 寫入三筆資料（pending、approved、rejected，含提報人／審核人／退回原因／影片 ID）並備份
$lcPending = ext_review_create($lifecyclePdo, 301, [
    'type'         => 'article',
    'title'        => '《門徒的代價》導讀筆記',
    'source_name'  => '網協讀書會',
    'url'          => 'https://example.org/cost-of-discipleship',
    'summary'      => '整理恩典與門徒代價的核心論述。',
    'submitted_by' => 'member:99',
], $t1 + 200);
$lcApproved = ext_review_create($lifecyclePdo, 301, [
    'type'         => 'video',
    'title'        => '《門徒的代價》十分鐘說書',
    'source_name'  => '主日學頻道',
    'url'          => 'https://youtu.be/dQw4w9WgXcQ',
    'summary'      => '聚焦廉價恩典與重價恩典對照。',
    'submitted_by' => 'guest:阿明',
], $t1 + 210);
$lcApprovedRes = ext_review_approve($lifecyclePdo, (int) $lcApproved['data']['id'], 'mira@ccnda.org', [], $t1 + 220);
$lcRejected = ext_review_create($lifecyclePdo, 301, [
    'type'         => 'article',
    'title'        => '待退回廣告頁',
    'source_name'  => '某網誌',
    'url'          => 'https://example.org/promo-item',
    'summary'      => '僅商品連結非心得。',
    'submitted_by' => 'member:77',
], $t1 + 230);
$lcRejectedRes = ext_review_reject($lifecyclePdo, (int) $lcRejected['data']['id'], 'mira@ccnda.org', '純廣告非書評', $t1 + 240);
check($lcPending['ok'] && $lcApproved['ok'] && $lcApprovedRes['ok'] && $lcRejected['ok'] && $lcRejectedRes['ok'], 'lifecycle: insert pending + approved + rejected rows before rollback');

$backupRows = $lifecyclePdo->query('SELECT * FROM book_external_reviews ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
check(count($backupRows) === 3, 'lifecycle: backup captures all 3 rows before rollback');

// 10c. 執行回退 SQL（與 _rollback.sql 相同語句）
$lifecyclePdo->exec('DROP TABLE IF EXISTS book_external_reviews;');
$lifecyclePdo->exec("DELETE FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql';");
check(ext_review_table_exists($lifecyclePdo) === false, 'lifecycle: table absent after rollback');
check(ext_review_pending_count($lifecyclePdo) === 0, 'lifecycle: ext_review_pending_count safely returns 0 after rollback');
check((int) $lifecyclePdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 0, 'lifecycle: schema_migrations entry removed after rollback');

// 10d. 執行恢復（重套遷移＋還原備份資料＋逐欄完整比對）
$applySqliteMigration($lifecyclePdo);
$restoreCols = ['id', 'book_id', 'type', 'title', 'source_name', 'url', 'url_hash', 'video_id', 'summary', 'submitted_by', 'status', 'reviewed_by', 'reviewed_at', 'reject_reason', 'created_at', 'approved_at'];
$insRestore = $lifecyclePdo->prepare(
    'INSERT INTO book_external_reviews (' . implode(', ', $restoreCols) . ') VALUES (' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $restoreCols)) . ')'
);
foreach ($backupRows as $br) {
    $params = [];
    foreach ($restoreCols as $c) {
        $params[':' . $c] = $br[$c];
    }
    $insRestore->execute($params);
}
$restoredRows = $lifecyclePdo->query('SELECT * FROM book_external_reviews ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
check(
    $restoredRows === $backupRows
    && ext_review_pending_count($lifecyclePdo) === 1
    && (int) $lifecyclePdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1,
    'lifecycle: restore matches all 3 backed-up rows field-by-field (pending/approved/rejected + audit columns)'
);

// 10e. 選用：於程式自建的全新隔離 MariaDB 暫存測試庫實跑原始 migration / rollback SQL，
//      完整驗證「建立空暫存庫 → 建表／冪等重跑 → 寫入多狀態資料 → 備份 → 回退刪表 → 還原 → 逐欄比對 → 清理暫存庫」。
//      安全硬限制：EXT_REVIEWS_TEST_MYSQL_DSN 不得包含 dbname=，否則直接中止拒絕執行。
$mysqlDsn = getenv('EXT_REVIEWS_TEST_MYSQL_DSN');
if (is_string($mysqlDsn) && trim($mysqlDsn) !== '') {
    $dsnCheck = ext_review_validate_test_mysql_dsn($mysqlDsn);
    if (!$dsnCheck['ok']) {
        throw new RuntimeException($dsnCheck['reason'] ?? '無效的 MariaDB 測試 DSN');
    }
    $mpdo = new PDO(
        $mysqlDsn,
        (string) (getenv('EXT_REVIEWS_TEST_MYSQL_USER') ?: ''),
        (string) (getenv('EXT_REVIEWS_TEST_MYSQL_PASS') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $tempDb = EXT_REVIEWS_TEMP_DB_PREFIX . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $existsStmt = $mpdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
    $existsStmt->execute([$tempDb]);
    if ((int) $existsStmt->fetchColumn() !== 0) {
        throw new RuntimeException("拒絕執行：暫存測試庫 {$tempDb} 已存在");
    }
    $createdTempDb = false;
    try {
        $mpdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $createdTempDb = true;
        $mpdo->exec("USE `{$tempDb}`");
        ext_review_assert_empty_isolated_db($mpdo, $tempDb);

        // 建立外鍵與遷移登記所需的最小基礎表
        $mpdo->exec('
            CREATE TABLE books (
                book_id INT UNSIGNED NOT NULL PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                is_published TINYINT(1) NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            CREATE TABLE schema_migrations (
                version VARCHAR(190) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL,
                note VARCHAR(255) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            INSERT INTO books (book_id, title, is_published) VALUES (301, "門徒的代價", 1);
        ');

        // 首次建表 + 同版冪等重跑
        ext_review_exec_sql_script($mpdo, $migSql);
        ext_review_exec_sql_script($mpdo, $migSql);
        check(ext_review_table_exists($mpdo) === true, 'mariadb: migration create + idempotent rerun');
        check((int) $mpdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1, 'mariadb: schema_migrations has 1 row');

        // 寫入三筆資料（pending / approved / rejected）並匯出備份
        $mP = ext_review_create($mpdo, 301, [
            'type' => 'article', 'title' => '《門徒的代價》導讀', 'source_name' => '網協讀書會',
            'url' => 'https://example.org/mariadb-cost', 'summary' => '核心摘錄。', 'submitted_by' => 'member:99',
        ], $t1 + 300);
        $mA = ext_review_create($mpdo, 301, [
            'type' => 'video', 'title' => '《門徒的代價》影片', 'source_name' => '主日學頻道',
            'url' => 'https://youtu.be/dQw4w9WgXcQ', 'summary' => '影片導讀。', 'submitted_by' => 'guest:阿明',
        ], $t1 + 310);
        $mAok = ext_review_approve($mpdo, (int) $mA['data']['id'], 'mira@ccnda.org', [], $t1 + 320);
        $mR = ext_review_create($mpdo, 301, [
            'type' => 'article', 'title' => '退回測試', 'source_name' => '某網誌',
            'url' => 'https://example.org/mariadb-reject', 'summary' => '非心得。', 'submitted_by' => 'member:77',
        ], $t1 + 330);
        $mRok = ext_review_reject($mpdo, (int) $mR['data']['id'], 'mira@ccnda.org', '純廣告非書評', $t1 + 340);
        check($mP['ok'] && $mA['ok'] && $mAok['ok'] && $mR['ok'] && $mRok['ok'], 'mariadb: insert pending + approved + rejected rows');

        $mBackup = $mpdo->query('SELECT * FROM book_external_reviews ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        check(count($mBackup) === 3, 'mariadb: backup exports 3 rows');

        // 執行回退 SQL
        ext_review_exec_sql_script($mpdo, $rbSql);
        check(ext_review_table_exists($mpdo) === false, 'mariadb: rollback drops table');
        check((int) $mpdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 0, 'mariadb: rollback removes schema_migrations row');

        // 還原：重套遷移 + 匯入備份 + 重跑遷移確保登記完整 + 逐欄比對
        ext_review_exec_sql_script($mpdo, $migSql);
        $mIns = $mpdo->prepare(
            'INSERT INTO book_external_reviews (' . implode(', ', $restoreCols) . ') VALUES (' . implode(', ', array_map(static fn (string $c): string => ':' . $c, $restoreCols)) . ')'
        );
        foreach ($mBackup as $mbr) {
            $mParams = [];
            foreach ($restoreCols as $c) {
                $mParams[':' . $c] = $mbr[$c];
            }
            $mIns->execute($mParams);
        }
        ext_review_exec_sql_script($mpdo, $migSql);
        $mRestored = $mpdo->query('SELECT * FROM book_external_reviews ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        check(
            ext_review_table_exists($mpdo) === true
            && $mRestored === $mBackup
            && (int) $mpdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1,
            'mariadb: restore + field-by-field comparison matches all 3 backed-up rows'
        );
    } finally {
        if ($createdTempDb && str_starts_with($tempDb, EXT_REVIEWS_TEMP_DB_PREFIX)) {
            $mpdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        }
    }
}

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
