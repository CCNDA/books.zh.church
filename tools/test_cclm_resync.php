<?php
declare(strict_types=1);
/** 橄欖華宣對帳規則單元測試：php tools/test_cclm_resync.php [lib 路徑]（Asana 1221123310163357） */
require $argv[1] ?? __DIR__ . '/lib_cclm_resync.php';

$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }
function ed(int $book, string $url, ?string $isbn, ?string $store, ?string $av = null, ?array $links = null): array
{
    static $id = 0; $id++;
    return ['book_id' => $book, 'url' => $url, 'isbn13' => $isbn, 'store' => $store,
            'formats' => [1000 + $id => ['availability' => $av]], 'links' => $links ?? [2000 + $id => ['url' => $url]]];
}
function nw(string $slug, ?string $isbn, string $item): array { return ['source_url' => "https://www.cclm.com.tw/product/$slug/", 'isbn' => $isbn, 'item_no' => $item]; }
function ops(array $plan, string $type): array { return array_values(array_filter($plan['ops'], static fn ($o) => $o['type'] === $type)); }
/** 模擬寫入：用來測「套用後再算一次是 0 句」 */
function apply(array $eds, array $books, array $plan): array
{
    foreach ($plan['ops'] as $o) {
        if ($o['type'] === 'edition_url') $eds[$o['edition_id']]['url'] = $o['new'];
        if ($o['type'] === 'link_url') $eds[$o['edition_id']]['links'][$o['link_id']]['url'] = $o['new'];
        if ($o['type'] === 'availability') $eds[$o['edition_id']]['formats'][$o['format_id']]['availability'] = $o['new'];
        if ($o['type'] === 'book_links') $books[$o['book_id']] = $o['new'];
    }
    return [$eds, $books];
}
$OLD = 'https://www.cclm.com.tw/product/';

echo "1. ISBN\n";
t('13 碼檢查碼正確', cclm_isbn13('9786269317752') === '9786269317752');
t('有連字號', cclm_isbn13('978-626-93177-5-2') === '9786269317752');
t('13 碼檢查碼錯 → null', cclm_isbn13('9786269317753') === null);
t('471 條碼 → null', cclm_isbn13('4710000000001') === null);
t('ISBN-10 轉 13', cclm_isbn13('9622932010') === '9789622932012');
t('ISBN-10 檢查碼錯 → null', cclm_isbn13('9622932011') === null);
t('空的 → null', cclm_isbn13(null) === null && cclm_isbn13('') === null);

echo "2. 平面欄 buy_links 換網址\n";
$raw = '[{"platform":"campus","url":"https://shop.campus.org.tw/x?ProductID=1"},{"platform":"cclm","url":"' . $OLD . '5334"}]';
$sw = cclm_swap_buy_links($raw, [$OLD . '5334' => 'https://www.cclm.com.tw/product/%e7%a6%8f/']);
t('只換橄欖華宣那一個、別家不動、斜線與中文不跳脫', $sw === '[{"platform":"campus","url":"https://shop.campus.org.tw/x?ProductID=1"},{"platform":"cclm","url":"https://www.cclm.com.tw/product/%e7%a6%8f/"}]', (string) $sw);
t('沒有要換的 → null', cclm_swap_buy_links($raw, [$OLD . '9999' => 'x']) === null);
t('純字串的項目也換', cclm_swap_buy_links('["' . $OLD . '1"]', [$OLD . '1' => 'https://n/']) === '["https://n/"]');
t('壞掉的 JSON、空值 → null', cclm_swap_buy_links('{壞', [$OLD . '1' => 'x']) === null && cclm_swap_buy_links(null, []) === null);

echo "3. 對帳\n";
$news = [];
for ($i = 0; $i < 600; $i++) $news[] = nw("filler-$i", null, "F$i");            // 墊到 500 筆以上
$news[] = nw('a', '9786269317752', 'A1');      // 用 ISBN 對上 edition 1
$news[] = nw('b', null, 'B1');                 // 用貨號對上 edition 2
$news[] = nw('c', '9789622932012', 'C1');      // 貨號同、ISBN 不同 → 人審（edition 3）
$news[] = nw('d', null, 'D1');                 // 兩個 edition 搶（5、6）→ 人審
$news[] = nw('e1', null, 'E1'); $news[] = nw('e2', null, 'E1');   // 新站兩件同貨號 → 人審（edition 7）
$news[] = nw('g', null, 'G1');                 // edition 8 已經是新網址
$news[] = nw('h', '9789861984780', 'H9');      // edition 9：之前標過下架，現在用 ISBN 找得到
$eds = [
    1 => ed(10, $OLD . '1', '9786269317752', 'OLD-A'),
    2 => ed(20, $OLD . '2', null, 'B1'),
    3 => ed(30, $OLD . '3', '9786269833061', 'C1'),
    4 => ed(40, $OLD . '4', '9786269985296', 'Z9'),                 // 新站沒有 → 已下架
    5 => ed(50, $OLD . '5', null, 'D1'),
    6 => ed(60, $OLD . '6', null, 'D1'),
    7 => ed(70, $OLD . '7', null, 'E1'),
    8 => ed(80, 'https://www.cclm.com.tw/product/g/', null, 'G1'),
    9 => ed(90, $OLD . '9', '9789861984780', 'H1', 'Discontinued'),
    10 => ed(40, $OLD . '10', null, 'Z8', 'Discontinued'),          // 已經標過下架 → 不重複寫
    11 => ed(10, $OLD . '11', null, 'B9', null, [9001 => ['url' => 'https://別的網址/']]),   // 新站沒有；連結不是舊網址
];
$books = [10 => '[{"platform":"cclm","url":"' . $OLD . '1"},{"platform":"cclm","url":"' . $OLD . '11"}]',
          20 => null, 90 => '[{"platform":"cclm","url":"' . $OLD . '9"}]'];
