<?php
declare(strict_types=1);
/**
 * 列表頁分頁、參數驗證、sitemap lastmod 與列表頁展開單元測試（Asana 1221344504318212）
 * 不連資料庫，CI 直接執行。全過 exit 0；任一失敗 exit 1。
 * 用法：php tools/test_list_sitemap.php
 */
require dirname(__DIR__) . '/app/lib/list_helpers.php';

$ok = $bad = 0;
$check = static function (bool $cond, string $label, mixed $detail = null) use (&$ok, &$bad): void {
    if ($cond) {
        $ok++;
        echo "  ✓ {$label}\n";
    } else {
        $bad++;
        echo "  ✗ {$label}" . ($detail !== null ? '（實際 ' . var_export($detail, true) . '）' : '') . "\n";
    }
};

// 1. 每頁常數
$check(ENTITY_PAGE_BOOKS === 50, 'ENTITY_PAGE_BOOKS === 50', ENTITY_PAGE_BOOKS);

// 2. 正整數參數解析
$intCases = [
    [1, 1], ['1', 1], ['42', 42], [' 50 ', 50],
    [0, null], [-3, null], ['0', null], ['-1', null], ['01', null],
    ['12abc', null], ['abc', null], ['', null], ['   ', null],
    [null, null], [['1'], null], ['999999999999999999999999', null],
];
foreach ($intCases as [$in, $want]) {
    $got = entity_parse_positive_int($in);
    $check($got === $want, 'parse_positive_int(' . var_export($in, true) . ') → ' . var_export($want, true), $got);
}

// 3. 列表頁路徑與 canonical 網址
$check(entity_list_path('category', 3, 1) === '/category/3', '第 1 頁路徑不帶 ?page=1', entity_list_path('category', 3, 1));
$check(entity_list_path('category', 3, 2) === '/category/3?page=2', '第 2 頁路徑帶 ?page=2', entity_list_path('category', 3, 2));
$check(entity_list_url('person', 12, 1) === 'https://books.zh.church/person/12', 'person 第 1 頁 canonical');
$check(entity_list_url('publisher', 8, 3) === 'https://books.zh.church/publisher/8?page=3', 'publisher 第 3 頁 canonical');

// 4. 分頁邊界
$pg = entity_pagination(0, 1, 50);
$check($pg['total_pages'] === 1 && !$pg['out_of_range'] && $pg['prev_page'] === null && $pg['next_page'] === null, '0 本第 1 頁合法且無上下頁', $pg);

$pg = entity_pagination(0, 2, 50);
$check($pg['out_of_range'] === true, '0 本第 2 頁超界', $pg);

$pg = entity_pagination(50, 1, 50);
$check($pg['total_pages'] === 1 && $pg['offset'] === 0 && !$pg['out_of_range'] && $pg['next_page'] === null, '剛好 50 本為單頁', $pg);

$pg = entity_pagination(51, 1, 50);
$check($pg['total_pages'] === 2 && $pg['offset'] === 0 && $pg['prev_page'] === null && $pg['next_page'] === 2, '51 本第 1 頁有下一頁', $pg);

$pg = entity_pagination(51, 2, 50);
$check($pg['total_pages'] === 2 && $pg['offset'] === 50 && $pg['prev_page'] === 1 && $pg['next_page'] === null, '51 本第 2 頁有上一頁無下一頁', $pg);

$pg = entity_pagination(51, 3, 50);
$check($pg['out_of_range'] === true && $pg['prev_page'] === null && $pg['next_page'] === null, '51 本第 3 頁超界', $pg);

$pg = entity_pagination(120, 2, 50);
$check($pg['total_pages'] === 3 && $pg['offset'] === 50 && $pg['prev_page'] === 1 && $pg['next_page'] === 3, '120 本第 2 頁有上下頁', $pg);

$pg = entity_pagination(120, 0, 50);
$check($pg['out_of_range'] === true, '頁碼 0 判超界', $pg);

// 5. sitemap <lastmod> 格式化（UTC → Asia/Taipei）
$lmCases = [
    ['2026-12-16 10:00:00', '2026-12-16'],
    ['2026-12-16 22:30:00', '2026-12-17'], // UTC 22:30 = 台北隔天 06:30
    ['2026-12-16', '2026-12-16'],
    [null, null],
    ['', null],
    ['0000-00-00 00:00:00', null],
    ['2026-02-30', null],
    ['not-a-date', null],
];
foreach ($lmCases as [$in, $want]) {
    $got = sitemap_format_lastmod($in);
    $check($got === $want, 'sitemap_format_lastmod(' . var_export($in, true) . ') → ' . var_export($want, true), $got);
}

// 6. sitemap 列表頁展開
$expanded = sitemap_expand_list_urls('category', [
    ['id' => 1, 'book_count' => 0],
    ['id' => 2, 'book_count' => 50],
    ['id' => 3, 'book_count' => 51],
    ['id' => 4, 'book_count' => 101],
    ['id' => 0, 'book_count' => 10],
], 50);
$wantUrls = [
    'https://books.zh.church/category/2',
    'https://books.zh.church/category/3',
    'https://books.zh.church/category/3?page=2',
    'https://books.zh.church/category/4',
    'https://books.zh.church/category/4?page=2',
    'https://books.zh.church/category/4?page=3',
];
$check($expanded === $wantUrls, 'sitemap_expand_list_urls 展開分頁並略過 0 本', $expanded);

// 7. 靜態檔對齊檢查（防止路由、書頁連結遺漏）
$root = dirname(__DIR__);
$catPhp = file_get_contents($root . '/public/category.php') ?: '';
$check(str_contains($catPhp, "render_entity_page('category')"), 'public/category.php 呼叫 render_entity_page(category)');

$nginx = file_get_contents($root . '/deploy/nginx-books.conf') ?: '';
$check(str_contains($nginx, 'rewrite ^/category/(\d+)$ /category.php?id=$1 last;'), 'nginx 含 /category/<id> rewrite');
$check(str_contains($nginx, 'rewrite ^/person/(\d+)$ /person.php?id=$1 last;'), 'nginx 含 /person/<id> rewrite');
$check(str_contains($nginx, 'rewrite ^/publisher/(\d+)$ /publisher.php?id=$1 last;'), 'nginx 含 /publisher/<id> rewrite');

$bookPhp = file_get_contents($root . '/public/book.php') ?: '';
$check(!preg_match('#/\?(?:category|person|publisher)=#', $bookPhp), 'public/book.php 無殘留 /?category=、/?person=、/?publisher=');
$check(str_contains($bookPhp, '/category/') && str_contains($bookPhp, '/person/') && str_contains($bookPhp, '/publisher/'), 'public/book.php 已改指新列表頁路徑');

$entPage = file_get_contents($root . '/app/lib/entity_page.php') ?: '';
$check(!str_contains($entPage, '/person.php?id=') && !str_contains($entPage, '/publisher.php?id='), 'entity_page.php 無殘留舊 .php?id= 連結');

echo "\n" . ($bad ? "失敗 {$bad} 項" : "全綠：{$ok} 項通過") . "\n";
exit($bad ? 1 : 0);
