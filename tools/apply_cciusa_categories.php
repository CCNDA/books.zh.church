<?php
declare(strict_types=1);

/**
 * 套用休士頓證主(cciusa)官網分類 → 站內瀏覽分類（2027-01-02，Asana 1221840698953596）
 *
 * 規則
 *   - 只有這家有的書：整組換成對照後的分類（tools/cciusa_category_map.tsv，47 列，小霏 2027-01-02 定）。
 *   - 別家也有的書（books.source 是別家，或 editions 有別家的版本）：主要分類、原有標籤和權重都不動，只補標籤。
 *   - 人工定過分類的書（book_category_locks）：整本不動，在下架名單上也不下架，只列出來。讀不到那張表就停，不當成「沒有人定過」。
 *   - 站內分類的標籤（subjects，scheme='cat'）少一個就停，不自己新增：新增了，還原時就要再判斷能不能刪。
 *   - 單獨指定的書（tools/cciusa_book_overrides.tsv）：照檔案放；下架也只看這份名單，書號和書名要對得上。
 *     官網分類是月曆、文具的書不在名單上時只提醒，不自動下架。
 *
 * 寫入
 *   - 先鎖住會動到的書和標籤，再算差別；全部在同一個交易，任何一筆不如預期就整批退回。
 *   - --backup 一定要給：每一本原本的、改完的分類、標籤（編號、權重）、上下架都存進去。
 *     順序是「鎖住 → 改 → 讀回核對 → 存備份檔並 sync → 等第二台也存好、雜湊一樣 → 才 COMMIT」，中間任何一步不成就整批退回。
 *     所以從讀到存都沒有空檔：這些書鎖著，匯入和後台要等（通常幾秒），備份的內容就是改之前最後的樣子。
 *   - 第二台怎麼回：存好備份檔會印一行「BACKUP <sha256> <路徑>」，然後等標準輸入一行「COPIED <sha256>」，
 *     等 CCIUSA_COPY_WAIT 秒（預設 120）沒來、或雜湊不同就退回。平常不用自己打，由 tools/apply_cciusa_remote.sh 做。
 *   - --undo 用那份檔還原：先逐欄核對現在的資料還是套用後的樣子（連標籤編號），有一本被別人動過、或後來有人定了分類，就整批停；還原後再逐欄核對一次。
 *
 * 用法（主機 CLI）
 *   php tools/apply_cciusa_categories.php --dry-run [--report=/tmp/x.tsv]
 *   php tools/apply_cciusa_categories.php --backup=/path/x.json [--report=/tmp/x.tsv]
 *   php tools/apply_cciusa_categories.php --undo=/path/x.json [--dry-run]
 *   php tools/apply_cciusa_categories.php --check=/path/x.json   只查不改：現在的資料是改之前、還是改之後的樣子（結果不明時用）
 * 可重跑：沒有差別的書不會寫。結束碼 0＝成功，1＝停下、沒有寫入，2＝COMMIT 時斷線、結果不明（用 --check 查）。
 * 其他結束碼（例如 255：PHP 自己出錯、ssh 斷線）一律當成結果不明：停下，先用 --check 查。
 * --check：0＝每一本都是改之後的樣子，3＝每一本都是改之前的樣子，4＝混在一起或有別的樣子（停下來問），1＝查不了。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__) . '/app/lib/db.php';
require_once dirname(__DIR__) . '/app/lib/publish_lock.php';   // 後台恢復上架的書不再下架
require_once dirname(__DIR__) . '/app/lib/category_locks.php'; // 人工分類

const TOOL = 'apply_cciusa_categories';

foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--(dry-run|one-copy|(backup|undo|check|report)=.+)$/', $arg)) {
        fwrite(STDERR, "不認得的參數：{$arg}\n");
        exit(1);
    }
}
$opt    = getopt('', ['dry-run', 'one-copy', 'backup:', 'undo:', 'check:', 'report:']);
$dry    = array_key_exists('dry-run', $opt);
$backup = (string) ($opt['backup'] ?? '');
$undo   = (string) ($opt['undo'] ?? '');
$check  = (string) ($opt['check'] ?? '');
$report = (string) ($opt['report'] ?? '');
if (($undo !== '' && $check !== '') || ($check !== '' && $backup !== '')) {
    fwrite(STDERR, "--check 不能跟 --undo、--backup 一起用\n");
    exit(1);
}
if ($undo === '' && $check === '' && !$dry && $backup === '') {
    fwrite(STDERR, "要寫入請給 --backup=檔案（存原本的資料，還原要用）；只想看結果請加 --dry-run\n");
    exit(1);
}

/** 讀 TSV，略過 # 開頭的說明；欄數不對就停 */
function tsv(string $file, int $cols): array
{
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) throw new RuntimeException("讀不到 {$file}");
    $rows = [];
    foreach ($lines as $i => $line) {
        if ($line[0] === '#') continue;
        $r = explode("\t", $line);
        if (count($r) !== $cols) throw new RuntimeException(basename($file) . ' 第 ' . ($i + 1) . " 行不是 {$cols} 欄");
        $rows[] = $r;
    }
    if (!$rows) throw new RuntimeException("{$file} 是空的");
    return $rows;
}

