<?php
declare(strict_types=1);

/**
 * 後台書目編修單元與靜態安全檢查（不連資料庫；Asana 1218124616097280）。
 * 執行：php tools/test_admin_books.php
 */

require_once dirname(__DIR__) . '/app/lib/admin_books.php';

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

// 1. admin_book_parse_id：純數字、/book/ID、含主機數字網址、無效值
check(admin_book_parse_id('78386') === 78386, 'parse plain id');
check(admin_book_parse_id('  40501  ') === 40501, 'parse trimmed id');
check(admin_book_parse_id('https://books.zh.church/book/12345') === 12345, 'parse prod url');
check(admin_book_parse_id('https://books.ps194.net/book/987#top') === 987, 'parse dev url without grabbing host 194');
check(admin_book_parse_id('https://books.zh.church/book.php?id=555&ref=x') === 555, 'parse query id');
check(admin_book_parse_id('0') === 0, 'parse zero');
check(admin_book_parse_id('-5') === 0, 'parse negative');
check(admin_book_parse_id('聖靈的時代') === 0, 'parse non-id keyword');
check(admin_book_parse_id('123456789012') === 0, 'parse too long digits');

// 2. admin_book_like_escape
check(admin_book_like_escape('100%_a\\b') === '100\\%\\_a\\\\b', 'escape like wildcards');

// 3. admin_book_validate_fields：正常、空值轉 null、錯誤攔截，且忽略正規化四欄（author/translator/publisher/publish_date）
[$clean, $errs] = admin_book_validate_fields([
    'title'        => '  正反不合  ',
    'subtitle'     => '   ',
    'author'       => '周功和',
    'translator'   => '測試譯者',
    'publisher'    => '校園書房出版社',
    'publish_date' => '2025-06',
    'category_id'  => '3',
    'language'     => '繁體中文',
    'keywords'     => '現代;後現代',
    'summary'      => '簡介文字',
    'is_published' => '0',
], [1, 2, 3]);
check($errs === [], 'valid edit produces no errors');
check($clean['title'] === '正反不合', 'title trimmed');
check($clean['subtitle'] === null, 'blank subtitle becomes null');
check($clean['category_id'] === 3, 'category_id cast to int');
check($clean['is_published'] === 0, 'is_published 0 preserved (delist)');
check(!array_key_exists('author', $clean) && !array_key_exists('translator', $clean)
    && !array_key_exists('publisher', $clean) && !array_key_exists('publish_date', $clean),
    'normalized fields (author/translator/publisher/publish_date) are not editable in books.php');

[, $errsMissing] = admin_book_validate_fields([
    'title'        => '   ',
    'category_id'  => '999',
    'is_published' => '2',
], [1, 2, 3]);
check(count($errsMissing) === 3, 'catch missing title + bad category + bad is_published');

[, $errsLen] = admin_book_validate_fields([
    'title'        => str_repeat('書', 256),
    'language'     => str_repeat('語', 51),
    'keywords'     => str_repeat('詞', 501),
    'is_published' => '1',
], [1]);
check(count($errsLen) === 3, 'catch overlong title/language/keywords');

// 4. admin_book_diff_fields
$orig = [
    'title' => 'A', 'subtitle' => null, 'category_id' => '2',
    'language' => null, 'keywords' => null, 'summary' => null, 'is_published' => '1',
];
$same = [
    'title' => 'A', 'subtitle' => null, 'category_id' => 2,
    'language' => null, 'keywords' => null, 'summary' => null, 'is_published' => 1,
];
check(admin_book_diff_fields($orig, $same) === [], 'identical values produce empty diff');
$mod = $same;
$mod['title'] = 'B';
$mod['is_published'] = 0;
check(admin_book_diff_fields($orig, $mod) === ['title', 'is_published'], 'detect changed title and is_published');

