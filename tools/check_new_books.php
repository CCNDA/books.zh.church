<?php
declare(strict_types=1);
/**
 * 匯入前守門:把「爬蟲檔裡會被判成新書的那些」拿去和站上既有書目做**寬鬆**比對,
 * 產出候選對照表供人工複核。唯讀,不寫任何資料。
 *
 * ════════ 為什麼需要這支 ════════
 * import.php 的「新書 N」只代表**沒比對到**,不代表站上沒有。
 *   2026-09-15 麥種:報「新書 100」,實際 95 本是站上已有的書。
 *   2026-09-22 浸信會:報「新書 316」,抽 30 本用書名去站上搜,**27 本搜得到(90%)**。
 * 根因不是某一支程式壞掉,是 import 的合併鍵**當搜尋條件時太嚴**:
 *   ISBN 命中是硬條件;比不到就退到 fuzzy_key = 正規化書名 + 第一作者,而
 *     - 來源書名常缺副標(站上有):「追求屬靈的得與失」vs「追求屬靈的得與失:評基督宗教…」
 *     - 來源作者常帶英文原名:「萊特 (Christopher J. H. Wright)」vs 站上「萊特」
 *   兩個鍵都對不上 → 報成新書。
 * ★ 陷阱 28 的另一面:same_work() 那組判準**當否決條件安全、當搜尋條件危險**;
 *   這裡反過來——搜尋條件太嚴,漏掉的重複沒有任何徵兆,只會在站上長出兩本一樣的書。
 *
 * ════════ 這支刻意不做什麼 ════════
 * - **不改 import.php 的合併邏輯**。那是共用檔,一動就影響全站既有三萬多次跨站合併。
 * - **不自動合併**。輸出是候選清單,由人判斷;寧可多列幾筆讓人刪,不要漏列。
 * - 比對只用書名(正規化後雙向前綴/包含),**不看作者** —— 作者寫法不一致正是漏比的原因,
 *   拿它當條件會重蹈覆轍。作者只印出來給人眼核對。
 *
 * 用法:
 *   php tools/check_new_books.php --file=crawler/data/bappress_books.jsonl --source=bappress
 *   php tools/check_new_books.php --file=... --source=... --out=/tmp/bappress_dup.tsv
 *   php tools/check_new_books.php --file=... --source=... --min=6   # 前綴比對最短字數
 */

require __DIR__ . '/../app/lib/db.php';
require_once __DIR__ . '/lib_dupmatch.php';   // dm_title_edition_last()
require_once __DIR__ . '/lib_newbook_match.php';   // 2026-12-16 四件修正：號碼鍵、ISBN10↔13、存在性不跟隨轉向、不看出版社

/* 2026-12-16（bappress ⑦，Asana 1220589757038674）：
 *   --live=https://books.zh.church  逐本實打站上書頁（不跟隨轉向），多一欄「站上實測」；預設不打。 */
$opt    = getopt('', ['file:', 'source:', 'out::', 'min::', 'limit::', 'split::', 'live::']);
$live   = '';
if (array_key_exists('live', $opt)) {
    // getopt 的 live:: 是選擇性值：「--live」或「--live https://…」（空白分開）都拿不到值，以前會安靜不打（小布 12/16 建議 3）
    if (!is_string($opt['live']) || !preg_match('#^https?://#', $opt['live'])) {
        fwrite(STDERR, "--live 要寫成 --live=https://books.zh.church（等號、http 開頭）\n");
        exit(2);
    }
    $live = rtrim($opt['live'], '/');
}
$file   = $opt['file'] ?? null;
$source = $opt['source'] ?? null;
$out    = $opt['out'] ?? null;
$split  = $opt['split'] ?? null;     // 前綴:會產生 {前綴}_ok.jsonl 與 {前綴}_hold.jsonl
$minLen = max(4, (int) ($opt['min'] ?? 6));
$limit  = (int) ($opt['limit'] ?? 0);
if (!$file || !$source) {
    exit("用法:php tools/check_new_books.php --file=xxx.jsonl --source=代碼 "
       . "[--out=x.tsv] [--split=/tmp/前綴] [--min=6] [--limit=N] [--live=https://books.zh.church]\n");
}
if (!is_file($file)) {
    exit("找不到檔案:$file\n");
}

/** 書名正規化:只保留中日韓與英數,其餘(標點空白,全形半形都算)一律丟。
 * ★ 刻意用**白名單**而不是列舉標點的黑名單:全形逗號/冒號/括號寫進原始碼時
 *   會退化成半形重複(陷阱 11),黑名單會靜默失效而且看不出來。 */