/** 寫檔並讀回核對；檔案已存在、寫不完整都算失敗 */
function write_file(string $file, string $body, bool $overwrite): void
{
    $fh = @fopen($file, $overwrite ? 'w' : 'x');
    if (!$fh) throw new RuntimeException("寫不進 {$file}" . ($overwrite ? '' : '（資料夾不能寫，或檔案已經存在）'));
    $ok = fwrite($fh, $body) === strlen($body) && fflush($fh) && fsync($fh);
    $ok = fclose($fh) && $ok;
    if (!$ok || file_get_contents($file) !== $body) throw new RuntimeException("{$file} 沒有寫完整");
}

/** 檔案、所在的資料夾、上一層資料夾都要真的寫進硬碟；少一層，斷電時檔案可能整個不見 */
function sync_to_disk(string $file): void
{
    $dir = dirname((string) realpath($file));
    exec('sync ' . implode(' ', array_map('escapeshellarg', [$file, $dir, dirname($dir)])) . ' 2>&1', $out, $rc);
    if ($rc !== 0) throw new RuntimeException("{$file} 沒有確定寫進硬碟：" . implode(' ', $out));
}

/** 等第二台說「我也存好了，雜湊是這個」；沒等到、不一樣都丟例外，讓整批退回 */
function wait_second_copy(string $file): void
{
    $sha = hash_file('sha256', $file);
    echo "BACKUP {$sha} {$file}\n";
    flush();
    $sec = (int) (getenv('CCIUSA_COPY_WAIT') ?: 120);
    $r = [STDIN]; $w = $e = null;
    if (!@stream_select($r, $w, $e, $sec)) throw new RuntimeException("等了 {$sec} 秒，第二台沒有回");
    $line = trim((string) fgets(STDIN));
    if ($line !== "COPIED {$sha}") throw new RuntimeException('第二台回的雜湊不一樣，或中途斷了');
}

/** 先把會動到、會看到的列全部鎖好（書、標籤、版本、人工分類表），之後才開始讀；邊鎖邊讀的話，後面讀到的可能是舊資料 */
function lock_rows(PDO $pdo, array $ids): void
{
    sort($ids);
    foreach (array_chunk($ids, 1000) as $part) {
        $in = implode(',', array_map('intval', $part));
        $pdo->query("SELECT book_id FROM books WHERE book_id IN ({$in}) ORDER BY book_id FOR UPDATE")->fetchAll();
        $pdo->query("SELECT book_subject_id FROM book_subjects WHERE book_id IN ({$in}) ORDER BY book_id FOR UPDATE")->fetchAll();
        $pdo->query("SELECT edition_id FROM editions WHERE book_id IN ({$in}) ORDER BY book_id LOCK IN SHARE MODE")->fetchAll();
    }
    $pdo->query('SELECT book_id FROM book_category_locks LOCK IN SHARE MODE')->fetchAll();
}

