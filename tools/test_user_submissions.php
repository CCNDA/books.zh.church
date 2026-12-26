<?php
declare(strict_types=1);

/**
 * 書目網 M2-5 會員補充建檔與書目異常回報＋後台審核單元與整合測試（SQLite :memory:；Asana 1221810890524224）。
 * 執行：php tools/test_user_submissions.php
 */

require_once dirname(__DIR__) . '/app/lib/user_submissions.php';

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
    CREATE TABLE members (
        member_id INTEGER PRIMARY KEY AUTOINCREMENT,
        sso_id INTEGER NOT NULL UNIQUE,
        name TEXT NOT NULL,
        avatar_url TEXT NULL,
        created_at TEXT NOT NULL,
        last_login_at TEXT NOT NULL
    );
    CREATE TABLE books (
        book_id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        subtitle TEXT NULL,
        original_title TEXT NULL,
        author TEXT NULL,
        translator TEXT NULL,
        publisher TEXT NULL,
        publish_date TEXT NULL,
        isbn13 TEXT NULL,
        isbn10 TEXT NULL,
        page_count INTEGER NULL,
        binding TEXT NULL,
        language TEXT NULL,
        cover_url TEXT NULL,
        summary TEXT NULL,
        buy_links TEXT NULL,
        extra TEXT NULL,
        source TEXT NULL,
        is_published INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE user_submissions (
        submission_id INTEGER PRIMARY KEY AUTOINCREMENT,
        member_id INTEGER NOT NULL,
        submission_type TEXT NOT NULL,
        book_id INTEGER NULL,
        payload_json TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT \'pending\',
        reviewed_by TEXT NULL,
        reviewed_at TEXT NULL,
        review_note TEXT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
        FOREIGN KEY (book_id) REFERENCES books(book_id) ON DELETE SET NULL
    );
');

$pdo->exec("INSERT INTO members (member_id, sso_id, name, avatar_url, created_at, last_login_at) VALUES
    (1, 80001, '小熊讀者', 'https://example.org/a.png', '2026-12-01 10:00:00', '2026-12-26 08:00:00'),
    (2, 80002, '牧師乙', NULL, '2026-12-02 10:00:00', '2026-12-26 08:00:00')");
$pdo->exec("INSERT INTO books (book_id, title, author, publisher, isbn13, isbn10, is_published) VALUES
    (101, '認識神', '巴刻', '福音證主協會', '9789628998012', NULL, 1),
    (102, '已下架商品', '無', '測試社', NULL, NULL, 0),
    (103, '待合併書目', '作者甲', '出版社甲', NULL, NULL, 1)");

// ── 1. 建表與輔助函式 ──────────────────────────────────
check(submission_table_exists($pdo, 'user_submissions') === true, 'user_submissions table exists');
check(submission_table_exists($pdo, 'nonexistent_table_xyz') === false, 'nonexistent table returns false');
check(submission_parse_book_ref('12345') === 12345, 'parse numeric book ref');
check(submission_parse_book_ref('https://books.zh.church/book/42551') === 42551, 'parse book URL ref');
check(submission_parse_book_ref('https://books.ps194.net/book/88?x=1') === 88, 'parse book URL does not grab host digits');
check(submission_parse_book_ref('javascript:alert(1)') === 0, 'parse invalid ref returns 0');

// ── 2. URL 與 ISBN 驗證正反例 ──────────────────────────
$uOk1 = submission_clean_url('https://shop.campus.org.tw/ProductDetails.aspx?productID=000123');
$uOk2 = submission_clean_url('http://example.org/書籍/123');
check($uOk1['ok'] && $uOk1['url'] !== null, 'valid https URL passes');
check($uOk2['ok'] && $uOk2['url'] !== null, 'valid http URL with UTF-8 path passes');
check(submission_clean_url('')['ok'] && submission_clean_url('')['url'] === null, 'empty URL passes as null');

$badUrls = [
    'javascript:alert(1)',
    'JAVASCRIPT:alert(document.cookie)',
    'data:text/html,<script>alert(1)</script>',
    'vbscript:msgbox(1)',
    'ftp://example.org/book.pdf',
    '//evil.example.org/phish',
    'https://user:pass@example.org/a',
    'http://localhost/admin',
    'http://127.0.0.1/secret',
    'https://example.org/a"><script>alert(1)</script>',
    'https://example.org/has space',
    'https://example.org/' . str_repeat('a', 500),
];
$allBadUrlsBlocked = true;
foreach ($badUrls as $bu) {
    if (submission_clean_url($bu)['ok']) {
        $allBadUrlsBlocked = false;
        fwrite(STDERR, "  URL unexpectedly allowed: {$bu}\n");
    }
}
check($allBadUrlsBlocked, 'all illegal/XSS/SSRF URLs blocked');

$i13 = submission_clean_isbn('978-986-6674-49-5');
check($i13['ok'] && $i13['isbn'] === '9789866674495' && $i13['isbn13'] === '9789866674495' && $i13['isbn10'] === null, 'ISBN-13 with valid check digit normalized');
$i10Num = submission_clean_isbn('957-587-123-5');
check($i10Num['ok'] && $i10Num['isbn10'] === '9575871235' && $i10Num['isbn13'] === '9789575871239', 'ISBN-10 (numeric check digit) normalized and converted to ISBN-13');
$i10X = submission_clean_isbn('0-8044-2957-x');
check($i10X['ok'] && $i10X['isbn10'] === '080442957X' && $i10X['isbn13'] === '9780804429573', 'ISBN-10 (check digit X=10) normalized and converted to ISBN-13');
$i13Bad = submission_clean_isbn('978-986-6674-49-6');
check(!$i13Bad['ok'] && $i13Bad['message'] === 'ISBN 檢查碼不正確', 'ISBN-13 with bad check digit rejected');
$i10Bad1 = submission_clean_isbn('957-587-123-x');
check(!$i10Bad1['ok'] && $i10Bad1['message'] === 'ISBN 檢查碼不正確', 'ISBN-10 with bad check digit (wrong X) rejected');
$i10Bad2 = submission_clean_isbn('0-8044-2957-9');
check(!$i10Bad2['ok'] && $i10Bad2['message'] === 'ISBN 檢查碼不正確', 'ISBN-10 with bad check digit (wrong digit) rejected');
check(!submission_clean_isbn('12345')['ok'], 'too short ISBN rejected');
check(!submission_clean_isbn('978-abc-1234567')['ok'], 'non-numeric ISBN rejected');
check(!submission_clean_isbn('<script>alert(1)</script>')['ok'], 'XSS in ISBN rejected');

// ── 3. 白名單驗證正反例 ────────────────────────────────
$vNewOk = submission_validate_payload('new_book', [
    'title'          => '  天路歷程  ',
    'subtitle'       => '全譯本',
    'original_title' => "The Pilgrim's Progress",
    'author'         => '約翰・本仁',
    'translator'     => '譯者甲',
    'publisher'      => '校園書房出版社',
    'publish_date'   => '2026/5',
    'isbn'           => '978-986-198-999-0',
    'language'       => '繁體中文',
    'binding'        => '平裝',
    'page_count'     => '320',
    'source_url'     => 'https://shop.campus.org.tw/book/1',
    'cover_url'      => 'https://img.example.org/cover.jpg',
    'summary'        => "經典屬靈名著。\r\n值得細讀。",
    'note'           => '補充說明',
    'status'         => 'approved',       // 未知/特權欄位必須被白名單過濾
    'reviewed_by'    => 'hacker@evil.org', // 未知/特權欄位必須被白名單過濾
]);
check($vNewOk['ok'] && $vNewOk['payload']['title'] === '天路歷程' && $vNewOk['payload']['publish_date'] === '2026-05' && $vNewOk['payload']['page_count'] === 320,
    'valid new_book payload cleaned and normalized');
check(!array_key_exists('status', $vNewOk['payload']) && !array_key_exists('reviewed_by', $vNewOk['payload']),
    'unknown/privileged fields stripped by whitelist');

check(!submission_validate_payload('invalid_type', ['title' => 'A'])['ok'], 'unknown submission_type rejected');
check(!submission_validate_payload('new_book', ['title' => '', 'author' => 'A', 'publisher' => 'P'])['ok'], 'missing title rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => '', 'publisher' => 'P'])['ok'], 'missing author rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => ''])['ok'], 'missing publisher rejected');
check(!submission_validate_payload('new_book', ['title' => str_repeat('書', 256), 'author' => 'A', 'publisher' => 'P'])['ok'], 'title > 255 chars rejected');
check(submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => str_repeat('社', 100)])['ok'], 'publisher = 100 chars accepted (matches VARCHAR(100))');
$pub101 = submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => str_repeat('社', 101)]);
check(!$pub101['ok'] && ($pub101['code'] ?? '') === 'publisher_too_long', 'publisher > 100 chars rejected (prevents MariaDB 1406)');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'language' => '任意自訂語言'])['ok'], 'language outside whitelist rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'binding' => '任意裝訂'])['ok'], 'binding outside whitelist rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'page_count' => '0'])['ok'], 'page_count 0 rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'page_count' => '10001'])['ok'], 'page_count > 10000 rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'publish_date' => '2026-13'])['ok'], 'invalid publish_date month rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'publish_date' => '2026-02-30'])['ok'], 'invalid calendar date rejected');
check(!submission_validate_payload('new_book', ['title' => 'T', 'author' => 'A', 'publisher' => 'P', 'source_url' => 'javascript:alert(1)'])['ok'], 'javascript source_url rejected');