// 5. admin_book_build_search_fields（對齊 tools/build_search_text.php：CONCAT_WS(' ', 完整 key, 完整 summary)）
[$sk, $st] = admin_book_build_search_fields(
    ['title' => '書名', 'author' => '作者', 'publisher' => '出版社', 'keywords' => '關鍵詞', 'isbn13' => '9789575878405', 'isbn10' => '9575878400', 'summary' => '長簡介'],
    '人名甲',
    '正規社',
    'STORE001'
);
check(str_contains($sk, '書名') && str_contains($sk, '9789575878405') && str_contains($sk, '9575878400') && str_contains($sk, 'STORE001') && !str_contains($sk, '長簡介'), 'search_key includes isbn13/isbn10/identifiers and excludes summary');
check($st === $sk . ' 長簡介', 'search_text joins full key and summary with single space (matching CONCAT_WS)');
$longKeyTitle = str_repeat('字', 1600) . 'KEYTAIL';
$longSummary = str_repeat('摘', 2500) . 'SUMTAIL';
[$skLong, $stLong] = admin_book_build_search_fields(['title' => $longKeyTitle, 'summary' => $longSummary]);
check(mb_strlen($skLong, 'UTF-8') === ADMIN_BOOK_SEARCH_KEY_MAX, 'search_key capped at 1500 chars');
check(str_contains($stLong, 'KEYTAIL') && str_contains($stLong, 'SUMTAIL') && $stLong === $skLong . mb_substr($longKeyTitle, ADMIN_BOOK_SEARCH_KEY_MAX, null, 'UTF-8') . ' ' . $longSummary, 'search_text keeps full untruncated key and full summary beyond 2000 chars');
[$skNoSum, $stNoSum] = admin_book_build_search_fields(['title' => '無摘要書', 'summary' => '   ']);
check($stNoSum === $skNoSum, 'search_text equals key when summary is blank');

// 6. 靜態安全與一致性守衛
$pageSrc = (string) file_get_contents(dirname(__DIR__) . '/public/admin/books.php');
$libSrc = (string) file_get_contents(dirname(__DIR__) . '/app/lib/admin_books.php');
$navSrc = (string) file_get_contents(dirname(__DIR__) . '/app/lib/admin_nav.php');
check(!preg_match('/DELETE\s+FROM\s+`?books`?\b/i', $pageSrc . $libSrc), 'no DELETE FROM books anywhere');
check(str_contains($libSrc, 'SET SESSION group_concat_max_len = 1000000'), 'admin_book_sync_search raises group_concat_max_len');
check(!preg_match('/name="(author|translator|publisher|publish_date)"/', $pageSrc), 'books.php form does not expose normalized flat columns as editable inputs');
check(str_contains($pageSrc, 'cf_access_user('), 'books.php checks cf_access_user');
check(str_contains($pageSrc, 'hash_equals('), 'books.php checks CSRF with hash_equals');
check(str_contains($pageSrc, 'HTTP_ORIGIN'), 'books.php checks Origin header');
check(str_contains($pageSrc, 'Content-Security-Policy'), 'books.php sets CSP');
check(str_contains($pageSrc, 'Cache-Control: no-store'), 'books.php sets no-store');
check(str_contains($pageSrc, 'admin_book_process_post_save('), 'books.php delegates POST save to admin_book_process_post_save');
check(str_contains($pageSrc, 'admin_book_build_form_state('), 'books.php derives form values/version/disabled state via admin_book_build_form_state');
check(!str_contains($pageSrc, "\$qs(\$_POST, 'seen_updated_at')"), 'books.php does not coerce missing seen_updated_at to empty string');
check(!str_contains($pageSrc, "\$postedSeenUpdatedAt !== '' ? \$postedSeenUpdatedAt : \$editing['updated_at']"), 'books.php never backfills latest updated_at onto failed POST form');
check(str_contains($pageSrc, '<fieldset class="edit-fields"<?= $saveDisabled ? \' disabled\' : \'\' ?>>')
    && str_contains($pageSrc, '<button type="submit" class="primary"<?= $saveDisabled ? \' disabled\' : \'\' ?>>儲存變更</button>'),
    'books.php disables edit fields and save button when saveDisabled is true');
