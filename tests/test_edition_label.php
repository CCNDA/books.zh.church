<?php
declare(strict_types=1);
// 版本列主文字空白時顯示來源名稱（Asana 1221429119431127）。用法：php tests/test_edition_label.php
// 不連資料庫：只測 app/lib/book_detail.php 的 edition_source_label()／edition_main_bits()。
require dirname(__DIR__) . '/app/lib/book_detail.php';

$fails = 0;
$check = static function (string $name, $got, $want) use (&$fails): void {
    $ok = $got === $want;
    $fails += $ok ? 0 : 1;
    echo ($ok ? 'OK  ' : 'NG  ') . $name . ($ok ? '' : '｜got=' . json_encode($got, JSON_UNESCAPED_UNICODE) . ' want=' . json_encode($want, JSON_UNESCAPED_UNICODE)) . "\n";
};

$blank = ['publisher_name' => null, 'publish_date' => null, 'edition_statement' => null, 'binding' => null, 'page_count' => null];

$check('Tecman 版本主文字空白 → 顯示來源名稱', edition_main_bits($blank + ['source' => 'tecman']), ['Tecman 書房(新加坡)']);
$check('天道北美版本主文字空白 → 顯示來源名稱', edition_main_bits($blank + ['source' => 'ustiendao']), ['天道北美網路書房']);
$check('已帶 source_label 時直接用', edition_main_bits($blank + ['source' => 'tecman', 'source_label' => '自訂名稱']), ['自訂名稱']);
$check('沒登記的來源 → 原代碼', edition_main_bits($blank + ['source' => 'newshop']), ['newshop']);
$check('沒有來源 → 仍為空（不亂補字）', edition_main_bits($blank + ['source' => null]), []);
$check('有出版社的一般版本不變（不加來源名稱）',
    edition_main_bits(['publisher_name' => '校園書房', 'publish_date' => '2020-05', 'edition_statement' => null,
        'binding' => '平裝', 'page_count' => 320, 'source' => 'campus']),
    ['校園書房', '2020-05', '平裝', '320 頁']);
$check('只有頁數也算有主文字', edition_main_bits(array_merge($blank, ['page_count' => 88, 'source' => 'tecman'])), ['88 頁']);
$check('edition_source_label 空字串 → null', edition_source_label(''), null);

echo $fails ? "{$fails} 項失敗\n" : "全部通過\n";
exit($fails ? 1 : 0);
