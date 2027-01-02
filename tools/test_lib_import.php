<?php
declare(strict_types=1);
/**
 * import.php 小規則單元測試（不連資料庫）：php tools/test_lib_import.php [lib_import 路徑]
 * Asana 1221699693119906（hold 人名不建）、1221580339963112（Tecman 登記）、出版社欄去尾巴（小霏 12/23 清單）。
 * 陰性對照：拿舊版 lib 路徑當第一個參數跑，要紅。
 */
require $argv[1] ?? __DIR__ . '/lib_import.php';
require_once __DIR__ . '/lib_person.php';

$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }
function lines_of(array $rows, string $source): array {
    $fh = fopen('php://memory', 'w+');
    foreach ($rows as $r) fwrite($fh, (is_string($r) ? $r : json_encode($r, JSON_UNESCAPED_UNICODE)) . "\n");
    rewind($fh);
    $out = [];
    foreach (imp_lines($fh, $source) as $l) $out[] = json_decode(trim($l), true) ?? trim($l);
    return $out;
}

echo "── 登記表\n";
t('tecman 幣別 SGD', (SOURCE_CURRENCY['tecman'] ?? null) === 'SGD');
t('tecman 平台名跟 tecman_links.php／book_detail.php 一字不差',
  (SOURCE_PLATFORM['tecman'] ?? null) === 'Tecman 書房(新加坡)'
  && str_contains((string) file_get_contents(__DIR__ . '/tecman_links.php'), "const TECMAN_PLATFORM = 'Tecman 書房(新加坡)';")
  && str_contains((string) file_get_contents(dirname(__DIR__) . '/app/lib/book_detail.php'), "'tecman' => 'Tecman 書房(新加坡)'"));
t('每個收得進來的來源都有平台名（漏登 import 會中止）', array_diff(array_keys(SOURCE_CURRENCY), array_keys(SOURCE_PLATFORM)) === [],
  json_encode(array_values(array_diff(array_keys(SOURCE_CURRENCY), array_keys(SOURCE_PLATFORM)))));
t('既有來源幣別沒動（抽 4 個）', SOURCE_CURRENCY['logos'] === 'HKD' && SOURCE_CURRENCY['akow'] === 'USD'
  && SOURCE_CURRENCY['methodist'] === 'MYR' && SOURCE_CURRENCY['ccsg'] === 'SGD');
t('封面轉存清單有 tecman', str_contains((string) file_get_contents(__DIR__ . '/covers_to_r2.php'), "'ccsg', 'tecman'"));
echo "── 登記表：cciusa（休士頓證主，Asana 1221580746915272）\n";
t('cciusa 幣別 USD（--source=cciusa 進白名單）', (SOURCE_CURRENCY['cciusa'] ?? null) === 'USD');
t('cciusa 平台名「休士頓證主」跟 book_detail.php 一字不差',
  (SOURCE_PLATFORM['cciusa'] ?? null) === '休士頓證主'
  && str_contains((string) file_get_contents(dirname(__DIR__) . '/app/lib/book_detail.php'), "'cciusa' => '休士頓證主'"));
t('cciusa 排序、後台標籤、地區、封面轉存都登記了',
  str_contains((string) file_get_contents(dirname(__DIR__) . '/app/lib/book_detail.php'), "'cciusa' => 22, '休士頓證主' => 22")
  && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/admin/index.php'), "'cciusa' => '休士頓證主'")
  && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/api/index.php'), "'cciusa' => '美國'")
  && str_contains((string) file_get_contents(__DIR__ . '/covers_to_r2.php'), "'tecman', 'cciusa']"));
t('cciusa 簡體書購書連結「休士頓證主(簡體)」（小布 12/24 擋 1）',
  SOURCE_PLATFORM['cciusa'] . buy_variant_tag('cciusa', ['is_hans' => true], false) === '休士頓證主(簡體)');