check(!submission_validate_payload('book_issue', ['issue_type' => 'unknown', 'description' => '這是一段足夠長的說明'])['ok'], 'unknown issue_type rejected');
check(!submission_validate_payload('book_issue', ['issue_type' => 'wrong_info', 'field_name' => '自訂欄位', 'description' => '這是一段足夠長的說明'])['ok'], 'field_name outside whitelist rejected');
check(!submission_validate_payload('book_issue', ['issue_type' => 'wrong_info', 'description' => '  少字 '])['ok'], 'description < 5 non-ws chars rejected');
check(!submission_validate_payload('book_issue', ['issue_type' => 'wrong_info', 'description' => str_repeat('錯', 1501)])['ok'], 'description > 1500 chars rejected');
check(!submission_validate_payload('book_issue', ['issue_type' => 'wrong_info', 'description' => '作者名稱拼寫有誤', 'reference_url' => 'data:text/html,hi'])['ok'], 'data: reference_url rejected');

// ── 4. 建立提報、防呆、防重複待審與限流 ────────────────
$t0 = 1798257600; // 2026-12-26 12:00:00+08

// 未登入／不存在會員 → 401
$rUnauth0 = submission_create($pdo, 0, 'new_book', null, ['title' => '書', 'author' => '作', 'publisher' => '社'], $t0);
$rUnauth9 = submission_create($pdo, 9999, 'new_book', null, ['title' => '書', 'author' => '作', 'publisher' => '社'], $t0);
check(!$rUnauth0['ok'] && $rUnauth0['status'] === 401 && !$rUnauth9['ok'] && $rUnauth9['status'] === 401, 'unauthenticated / nonexistent member rejected 401');

