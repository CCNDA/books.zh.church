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
$posTrx  = strpos($rbSql, 'information_schema.innodb_trx');
$posDump = strpos($rbSql, 'mysqldump --single-transaction');
$posDiff = strpos($rbSql, 'missing_in_verify');
$posDrop = strpos($rbSql, 'DROP TABLE IF EXISTS book_external_reviews;');
check(
    $posStop !== false && $posTrx !== false && $posDump !== false && $posDiff !== false && $posDrop !== false
    && $posStop < $posTrx && $posTrx < $posDump && $posDump < $posDiff && $posDiff < $posDrop,
    'rollback SOP enforces order: stop writers -> innodb_trx check -> backup -> PK all-column diff -> DROP TABLE'
);
check(
    str_contains($rbSql, 'BINARY s.title')
    && str_contains($rbSql, 'BINARY s.reviewed_by')
    && str_contains($rbSql, 'BINARY s.reject_reason')
    && str_contains($rbSql, 'diff_cols'),
    'rollback SOP includes PK row-by-row all-column BINARY comparison SQL'
);
check(
    str_contains($migSql, 'information_schema.innodb_trx') && str_contains($migSql, '逐筆比對全部 16 欄位'),
    'main migration header matches rollback SOP safe order'
);

// ── 10. 遷移生命週期測試（首次建表 → 重跑 → 寫入多狀態資料 → 備份 → 回退 → 恢復 → 逐欄比對）─────
// 同時內建「隔離暫存庫安全守衛」（要求明確環境變數授權、僅限本機 127.0.0.1／::1／unix_socket、
// 拒絕任何含 dbname 的 DSN、拒絕既有非空目標庫且守衛失敗時絕不刪庫）並實跑反證測試。
const EXT_REVIEWS_TEMP_DB_PREFIX = 'tmp_ext_reviews_test_';

/**
 * 驗證選用 MariaDB 測試 DSN 與明確授權旗標：
 * 1. 必須同時設定 EXT_REVIEWS_TEST_MYSQL_ALLOW_EPHEMERAL=1；
 * 2. 只允許 mysql: 連線且嚴禁指定既有 dbname；
 * 3. 只允許本機端點（host=127.0.0.1、host=::1 或本機絕對路徑 unix_socket=/...），禁止連往任何遠端主機或網域。
 *
 * @return array{ok:bool,reason?:string,host?:string,port?:int,unix_socket?:string}
 */
function ext_review_validate_test_mysql_dsn(string $dsn, string $allowFlag): array
{
    if (trim($allowFlag) !== '1') {
        return ['ok' => false, 'reason' => '拒絕執行：必須明確設定 EXT_REVIEWS_TEST_MYSQL_ALLOW_EPHEMERAL=1 才允許執行隔離 MariaDB 測試'];
    }
    $trimmed = trim($dsn);
    if ($trimmed === '' || !str_starts_with($trimmed, 'mysql:')) {
        return ['ok' => false, 'reason' => '拒絕執行：DSN 必須以 mysql: 開頭'];
    }
    $body = substr($trimmed, 6);
    $params = [];
    foreach (explode(';', $body) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $eqPos = strpos($part, '=');
        if ($eqPos === false) {
            return ['ok' => false, 'reason' => "拒絕執行：DSN 參數格式不正確（{$part}）"];
        }
        $k = strtolower(trim(substr($part, 0, $eqPos)));
        $v = trim(substr($part, $eqPos + 1));
        if ($k === '' || $v === '') {
            return ['ok' => false, 'reason' => "拒絕執行：DSN 參數不可為空（{$part}）"];
        }
        if ($k === 'dbname') {
            return ['ok' => false, 'reason' => '拒絕執行：EXT_REVIEWS_TEST_MYSQL_DSN 不可指定既有 dbname，程式只允許自行建立全新暫存測試庫'];
        }
        if (array_key_exists($k, $params)) {
            return ['ok' => false, 'reason' => "拒絕執行：DSN 含有重複參數（{$k}）"];
        }
        $params[$k] = $v;
    }

    $host = $params['host'] ?? '';
    $sock = $params['unix_socket'] ?? '';
    if ($host === '' && $sock === '') {
        return ['ok' => false, 'reason' => '拒絕執行：DSN 必須明確指定本機 host=127.0.0.1（或 ::1）或 unix_socket'];
    }
    if ($host !== '' && !in_array($host, ['127.0.0.1', '::1'], true)) {
        return ['ok' => false, 'reason' => "拒絕執行：只允許連本機 127.0.0.1／::1 或 unix_socket，禁止連往 {$host}"];
    }
    if ($sock !== '' && (!str_starts_with($sock, '/') || str_contains($sock, '..'))) {
        return ['ok' => false, 'reason' => "拒絕執行：unix_socket 必須為安全本機絕對路徑（{$sock}）"];
    }
    $port = 3306;
    if (isset($params['port'])) {
        if (!ctype_digit($params['port']) || (int) $params['port'] < 1 || (int) $params['port'] > 65535) {
            return ['ok' => false, 'reason' => '拒絕執行：DSN port 數值無效'];
        }
        $port = (int) $params['port'];
    }

    return ['ok' => true, 'host' => $host, 'port' => $port, 'unix_socket' => $sock];
}

