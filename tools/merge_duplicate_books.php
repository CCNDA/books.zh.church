<?php
declare(strict_types=1);

/**
 * 重複書合併工具(2026-08-02)
 *
 * 背景:import.php 原規則「紀錄帶 ISBN 時不做模糊比對」,造成「A 站有 ISBN、
 * B 站同書無 ISBN」被拆成兩筆(診斷:同書名+作者分多筆共 525 組)。
 * 本工具把「正規化書名+第一作者」相同的多筆書合併為一筆(Work/Edition 模型:
 * 同作品的各站紀錄本就該是同 book 下的多個 edition)。
 *
 * 安全規則(存疑不合併):
 *   - 群組內非空 isbn13 有兩種以上 → 不自動合併,僅列入報表(可能是不同版本
 *     同名書,也可能是修訂版;交內容面判斷)。
 *   - 只處理 is_published=1 的書(下架書不參與,避免非書資料復活)。
 *   - 主檔挑選:有 isbn13 者優先 → 版本數多者 → book_id 小者(短網址較舊較穩)。
 *
 * 合併動作(單一交易,冪等可重跑):
 *   editions/reviews/book_clicks/links/media 改掛主檔;book_persons/
 *   book_subjects/book_series 以 UPDATE IGNORE 搬移(撞唯一鍵者刪除);
 *   books 平面欄位 COALESCE 補空;buy_links 併聯(URL 去重);extra 併鍵
 *   (同來源鍵以主檔為準,重複來源的副檔原始紀錄存為「{source}_dup{id}」,
 *   不丟任何資料);最後刪副檔書列。
 *
 * 用法(主機 CLI;--dry-run 與 --commit 一定要擇一,2026-12-27 起):
 *   php tools/merge_duplicate_books.php --dry-run          # 只列清單與統計
 *   php tools/merge_duplicate_books.php --dry-run --full   # dry-run 並列出每一組
 *   php tools/merge_duplicate_books.php --commit           # 寫入
 *   php tools/merge_duplicate_books.php --commit --limit=50  # 只處理前 50 組
 *
 * ★ 2026-12-27 修(Asana 1221359930458792 事故):原本沒帶 --dry-run 就直接寫入,
 *   未知參數也照跑 —— 有人在正式機打 --help 想看用法,結果整庫自動合併 68 組。
 *   現在:參數在連資料庫之前檢查;沒帶 --dry-run／--commit、兩個都帶、
 *   或出現任何不認得的參數(含 --help、-h)→ 印用法、exit 2,不連資料庫。
 *
 * 2026-09-14 新增 --pairs 模式(依人工複核過的配對清單合併):
 *   php tools/find_akow_duplicates.php                     # 產 review TSV
 *   (熊哥在 TSV 第一欄填「併入」或「不併」)
 *   php tools/merge_duplicate_books.php --pairs=crawler/data/akow_dup_review.tsv --dry-run
 *   php tools/merge_duplicate_books.php --pairs=crawler/data/akow_dup_review.tsv --commit
 *   併的方向固定「新書 → 既有書」;只認明確填「併入」的列,空白與「不併」一律跳過。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

/** 解析參數(2026-12-27):只認下列寫法,其餘一律拒絕。回傳 [選項, 錯誤訊息|null]。
 *  刻意不用 getopt():getopt 會默默忽略不認得的參數(--help 就是這樣被吃掉的)。 */
function merge_parse_args(array $args): array
{
    $o = ['dry' => false, 'commit' => false, 'full' => false, 'limit' => 0, 'pairs' => ''];
    foreach ($args as $a) {
        if ($a === '--dry-run')     { $o['dry'] = true; continue; }
        if ($a === '--commit')      { $o['commit'] = true; continue; }
        if ($a === '--full')        { $o['full'] = true; continue; }
        if (preg_match('/^--limit=([0-9]+)$/', $a, $m)) { $o['limit'] = (int) $m[1]; continue; }
        if (preg_match('/^--pairs=(.+)$/s', $a, $m))    { $o['pairs'] = $m[1]; continue; }
        return [$o, "不認得的參數:{$a}"];
    }
    if ($o['dry'] && $o['commit']) return [$o, '--dry-run 和 --commit 不能同時給'];
    if (!$o['dry'] && !$o['commit']) return [$o, '一定要明確給 --dry-run(只看)或 --commit(寫入)'];
    return [$o, null];
}

