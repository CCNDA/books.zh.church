<?php
declare(strict_types=1);
/**
 * apply_cciusa_categories.php 的資料庫測試：建一個自己的小資料庫，真的寫入再核對，跑完刪掉。Asana 1221840698953596
 * 用法：CCIUSA_TEST_DB=books_cctest DB_HOST=… DB_USER=… DB_PASS=… php tests/test_cciusa_categories_db.php [工具路徑]
 * 庫名一定要是 books_cctest 開頭，而且不能已經存在，所以不會碰到別的庫。需要能建庫的帳號。
 */
$db = getenv('CCIUSA_TEST_DB') ?: '';
if (!preg_match('/^books_cctest\w*$/', $db)) { echo "CCIUSA_TEST_DB 要是 books_cctest 開頭\n"; exit(2); }
$root = dirname(__DIR__);
if (is_file("$root/config/app.local.php")) { echo "這個資料夾有 config/app.local.php，工具會連到那個庫，停\n"; exit(2); }
$tool = realpath($argv[1] ?? "$root/tools/apply_cciusa_categories.php");
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }

$conn = fn() => new PDO('mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';charset=utf8mb4', getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p = $conn();
$p->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); // 已經存在會直接失敗
$tmp = sys_get_temp_dir() . '/' . $db . '_' . getmypid();
mkdir($tmp, 0700);
register_shutdown_function(function () use ($conn, $db, $tmp) {
    $conn()->exec("DROP DATABASE `$db`");
    foreach (glob("$tmp/*") as $f) unlink($f);
    rmdir($tmp);
});
$p->exec("USE `$db`");
foreach ([
    'CREATE TABLE categories (category_id INT UNSIGNED PRIMARY KEY, code VARCHAR(40), name VARCHAR(50))',
    'CREATE TABLE books (book_id INT UNSIGNED PRIMARY KEY, title VARCHAR(255), source VARCHAR(50), category_id INT UNSIGNED NULL, is_published TINYINT)',
    'CREATE TABLE subjects (subject_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, scheme VARCHAR(20), code VARCHAR(40), label VARCHAR(150), UNIQUE (scheme, code, label))',
    'CREATE TABLE book_subjects (book_subject_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, book_id INT UNSIGNED, subject_id INT UNSIGNED, weight INT NOT NULL DEFAULT 0, UNIQUE (book_id, subject_id), FOREIGN KEY (subject_id) REFERENCES subjects (subject_id))',
    'CREATE TABLE editions (edition_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, book_id INT UNSIGNED, source VARCHAR(50), KEY (book_id))',
    'CREATE TABLE book_category_locks (book_id INT UNSIGNED PRIMARY KEY)',
    'CREATE TABLE nonbook_guard_log (id INT AUTO_INCREMENT PRIMARY KEY, book_id INT UNSIGNED, action VARCHAR(20), reviewed_at DATETIME)',
] as $sql) $p->exec($sql . ' ENGINE=InnoDB');

$C = [];
foreach (['聖經', '青少年家庭', '職場工作', '見證', '聖經研究', '神學', '心理', '教會復興', '福音', '靈修', '文學', '門徒造就', '詩本樂譜', '綜合其他'] as $i => $n) {
    $C[$n] = $i + 1;
    $p->prepare('INSERT INTO categories VALUES (?, ?, ?)')->execute([$i + 1, "c$i", $n]);
    if ($n !== '心理') $p->prepare("INSERT INTO subjects (scheme, code, label) VALUES ('cat', ?, ?)")->execute(["c$i", $n]); // 先少一個，看工具會不會停
}
foreach ([72 => '聖經', 306 => '小本書門徒生活', 60 => '見證/傳記', 70 => '身心關懷', 91 => '金句卡/紅包/文具', 92 => '電子書', 52 => '註釋解經', 9999 => '新分類'] as $c => $l)
    $p->prepare("INSERT INTO subjects (scheme, code, label) VALUES ('cciusa', ?, ?)")->execute([(string) $c, $l]);
