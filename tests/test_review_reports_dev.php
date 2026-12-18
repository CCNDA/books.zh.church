<?php
declare(strict_types=1);
// 短評檢舉／自動隱藏／後台處理測試（books_dev）。用法：php tests/test_review_reports_dev.php
// 只動 sso_id 900000101～900000110 這幾個測試會員（和他們的短評、檢舉），跑完刪掉。
require dirname(__DIR__) . '/app/lib/review_reports.php';
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$pdo = db();
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($db !== 'books_dev') { echo "不是 books_dev（{$db}），停\n"; exit(2); }
$cleanup = fn () => $pdo->exec('DELETE FROM members WHERE sso_id BETWEEN 900000101 AND 900000110');   // CASCADE 帶走短評與檢舉
$cleanup();

$m = [];
$ins = $pdo->prepare('INSERT INTO members (sso_id, name, created_at, last_login_at) VALUES (?, ?, NOW(), NOW())');
for ($i = 1; $i <= 10; $i++) { $ins->execute([900000100 + $i, "測試會員{$i}"]); $m[$i] = (int) $pdo->lastInsertId(); }
$book = (int) $pdo->query('SELECT MIN(book_id) FROM books WHERE is_published = 1')->fetchColumn();
$book2 = (int) $pdo->query("SELECT MIN(book_id) FROM books WHERE is_published = 1 AND book_id > {$book}")->fetchColumn();
$mk = function (int $member, int $bookId) use ($pdo): int {
    $pdo->prepare('INSERT INTO member_reviews (book_id, member_id, rating, body) VALUES (?, ?, 4, ?)')->execute([$bookId, $member, str_repeat('好', 70)]);
    return (int) $pdo->lastInsertId();
};
$status = fn (int $rid) => $pdo->query("SELECT status, hidden_by FROM member_reviews WHERE review_id = {$rid}")->fetch(PDO::FETCH_ASSOC);
$pending = fn (int $rid) => (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE review_id = {$rid} AND handled_at IS NULL")->fetchColumn();

$rid = $mk($m[1], $book);
echo "門檻（設定值）：" . review_autohide_threshold() . "\n";

// 基本擋
t('檢舉自己的 → own', review_report($pdo, $rid, $m[1], 'ad', null, 3)['error'] === 'own');
t('不認得的原因 → bad_reason', review_report($pdo, $rid, $m[2], 'spam', null, 3)['error'] === 'bad_reason');
t('補充超過 200 字 → note_too_long', review_report($pdo, $rid, $m[2], 'other', str_repeat('字', 201), 3)['error'] === 'note_too_long');
t('不存在的短評 → not_found', review_report($pdo, 999999999, $m[2], 'ad', null, 3)['error'] === 'not_found');

// 門檻 3：第 2 位不藏、第 3 位藏
$r = review_report($pdo, $rid, $m[2], 'ad', '  ', 3);
t('第 1 位檢舉算進去', $r['ok'] && $r['counted'] && !$r['auto_hidden']);
t('空白補充存成 NULL', $pdo->query("SELECT note IS NULL FROM review_reports WHERE review_id = {$rid} AND member_id = {$m[2]}")->fetchColumn() == 1);
$r = review_report($pdo, $rid, $m[2], 'abuse', null, 3);
t('同一人第二次：ok 但不多算', $r['ok'] && !$r['counted'] && $pending($rid) === 1);
$r = review_report($pdo, $rid, $m[3], 'abuse', null, 3);
t('第 2 位不藏', $r['ok'] && $r['counted'] && !$r['auto_hidden'] && $status($rid)['status'] === 'published');
$r = review_report($pdo, $rid, $m[4], 'off_topic', '跟書無關', 3);
$s = $status($rid);
t('第 3 位就自動隱藏', $r['auto_hidden'] && $s['status'] === 'hidden' && $s['hidden_by'] === REVIEW_AUTO_BY);
t('隱藏不是刪：資料還在、檢舉還是待處理', (int) $pdo->query("SELECT COUNT(*) FROM member_reviews WHERE review_id = {$rid}")->fetchColumn() === 1 && $pending($rid) === 3);
t('已隱藏的不能再檢舉 → hidden', review_report($pdo, $rid, $m[5], 'ad', null, 3)['error'] === 'hidden');

// 每日通知：自動隱藏的分開列
$sum = review_reports_summary($pdo);
$autoIds = array_column($sum['auto_hidden'], 'review_id');
t('統計：待處理含這則、自動隱藏有列出', $sum['pending'] >= 1 && in_array($rid, $autoIds, true));
$mine = array_values(array_filter($sum['auto_hidden'], fn ($a) => $a['review_id'] === $rid))[0] ?? null;
t('統計：列出檢舉人數 3 與書名', $mine && $mine['reporters'] === 3 && $mine['title'] !== '');

// 一鍵恢復：回公開、檢舉結案；同一批人不能再把它藏起來
t('恢復成功', review_admin_action($pdo, $rid, 'restore', 'admin@test') === null);
$s = $status($rid);
t('恢復後回公開、清掉隱藏欄位', $s['status'] === 'published' && $s['hidden_by'] === null && $pending($rid) === 0);
t('恢復後檢舉寫成 kept', (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE review_id = {$rid} AND result = 'kept' AND handled_by = 'admin@test'")->fetchColumn() === 3);
foreach ([2, 3, 4] as $i) { review_report($pdo, $rid, $m[$i], 'ad', null, 3); }
t('同一批人再檢舉：不算、不會再藏', $status($rid)['status'] === 'published' && $pending($rid) === 0);
review_report($pdo, $rid, $m[5], 'ad', null, 3);
review_report($pdo, $rid, $m[6], 'ad', null, 3);
t('新的 2 人還不藏', $status($rid)['status'] === 'published');
review_report($pdo, $rid, $m[7], 'ad', null, 3);
t('新的第 3 人才再藏', $status($rid)['status'] === 'hidden');

// 自動隱藏 → 管理員確認下架
t('確認下架沒填原因 → 擋', review_admin_action($pdo, $rid, 'hide', 'admin@test', '  ') === '下架要填原因');
t('確認下架', review_admin_action($pdo, $rid, 'hide', 'admin@test', '廣告') === null);
$row = $pdo->query("SELECT status, hidden_by, hidden_reason FROM member_reviews WHERE review_id = {$rid}")->fetch(PDO::FETCH_ASSOC);
t('確認後改成管理員下架、原因寫進去、檢舉結案', $row['status'] === 'hidden' && $row['hidden_by'] === 'admin@test' && $row['hidden_reason'] === '廣告' && $pending($rid) === 0);
t('確認下架後不再出現在自動隱藏清單', !in_array($rid, array_column(review_reports_summary($pdo)['auto_hidden'], 'review_id'), true));

// 門檻是設定值：改 2 就第 2 位藏
$rid2 = $mk($m[2], $book2);
review_report($pdo, $rid2, $m[3], 'ad', null, 2);
t('門檻 2：第 1 位不藏', $status($rid2)['status'] === 'published');
review_report($pdo, $rid2, $m[4], 'ad', null, 2);
t('門檻 2：第 2 位藏', $status($rid2)['status'] === 'hidden');

// 維持公開
$rid3 = $mk($m[3], $book);
review_report($pdo, $rid3, $m[8], 'ad', null, 3);
t('隱藏中按維持公開 → 擋（要用恢復）', review_admin_action($pdo, $rid2, 'keep', 'admin@test') !== null);
t('維持公開', review_admin_action($pdo, $rid3, 'keep', 'admin@test') === null && $pending($rid3) === 0 && $status($rid3)['status'] === 'published');
t('沒被隱藏的按恢復 → 擋', review_admin_action($pdo, $rid3, 'restore', 'admin@test') === '這則沒有被隱藏');

// 刪會員：他的檢舉一起刪；刪短評作者：短評與其檢舉一起刪
$before = (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE member_id = {$m[8]}")->fetchColumn();
$pdo->exec("DELETE FROM members WHERE member_id = {$m[8]}");
t('刪會員時他的檢舉一起刪', $before === 1 && (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE member_id = {$m[8]}")->fetchColumn() === 0);
$pdo->exec("DELETE FROM members WHERE member_id = {$m[2]}");
t('刪短評作者：短評和它的檢舉一起刪', (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE review_id = {$rid2}")->fetchColumn() === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM member_reviews WHERE review_id = {$rid2}")->fetchColumn() === 0);

// 審查後補（12/6）：過期表單、會員不存在、檢舉人全刪後的自動隱藏
$r5 = $mk($m[3], $book2);
review_report($pdo, $r5, $m[4], 'ad', null, 3);
t('過期表單（看到 published:0，其實已有 1 筆檢舉）→ 不動', str_contains((string) review_admin_action($pdo, $r5, 'keep', 'admin@test', '', 'published:0'), '有變動') && $pending($r5) === 1);
t('表單狀態一致（published:1）→ 維持公開', review_admin_action($pdo, $r5, 'keep', 'admin@test', '', 'published:1') === null && $pending($r5) === 0);
$threw = false;
try { review_report($pdo, $r5, 2147483000, 'ad', null, 3); } catch (PDOException $e) { $threw = true; }
t('會員不存在 → 丟錯（不再默默當成功）', $threw && !$pdo->inTransaction());
t('丟錯後還能正常檢舉（交易有收乾淨）', review_report($pdo, $r5, $m[5], 'ad', null, 3)['counted'] === true);
$r6 = $mk($m[4], $book);
foreach ([5, 6, 7] as $k) { review_report($pdo, $r6, $m[$k], 'abuse', null, 3); }
$pdo->exec("DELETE FROM members WHERE member_id IN ({$m[5]}, {$m[6]}, {$m[7]})");
$inPending = (int) $pdo->query("SELECT COUNT(*) FROM member_reviews r WHERE r.review_id = {$r6} AND " . REVIEW_PENDING_SQL)->fetchColumn();
t('自動隱藏後檢舉人全刪帳號：仍在待處理', $status($r6)['status'] === 'hidden' && $pending($r6) === 0 && $inPending === 1);
t('每日通知也還算它', in_array($r6, array_column(review_reports_summary($pdo)['auto_hidden'], 'review_id'), true));
t('沒有檢舉也能恢復', review_admin_action($pdo, $r6, 'restore', 'admin@test') === null && $status($r6)['status'] === 'published');

$cleanup();
t('清乾淨', (int) $pdo->query('SELECT COUNT(*) FROM members WHERE sso_id BETWEEN 900000101 AND 900000110')->fetchColumn() === 0);
echo "\n{$ok} 過、{$bad} 失敗\n";
exit($bad ? 1 : 0);
