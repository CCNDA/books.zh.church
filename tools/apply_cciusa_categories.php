<?php
declare(strict_types=1);

/**
 * 套用休士頓證主(cciusa)官網分類 → 站內瀏覽分類（2027-01-02，Asana 1221840698953596）
 *
 * 改自 apply_tiendao_categories.php，邏輯相同，差別：
 *   - 對照表是 tools/cciusa_category_map.tsv（47 列，小霏 2027-01-02 定），不用另外建資料表。
 *   - --report=檔案：把「主要分類會變的書」列成 TSV（書號、書名、官網分類、原本、之後），給內容同工看。
 *   - 同一套書的上下冊官網分在不同類時，用 CCIUSA_SAME_AS 讓它們放一起。
 * 規則：只有這家有的書，整組換成對照後的分類；別家也有的書，主要分類不動，只多加標籤；
 *   人工定過分類的書（book_category_locks）都不動；非書（月曆、記事本、金句卡）只有這家有的才下架。
 *
 * 用法（主機 CLI）：
 *   php tools/apply_cciusa_categories.php --dry-run [--report=/tmp/x.tsv]
 *   php tools/apply_cciusa_categories.php [--report=/tmp/x.tsv]
 * 冪等可重跑。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require dirname(__DIR__) . '/app/lib/db.php';
require_once dirname(__DIR__) . '/app/lib/publish_lock.php'; // 後台恢復上架的書不再下架

$opt         = getopt('', ['dry-run', 'override-all', 'limit::', 'report:']);
$dry         = array_key_exists('dry-run', $opt);
$overrideAll = array_key_exists('override-all', $opt);
$limit       = (int) ($opt['limit'] ?? 0);
$report      = (string) ($opt['report'] ?? '');

/** 書號 → 跟哪一本放同一類：《耶穌（漫畫）》上冊官網在「聖經人物」、下冊在「兒童圖書」（小霏 2027-01-02 看到） */
const CCIUSA_SAME_AS = [107856 => 107855];

$pdo = db();
$pdo->exec('SET NAMES utf8mb4');

// ── 站內分類 name→id/code ──────────────────────────────────
$cats = []; $catCode = [];
foreach ($pdo->query('SELECT category_id, code, name FROM categories')->fetchAll() as $r) {
    $cats[$r['name']]    = (int) $r['category_id'];
    $catCode[$r['name']] = $r['code'];
}