[$o, $argErr] = merge_parse_args(array_slice($argv, 1));
if ($argErr !== null) {
    fwrite(STDERR, $argErr . "\n\n"
        . "用法:\n"
        . "  php tools/merge_duplicate_books.php --dry-run [--full] [--limit=N]   只列清單,不寫入\n"
        . "  php tools/merge_duplicate_books.php --commit [--limit=N]             寫入正式合併\n"
        . "  php tools/merge_duplicate_books.php --pairs=FILE --dry-run|--commit   依人工複核清單\n"
        . "沒帶 --dry-run／--commit、或有不認得的參數(含 --help)都會拒絕,不連資料庫。\n");
    exit(2);
}

require dirname(__DIR__) . '/app/lib/db.php';

$dry   = $o['dry'];        // 與 --commit 互斥且必擇一,所以 !$dry 就是明確給了 --commit
$full  = $o['full'];
$limit = $o['limit'];
$pairs = $o['pairs'];      // 人工複核過的配對清單(見下)

/** 正規化:去空白+標點符號、轉小寫(2026-08-03 修:「某確類：…」與「某確類--…」
 *  等標點變體視為同名;誤合風險由「作者相同+多 ISBN 不合併」規則守住) */
function norm(?string $s): string
{
    return mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) $s), 'UTF-8');
}

/** 第一作者(與 import.php split_names 分隔符一致,另含 elim 的「/」)。
 *  2026-09-08 修:原字元集 hexdump 是 5b 3b 3b e3 80 81 —— 兩個半形分號、
 *  全形分號 U+FF1B 遺失(與 import.php:197 同一個退化),以全形分號分隔的
 *  作者串因此取到整串當第一作者、合併鍵算錯。改以 \u{} escape 書寫免疫退化。
 *  註:本函式不做括號感知(import.php split_delims 才有)—— 這裡只取第一段,
 *  且 norm() 會把標點全部去掉,括號差異不影響鍵值。 */
function first_author(?string $raw): string
{
    $p = preg_split('/[;' . "\u{FF1B}\u{3001}" . '\/]/u', (string) $raw);
    return norm(preg_replace('/\s*等$/u', '', trim($p[0] ?? '')));
}

$pdo = db();
$pdo->exec('SET NAMES utf8mb4');