/**
 * 執行破壞性遷移／回退測試前的目標庫守衛：
 * 1. 目標庫名必須具 tmp_ext_reviews_test_ 前綴且僅含小寫英數與底線；
 * 2. 在 MySQL 下必須與 SELECT DATABASE() 一致；
 * 3. 目標資料庫必須為完全空庫（0 張資料表），只要已存在任何表或資料即立刻拒絕執行，不刪任何表。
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

/** MariaDB 系統資料庫白名單（除此之外只要出現任何資料庫即非空白隔離實例，一律拒絕操作）。 */
const EXT_REVIEWS_SYSTEM_DBS = ['information_schema', 'mysql', 'performance_schema', 'sys'];

/**
 * 純檢查：確認 MariaDB 伺服器上不存在任何系統庫以外的資料庫。
 *
 * @param list<string> $databases
 */
function ext_review_check_server_databases(array $databases): void
{
    $nonSystem = [];
    foreach ($databases as $dbName) {
        $name = trim((string) $dbName);
        if ($name === '') {
            continue;
        }
        if (!in_array(strtolower($name), EXT_REVIEWS_SYSTEM_DBS, true)) {
            $nonSystem[] = $name;
        }
    }
    if (count($nonSystem) > 0) {
        throw new RuntimeException(
            '拒絕執行：目標 MariaDB 實例並非空白隔離實例，已存在非系統資料庫（' . implode(', ', $nonSystem) . '），禁止建立或刪除任何資料庫'
        );
    }
}

/** 連線層級空實例守衛：連上後先 SHOW DATABASES，只要有系統庫以外的任何資料庫即立刻停止、不建也不刪。 */
function ext_review_assert_ephemeral_mariadb_server(PDO $mpdo): void
{
    $dbs = $mpdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    ext_review_check_server_databases(is_array($dbs) ? $dbs : []);
}

/**
 * 隔離暫存庫受保護執行器：
 * - 先檢查庫尚不存在才 CREATE DATABASE；
 * - 通過 ext_review_assert_empty_isolated_db() 守衛後才設 $guardPassed = true 並執行 $body；
 * - 只要守衛沒通過（包含建庫與檢查之間被其他連線寫入資料），finally 絕對不執行 DROP DATABASE。
 */
function ext_review_run_isolated_mariadb_db(PDO $mpdo, string $tempDb, callable $body, ?callable $afterCreateHook = null): void
{
    if (!str_starts_with($tempDb, EXT_REVIEWS_TEMP_DB_PREFIX) || !preg_match('/^[a-z0-9_]+$/', $tempDb)) {
        throw new RuntimeException("拒絕執行：非法暫存庫名 {$tempDb}");
    }
    $existsStmt = $mpdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
    $existsStmt->execute([$tempDb]);
    if ((int) $existsStmt->fetchColumn() !== 0) {
        throw new RuntimeException("拒絕執行：暫存測試庫 {$tempDb} 已存在，禁止覆寫或刪除");
    }

    $createdTempDb = false;
    $guardPassed = false;
    try {
        $mpdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $createdTempDb = true;
        if ($afterCreateHook !== null) {
            $afterCreateHook($mpdo, $tempDb);
        }
        $mpdo->exec("USE `{$tempDb}`");
        ext_review_assert_empty_isolated_db($mpdo, $tempDb);
        $guardPassed = true;
        $body($mpdo, $tempDb);
    } finally {
        if ($createdTempDb && $guardPassed && str_starts_with($tempDb, EXT_REVIEWS_TEMP_DB_PREFIX)) {
            $mpdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
        }
    }
}

/**
 * 直接從 database/migrations/2026-12-26_book_external_reviews_rollback.sql 擷取步驟 3 全欄比對 SQL，
 * 不另抄一份複製品，避免退版手冊與測試 SQL 各自漂移。
 */
function ext_review_extract_rollback_compare_sql(string $rbSql): string
{
    if (!preg_match('/--\s*BEGIN_ROLLBACK_COMPARE_SQL\R(.*?)--\s*END_ROLLBACK_COMPARE_SQL/s', $rbSql, $m)) {
        throw new RuntimeException('無法自退版檔擷取 BEGIN_ROLLBACK_COMPARE_SQL..END_ROLLBACK_COMPARE_SQL 區段');
    }
    $lines = preg_split('/\r\n|\n|\r/', trim($m[1])) ?: [];
    $uncommented = array_map(static fn (string $ln): string => preg_replace('/^\s*--\s?/', '', $ln) ?? $ln, $lines);
    $sql = trim(implode("\n", $uncommented));
    if (!str_contains($sql, '<db_name>') || !str_contains($sql, '<verify_db>')) {
        throw new RuntimeException('退版檔全欄比對 SQL 缺少 <db_name> 或 <verify_db> 佔位符');
    }
    return $sql;
}

