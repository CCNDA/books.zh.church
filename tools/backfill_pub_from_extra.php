<?php
declare(strict_types=1);

/**
 * 出版社／出版日期回填 —— 從 books.extra[來源] 的原始紀錄補回匯入時漏掉的值。
 *
 * 背景(2026-12-26,小霏抽查 cciusa;Asana 1221840943266840):
 *   cciusa／ccsg 爬蟲把欄位寫成 publisher_raw、pub_date,import.php 的 map_record() 只讀
 *   publisher、publish_date → 這兩個來源匯進來的版本出版社、出版日期全空,
 *   cciusa 新建的書(書層)也全空。import.php 已改(imp_field_aliases),這支補已經匯進來的。
 *
 * 規則(跟修好之後的 import.php 走同一條路,結果要等於「當初就讀對」):
 *   - 只補空的:editions.publisher_id／publish_date、books.publisher／publish_date 都用 COALESCE,
 *     有值的一律不動(合併進既有書的,書本身原值保留)。
 *   - 值的來源:books.extra[來源] 那筆原始紀錄;source_url 要跟這個版本一樣才用(不一樣就跳過、列出來)。
 *   - 出版社:imp_field_aliases → tidy → imp_clean_publisher → cap 100(跟 map_record 同);
 *     needs_zh_title 的紀錄,站上沒有同名出版社就不建不掛(跟 import.php 同)。
 *   - 日期:parse_date() 回 [書用, 版本用],跟 import.php 同。
 *   - 出版社名稱用 INSERT … ON DUPLICATE KEY 取回既有 id(跟 import.php 同),同名不會多開。
 *   - 可以重跑:第二次跑應該 0 筆要補。
 *
 * 用法:
 *   php tools/backfill_pub_from_extra.php --source=cciusa            # 試跑(預設),只印數字和樣本
 *   php tools/backfill_pub_from_extra.php --source=cciusa --commit   # 真的寫(單一交易)
 *   [--limit=N] 只看前 N 個版本(量時間用)
 *   [--only-existing-publishers] 站上沒有的出版社名稱不建不掛(日期照補),沒掛的名稱列出來
 *   [--list-publishers] 要新建／沒掛的出版社全部列出(預設只列前 30)
 *   [--map=檔案.json] 人工核過的對照表(小霏 12/26):{"整理後名稱": {"id": 既有 publisher_id}
 *       | {"new": "新建全名"} | {"empty": true}}。對照表有的照表(id 掛該出版社、書層寫它的名稱;
 *       empty 不掛出版社、日期照補);對照表沒有的名稱只掛站上既有的(等同 --only-existing-publishers)。
 *       不能跟 --only-existing-publishers 一起給(exit 2)。
 *       id 不存在就整支停(exit 2),不會半套。
 */

require_once dirname(__DIR__) . '/app/lib/db.php';
require_once __DIR__ . '/lib_import.php';
require_once __DIR__ . '/lib_pubdate.php';

// 只開放有這個問題的來源:爬蟲寫 publisher_raw／pub_date、沒有 publisher／publish_date 的
const BACKFILL_SOURCES = ['cciusa', 'ccsg'];

/** 同 import.php tidy():舊 bug 殘值(「出版社：」等純標籤)視為空 */
function bf_tidy(?string $s): ?string
{
    $s = trim((string) $s);
    if ($s === '' || preg_match('/^[^:：]{0,8}[:：]$/u', $s)) return null;
    return $s;
}

/** 同 import.php cap() */
function bf_cap(?string $s, int $n): ?string
{
    if ($s === null) return null;
    return mb_strlen($s, 'UTF-8') > $n ? mb_substr($s, 0, $n, 'UTF-8') : $s;
}

/**
 * 一筆原始紀錄 → [出版社名稱|null, 書用日期|null, 版本用日期|null]。
 * $pubMap:站上既有出版社名稱(needs_zh_title 時只准掛既有的)。
 */
