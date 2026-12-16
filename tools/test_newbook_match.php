<?php
declare(strict_types=1);
/**
 * lib_newbook_match.php 的測試（2026-12-16，bappress ⑦，Asana 1220589757038674）。
 * 跑法：php tools/test_newbook_match.php   全綠 exit 0
 * 四件：存在性不跟隨轉向、比所有 identifiers、ISBN10↔13、出版社不當判準。
 */
require_once __DIR__ . '/lib_newbook_match.php';

$fail = 0; $pass = 0;
function ok(bool $cond, string $what, string $got = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "  [FAIL] {$what}" . ($got !== '' ? "  實得:{$got}" : '') . "\n";
}
$j = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE);

echo "== ISBN10 ↔ 13 互轉（第 3 件）==\n";
ok(nbm_isbn10_to_13('9570472812') === '9789570472813', '10→13', nbm_isbn10_to_13('9570472812'));
ok(nbm_isbn13_to_10('9789570472813') === '9570472812', '13→10', (string) nbm_isbn13_to_10('9789570472813'));
ok(nbm_isbn13_to_10('9780306406157') === '0306406152', '13→10 另一本（標準範例）');
ok(nbm_isbn13_to_10('9780804429573') === '080442957X', '13→10 檢查碼是 X', (string) nbm_isbn13_to_10('9780804429573'));
ok(nbm_isbn10_to_13('080442957X') === '9780804429573', 'X 結尾 10→13');
ok(nbm_isbn13_to_10('9791234567896') === null, '979 開頭沒有 10 碼');
ok(nbm_isbn10_valid('0306406152') && !nbm_isbn10_valid('0306406153'), 'ISBN10 檢查碼驗得出錯');
ok(nbm_isbn13_valid('9780306406157') && !nbm_isbn13_valid('9780306406158'), 'ISBN13 檢查碼驗得出錯');
ok(nbm_id_keys('957-047-281-2') === nbm_id_keys('978-957-047-281-3'), '10 碼與 13 碼（帶連字號）得到同一個鍵', $j(nbm_id_keys('957-047-281-2')));
ok(nbm_id_keys('0-8044-2957-x') === ['9780804429573'], '小寫 x 也認');
ok(nbm_id_keys('9570472813') === [], '檢查碼不對的 10 碼不當鍵（不拿錯號亂配）');
ok(nbm_id_keys('4710623320701') === ['EAN:4710623320701'], '非 978／979 的 13 碼條碼 → EAN 鍵，不跟 ISBN 混', $j(nbm_id_keys('4710623320701')));
ok(nbm_id_keys('TC892') === [] && nbm_id_keys('') === [] && nbm_id_keys(null) === [], '貨號、空值不當鍵');

echo "== 來源一筆的比對鍵：多欄聯集、不看出版社（第 2、4 件）==\n";
$a = ['isbn' => '9570472812', 'publisher' => '浸信會出版社'];
$b = ['isbn' => '9570472812', 'publisher' => '道聲出版社'];
ok(nbm_record_keys($a) === nbm_record_keys($b), '出版社不同 → 比對鍵完全一樣（出版社不當判準）', $j(nbm_record_keys($b)));
ok(nbm_record_keys(['isbn' => '', 'publisher' => '9789570472813']) === [], '出版社欄就算長得像 ISBN 也不讀');
ok(nbm_record_keys(['isbn' => 'TC892', 'barcode' => '4710623320701']) === ['EAN:4710623320701'], 'isbn 欄是貨號時改看 barcode');
ok(count(nbm_record_keys(['isbn' => '9570472812', 'isbn_meta' => '9789570472813'])) === 1, 'isbn 與 isbn_meta 同一本 → 一個鍵');
ok(count(nbm_record_keys(['isbn' => '9570472812', 'barcode' => '4710623320701'])) === 2, 'ISBN 與條碼都有 → 兩個鍵都比');
ok(nbm_record_keys(['isbn' => '9570472812']) === ['9789570472813'], '鍵一律是字串(純數字當陣列鍵會變 int)', $j(nbm_record_keys(['isbn' => '9570472812'])));

echo "== 存在性不跟隨轉向（第 1 件）==\n";
$pub = [10 => 1, 11 => 0, 20 => 1];
$red = [5 => 10, 6 => 7, 7 => 20, 8 => 99, 30 => 31, 31 => 30];
ok(nbm_resolve_book(10, $pub, $red) === ['state' => '上架', 'current' => 10, 'landed' => '上架'], '在 books 且上架');
ok(nbm_resolve_book(11, $pub, $red) === ['state' => '已下架', 'current' => 11, 'landed' => '已下架'], '在 books 但沒上架 → 已下架（站上 404，但不是刪除）');
ok(nbm_resolve_book(5, $pub, $red) === ['state' => '已合併', 'current' => 10, 'landed' => '上架'], '被合併 → 已合併，改用保留那本的號', $j(nbm_resolve_book(5, $pub, $red)));
ok(nbm_resolve_book(6, $pub, $red) === ['state' => '已合併', 'current' => 20, 'landed' => '上架'], '轉兩次也追到底', $j(nbm_resolve_book(6, $pub, $red)));
ok(nbm_resolve_book(8, $pub, $red)['state'] === '已刪除', '轉到的那本也不在 → 已刪除');
ok(nbm_resolve_book(40, $pub, $red) === ['state' => '已刪除', 'current' => 40, 'landed' => '已刪除'], '不在 books、沒轉址 → 已刪除');
ok(nbm_resolve_book(30, $pub, $red)['state'] === '已刪除', '轉址繞圈不會卡死');
ok(nbm_location_book_id('/book/97406') === 97406 && nbm_location_book_id('https://books.zh.church/book/123?x=1') === 123, 'Location 取書號');
ok(nbm_location_book_id('/search?q=book/5') === 0 && nbm_location_book_id(null) === 0, '不是書頁的 Location 回 0');
ok(nbm_live_state(301, '/book/97406') === ['state' => '已合併', 'current' => 97406], '實打 301 → 已合併→新號（不跟隨）');
ok(nbm_live_state(404, null)['state'] === '不在站上', '實打 404 → 不在站上');
ok(nbm_live_state(200, null)['state'] === '上架', '實打 200 → 上架');
ok(nbm_live_state(301, '/login')['state'] === '無法判定' && nbm_live_state(403, null)['state'] === '無法判定', '轉到別處、403 → 無法判定，不亂猜');