t('　cciusa 繁體書不加標註', SOURCE_PLATFORM['cciusa'] . buy_variant_tag('cciusa', ['is_hans' => false], false) === '休士頓證主');
t('　書目頁排序「休士頓證主(簡體)」跟「休士頓證主」同位置',
  str_contains((string) file_get_contents(dirname(__DIR__) . '/app/lib/book_detail.php'), "'休士頓證主(簡體)' => 22"));
echo "── cciusa 電子書、同店重複網址（Asana 1221842255831721）\n";
if (function_exists('imp_dup_edition')) {
t('cciusa 官網分類「電子書」＝電子書', imp_is_ebook('cciusa', ['cat_names' => ['電子書']]) === true);
t('　別的分類、沒有分類都不是', !imp_is_ebook('cciusa', ['cat_names' => ['註釋解經']]) && !imp_is_ebook('cciusa', []));
t('　天恩、微讀照舊看 is_ebook；別家有 is_ebook 也不算', imp_is_ebook('grace', ['is_ebook' => true]) && imp_is_ebook('wdbook', ['is_ebook' => true])
  && !imp_is_ebook('grace', []) && !imp_is_ebook('campus', ['is_ebook' => true]) && !imp_is_ebook('grace', ['cat_names' => ['電子書']]));
t('　購書鈕標「休士頓證主(電子書)」，簡體照舊標簡體', buy_variant_tag('cciusa', [], true) === '(電子書)' && buy_variant_tag('cciusa', ['is_hans' => true], false) === '(簡體)');
t('　電子書有別的標註（variant_tag），「(電子書)」也一定在；紙本和別家照舊', buy_variant_tag('cciusa', ['variant_tag' => '修訂版'], true) === '(電子書)(修訂版)'
  && buy_variant_tag('cciusa', ['variant_tag' => '出版社：'], true) === '(電子書)' && buy_variant_tag('cciusa', ['variant_tag' => '修訂版'], false) === '(修訂版)'
  && buy_variant_tag('grace', ['variant_tag' => '修訂版'], true) === '(修訂版)');
t('　書目頁排序認得「休士頓證主(電子書)」', str_contains((string) file_get_contents(dirname(__DIR__) . '/app/lib/book_detail.php'), "'休士頓證主(電子書)' => 22"));
$K = fn(bool $e = false, bool $h = false) => imp_edition_key('9789622080942', $e, $h);
$S = ['c9789622080942' => 7]; $E = [$K() => 7];
t('貨號已有 → 略過', imp_dup_edition($S, $E, 'c9789622080942', $K()) === 'store');
t('新貨號、同 ISBN 同類型 → 先不匯', imp_dup_edition($S, $E, 'c9622080944', $K()) === 'isbn');
t('　沒有貨號也擋得到', imp_dup_edition($S, $E, null, $K()) === 'isbn');
t('　人看過放行', imp_dup_edition($S, $E, 'c9622080944', $K(), ['c9622080944']) === null);
t('　放行別的貨號沒有用', imp_dup_edition($S, $E, 'c9622080944', $K(), ['cX']) === 'isbn');
t('　放行不能蓋過「貨號已有」', imp_dup_edition($S, $E, 'c9789622080942', $K(), ['c9789622080942']) === 'store');
t('簡體電子書：站上那筆看不出繁簡，也要擋到', imp_edition_key('9789622080942', true, true) === imp_edition_key('9789622080942', true, false)
  && imp_edition_key('9789622080942', true, false) !== imp_edition_key('9789622080942', false, false));
t('該成功的：電子書版、簡體版、別的 ISBN、沒有 ISBN 都照匯', imp_dup_edition($S, $E, 'ce', $K(true)) === null && imp_dup_edition($S, $E, 'cs', $K(false, true)) === null
  && imp_dup_edition($S, $E, 'cz', imp_edition_key('9789628891528', false, false)) === null && imp_dup_edition($S, $E, 'cn', imp_edition_key(null, false, false)) === null);
} else t('有 imp_dup_edition()', false);
t('ccsg 不加簡體標註（is_hans 是頁面字形，繁體版也是 true）', buy_variant_tag('ccsg', ['is_hans' => true], false) === '');
t('既有規則不變：wdbook／methodist 簡體、grace 電子書、akow 正簡、variant_tag 優先',
  buy_variant_tag('wdbook', ['is_hans' => true], true) === '(簡體)'
  && buy_variant_tag('methodist', ['is_hans' => true], false) === '(簡體)'
  && buy_variant_tag('methodist', [], false) === ''
  && buy_variant_tag('grace', [], true) === '(電子書)' && buy_variant_tag('grace', [], false) === ''
  && buy_variant_tag('akow', ['script' => 'hans'], false) === '(簡體)' && buy_variant_tag('akow', [], false) === '(正體)'
  && buy_variant_tag('bappress', ['variant_tag' => ' 藍色 '], false) === '(藍色)');