// ── 對照表(鍵=官網分類編號)────────────────────────────────
$map = []; $unpub = []; $order = []; $srcName = [];
foreach (file(__DIR__ . '/cciusa_category_map.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if ($line[0] === '#') continue;
    [$code, $label, $name, $ord, $down] = explode("\t", $line);
    $map[$code] = $name === '' ? null : $name;
    $unpub[$code] = $down === '1'; $order[$code] = (int) $ord; $srcName[$code] = $label;
}
if (!$map) exit("tools/cciusa_category_map.tsv 是空的\n");
$missing = [];
foreach ($map as $g => $name) {
    if ($name !== null && $name !== '' && !isset($cats[$name])) $missing[] = "{$srcName[$g]}→{$name}";
}
if ($missing) exit('對映目標分類不存在:' . implode('、', array_unique($missing)) . "\n");

// ── 第一階段:逐書彙整 scheme='cciusa' 存證分類 ────────────────
$byBook = []; // book_id => ['source'=>?, 'codes'=>[code=>label]]
$catName = array_flip($cats);
$sql = "SELECT b.book_id, b.source, b.title, b.category_id, b.is_published, s.code, s.label
          FROM book_subjects bs
          JOIN subjects s ON s.subject_id = bs.subject_id AND s.scheme = 'cciusa'
          JOIN books    b ON b.book_id    = bs.book_id";
foreach ($pdo->query($sql) as $r) {
    $bid = (int) $r['book_id'];
    if (!isset($byBook[$bid])) {
        if ($limit && count($byBook) >= $limit) continue;
        $byBook[$bid] = ['source' => $r['source'], 'title' => $r['title'], 'cat' => $catName[(int) $r['category_id']] ?? '', 'pub' => (int) $r['is_published'], 'codes' => []];
    }
    $byBook[$bid]['codes'][(string) $r['code']] = $r['label'];
}
if (!$byBook) exit("找不到 scheme='cciusa' 的書(請先跑 import.php --source=cciusa)\n");

$ownCodes = array_map(fn($d) => array_keys($d['codes']), $byBook);
$changes = [];   // 主要分類會變、或會下架的書

// ── 第二階段:每本書寫一次 ─────────────────────────────────
if (!$dry) {
    $upSubjCat = $pdo->prepare("INSERT INTO subjects (scheme, code, label) VALUES ('cat', :c, :l)
                                ON DUPLICATE KEY UPDATE subject_id = LAST_INSERT_ID(subject_id)");
    $insBS   = $pdo->prepare('INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (:b, :s, :w)
                              ON DUPLICATE KEY UPDATE weight = VALUES(weight)');
    // 別家也有的書：只多加標籤，已經有的標籤連權重都不動（$insBS 會把別家給的權重蓋掉）
    $addBS   = $pdo->prepare('INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (:b, :s, 5)
                              ON DUPLICATE KEY UPDATE weight = weight');
    $delCat  = $pdo->prepare("DELETE bs FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id
                              WHERE bs.book_id = :b AND s.scheme = 'cat'");
    $updBook = $pdo->prepare('UPDATE books SET category_id = :cid WHERE book_id = :bid');
    $downPub = $pdo->prepare('UPDATE books SET is_published = 0 WHERE book_id = :bid' . keep_published_sql());
}
$catSubjId = [];
$catSid = function (string $name) use (&$catSubjId, &$upSubjCat, $catCode, $pdo): int {
    if (isset($catSubjId[$name])) return $catSubjId[$name];
    $upSubjCat->execute([':c' => $catCode[$name] ?? null, ':l' => $name]);
    return $catSubjId[$name] = (int) $pdo->lastInsertId();
};

$stats = []; $labelStats = []; $unmapped = []; $srcOnly = 0; $merged = 0; $multi = 0; $downs = 0; $done = 0;

if (!$dry) $pdo->beginTransaction();
// 人工分類（熊叔叔 12/21 TG 甲，Asana 1219443739920971）：表上的書整段分類都不動，只留各書房原生標籤
require_once dirname(__DIR__) . '/app/lib/category_locks.php';
$catLocked = category_locks($pdo);
$catLockSkip = 0;
foreach ($byBook as $bid => $d) {
    $isSrcOnly = ($d['source'] === 'cciusa');
    $isSrcOnly ? $srcOnly++ : $merged++;

    $codes = $ownCodes[CCIUSA_SAME_AS[$bid] ?? $bid] ?? $ownCodes[$bid];
    usort($codes, fn($a, $b) => ($order[$a] ?? 999) <=> ($order[$b] ?? 999));

    $mapped = [];
    $anyUnpub = false;
    foreach ($codes as $c) {
        $disp = $srcName[$c] ?? ($d['codes'][$c] ?: $c);
        $labelStats[$disp] = ($labelStats[$disp] ?? 0) + 1;
        // array_key_exists 而非 isset:internal_name 為 NULL 的純下架/存證列
        // isset 會誤判為未對映而跳過下架(8/17 衛理教訓)
        if (!array_key_exists($c, $map)) { $unmapped[$disp] = ($unmapped[$disp] ?? 0) + 1; continue; }
        if ($unpub[$c]) $anyUnpub = true;
        $target = $map[$c];
        if ($target !== null && $target !== '' && !in_array($target, $mapped, true)) $mapped[] = $target;
    }
    $willDown = $isSrcOnly && $anyUnpub;
    if ($willDown) $downs++;
    $after = $mapped && empty($catLocked[$bid]) && ($isSrcOnly || $overrideAll) ? $mapped[0] : $d['cat'];
    if ($after !== $d['cat'] || ($willDown && $d['pub'])) $changes[] = [$bid, $d['title'], implode('、', $d['codes']), $d['cat'], $after, $willDown && $d['pub'] ? '下架' : ''];

    if (!$mapped) {
        if ($willDown && !$dry) $downPub->execute([':bid' => $bid]);
        continue; // 無對映 → 分類交 classify 關鍵字回填
    }
    $primary = $mapped[0];
    if (count($mapped) >= 2) $multi++;
    $stats[$primary] = ($stats[$primary] ?? 0) + 1;

    if ($dry) continue;

    $replace = $isSrcOnly || $overrideAll;
    if (isset($catLocked[$bid])) {
        $catLockSkip++;
    } else {
        if ($replace) $delCat->execute([':b' => $bid]);
        foreach ($mapped as $i => $name) {
            if (!$replace) { $addBS->execute([':b' => $bid, ':s' => $catSid($name)]); continue; }
            $insBS->execute([':b' => $bid, ':s' => $catSid($name), ':w' => $i === 0 ? 10 : 5]);
        }
        if ($replace) $updBook->execute([':cid' => $cats[$primary], ':bid' => $bid]);
    }
    if ($willDown) $downPub->execute([':bid' => $bid]);

    if (++$done % 500 === 0) { $pdo->commit(); $pdo->beginTransaction(); echo "  已處理 {$done}…\n"; }
}
if (!$dry && $pdo->inTransaction()) $pdo->commit();
echo '人工分類鎖定（不動分類）：' . ($dry ? count(array_intersect_key($byBook, $catLocked)) . ' 本在本次對照內（試跑）' : $catLockSkip . ' 本') . "\n";

// ── 報表 ───────────────────────────────────────────────────
arsort($stats); arsort($labelStats);
echo "\n== 休士頓證主歸類 ==\n";
echo '共 ' . count($byBook) . " 本(cciusa-only {$srcOnly}、跨站合併 {$merged});"
   . "多分類(>=2 站內類):{$multi};非書下架:{$downs}\n";
echo "\n== 休士頓證主官網分類命中(書數)==\n";
foreach ($labelStats as $g => $n) echo sprintf("  %-34s %6d\n", $g, $n);
if ($unmapped) {
    arsort($unmapped);
    echo "\n== 未對映分類(已略過;如需歸類請補進 cciusa_category_map.tsv)==\n";
    foreach ($unmapped as $g => $n) echo sprintf("  %-34s %6d\n", $g, $n);
}
echo "\n== 對映後 primary 站內分類分布 ==\n";
foreach ($stats as $c => $n) echo sprintf("  %-8s %6d\n", $c, $n);

echo "\n主要分類會變或下架：" . count($changes) . " 本\n";
if ($report !== '') {
    $fh = fopen($report, 'w');
    foreach (array_merge([['書號', '書名', '官網分類', '原本', '之後', '下架']], $changes) as $row) fwrite($fh, implode("\t", array_map(fn($x) => strtr((string) $x, "\t\r\n", '   '), $row)) . "\n");
    fclose($fh);
    echo "明細：{$report}\n";
}
echo "\n" . ($dry ? '[dry-run 未寫入]' : '完成寫入') . "\n";
echo $dry
    ? "確認分布合理後,拿掉 --dry-run 再跑一次即寫入。\n"
    : "驗證(Navicat):\n"
    . "  SELECT COUNT(*) FROM subjects WHERE scheme='cciusa';\n"
    . "  SELECT c.name, COUNT(*) FROM books b JOIN categories c ON c.category_id=b.category_id\n"
    . "    JOIN editions e ON e.book_id=b.book_id AND e.source='cciusa'\n"
    . "    WHERE b.is_published=1 GROUP BY c.name ORDER BY 2 DESC;\n";
