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

// 3. admin_book_valid_publish_date
check(admin_book_valid_publish_date('') === true, 'empty publish_date valid');
check(admin_book_valid_publish_date('2025') === true, 'year publish_date valid');
check(admin_book_valid_publish_date('2025-06') === true, 'year-month publish_date valid');
check(admin_book_valid_publish_date('2024-02-29') === true, 'leap day valid');
check(admin_book_valid_publish_date('2025-02-29') === false, 'non-leap feb 29 invalid');
check(admin_book_valid_publish_date('2025-13') === false, 'month 13 invalid');
check(admin_book_valid_publish_date('1799') === false, 'year < 1800 invalid');
check(admin_book_valid_publish_date('2025/06/01') === false, 'slash format invalid');

// 4. admin_book_validate_fields：正常、空值轉 null、錯誤攔截
[$clean, $errs] = admin_book_validate_fields([
    'title'        => '  正反不合  ',
    'subtitle'     => '   ',
    'author'       => '周功和',
    'translator'   => '',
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
check($clean['translator'] === null, 'blank translator becomes null');
check($clean['category_id'] === 3, 'category_id cast to int');
check($clean['is_published'] === 0, 'is_published 0 preserved (delist)');

[, $errsMissing] = admin_book_validate_fields([
    'title'        => '   ',
    'publish_date' => '2025-02-30',
    'category_id'  => '999',
    'is_published' => '2',
], [1, 2, 3]);
check(count($errsMissing) === 4, 'catch missing title + bad date + bad category + bad is_published');

[, $errsLen] = admin_book_validate_fields([
    'title'        => str_repeat('書', 256),
    'publisher'    => str_repeat('社', 101),
    'keywords'     => str_repeat('詞', 501),
    'is_published' => '1',
], [1]);
check(count($errsLen) === 3, 'catch overlong title/publisher/keywords');

// 5. admin_book_diff_fields
$orig = [
    'title' => 'A', 'subtitle' => null, 'author' => '王', 'translator' => null,
    'publisher' => '校園', 'publish_date' => '2024', 'category_id' => '2',
    'language' => null, 'keywords' => null, 'summary' => null, 'is_published' => '1',
];
$same = [
    'title' => 'A', 'subtitle' => null, 'author' => '王', 'translator' => null,
    'publisher' => '校園', 'publish_date' => '2024', 'category_id' => 2,
    'language' => null, 'keywords' => null, 'summary' => null, 'is_published' => 1,
];
check(admin_book_diff_fields($orig, $same) === [], 'identical values produce empty diff');
$mod = $same;
$mod['title'] = 'B';
$mod['is_published'] = 0;
check(admin_book_diff_fields($orig, $mod) === ['title', 'is_published'], 'detect changed title and is_published');

// 6. admin_book_build_search_fields
[$sk, $st] = admin_book_build_search_fields(
    ['title' => '書名', 'author' => '作者', 'publisher' => '出版社', 'keywords' => '關鍵詞', 'isbn13' => '9789575878405', 'isbn10' => '9575878400', 'summary' => '長簡介'],
    '人名甲',
    '正規社',
    'STORE001'
);
check(str_contains($sk, '書名') && str_contains($sk, '9789575878405') && str_contains($sk, '9575878400') && str_contains($sk, 'STORE001') && !str_contains($sk, '長簡介'), 'search_key includes isbn13/isbn10/identifiers and excludes summary');
check(str_contains($st, '長簡介') && str_starts_with($st, $sk), 'search_text appends summary');
[$skLong,] = admin_book_build_search_fields(['title' => str_repeat('字', 2000)]);
check(mb_strlen($skLong, 'UTF-8') === ADMIN_BOOK_SEARCH_KEY_MAX, 'search_key capped at 1500 chars');

// 7. 靜態安全守衛：books.php 與 admin_books.php 不可有 DELETE FROM books，且須含登入／CSRF／Origin／CSP
$pageSrc = (string) file_get_contents(dirname(__DIR__) . '/public/admin/books.php');
$libSrc = (string) file_get_contents(dirname(__DIR__) . '/app/lib/admin_books.php');
$navSrc = (string) file_get_contents(dirname(__DIR__) . '/app/lib/admin_nav.php');
check(!preg_match('/DELETE\s+FROM\s+`?books`?\b/i', $pageSrc . $libSrc), 'no DELETE FROM books anywhere');
check(str_contains($pageSrc, 'cf_access_user('), 'books.php checks cf_access_user');
check(str_contains($pageSrc, 'hash_equals('), 'books.php checks CSRF with hash_equals');
check(str_contains($pageSrc, 'HTTP_ORIGIN'), 'books.php checks Origin header');
check(str_contains($pageSrc, 'Content-Security-Policy'), 'books.php sets CSP');
check(str_contains($pageSrc, 'Cache-Control: no-store'), 'books.php sets no-store');
check(str_contains($pageSrc, 'seen_updated_at'), 'books.php carries optimistic lock seen_updated_at');
check(str_contains($navSrc, "'books'") && str_contains($navSrc, '/admin/books.php'), 'admin_nav includes /admin/books.php');

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
