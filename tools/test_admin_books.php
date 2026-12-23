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
check(str_contains($pageSrc, 'seen_updated_at'), 'books.php carries optimistic lock seen_updated_at');
check(str_contains($navSrc, "'books'") && str_contains($navSrc, '/admin/books.php'), 'admin_nav includes /admin/books.php');

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