// ── 模式二:依人工複核過的配對清單合併(--pairs=FILE,2026-09-14)──────
// 來源:tools/find_akow_duplicates.php 產出的 TSV,第 1 欄填「併入」者才生效。
// 欄位:判定 / 信心 / 理由 / 新id / 新書名 / 既有id / 既有書名 / …
// 併的方向固定是「新書 → 既有書」(既有書多半已有 ISBN 與較完整書名),
// 與模式一「有 isbn → 版本多 → id 小」的主檔挑選規則一致,但這裡由人決定配對。
// ★ 跳過未填或填「不併」的列;同一筆新書若被填了兩次「併入」,視為衝突並中止。
if ($pairs !== '') {
    if (!is_file($pairs)) exit("找不到配對清單:{$pairs}\n");
    $stGet = $pdo->prepare('SELECT book_id, title, author, isbn13, source,
                                   (SELECT COUNT(*) FROM editions e WHERE e.book_id = b.book_id) AS ed_cnt
                              FROM books b WHERE book_id = :id');
    $plans = [];
    $seen  = [];
    $ln = 0;
    foreach (file($pairs, FILE_IGNORE_NEW_LINES) as $line) {
        $ln++;
        $line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
        $c = explode("\t", $line);
        if ($ln === 1 || count($c) < 6) continue;                 // 標題列/空列
        if (trim($c[0]) !== '併入') continue;                      // 只認明確填「併入」
        $dupId  = (int) trim($c[3]);                               // 新書(將被併掉)
        $keepId = (int) trim($c[5]);                               // 既有書(保留)
        if (!$dupId || !$keepId || $dupId === $keepId) {
            exit("第 {$ln} 列 id 有問題:{$dupId} → {$keepId}\n");
        }
        if (isset($seen[$dupId])) {
            exit("第 {$ln} 列衝突:book_id {$dupId} 被指定併入兩個不同的書,請先修清單\n");
        }
        $seen[$dupId] = true;
        $stGet->execute([':id' => $keepId]); $keep = $stGet->fetch();
        $stGet->execute([':id' => $dupId]);  $dup  = $stGet->fetch();
        if (!$keep || !$dup) exit("第 {$ln} 列找不到書:{$dupId} / {$keepId}\n");
        $plans[] = [$keep, [$dup]];
    }
    echo '配對清單:' . count($plans) . " 組(只計填了「併入」的列)\n";
    if (!$plans) exit("沒有任何列填「併入」,結束。\n");
    if ($dry) {
        foreach ($plans as [$p, $d]) {
            echo "  ○ 保留 {$p['book_id']}「{$p['title']}」({$p['source']}"
               . ($p['isbn13'] ? ',isbn ' . $p['isbn13'] : ',無 isbn') . ")"
               . " ← 併入 {$d[0]['book_id']}「{$d[0]['title']}」({$d[0]['source']})\n";
        }
        echo "[dry-run 未寫入] 確認方向正確後把 --dry-run 換成 --commit 執行。\n";
        exit;
    }
    // ★ 2026-09-14 修:goto 會跳過自動分組區塊裡的 $stats 初始化,
    //   結尾報表因而噴 "Undefined variable $stats"(合併本身正常,只是數字印不出來)。
    //   這是 goto 最典型的坑 —— 跳過的不只是程式碼,還有變數初始化。
    $stats = ['groups' => count($plans), 'merged_books' => count($plans), 'skipped_isbn' => 0];
    goto execute_merge;      // 跳過自動分組,直接用這份 $plans
}

// ── 模式一:自動分組(書名+第一作者)────────────────────────
$groups = [];
$sqlBooks = "SELECT b.book_id, b.title, b.author, b.isbn13, b.source,
                    (SELECT COUNT(*) FROM editions e WHERE e.book_id = b.book_id) AS ed_cnt
               FROM books b WHERE b.is_published = 1";
foreach ($pdo->query($sqlBooks) as $r) {
    $t = norm($r['title']);
    $a = first_author($r['author']);
    if ($t === '' || $a === '') continue;   // 無作者的(聖經等)不自動合併
    $groups["$t|$a"][] = $r;
}
$groups = array_filter($groups, fn($g) => count($g) > 1);
ksort($groups);

$stats = ['groups' => 0, 'merged_books' => 0, 'skipped_isbn' => 0];
$plans = [];   // [primary, [dups...], note]
foreach ($groups as $key => $g) {
    $isbns = array_values(array_unique(array_filter(array_column($g, 'isbn13'))));
    if (count($isbns) > 1) {
        $stats['skipped_isbn']++;
        if ($full) {
            $ids = implode(',', array_column($g, 'book_id'));
            echo "[跳過:多 ISBN] {$g[0]['title']}(book_id: $ids;ISBN: " . implode('/', $isbns) . ")\n";
        }
        continue;
    }
    // 主檔:有 isbn → 版本多 → id 小
    usort($g, function ($x, $y) {
        return [(int) empty($x['isbn13']), -(int) $x['ed_cnt'], (int) $x['book_id']]
           <=> [(int) empty($y['isbn13']), -(int) $y['ed_cnt'], (int) $y['book_id']];
    });
    $primary = array_shift($g);
    $plans[] = [$primary, $g];
    $stats['groups']++;
    $stats['merged_books'] += count($g);
    if ($limit && $stats['groups'] >= $limit) break;
}

echo "候選群組:" . ($stats['groups'] + $stats['skipped_isbn']) . "(可自動合併 {$stats['groups']} 組、"
   . "多 ISBN 待人工 {$stats['skipped_isbn']} 組);將移除重複書 {$stats['merged_books']} 筆\n";

if ($dry) {
    foreach ($plans as [$p, $dups]) {
        $srcs = implode(',', array_unique(array_merge([$p['source']], array_column($dups, 'source'))));
        $line = "  ○ {$p['title']} ← 主 {$p['book_id']}({$p['source']}"
              . ($p['isbn13'] ? ',isbn' : '') . "),併入 "
              . implode(',', array_column($dups, 'book_id')) . " [$srcs]";
        if ($full || $stats['groups'] <= 60) echo $line . "\n";
    }
    echo "[dry-run 未寫入] 確認清單合理後把 --dry-run 換成 --commit 執行;完整逐組清單加 --full。\n";
    exit;
}

// ── 執行合併 ───────────────────────────────────────────────
execute_merge:
$stMoveEd    = $pdo->prepare('UPDATE editions    SET book_id = :p WHERE book_id = :d');
$stMoveRev   = $pdo->prepare('UPDATE reviews     SET book_id = :p WHERE book_id = :d');
$stMoveClk   = $pdo->prepare('UPDATE book_clicks SET book_id = :p WHERE book_id = :d');
$stMoveLink  = $pdo->prepare('UPDATE links       SET book_id = :p WHERE book_id = :d');
$stMoveMedia = $pdo->prepare('UPDATE media       SET book_id = :p WHERE book_id = :d');
$stMovePer   = $pdo->prepare('UPDATE IGNORE book_persons  SET book_id = :p WHERE book_id = :d');
$stMoveSub   = $pdo->prepare('UPDATE IGNORE book_subjects SET book_id = :p WHERE book_id = :d');
$stMoveSer   = $pdo->prepare('UPDATE IGNORE book_series   SET book_id = :p WHERE book_id = :d');
$stGetBook   = $pdo->prepare('SELECT * FROM books WHERE book_id = :id');
$stDelBook   = $pdo->prepare('DELETE FROM books WHERE book_id = :id');
// 人工分類（book_category_locks，Asana 1219443739920971）：副檔的鎖定改掛主檔，主檔分類照鎖定的分類；
// 主檔自己已鎖定就以主檔為準。表不存在（migration 未跑）時整段略過。
require_once dirname(__DIR__) . '/app/lib/category_locks.php';
$hasCatLocks = category_locks_table_exists($pdo);
if ($hasCatLocks) {
    $stLockGet  = $pdo->prepare('SELECT category_id FROM book_category_locks WHERE book_id = :id');
    $stLockMove = $pdo->prepare('INSERT IGNORE INTO book_category_locks (book_id, category_id, reason, locked_by, created_at)
                                 SELECT :p, category_id, LEFT(CONCAT(reason, \'（併自 #\', :d2, \'）\'), 200), locked_by, created_at
                                   FROM book_category_locks WHERE book_id = :d');
    $stLockDel  = $pdo->prepare('DELETE FROM book_category_locks WHERE book_id = :d');
    $stLockCat  = $pdo->prepare('UPDATE books SET category_id = :cid WHERE book_id = :id');
}
// 會員書庫（M2-2；Asana 1218125899197458）：合併重複書時把 member_books 搬到主檔（同一會員兩本都有時留 updated_at 較新者）；表未建時略過
require_once dirname(__DIR__) . '/app/lib/shelves.php';
$hasMemberBooks = shelf_table_exists($pdo, 'member_books');
// 各地讀書心得與影片（M3-1；Asana 1221671980210643）：fk_ber_book 故意不設 ON DELETE CASCADE，合併重複書時先將 book_external_reviews 搬到主檔；表未建時略過
require_once dirname(__DIR__) . '/app/lib/external_reviews.php';
$hasExternalReviews = ext_review_table_exists($pdo);
// 轉址表不在就不合併:併了卻沒記轉址,舊網址會變 404(先跑 database/migrations/2026-10-20_book_redirects.sql)
if (!$pdo->query("SHOW TABLES LIKE 'book_redirects'")->fetchColumn()) {
    fwrite(STDERR, "找不到 book_redirects 表,先跑 database/migrations/2026-10-20_book_redirects.sql 再合併\n"); exit(1);
}

// 2026-10-20 合併後舊書號 301 轉址(Asana 1219483419251976):被併的書號記進 book_redirects;
// 之前指向它的轉址一併改指新目標,不留轉址鏈
$stRedir     = $pdo->prepare('INSERT INTO book_redirects (old_book_id, new_book_id, reason) VALUES (:d, :p, \'merge\')
                              ON DUPLICATE KEY UPDATE new_book_id = VALUES(new_book_id)');
$stRedirFlat = $pdo->prepare('UPDATE book_redirects SET new_book_id = :p WHERE new_book_id = :d');
$stFill      = $pdo->prepare(
    'UPDATE books SET
       original_title = COALESCE(original_title, :ot), author = COALESCE(author, :au),
       publisher = COALESCE(publisher, :pub), publish_date = COALESCE(publish_date, :pd),
       isbn13 = COALESCE(isbn13, :i13), isbn10 = COALESCE(isbn10, :i10),
       page_count = COALESCE(page_count, :pc), binding = COALESCE(binding, :bd),
       language = COALESCE(language, :lg), series = COALESCE(series, :se),
       summary = COALESCE(summary, :su), keywords = COALESCE(keywords, :kw),
       cover_url = COALESCE(cover_url, :cv), category_id = COALESCE(category_id, :cid),
       buy_links = :bl, extra = :ex
     WHERE book_id = :id');

$done = 0;
$pdo->beginTransaction();
foreach ($plans as [$p, $dups]) {
    $stGetBook->execute([':id' => (int) $p['book_id']]);
    $prim = $stGetBook->fetch();
    if (!$prim) continue;
    $bl = $prim['buy_links'] ? (json_decode($prim['buy_links'], true) ?: []) : [];
    $ex = $prim['extra'] ? (json_decode($prim['extra'], true) ?: []) : [];
    $fill = array_fill_keys(['original_title','author','publisher','publish_date','isbn13','isbn10',
                             'page_count','binding','language','series','summary','keywords',
                             'cover_url','category_id'], null);

    foreach ($dups as $dRow) {
        $d = (int) $dRow['book_id'];
        $stGetBook->execute([':id' => $d]);
        $dup = $stGetBook->fetch();
        if (!$dup) continue;

        foreach ([$stMoveEd, $stMoveRev, $stMoveClk, $stMoveLink, $stMoveMedia,
                  $stMovePer, $stMoveSub, $stMoveSer] as $st) {
            $st->execute([':p' => (int) $p['book_id'], ':d' => $d]);
        }
        foreach ($fill as $k => $v) {
            if ($v === null && $dup[$k] !== null && $dup[$k] !== '') $fill[$k] = $dup[$k];
        }
        foreach (($dup['buy_links'] ? (json_decode($dup['buy_links'], true) ?: []) : []) as $l) {
            $bl[] = $l;
        }
        foreach (($dup['extra'] ? (json_decode($dup['extra'], true) ?: []) : []) as $srcKey => $recRaw) {
            if (!isset($ex[$srcKey])) $ex[$srcKey] = $recRaw;
            else $ex[$srcKey . '_dup' . $d] = $recRaw;   // 不丟資料
        }
        if ($hasCatLocks) {
            // 主檔已有鎖定、副檔也鎖在不同分類 → 以主檔為準，副檔的鎖定丟掉；印一行讓人知道
            $stLockGet->execute([':id' => $d]);
            $dupLock = $stLockGet->fetchColumn();
            $stLockGet->execute([':id' => (int) $p['book_id']]);
            $primLock = $stLockGet->fetchColumn();
            if ($dupLock !== false && $primLock !== false && (int) $dupLock !== (int) $primLock) {
                echo "  人工分類衝突：副檔 #{$d} 鎖分類 {$dupLock}、主檔 #{$p['book_id']} 鎖分類 {$primLock}，以主檔為準\n";
            }
            $stLockMove->execute([':p' => (int) $p['book_id'], ':d' => $d, ':d2' => (string) $d]);
            $stLockDel->execute([':d' => $d]);
        }
        if ($hasMemberBooks) {
            shelf_merge_book($pdo, (int) $p['book_id'], $d);
        }
        if ($hasExternalReviews) {
            ext_review_merge_book($pdo, (int) $p['book_id'], $d);
        }
        $stDelBook->execute([':id' => $d]);   // 殘餘撞鍵列由 FK CASCADE 清掉
        $stRedirFlat->execute([':p' => (int) $p['book_id'], ':d' => $d]);
        $stRedir->execute([':d' => $d, ':p' => (int) $p['book_id']]);
    }

    // buy_links URL 去重(保序)
    $seen = []; $bl2 = [];
    foreach ($bl as $l) {
        $u = is_array($l) ? ($l['url'] ?? '') : '';
        if ($u === '' || !isset($seen[$u])) { $bl2[] = $l; if ($u !== '') $seen[$u] = 1; }
    }

    $stFill->execute([
        ':ot' => $fill['original_title'], ':au' => $fill['author'], ':pub' => $fill['publisher'],
        ':pd' => $fill['publish_date'], ':i13' => $fill['isbn13'], ':i10' => $fill['isbn10'],
        ':pc' => $fill['page_count'], ':bd' => $fill['binding'], ':lg' => $fill['language'],
        ':se' => $fill['series'], ':su' => $fill['summary'], ':kw' => $fill['keywords'],
        ':cv' => $fill['cover_url'], ':cid' => $fill['category_id'],
        ':bl' => json_encode($bl2, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':ex' => json_encode($ex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':id' => (int) $p['book_id'],
    ]);
    if ($hasCatLocks) {   // 主檔有鎖定（自己的或剛從副檔搬來的）→ 主分類照鎖定
        $stLockGet->execute([':id' => (int) $p['book_id']]);
        $lockCid = $stLockGet->fetchColumn();
        if ($lockCid !== false) $stLockCat->execute([':cid' => (int) $lockCid, ':id' => (int) $p['book_id']]);
    }
    if (++$done % 100 === 0) { $pdo->commit(); $pdo->beginTransaction(); echo "  已合併 $done 組…\n"; }
}
if ($pdo->inTransaction()) $pdo->commit();

echo "完成:合併 {$done} 組、移除重複書 {$stats['merged_books']} 筆;多 ISBN 待人工 {$stats['skipped_isbn']} 組\n";
echo "驗證(Navicat):\n"
   . "  SELECT COUNT(*) FROM (SELECT e.book_id FROM editions e GROUP BY e.book_id\n"
   . "    HAVING COUNT(DISTINCT e.source)=3) t;  -- 三站交集應增加\n";
