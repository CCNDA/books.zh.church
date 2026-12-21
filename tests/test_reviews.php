<?php
declare(strict_types=1);

/**
 * M2-3 評分與短評離線測試（不需外部 MariaDB，使用 SQLite 記憶體資料庫＋暫存限流目錄）。
 * 用法：php tests/test_reviews.php
 */

require dirname(__DIR__) . '/app/lib/reviews.php';

$ok = 0;
$bad = 0;
function t(string $name, bool $cond, string $info = ''): void
{
    global $ok, $bad;
    if ($cond) {
        $ok++;
        echo "  ✓ {$name}\n";
    } else {
        $bad++;
        echo "  ✗ {$name}" . ($info !== '' ? " ({$info})" : '') . "\n";
    }
}

$pad70 = str_repeat('這是一本非常值得細讀的好書，', 5); // 14 * 5 = 70 字

echo "1. 評分與字數驗證\n";
t('評分 0 被擋', !review_validate_input(0, $pad70)['ok']);
t('評分 6 被擋', !review_validate_input(6, $pad70)['ok']);
t('評分小數 4.5 被擋', !review_validate_input(4.5, $pad70)['ok']);
t('評分字串 "5" 被擋', !review_validate_input('5', $pad70)['ok']);
t('評分 null 被擋', !review_validate_input(null, $pad70)['ok']);
t('評分 bool 被擋', !review_validate_input(true, $pad70)['ok']);
t('評分 1～5 合法', review_validate_input(1, $pad70)['ok'] && review_validate_input(5, $pad70)['ok']);

$c69 = str_repeat('讀', 69);
$c70 = str_repeat('讀', 70);
$c500 = str_repeat('讀', 500);
$c501 = str_repeat('讀', 501);
t('69 字被擋', review_validate_input(5, $c69)['code'] === 'body_too_short');
t('70 字通過', review_validate_input(5, $c70)['ok']);
t('500 字通過', review_validate_input(5, $c500)['ok']);
t('501 字被擋', review_validate_input(5, $c501)['code'] === 'body_too_long');

$mixed69WithSpaces = str_repeat('Abc閱讀', 13) . '1234' . " \t\n　　　  \r\n"; // 65 + 4 = 69 + 空白與全形空白
t('69 字加空白／全形空白／換行仍被擋', review_char_count($mixed69WithSpaces) === 69 && !review_validate_input(4, $mixed69WithSpaces)['ok']);
$mixed70WithSpaces = $mixed69WithSpaces . '！';
t('中英混合加全形空白滿 70 字通過', review_char_count($mixed70WithSpaces) === 70 && review_validate_input(4, $mixed70WithSpaces)['ok']);
$c500WithSpaces = $c500 . str_repeat("　 \n", 40);
t('500 字加大量空白與換行仍通過', review_char_count($c500WithSpaces) === 500 && review_validate_input(4, $c500WithSpaces)['ok']);

echo "2. 禁貼網址規則（陽性與陰性對照）\n";
$badUrls = [
    'http://example.com',
    'https://books.zh.church/book/123',
    'HTTPS://BIT.LY/abc',
    'www.example.com',
    '請看 example.com/test 介紹',
    '影片在 youtu.be/abc123',
    '聯絡 t.me/mygroup',
    '全形 https：//example.com',
    '全形 www．example．com',
    // 小布 12/21 PR #73 審查實測 6 組陽性（中文緊貼、全形英數、全形句號）
    '請看這裡example.com有更多',
    '詳見bit.ly/abc123',
    '到ｅｘａｍｐｌｅ．ｃｏｍ看看',
    '到 example。com 看看',
    '網址是ｈｔｔｐｓ：／／example.com',
    '搜尋www.example.com',
];
foreach ($badUrls as $u) {
    $r = review_validate_input(5, $pad70 . ' ' . $u);
    t("擋網址：{$u}", !$r['ok'] && $r['code'] === 'url_not_allowed', json_encode($r, JSON_UNESCAPED_UNICODE));
}