check(str_contains($navSrc, "'books'") && str_contains($navSrc, '/admin/books.php'), 'admin_nav includes /admin/books.php');

// 7. 樂觀鎖實測（SQLite 記憶體庫）：模擬甲先改標題存檔後，乙送出「省略欄位」、「空值」、「過期版本」三種情況皆須拒收且原資料不變
check(extension_loaded('pdo_sqlite'), 'pdo_sqlite extension loaded for optimistic lock tests');
if (extension_loaded('pdo_sqlite')) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE categories (category_id INTEGER PRIMARY KEY, code TEXT, name TEXT, sort_order INTEGER)');
    $pdo->exec("INSERT INTO categories VALUES (1, 'A', '聖經研究', 1), (2, 'B', '靈修生活', 2)");
    $pdo->exec(
        'CREATE TABLE books (
            book_id INTEGER PRIMARY KEY,
            title TEXT NOT NULL,
            subtitle TEXT,
            original_title TEXT,
            author TEXT,
            translator TEXT,
            publisher TEXT,
            publish_date TEXT,
            isbn13 TEXT,
            isbn10 TEXT,
            category_id INTEGER,
            language TEXT,
            series TEXT,
            keywords TEXT,
            summary TEXT,
            source TEXT,
            is_published INTEGER NOT NULL DEFAULT 1,
            search_key TEXT,
            search_text TEXT,
            created_at TEXT,
            updated_at TEXT
        )'
    );
    $pdo->exec('CREATE TABLE book_search (book_id INTEGER PRIMARY KEY, search_key TEXT)');

    // 初始書目（甲、乙同時開啟時的版本為 2026-12-26 10:00:00）
    $oldVer = '2026-12-26 10:00:00';
    $newVer = '2026-12-26 10:05:00';
    $pdo->prepare(
        'INSERT INTO books (book_id, title, subtitle, category_id, language, keywords, summary, source, is_published, search_key, search_text, created_at, updated_at)
         VALUES (101, ?, NULL, 1, ?, ?, ?, ?, 1, ?, ?, ?, ?)'
    )->execute(['初始書名', '繁體中文', '測試', '初始摘要', 'manual', '初始書名', '初始書名 初始摘要', $oldVer, $oldVer]);
    $pdo->exec("INSERT INTO book_search (book_id, search_key) VALUES (101, '初始書名')");

    // 甲先修改標題並存檔（版本推進至 2026-12-26 10:05:00）
    $changedA = [];
    [$cleanA, $errsA, $seenA] = admin_book_process_post_save(
        $pdo,
        101,
        [
            'title'           => '甲改後的標題',
            'subtitle'        => '',
            'category_id'     => '1',
            'language'        => '繁體中文',
            'keywords'        => '測試',
            'summary'         => '初始摘要',
            'is_published'    => '1',
            'seen_updated_at' => $oldVer,
        ],
        [1, 2],
        'admin-a@ccnda.org',
        $changedA
    );
    check($errsA === [] && $changedA === ['title'] && $seenA === $oldVer, 'user A saves title with matching version');
    // 模擬 MariaDB ON UPDATE CURRENT_TIMESTAMP 推進 updated_at
    $pdo->prepare('UPDATE books SET updated_at = ? WHERE book_id = 101')->execute([$newVer]);

    $readBook = static function () use ($pdo): array {
        return $pdo->query('SELECT title, summary, updated_at, search_key, search_text FROM books WHERE book_id = 101')
            ->fetch(PDO::FETCH_ASSOC);
    };
    $snapshotAfterA = $readBook();
    check($snapshotAfterA['title'] === '甲改後的標題' && $snapshotAfterA['summary'] === '初始摘要', 'snapshot after user A matches expected');

    // 乙用舊表單（想改摘要並把書名蓋回「初始書名」）
    $basePostB = [
        'title'        => '初始書名',
        'subtitle'     => '',
        'category_id'  => '1',
        'language'     => '繁體中文',
        'keywords'     => '測試',
        'summary'      => '乙改寫的摘要',
        'is_published' => '1',
    ];

    // 情況 1：省略 seen_updated_at 欄位（POST 層＋lib 層＋錯誤頁回填第二次重送皆測）
    $changedOmit = [];
    [$cleanOmit, $errsOmit, $seenOmit] = admin_book_process_post_save($pdo, 101, $basePostB, [1, 2], 'admin-b@ccnda.org', $changedOmit);
    check($errsOmit !== [] && $changedOmit === [] && $seenOmit === null, 'omit seen_updated_at via POST handler is rejected');
    check($readBook() === $snapshotAfterA, 'omit seen_updated_at leaves book row completely unchanged');

    // 模擬缺版本被拒後錯誤頁回填與第二次重送（重現 c437cd0 複審發現的覆蓋漏洞）
    $editingLatest = admin_book_load($pdo, 101);
    check($editingLatest !== null && $editingLatest['updated_at'] === $newVer, 'admin_book_load fetches latest version after user A edit');
    $retryStateOmit = admin_book_build_form_state($editingLatest, $cleanOmit, $seenOmit, true);
    check($retryStateOmit['save_disabled'] === true && $retryStateOmit['require_reload'] === true, 'missing-version error page disables saving and requires reload');
    check($retryStateOmit['seen_updated_at'] === '' && $retryStateOmit['seen_updated_at'] !== $newVer, 'missing-version error page never backfills latest updated_at');
    $secondPostOmit = [
        'title'           => (string) $retryStateOmit['values']['title'],
        'subtitle'        => (string) ($retryStateOmit['values']['subtitle'] ?? ''),
        'category_id'     => (string) ($retryStateOmit['values']['category_id'] ?? ''),
        'language'        => (string) ($retryStateOmit['values']['language'] ?? ''),
        'keywords'        => (string) ($retryStateOmit['values']['keywords'] ?? ''),
        'summary'         => (string) ($retryStateOmit['values']['summary'] ?? ''),
        'is_published'    => (string) $retryStateOmit['values']['is_published'],
        'seen_updated_at' => $retryStateOmit['seen_updated_at'],
    ];
    $changedOmitRetry = [];
    [, $errsOmitRetry] = admin_book_process_post_save($pdo, 101, $secondPostOmit, [1, 2], 'admin-b@ccnda.org', $changedOmitRetry);
    check($errsOmitRetry !== [] && $changedOmitRetry === [], 'second submit from missing-version error page is still rejected');
    check($readBook() === $snapshotAfterA && $readBook()['title'] === '甲改後的標題', 'second submit after missing-version rejection never overwrites user A title');

    [$cleanB] = admin_book_validate_fields($basePostB, [1, 2]);
    $directNullErr = admin_book_save($pdo, 101, $cleanB, 'admin-b@ccnda.org', null);
    check($directNullErr !== null && $readBook() === $snapshotAfterA, 'direct admin_book_save with null seen_updated_at is rejected and unchanged');

    // 情況 2：空值 seen_updated_at（'' 與純空白 '   '；POST 層＋錯誤頁第二次重送＋lib 層皆測）
    foreach (['', '   '] as $blankVal) {
        $postBlank = $basePostB + ['seen_updated_at' => $blankVal];
        $changedBlank = [];
        [$cleanBlank, $errsBlank, $seenBlank] = admin_book_process_post_save($pdo, 101, $postBlank, [1, 2], 'admin-b@ccnda.org', $changedBlank);
        check($errsBlank !== [] && $changedBlank === [] && $seenBlank === null, "blank seen_updated_at (" . json_encode($blankVal) . ") via POST handler is rejected");
        check($readBook() === $snapshotAfterA, "blank seen_updated_at (" . json_encode($blankVal) . ") leaves book row unchanged");

        $retryStateBlank = admin_book_build_form_state($editingLatest, $cleanBlank, $seenBlank, true);
        check($retryStateBlank['save_disabled'] === true && $retryStateBlank['seen_updated_at'] === '', "blank error page (" . json_encode($blankVal) . ") disables saving without backfilling latest version");
        $secondPostBlank = $basePostB + ['seen_updated_at' => $retryStateBlank['seen_updated_at']];
        [, $errsBlankRetry] = admin_book_process_post_save($pdo, 101, $secondPostBlank, [1, 2], 'admin-b@ccnda.org');
        check($errsBlankRetry !== [] && $readBook() === $snapshotAfterA, "second submit from blank-version error page (" . json_encode($blankVal) . ") never overwrites user A title");

        $directBlankErr = admin_book_save($pdo, 101, $cleanB, 'admin-b@ccnda.org', $blankVal);
        check($directBlankErr !== null && $readBook() === $snapshotAfterA, "direct admin_book_save with blank (" . json_encode($blankVal) . ") is rejected and unchanged");
    }

    // 情況 3：過期版本 seen_updated_at（$oldVer；POST 層＋錯誤頁第二次重送＋lib 層皆測）
    $postStale = $basePostB + ['seen_updated_at' => $oldVer];
    $changedStale = [];
    [$cleanStale, $errsStale, $seenStale] = admin_book_process_post_save($pdo, 101, $postStale, [1, 2], 'admin-b@ccnda.org', $changedStale);
    check($errsStale !== [] && $changedStale === [] && $seenStale === $oldVer, 'stale seen_updated_at via POST handler is rejected');
    check($readBook() === $snapshotAfterA, 'stale seen_updated_at leaves book row completely unchanged');

    $retryStateStale = admin_book_build_form_state($editingLatest, $cleanStale, $seenStale, true);
    check($retryStateStale['save_disabled'] === true && $retryStateStale['seen_updated_at'] === $oldVer, 'stale-version error page disables saving and keeps old version');
    $secondPostStale = $basePostB + ['seen_updated_at' => $retryStateStale['seen_updated_at']];
    [, $errsStaleRetry] = admin_book_process_post_save($pdo, 101, $secondPostStale, [1, 2], 'admin-b@ccnda.org');
    check($errsStaleRetry !== [] && $readBook() === $snapshotAfterA, 'second submit from stale-version error page never overwrites user A title');

    $directStaleErr = admin_book_save($pdo, 101, $cleanB, 'admin-b@ccnda.org', $oldVer);
    check($directStaleErr !== null && $readBook() === $snapshotAfterA, 'direct admin_book_save with stale version is rejected and unchanged');

    // 情況 4（陽性對照）：乙點擊「重新載入最新內容」（GET）才恢復可編輯並拿到 $newVer；若僅其他欄位驗證錯仍允許修正再存
    $reloadedState = admin_book_build_form_state($editingLatest, null, null, false);
    check($reloadedState['save_disabled'] === false && $reloadedState['require_reload'] === false && $reloadedState['values']['title'] === '甲改後的標題' && $reloadedState['seen_updated_at'] === $newVer, 'GET reload restores editing with latest title and updated_at');

    $sameVerFieldErrState = admin_book_build_form_state($editingLatest, ['title' => '', 'is_published' => 1], $newVer, true);
    check($sameVerFieldErrState['save_disabled'] === false && $sameVerFieldErrState['seen_updated_at'] === $newVer, 'matching-version validation error keeps form editable');

    $postFresh = $basePostB;
    $postFresh['title'] = (string) $reloadedState['values']['title'];
    $postFresh['seen_updated_at'] = $reloadedState['seen_updated_at'];
    $changedFresh = [];
    [, $errsFresh] = admin_book_process_post_save($pdo, 101, $postFresh, [1, 2], 'admin-b@ccnda.org', $changedFresh);
    $afterFresh = $readBook();
    check($errsFresh === [] && $changedFresh === ['summary'], 'fresh seen_updated_at succeeds and records summary change');
    check($afterFresh['title'] === '甲改後的標題' && $afterFresh['summary'] === '乙改寫的摘要', 'fresh save preserves user A title and applies user B summary');
    check(str_contains((string) $afterFresh['search_text'], '乙改寫的摘要'), 'fresh save syncs search_text');
}

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
