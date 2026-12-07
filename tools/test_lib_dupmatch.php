<?php
declare(strict_types=1);
/**
 * lib_dupmatch.php 的測試(2026-11-24 加作者集合包含,Asana 1220592217365786)。
 * 跑法:php tools/test_lib_dupmatch.php   全綠 exit 0
 * 重點:找重複清單(setMatch=true)放寬;import.php 自動合併(setMatch=false)不變。
 */
require_once __DIR__ . '/lib_dupmatch.php';

$fail = 0; $pass = 0;
function ok(bool $cond, string $what, string $got = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "  [FAIL] {$what}" . ($got !== '' ? "  實得:{$got}" : '') . "\n";
}
$lv = fn(?string $a, ?string $b, bool $set, array $sa = ['x'], array $sb = ['y']) => dm_judge($a, $b, $sa, $sb, $set)[0];

echo "== 作者集合包含(找重複清單) ==\n";
ok($lv('John R. Kohlenberger、王正中', '王正中', true) === '高', '主檔累積別名:一邊的作者都在另一邊 → 高', $lv('John R. Kohlenberger、王正中', '王正中', true));
ok($lv('王正中', 'John R. Kohlenberger;王正中', true) === '高', '順序反過來也一樣');
ok($lv('賴特（N. T. Wright）', '湯姆．賴特、N. T. Wright', true) === '高', '括號裡的英文名也算一種寫法');
ok($lv('溫儒彬、王正中', '王正中', true) === '高', '多的那邊包含少的那邊(第一作者不同)');
ok($lv('溫儒彬、王正中', '張三、王正中', true) === '不併', '兩邊各有一位對不到 → 不併');
ok($lv('張三', '李四', true) === '不併', '完全不同 → 不併');
ok($lv('王', 'John、王小明', true) === '不併', '單字不算(太短)');
ok($lv('John R. Kohlenberger、王正中', '王正中', true, ['a'], ['a']) === '待判', '同一家書房 → 仍然待判');
ok($lv(null, '', true) === '待判', '兩邊都沒作者 → 待判');
ok(dm_judge('John R. Kohlenberger、王正中', '王正中', ['x'], ['y'], true)[1] === '一邊的作者都在另一邊的作者欄裡(主檔累積別名)', '理由寫清楚');

echo "== 身分詞不算作者(小布 11/24) ==\n";
ok($lv('張三（主編）', '李四（主編）', true) === '不併', '不同主編、括號都是「主編」→ 不併', $lv('張三（主編）', '李四（主編）', true));
ok($lv('王大明（編著）', '陳小華（編著）', true) === '不併', '不同編著者 → 不併');
ok($lv('甲乙丙 譯', '丁戊己 譯', true) === '不併', '結尾身分詞「譯」→ 不併');
ok($lv('John R. Kohlenberger、王正中（譯）', '王正中', true) === '高', '「王正中（譯）」去掉身分詞後還是王正中 → 高');
ok($lv('John R. Kohlenberger、王正中 譯', '王正中', true) === '高', '「王正中 譯」→ 王正中 → 高');
ok(dm_author_parts('（主編）') === [], '只有身分詞 → 沒有作者');

echo "== import.php 自動合併(setMatch=false)不變 ==\n";
ok($lv('John R. Kohlenberger、王正中', '王正中', false) === '不併', '不開集合比對 → 跟以前一樣不併');
ok($lv('賴特', '湯姆．賴特', false) === '高', '原本的「互相包含」照舊');
ok($lv('賴特（N. T. Wright）', '賴特', false) === '高', '原本的去括號照舊');
ok($lv('張三', '李四', false) === '不併', '不同作者照舊不併');

echo "\n== 書名鍵:版次詞移到最後(2026-12-07,Asana 1221227925748198) ==\n";
$same = fn(string $a, string $b) => dm_title_key($a) === dm_title_key($b);
foreach ([10, 11, 12] as $v) {
    ok($same("氧OXYGEN-靈修系列{$v}(修訂版)", "《氧Oxygen》靈修系列修訂版{$v}"), "bappress 氧 {$v} 冊:修訂版位置不同 → 同一本");
}
ok(!$same('氧OXYGEN-靈修系列10(修訂版)', '《氧Oxygen》靈修系列修訂版12'), '不同冊 → 不同', dm_title_key('氧OXYGEN-靈修系列10(修訂版)') . ' vs ' . dm_title_key('《氧Oxygen》靈修系列修訂版12'));
ok($same('新約導論：新約的時代背景、歷史及內容(增訂版)', '新約導論(增訂版)--新約的時代背景、歷史及內容'), '增訂版在中間或最後 → 同一本');
ok($same('團隊醫治：以團隊事奉帶來屬天的醫治（二版）', '團隊醫治(二版)--以團隊事奉帶來屬天的醫治'), '全形括號的二版 → 同一本');
ok(!$same('門徒天國王儲的訓練：馬太福音讀經(修訂版)', '門徒天國王儲的訓練：馬太福音讀經'), '有修訂版 vs 沒有 → 不同(不刪版次詞)');
ok(!$same('如何讀箴言', '如何讀箴言(二版)'), '初版 vs 二版 → 不同');
ok(!$same('先知書：文學特色、經文形成', '五經：文學特色、經文形成'), '冒號前不同 → 不同(不去書系前綴)');
ok(!$same('聖靈學校', 'MTS2：聖靈學校'), '書系前綴這組不靠規則(留人工)');
ok(dm_title_edition_last('全新修訂版聖經') === '聖經全新修訂版', '長的版次詞先比對,「全新修訂版」不會被拆成「新版」', dm_title_edition_last('全新修訂版聖經'));
ok(dm_title_edition_last('約翰福音第三版') === '約翰福音第三版', '已經在最後 → 不變');
ok(dm_title_edition_last('約翰福音') === '約翰福音', '沒有版次詞 → 原樣');
ok($same('修 訂版約翰福音講義', '修訂版約翰福音講義'), '版次詞中間有空白 → 還是同一本(先去空白再移)', dm_title_key('修 訂版約翰福音講義'));
ok($same('增訂 版 新約導論', '增訂版新約導論'), '版次詞中間有兩個空白 → 同一本');
ok(dm_title_key(null) === '' && dm_title_key('') === '', '空值 → 空字串');

echo "\n通過 {$pass}、失敗 {$fail}\n";
exit($fail ? 1 : 0);