function norm_title(?string $s): string
{
    if ($s === null || $s === '') {
        return '';
    }
    preg_match_all('/[0-9A-Za-z\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}\x{f900}-\x{faff}]+/u', $s, $m);
    // ★ 一律轉小寫:第一版沒轉,於是
    //   「氧OXYGEN-靈修系列12(修訂版)」與站上「《氧Oxygen》靈修系列修訂版12」
    //   因為大小寫不同而比不到 —— 這兩本明明是同一本。
    //   英文書名在這批資料裡很多(NIV、ACCS、MTS…),不轉小寫會系統性漏比。
    // 2026-12-07:去完標點再把版次詞移到最後,「…10(修訂版)」與「…修訂版10」才比得上(Asana 1221227925748198)
    return dm_title_edition_last(mb_strtolower(implode('', $m[0]), 'UTF-8'));
}

$pdo = db();

// ── 1. 載入站上既有書目(含下架:「有沒有收過」與「有沒有上架」是兩件事)──
echo "載入站上書目…\n";
$rows = $pdo->query(
    "SELECT book_id, title, author, publisher, isbn13, isbn10, is_published FROM books"
)->fetchAll(PDO::FETCH_ASSOC);

$byIsbn = [];      // isbn13 → book_id（import.php 同定義：books.isbn13 ＋ identifiers ISBN13）
$byKey  = [];      // 比對鍵 → [book_id…]（2026-12-16：identifiers ISBN13／ISBN10／STORE＋books.isbn13／isbn10，ISBN10 轉 13；同號多本都留）
$index  = [];      // 正規化書名 → [book_id, …]
$books  = [];      // book_id → 列
$published = [];   // book_id → is_published（存在性判斷用）
foreach ($rows as $r) {
    $id = (int) $r['book_id'];
    $books[$id] = $r;
    $published[$id] = (int) $r['is_published'];
    if (!empty($r['isbn13'])) {
        $byIsbn[$r['isbn13']] = $id;
    }
    foreach ([$r['isbn13'], $r['isbn10']] as $v) {
        foreach (nbm_id_keys($v) as $k) {
            $byKey[$k][$id] = $id;
        }
    }
    // ※ identifiers 那一段在迴圈外補,見下
    $n = norm_title($r['title']);
    if ($n !== '') {
        $index[$n][] = $id;
    }
}
/* ★★ ISBN 索引必須和 import.php 用**完全相同的定義**,否則兩邊數字會各說各話。
 * import.php(第 429–437 行)的 isbnMap 是**兩個來源的聯集**:
 *     books.isbn13   +   identifiers(id_type='ISBN13')JOIN editions
 * 第一版這支只讀了 books.isbn13,結果:
 *     全檔比對時   工具 3,488 vs import 3,491(差 3)
 *     切檔後       工具 3,488 vs import 3,489(差 1)
 * 方向是**我低估了 ISBN 命中** —— 更要緊的是反過來:被擋進 hold 的那些,
 * 可能其實 import 會用 identifiers 裡的 ISBN 正確合併,那就白擋了。
 * ★ 對帳守門員那張票(1218194268650259)第 1 條講的就是這件事:
 *   兩支工具對同一件事用不同定義,數字必然對不上,而且看起來像資料有問題。 */