t('import.php 用 buy_variant_tag、有 --isbn-only',
  str_contains((string) file_get_contents(__DIR__ . '/import.php'), '$platformName . buy_variant_tag($source, $raw, $isEbook)')
  && str_contains((string) file_get_contents(__DIR__ . '/import.php'), "if (\$isbnOnly && empty(\$m['isbn13']))"));
t('爬蟲 SOURCE 跟登記代碼一致', str_contains((string) file_get_contents(dirname(__DIR__) . '/crawler/cciusa_crawler.py'), 'SOURCE = "cciusa"'));

echo "── 同一個商品多列只取最新（tecman）\n";
$u1 = 'https://www.tecman.com.sg/product-page/a';
$u2 = 'https://www.tecman.com.sg/product-page/b';
$out = lines_of([
    ['source_url' => $u1, 'lastmod' => '2026-12-01', 'price_list' => '10'],
    ['source_url' => $u2, 'lastmod' => '2026-12-05', 'price_list' => '20'],
    ['source_url' => $u1, 'lastmod' => '2026-12-20', 'price_list' => '12'],
    ['source_url' => $u1, 'lastmod' => '2026-12-10', 'price_list' => '11'],
], 'tecman');
t('同網址三列只剩一列、取 lastmod 最大的', count($out) === 2 && $out[0]['price_list'] === '12', json_encode($out));
t('順序照網址第一次出現的位置', $out[0]['source_url'] === $u1 && $out[1]['source_url'] === $u2);
$out = lines_of([
    ['source_url' => $u1, 'lastmod' => '2026-12-01', 'price_list' => '10'],
    ['source_url' => $u1, 'lastmod' => '2026-12-01', 'price_list' => '10.5'],
], 'tecman');
t('同 lastmod 留後面那列', count($out) === 1 && $out[0]['price_list'] === '10.5', json_encode($out));
$out = lines_of([
    ['source_url' => $u1, 'lastmod' => '2026-12-20', 'price_list' => '20'],
    ['source_url' => $u1, 'lastmod' => '2026-12-3', 'price_list' => '3'],
], 'tecman');
t('lastmod 沒補零也比對（12-3 比 12-20 舊）', count($out) === 1 && $out[0]['price_list'] === '20', json_encode($out));
$out = lines_of([
    ['source_url' => $u1, 'lastmod' => '2026-12-20T01:00:00Z', 'price_list' => 'z'],
    ['source_url' => $u1, 'lastmod' => '2026-12-20T08:30:00+08:00', 'price_list' => 'tw'],
], 'tecman');
t('Z 與 +08:00 混用照時間比（+08:00 那列是 00:30Z，較舊）', count($out) === 1 && $out[0]['price_list'] === 'z', json_encode($out));
$out = lines_of(['不是 JSON', ['title' => '沒有網址'], ['source_url' => $u1, 'lastmod' => 'x']], 'tecman');
t('解析不了／沒網址的行照樣給（交呼叫端算無效）', count($out) === 3 && $out[0] === '不是 JSON');
$out = lines_of([
    ['source_url' => $u1, 'lastmod' => '2026-12-01'],
    ['source_url' => $u1, 'lastmod' => '2026-12-20'],
], 'campus');
t('別的來源原樣一行一行給（行為不變）', count($out) === 2 && $out[0]['lastmod'] === '2026-12-01');