// book_issue 缺 book_id、找不到書、已下架書
$rNoBid = submission_create($pdo, 1, 'book_issue', null, ['issue_type' => 'wrong_info', 'description' => '這本書作者名字寫錯了'], $t0);
$rBadBid = submission_create($pdo, 1, 'book_issue', 9999, ['issue_type' => 'wrong_info', 'description' => '這本書作者名字寫錯了'], $t0);
$rUnpubBid = submission_create($pdo, 1, 'book_issue', 102, ['issue_type' => 'wrong_info', 'description' => '這本書作者名字寫錯了'], $t0);
check(!$rNoBid['ok'] && $rNoBid['status'] === 400, 'book_issue without book_id returns 400');
check(!$rBadBid['ok'] && $rBadBid['status'] === 404, 'book_issue on nonexistent book returns 404');
check(!$rUnpubBid['ok'] && $rUnpubBid['status'] === 404, 'book_issue on unpublished book returns 404');

// 錯誤 ISBN 檢查碼建立提報 → 422 bad_isbn「ISBN 檢查碼不正確」
$rBadIsbn13 = submission_create($pdo, 1, 'new_book', null, [
    'title' => '錯碼書13', 'author' => '作者', 'publisher' => '出版社', 'isbn' => '978-986-6674-49-6',
], $t0);
$rBadIsbn10 = submission_create($pdo, 1, 'new_book', null, [
    'title' => '錯碼書10', 'author' => '作者', 'publisher' => '出版社', 'isbn' => '957-587-123-x',
], $t0);
check(!$rBadIsbn13['ok'] && $rBadIsbn13['status'] === 422 && $rBadIsbn13['code'] === 'bad_isbn' && $rBadIsbn13['message'] === 'ISBN 檢查碼不正確',
    'submission_create rejects bad ISBN-13 check digit with 422');