$n0 = count($byIsbn);
foreach ($pdo->query(
    "SELECT e.book_id, i.id_value FROM identifiers i
       JOIN editions e ON e.edition_id = i.edition_id
      WHERE i.id_type = 'ISBN13'") as $r) {
    $byIsbn[$r['id_value']] = (int) $r['book_id'];
}
printf("ISBN 索引:books.isbn13 %d 筆 + identifiers 補 %d 筆 = %d(與 import.php 同定義)\n",
    $n0, count($byIsbn) - $n0, count($byIsbn));

/* 2026-12-16 第 2、3 件：比站上**所有** edition identifiers（ISBN13、ISBN10、STORE 欄裡的 ISBN／條碼），
 * ISBN10 一律轉 13 碼當鍵，所以來源 10 碼對站上 13 碼（或反過來）也比得上。
 * ★ 這比 import.php 寬：import 只認 ISBN13。只有這裡比得上、import 比不到的那些，
 *   import 會建成新書 → 要擱置（hold）給人看，**不能放進 ok**，見下面 id_hit_ext。 */
foreach ($pdo->query(
    "SELECT e.book_id, i.id_value FROM identifiers i
       JOIN editions e ON e.edition_id = i.edition_id
      WHERE i.id_type IN ('ISBN13', 'ISBN10', 'STORE')") as $r) {   // 只收會放書號的三種（小布 12/16 建議 2）
    foreach (nbm_id_keys($r['id_value']) as $k) {
        $byKey[$k][(int) $r['book_id']] = (int) $r['book_id'];
    }
}
printf("號碼索引(所有 identifiers + books.isbn13/isbn10,ISBN10 轉 13):%d 個鍵\n", count($byKey));

/* 第 1 件：存在性不跟隨轉向。被合併掉的書號記在 book_redirects(舊→新),站上 301 到新號。 */
$redirects = [];
if ($pdo->query("SHOW TABLES LIKE 'book_redirects'")->fetchColumn()) {
    foreach ($pdo->query("SELECT old_book_id, new_book_id FROM book_redirects") as $r) {
        $redirects[(int) $r['old_book_id']] = (int) $r['new_book_id'];
    }
}
printf("轉址表 %d 筆\n", count($redirects));

/** 實打站上書頁，不跟隨轉向（--live）。 */
function live_check(string $base, int $id): array
{
    $ch = curl_init($base . '/book/' . $id);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'books.zh.church check_new_books']);
    $hdr  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $loc = preg_match('/^location:\s*(\S+)/mi', $hdr, $m) ? $m[1] : null;
    usleep(300000);   // 一秒最多三本，別打太快
    return nbm_live_state($code, $loc);
}

// 前綴比對用:把正規化書名依「前 N 字」分桶,避免 65,000 × 316 的全比對
// ★ PHP 陷阱:**純數字的字串當陣列鍵會被自動轉成 int**(「365」→ 365),
//   於是 foreach 取出來的 $n 是 int,mb_strlen(int) 在 PHP 8 直接 TypeError。
//   站上真的有書名正規化後全是數字(例:「365」),所以這不是理論問題。
//   一律轉回字串再用;存進桶裡的值也要是字串,否則 str_starts_with() 一樣會炸。
$bucket = [];
foreach ($index as $n => $ids) {
    $n = (string) $n;
    if (mb_strlen($n, 'UTF-8') >= $minLen) {
        $bucket[mb_substr($n, 0, $minLen, 'UTF-8')][] = $n;
    }
}
printf("站上 %d 本(其中有 ISBN %d 本);前綴桶 %d 個\n", count($books), count($byIsbn), count($bucket));

// ── 2. 逐筆檢查來源檔 ──
$fh = fopen($file, 'r');
/* --split:把來源檔切成兩份(熊哥 2026-09-22 裁示「先匯 214 本」)
 *   {前綴}_ok.jsonl   = ISBN 已在站上的 + 書名也找不到的 → 這份拿去 import
 *   {前綴}_hold.jsonl = 書名在站上找得到的(幾乎確定 + 疑似)→ 擱置待人工複核
 * ★ ISBN 已命中的那批**要放進 ok**:它們會併進既有書、補上浸信會的購書連結,
 *   那正是收這個來源最主要的價值,不是「新書數」。
 * ★ 兩份筆數相加必須等於原檔,程式最後會自己驗;對不上就是切壞了。 */
$okFh = $holdFh = null;
if ($split) {
    $okFh   = fopen($split . '_ok.jsonl', 'w');
    $holdFh = fopen($split . '_hold.jsonl', 'w');
}
$stat = ['read' => 0, 'isbn_hit' => 0, 'id_hit_ext' => 0, 'exact' => 0, 'prefix' => 0, 'common' => 0, 'none' => 0,
         'w_ok' => 0, 'w_hold' => 0];

/** 兩個正規化書名的共同前綴字數。 */
function common_prefix_len(string $a, string $b): int
{
    $la = mb_strlen($a, 'UTF-8');
    $lb = mb_strlen($b, 'UTF-8');
    $n  = min($la, $lb);
    for ($i = 0; $i < $n; $i++) {
        if (mb_substr($a, $i, 1, 'UTF-8') !== mb_substr($b, $i, 1, 'UTF-8')) {
            return $i;
        }
    }
    return $n;
}
/**
 * 對照表一列。站上狀態照第 1 件判(不跟隨轉向):已合併時改列保留那本的書名/作者,
 * 「站上狀態」寫「已合併→#新號」。出版社兩欄只給人看,不參與判斷(第 4 件)。
 */
