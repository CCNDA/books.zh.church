<?php
declare(strict_types=1);
// 書名庫存備註單元測試（Asana 1221191350167065）。用法：php tests/test_title_stock.php [lib 路徑]
require $argv[1] ?? dirname(__DIR__) . '/tools/lib_title.php';

// [原書名, 期望 clean（null＝hold，照原值）, 期望 stock]
$cases = [
    // 1 尾括號
    ['在愛裏建造(絕版)', '在愛裏建造', 'Discontinued'],
    ['比比兔.繪本(缺貨)', '比比兔.繪本', 'OutOfStock'],
    ['恩典之路（缺貨中）', '恩典之路', 'OutOfStock'],
    ['生命的河流【已斷版】', '生命的河流', 'Discontinued'],
    ['靈修小品 (售完)', '靈修小品', 'OutOfStock'],
    // 1 頭括號
    ['(已斷版)佳美腳蹤 3', '佳美腳蹤 3', 'Discontinued'],
    ['【絕版】禱告的力量', '禱告的力量', 'Discontinued'],
    // 2 連字號
    ['火魚(中英對照)--缺貨', '火魚(中英對照)', 'OutOfStock'],
    ['習非成是--缺貨', '習非成是', 'OutOfStock'],
    ['FOR MUMMY：THANK YOU GOD/感謝天父---斷版', 'FOR MUMMY：THANK YOU GOD/感謝天父', 'Discontinued'],
    ['屬靈爭戰手冊---缺貨中', '屬靈爭戰手冊', 'OutOfStock'],
    ['天路歷程－絕版', '天路歷程', 'Discontinued'],
    // 3 空白
    ['新約導論 絕版', '新約導論', 'Discontinued'],
    // 4 直接黏
    ['聖經研讀本(旗艦版)絕版', '聖經研讀本(旗艦版)', 'Discontinued'],
    ['兒童聖經故事集目前已缺貨', '兒童聖經故事集', 'OutOfStock'],
    // 4 直接黏但太短／殘尾是標點 → hold
    ['愛絕版', null, null],
    ['小羊，缺貨', null, null],
    // 4 直接黏、前面不是右括號也沒有「已」→ 可能是書名本身，hold（小布 12/8 審 PR #39 ①）
    ['你是上帝的絕版', null, null],
    ['愛是永不絕版', null, null],
    ['生命不會絕版', null, null],
    ['恩典從不缺貨', null, null],
    // 4 直接黏、前面是右括號或詞帶「已」→ 照剝（開發庫 7 本的形狀）
    ['精讀本(上冊)絕版', '精讀本(上冊)', 'Discontinued'],
    ['聖經 和合本（精裝）目前已缺貨', '聖經 和合本（精裝）', 'OutOfStock'],
    ['新約聖經（拉鍊）斷版', '新約聖經（拉鍊）', 'Discontinued'],
    ['靈修日引已售完', '靈修日引', 'OutOfStock'],
    // 詞在中間、括號裡還有別的字 → hold
    ['絕版書的故事', null, null],
    ['(絕版特價)恩典', null, null],
    ['(缺書)使徒行傳', '(缺書)使徒行傳', null],  // 「缺書」不在詞表：不動（不是 hold）
    ['缺貨通知與售完之間的信心', null, null],
    // 寫兩次 → hold
    ['(缺貨)約翰福音--絕版', null, null],
    // 沒有庫存詞 → 不動
    ['絕對的愛', '絕對的愛', null],
    ['', '', null],
    ['一九八四（限量精裝版）', '一九八四（限量精裝版）', null],
];
$pass = $fail = 0;
foreach ($cases as [$in, $wantClean, $wantStock]) {
    $r = strip_title_stock($in);
    $isHold = $r['hold'] !== [];
    $ok = $wantClean === null
        ? ($isHold && $r['clean'] === $in && $r['stock'] === null)
        : (!$isHold && $r['clean'] === $wantClean && $r['stock'] === $wantStock);
    if ($ok) { $pass++; } else {
        $fail++;
        echo "FAIL 「{$in}」→ clean「{$r['clean']}」stock=" . var_export($r['stock'], true)
           . ' hold=' . json_encode($r['hold'], JSON_UNESCAPED_UNICODE) . "\n";
    }
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