$sid = fn(string $s, string $l): int => (int) $p->query("SELECT subject_id FROM subjects WHERE scheme = " . $p->quote($s) . " AND label = " . $p->quote($l))->fetchColumn();
$add = function (int $id, string $title, string $src, string $cat, int $pub, array $cc, array $tags, array $eds) use ($p, $C, $sid) {
    $p->prepare('INSERT INTO books VALUES (?, ?, ?, ?, ?)')->execute([$id, $title, $src, $C[$cat], $pub]);
    foreach ($cc as $l) $p->prepare('INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (?, ?, 1)')->execute([$id, $sid('cciusa', $l)]);
    foreach ($tags as $l => $w) $p->prepare('INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (?, ?, ?)')->execute([$id, $sid('cat', $l), $w]);
    foreach ($eds as $e) $p->prepare('INSERT INTO editions (book_id, source) VALUES (?, ?)')->execute([$id, $e]);
};
$add(1, '只有這家', 'cciusa', '綜合其他', 1, ['見證/傳記'], ['綜合其他' => 10, '福音' => 3], ['cciusa']);
$add(2, '兩個官網分類', 'cciusa', '福音', 1, ['註釋解經', '見證/傳記'], ['福音' => 10], ['cciusa']);
$add(3, '別家先有', 'campus', '福音', 1, ['見證/傳記', '註釋解經'], ['福音' => 10, '見證' => 7], ['campus', 'cciusa']);
$add(4, '這家先有、後來別家也有', 'cciusa', '福音', 1, ['見證/傳記'], ['福音' => 10], ['cciusa', 'tecman']);
$add(5, '人工定過', 'cciusa', '職場工作', 1, ['見證/傳記'], ['職場工作' => 10], ['cciusa']);
$p->exec('INSERT INTO book_category_locks VALUES (5)');
$add(6, '只有電子書分類', 'cciusa', '福音', 1, ['電子書'], ['福音' => 10], ['cciusa']);
$add(7, '聖經盒裝附月曆', 'cciusa', '福音', 1, ['聖經', '金句卡/紅包/文具'], ['福音' => 10], ['cciusa']);
$add(8, '要新增標籤的分類', 'cciusa', '福音', 1, ['身心關懷'], ['福音' => 10], ['cciusa']);
$add(9, '對照表沒有的分類', 'cciusa', '福音', 1, ['新分類'], ['福音' => 10], ['cciusa']);
$add(10, '已經放對', 'cciusa', '見證', 1, ['見證/傳記'], ['見證' => 10], ['cciusa']);
$add(11, '別的書房', 'campus', '福音', 1, [], ['福音' => 10], ['campus']);
$add(107477, '祈禱良伴', 'cciusa', '靈修', 1, ['小本書門徒生活'], [], ['cciusa']);
$add(107856, '耶穌上 (漫畫)', 'cciusa', '福音', 1, ['註釋解經'], ['福音' => 10], ['cciusa']);
$add(107966, '福音畫廊 (福音破冰卡)', 'cciusa', '福音', 1, ['金句卡/紅包/文具'], ['福音' => 10], ['cciusa']);

$dump = fn(): array => [$p->query('SELECT * FROM books ORDER BY book_id')->fetchAll(), $p->query('SELECT * FROM book_subjects ORDER BY book_subject_id')->fetchAll(), $p->query('SELECT * FROM subjects ORDER BY subject_id')->fetchAll()];
$cat = fn(int $id): string => (string) array_search((int) $p->query("SELECT category_id FROM books WHERE book_id = $id")->fetchColumn(), $C);
$pub = fn(int $id): int => (int) $p->query("SELECT is_published FROM books WHERE book_id = $id")->fetchColumn();
$tags = fn(int $id): array => array_map('intval', $p->query("SELECT s.label, bs.weight FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cat' WHERE bs.book_id = $id ORDER BY bs.weight DESC, s.label")->fetchAll(PDO::FETCH_KEY_PAIR));
$env = 'DB_NAME=' . escapeshellarg($db);
$run = function (string $args) use ($tool, $env): array { if (str_contains($args, '--backup=')) $args .= ' --one-copy'; exec("$env php " . escapeshellarg($tool) . " $args 2>&1", $l, $rc); return [$rc, implode("\n", $l)]; };
$n = 0;
$bk = function () use ($tmp, &$n): string { return "$tmp/b" . ++$n . '.json'; };
$stop = function (string $name, string $args, string $say) use ($run, $dump): void {
    $a = $dump(); [$rc, $o] = $run($args);
    t("{$name}：停下、沒有寫入", $rc === 1 && $dump() === $a && str_contains($o, $say), "rc=$rc " . mb_substr($o, -200));
};