function bf_values(array $raw, array $pubMap): array
{
    $r = imp_field_aliases($raw);
    $pub = bf_cap(imp_clean_publisher(bf_tidy(isset($r['publisher']) ? (string) $r['publisher'] : null))[0], 100);
    if (!empty($raw['needs_zh_title']) && $pub !== null && imp_pub_name($pub, $pubMap, true) === null) {
        $pub = null;
    }
    [$bDate, $eDate] = parse_date(isset($r['publish_date']) ? (string) $r['publish_date'] : null);
    return [$pub, $bDate, $eDate];
}

/**
 * 讀對照表 → 名稱 => 目標名稱|null(null = 不掛)。$idName:publisher_id => name_zh。
 * 格式不對或 id 不存在丟 InvalidArgumentException。
 */
function bf_load_map(array $json, array $idName): array
{
    $out = [];
    foreach ($json as $name => $v) {
        if (!is_string($name) || $name === '' || !is_array($v) || count($v) !== 1) {
            throw new InvalidArgumentException("對照表格式不對:" . json_encode([$name => $v], JSON_UNESCAPED_UNICODE));
        }
        if (isset($v['id'])) {
            if (!is_int($v['id']) || !isset($idName[$v['id']])) {
                throw new InvalidArgumentException("對照表 id 不存在:{$name} → " . json_encode($v['id']));
            }
            $out[$name] = $idName[$v['id']];
        } elseif (isset($v['new']) && is_string($v['new']) && trim($v['new']) !== '') {
            $out[$name] = bf_cap(trim($v['new']), 100);
        } elseif (($v['empty'] ?? null) === true) {
            $out[$name] = null;
        } else {
            throw new InvalidArgumentException("對照表格式不對:" . json_encode([$name => $v], JSON_UNESCAPED_UNICODE));
        }
    }
    return $out;
}

/**
 * 整理後的出版社名稱 → 這次要用的名稱(null = 不掛)。
 * 對照表有 → 照表;沒有 → 站上有同名才掛($onlyExisting 時),否則原名。第二個值:是否被略過(列給人看)。
 */
function bf_resolve_pub(?string $pub, ?array $map, bool $onlyExisting, array $pubMap): array
{
    if ($pub === null) return [null, false];
    if ($map !== null && array_key_exists($pub, $map)) return [$map[$pub], false];
    if ($onlyExisting && !isset($pubMap[$pub])) return [null, true];
    return [$pub, false];
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;   // 被 require(測試)時只給函式
}

$opt = getopt('', ['source:', 'commit', 'limit:', 'only-existing-publishers', 'list-publishers', 'map:']);
$source = (string) ($opt['source'] ?? '');
if (!in_array($source, BACKFILL_SOURCES, true)) {
    fwrite(STDERR, "用法:php tools/backfill_pub_from_extra.php --source=" . implode('|', BACKFILL_SOURCES) . " [--commit] [--limit=N]\n");
    exit(2);
}
$commit = array_key_exists('commit', $opt);
$onlyExisting = array_key_exists('only-existing-publishers', $opt);
// 兩個一起給時語意打架(表內 new 會新建、摘要卻寫「只掛既有」;大沈 12/26 審 7744afc),所以互斥:--map 本身就已經「表外只掛既有」
if ($onlyExisting && array_key_exists('map', $opt)) {
    fwrite(STDERR, "--map 與 --only-existing-publishers 不能一起用:--map 表外的名稱本來就只掛既有,表內的照表(含新建)。\n");
    exit(2);
}
$limit = isset($opt['limit']) ? max(1, (int) $opt['limit']) : null;

$pdo = db();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$t0 = microtime(true);