/**
 * 讀書現在的樣子（要寫入時先呼叫 lock_rows）。
 * @return array<int,array{title:string,source:string,cat:?int,pub:int,tags:array<int,array{0:int,1:int}>}>  tags: subject_id => [book_subject_id, weight]
 */
function load_state(PDO $pdo, array $ids): array
{
    $out = [];
    sort($ids);
    foreach (array_chunk($ids, 1000) as $part) {
        $in = implode(',', array_map('intval', $part));
        foreach ($pdo->query("SELECT book_id, title, source, category_id, is_published FROM books WHERE book_id IN ({$in}) ORDER BY book_id") as $r) {
            $out[(int) $r['book_id']] = ['title' => (string) $r['title'], 'source' => (string) $r['source'],
                'cat' => $r['category_id'] === null ? null : (int) $r['category_id'], 'pub' => (int) $r['is_published'], 'tags' => []];
        }
        foreach ($pdo->query("SELECT bs.book_subject_id, bs.book_id, bs.subject_id, bs.weight FROM book_subjects bs
                                JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cat'
                               WHERE bs.book_id IN ({$in}) ORDER BY bs.book_id, bs.subject_id") as $r) {
            $out[(int) $r['book_id']]['tags'][(int) $r['subject_id']] = [(int) $r['book_subject_id'], (int) $r['weight']];
        }
    }
    return $out;
}

/** 標籤只比 subject_id 和權重（算差別用：要新增的標籤還沒有編號） */
function weights(array $tags): array
{
    $w = array_map(fn($t) => (int) $t[1], $tags);
    ksort($w);
    return $w;
}

/** 從 $from 改到 $to，只寫有差別的；每一筆都要剛好改到一列，不然丟例外讓整批退回 */
function apply_change(PDO $pdo, int $bid, array $from, array $to): int
{
    static $q = null;
    $q ??= [
        'cat'  => $pdo->prepare('UPDATE books SET category_id = ? WHERE book_id = ? AND category_id <=> ?'),
        'down' => $pdo->prepare('UPDATE books SET is_published = 0 WHERE book_id = ? AND is_published = 1' . keep_published_sql()),
        'up'   => $pdo->prepare('UPDATE books SET is_published = 1 WHERE book_id = ? AND is_published = 0'),
        'del'  => $pdo->prepare('DELETE FROM book_subjects WHERE book_id = ? AND subject_id = ? AND weight = ?'),
        'ins'  => $pdo->prepare('INSERT INTO book_subjects (book_subject_id, book_id, subject_id, weight) VALUES (?, ?, ?, ?)'),
        'wt'   => $pdo->prepare('UPDATE book_subjects SET weight = ? WHERE book_id = ? AND subject_id = ? AND weight = ?'),
    ];
    $n = 0;
    $run = function (string $k, array $args) use ($q, $bid, &$n): void {
        $q[$k]->execute($args);
        if ($q[$k]->rowCount() !== 1) throw new RuntimeException("書 {$bid}：{$k} 應該改到 1 列，實際 {$q[$k]->rowCount()} 列");
        $n++;
    };
    if ($from['cat'] !== $to['cat']) $run('cat', [$to['cat'], $bid, $from['cat']]);
    if ($from['pub'] !== $to['pub']) $run($to['pub'] ? 'up' : 'down', [$bid]);
    foreach ($from['tags'] as $sid => $t) if (!isset($to['tags'][$sid])) $run('del', [$bid, $sid, $t[1]]);
    foreach ($to['tags'] as $sid => $t) {
        if (!isset($from['tags'][$sid])) $run('ins', [$t[0] ?: null, $bid, $sid, $t[1]]); // 還原時連原本的編號一起放回去
        elseif ((int) $from['tags'][$sid][1] !== (int) $t[1]) $run('wt', [$t[1], $bid, $sid, $from['tags'][$sid][1]]);
    }
    return $n;
}

function same_state(array $a, array $b): bool
{
    return $a['cat'] === $b['cat'] && $a['pub'] === $b['pub'] && weights($a['tags']) === weights($b['tags']);
}

/** 每一欄都一樣，包含標籤編號：同一個標籤刪掉再加回來，編號會變，也算被動過 */
function identical(array $a, array $b): bool
{
    $ids = array_map(fn($t) => (int) $t[0], $a['tags']);
    $idsB = array_map(fn($t) => (int) $t[0], $b['tags']);
    ksort($ids);
    ksort($idsB);
    return same_state($a, $b) && $ids === $idsB;
}

/** 寫入後在同一個交易裡讀回，要跟預期的一樣；回傳讀到的樣子（含新標籤的編號） */
function verify(PDO $pdo, array $books, string $want, callable $same): array
{
    $now = load_state($pdo, array_keys($books));
    foreach ($books as $bid => $b) {
        if (!isset($now[$bid]) || !$same($now[$bid], $b[$want])) throw new RuntimeException("書 {$bid}：寫入後讀回來跟預期不一樣");
    }
    return $now;
}

/** 讀這支工具存的備份檔；不是這支存的、不是這個庫的、是空的都停 */
function read_backup(string $file, string $dbName): array
{
    $raw = @file_get_contents($file);
    $j = $raw === false ? null : json_decode($raw, true);
    if (!is_array($j) || ($j['tool'] ?? '') !== TOOL || !is_array($j['books'] ?? null) || !$j['books']) throw new RuntimeException("{$file} 不是這支工具存的備份");
    if ($j['db'] !== $dbName) throw new RuntimeException("備份是 {$j['db']} 的，現在連的是 {$dbName}");
    return $j['books'];
}

/** COMMIT 送出去以後才斷線，資料庫可能已經存了、也可能沒有；這種不能說「沒有寫入」 */
final class OutcomeUnknown extends RuntimeException {}

function commit_or_unknown(PDO $pdo, string $file): void
{
    try {
        $done = $pdo->commit();
    } catch (Throwable $e) {
        throw new OutcomeUnknown("{$file}（{$e->getMessage()}）", 0, $e);
    }
    if (!$done) throw new OutcomeUnknown($file);
}

$write = !$dry;
try {
    $pdo = db();
    $pdo->exec('SET NAMES utf8mb4');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, '停下，沒有寫入：連不上資料庫（' . get_class($e) . ' ' . $e->getCode() . "）\n"); // 訊息裡可能有帳號，不印
    exit(1);
}
$oneCopy = array_key_exists('one-copy', $opt);
if ($oneCopy && !str_starts_with($dbName, 'books_cctest')) { // 少存一台的開關只給測試庫
    fwrite(STDERR, "--one-copy 只能用在測試庫\n");
    exit(1);
}