// 真的走「等第二台」：$say 拿到工具印的雜湊，回傳要寫給它的那一行（null＝不回、直接關掉）；$during 在等的時候做
$second = function (string $args, callable $say, ?callable $during = null, int $wait = 20) use ($tool, $env): array {
    $h = proc_open("CCIUSA_COPY_WAIT=$wait $env php " . escapeshellarg($tool) . " $args 2>&1", [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $io);
    $o = ''; $seen = '';
    while (($l = fgets($io[1])) !== false) {
        $o .= $l;
        if (preg_match('/^BACKUP ([0-9a-f]{64}) (.+)$/', rtrim($l), $m)) {
            $seen = $m[1];
            if ($during) $during($m[2]);
            $x = $say($m[1], $m[2]);
            if ($x !== false) { if ($x !== null) fwrite($io[0], $x . "\n"); fclose($io[0]); }
        }
    }
    return [proc_close($h), $o, $seen];
};

echo "不該動的時候\n";
$stop('少一個站內分類的標籤', '--backup=' . $bk(), '心理');
$stop('少一個站內分類的標籤（試跑也要停）', '--dry-run', '心理');
$p->prepare("INSERT INTO subjects (scheme, code, label) VALUES ('cat', ?, '心理')")->execute(['c' . ($C['心理'] - 1)]);
$orig = $dump();
[$rc, $o] = $run("--dry-run --report=$tmp/dry.tsv");
t('試跑：沒有寫入', $rc === 0 && $dump() === $orig, $o);
$stop('沒給 --backup', '', '--backup');
$stop('舊參數 --override-all', "--override-all --backup=$tmp/z.json", '不認得');
file_put_contents("$tmp/have.json", 'x');
$stop('備份檔已經存在', "--backup=$tmp/have.json", '寫不進');
t('　原本那個檔沒有被蓋掉', file_get_contents("$tmp/have.json") === 'x');
$stop('備份資料夾不存在', "--backup=$tmp/no/x.json", '寫不進');
$stop('報表寫不進去', '--backup=' . $bk() . " --report=$tmp/no/x.tsv", '寫不進');
if (is_writable('/dev/full')) $stop('磁碟滿了（報表）', '--backup=' . $bk() . ' --report=/dev/full', '/dev/full');
$p->exec('RENAME TABLE book_category_locks TO x_locks');
$stop('人工分類表不見了', '--backup=' . $bk(), 'book_category_locks');
$stop('人工分類表不見了（試跑也要停）', '--dry-run', 'book_category_locks');
$p->exec('RENAME TABLE x_locks TO book_category_locks');
$p->exec("UPDATE books SET title = '改名了' WHERE book_id = 107477");
$stop('單獨指定的書名對不上', '--backup=' . $bk(), '107477');
$p->exec("UPDATE books SET title = '祈禱良伴' WHERE book_id = 107477");
$p->exec("CREATE TRIGGER boom BEFORE UPDATE ON books FOR EACH ROW BEGIN IF NEW.book_id = 107856 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boom'; END IF; END");
$stop('寫到一半資料庫出錯', '--backup=' . $bk(), 'boom');
$p->exec('DROP TRIGGER boom');
$p->exec("CREATE TRIGGER twist BEFORE UPDATE ON books FOR EACH ROW SET NEW.is_published = IF(NEW.book_id = 107856, 0, NEW.is_published)");
$stop('寫進去的跟預期不一樣', '--backup=' . $bk(), '讀回來');
$p->exec('DROP TRIGGER twist');
t('到這裡資料跟一開始一樣', $dump() === $orig);

echo "套用\n";
$b1 = $bk();
[$rc, $o] = $run("--backup=$b1 --report=$tmp/r.tsv");
t('結束碼 0', $rc === 0, $o);
t('只有這家有：換成官網分類，舊標籤拿掉', $cat(1) === '見證' && $tags(1) === ['見證' => 10], json_encode($tags(1), JSON_UNESCAPED_UNICODE));
t('兩個官網分類：優先序小的當主要，另一個當標籤', $cat(2) === '見證' && $tags(2) === ['見證' => 10, '聖經研究' => 5]);
t('別家先有：主要分類、原有權重不動，只補標籤', $cat(3) === '福音' && $tags(3) === ['福音' => 10, '見證' => 7, '聖經研究' => 5], json_encode($tags(3), JSON_UNESCAPED_UNICODE));
t('這家先有、別家也有版本：一樣不動主要分類', $cat(4) === '福音' && $tags(4) === ['福音' => 10, '見證' => 5]);
t('人工定過：完全不動', $cat(5) === '職場工作' && $tags(5) === ['職場工作' => 10]);
t('只有電子書分類、對照表沒有的分類：不動', $cat(6) === '福音' && $cat(9) === '福音' && $tags(6) === ['福音' => 10] && str_contains($o, '新分類'));
t('同時在聖經和文具類：放聖經、不下架，列出來請人看', $cat(7) === '聖經' && $pub(7) === 1 && str_contains($o, "7\t聖經盒裝附月曆"));
t('原本沒有的標籤會補上', $cat(8) === '心理' && $tags(8) === ['心理' => 10]);
t('單獨指定的照名單放', $cat(107477) === '靈修' && $tags(107477) === ['靈修' => 10] && $cat(107856) === '青少年家庭' && $tags(107856) === ['青少年家庭' => 10]);
$named = array_map(fn($l) => (int) $l, array_filter(file("$root/tools/cciusa_book_overrides.tsv"), fn($l) => $l[0] !== '#' && trim($l) !== ''));
preg_match('/名單上有 (\d+) 本找不到[^\n]*\n((?:  \d+\t[^\n]*\n)+)/u', $o . "\n", $m);
preg_match_all('/^  (\d+)\t/m', $m[2] ?? '', $mm);
$lost = array_map('intval', $mm[1]); $want = array_values(array_diff($named, [107477, 107856, 107966])); sort($lost); sort($want);
t('名單上找不到的書剛好都列出來', $want !== [] && $lost === $want && (int) ($m[1] ?? 0) === count($want), json_encode([$lost, $want]));
t('下架名單上的下架，其他都還在', $pub(107966) === 0 && (int) $p->query('SELECT COUNT(*) FROM books WHERE is_published = 0')->fetchColumn() === 1);
t('別的書房的書不動', $cat(11) === '福音' && $tags(11) === ['福音' => 10]);
$rep = array_map(fn($l) => (int) $l, array_slice(file("$tmp/r.tsv"), 1)); sort($rep);
t('報表剛好列出主要分類會變或下架的 6 本', $rep === [1, 2, 7, 8, 107856, 107966], implode(',', $rep));
t('試跑的報表跟正式的一樣', file_get_contents("$tmp/dry.tsv") === file_get_contents("$tmp/r.tsv"));
$done = $dump();
t('subjects 整張表沒有動', $done[2] === $orig[2]);
$saved = [];
foreach (json_decode(file_get_contents($b1), true)['books'] as $id => $b) foreach ($b['after']['tags'] as $s => $x) $saved[] = [$x[0], $id, $s, $x[1]];
$real = array_map(fn($x) => array_map('intval', array_values($x)), $p->query("SELECT bs.* FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cat' WHERE bs.book_id IN (1,2,3,4,7,8,107477,107856,107966)")->fetchAll());
sort($saved); sort($real);
t('備份檔記的改完的樣子跟資料庫每一欄都一樣（含新編號）', $saved === $real, json_encode([$saved, $real]));
$b2 = $bk();
[$rc, $o] = $run("--backup=$b2");
t('再跑一次：沒有要改的、沒有寫入、不留空備份', $rc === 0 && $dump() === $done && str_contains($o, '沒有要改的') && !is_file($b2), $o);

echo "只查不改（--check）\n";
$chk = function (string $name, string $file, int $want, string $say) use ($run, $dump): void {
    $a = $dump(); [$rc, $o] = $run("--check=$file");
    t($name, $rc === $want && str_contains($o, $say) && $dump() === $a, "rc=$rc $o");
};
$chk('套用完：全部是改之後', $b1, 0, '→ 全部是改之後的樣子');
$p->exec('UPDATE books SET is_published = 1 WHERE book_id = 107966');
$chk('只有上下架不一樣：不一致', $b1, 4, '不一致');
$p->exec('UPDATE books SET is_published = 0 WHERE book_id = 107966');
// 書 3 主要分類不變、只補標籤：只看「主要分類會變幾本」會看不出來
$tagBook = $p->query('SELECT * FROM book_subjects WHERE book_id = 3 AND weight = 5')->fetch();
$p->exec("DELETE FROM book_subjects WHERE book_subject_id = {$tagBook['book_subject_id']}");
$chk('只少一個補上去的標籤：不一致', $b1, 4, '不一致');
$j = json_decode(file_get_contents($b1), true); $j['books'] = [3 => $j['books'][3]]; file_put_contents("$tmp/tag.json", json_encode($j));
$chk('　只看那一本（主要分類本來就沒有要變）：說是改之前', "$tmp/tag.json", 3, '→ 全部是改之前的樣子');
$p->exec("INSERT INTO book_subjects VALUES ({$tagBook['book_subject_id']}, 3, {$tagBook['subject_id']}, 5)");
$p->exec("UPDATE book_subjects SET book_subject_id = 999999 WHERE book_subject_id = {$tagBook['book_subject_id']}");
$chk('只有標籤編號不一樣：不一致', $b1, 4, '兩個都不是 1 本');
$p->exec("UPDATE book_subjects SET book_subject_id = {$tagBook['book_subject_id']} WHERE book_subject_id = 999999");
$chk('　測試自己改回來了', $b1, 0, '→ 全部是改之後的樣子');
$stop('拿別的檔來查', "--check=$tmp/have.json", '不是這支工具');
$j = json_decode(file_get_contents($b1), true); $j['tool'] = 'apply_logos_categories'; file_put_contents("$tmp/other.json", json_encode($j));
$stop('拿別支工具存的備份來查（格式一樣）', "--check=$tmp/other.json", '不是這支工具');
$stop('--check 跟 --undo 一起給', "--check=$b1 --undo=$b1", '不能');

echo "還原\n";
[$rc, $o] = $run("--undo=$b1 --dry-run");
t('還原試跑：沒有寫入', $rc === 0 && $dump() === $done, $o);
foreach (["UPDATE books SET category_id = {$C['文學']} WHERE book_id = 1" => "UPDATE books SET category_id = {$C['見證']} WHERE book_id = 1",
          'UPDATE books SET is_published = 0 WHERE book_id = 2' => 'UPDATE books SET is_published = 1 WHERE book_id = 2',
          'UPDATE book_subjects SET weight = 6 WHERE book_id = 3 AND weight = 5' => 'UPDATE book_subjects SET weight = 5 WHERE book_id = 3 AND weight = 6',
          'INSERT INTO book_category_locks VALUES (1)' => 'DELETE FROM book_category_locks WHERE book_id = 1'] as $do => $back) {
    $p->exec($do); $stop("套用後被人改過（{$do}）", "--undo=$b1", '整批不還原'); $p->exec($back);
}
// 107966 本來就在「綜合其他」的話，套用只會下架它；這裡把備份檔改成那個樣子，看只差上下架的書被鎖定後會不會又被上架
$j = json_decode(file_get_contents($b1), true);
$j['books'] = [107966 => $j['books'][107966]];
$j['books'][107966]['before']['cat'] = $j['books'][107966]['after']['cat'];
$j['books'][107966]['before']['tags'] = $j['books'][107966]['after']['tags'];
file_put_contents("$tmp/down.json", json_encode($j));
$p->exec('INSERT INTO book_category_locks VALUES (107966)');
$stop('只下架過的書，後來有人定了分類', "--undo=$tmp/down.json", '後來有人定了分類');
t('　那本還是下架', $pub(107966) === 0);
$p->exec('DELETE FROM book_category_locks WHERE book_id = 107966');
[$rc, $o] = $run("--undo=$tmp/down.json --dry-run");
t('　對照：沒有人定過就可以還原', $rc === 0 && str_contains($o, '可以還原：1 本、1 個改動'), $o);
$row = $p->query("SELECT * FROM book_subjects WHERE book_id = 1 AND subject_id = " . $sid('cat', '見證'))->fetch();
$p->exec("DELETE FROM book_subjects WHERE book_subject_id = {$row['book_subject_id']}");
$p->exec("INSERT INTO book_subjects (book_id, subject_id, weight) VALUES ({$row['book_id']}, {$row['subject_id']}, {$row['weight']})");
$stop('同一個標籤刪掉再加回來、權重一樣（只有編號變）', "--undo=$b1", '整批不還原');
$p->exec("UPDATE book_subjects SET book_subject_id = {$row['book_subject_id']} WHERE book_id = 1 AND subject_id = {$row['subject_id']}");
t('　測試自己改回來了', $dump() === $done);
$stop('拿別的檔當備份', "--undo=$tmp/have.json", '不是這支工具');
$j = json_decode(file_get_contents($b1), true); $j['db'] = 'books_other'; file_put_contents("$tmp/o.json", json_encode($j));
$stop('拿別的庫的備份', "--undo=$tmp/o.json", 'books_other');
$p->exec("CREATE TRIGGER boom BEFORE UPDATE ON books FOR EACH ROW BEGIN IF NEW.book_id = 107856 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boom'; END IF; END");
$stop('還原到一半資料庫出錯', "--undo=$b1", 'boom');
$p->exec('DROP TRIGGER boom');
[$rc, $o] = $run("--undo=$b1");
t('還原：三張表每一列（含編號、權重、上下架）都跟一開始一樣', $rc === 0 && $dump() === $orig, $o);
$chk('還原完再查：全部是改之前', $b1, 3, '→ 全部是改之前的樣子');
$stop('還原兩次', "--undo=$b1", '整批不還原');
[$rc] = $run('--backup=' . $bk());
$k = fn(array $d) => [$d[0], array_map(fn($r) => [$r['book_id'], $r['subject_id'], $r['weight']], $d[1])];
$x = $k($dump()); $y = $k($done); sort($x[1]); sort($y[1]);
t('還原後再套用：結果跟第一次一樣', $rc === 0 && $x === $y);

echo "後台恢復上架過的\n";
$p->exec('UPDATE books SET is_published = 1 WHERE book_id = 107966');
$p->exec("INSERT INTO nonbook_guard_log (book_id, action, reviewed_at) VALUES (107966, 'restored', NOW())");
[$rc, $o] = $run('--backup=' . $bk());
t('不再下架，也不出錯', $rc === 0 && $pub(107966) === 1, $o);

echo "人工定過、又在下架名單\n";
$p->exec('DELETE FROM nonbook_guard_log');
$p->exec('INSERT INTO book_category_locks VALUES (107966)');
$a = $dump();
[$rc, $o] = $run('--backup=' . $bk());
t('整本不動、不下架，列出來請人看', $rc === 0 && $dump() === $a && $pub(107966) === 1 && str_contains($o, '沒有下架，請人看') && str_contains($o, "107966\t"), $o);
$p->exec('DELETE FROM book_category_locks WHERE book_id = 107966');
$run('--backup=' . $bk());
t('　對照：沒有人定過就照名單下架', $pub(107966) === 0);

echo "同時有人在改\n";
$p->exec("UPDATE books SET category_id = {$C['福音']} WHERE book_id = 1");
$q = $conn(); $q->exec("USE `$db`");
$q->beginTransaction();
$q->exec("UPDATE books SET category_id = {$C['文學']} WHERE book_id = 1");
$q->exec('INSERT INTO book_category_locks VALUES (1)');
$b = $bk();
$h = proc_open("$env php " . escapeshellarg($tool) . " --backup=$b --one-copy 2>&1", [1 => ['pipe', 'w']], $pipes);
usleep(1500000);
$wait = proc_get_status($h)['running'];
$q->commit();
$o = stream_get_contents($pipes[1]);
$st = proc_close($h);
t('別人正在定分類：工具會等，等到以後照最新的算、尊重他定的，正常結束', $wait && $st === 0 && $cat(1) === '文學', "wait=" . json_encode($wait) . ' ' . $cat(1) . " rc=$st $o");

echo "第二台存好才 COMMIT\n";
$p->exec('DELETE FROM book_category_locks WHERE book_id = 1');
$a = $dump();
foreach (['雜湊不一樣' => fn($h) => 'COPIED ' . str_repeat('0', 64), '說不行' => fn($h) => 'NO', '沒說話就斷了' => fn($h) => null] as $name => $say) {
    [$rc, $o, $h] = $second('--backup=' . $bk(), $say);
    t("第二台{$name}：停下、沒有寫入", $h !== '' && $rc === 1 && $dump() === $a && str_contains($o, '沒有寫入'), "rc=$rc $o");
}
[$rc, $o, $h] = $second('--backup=' . $bk(), fn($h) => false, null, 1);
t('第二台一直沒回：時間到就停下、沒有寫入', $h !== '' && $rc === 1 && $dump() === $a && str_contains($o, '第二台沒有回'), "rc=$rc $o");
$f = $bk(); $mid = null; $blocked = false; $same = false;
[$rc, $o, $h] = $second("--backup=$f", fn($h) => "COPIED $h", function (string $path) use ($conn, $db, $C, $dump, $a, &$mid, &$blocked, &$same) {
    $mid = $dump() === $a;   // 別的連線看到的還是原本的
    $same = is_array(json_decode((string) file_get_contents($path), true)['books'] ?? null);
    $x = $conn(); $x->exec("USE `$db`"); $x->exec('SET innodb_lock_wait_timeout = 1');
    try { $x->exec("UPDATE books SET category_id = {$C['文學']} WHERE book_id = 1"); } catch (PDOException $e) { $blocked = str_contains($e->getMessage(), '1205'); }
});
t('等第二台的時候：還沒有寫入、備份檔已經完整', $mid && $same);
t('等第二台的時候：別人改不了這些書（從讀到寫沒有空檔）', $blocked);
t('第二台說好了才寫入', $rc === 0 && $dump() !== $a && str_contains($o, '完成寫入'), "rc=$rc $o");
t('回的雜湊就是備份檔的', $h === hash_file('sha256', $f));
[$rc] = $run("--undo=$f");
t('　用這份還原得回去', $rc === 0 && $dump() === $a);
exec("$env DB_USER=nobody_cctest php " . escapeshellarg($tool) . ' --dry-run 2>&1', $l1, $rc); $o = implode("\n", $l1);
t('連不上資料庫：結束碼 1、說沒有寫入、不印帳號', $rc === 1 && str_contains($o, '連不上資料庫') && !preg_match('/@|nobody/', $o), "rc=$rc $o");

$p->exec("CREATE DATABASE `x_$db`");
exec('DB_NAME=' . escapeshellarg("x_$db") . ' php ' . escapeshellarg($tool) . " --backup=$tmp/x.json --one-copy 2>&1", $l2, $rc);
$p->exec("DROP DATABASE `x_$db`");
t('少存一台的開關只給測試庫', $rc === 1 && str_contains(implode($l2), '只能用在測試庫'), implode($l2));
mkdir("$tmp/bin"); file_put_contents("$tmp/bin/sync", "#!/bin/sh\nexit 1\n"); chmod("$tmp/bin/sync", 0755);
exec('PATH=' . escapeshellarg("$tmp/bin") . ":\"\$PATH\" $env php " . escapeshellarg($tool) . ' --one-copy --backup=' . $bk() . ' 2>&1', $l3, $rc);
t('備份檔沒有確定寫進硬碟：停下、沒有寫入', $rc === 1 && $dump() === $a && str_contains(implode($l3), '寫進硬碟'), implode($l3));
unlink("$tmp/bin/sync");

echo "整條走一次（apply_cciusa_remote.sh，主機用本機代替）\n";
$remote = function (string $mode, string $extra = '') use ($root, $tool, $env, $tmp): array {
    $b = dirname($tool, 2);
    exec("$env $extra VIA=" . escapeshellarg('bash -c') . " BOOKS=" . escapeshellarg($b) . " RBAK=" . escapeshellarg("$tmp/r") . " COPY=" . escapeshellarg("$tmp/c") . " bash " . escapeshellarg("$root/tools/apply_cciusa_remote.sh") . " $mode 2>&1", $l, $rc);
    return [$rc, implode("\n", $l)];
};
[$rc, $o] = $remote('--dry-run');
t('試跑：沒有寫入', $rc === 0 && $dump() === $a && str_contains($o, 'dry-run'), "rc=$rc $o");
file_put_contents("$tmp/bin/sha256sum", "#!/bin/sh\ncat >/dev/null; echo bad\n"); chmod("$tmp/bin/sha256sum", 0755);
[$rc, $o] = $remote('--apply', 'PATH=' . escapeshellarg("$tmp/bin") . ':"$PATH"');
t('抄到第二台的那份壞了：主機退回、沒有寫入', $rc === 1 && $dump() === $a && str_contains($o, '第二台沒有存好'), "rc=$rc $o");
sleep(1);
[$rc, $o] = $remote('--apply');
$c = glob("$tmp/c/*/apply.json"); $c = end($c);
t('套用：寫入、核對過、第二台有一份一樣的', $rc === 0 && $dump() !== $a && str_contains($o, '每一本都核對過') && $c && hash_file('sha256', $c) === hash_file('sha256', str_replace("$tmp/c", "$tmp/r", $c)), "rc=$rc $o");
t('　只有一台的備份檔也還原得回去', $run("--undo=$c")[0] === 0 && $dump() === $a);
exec('rm -rf ' . escapeshellarg("$tmp/r") . ' ' . escapeshellarg("$tmp/c") . ' ' . escapeshellarg("$tmp/bin"));

echo "送出 COMMIT 時斷線\n";
// 另一條連線先擋住 COMMIT（BACKUP STAGE），等工具卡在 COMMIT 再砍它的連線。只擋這一下，擋住時別的庫的 COMMIT 也會等
$cut = function (string $args, string $state) use ($conn, $env, $tool, $db): array {
    $b = $conn(); $k = $conn();
    foreach (['START', 'FLUSH', 'BLOCK_DDL', 'BLOCK_COMMIT'] as $x) $b->exec("BACKUP STAGE $x");
    try {
        $h = proc_open("$env php " . escapeshellarg($tool) . " $args" . (str_contains($args, "--backup=") ? " --one-copy" : "") . " 2>&1", [1 => ['pipe', 'w']], $pipes);
        $id = 0;
        for ($i = 0; $i < 100 && !$id; $i++) { usleep(50000); $id = (int) $k->query("SELECT id FROM information_schema.processlist WHERE db = '$db' AND info = '$state' AND id NOT IN (CONNECTION_ID())")->fetchColumn(); }
        if ($id) $k->exec("KILL CONNECTION $id");
        // 等那條連線真的不見了才放開，不然 COMMIT 有時會搶先成功，測到的就不是「沒有寫進去」
        for ($i = 0; $id && $i < 100 && $k->query("SELECT COUNT(*) FROM information_schema.processlist WHERE id = $id")->fetchColumn(); $i++) usleep(50000);
    } finally { $b->exec('BACKUP STAGE END'); }
    $o = stream_get_contents($pipes[1]);
    return [proc_close($h), $o, $id];
};
$p->exec("UPDATE books SET category_id = {$C['福音']} WHERE book_id = 2");
$f = $bk();
[$rc, $o, $id] = $cut("--backup=$f", 'COMMIT');
t('套用：說結果不明、結束碼 2、備份檔留著、不說沒有寫入', $id > 0 && $rc === 2 && str_contains($o, '結果不明') && str_contains($o, $f) && !str_contains($o, '沒有寫入') && is_array(json_decode((string) @file_get_contents($f), true)['books'] ?? null), "id=$id rc=$rc $o");
$chk('　這次真的沒寫進去：--check 說是改之前', $f, 3, '→ 全部是改之前的樣子');
$f = $bk(); $run("--backup=$f");
[$rc, $o, $id] = $cut("--undo=$f", 'COMMIT');
t('還原：一樣說結果不明、檔案留著', $id > 0 && $rc === 2 && str_contains($o, '結果不明') && !str_contains($o, '沒有寫入') && is_file($f), "id=$id rc=$rc $o");
$chk('　這次還原沒有做成：--check 說是改之後', $f, 0, '→ 全部是改之後的樣子');

echo "\n通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
