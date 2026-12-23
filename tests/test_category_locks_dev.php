<?php
declare(strict_types=1);
// 人工分類（book_category_locks）跳過測試（books_dev；Asana 1219443739920971）。
// 用法：php tests/test_category_locks_dev.php [書房 …]（預設 cosmiccare bappress btproduct elim grace）
// 做法（每家書房）：先照常跑一次套用 → 挑 30 本該書房單源（只有這家的版本）的上架書，主分類全改成另一個分類 X，
//   其中一半寫進 book_category_locks → 再跑套用 → 鎖住的要全部還是 X；沒鎖的至少要有一本被改回（對照組，
//   證明這家的腳本真的會改回去，否則這組測不出東西、算失敗）。跑完把 30 本的主分類與鎖定列還原。
// 只動 books_dev；套用腳本本身每天也會對全部書重寫一次，所以第一次照常跑不算額外改動。
require dirname(__DIR__) . '/app/lib/db.php';
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$pdo = db();
$db = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($db !== 'books_dev') { echo "不是 books_dev（{$db}），停\n"; exit(2); }
$pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/2026-12-21_book_category_locks.sql'));
$root = dirname(__DIR__);
$runRc = 0;
$run = function (string $s) use ($root, &$runRc): string {
    exec('cd ' . escapeshellarg($root) . ' && php tools/apply_' . $s . '_categories.php 2>&1', $lines, $runRc);
    return implode("\n", $lines);
};
$stores = array_slice($argv, 1) ?: ['cosmiccare', 'bappress', 'btproduct', 'elim', 'grace'];

echo "靜態：17 支套用腳本都有接 category_locks\n";
$applyFiles = glob($root . '/tools/apply_*_categories.php');
t('套用腳本共 17 支（少一支要發現）', count($applyFiles) === 17, (string) count($applyFiles));
foreach ($applyFiles as $f) {
    $src = file_get_contents($f);
    t(basename($f), str_contains($src, 'category_locks($pdo)') && substr_count($src, 'isset($catLocked[$bid])') === 1);
}
t('classify_categories.php 選書排除', str_contains(file_get_contents($root . '/tools/classify_categories.php'), 'category_lock_exclude_sql('));
t('merge_duplicate_books.php 合併時鎖定改掛主檔', (function () use ($root) { $m = file_get_contents($root . '/tools/merge_duplicate_books.php'); return str_contains($m, 'category_locks_table_exists($pdo)') && str_contains($m, 'INSERT IGNORE INTO book_category_locks') && str_contains($m, 'DELETE FROM book_category_locks WHERE book_id = :d'); })());

foreach ($stores as $s) {
    echo "{$s}\n";
    $out = $run($s);
    if ($runRc !== 0) { t("{$s} 第一次套用有跑完", false, mb_substr($out, -200)); continue; }
    $ids = $pdo->query("SELECT DISTINCT b.book_id FROM books b JOIN book_subjects bs ON bs.book_id = b.book_id
                          JOIN subjects su ON su.subject_id = bs.subject_id AND su.scheme = " . $pdo->quote($s) . "
                         WHERE b.is_published = 1 AND b.category_id IS NOT NULL AND b.source = " . $pdo->quote($s) . "
                           AND (SELECT COUNT(DISTINCT e.source) FROM editions e WHERE e.book_id = b.book_id) = 1
                         ORDER BY b.book_id LIMIT 30")->fetchAll(PDO::FETCH_COLUMN);
    if (count($ids) < 4) { t("{$s} 找得到測試書", false, (string) count($ids)); continue; }
    $in = implode(',', array_map('intval', $ids));
    $orig = $pdo->query("SELECT book_id, category_id FROM books WHERE book_id IN ({$in})")->fetchAll(PDO::FETCH_KEY_PAIR);
    $counts = array_count_values(array_map('intval', $orig));
    arsort($counts);
    // X：不是這 30 本裡任何一本現在的主分類
    $x = (int) $pdo->query("SELECT category_id FROM categories WHERE category_id NOT IN (" . implode(',', array_keys($counts)) . ") ORDER BY category_id LIMIT 1")->fetchColumn();
    $locked = []; $free = [];
    foreach (array_values($ids) as $i => $id) { if ($i % 2 === 0) $locked[] = (int) $id; else $free[] = (int) $id; }
    try {
        $pdo->exec("UPDATE books SET category_id = {$x} WHERE book_id IN ({$in})");
        $ins = $pdo->prepare("INSERT INTO book_category_locks (book_id, category_id, reason, locked_by) VALUES (?, ?, 'test_category_locks_dev', 'test')");
        foreach ($locked as $id) $ins->execute([$id, $x]);
        $out = $run($s);
        $now = $pdo->query("SELECT book_id, category_id FROM books WHERE book_id IN ({$in})")->fetchAll(PDO::FETCH_KEY_PAIR);
        $lockedKept = count(array_filter($locked, fn ($id) => (int) $now[$id] === $x));
        $freeBack = count(array_filter($free, fn ($id) => (int) $now[$id] !== $x));
        t("{$s} 鎖住的 " . count($locked) . " 本都還是人工分類", $lockedKept === count($locked), "保住 {$lockedKept}");
        t("{$s} 對照組：沒鎖的有被改回（{$freeBack}/" . count($free) . "）", $freeBack > 0);
        t("{$s} 報表有印鎖定本數", (bool) preg_match('/人工分類鎖定（不動分類）：(\d+) 本/u', $out, $m) && (int) $m[1] >= 1, $m[1] ?? '');
    } finally {
        $upd = $pdo->prepare('UPDATE books SET category_id = ? WHERE book_id = ?');
        foreach ($orig as $id => $cid) $upd->execute([$cid, $id]);
        $pdo->exec("DELETE FROM book_category_locks WHERE reason = 'test_category_locks_dev'");
    }
    $after = $pdo->query("SELECT book_id, category_id FROM books WHERE book_id IN ({$in})")->fetchAll(PDO::FETCH_KEY_PAIR);
    t("{$s} 測試書主分類已還原", $after == $orig);
}
t('鎖定表沒有測試殘留', (int) $pdo->query("SELECT COUNT(*) FROM book_category_locks WHERE reason = 'test_category_locks_dev'")->fetchColumn() === 0);
echo "結果：通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