check(!$rBadIsbn10['ok'] && $rBadIsbn10['status'] === 422 && $rBadIsbn10['code'] === 'bad_isbn' && $rBadIsbn10['message'] === 'ISBN 檢查碼不正確',
    'submission_create rejects bad ISBN-10 check digit with 422');

// new_book 若 ISBN 已存在於上架書目 → 409 book_already_exists
$rExistIsbn = submission_create($pdo, 1, 'new_book', null, [
    'title' => '認識神', 'author' => '巴刻', 'publisher' => '福音證主協會', 'isbn' => '978-962-8998-01-2',
], $t0);
check(!$rExistIsbn['ok'] && $rExistIsbn['status'] === 409 && $rExistIsbn['code'] === 'book_already_exists',
    'new_book with existing published ISBN returns 409 book_already_exists');

// 正常建立 new_book（含 XSS 字串確認安全入 JSON）
$rNew1 = submission_create($pdo, 1, 'new_book', 999, [
    'title'     => '天路歷程 <script>alert(1)</script>',
    'author'    => '約翰・本仁',
    'publisher' => '校園書房',
    'isbn'      => '978-986-198-999-0',
    'source_url' => 'https://shop.campus.org.tw/book/1',
], $t0);
check($rNew1['ok'] && $rNew1['status'] === 201 && $rNew1['data']['book_id'] === null && $rNew1['data']['status'] === 'pending',
    'new_book created with status=pending and forces book_id=null');
$sidNew1 = (int) $rNew1['data']['submission_id'];

// 同會員重複待審同書名+作者 或 同 ISBN → 409 duplicate_pending
$rDupNew1 = submission_create($pdo, 1, 'new_book', null, [
    'title' => '天路歷程 <script>alert(1)</script>', 'author' => '約翰・本仁', 'publisher' => '校園書房',
], $t0 + 10);
$rDupNewIsbn = submission_create($pdo, 1, 'new_book', null, [
    'title' => '不同書名', 'author' => '不同作者', 'publisher' => '某社', 'isbn' => '9789861989990',
], $t0 + 20);
check(!$rDupNew1['ok'] && $rDupNew1['status'] === 409 && $rDupNew1['code'] === 'duplicate_pending', 'duplicate pending new_book by title+author blocked 409');
check(!$rDupNewIsbn['ok'] && $rDupNewIsbn['status'] === 409 && $rDupNewIsbn['code'] === 'duplicate_pending', 'duplicate pending new_book by ISBN blocked 409');

// 正常建立 book_issue；同會員同書同類型重複待審擋 409；不同異常類型允許
$rIss1 = submission_create($pdo, 1, 'book_issue', 101, [
    'issue_type'      => 'wrong_info',
    'field_name'      => '出版社',
    'description'     => '出版社名稱有漏字，建議補全。',
    'suggested_value' => '香港福音證主協會',
    'reference_url'   => 'https://www.ccl.org.hk/book/101',
], $t0 + 30);
check($rIss1['ok'] && $rIss1['status'] === 201 && $rIss1['data']['book_id'] === 101, 'book_issue created');
$sidIss1 = (int) $rIss1['data']['submission_id'];