/** 直接執行退版檔 _rollback.sql 步驟 3 同一段 SQL，依主鍵逐筆比對全部 16 欄位。 */
function ext_review_compare_tables_all_cols(PDO $mpdo, string $srcDb, string $verifyDb, string $rbSql): array
{
    if (!preg_match('/^[a-z0-9_]+$/', $srcDb) || !preg_match('/^[a-z0-9_]+$/', $verifyDb)) {
        throw new RuntimeException('非法比對庫名');
    }
    $template = ext_review_extract_rollback_compare_sql($rbSql);
    $sql = str_replace(['<db_name>', '<verify_db>'], [$srcDb, $verifyDb], $template);
    $row = $mpdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    return [
        'src_cnt'           => (int) ($row['src_cnt'] ?? -1),
        'verify_cnt'        => (int) ($row['verify_cnt'] ?? -1),
        'missing_in_verify' => (int) ($row['missing_in_verify'] ?? -1),
        'extra_in_verify'   => (int) ($row['extra_in_verify'] ?? -1),
        'diff_cols'         => (int) ($row['diff_cols'] ?? -1),
    ];
}

/** 執行本機外部命令（密碼透過 env 傳遞、不進命令列參數）。 */
function ext_review_run_cli(array $cmd, ?string $stdin = null, array $extraEnv = []): array
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    foreach ($extraEnv as $k => $v) {
        $env[$k] = $v;
    }
    $desc = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $desc, $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('無法啟動命令：' . implode(' ', $cmd));
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** 尋找系統上的 mariadb-dump / mysqldump 與 mariadb / mysql 執行檔。 */
function ext_review_find_bin(array $candidates): ?string
{
    foreach ($candidates as $bin) {
        $r = ext_review_run_cli(['which', $bin]);
        $p = trim($r['stdout']);
        if ($r['code'] === 0 && $p !== '' && is_executable($p)) {
            return $p;
        }
    }
    return null;
}