$pubMap = [];
$idName = [];
foreach ($pdo->query("SELECT name_zh, publisher_id FROM publishers") as $row) {
    $pubMap[$row['name_zh']] = (int) $row['publisher_id'];
    $idName[(int) $row['publisher_id']] = $row['name_zh'];
}
$map = null;
if (isset($opt['map'])) {
    $json = json_decode((string) @file_get_contents((string) $opt['map']), true);
    try {
        if (!is_array($json)) throw new InvalidArgumentException("讀不到對照表或不是 JSON:{$opt['map']}");
        $map = bf_load_map($json, $idName);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(2);
    }
}
$mapUsed = [];   // 對照表名稱 → 幾個版本(列出沒用到的)

$sql = "SELECT e.edition_id, e.book_id, e.source_url, e.publisher_id, e.publish_date AS e_date,
               b.publisher AS b_pub, b.publish_date AS b_date, b.extra
          FROM editions e JOIN books b ON b.book_id = e.book_id
         WHERE e.source = :s AND (e.publisher_id IS NULL OR e.publish_date IS NULL)
         ORDER BY e.edition_id" . ($limit ? " LIMIT {$limit}" : '');
$st = $pdo->prepare($sql);
$st->execute([':s' => $source]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$n = ['看的版本' => count($rows), '原始紀錄不符跳過' => 0, '原始值也沒有' => 0,
      '版本補出版社' => 0, '版本補日期' => 0, '書補出版社' => 0, '書補日期' => 0, '要新建出版社' => 0];
$newPubs = [];      // 出版社名稱 → 幾個版本
$skippedPubs = [];  // --only-existing-publishers 沒掛的名稱 → 幾個版本
$plan = [];       // [edition_id, book_id, pub|null(版本要補), eDate|null, bPub|null(書要補), bDate|null]
$samples = [];
$mismatch = [];
$bookDone = [];   // 同一本書只算一次(一本書在同來源只有一個版本,保險起見)

foreach ($rows as $row) {
    $extra = $row['extra'] ? (json_decode($row['extra'], true) ?: []) : [];
    $raw = $extra[$source] ?? null;
    if (!is_array($raw) || ($raw['source_url'] ?? null) !== $row['source_url']) {
        $n['原始紀錄不符跳過']++;
        if (count($mismatch) < 20) $mismatch[] = "edition {$row['edition_id']} book {$row['book_id']}";
        continue;
    }
    [$pub, $bDate, $eDate] = bf_values($raw, $pubMap);
    if ($map !== null && $pub !== null && array_key_exists($pub, $map)) $mapUsed[$pub] = ($mapUsed[$pub] ?? 0) + 1;
    $orig = $pub;
    [$pub, $skipped] = bf_resolve_pub($pub, $map, $onlyExisting || $map !== null, $pubMap);
    if ($skipped) {   // 站上沒有、對照表也沒有的出版社先不建不掛,列出來給人看
        $skippedPubs[$orig] = ($skippedPubs[$orig] ?? 0) + 1;
    }
    if ($pub === null && $eDate === null && $bDate === null) { $n['原始值也沒有']++; continue; }

    $ePub  = ($row['publisher_id'] === null && $pub !== null) ? $pub : null;
    $eDt   = ($row['e_date'] === null && $eDate !== null) ? $eDate : null;
    $first = !isset($bookDone[$row['book_id']]);
    $bookDone[$row['book_id']] = true;
    $bPub  = ($first && ($row['b_pub'] === null || $row['b_pub'] === '') && $pub !== null) ? $pub : null;
    $bDt   = ($first && $row['b_date'] === null && $bDate !== null) ? $bDate : null;
    if ($ePub === null && $eDt === null && $bPub === null && $bDt === null) { $n['原始值也沒有']++; continue; }

    if ($ePub !== null) $n['版本補出版社']++;
    if ($eDt !== null)  $n['版本補日期']++;
    if ($bPub !== null) $n['書補出版社']++;
    if ($bDt !== null)  $n['書補日期']++;
    if ($ePub !== null && !isset($pubMap[$ePub])) {
        if (!isset($newPubs[$ePub])) { $newPubs[$ePub] = 0; $n['要新建出版社']++; }
        $newPubs[$ePub]++;
    }
    $plan[] = [(int) $row['edition_id'], (int) $row['book_id'], $ePub, $eDt, $bPub, $bDt];
    if (count($samples) < 10) {
        $samples[] = "  book {$row['book_id']} edition {$row['edition_id']}:出版社 " . ($ePub ?? '（不動）')
                   . "／版本日期 " . ($eDt ?? '（不動）') . "／書出版社 " . ($bPub ?? '（不動）') . "／書日期 " . ($bDt ?? '（不動）');
    }
}

if ($commit && $plan) {
    $pdo->beginTransaction();
    try {
        $insPub = $pdo->prepare("INSERT INTO publishers (name_zh) VALUES (:n)
                                 ON DUPLICATE KEY UPDATE publisher_id = LAST_INSERT_ID(publisher_id)");
        $upE = $pdo->prepare("UPDATE editions SET publisher_id = COALESCE(publisher_id, :p),
                                                  publish_date = COALESCE(publish_date, :d)
                               WHERE edition_id = :id");
        $upB = $pdo->prepare("UPDATE books SET publisher = COALESCE(NULLIF(publisher, ''), :p),
                                               publish_date = COALESCE(publish_date, :d)
                               WHERE book_id = :id");
        foreach ($plan as [$eid, $bid, $ePub, $eDt, $bPub, $bDt]) {
            $pid = null;
            if ($ePub !== null) {
                if (!isset($pubMap[$ePub])) {
                    $insPub->execute([':n' => $ePub]);
                    $pubMap[$ePub] = (int) $pdo->lastInsertId();
                }
                $pid = $pubMap[$ePub];
            }
            if ($pid !== null || $eDt !== null) $upE->execute([':p' => $pid, ':d' => $eDt, ':id' => $eid]);
            if ($bPub !== null || $bDt !== null) $upB->execute([':p' => $bPub, ':d' => $bDt, ':id' => $bid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "寫入失敗,已整批還原:" . $e->getMessage() . "\n");
        exit(1);
    }
}

echo ($commit ? '[寫入]' : '[試跑,沒有寫]') . " 來源 {$source}" . ($limit ? "(--limit={$limit})" : '') . ($onlyExisting ? '(只掛站上既有出版社)' : '') . ($map !== null ? "(對照表 {$opt['map']})" : '') . "\n";
foreach ($n as $k => $v) echo "  {$k}:{$v}\n";
$fmt = function (array $m, bool $all): string {
    arsort($m);
    $out = [];
    foreach ($m as $k => $v) $out[] = "{$k}({$v})";
    return implode('、', $all ? $out : array_slice($out, 0, 30));
};
$listAll = array_key_exists('list-publishers', $opt);
if ($newPubs) echo "  要新建的出版社(名稱(版本數)" . ($listAll ? '' : ',前 30') . "):" . $fmt($newPubs, $listAll) . "\n";
if ($skippedPubs) echo "  站上沒有、這次不掛的出版社 " . count($skippedPubs) . " 個(" . array_sum($skippedPubs) . " 個版本" . ($listAll ? '' : ',前 30') . "):" . $fmt($skippedPubs, $listAll) . "\n";
if ($map !== null) {
    echo "  對照表 " . count($map) . " 個名稱,這次用到 " . count($mapUsed) . " 個(" . array_sum($mapUsed) . " 個版本)\n";
    $unused = array_diff_key($map, $mapUsed);
    if ($unused) echo "  對照表沒用到的名稱:" . implode('、', array_keys($unused)) . "\n";
}
if ($mismatch) echo "  原始紀錄不符(前 20):" . implode(';', $mismatch) . "\n";
echo "樣本:\n" . implode("\n", $samples) . "\n";
printf("用時 %.1f 秒\n", microtime(true) - $t0);
echo "done\n";