$rIssDup = submission_create($pdo, 1, 'book_issue', 101, [
    'issue_type'  => 'wrong_info',
    'description' => '再送一次同類型待審回報。',
], $t0 + 40);
check(!$rIssDup['ok'] && $rIssDup['status'] === 409 && $rIssDup['code'] === 'duplicate_pending', 'duplicate pending book_issue blocked 409');

$rIssDiff = submission_create($pdo, 1, 'book_issue', 101, [
    'issue_type'  => 'broken_link',
    'description' => '購書連結打開會顯示 404 頁面。',
], $t0 + 50);
check($rIssDiff['ok'] && $rIssDiff['status'] === 201, 'different issue_type on same book allowed');
$sidIss2 = (int) $rIssDiff['data']['submission_id'];

// 待審上限 maxPending 測試（會員 1 目前已有 3 筆待審，設上限 3 應回 429）
$rCap = submission_create($pdo, 1, 'book_issue', 103, [
    'issue_type'  => 'other',
    'description' => '測試待審上限是否生效。',
], $t0 + 60, 3);
check(!$rCap['ok'] && $rCap['status'] === 429 && $rCap['code'] === 'too_many_pending', 'maxPending cap enforced with 429');

// 檔案鎖滑動視窗限流測試
$rlDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_sub_rl_' . getmypid() . '_' . mt_rand(1000, 9999);
$rlAllOk = true;
for ($i = 0; $i < 3; $i++) {
    if (!submission_rate_limit(55, $rlDir, 20000 + $i, 3)) {
        $rlAllOk = false;
    }
}
check($rlAllOk, 'rate limit allows up to limit');
check(submission_rate_limit(55, $rlDir, 20010, 3) === false, 'rate limit blocks N+1th request');
check(submission_rate_limit(55, $rlDir, 20000 + SUBMISSION_RATE_WINDOW + 10, 3) === true, 'rate limit recovers after 1h window');
@unlink($rlDir . DIRECTORY_SEPARATOR . 'm_55.json');
@rmdir($rlDir);

// ── 5. 後台審核狀態機與草稿建立 ────────────────────────
// 無權限（空審核人）與非法決定
$revNoAdmin = submission_review($pdo, $sidIss1, 'approved', '', 'ok', false, $t0 + 100);
check(!$revNoAdmin['ok'] && $revNoAdmin['status'] === 403, 'empty reviewedBy rejected 403');
$revBadDec = submission_review($pdo, $sidIss1, 'deleted', 'admin@ccnda.org', 'x', false, $t0 + 100);
check(!$revBadDec['ok'] && $revBadDec['status'] === 400, 'invalid decision rejected 400');
$revNoNote = submission_review($pdo, $sidIss1, 'rejected', 'admin@ccnda.org', '   ', false, $t0 + 100);
check(!$revNoNote['ok'] && $revNoNote['status'] === 400 && $revNoNote['code'] === 'missing_note', 'reject without reason returns 400');
$revNotFound = submission_review($pdo, 99999, 'approved', 'admin@ccnda.org', '', false, $t0 + 100);
check(!$revNotFound['ok'] && $revNotFound['status'] === 404, 'nonexistent submission returns 404');

// 核准 book_issue
$revApproveIss = submission_review($pdo, $sidIss1, 'approved', 'mira@ccnda.org', '已修正出版社名稱，感謝回報！', false, $t0 + 120);
check($revApproveIss['ok'] && $revApproveIss['data']['status'] === 'approved' && $revApproveIss['data']['reviewed_by'] === 'mira@ccnda.org' && $revApproveIss['data']['reviewed_at'] !== null,
    'approving book_issue records reviewed_by/reviewed_at/review_note');

// 狀態機防重審：已核准不可再駁回或再核准
$revRe1 = submission_review($pdo, $sidIss1, 'rejected', 'admin@ccnda.org', '想改判', false, $t0 + 130);
$revRe2 = submission_review($pdo, $sidIss1, 'approved', 'admin@ccnda.org', '再核准', false, $t0 + 135);
check(!$revRe1['ok'] && $revRe1['status'] === 409 && $revRe1['code'] === 'already_reviewed', 'cannot reject already approved submission');
check(!$revRe2['ok'] && $revRe2['status'] === 409 && $revRe2['code'] === 'already_reviewed', 'cannot re-approve already approved submission');