$safeTexts = [
    '本書引用 C.S. Lewis 與 Mr. Smith 的觀點，特別在約翰福音 3.16 節與第 1.5 版序言中深入剖析，讀完令人反覆思想良久，值得細細品味與收藏的好書。',
    '作者從主後 A.D. 33 年教會歷史談起，也談到現代工程師寫 Node.js 時的反思，歷經許多轉折...最後回到當代信徒的生活實踐，結構嚴謹、條理分明，非常推薦閱讀。',
];
foreach ($safeTexts as $idx => $txt) {
    $r = review_validate_input(5, $txt);
    t("陰性對照正常文字 #{$idx} 不誤擋", $r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
}
foreach (['C.S. Lewis', '3.16 節', '第 1.5 版', 'Node.js'] as $safePhrase) {
    t("陰性對照詞組不誤擋：{$safePhrase}", !review_contains_url($safePhrase));
}

echo "3. 每小時滑動視窗限流\n";
$rlDir = sys_get_temp_dir() . '/books_review_rl_test_' . getmypid();
@mkdir($rlDir, 0700, true);
$baseTs = 1766300000;
$w10 = true;
for ($i = 0; $i < 10; $i++) {
    $w10 = $w10 && review_rate_limit(1, 'write', $rlDir, $baseTs + $i);
}
t('寫入前 10 次允許', $w10);
t('寫入第 11 次被擋', !review_rate_limit(1, 'write', $rlDir, $baseTs + 10));
t('不同會員不受影響', review_rate_limit(2, 'write', $rlDir, $baseTs + 10));
t('超過 1 小時後恢復允許', review_rate_limit(1, 'write', $rlDir, $baseTs + 3601));
$h60 = true;
for ($i = 0; $i < 60; $i++) {
    $h60 = $h60 && review_rate_limit(3, 'helpful', $rlDir, $baseTs + $i);
}
t('按實用前 60 次允許、第 61 次被擋', $h60 && !review_rate_limit(3, 'helpful', $rlDir, $baseTs + 60));
foreach (glob($rlDir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($rlDir);

echo "4. SQLite 記憶體資料庫 CRUD／平均分門檻／排序／實用度／權限\n";
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE books (book_id INTEGER PRIMARY KEY, title TEXT NOT NULL, cover_url TEXT NULL, is_published INTEGER NOT NULL DEFAULT 1)');
$pdo->exec('CREATE TABLE members (member_id INTEGER PRIMARY KEY AUTOINCREMENT, sso_id INTEGER UNIQUE, name TEXT NOT NULL, avatar_url TEXT NULL)');
$pdo->exec("CREATE TABLE member_reviews (
    review_id INTEGER PRIMARY KEY AUTOINCREMENT,
    book_id INTEGER NOT NULL REFERENCES books(book_id),
    member_id INTEGER NOT NULL REFERENCES members(member_id) ON DELETE CASCADE,
    rating INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
    body TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'published',
    helpful_cnt INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    hidden_by TEXT NULL,
    hidden_at TEXT NULL,
    hidden_reason TEXT NULL,
    UNIQUE (book_id, member_id)
)");
$pdo->exec('CREATE TABLE review_helpful (
    review_id INTEGER NOT NULL REFERENCES member_reviews(review_id) ON DELETE CASCADE,
    member_id INTEGER NOT NULL REFERENCES members(member_id) ON DELETE CASCADE,
    created_at TEXT NOT NULL,
    PRIMARY KEY (review_id, member_id)
)');

$pdo->exec("INSERT INTO books (book_id, title, is_published) VALUES (101, '屬靈好書甲', 1), (102, '未上架書乙', 0)");
$pdo->exec("INSERT INTO members (sso_id, name, avatar_url) VALUES (1, '讀者甲', 'https://example.org/a.png'), (2, '讀者乙', NULL), (3, '讀者丙', NULL), (4, '讀者丁', NULL)");

$rUnpub = review_create($pdo, 102, 1, 5, $pad70);
t('未上架書新增回 404', !$rUnpub['ok'] && $rUnpub['status'] === 404);

$c1 = review_create($pdo, 101, 1, 5, $pad70);
t('第 1 位會員新增短評成功（201）', $c1['ok'] && $c1['status'] === 201 && $c1['data']['status'] === 'published');
$rid1 = (int) $c1['data']['review_id'];

$cDup = review_create($pdo, 101, 1, 4, $pad70);
t('同書第二則回 409', !$cDup['ok'] && $cDup['status'] === 409 && $cDup['code'] === 'already_reviewed');

$c2 = review_create($pdo, 101, 2, 4, $pad70 . '補充心得乙');
$rid2 = (int) $c2['data']['review_id'];
$l2 = review_list_for_book($pdo, 101, 'helpful', 1, 20, 1);
t('2 則時平均分不顯示（rating_avg === null）', $l2 !== null && $l2['review_count'] === 2 && $l2['rating_avg'] === null);

$c3 = review_create($pdo, 101, 3, 3, $pad70 . '補充心得丙');
$rid3 = (int) $c3['data']['review_id'];
$l3 = review_list_for_book($pdo, 101, 'helpful', 1, 20, 2);
t('3 則時顯示平均分（(5+4+3)/3 = 4.0）', $l3 !== null && $l3['review_count'] === 3 && $l3['rating_avg'] === 4.0);

// 實用度按讚與排序
$hSelf = review_toggle_helpful($pdo, $rid1, 1);
t('按自己短評的實用回 403', !$hSelf['ok'] && $hSelf['status'] === 403);

$hOn1 = review_toggle_helpful($pdo, $rid2, 1);
$hOn2 = review_toggle_helpful($pdo, $rid2, 3);
t('兩位會員按實用後 helpful_cnt=2', $hOn1['ok'] && $hOn2['ok'] && $hOn2['data']['helpful'] === true && $hOn2['data']['helpful_cnt'] === 2);

$lHelpful = review_list_for_book($pdo, 101, 'helpful', 1, 20, 1);
t('sort=helpful 時高實用度排第一且標記 helpful_by_me', $lHelpful['items'][0]['review_id'] === $rid2 && $lHelpful['items'][0]['helpful_by_me'] === true);

$hOff = review_toggle_helpful($pdo, $rid2, 1);
t('再按一次取消實用 helpful_cnt=1', $hOff['ok'] && $hOff['data']['helpful'] === false && $hOff['data']['helpful_cnt'] === 1);

// 編輯與權限
$uOther = review_update($pdo, $rid1, 2, 1, $pad70);
t('編輯別人的短評回 403', !$uOther['ok'] && $uOther['status'] === 403);

$uOk = review_update($pdo, $rid1, 1, 2, $pad70 . '修改後內容');
t('本人編輯短評成功（200）且平均分更新為 3.0', $uOk['ok'] && $uOk['data']['rating'] === 2 && review_list_for_book($pdo, 101)['rating_avg'] === 3.0);

// hidden 短評不公開、不計入平均分、不可編輯、不可按讚，但作者個人列表看得到
$pdo->prepare("UPDATE member_reviews SET status = 'hidden', hidden_by = 'admin@ccnda.org', hidden_at = '2026-12-21 19:00:00', hidden_reason = '測試下架' WHERE review_id = ?")
    ->execute([$rid3]);
$lAfterHide = review_list_for_book($pdo, 101, 'helpful', 1, 20, 3);
t('hidden 不出現在公開列表且跌回 2 則不顯示平均分', $lAfterHide['review_count'] === 2 && $lAfterHide['rating_avg'] === null && count($lAfterHide['items']) === 2);
t('作者仍於 my_review 看到 hidden 狀態', $lAfterHide['my_review'] !== null && $lAfterHide['my_review']['status'] === 'hidden');
t('hidden 短評不可編輯（403）', review_update($pdo, $rid3, 3, 5, $pad70)['status'] === 403);
t('hidden 短評不可按實用（404）', review_toggle_helpful($pdo, $rid3, 1)['status'] === 404);

$meList = review_list_for_member($pdo, 3);
t('/api/me/reviews 看得到 hidden 且不外露 hidden_by', $meList['total'] === 1 && $meList['items'][0]['status'] === 'hidden' && !array_key_exists('hidden_by', $meList['items'][0]));

// 刪除權限與連帶清按讚
$dOther = review_delete($pdo, $rid2, 1);
t('刪除別人的短評回 403', !$dOther['ok'] && $dOther['status'] === 403);

$dOk = review_delete($pdo, $rid2, 2);
$leftHelpful = (int) $pdo->query("SELECT COUNT(*) FROM review_helpful WHERE review_id = {$rid2}")->fetchColumn();
t('本人刪除短評成功且連帶清除 review_helpful', $dOk['ok'] && $leftHelpful === 0);

echo "\n結果：{$ok} 通過，{$bad} 失敗\n";
exit($bad > 0 ? 1 : 0);
