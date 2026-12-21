<?php
declare(strict_types=1);

/**
 * M2-3 評分與短評整合測試（books_dev 真實 MariaDB，含 M2-4 檢舉自動隱藏串接）。
 * 用法：php tests/test_reviews_dev.php
 * 只動 sso_id 900000201～900000205 的測試會員，跑完自動清除（ON DELETE CASCADE）。
 */

require dirname(__DIR__) . '/app/lib/reviews.php';
require dirname(__DIR__) . '/app/lib/review_reports.php';

$ok = 0;
$bad = 0;
function t(string $n, bool $c, string $i = ''): void
{
    global $ok, $bad;
    if ($c) {
        $ok++;
        echo "  ✓ {$n}\n";
    } else {
        $bad++;
        echo "  ✗ {$n} {$i}\n";
    }
}

$pdo = db();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'books_dev') {
    echo "不是 books_dev（{$dbName}），停止執行\n";
    exit(2);
}

$cleanup = static fn () => $pdo->exec('DELETE FROM members WHERE sso_id BETWEEN 900000201 AND 900000205');
$cleanup();

try {
    $bookId = (int) $pdo->query('SELECT book_id FROM books WHERE is_published = 1 LIMIT 1')->fetchColumn();
    if ($bookId <= 0) {
        echo "books_dev 查無已上架書目\n";
        exit(2);
    }

    $m = [];
    $ins = $pdo->prepare('INSERT INTO members (sso_id, name, created_at, last_login_at) VALUES (?, ?, NOW(), NOW())');
    for ($i = 1; $i <= 5; $i++) {
        $ins->execute([900000200 + $i, "M23測試會員{$i}"]);
        $m[$i] = (int) $pdo->lastInsertId();
    }

    $body = str_repeat('這是真實資料庫整合測試的閱讀短評，內容充實有幫助。', 4); // 24*4 = 96 字
    $r1 = review_create($pdo, $bookId, $m[1], 5, $body);
    $r2 = review_create($pdo, $bookId, $m[2], 4, $body . '乙');
    $r3 = review_create($pdo, $bookId, $m[3], 3, $body . '丙');
    t('MariaDB 新增 3 則短評成功', $r1['ok'] && $r2['ok'] && $r3['ok']);
    $rid1 = (int) $r1['data']['review_id'];

    t('同書重複新增觸發 UNIQUE 回 409', review_create($pdo, $bookId, $m[1], 5, $body)['status'] === 409);

    $h = review_toggle_helpful($pdo, $rid1, $m[2]);
    t('MariaDB 按實用成功且 helpful_cnt=1', $h['ok'] && $h['data']['helpful_cnt'] === 1);

    // 串接 M2-4 檢舉自動隱藏（門檻 2）
    $rep1 = review_report($pdo, $rid1, $m[2], 'ad', '測試檢舉1', 2);
    $rep2 = review_report($pdo, $rid1, $m[3], 'abuse', '測試檢舉2', 2);
    t('兩位不同會員檢舉觸發自動隱藏', $rep1['ok'] && !$rep1['auto_hidden'] && $rep2['ok'] && $rep2['auto_hidden']);
    t('自動隱藏後不可編輯（403）', review_update($pdo, $rid1, $m[1], 5, $body)['status'] === 403);
    t('作者 /api/me/reviews 仍看得到該則 hidden', review_list_for_member($pdo, $m[1])['items'][0]['status'] === 'hidden');

    $del = review_delete($pdo, $rid1, $m[1]);
    t('刪除短評成功', $del['ok']);
} finally {
    $cleanup();
}

echo "\n結果：{$ok} 通過，{$bad} 失敗\n";
exit($bad > 0 ? 1 : 0);