echo "== 小布 12/16 審查：順序照 book.php、import 判定照 pick_isbn、表頭 ==\n";
// 建議 1：同一本「在 books 但下架、又有轉址」→ 站上 301（book.php 先查上架、再查轉址）
$pub2 = [10 => 1, 11 => 0, 12 => 0];
$red2 = [11 => 10, 13 => 12];
ok(nbm_resolve_book(11, $pub2, $red2) === ['state' => '已合併', 'current' => 10, 'landed' => '上架'], '下架＋有轉址 → 已合併（跟 book.php 一樣 301）', $j(nbm_resolve_book(11, $pub2, $red2)));
ok(nbm_resolve_book(13, $pub2, $red2) === ['state' => '已合併', 'current' => 12, 'landed' => '已下架'], '合併到一本已下架的書 → 記得落點是下架', $j(nbm_resolve_book(13, $pub2, $red2)));
ok(nbm_state_text(nbm_resolve_book(13, $pub2, $red2)) === '已合併→#12(已下架)', '對照表寫「已合併→#12(已下架)」', nbm_state_text(nbm_resolve_book(13, $pub2, $red2)));
ok(nbm_state_text(nbm_resolve_book(11, $pub2, $red2)) === '已合併→#10', '落點上架就不加括號');

// 必改 2：import 會不會合併只照 pick_isbn
$byIsbn = ['9780306406157' => 100];
$byKey  = ['9780306406157' => [100 => 100], '9789570472813' => [200 => 200]];
ok(nbm_import_isbn13(['isbn' => '9780306406157', 'isbn_meta' => '9789570472813']) === '9789570472813', 'isbn 與 isbn_meta 不同 → 用 isbn_meta（照 pick_isbn）');
ok(nbm_import_isbn13(['isbn' => '', 'barcode' => '9780306406157']) === null, 'import 不看 barcode');
ok(nbm_import_isbn13(['isbn' => '0-306-40615-2']) === '9780306406157', '10 碼照 import 轉 13');
ok(nbm_import_isbn13(['isbn' => '9780306406158']) === '9780306406158', 'import 不驗 13 碼檢查碼，這裡也不驗（兩邊要一樣）');
$c = nbm_classify(['isbn' => '9780306406157', 'isbn_meta' => '9789570472813'], $byIsbn, $byKey);
ok($c['class'] === 'ext', '小布例 a：isbn 站上有、isbn_meta 站上沒有 → import 用 isbn_meta 不會合併 → hold（不是 ok）', $j($c));
$c = nbm_classify(['isbn' => '', 'barcode' => '9780306406157'], $byIsbn, $byKey);
ok($c['class'] === 'ext', '小布例 b：只有 barcode 是站上的號 → import 比不到 → hold（不是 ok）', $j($c));
$c = nbm_classify(['isbn' => '9780306406157'], $byIsbn, $byKey);
ok($c === ['class' => 'import', 'ids' => [100]], '一般情況：isbn 在 import 索引 → ok', $j($c));
$c = nbm_classify(['isbn' => '9789570472813'], $byIsbn, $byKey);
ok($c === ['class' => 'ext', 'ids' => [200]], '只在其他 identifiers 比得上 → ext', $j($c));
$c = nbm_classify(['isbn' => '9789570472813'], $byIsbn, ['9789570472813' => [200 => 200, 201 => 201]]);
ok($c['class'] === 'ext' && $c['ids'] === [200, 201], '站上同號兩本 → 兩本都列（不後蓋前）', $j($c));
ok(nbm_classify(['isbn' => '1234567890123'], $byIsbn, $byKey)['class'] === 'none', '號碼都比不上 → none');

// 必改 1：--live 時表頭要 13 欄（陣列 + 會丟掉那欄）
ok(count(nbm_table_header(true)) === 13 && nbm_table_header(true)[12] === '站上實測(不跟隨轉向)', '--live 表頭 13 欄、最後一欄是站上實測', (string) count(nbm_table_header(true)));
ok(count(nbm_table_header(false)) === 12, '沒有 --live 表頭 12 欄');

echo $fail ? "失敗 {$fail}、通過 {$pass}\n" : "全綠：{$pass} 項通過\n";
exit($fail ? 1 : 0);