try {
    // category_locks() 在表不存在時會回空陣列，這裡不能當成沒有人定過
    if (!category_locks_table_exists($pdo)) throw new RuntimeException('找不到 book_category_locks（人工分類表），不敢動分類');

    // ── 只查不改：拿備份逐本逐欄比（分類、上下架、標籤編號和權重）────────
    if ($check !== '') {
        $books = read_backup($check, $dbName);
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $now = load_state($pdo, array_keys($books));
        $pdo->rollBack();
        $was = $done = 0; $other = [];
        foreach ($books as $bid => $b) {
            if (isset($now[$bid]) && identical($now[$bid], $b['before'])) $was++;
            elseif (isset($now[$bid]) && identical($now[$bid], $b['after'])) $done++;
            else $other[] = $bid . ' ' . (isset($now[$bid]) ? $now[$bid]['title'] : '（書不見了）');
        }
        $all = count($books);
        echo "備份裡 {$all} 本：改之前的樣子 {$was} 本、改之後的樣子 {$done} 本、兩個都不是 " . count($other) . " 本\n";
        if ($other) echo '  ' . implode("\n  ", array_slice($other, 0, 20)) . "\n";
        if ($done === $all) { echo "→ 全部是改之後的樣子\n"; exit(0); }
        if ($was === $all) { echo "→ 全部是改之前的樣子\n"; exit(3); }
        echo "→ 不一致，停下來問，不要套用也不要還原\n";
        exit(4);
    }

    // ── 還原 ───────────────────────────────────────────────
    if ($undo !== '') {
        $books = read_backup($undo, $dbName);
        $pdo->beginTransaction();
        lock_rows($pdo, array_keys($books));
        $now = load_state($pdo, array_keys($books));
        $catLocked = category_locks($pdo);
        $bad = [];
        foreach ($books as $bid => $b) {
            if (!isset($now[$bid])) $bad[] = "{$bid}（書不見了）";
            elseif (!identical($now[$bid], $b['after'])) $bad[] = "{$bid} {$now[$bid]['title']}（套用後又被改過）";
            elseif (!empty($catLocked[$bid]) && !identical($b['before'], $b['after'])) $bad[] = "{$bid} {$now[$bid]['title']}（後來有人定了分類）"; // 只差上下架也算
        }
        if ($bad) throw new RuntimeException("有 " . count($bad) . " 本跟套用後不一樣，整批不還原：\n  " . implode("\n  ", array_slice($bad, 0, 20)));
        $n = 0;
        foreach ($books as $bid => $b) $n += apply_change($pdo, (int) $bid, $now[$bid], $b['before']);
        verify($pdo, $books, 'before', 'identical');
        $write ? commit_or_unknown($pdo, "還原用的備份檔：{$undo}") : $pdo->rollBack();
        echo ($write ? '還原完成' : '[dry-run 已退回，沒有寫入] 可以還原') . '：' . count($books) . " 本、{$n} 個改動\n";
        exit(0);
    }

    // ── 站內分類、對照表、單獨指定的書 ─────────────────────
    $cats = []; $catCode = [];
    foreach ($pdo->query('SELECT category_id, code, name FROM categories') as $r) {
        $cats[$r['name']] = (int) $r['category_id'];
        $catCode[$r['name']] = $r['code'];
    }
    $catName = array_flip($cats);
    $map = []; $order = []; $srcName = []; $maybeNotBook = [];
    foreach (tsv(__DIR__ . '/cciusa_category_map.tsv', 5) as [$code, $label, $name, $ord, $flag]) {
        $map[$code] = $name; $order[$code] = (int) $ord; $srcName[$code] = $label; $maybeNotBook[$code] = $flag === '1';
    }
    $fixed = [];
    foreach (tsv(__DIR__ . '/cciusa_book_overrides.tsv', 5) as [$bid, $title, $name, $down]) $fixed[(int) $bid] = ['title' => $title, 'name' => $name, 'down' => $down === '1'];
    $missing = array_diff(array_filter(array_unique(array_merge(array_values($map), array_column($fixed, 'name')))), array_keys($cats));
    if ($missing) throw new RuntimeException('站內沒有這個分類：' . implode('、', $missing));

    // ── 先鎖、再讀 ─────────────────────────────────────────
    $ids = array_map('intval', $pdo->query("SELECT DISTINCT bs.book_id FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cciusa'")->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) throw new RuntimeException("找不到 scheme='cciusa' 的書（請先跑 import.php --source=cciusa）");
    $pdo->beginTransaction();
    if ($write) lock_rows($pdo, $ids);
    $state = load_state($pdo, $ids);
    $catLocked = category_locks($pdo);
    $in = implode(',', $ids);
    $codes = [];
    foreach ($pdo->query("SELECT bs.book_id, s.code, s.label FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cciusa' WHERE bs.book_id IN ({$in})") as $r) {
        $codes[(int) $r['book_id']][(string) $r['code']] = (string) $r['label'];
    }
    $otherStore = array_fill_keys(array_map('intval', $pdo->query("SELECT DISTINCT book_id FROM editions WHERE book_id IN ({$in}) AND NOT (source <=> 'cciusa')")->fetchAll(PDO::FETCH_COLUMN)), true);
    $keep = array_fill_keys(array_map('intval', $pdo->query("SELECT book_id FROM books WHERE book_id IN ({$in})" . (($k = keep_published_sql()) === '' ? ' AND 1 = 0' : " AND NOT (1 = 1{$k})"))->fetchAll(PDO::FETCH_COLUMN)), true);

    $catSid = [];
    foreach ($pdo->query("SELECT subject_id, label, code FROM subjects WHERE scheme = 'cat'") as $r) {
        if (isset($cats[$r['label']]) && (string) $r['code'] === (string) $catCode[$r['label']]) $catSid[$r['label']] = (int) $r['subject_id'];
    }
    $noTag = array_diff(array_filter(array_unique(array_merge(array_values($map), array_column($fixed, 'name')))), array_keys($catSid));
    if ($noTag) throw new RuntimeException("subjects 裡沒有這個分類的標籤（scheme='cat'）：" . implode('、', $noTag));

    // ── 逐本算「改完要長什麼樣」 ───────────────────────────
    $plan = []; $rows = []; $stats = []; $unmapped = []; $notice = []; $lockedDown = []; $fixedUsed = 0;
    $cnt = ['own' => 0, 'shared' => 0, 'locked' => 0, 'cat' => 0, 'down' => 0, 'keep' => 0, 'tagOnly' => 0];
    foreach ($state as $bid => $now) {
        $own = $now['source'] === 'cciusa' && !isset($otherStore[$bid]);
        $cnt[$own ? 'own' : 'shared']++;
        $fix = $fixed[$bid] ?? null;
        if ($fix && $fix['title'] !== $now['title']) throw new RuntimeException("單獨指定的書 {$bid} 書名對不上：名單「{$fix['title']}」、現在「{$now['title']}」");

        $own_codes = array_map('strval', array_keys($codes[$bid]));
        usort($own_codes, fn($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));
        $names = [];
        foreach ($own_codes as $c) {
            if (!array_key_exists($c, $map)) { $unmapped[$codes[$bid][$c]] = ($unmapped[$codes[$bid][$c]] ?? 0) + 1; continue; }
            if ($own && $maybeNotBook[$c] && !($fix['down'] ?? false)) $notice[$bid] = "{$bid}\t{$now['title']}\t{$srcName[$c]}";
            if ($map[$c] !== '' && !in_array($map[$c], $names, true)) $names[] = $map[$c];
        }
        if ($own && $fix) {
            $fixedUsed++;
            if ($fix['name'] !== '') $names = [$fix['name']];
        }

        if (isset($catLocked[$bid])) { // 人工定過的整本不動
            $cnt['locked']++;
            if ($own && $now['cat'] !== null) $stats[$catName[$now['cat']]] = ($stats[$catName[$now['cat']]] ?? 0) + 1;
            if ($own && ($fix['down'] ?? false) && $now['pub'] === 1) $lockedDown[] = "{$bid}\t{$now['title']}";
            continue;
        }
        $to = $now;
        if ($names && $own) {
            $to['cat'] = $cats[$names[0]];
            $to['tags'] = [];
            foreach ($names as $i => $name) $to['tags'][$catSid[$name]] = [$now['tags'][$catSid[$name]][0] ?? 0, $i === 0 ? 10 : 5];
        } elseif ($names) {
            foreach ($names as $name) $to['tags'][$catSid[$name]] ??= [0, 5];
        }
        if ($own && ($fix['down'] ?? false) && $now['pub'] === 1) {
            if (isset($keep[$bid])) $cnt['keep']++; // 後台恢復上架過，尊重
            else $to['pub'] = 0;
        }
        if ($own && $to['cat'] !== null) $stats[$catName[$to['cat']]] = ($stats[$catName[$to['cat']]] ?? 0) + 1;
        if (same_state($now, $to)) continue;

        $plan[$bid] = ['title' => $now['title'], 'before' => ['cat' => $now['cat'], 'pub' => $now['pub'], 'tags' => $now['tags']], 'after' => ['cat' => $to['cat'], 'pub' => $to['pub'], 'tags' => $to['tags']]];
        $c = $to['cat'] !== $now['cat']; $d = $to['pub'] !== $now['pub'];
        if ($c) $cnt['cat']++;
        if ($d) $cnt['down']++;
        if (!$c && !$d) { $cnt['tagOnly']++; continue; }
        $rows[] = [$bid, $now['title'], implode('、', $codes[$bid]), $catName[$now['cat']] ?? '', $catName[$to['cat']] ?? '', $d ? '下架' : ''];
    }

    // ── 報表 ───────────────────────────────────────────────
    arsort($stats); arsort($unmapped);
    echo '休士頓證主的書 ' . count($state) . " 本：只有這家有 {$cnt['own']}、別家也有 {$cnt['shared']}\n";
    echo "主要分類會變 {$cnt['cat']} 本、下架 {$cnt['down']} 本、只動標籤 {$cnt['tagOnly']} 本\n";
    echo "人工定過分類（不動）{$cnt['locked']} 本、單獨指定 {$fixedUsed} 本、後台恢復過所以不下架 {$cnt['keep']} 本\n";
    echo "\n== 只有這家有的書，改完的主要分類 ==\n";
    foreach ($stats as $c => $n) echo sprintf("  %-8s %6d\n", $c, $n);
    if ($unmapped) { echo "\n== 對照表沒有的官網分類（略過）==\n"; foreach ($unmapped as $g => $n) echo "  {$g}\t{$n}\n"; }
    if ($notice) echo "\n== 官網放在月曆、文具，但不在下架名單，請人看 ==\n  " . implode("\n  ", $notice) . "\n";

    // 名單上的書這次沒讀到（被刪、被合併、沒有官網分類）：照做不了，要說出來，不能默默跳過
    $gone = array_diff_key($fixed, $state);
    if ($gone) echo "\n== 單獨指定的名單上有 " . count($gone) . " 本找不到（可能刪了或合併了），沒有處理，請人看 ==\n  " . implode("\n  ", array_map(fn($b, $f) => "{$b}\t{$f['title']}", array_keys($gone), $gone)) . "\n";
    if ($lockedDown) echo "\n== 在下架名單，但人工定過分類，沒有下架，請人看 ==\n  " . implode("\n  ", $lockedDown) . "\n";

    if ($report !== '') {
        $tsv = '';
        foreach (array_merge([['書號', '書名', '官網分類', '原本', '之後', '下架']], $rows) as $row) $tsv .= implode("\t", array_map(fn($x) => strtr((string) $x, "\t\r\n", '   '), $row)) . "\n";
        write_file($report, $tsv, true);
        echo "\n主要分類會變或下架的 " . count($rows) . " 本列在 {$report}\n";
    }
    if ($dry) {
        $pdo->rollBack();
        echo "\n[dry-run 沒有寫入]\n";
        exit(0);
    }
    if (!$plan) {
        $pdo->rollBack();
        echo "\n沒有要改的（沒有存備份檔）\n";
        exit(0);
    }

    // ── 寫入 → 讀回 → 存備份（含新標籤的編號）→ 才 COMMIT ──────
    $n = 0;
    foreach ($plan as $bid => $p) $n += apply_change($pdo, $bid, $state[$bid], $p['after']);
    foreach (verify($pdo, $plan, 'after', 'same_state') as $bid => $now) $plan[$bid]['after'] = ['cat' => $now['cat'], 'pub' => $now['pub'], 'tags' => $now['tags']];
    write_file($backup, json_encode(['tool' => TOOL, 'db' => $dbName, 'at' => date('c'), 'books' => $plan], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n", false);
    sync_to_disk($backup);
    if (!$oneCopy) wait_second_copy($backup);
    commit_or_unknown($pdo, "備份檔：{$backup}");
    echo "\n完成寫入：" . count($plan) . " 本、{$n} 個改動\n原本的資料：{$backup}\n還原：php tools/apply_cciusa_categories.php --undo={$backup}\n";
} catch (OutcomeUnknown $e) {
    fwrite(STDERR, '結果不明：送出 COMMIT 時出錯，可能已經寫入、也可能沒有。請先用 --check 查，不要直接重跑；檔案都留著。' . $e->getMessage() . "\n");
    exit(2);
} catch (Throwable $e) {
    try {
        if ($pdo->inTransaction()) $pdo->rollBack();
    } catch (Throwable) {
        // 連線已經斷了：還沒送 COMMIT，資料庫會自己退回
    }
    fwrite(STDERR, '停下，沒有寫入：' . $e->getMessage() . "\n");
    exit(1);
}