// 駁回 new_book，確認防重審，且駁回後同一會員可重新提交該書
$revRejNew = submission_review($pdo, $sidNew1, 'rejected', 'mira@ccnda.org', '書名含有測試字元，請修正後重送', false, $t0 + 140);
check($revRejNew['ok'] && $revRejNew['data']['status'] === 'rejected', 'rejecting new_book with reason succeeds');
$revRejAgain = submission_review($pdo, $sidNew1, 'approved', 'mira@ccnda.org', '改核准', false, $t0 + 150);
check(!$revRejAgain['ok'] && $revRejAgain['status'] === 409 && $revRejAgain['code'] === 'already_reviewed', 'cannot re-review rejected submission');

// 駁回後會員重新提交同一本書 → 成功！再由後台核准並建立未公開草稿（is_published = 0）
$rNew2 = submission_create($pdo, 1, 'new_book', null, [
    'title'      => '天路歷程',
    'author'     => '約翰・本仁',
    'publisher'  => '校園書房',
    'isbn'       => '978-986-198-999-0',
    'page_count' => 320,
    'source_url' => 'https://shop.campus.org.tw/book/1',
    'cover_url'  => 'https://img.example.org/cover.jpg',
], $t0 + 160);
check($rNew2['ok'] && $rNew2['status'] === 201, 'resubmitting after rejection is allowed');
$sidNew2 = (int) $rNew2['data']['submission_id'];

$revDraft = submission_review($pdo, $sidNew2, 'approved', 'clara@ccnda.org', '已建立草稿待補齊分類', true, $t0 + 180);
$draftBookId = (int) ($revDraft['data']['book_id'] ?? 0);
check($revDraft['ok'] && $revDraft['data']['draft_created'] === true && $draftBookId > 0, 'approving new_book with createDraftBook creates draft');
$draftRow = $pdo->query("SELECT title, author, publisher, isbn13, cover_url, buy_links, source, is_published, extra FROM books WHERE book_id = {$draftBookId}")->fetch(PDO::FETCH_ASSOC);
check($draftRow && $draftRow['title'] === '天路歷程' && $draftRow['isbn13'] === '9789861989990' && $draftRow['source'] === 'user_submission' && (int) $draftRow['is_published'] === 0,
    'created draft book has is_published=0 (never auto-published) and source=user_submission');
check($draftRow && $draftRow['cover_url'] === null && json_decode((string) $draftRow['buy_links'], true) === [],
    'draft book does not hotlink member cover_url or promote source_url to primary buy_links');
$draftExtra = json_decode((string) ($draftRow['extra'] ?? ''), true);
$draftExtraJson = (string) ($draftRow['extra'] ?? '');
check(is_array($draftExtra) && ($draftExtra['user_submission']['submission_id'] ?? null) === $sidNew2
    && !array_key_exists('approved_by', $draftExtra['user_submission'] ?? [])
    && !array_key_exists('member_id', $draftExtra['user_submission'] ?? [])
    && !array_key_exists('note', $draftExtra['user_submission'] ?? [])
    && !str_contains($draftExtraJson, 'clara@ccnda.org'),
    'draft books.extra never stores reviewer email, member_id, or member note (safe for public book_detail API)');

// 舊資料若 payload 含超過 100 字出版社，核准建草稿亦截斷至 100 字以符合 books.publisher VARCHAR(100)
$pdo->prepare("INSERT INTO user_submissions (member_id, submission_type, book_id, payload_json, status, created_at, updated_at) VALUES (2, 'new_book', NULL, ?, 'pending', '2026-12-26 12:03:00', '2026-12-26 12:03:00')")
    ->execute([json_encode(['title' => '長出版社舊提報', 'author' => '作者', 'publisher' => str_repeat('社', 120)], JSON_UNESCAPED_UNICODE)]);