echo "── 沒有中文書名只准 ISBN 合併\n";
t('needs_zh_title、ISBN 命中 → 匯', imp_nozh_skip(['needs_zh_title' => true], 'isbn') === false);
t('needs_zh_title、dry-run 同檔內 → 匯', imp_nozh_skip(['needs_zh_title' => true], 'infile') === false);
t('needs_zh_title、沒比到 → 不匯', imp_nozh_skip(['needs_zh_title' => true], null) === true);
t('needs_zh_title、模糊比對 → 不匯', imp_nozh_skip(['needs_zh_title' => true], 'fuzzy') === true);
t('needs_zh_title、書名＋出版社 → 不匯', imp_nozh_skip(['needs_zh_title' => true], 'titlepub') === true);
t('有中文書名的新書照舊匯', imp_nozh_skip(['needs_zh_title' => false], null) === false && imp_nozh_skip([], null) === false);

echo "── hold 人名：站上沒有同名列就不建（跟 fix_person_names 一致）\n";
$hold = ['name' => '編輯:彭培剛法政牧師 出版:宗教教育中心', 'hold' => ['中段還有署名']];
t('hold、站上沒有 → skip_hold', imp_person_plan($hold, []) === 'skip_hold');
t('hold、站上已有同名 → link', imp_person_plan($hold, [$hold['name'] => 7]) === 'link');
t('沒 hold、站上沒有 → create', imp_person_plan(['name' => '梁家麟', 'hold' => []], []) === 'create');
t('沒 hold、站上已有 → link', imp_person_plan(['name' => '梁家麟', 'hold' => []], ['梁家麟' => 3]) === 'link');
t('舊呼叫端沒帶 hold 鍵 → 當沒 hold', imp_person_plan(['name' => '梁家麟'], []) === 'create');
// 小布 12/24：needs_zh_title 的拼音署名不建新人、只掛已有同名
t('needs_zh、站上沒有 → skip_nozh（不建拼音人名）', imp_person_plan(['name' => 'Tang Chong Rong', 'hold' => []], [], true) === 'skip_nozh');
t('needs_zh、站上已有同名 → link', imp_person_plan(['name' => '唐崇榮', 'hold' => []], ['唐崇榮' => 9], true) === 'link');
t('needs_zh 出版社：站上沒有 → 不掛', imp_pub_name('Tien Dao Publishing', ['天道書樓' => 1], true) === null);
t('needs_zh 出版社：站上已有 → 掛', imp_pub_name('天道書樓', ['天道書樓' => 1], true) === '天道書樓');
t('一般紀錄出版社照舊（站上沒有也掛、交後面建）', imp_pub_name('新出版社', [], false) === '新出版社');
t('import.php 第 2 步有帶 needsZh', substr_count((string) file_get_contents(__DIR__ . '/import.php'), 'imp_person_plan($a, $personMap, $needsZh)') === 2);
// 真的走 pn_split_names：hold 的那段要被擋下、正常的照建（import.php split_names 會把 hold 帶出來）
$segs = pn_split_names('王小明、編繪:小秀');   // 「編繪」不是角色詞 → 規則 hold
$plans = array_map(fn($a) => imp_person_plan(['name' => $a['name'], 'hold' => $a['hold']], []), $segs);
t('pn_split_names 實跑：有一段 hold 被擋、正常的照建',
  in_array('skip_hold', $plans, true) && in_array('create', $plans, true), json_encode([$segs, $plans], JSON_UNESCAPED_UNICODE));
t('import.php split_names 有把 hold 帶出來', (bool) preg_match("/'hold'\s*=>\s*\\\$a\['hold'\]/", (string) file_get_contents(__DIR__ . '/import.php')));

