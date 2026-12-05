<?php
declare(strict_types=1);
// 同時檢舉的競態測試（books_dev）。用法：php tests/test_review_reports_race_dev.php
// 開多個 PHP 程序（各自一條資料庫連線），等同一個時間點一起呼叫 review_report()，看自動隱藏是不是剛好觸發一次。
// 只動 sso_id 900000401～900000420 的測試會員，跑完刪掉。
require dirname(__DIR__) . '/app/lib/review_reports.php';

if (($argv[1] ?? '') === 'worker') {               // 子程序：等到 $at 再檢舉，印結果 JSON
    [, , $rid, $mid, $at, $th] = $argv;
    $pdo = db();
    $pdo->query('SELECT 1');                       // 先連好，起跑時間才不會被連線時間吃掉
    while (microtime(true) < (float) $at) { usleep(200); }
    echo json_encode(review_report($pdo, (int) $rid, (int) $mid, 'ad', null, (int) $th));
    exit(0);
}

$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$pdo = db();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'books_dev') { echo "不是 books_dev，停\n"; exit(2); }
$cleanup = fn () => $pdo->exec('DELETE FROM members WHERE sso_id BETWEEN 900000401 AND 900000420');
$cleanup();
$m = [];
$ins = $pdo->prepare('INSERT INTO members (sso_id, name, created_at, last_login_at) VALUES (?, ?, NOW(), NOW())');
for ($i = 1; $i <= 20; $i++) { $ins->execute([900000400 + $i, "競態{$i}"]); $m[$i] = (int) $pdo->lastInsertId(); }
$books = $pdo->query('SELECT book_id FROM books WHERE is_published = 1 ORDER BY book_id LIMIT 20')->fetchAll(PDO::FETCH_COLUMN);

/** 同時讓 $reporters 這些會員檢舉一則新短評，回傳 [各程序結果, 短評狀態, 未處理檢舉數] */
function race(PDO $pdo, int $author, int $book, array $reporters, int $th): array
{
    $pdo->prepare('INSERT INTO member_reviews (book_id, member_id, rating, body) VALUES (?, ?, 3, ?)')->execute([$book, $author, str_repeat('競', 70)]);
    $rid = (int) $pdo->lastInsertId();
    $at = microtime(true) + 1.0;
    $procs = [];
    foreach ($reporters as $mid) {
        $procs[] = proc_open([PHP_BINARY, __FILE__, 'worker', (string) $rid, (string) $mid, sprintf('%.6f', $at), (string) $th],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out[] = $pipes;
    }
    $res = [];
    foreach ($procs as $i => $p) {
        $res[] = json_decode(stream_get_contents($out[$i][1]), true) ?: ['err' => stream_get_contents($out[$i][2])];
        proc_close($p);
    }
    $st = $pdo->query("SELECT status, hidden_reason FROM member_reviews WHERE review_id = {$rid}")->fetch(PDO::FETCH_ASSOC);
    $open = (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE review_id = {$rid} AND handled_at IS NULL")->fetchColumn();
    return [$res, $st, $open];
}

// 1. 剛好門檻數（3 人）同時檢舉：一定要藏，而且只有一個程序回報 auto_hidden
$hidCnt = 0; $allHidden = true; $allCounted = true; $rounds = 10;
for ($r = 0; $r < $rounds; $r++) {
    [$res, $st, $open] = race($pdo, $m[1], (int) $books[$r], [$m[2], $m[3], $m[4]], 3);
    $auto = count(array_filter($res, fn ($x) => !empty($x['auto_hidden'])));
    $hidCnt += $auto === 1 ? 1 : 0;
    $allHidden = $allHidden && $st['status'] === 'hidden';
    $allCounted = $allCounted && $open === 3 && count(array_filter($res, fn ($x) => !empty($x['counted']))) === 3;
    if ($auto !== 1 || $st['status'] !== 'hidden') { echo '    第 ' . ($r + 1) . " 輪：auto={$auto} status={$st['status']} " . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n"; }
}
t("3 人同時檢舉 ×{$rounds} 輪：每輪都藏起來", $allHidden);
t("3 人同時檢舉 ×{$rounds} 輪：每輪剛好一個程序觸發", $hidCnt === $rounds, "{$hidCnt}/{$rounds}");
t("3 人同時檢舉 ×{$rounds} 輪：3 筆檢舉都有算進去", $allCounted);

// 2. 超過門檻（6 人）同時檢舉：只觸發一次；藏起來之後才到的人回 hidden（不算）
$okRounds = 0;
for ($r = 10; $r < 15; $r++) {
    [$res, $st, $open] = race($pdo, $m[1], (int) $books[$r], array_slice($m, 4, 6), 3);
    $auto = count(array_filter($res, fn ($x) => !empty($x['auto_hidden'])));
    $late = count(array_filter($res, fn ($x) => ($x['error'] ?? null) === 'hidden'));
    $counted = count(array_filter($res, fn ($x) => !empty($x['counted'])));
    if ($auto === 1 && $st['status'] === 'hidden' && $counted + $late === 6 && $counted >= 3 && $open === $counted) { $okRounds++; }
    else { echo '    第 ' . ($r - 9) . " 輪：auto={$auto} counted={$counted} late={$late} open={$open}\n"; }
}
t('6 人同時檢舉 ×5 輪：每輪只觸發一次、算進去的＋晚到被擋的＝6', $okRounds === 5, "{$okRounds}/5");

// 3. 同一人同時送兩次：只算一筆
$pdo->prepare('INSERT INTO member_reviews (book_id, member_id, rating, body) VALUES (?, ?, 3, ?)')->execute([(int) $books[15], $m[1], str_repeat('重', 70)]);
$rid = (int) $pdo->lastInsertId();
$at = microtime(true) + 1.0; $ps = []; $pp = [];
for ($i = 0; $i < 4; $i++) { $ps[] = proc_open([PHP_BINARY, __FILE__, 'worker', (string) $rid, (string) $m[11], sprintf('%.6f', $at), '3'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p); $pp[] = $p; }
$counted = 0;
foreach ($ps as $i => $p) { $x = json_decode(stream_get_contents($pp[$i][1]), true) ?: []; $counted += !empty($x['counted']) ? 1 : 0; proc_close($p); }
$n = (int) $pdo->query("SELECT COUNT(*) FROM review_reports WHERE review_id = {$rid}")->fetchColumn();
t('同一人同時送 4 次：資料庫只有 1 筆、只有 1 次 counted', $n === 1 && $counted === 1, "rows={$n} counted={$counted}");

$cleanup();
t('清乾淨', (int) $pdo->query('SELECT COUNT(*) FROM members WHERE sso_id BETWEEN 900000401 AND 900000420')->fetchColumn() === 0);
echo "\n{$ok} 過、{$bad} 失敗\n";
exit($bad ? 1 : 0);
