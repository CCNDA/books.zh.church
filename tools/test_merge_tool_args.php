<?php
declare(strict_types=1);

/**
 * tools/merge_duplicate_books.php 參數守門測試(2026-12-27,Asana 1221359930458792 事故)
 *
 * 用法:php tools/test_merge_tool_args.php [要測的工具檔,預設同目錄 merge_duplicate_books.php](CI 有跑)
 *
 * 不連任何資料庫:把工具複製到暫存目錄,旁邊放一個假的 app/lib/db.php ——
 * 一被載入就寫下記號檔，db() 一被呼叫就丟例外。所以就算拿舊版(沒帶參數就寫入)來跑,
 * 也只會「碰到 db()」而不會真的寫庫;本測試用記號檔判斷工具有沒有走到連庫那一步。
 */

$tool = $argv[1] ?? __DIR__ . '/merge_duplicate_books.php';
if (!is_file($tool)) { fwrite(STDERR, "找不到工具:$tool\n"); exit(2); }

$sandbox = sys_get_temp_dir() . '/merge_args_test_' . bin2hex(random_bytes(6));
mkdir("$sandbox/tools", 0700, true);
mkdir("$sandbox/app/lib", 0700, true);
copy($tool, "$sandbox/tools/merge_duplicate_books.php");
$marker = "$sandbox/db_called";
file_put_contents("$sandbox/app/lib/db.php", <<<'PHP'
<?php
declare(strict_types=1);
touch(getenv('MERGE_TEST_MARKER'));   // 光是載入資料庫檔也算碰到（小鹿 1/2）
function db(): PDO
{
    touch(getenv('MERGE_TEST_MARKER'));
    throw new RuntimeException('stub db():測試用,不連資料庫');
}
PHP);

$pass = 0; $fail = 0;
function run_tool(string $sandbox, string $marker, array $args): array
{
    @unlink($marker);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$sandbox/tools/merge_duplicate_books.php");
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
    $env = ['MERGE_TEST_MARKER' => $marker, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $sandbox, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($p);
    return [$code, $out . $err, is_file($marker)];
}
function check(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ $label\n"; } else { $fail++; echo "  ✗ $label\n"; }
}

echo "一、要拒絕、而且不能碰到資料庫的寫法\n";
$reject = [
    [['--help'], '--help'],
    [['-h'], '-h'],
    [[], '沒帶任何參數'],
    [['--full'], '只帶 --full'],
    [['--limit=5'], '只帶 --limit'],
    [['--pairs=x.tsv'], '--pairs 沒帶 --dry-run／--commit'],
    [['--dry-run', '--commit'], '--dry-run 和 --commit 同時給'],
    [['--commit', '--bogus'], '--commit 加不認得的參數'],
    [['--commit', 'extra'], '--commit 加多餘的位置參數'],
    [['--commit', '--limit=abc'], '--limit 不是數字'],
    [['--commit', '--limit'], '--limit 沒給值'],
    [['--commit', '--pairs'], '--pairs 沒給檔名(舊版會變成整庫自動合併)'],
    [['--commit=1'], '--commit=1 這種寫法'],
];
foreach ($reject as [$args, $label]) {
    [$code, $text, $db] = run_tool($sandbox, $marker, $args);
    check($code === 2 && !$db && str_contains($text, '用法'), "$label → exit 2、印用法、沒連資料庫(實得 exit $code" . ($db ? '、有連庫' : '') . ')');
}

echo "二、合法寫法要通過參數檢查(走到連資料庫那一步)\n";
$accept = [
    [['--dry-run'], '--dry-run'],
    [['--dry-run', '--full'], '--dry-run --full'],
    [['--commit'], '--commit'],
    [['--commit', '--limit=50'], '--commit --limit=50'],
    [['--pairs=x.tsv', '--dry-run'], '--pairs=FILE --dry-run'],
    [['--pairs=x.tsv', '--commit'], '--pairs=FILE --commit'],
];
foreach ($accept as [$args, $label]) {
    [$code, $text, $db] = run_tool($sandbox, $marker, $args);
    check($db && !str_contains($text, '用法'), "$label → 通過參數檢查(實得 exit $code" . ($db ? '、有走到 db()' : '、沒走到 db()') . ')');
}

// 清理
@unlink($marker);
@unlink("$sandbox/tools/merge_duplicate_books.php");
@unlink("$sandbox/app/lib/db.php");
@rmdir("$sandbox/tools"); @rmdir("$sandbox/app/lib"); @rmdir("$sandbox/app"); @rmdir($sandbox);

echo "\n通過 {$pass}／失敗 {$fail}\n";
echo $fail ? "FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