/** 將單份 .sql 檔去除 -- 註解並逐句執行（供隔離 MariaDB 暫存庫使用）。 */
function ext_review_exec_sql_script(PDO $db, string $sql): void
{
    $lines = preg_split('/\r\n|\n|\r/', $sql) ?: [];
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

// 10-guard. 反證測試：驗證缺明確授權、連遠端主機、帶 dbname、非暫存庫名、庫內已有表與資料一律拒跑且絕不刪庫
check(!ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', '')['ok'], 'guard negtest: missing EXT_REVIEWS_TEST_MYSQL_ALLOW_EPHEMERAL=1 is rejected');
check(!ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', '0')['ok'], 'guard negtest: allowFlag=0 is rejected');
$badDsn1 = ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;dbname=books;charset=utf8mb4', '1');
check(!$badDsn1['ok'] && str_contains($badDsn1['reason'] ?? '', 'dbname'), 'guard negtest: DSN specifying dbname=books is rejected');
$badDsn2 = ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;DBNAME=books_prod', '1');
check(!$badDsn2['ok'], 'guard negtest: DSN specifying uppercase DBNAME is rejected');
$badDsn3 = ext_review_validate_test_mysql_dsn('sqlite:/tmp/prod.db', '1');
check(!$badDsn3['ok'], 'guard negtest: non-mysql DSN is rejected');
check(!ext_review_validate_test_mysql_dsn('mysql:host=db.prod.ccnda.org;port=3306;charset=utf8mb4', '1')['ok'], 'guard negtest: remote domain DSN without dbname is rejected');
check(!ext_review_validate_test_mysql_dsn('mysql:host=10.0.0.5;port=3306;charset=utf8mb4', '1')['ok'], 'guard negtest: remote IP DSN without dbname is rejected');
check(!ext_review_validate_test_mysql_dsn('mysql:host=localhost;port=3306;charset=utf8mb4', '1')['ok'], 'guard negtest: ambiguous host=localhost is rejected (require 127.0.0.1 or unix_socket)');
check(!ext_review_validate_test_mysql_dsn('mysql:port=3306;charset=utf8mb4', '1')['ok'], 'guard negtest: DSN without host or unix_socket is rejected');
check(ext_review_validate_test_mysql_dsn('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', '1')['ok'], 'guard: local 127.0.0.1 DSN with allowFlag=1 passes');
check(ext_review_validate_test_mysql_dsn('mysql:unix_socket=/run/mysqld/mysqld.sock;charset=utf8mb4', '1')['ok'], 'guard: local unix_socket DSN with allowFlag=1 passes');

// 伺服器層級空實例守衛單測：僅含系統庫才通過；只要多出任一非系統庫（例如正式庫 books 或 test）一律拒絕
$sysOnlyPass = true;
try {
    ext_review_check_server_databases(['information_schema', 'mysql', 'performance_schema', 'sys']);
} catch (RuntimeException) {
    $sysOnlyPass = false;
}
check($sysOnlyPass, 'guard: server with only system schemas passes');
$nonSysBlockedBooks = false;
try {
    ext_review_check_server_databases(['information_schema', 'mysql', 'performance_schema', 'books']);
} catch (RuntimeException $e) {
    $nonSysBlockedBooks = str_contains($e->getMessage(), '非系統資料庫') && str_contains($e->getMessage(), 'books');
}
check($nonSysBlockedBooks, 'guard negtest: server containing non-system DB "books" is rejected');
$nonSysBlockedTest = false;
try {
    ext_review_check_server_databases(['information_schema', 'mysql', 'test']);
} catch (RuntimeException $e) {
    $nonSysBlockedTest = str_contains($e->getMessage(), '非系統資料庫') && str_contains($e->getMessage(), 'test');
}
check($nonSysBlockedTest, 'guard negtest: server containing non-system DB "test" is rejected');

// 退版檔全欄比對 SQL 擷取與 NULL-safe BINARY <=> 結構確認（確保 5 個可空文字欄皆不再使用三值邏輯 =）
$extractedCompareSql = ext_review_extract_rollback_compare_sql($rbSql);
check(
    str_contains($extractedCompareSql, 'BINARY s.video_id      <=> BINARY v.video_id')
    && str_contains($extractedCompareSql, 'BINARY s.summary       <=> BINARY v.summary')
    && str_contains($extractedCompareSql, 'BINARY s.submitted_by  <=> BINARY v.submitted_by')
    && str_contains($extractedCompareSql, 'BINARY s.reviewed_by   <=> BINARY v.reviewed_by')
    && str_contains($extractedCompareSql, 'BINARY s.reject_reason <=> BINARY v.reject_reason')
    && !str_contains($extractedCompareSql, 'OR BINARY'),
    'rollback SOP SQL: all 5 nullable text columns use NULL-safe BINARY <=> BINARY (no 3-valued =)'
);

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

// 目標庫已有資料表與資料 → 走完整 try/finally 路徑驗證：守衛拒絕執行、finally 不觸發刪庫、資料 100% 留存
$populatedGuardPdo = new PDO('sqlite::memory:');
$populatedGuardPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$populatedGuardPdo->exec('CREATE TABLE book_external_reviews (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
$populatedGuardPdo->exec("INSERT INTO book_external_reviews (id, title) VALUES (1, '正式資料不可刪除')");
$rejectedPopulated = false;
$guardPassedSim = false;
$dropCalledInFinally = false;
try {
    ext_review_assert_empty_isolated_db($populatedGuardPdo, EXT_REVIEWS_TEMP_DB_PREFIX . '20270102_000000_abcd1234');
    $guardPassedSim = true;
} catch (RuntimeException $e) {
    $rejectedPopulated = str_contains($e->getMessage(), '已存在資料表');
} finally {
    if ($guardPassedSim) {
        $dropCalledInFinally = true;
    }
}
check(
    $rejectedPopulated
    && !$dropCalledInFinally
    && (int) $populatedGuardPdo->query('SELECT COUNT(*) FROM book_external_reviews')->fetchColumn() === 1
    && $populatedGuardPdo->query('SELECT title FROM book_external_reviews WHERE id = 1')->fetchColumn() === '正式資料不可刪除',
    'guard negtest: populated DB rejected and finally skips DROP leaving existing data intact'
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

// 10e. 隔離 MariaDB 10.11 實跑（CI service container 或本機受限隔離實例）：
//      必須同時具備本機 DSN（無 dbname）與 EXT_REVIEWS_TEST_MYSQL_ALLOW_EPHEMERAL=1。
//      涵蓋：守衛拒跑且 finally 絕不刪庫（既有庫＋建庫後併發寫入兩條完整路徑）、
//      information_schema.innodb_trx 偵測閒置未提交交易、實跑 mysqldump（umask 077／0700／0600／sha256）
//      → 隔離庫匯入 → 依主鍵逐筆比對全部 16 欄位 → 刻意損壞單一欄位反證必抓出 → 正式回退 → 恢復全欄驗證。
$mysqlRequired = trim((string) (getenv('EXT_REVIEWS_TEST_MYSQL_REQUIRED') ?: '')) === '1';
$mysqlDsn = getenv('EXT_REVIEWS_TEST_MYSQL_DSN');
if ($mysqlRequired && (!is_string($mysqlDsn) || trim($mysqlDsn) === '')) {
    throw new RuntimeException('拒絕靜默略過：已設定 EXT_REVIEWS_TEST_MYSQL_REQUIRED=1 但缺少 EXT_REVIEWS_TEST_MYSQL_DSN');
}
if (is_string($mysqlDsn) && trim($mysqlDsn) !== '') {
    $allowFlag = (string) (getenv('EXT_REVIEWS_TEST_MYSQL_ALLOW_EPHEMERAL') ?: '');
    $dsnCheck = ext_review_validate_test_mysql_dsn($mysqlDsn, $allowFlag);
    if (!$dsnCheck['ok']) {
        throw new RuntimeException($dsnCheck['reason'] ?? '無效的 MariaDB 測試 DSN');
    }
    $mysqlUser = (string) (getenv('EXT_REVIEWS_TEST_MYSQL_USER') ?: '');
    $mysqlPass = (string) (getenv('EXT_REVIEWS_TEST_MYSQL_PASS') ?: '');
    $pdoOpts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $mpdo = new PDO($mysqlDsn, $mysqlUser, $mysqlPass, $pdoOpts);

    // 10e-0. 連線後第一道伺服器級空實例守衛：只要有任何系統庫以外的資料庫，立刻停下、不建也不刪
    ext_review_assert_ephemeral_mariadb_server($mpdo);
    check(true, 'mariadb server guard: fresh CI MariaDB instance contains only system schemas');

    // 10e-0b. 伺服器級空實例守衛實測反證：在隔離實例暫建一個模擬正式庫，確認守衛立刻拒絕且不建不刪、資料 100% 留存
    $fakeProdDb = 'books_fake_prod_sentinel_' . bin2hex(random_bytes(4));
    $mpdo->exec("CREATE DATABASE `{$fakeProdDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $mpdo->exec("CREATE TABLE `{$fakeProdDb}`.books (book_id INT PRIMARY KEY, title VARCHAR(100) NOT NULL) ENGINE=InnoDB");
        $mpdo->exec("INSERT INTO `{$fakeProdDb}`.books (book_id, title) VALUES (1, '正式庫不可動')");
        $serverGuardRejected = false;
        try {
            ext_review_assert_ephemeral_mariadb_server($mpdo);
        } catch (RuntimeException $e) {
            $serverGuardRejected = str_contains($e->getMessage(), '非系統資料庫') && str_contains($e->getMessage(), $fakeProdDb);
        }
        $fakeProdAlive = (int) $mpdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '{$fakeProdDb}'")->fetchColumn();
        $fakeProdTitle = $fakeProdAlive === 1 ? (string) $mpdo->query("SELECT title FROM `{$fakeProdDb}`.books WHERE book_id = 1")->fetchColumn() : '';
        check(
            $serverGuardRejected && $fakeProdAlive === 1 && $fakeProdTitle === '正式庫不可動',
            'mariadb server guard E2E negtest: non-empty instance rejected before creating/dropping any DB'
        );
    } finally {
        $mpdo->exec("DROP DATABASE IF EXISTS `{$fakeProdDb}`");
    }
    ext_review_assert_ephemeral_mariadb_server($mpdo);

    // 10e-1. 完整守衛＋finally 不刪庫實測 A：目標庫已存在且有資料 → 拒絕、不刪庫、資料留存
    $sentDb1 = EXT_REVIEWS_TEMP_DB_PREFIX . 'sent1_' . bin2hex(random_bytes(4));
    $mpdo->exec("CREATE DATABASE `{$sentDb1}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $mpdo->exec("CREATE TABLE `{$sentDb1}`.precious_data (id INT PRIMARY KEY, note VARCHAR(100) NOT NULL) ENGINE=InnoDB");
        $mpdo->exec("INSERT INTO `{$sentDb1}`.precious_data (id, note) VALUES (1, '既有庫資料不可被刪')");
        $bodyRan1 = false;
        $caught1 = false;
        try {
            ext_review_run_isolated_mariadb_db($mpdo, $sentDb1, static function () use (&$bodyRan1): void {
                $bodyRan1 = true;
            });
        } catch (RuntimeException $e) {
            $caught1 = str_contains($e->getMessage(), '已存在');
        }
        $stillExists1 = (int) $mpdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '{$sentDb1}'")->fetchColumn();
        $stillNote1 = $stillExists1 === 1 ? (string) $mpdo->query("SELECT note FROM `{$sentDb1}`.precious_data WHERE id = 1")->fetchColumn() : '';
        check($caught1 && !$bodyRan1 && $stillExists1 === 1 && $stillNote1 === '既有庫資料不可被刪', 'mariadb guard E2E: preexisting DB rejected without dropping data in finally');
    } finally {
        $mpdo->exec("DROP DATABASE IF EXISTS `{$sentDb1}`");
    }

    // 10e-2. 完整守衛＋finally 不刪庫實測 B：建庫後、空庫檢查前被另一條連線寫入資料 → 守衛拒絕、finally 絕不刪庫、資料留存
    $sentDb2 = EXT_REVIEWS_TEMP_DB_PREFIX . 'sent2_' . bin2hex(random_bytes(4));
    try {
        $bodyRan2 = false;
        $caught2 = false;
        try {
            ext_review_run_isolated_mariadb_db(
                $mpdo,
                $sentDb2,
                static function () use (&$bodyRan2): void {
                    $bodyRan2 = true;
                },
                static function (PDO $unused, string $dbName) use ($mysqlDsn, $mysqlUser, $mysqlPass, $pdoOpts): void {
                    $otherConn = new PDO($mysqlDsn, $mysqlUser, $mysqlPass, $pdoOpts);
                    $otherConn->exec("CREATE TABLE `{$dbName}`.concurrent_data (id INT PRIMARY KEY, note VARCHAR(100) NOT NULL) ENGINE=InnoDB");
                    $otherConn->exec("INSERT INTO `{$dbName}`.concurrent_data (id, note) VALUES (1, '併發寫入資料不可被刪')");
                }
            );
        } catch (RuntimeException $e) {
            $caught2 = str_contains($e->getMessage(), '已存在資料表');
        }
        $stillExists2 = (int) $mpdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '{$sentDb2}'")->fetchColumn();
        $stillNote2 = $stillExists2 === 1 ? (string) $mpdo->query("SELECT note FROM `{$sentDb2}`.concurrent_data WHERE id = 1")->fetchColumn() : '';
        check($caught2 && !$bodyRan2 && $stillExists2 === 1 && $stillNote2 === '併發寫入資料不可被刪', 'mariadb guard E2E: race-populated DB rejected and finally DOES NOT drop DB');
    } finally {
        $mpdo->exec("DROP DATABASE IF EXISTS `{$sentDb2}`");
    }

    // 10e-3. 真實退版 SOP 全流程：建表重跑 → innodb_trx 閒置交易偵測 → 私有目錄 mysqldump → 隔離庫匯入 → 16 欄全欄比對 → 刻意損壞反證 → 刪表 → 恢復驗證
    $srcDb    = EXT_REVIEWS_TEMP_DB_PREFIX . 'src_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $verifyDb = EXT_REVIEWS_TEMP_DB_PREFIX . 'ver_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $setupBaseTables = static function (PDO $db): void {
        $db->exec('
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
    };

    ext_review_run_isolated_mariadb_db($mpdo, $srcDb, static function (PDO $mpdo, string $srcDb) use (
        $verifyDb, $setupBaseTables, $migSql, $rbSql, $t1, $dsnCheck, $mysqlDsn, $mysqlUser, $mysqlPass, $pdoOpts
    ): void {
        $setupBaseTables($mpdo);

        // 首次建表 + 同版冪等重跑
        ext_review_exec_sql_script($mpdo, $migSql);
        ext_review_exec_sql_script($mpdo, $migSql);
        check(ext_review_table_exists($mpdo) === true, 'mariadb: migration create + idempotent rerun');
        check((int) $mpdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1, 'mariadb: schema_migrations has 1 row');

        // 寫入三筆資料（pending / approved / rejected）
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

        // 驗證 SOP 步驟 1：information_schema.innodb_trx 能抓出另一條連線已開啟但閒置未提交的交易
        $trxConn = new PDO($mysqlDsn, $mysqlUser, $mysqlPass, $pdoOpts);
        $trxThreadId = (int) $trxConn->query('SELECT CONNECTION_ID()')->fetchColumn();
        $trxConn->exec("USE `{$srcDb}`");
        $trxConn->beginTransaction();
        $trxConn->exec("UPDATE book_external_reviews SET summary = '閒置未送出交易' WHERE id = " . (int) $mP['data']['id']);
        $stTrx = $mpdo->prepare('SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = ?');
        $stTrx->execute([$trxThreadId]);
        $openTrxMine = (int) $stTrx->fetchColumn();
        $openTrxOther = (int) $mpdo->query('SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_mysql_thread_id <> CONNECTION_ID()')->fetchColumn();
        check($openTrxMine === 1 && $openTrxOther >= 1, 'mariadb SOP step1: information_schema.innodb_trx detects idle uncommitted transaction');
        $trxConn->rollBack();
        $trxConn = null;
        usleep(150000); // InnoDB trx_i_s_cache 預設快取 100ms，等待逾時以讀取即時 innodb_trx 狀態
        $stTrx->execute([$trxThreadId]);
        $afterTrxMine = (int) $stTrx->fetchColumn();
        check($afterTrxMine === 0, 'mariadb SOP step1: information_schema.innodb_trx returns 0 for that connection after rollback');

        // 驗證 SOP 步驟 2～3：實跑 mariadb-dump／mysqldump、umask 077 受限權限、sha256、隔離庫還原與主鍵 16 欄逐筆比對＋損壞反證
        $dumpBin  = ext_review_find_bin(['mariadb-dump', 'mysqldump']);
        $mysqlBin = ext_review_find_bin(['mariadb', 'mysql']);
        check($dumpBin !== null && $mysqlBin !== null, 'mariadb SOP: dump & client CLI tools available');
        if ($dumpBin === null || $mysqlBin === null) {
            return;
        }

        $cliConnArgs = [];
        if (($dsnCheck['unix_socket'] ?? '') !== '') {
            $cliConnArgs[] = '--socket=' . $dsnCheck['unix_socket'];
        } else {
            $cliConnArgs[] = '--protocol=TCP';
            $cliConnArgs[] = '--host=' . ($dsnCheck['host'] ?? '127.0.0.1');
            $cliConnArgs[] = '--port=' . (string) ($dsnCheck['port'] ?? 3306);
        }
        if ($mysqlUser !== '') {
            $cliConnArgs[] = '--user=' . $mysqlUser;
        }
        $cliEnv = $mysqlPass !== '' ? ['MYSQL_PWD' => $mysqlPass] : [];
        $sslArgs = str_contains(basename($dumpBin), 'mariadb') ? ['--skip-ssl'] : ['--ssl-mode=DISABLED'];
        $clientSslArgs = str_contains(basename($mysqlBin), 'mariadb') ? ['--skip-ssl'] : ['--ssl-mode=DISABLED'];

        $oldUmask = umask(0077);
        $privDir = sys_get_temp_dir() . '/priv_ber_bak_' . bin2hex(random_bytes(6));
        mkdir($privDir, 0700, true);
        chmod($privDir, 0700);
        $bakFile = $privDir . '/bak_book_external_reviews.sql';
        try {
            $dumpCmd = array_merge([$dumpBin], $cliConnArgs, $sslArgs, ['--single-transaction', '--quick', $srcDb, 'book_external_reviews']);
            $dumpRes = ext_review_run_cli($dumpCmd, null, $cliEnv);
            check($dumpRes['code'] === 0 && str_contains($dumpRes['stdout'], 'CREATE TABLE `book_external_reviews`'), 'mariadb SOP step2: real mysqldump succeeds');
            file_put_contents($bakFile, $dumpRes['stdout']);
            chmod($bakFile, 0600);
            $dirMode = fileperms($privDir) & 0777;
            $fileMode = fileperms($bakFile) & 0777;
            $bakSha = hash_file('sha256', $bakFile);
            check($dirMode === 0700 && $fileMode === 0600 && is_string($bakSha) && strlen($bakSha) === 64, 'mariadb SOP step2: private backup dir 0700, file 0600, sha256 computed');

            // 在第二座隔離暫存庫匯入真實備份檔並直接執行退版檔 _rollback.sql 步驟 3 同一段 SQL 進行全 16 欄比對＋四項刻意損壞反證（含雙向 NULL／非 NULL）
            ext_review_run_isolated_mariadb_db($mpdo, $verifyDb, static function (PDO $mpdo, string $verifyDb) use (
                $srcDb, $setupBaseTables, $mysqlBin, $cliConnArgs, $clientSslArgs, $cliEnv, $bakFile, $bakSha, $migSql, $rbSql, $mP, $mA, $mR
            ): void {
                $setupBaseTables($mpdo);
                check(hash_file('sha256', $bakFile) === $bakSha, 'mariadb SOP step3: backup sha256 verified before restore');

                $restoreCmd = array_merge([$mysqlBin], $cliConnArgs, $clientSslArgs, [$verifyDb]);
                $restoreRes = ext_review_run_cli($restoreCmd, (string) file_get_contents($bakFile), $cliEnv);
                check($restoreRes['code'] === 0, 'mariadb SOP step3: real backup SQL imports cleanly into isolated verify DB');

                $cmpOk = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check(
                    $cmpOk['src_cnt'] === 3
                    && $cmpOk['verify_cnt'] === 3
                    && $cmpOk['missing_in_verify'] === 0
                    && $cmpOk['extra_in_verify'] === 0
                    && $cmpOk['diff_cols'] === 0,
                    'mariadb SOP step3: exact _rollback.sql query passes PK row-by-row all-16-column comparison (0 missing, 0 extra, 0 diff)'
                );

                // 刻意損壞反證 1（有值對 NULL）：來源 reviewed_by='mira@ccnda.org'、備份變為 NULL → BINARY <=> BINARY 必抓出 diff_cols = 1
                $mpdo->exec("UPDATE `{$verifyDb}`.book_external_reviews SET reviewed_by = NULL WHERE id = " . (int) $mA['data']['id']);
                $cmpNull1 = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check(
                    $cmpNull1['src_cnt'] === 3 && $cmpNull1['verify_cnt'] === 3 && $cmpNull1['diff_cols'] === 1,
                    'mariadb SOP step3 negtest (non-NULL vs NULL): src reviewed_by non-NULL vs verify NULL caught (diff_cols=1)'
                );

                // 刻意損壞反證 2（NULL 對有值）：來源 article video_id IS NULL、備份變為非空字串 → BINARY <=> BINARY 必抓出（累計 diff_cols = 2）
                $mpdo->exec("UPDATE `{$verifyDb}`.book_external_reviews SET video_id = 'dQw4w9WgXcQ' WHERE id = " . (int) $mP['data']['id']);
                $cmpNull2 = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check(
                    $cmpNull2['src_cnt'] === 3 && $cmpNull2['verify_cnt'] === 3 && $cmpNull2['diff_cols'] === 2,
                    'mariadb SOP step3 negtest (NULL vs non-NULL): src video_id NULL vs verify non-NULL caught (diff_cols=2)'
                );

                // 刻意損壞反證 3（非空不同）：篡改單一非空值（筆數、狀態分布、非空計數全部不變），重匯後單獨測必抓出 diff_cols = 1
                $restoreReset = ext_review_run_cli($restoreCmd, (string) file_get_contents($bakFile), $cliEnv);
                check($restoreReset['code'] === 0 && ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql)['diff_cols'] === 0, 'mariadb SOP step3: verify DB reset before value/whitespace negtests');
                $mpdo->exec("UPDATE `{$verifyDb}`.book_external_reviews SET reviewed_by = 'corrupted@ccnda.org' WHERE id = " . (int) $mA['data']['id']);
                $cmpCorrupt1 = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check(
                    $cmpCorrupt1['src_cnt'] === 3 && $cmpCorrupt1['verify_cnt'] === 3 && $cmpCorrupt1['diff_cols'] === 1,
                    'mariadb SOP step3 negtest: single mutated reviewed_by column caught (diff_cols=1 despite identical counts)'
                );

                // 刻意損壞反證 4（尾端空白）：退回原因尾端多一個空白（BINARY 精確比對必須抓出，累計 diff_cols = 2）
                $mpdo->exec("UPDATE `{$verifyDb}`.book_external_reviews SET reject_reason = '純廣告非書評 ' WHERE id = " . (int) $mR['data']['id']);
                $cmpCorrupt2 = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check($cmpCorrupt2['diff_cols'] === 2, 'mariadb SOP step3 negtest: trailing whitespace in reject_reason caught by BINARY diff (diff_cols=2)');

                // 重匯乾淨備份讓 verifyDb 回到基準快照，再對 srcDb 執行真實回退與恢復
                $restoreClean = ext_review_run_cli($restoreCmd, (string) file_get_contents($bakFile), $cliEnv);
                check($restoreClean['code'] === 0 && ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql)['diff_cols'] === 0, 'mariadb SOP: verify DB re-synced to clean backup');

                // 步驟 4～5：於 srcDb 執行真實 _rollback.sql
                $mpdo->exec("USE `{$srcDb}`");
                ext_review_exec_sql_script($mpdo, $rbSql);
                check(ext_review_table_exists($mpdo) === false, 'mariadb SOP step4: rollback drops book_external_reviews');
                check((int) $mpdo->query("SELECT COUNT(*) FROM `{$srcDb}`.schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 0, 'mariadb SOP step5: rollback removes schema_migrations row');

                // 恢復步驟 2～4：重跑遷移 → 真實匯入備份檔 → 重跑遷移確認登記 → 與基準隔離庫逐筆全 16 欄比對
                ext_review_exec_sql_script($mpdo, $migSql);
                $recoverCmd = array_merge([$mysqlBin], $cliConnArgs, $clientSslArgs, [$srcDb]);
                $recoverRes = ext_review_run_cli($recoverCmd, (string) file_get_contents($bakFile), $cliEnv);
                check($recoverRes['code'] === 0, 'mariadb recovery: real backup SQL imports cleanly back into src DB');
                ext_review_exec_sql_script($mpdo, $migSql);

                $cmpRecovered = ext_review_compare_tables_all_cols($mpdo, $srcDb, $verifyDb, $rbSql);
                check(
                    ext_review_table_exists($mpdo) === true
                    && $cmpRecovered['src_cnt'] === 3
                    && $cmpRecovered['verify_cnt'] === 3
                    && $cmpRecovered['missing_in_verify'] === 0
                    && $cmpRecovered['extra_in_verify'] === 0
                    && $cmpRecovered['diff_cols'] === 0
                    && (int) $mpdo->query("SELECT COUNT(*) FROM `{$srcDb}`.schema_migrations WHERE version = '2026-12-26_book_external_reviews.sql'")->fetchColumn() === 1,
                    'mariadb recovery: restored src DB matches all 16 columns across all 3 rows + schema_migrations intact'
                );
            });
        } finally {
            umask($oldUmask);
            if (is_file($bakFile)) {
                unlink($bakFile);
            }
            if (is_dir($privDir)) {
                rmdir($privDir);
            }
        }
    });
    echo "MARIADB_TESTS_EXECUTED=1\n";
}

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