echo "── 出版社欄去掉書目尾巴（小霏 12/23 清單 63 家，全 methodist）\n";
$cases = [
    '群言出版社 出版時間 : 2014-01' => '群言出版社',
    '甘肅人民美術出版社 出版年： 2015 年 12 月' => '甘肅人民美術出版社',
    '上智文化事業 ISBN ： 9789866036972' => '上智文化事業',
    '保羅文化出版社 ISBN：9789866202407' => '保羅文化出版社',
    '上海辭書 出版時間：2021-04-01 印刷時間：2021-04-01 包裝：平裝' => '上海辭書',
    '中國市場出版社 副標題 : 孩子成長的7大能力培養指南 出版年 : 2019-10' => '中國市場出版社',
    '校園書房出版社 書系： BST 聖經信息系列 ISBN ： 9789861982229' => '校園書房出版社',
    '大象出版社 原作名 : Historia Ierosolimitana: History of the Journey to Jerusalem' => '大象出版社',
    '四川大學出版社 出版年月： 2012.11' => '四川大學出版社',
    '宗教文化出版社 出版時間:2017-05' => '宗教文化出版社',
    '雅歌 出版時間：2007' => '雅歌',
    '生活·讀書·新知三聯書店 出版年 : 2013-9' => '生活·讀書·新知三聯書店',
    "全形空白出版社\u{3000}出版年：2020" => '全形空白出版社',
    // 12/24 小布審清理 SQL 補的型（正式庫實例）
    '上海三聯書店 出版日： 2019/02/01 裝訂／' => '上海三聯書店',
    '華夏出版社 出版日：2024/01/11' => '華夏出版社',
    '平安基金會出版日期：2018-06-01' => '平安基金會',
    '道風山基督教叢林出 版日期： 2006 年 3 月' => '道風山基督教叢林',
    '華文出版社 裝訂／' => '華文出版社',
    '校園書房出版社 書號： 9786267233962' => '校園書房出版社',
    '香港路德會文字部 產品編號： 9789623943291' => '香港路德會文字部',
    '馬來西亞基督教衛理公會砂拉越華人年議會文字事業部 發行者：衛理福音書局' => '馬來西亞基督教衛理公會砂拉越華人年議會文字事業部',
    '某出版社 裝訂：平裝' => '某出版社',
    '某出版社 頁數∶ 320' => '某出版社',
];
// 12/24 小布審 PR #80:跨測試案例(與 tools/test_methodist_publisher.py 同一批)
$cases += [
    '群言出版社 印刷时间：2014-01' => '群言出版社',
    '新星出版社 出品方: 理想国' => '新星出版社',
    '某出版社 丛书名：新知文库' => '某出版社',
    '某出版社 叢書名：聖經研究' => '某出版社',
    '某出版社 出版年份：2014' => '某出版社',
    '某出版社 开度：16开' => '某出版社',
    '某出版社 isbn: 9787100000000' => '某出版社',
    '某出版社 ISBN13：9787100000000' => '某出版社',
    '某出版社 ISBN-13: 9787100000000' => '某出版社',
    "某出版社 定價\u{FE55}NT$300" => '某出版社',
    "某出版社\u{00A0}出版年：2020" => '某出版社',
    '某出版社 作者：某人' => '某出版社',
    '某出版社 尺寸：21cm' => '某出版社',
    // 小布審 be2e3d5:有空白時 出版社／出版 照剝;「裝訂／」簡體、字間空白
    '某書房 出版社：某出版社' => '某書房',
    '某書房 出版：突破' => '某書房',
    '某出版社 装订／' => '某出版社',
    '某出版社 裝 訂／' => '某出版社',
    '某出版社裝訂／' => '某出版社',
    '某出版社(台灣) 出版年：2020' => '某出版社(台灣)',
    '浸信會出版社貨號：B11R125分類：本社書籍, 新標點和合本' => '浸信會出版社',
];
// 共用標籤表:每個標籤接冒號都要切
foreach (preg_split('/\R/u', trim(file_get_contents(__DIR__ . '/pub_tail_labels.txt'))) as $lab) {
    if ($lab === '' || $lab[0] === '#') continue;
    $cases["某出版社 {$lab}：x"] = '某出版社';
}
foreach ($cases as $in => $want) {
    [$got, $cut] = imp_clean_publisher($in);
    t("「{$in}」→「{$want}」", $got === $want && $cut === true, "got={$got}");
}
foreach (['志德印刷', '校園書房出版社', 'Editor: Geoffrey W. Bromiley', '道聲出版社', 'ISBN出版社',
          '出版年：2020', '甲 出版年：2020', '中國 ISBN 中心',
          '研道社：聖經研究及應用中心', '人 光 出 版 社', '提攜文創(供應商:前程出版社)', '裝訂廠出版社',
          '出版日：2020', '某出版社 裝訂', 'Editors: E. P. Sanders et al.', '書號出版社', '甲書號：1',
          // 小布 12/24 誤砍探針(社名含標籤字、後面沒冒號)
          '中華福音神學院出版社', '天恩出版社', '主流出版', '中國出版年鑑社', '橄欖書系出版', '福音證主協會發行部',
          '基督教叢書社', '開度文化', '平定價書局', '出版日報社', '作者出版社', '中國ISBN中心', '出品方文化',
          // 小布審 be2e3d5 建議 1:沒空白的 出版社／出版／初版 不剝;標籤在括號裡不剝
          '道聲出版社：台北', '主流出版：主流', '中國基督教兩會出版：上海', '某書房初版：2010',
          '天道書樓(分類：神學)', '天道書樓（分類：神學）', '天道書樓 (分類：神學)'] as $keep) {
    [$got, $cut] = imp_clean_publisher($keep);
    t("不動「{$keep}」", $got === $keep && $cut === false, "got={$got}");
}
$shared = array_values(array_filter(preg_split('/\R/u', trim(file_get_contents(__DIR__ . '/pub_tail_labels.txt'))),
    fn($l) => $l !== '' && $l[0] !== '#'));