function hit_row(array $raw, string $title, string $isbn, int $id, string $how): array
{
    global $books, $published, $redirects, $live;
    $st  = nbm_resolve_book($id, $published, $redirects);
    $cur = $st['current'];
    $b   = $books[$cur] ?? null;
    $state = nbm_state_text($st);
    $row = [
        $raw['pid'] ?? '', $title, (string) ($raw['authors_raw'] ?? ''), $isbn,
        $id, $b ? $b['title'] : '', $b ? (string) $b['author'] : '',
        $b ? (string) $b['isbn13'] : '', $state, $how,
        (string) ($raw['publisher'] ?? ''), $b ? (string) $b['publisher'] : '',
    ];
    if ($live !== '') {
        $l = live_check($live, $id);
        $row[] = $l['state'] . ($l['current'] ? "→#{$l['current']}" : '');
    }
    return $row;
}

$hits = [];
while (($line = fgets($fh)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $raw = json_decode($line, true);
    if (!is_array($raw)) {
        continue;
    }
    if ($limit && $stat['read'] >= $limit) {   // 先判再計（以前先 ++，--limit 搭 --split 讀入多算 1、自我檢查必失敗）
        break;
    }
    $stat['read']++;

    $isbn = (string) ($raw['isbn'] ?? '');
    // 號碼這一段抽成 nbm_classify()（小布 12/16 必改 2）：import 會不會合併**只照 import.php 的 pick_isbn**
    //   （isbn／isbn_meta、不一致用 isbn_meta、不看 barcode）；其他鍵比得上只算 ext → hold。★ 不看 publisher(第 4 件)
    $cls = nbm_classify($raw, $byIsbn, $byKey);
    if ($cls['class'] === 'import') {
        $stat['isbn_hit']++;     // ISBN 命中 → import 本來就會合併,不是新書
        if ($okFh) { fwrite($okFh, $line . "\n"); $stat['w_ok']++; }
        continue;
    }

    $title = (string) ($raw['title'] ?? '');
    // 2026-12-16:號碼在站上其他 identifiers 比得上(ISBN10、STORE 裡的條碼…),但 import 比不到
    //   → import 會建新書 → 擱置給人看,不放 ok
    if ($cls['class'] === 'ext') {
        $stat['id_hit_ext']++;
        if ($holdFh) { fwrite($holdFh, $line . "\n"); $stat['w_hold']++; }
        foreach (array_slice($cls['ids'], 0, 3) as $id) {
            $hits[] = hit_row($raw, $title, $isbn, $id, '號碼相同(import 比不到:ISBN10／條碼)');
        }
        continue;
    }
    $n = norm_title($title);
    if ($n === '') {
        // 沒有書名可比 → 不做判斷,照樣放進 ok 讓 import 決定(不靜默丟資料)
        if ($okFh) { fwrite($okFh, $line . "\n"); $stat['w_ok']++; }
        continue;
    }

    $cand = [];
    $how  = '';
    if (isset($index[$n])) {                       // 正規化後完全相同
        $cand = $index[$n];
        $how  = '書名相同';
        $stat['exact']++;
    } else {
        // 雙向前綴:來源書名少副標、或站上少副標,兩種都要抓
        $key  = mb_substr($n, 0, $minLen, 'UTF-8');
        $seen = [];
        foreach ($bucket[$key] ?? [] as $other) {
            $other = (string) $other;          // 同上:數字鍵會變 int
            if (str_starts_with($other, $n) || str_starts_with($n, $other)) {
                foreach ($index[$other] as $id) {
                    $seen[$id] = true;
                }
            }
        }
        if ($seen) {
            $cand = array_keys($seen);
            $how  = '書名互為前綴';
            $stat['prefix']++;
        } else {
            /* ★ 第三種:共同前綴夠長。
             * 前兩種(完全相同、互為前綴)都要求「其中一個是另一個的開頭」,
             * 抓不到**中間或尾端**有差異的同一本書。實例:
             *   「氧OXYGEN-靈修系列12(修訂版)」 vs 站上「《氧Oxygen》靈修系列修訂版12」
             * 兩者共同前綴 11 字,但誰也不是誰的前綴 —— 那 11 本《氧》一本都沒被抓到,
             * 而它們確實是同一批書。
             * ★ 這一類**可信度較低**(系列書天生共用長前綴),所以獨立計數、
             *   報表分開列,讓人知道該用不同的眼光看。門檻取 8 字:
             *   「中文聖經註釋馬可福音」vs「中文聖經註釋路加福音」共同前綴只有 6 字,
             *   設 8 就不會把整套註釋書互相配對。 */
            $best = 0;
            foreach ($bucket[$key] ?? [] as $other) {
                $other = (string) $other;
                $c = common_prefix_len($n, $other);
                if ($c >= 8 && $c > $best) {
                    $best = $c;
                    $seen = [];
                    foreach ($index[$other] as $id) {
                        $seen[$id] = true;
                    }
                }
            }
            if ($seen) {
                $cand = array_keys($seen);
                $how  = "共同前綴{$best}字(可信度較低)";
                $stat['common']++;
            } else {
                $stat['none']++;
                if ($okFh) { fwrite($okFh, $line . "\n"); $stat['w_ok']++; }
                continue;
            }
        }
    }
    // 走到這裡表示書名在站上找得到(幾乎確定 或 疑似)→ 擱置
    if ($holdFh) { fwrite($holdFh, $line . "\n"); $stat['w_hold']++; }

    foreach (array_slice($cand, 0, 3) as $id) {
        $hits[] = hit_row($raw, $title, $isbn, $id, $how);
    }
}
fclose($fh);
if ($okFh) {
    fclose($okFh);
    fclose($holdFh);
}

// ── 3. 報表 ──
$strong  = $stat['exact'] + $stat['prefix'];      // 可信度高
$weak    = $stat['common'];                       // 可信度較低,要人看
$suspect = $strong + $weak + $stat['id_hit_ext'];
$newish  = $suspect + $stat['none'];
echo "\n════ 結果 ════\n";
printf("讀 %d 筆\n", $stat['read']);
printf("  ISBN 已在站上(import 會合併,不算新書):%d\n", $stat['isbn_hit']);
printf("  ★ 號碼相同但 import 比不到(ISBN10／條碼,import 會建新書,要人看):%d\n", $stat['id_hit_ext']);
printf("  ★ 幾乎確定是重複(書名相同 %d + 互為前綴 %d):%d\n",
    $stat['exact'], $stat['prefix'], $strong);
printf("  ★ 疑似重複(共同前綴 ≥8 字,系列書會誤中,**要人看**):%d\n", $weak);
printf("  書名也找不到(較可能是真新書):%d\n", $stat['none']);
if ($newish > 0) {
    printf("\n★ import 會報「新書 %d」左右,而其中 %d 筆(%d%%)書名在站上找得到。\n",
        $newish, $suspect, (int) round($suspect * 100 / $newish));
}
echo "★ 這張表是**候選**不是判決:書名相同不必然是同一本(不同版本、同名異書都可能)。\n";
echo "  請逐筆看過再決定怎麼處理,不要自動合併。\n";

if ($split) {
    printf("\n切檔:%s_ok.jsonl %d 筆 / %s_hold.jsonl %d 筆\n",
        $split, $stat['w_ok'], $split, $stat['w_hold']);
    $sum = $stat['w_ok'] + $stat['w_hold'];
    if ($sum !== $stat['read']) {
        // ★ 對不上就是切壞了,寧可當場中止也不要拿一份少了東西的檔去匯入
        printf("★★ 兩份相加 %d ≠ 讀入 %d,**差 %d 筆** —— 切檔有問題,不要用這兩個檔匯入!\n",
            $sum, $stat['read'], $stat['read'] - $sum);
        exit(1);
    }
    printf("✓ 兩份相加 %d = 讀入 %d,沒有掉資料\n", $sum, $stat['read']);
    printf("  下一步:php tools/import.php --file=%s_ok.jsonl --source=%s --dry-run\n",
        $split, $source);
    printf("  預期會報「新書 %d、合併 %d」左右。\n", $stat['none'], $stat['isbn_hit']);
}

if ($out) {
    $f = fopen($out, 'w');
    fwrite($f, "\xEF\xBB\xBF");   // BOM:Excel 直接開得了
    fputcsv($f, nbm_table_header($live !== ''), "\t");
    foreach ($hits as $row) {
        fputcsv($f, $row, "\t");
    }
    fclose($f);
    printf("\n對照表已寫出:%s(%d 列)\n", $out, count($hits));
} else {
    echo "\n(加 --out=/tmp/xxx.tsv 可輸出完整對照表供人工複核)\n";
    foreach (array_slice($hits, 0, 40) as $r) {
        echo "  「{$r[1]}」/{$r[2]}\n      ↔ #{$r[4]}「{$r[5]}」/{$r[6]} {$r[7]} [{$r[8]}] ({$r[9]})\n";
    }
}