$sidLongPub = (int) $pdo->lastInsertId();
$revLongPub = submission_review($pdo, $sidLongPub, 'approved', 'clara@ccnda.org', '舊提報建草稿', true, $t0 + 185);
$longPubBookId = (int) ($revLongPub['data']['book_id'] ?? 0);
$longPubVal = $longPubBookId > 0 ? (string) $pdo->query("SELECT publisher FROM books WHERE book_id = {$longPubBookId}")->fetchColumn() : '';
check($revLongPub['ok'] && mb_strlen($longPubVal, 'UTF-8') === 100, 'draft INSERT truncates publisher to 100 chars (VARCHAR(100))');
// 刪除此測試列以維持後續待審／已核准筆數預期不變
$pdo->exec("DELETE FROM user_submissions WHERE submission_id = {$sidLongPub}");
$pdo->exec("DELETE FROM books WHERE book_id = {$longPubBookId}");

// ── 6. 前台與後台查詢、隱私與分頁 ──────────────────────
$m1List = submission_list_for_member($pdo, 1, 1, 10);
$m1Json = (string) json_encode($m1List, JSON_UNESCAPED_UNICODE);
check($m1List['counts']['total'] === 4 && $m1List['counts']['pending'] === 1 && $m1List['counts']['approved'] === 2 && $m1List['counts']['rejected'] === 1,
    'member list returns accurate status counts');
$m1HasNoReviewedByKey = true;
foreach ($m1List['items'] as $mItem) {
    if (array_key_exists('reviewed_by', $mItem)) {
        $m1HasNoReviewedByKey = false;
    }
}
check($m1HasNoReviewedByKey && !str_contains($m1Json, 'reviewed_by') && !str_contains($m1Json, 'mira@ccnda.org') && !str_contains($m1Json, 'clara@ccnda.org'),
    'member list items never contain reviewed_by key or reviewer admin email');

// 會員 2 建一筆與未公開草稿同 ISBN 的待審新書，驗證後台列表會提示 existing_draft_book
$rM2DraftDup = submission_create($pdo, 2, 'new_book', null, [
    'title' => '天路歷程（另一位會員也提報）', 'author' => '約翰・本仁', 'publisher' => '校園書房', 'isbn' => '978-986-198-999-0',
], $t0 + 190);
check($rM2DraftDup['ok'], 'member 2 can submit new_book matching unpublished draft');
$admPendingNew = submission_list_admin($pdo, 'pending', 'new_book', 1, 20);
check($admPendingNew['total'] === 1 && ($admPendingNew['items'][0]['existing_draft_book']['book_id'] ?? null) === $draftBookId,
    'admin list flags pending new_book matching existing unpublished draft ISBN');
// 駁回這筆測試用待審，維持後續待審數量預期不變
$revRejM2Draft = submission_review($pdo, (int) $rM2DraftDup['data']['submission_id'], 'rejected', 'clara@ccnda.org', '已有草稿', false, $t0 + 195);
check($revRejM2Draft['ok'], 'rejecting duplicate draft test submission succeeds');

// 會員 2 建一筆待審（針對書 103），測試後台列表篩選與分頁
$rM2 = submission_create($pdo, 2, 'book_issue', 103, [
    'issue_type'  => 'duplicate',
    'description' => '這本書跟站上另一本完全重複。',
], $t0 + 200);
check($rM2['ok'], 'member 2 submission created');
$sidM2Iss = (int) $rM2['data']['submission_id'];

check(submission_pending_count($pdo) === 2, 'pending count is 2');
$admPend = submission_list_admin($pdo, 'pending', null, 1, 1);
check($admPend['total'] === 2 && $admPend['pages'] === 2 && count($admPend['items']) === 1 && $admPend['items'][0]['submission_id'] === $sidIss2,
    'admin pending list paginates and orders oldest-first');
$admApprovedNew = submission_list_admin($pdo, 'approved', 'new_book', 1, 20);
check($admApprovedNew['total'] === 1 && $admApprovedNew['items'][0]['submission_id'] === $sidNew2 && $admApprovedNew['items'][0]['reviewed_by'] === 'clara@ccnda.org',
    'admin list filters by status + type and includes reviewed_by');