$mine = IMP_PUB_TAIL_LABELS;
sort($shared); sort($mine);
t('IMP_PUB_TAIL_LABELS 與 pub_tail_labels.txt 完全一致', $shared === $mine,
  '多:' . implode(',', array_diff($mine, $shared)) . ' 少:' . implode(',', array_diff($shared, $mine)));
t('null 照回 null', imp_clean_publisher(null) === [null, false]);

echo "── 爬蟲欄位別名（cciusa／ccsg 寫 publisher_raw、pub_date；2026-12-26）\n";
$a = imp_field_aliases(['publisher_raw' => '啟示', 'pub_date' => '2021-07']);
t('只有 publisher_raw → publisher 補上', ($a['publisher'] ?? null) === '啟示', json_encode($a, JSON_UNESCAPED_UNICODE));
t('只有 pub_date → publish_date 補上', ($a['publish_date'] ?? null) === '2021-07');
t('原別名欄位保留', ($a['publisher_raw'] ?? null) === '啟示' && ($a['pub_date'] ?? null) === '2021-07');
$a = imp_field_aliases(['publisher' => '天道書樓', 'publisher_raw' => 'Tien Dao Publishing House', 'publish_date' => '2020-01', 'pub_date' => '1999']);
t('兩個都有 → 照舊用正式欄位（ustiendao）', $a['publisher'] === '天道書樓' && $a['publish_date'] === '2020-01');
$a = imp_field_aliases(['publisher' => '', 'publisher_raw' => '校園', 'publish_date' => null, 'pub_date' => '2005-08']);
t('正式欄位空字串／null → 用別名', $a['publisher'] === '校園' && $a['publish_date'] === '2005-08');
$a = imp_field_aliases(['publisher_raw' => '  ', 'title' => 'x']);
t('別名只有空白 → 不補', !array_key_exists('publisher', $a) && !array_key_exists('publish_date', $a));
// import.php 真的有在 map_record() 一開頭呼叫（不呼叫的話上面全綠也沒用）
$src = (string) file_get_contents(__DIR__ . '/import.php');
t('import.php map_record() 有呼叫 imp_field_aliases()',
  (bool) preg_match('/function map_record\(string \$source, array \$r\): array\s*\{\s*\$r = imp_field_aliases\(\$r\);/u', $src));

