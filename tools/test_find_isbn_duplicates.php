<?php
declare(strict_types=1);
/**
 * lib_isbndup.php 的測試(2026-12-17,Asana 1221500958585605)。
 * 跑法:php tools/test_find_isbn_duplicates.php   全綠 exit 0
 */
require_once __DIR__ . '/lib_isbndup.php';

$fail = 0; $pass = 0;
function ok(bool $cond, string $what, string $got = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "  [FAIL] {$what}" . ($got !== '' ? "  實得:{$got}" : '') . "\n";
}
$m = fn(string $a, string $b) => implode('/', isbndup_title_match($a, $b));
$bk = fn(int $id, string $t, string $isbn, string $src, int $ed = 1, string $au = '') =>
    ['book_id' => $id, 'title' => $t, 'author' => $au, 'isbn13' => $isbn, 'source' => $src, 'ed_cnt' => $ed];

echo "== 書名比對 ==\n";
ok($m('神引導的祕訣', '神引導的祕訣') === '高/書名相同', '完全相同', $m('神引導的祕訣', '神引導的祕訣'));
ok($m('神、啟示、權威', '神.啟示.權威') === '高/書名相同', '只差標點 → 書名相同', $m('神、啟示、權威', '神.啟示.權威'));
ok($m('香港基督教會史（精裝）', '香港基督教會史') === '高/去括號後相同', '全形括號', $m('香港基督教會史（精裝）', '香港基督教會史'));
ok($m('禱告的力量(修訂版)', '禱告的力量【平裝】') === '高/去括號後相同', '半形括號對方括號');
ok($m('雅各--邁爾聖經人物傳', '邁爾聖經人物傳：雅各──神的王子以色列') === '人看/書名不同', '順序不同 → 人看', $m('雅各--邁爾聖經人物傳', '邁爾聖經人物傳：雅各──神的王子以色列'));
ok($m('以弗所書', '以弗所書卷四：在基督裏合一') === '高/一方包含另一方', '一方包含另一方');
ok($m('愛', '愛的真諦') === '人看/書名不同', '短的只有 1 個字不算包含', $m('愛', '愛的真諦'));
ok($m('神引導的祕訣', '神引導的秘訣') === '人看/書名不同', '異體字(祕／秘)交給人看');
ok($m('', '') === '人看/書名不同', '兩邊空書名 → 人看,不能當相同');
ok($m('（套書）', '（全集）') === '人看/書名不同', '只有括號、剝完是空的 → 人看', $m('（套書）', '（全集）'));
ok(isbndup_strip_brackets('外（內（巢）層）書') === '外書', '巢狀括號剝乾淨', isbndup_strip_brackets('外（內（巢）層）書'));

echo "== 分組 ==\n";
$books = [
    $bk(10, '甲書', '9780000000001', 'campus', 2), $bk(11, '甲書（平裝）', '9780000000001', 'logos', 5),   // 跨來源、去括號相同;11 版本多當主檔
    $bk(20, '乙', '9780000000002', 'logos'),       $bk(21, '丙', '9780000000002', 'logos'),               // 同來源 → 排除
    $bk(30, 'X1', '9780000000003', 'logos'),       $bk(31, 'X1', '9780000000003', 'logos'), $bk(32, 'X1', '9780000000003', 'elim'),  // 3 本含同來源 → 整組排除
    $bk(40, '丁之書', '9780000000004', 'elim'),     $bk(41, '完全不一樣', '9780000000004', 'campus'),        // 書名不同 → 人看
    $bk(50, '單本', '9780000000005', 'campus'),                                                              // 只有一本,不算
    $bk(60, '無號', '', 'campus'),                 $bk(61, '無號', '', 'logos'),                             // 沒 ISBN,不算
    $bk(70, '戊', '9780000000007', 'a'), $bk(71, '戊', '9780000000007', 'b'), $bk(72, '戊（精）', '9780000000007', 'c'),  // 3 本跨來源 → 兩列
];
['rows' => $rows, 'stat' => $s] = isbndup_build($books);
ok($s['groups'] === 5, '撞號 5 組(單本、無號不算)', (string) $s['groups']);
ok($s['g2'] === 3 && $s['g3plus'] === 2, '2 本 3 組、3 本 2 組', "{$s['g2']}/{$s['g3plus']}");
ok($s['same_source'] === 2 && $s['same_source_books'] === 5, '同來源排除 2 組 5 本(含 3 本那組)', "{$s['same_source']}/{$s['same_source_books']}");
ok($s['cross'] === 3, '跨來源 3 組', (string) $s['cross']);
ok(count($rows) === 4, '清單 4 列(2 本組各 1 列、3 本組 2 列)', (string) count($rows));
ok($s['高'] === 3 && $s['人看'] === 1, '高 3、人看 1', "{$s['高']}/{$s['人看']}");
$byDup = [];
foreach ($rows as $r) $byDup[$r[3]] = $r;
ok(isset($byDup[10]) && $byDup[10][5] === 11, '版本多的當主檔:10 併入 11', isset($byDup[10]) ? (string) $byDup[10][5] : '沒有 10');
ok(isset($byDup[10]) && $byDup[10][0] === '併入' && $byDup[10][2] === '去括號後相同', '高信心預填「併入」');
ok(isset($byDup[41]) && $byDup[41][0] === '' && $byDup[41][1] === '人看' && $byDup[41][5] === 40, '書名不同留白(版本一樣多 → id 小的 40 當主檔)');
ok(!isset($byDup[20]) && !isset($byDup[21]) && !isset($byDup[30]) && !isset($byDup[31]) && !isset($byDup[32]), '同來源的書都不在清單裡');
ok(isset($byDup[71], $byDup[72]) && $byDup[71][5] === 70 && $byDup[72][5] === 70, '3 本跨來源:版本一樣多 → id 小的 70 當主檔');
ok($rows[count($rows) - 1][1] === '人看', '排序:高在前、人看在後');
$dups = array_column($rows, 3);
ok(count($dups) === count(array_unique($dups)), '每本重複書只出現一次(--pairs 遇到重複會中止)');
ok(array_intersect($dups, array_column($rows, 5)) === [], '主檔不會同時是別列的重複書');

echo "== TSV 欄位與 --pairs 相容 ==\n";
$h = isbndup_header();
ok($h[0] !== '' && $h[3] === '重複id' && $h[5] === '主檔id', '第 4 欄重複id、第 6 欄主檔id(--pairs 讀 c[3]、c[5])');
ok(count($rows[0]) === count($h), '每列欄數跟標題列一樣', count($rows[0]) . '/' . count($h));

echo $fail ? "有 {$fail} 條不過(過 {$pass})\n" : "全部通過({$pass} 條)\n";
exit($fail ? 1 : 0);