// ── 7. 外鍵約束行為（ON DELETE SET NULL / CASCADE）──────
// 刪除書籍 103 → 提報保留但 book_id 變 NULL（不會阻擋重複書合併）
$pdo->exec('DELETE FROM books WHERE book_id = 103');
$m2AfterDelBook = $pdo->query("SELECT book_id FROM user_submissions WHERE submission_id = {$sidM2Iss}")->fetch(PDO::FETCH_ASSOC);
check(is_array($m2AfterDelBook) && $m2AfterDelBook['book_id'] === null, 'deleting book sets user_submissions.book_id to NULL');

// 刪除會員 1 → 該會員提報全部 CASCADE 清除，會員 2 的 2 筆提報皆不受影響
$pdo->exec('DELETE FROM members WHERE member_id = 1');
check((int) $pdo->query('SELECT COUNT(*) FROM user_submissions WHERE member_id = 1')->fetchColumn() === 0, 'deleting member cascades user_submissions');
check((int) $pdo->query('SELECT COUNT(*) FROM user_submissions WHERE member_id = 2')->fetchColumn() === 2, 'other member submissions untouched');

// ── 8. 靜態安全與整合契約檢查 ──────────────────────────
$root = dirname(__DIR__);
$migSrc  = (string) file_get_contents($root . '/database/migrations/2026-12-26_user_submissions.sql');
$subSrc  = (string) file_get_contents($root . '/public/submit.php');
$admSrc  = (string) file_get_contents($root . '/public/admin/submissions.php');
$navSrc  = (string) file_get_contents($root . '/app/lib/admin_nav.php');
$bookSrc = (string) file_get_contents($root . '/public/book.php');
$meSrc   = (string) file_get_contents($root . '/public/me.php');

check(str_contains($migSrc, 'CREATE TABLE IF NOT EXISTS user_submissions')
    && str_contains($migSrc, 'idx_us_status_created')
    && str_contains($migSrc, 'idx_us_member_created')
    && str_contains($migSrc, 'idx_us_book_status')
    && str_contains($migSrc, 'ON DELETE CASCADE')
    && str_contains($migSrc, 'schema_migrations'),
    'migration has idempotent DDL, required indexes, cascade FK, and schema_migrations entry');

check(str_contains($subSrc, 'member_current()')
    && str_contains($subSrc, '/login.php?r=')
    && str_contains($subSrc, 'member_check_csrf()')
    && str_contains($subSrc, 'HTTP_ORIGIN')
    && str_contains($subSrc, 'submission_rate_limit')
    && str_contains($subSrc, 'Cache-Control: no-store')
    && str_contains($subSrc, 'ENT_QUOTES')
    && str_contains($subSrc, 'id="fPub" name="publisher" required maxlength="100"')
    && !str_contains($subSrc, 'reviewed_by'),
    'public/submit.php enforces auth, CSRF, origin, rate limit, no-store, escaping, publisher maxlength=100, and never exposes reviewed_by');

check(str_contains($admSrc, 'cf_access_user(')
    && str_contains($admSrc, "session_name('books_admin')")
    && str_contains($admSrc, 'hash_equals(')
    && str_contains($admSrc, 'HTTP_ORIGIN')
    && str_contains($admSrc, "admin_nav('submissions'")
    && str_contains($admSrc, 'ENT_QUOTES')
    && str_contains($admSrc, 'safe_url(')
    && str_contains($admSrc, 'submission_review(')
    && str_contains($admSrc, 'catch (Throwable $e)'),
    'public/admin/submissions.php enforces CF Access, admin session, CSRF, origin, nav, escaping, safe_url, try/catch, and review state machine');

check(str_contains($navSrc, "'submissions'") && str_contains($navSrc, '/admin/submissions.php') && str_contains($navSrc, '提報審核'),
    'app/lib/admin_nav.php registers 提報審核 nav item');

check(!str_contains($bookSrc, 'member_session') && !str_contains($bookSrc, 'member_current')
    && str_contains($bookSrc, '/submit.php?type=book_issue&amp;book_id=')
    && str_contains($bookSrc, '/submit.php?type=book_issue&book_id='),
    'public/book.php adds book_issue link without breaking cacheable HTML (no member_session)');

check(str_contains($meSrc, '/submit.php') && str_contains($meSrc, '我的提報與異常回報'),
    'public/me.php adds link to /submit.php');

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