echo "── 同書同角色已掛同一人（Asana 1221842905370390）\n";
t('括號原文名 vs 已掛中文名 → 重複', function_exists('pn_dup_on_book') && pn_dup_on_book('倪柝聲 (Watchman Nee)', ['倪柝聲']));
t('全形括號、間隔號不同 → 重複', function_exists('pn_dup_on_book') && pn_dup_on_book('羅斯．康貝 （Ross Campbell）', ['羅斯‧康貝']));
t('兩邊都有原文名、間隔號不同 → 重複', function_exists('pn_dup_on_book') && pn_dup_on_book('彼得・克里夫特 (Peter Kreeft)', ['彼得．克里夫特 (Peter Kreeft)']));
t('半形點 vs 全形點 → 重複', function_exists('pn_dup_on_book') && pn_dup_on_book('詹姆斯．道森 (James Dobson)', ['詹姆斯.道森']));
t('不同中文名 → 不算（魏威廉 vs 魏廉森，交人工）', function_exists('pn_dup_on_book') && !pn_dup_on_book('魏威廉 (G. I. Williamson)', ['魏廉森', '威廉森']));
t('一字不差同名 → 不在這裡擋（照舊走 link）', function_exists('pn_dup_on_book') && !pn_dup_on_book('倪柝聲', ['倪柝聲']));
t('沒有已掛的人 → 不算', function_exists('pn_dup_on_book') && !pn_dup_on_book('倪柝聲 (Watchman Nee)', []));
t('括號外剩一字 → 照原值比，不跟「約」撞', function_exists('pn_dup_on_book') && !pn_dup_on_book('約 (John Piper)', ['約']));
$cur = ["倪柝聲\tauthor" => 16899, "嚴彩琇\ttranslator" => 33574];
$want = ["倪柝聲\tauthor" => ['name' => '倪柝聲', 'role' => 'author'], "倪柝聲 (Watchman Nee)\tauthor" => ['name' => '倪柝聲 (Watchman Nee)', 'role' => 'author'],
         "嚴彩琇\ttranslator" => ['name' => '嚴彩琇', 'role' => 'translator']];
t('fix_person_names：已掛「倪柝聲」→ 不補「倪柝聲 (Watchman Nee)」', function_exists('pn_drop_same_person') && pn_drop_same_person(array_diff_key($want, $cur), $cur, $want) === []);
$want2 = ["詹姆斯．道森 (James Dobson)\tauthor" => ['name' => '詹姆斯．道森 (James Dobson)', 'role' => 'author'], "詹姆斯.道森\tauthor" => ['name' => '詹姆斯.道森', 'role' => 'author']];
t('fix_person_names：都沒掛 → 留最短的寫法', function_exists('pn_drop_same_person') && array_keys(pn_drop_same_person($want2, [], $want2)) === ["詹姆斯.道森\tauthor"]);
$want3 = ["倪柝聲 (Watchman Nee)\ttranslator" => ['name' => '倪柝聲 (Watchman Nee)', 'role' => 'translator']];
t('fix_person_names：不同角色不算同一列', function_exists('pn_drop_same_person') && count(pn_drop_same_person($want3, $cur, $want3)) === 1);
t('fix_person_names.php 補掛前有呼叫 pn_drop_same_person', str_contains((string) file_get_contents(__DIR__ . '/fix_person_names.php'), '$missing = pn_drop_same_person($missing, $cur, $want);'));
t('import.php 第 2 步有呼叫 pn_dup_on_book', str_contains((string) file_get_contents(__DIR__ . '/import.php'), 'pn_dup_on_book($a[\'name\'], $stDup->fetchAll(PDO::FETCH_COLUMN))'));

echo "\n通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