$p = cclm_plan($news, $eds, $books, ['moved' => 3, 'gone' => 3]);
t('數字對 → 不停', $p['halt'] === null, (string) $p['halt']);
t('換新網址 3（ISBN 2、貨號 1）、已是新網址 1、已下架 3、人審 4', $p['stat']['moved'] === 3 && $p['stat']['by_isbn'] === 2 && $p['stat']['by_store'] === 1 && $p['stat']['already'] === 1 && $p['stat']['gone'] === 3 && count($p['review']) === 4, json_encode($p['stat']) . ' review ' . count($p['review']));
$eu = ops($p, 'edition_url');
t('edition 1、2、9 換網址，其他不換', array_column($eu, 'edition_id') === [1, 2, 9] && $eu[0]['new'] === 'https://www.cclm.com.tw/product/a/' && $eu[0]['old'] === $OLD . '1');
t('購買連結跟著換 3 個', count(ops($p, 'link_url')) === 3);
$bl = ops($p, 'book_links');
t('平面欄只改有值的兩本（10、90），20 是 NULL 不產生', array_column($bl, 'book_id') === [10, 90]);
t('書 10 只換對得上的那個網址，下架那個原樣留著', str_contains($bl[0]['new'], '/product/a/') && str_contains($bl[0]['new'], $OLD . '11') && !str_contains($bl[0]['new'], $OLD . '1"'));
$av = ops($p, 'availability');
$avBy = []; foreach ($av as $o) $avBy[$o['edition_id']] = $o['new'];
t('★ 新站沒有的（4、11）標 Discontinued；已經標過的（10）不重複寫', ($avBy[4] ?? 0) === 'Discontinued' && ($avBy[11] ?? 0) === 'Discontinued' && !array_key_exists(10, $avBy));
t('★ 之前標下架、現在找得到的（9）清回 NULL', array_key_exists(9, $avBy) && $avBy[9] === null);
t('★ 人審的（3、5、6、7）什麼都不動：不換網址、不標下架', !array_intersect([3, 5, 6, 7], array_column($p['ops'], 'edition_id')));
t('人審原因都有寫', count(array_filter($p['review'], static fn ($r) => $r['why'] !== '' && $r['new_url'] !== '')) === 4);
t('已是新網址的（8）沒有任何操作', !in_array(8, array_column($p['ops'], 'edition_id'), true));

echo "4. 冪等、異常閘\n";
[$eds2, $books2] = apply($eds, $books, $p);
$p2 = cclm_plan($news, $eds2, $books2, ['moved' => 0, 'gone' => 3]);
t('★ 套用後再算一次：0 句（換過的變成「已是新網址」4）', $p2['halt'] === null && $p2['ops'] === [] && $p2['stat']['already'] === 4, json_encode($p2['stat']) . ' ops ' . count($p2['ops']));
t('沒帶 --expect → 停、但試算數字照樣有', ($h = cclm_plan($news, $eds, $books))['halt'] !== null && $h['stat']['moved'] === 3);
t('帶的數字不一樣 → 停', cclm_plan($news, $eds, $books, ['moved' => 3, 'gone' => 2])['halt'] !== null && cclm_plan($news, $eds, $books, ['moved' => 4, 'gone' => 3])['halt'] !== null);
t('★ 新站清單太少（爬蟲沒抓完）→ 停，而且沒有任何操作（不會把全部標下架）', ($s = cclm_plan(array_slice($news, 600), $eds, $books, ['moved' => 3, 'gone' => 3]))['halt'] !== null && $s['ops'] === []);

echo "5. SQL 字串（ccnda-db-run 不收反斜線）\n";
$js = '[{"store":"橄欖","url":"https://www.cclm.com.tw/product/a\\/b/"}]';
t('★ 含 " 與 \\ 的 JSON 產出來沒有反斜線、沒有單引號以外的引號', !str_contains(cclm_sql_str($js), "\\") && !str_contains(cclm_sql_str($js), '"'));
t('十六進位轉回來一個位元組都不變', preg_match("/X'([0-9A-F]*)'/", cclm_sql_str($js), $mm) === 1 && hex2bin($mm[1]) === $js);
t("NULL 照舊是 NULL、空字串是 X''", cclm_sql_str(null) === 'NULL' && cclm_sql_str('') === "CONVERT(X'' USING utf8mb4)");

echo "\n結果：通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
