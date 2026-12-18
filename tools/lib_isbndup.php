<?php
declare(strict_types=1);

/**
 * ISBN 撞號分組與判斷規則(2026-12-17,Asana 1221500958585605;小霏 R-faye-1215-01)
 * 純函式,不連資料庫:find_isbn_duplicates.php 用,test_find_isbn_duplicates.php 測。
 *
 * 規則(12/15 回小霏信講好的):
 *   - 一組 = 上架書(is_published=1)裡 isbn13 相同的 2 本以上
 *   - 組內有兩本來自同一個來源(books.source 相同)→ 整組照常產列,但全部「人看」、判定留白,理由「組內有同來源」
 *     (12/10 副本 33 組全是 logos:假號、同書不同裝訂、繁簡版,ISBN 不能當同一本的證據;
 *      小布 12/17 審查:整組丟掉會讓組裡跨來源那本永遠不出現在清單上,改成降人看)
 *   - 主檔:有 isbn(撞號組都有)→ 版本多 → book_id 小(與 merge_duplicate_books.php 模式一相同)
 *   - 每一本重複書對主檔比書名,信心(由上往下,先符合先算):
 *       書名相同            (去空白標點、轉小寫後相同)                         → 高
 *       冊次或套書不同      (上中下冊、卷N、第N冊、全N冊、套書、vol N…兩邊不同)→ 人看
 *       去括號後相同        (再拿掉各種括號和括號裡的字)                       → 高
 *       一方多副標或叢書名  (一方包含另一方,且長的是「短的＋冒號／破折號＋字」
 *                            或短的在冒號／破折號後面)                         → 人看
 *       一方包含另一方      (正規化或去括號後,短的 ≥ 4 字且 ≥ 長的一半)        → 高
 *       書名不同                                                               → 人看
 *     冊次那條擋在「去括號」「包含」前面(小布 12/17 必改 1:括號最常放上冊／下冊／全七冊,
 *     去括號會把「系統神學（上冊）」「系統神學（下冊）」當成同一本);
 *     包含改成 4 字＋一半(必改 2:「聖經｜聖經研讀本」「神學｜新約神學」2 字泛稱太寬);
 *     副標／叢書名形狀一律人看(複審必改:「曉風四書｜曉風四書：安全感」叢書對單冊,
 *     跟「誠心所求｜誠心所求：…」書名對副標字面同形,不放寬)。
 *   - 判定欄:高 → 預填「併入」;人看 → 留白(--pairs 只認「併入」)
 */

require_once __DIR__ . '/lib_dupmatch.php';   // dm_norm():與合併工具、找重複清單同一套正規化

/** 拿掉括號和括號裡的字(全形、半形、書名號、方括號…),再正規化 */
function isbndup_strip_brackets(?string $s): string
{
    $s = (string) $s;
    $prev = null;
    // 由內往外剝,處理巢狀括號
    while ($prev !== $s) {
        $prev = $s;
        $s = (string) preg_replace('/[(（\[［【〔〈《「『{｛][^(（\[［【〔〈《「『{｛)）\]］】〕〉》」』}｝]*[)）\]］】〕〉》」』}｝]/u', '', $s);
    }
    return dm_norm($s);
}

/** 中文數字(一～九十九、〇／零)或阿拉伯數字 → 整數字串;看不懂就原樣 */
function isbndup_num(string $s): string
{
    if (preg_match('/^\d+$/', $s)) return (string) (int) $s;
    $d = ['〇' => 0, '零' => 0, '一' => 1, '二' => 2, '兩' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    $n = 0; $cur = 0; $hasTen = false;
    foreach ($chars as $c) {
        if (isset($d[$c])) { $cur = $cur * 10 + $d[$c]; continue; }
        if ($c === '十') { $n += ($cur === 0 ? 1 : $cur) * 10; $cur = 0; $hasTen = true; continue; }
        if ($c === '百') { $n += ($cur === 0 ? 1 : $cur) * 100; $cur = 0; continue; }
        return $s;
    }
    return (string) ($n + $cur);
}

/** 冊次／套書標記用的數字字元(全形數字先轉半形) */
const ISBNDUP_NUM = '[0-9一二三四五六七八九十百〇零兩]+';

/**
 * 抽書名裡的冊次／套書標記 → 排序後的標記字串(沒有就空字串)。
 *   「上冊」「（下）」 → ud:上／ud:下
 *   「卷一」「第2冊」「vol. 3」「Book 4」「Part 5」 → n:1、n:2…(卷與冊視為同一種:同號就算同一冊)
 *   「全七冊」「共3冊」 → all:7
 *   「套書」「套裝」「全集」「合輯」 → set
 * 小布 12/17 審查必改 1 建議的清單,另補 volume／part／共N冊 與全形數字。
 */
function isbndup_vol_marks(?string $title): string
{
    $s = (string) $title;
    $s = strtr($s, ['０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
                    'Ｖ' => 'V', 'ｖ' => 'v', 'Ｏ' => 'O', 'ｏ' => 'o', 'Ｌ' => 'L', 'ｌ' => 'l', '．' => '.']);
    $N = ISBNDUP_NUM;
    $marks = [];
    if (preg_match_all("/全({$N})[冊册本卷]|共({$N})[冊册本卷]/u", $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $marks[] = 'all:' . isbndup_num($x[1] !== '' ? $x[1] : $x[2]);
        $s = (string) preg_replace("/全{$N}[冊册本卷]|共{$N}[冊册本卷]/u", '', $s);
    }
    if (preg_match_all("/第({$N})[冊册卷集部輯辑本]|卷({$N})|({$N})[冊册]/u", $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $num = $x[1] !== '' ? $x[1] : ($x[2] !== '' ? $x[2] : $x[3]);
            $marks[] = 'n:' . isbndup_num($num);
        }
        $s = (string) preg_replace("/第{$N}[冊册卷集部輯辑本]|卷{$N}|{$N}[冊册]/u", '', $s);
    }
    if (preg_match_all('/\b(?:vol(?:ume)?|book|part|pt)\.?\s*(\d+)/iu', $s, $m)) {
        foreach ($m[1] as $x) $marks[] = 'n:' . (int) $x;
    }
    if (preg_match_all('/([上中下])[冊册卷集]|[(（\[［【〔]\s*([上中下])\s*[)）\]］】〕]/u', $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) $marks[] = 'ud:' . ($x[1] !== '' ? $x[1] : $x[2]);
    }
    if (preg_match('/套書|套书|套裝|套装|全集|合輯|合辑/u', $s)) $marks[] = 'set';
    $marks = array_values(array_unique($marks));
    sort($marks, SORT_STRING);
    return implode(',', $marks);
}

/**
 * 比兩個書名 → [信心, 理由]
 * @return array{0:string,1:string}  信心是「高」或「人看」
 */
function isbndup_title_match(?string $a, ?string $b): array
{
    $na = dm_norm($a);
    $nb = dm_norm($b);
    if ($na !== '' && $na === $nb) return ['高', '書名相同'];
    if (isbndup_vol_marks($a) !== isbndup_vol_marks($b)) return ['人看', '冊次或套書不同'];
    $sa = isbndup_strip_brackets($a);
    $sb = isbndup_strip_brackets($b);
    if ($sa !== '' && $sa === $sb) return ['高', '去括號後相同'];
    foreach ([[$na, $nb], [$sa, $sb]] as [$x, $y]) {
        if ($x === '' || $y === '') continue;
        $xShort = mb_strlen($x) <= mb_strlen($y);
        $short = $xShort ? $x : $y;
        $long  = $xShort ? $y : $x;
        if (mb_strpos($long, $short) === false) continue;
        // 必改(小布 12/17 複審):長的是「短的＋冒號／破折號＋其他字」或短的在冒號後面 → 人看。
        // 叢書名對單冊(曉風四書｜曉風四書：安全感)和書名對副標(誠心所求｜誠心所求：…)字面同形,程式分不出來。
        if (isbndup_subtitle_shape($xShort ? (string) $a : (string) $b, $xShort ? (string) $b : (string) $a)) {
            return ['人看', '一方多副標或叢書名'];
        }
        $ls = mb_strlen($short);
        if ($ls >= 4 && $ls * 2 >= mb_strlen($long)) return ['高', '一方包含另一方'];
    }
    return ['人看', '書名不同'];
}

/** 冒號／破折號類分隔(全形半形冒號、各種破折號與連字號、波浪號) */
const ISBNDUP_SEP_RE = '/[：:—―‒–\-－─━~～]+/u';

/**
 * 長書名用冒號／破折號切開後,有一段(去括號前或後)跟短書名一樣 → true。
 * 「曉風四書：安全感」對「曉風四書」、對「安全感」都是 true。
 */
function isbndup_subtitle_shape(string $short, string $long): bool
{
    $parts = preg_split(ISBNDUP_SEP_RE, $long, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || count($parts) < 2) return false;
    $ns = dm_norm($short);
    $ss = isbndup_strip_brackets($short);
    foreach ($parts as $p) {
        $np = dm_norm($p);
        if ($np === '') continue;
        if ($np === $ns || ($ss !== '' && isbndup_strip_brackets($p) === $ss)) return true;
    }
    return false;
}

/**
 * 把書分成撞號組並判斷。
 * @param array<int,array{book_id:int|string,title:?string,author:?string,isbn13:?string,source:?string,ed_cnt:int|string}> $books 上架書
 * @return array{rows:list<array>,stat:array<string,int>}
 *   rows:每一本重複書一列(欄位順序同 TSV,見 isbndup_header())
 *   stat:groups 撞號組、g2/g3plus 組大小、same_source 同來源組(整組降人看)、same_source_books 同來源組的書、
 *        same_source_rows 同來源降人看的列、cross 跨來源組、
 *        書名相同／冊次或套書不同／去括號後相同／一方多副標或叢書名／一方包含另一方／書名不同／組內有同來源 逐筆、高／人看 逐筆
 */
function isbndup_build(array $books): array
{
    $by = [];
    foreach ($books as $b) {
        $isbn = trim((string) ($b['isbn13'] ?? ''));
        if ($isbn === '') continue;
        $by[$isbn][] = $b;
    }
    $stat = ['groups' => 0, 'g2' => 0, 'g3plus' => 0, 'same_source' => 0, 'same_source_books' => 0, 'same_source_rows' => 0, 'cross' => 0,
             '書名相同' => 0, '冊次或套書不同' => 0, '去括號後相同' => 0, '一方多副標或叢書名' => 0, '一方包含另一方' => 0, '書名不同' => 0, '組內有同來源' => 0,
             '高' => 0, '人看' => 0];
    $rows = [];
    ksort($by, SORT_STRING);
    foreach ($by as $isbn => $g) {
        if (count($g) < 2) continue;
        $stat['groups']++;
        $stat[count($g) === 2 ? 'g2' : 'g3plus']++;
        $srcs = array_map(fn($b) => (string) ($b['source'] ?? ''), $g);
        $sameSrc = count(array_unique($srcs)) < count($srcs);
        if ($sameSrc) {
            $stat['same_source']++;
            $stat['same_source_books'] += count($g);
        } else {
            $stat['cross']++;
        }
        usort($g, fn($x, $y) => [-(int) $x['ed_cnt'], (int) $x['book_id']] <=> [-(int) $y['ed_cnt'], (int) $y['book_id']]);
        $keep = array_shift($g);
        foreach ($g as $d) {
            if ($sameSrc) {
                [$level, $why] = ['人看', '組內有同來源'];
                $stat['same_source_rows']++;
            } else {
                [$level, $why] = isbndup_title_match($d['title'], $keep['title']);
            }
            $stat[$why]++;
            $stat[$level]++;
            $rows[] = [$level === '高' ? '併入' : '', $level, $why,
                       (int) $d['book_id'], (string) $d['title'], (int) $keep['book_id'], (string) $keep['title'], (string) $isbn,
                       (string) $d['author'], (string) $keep['author'], (string) $d['source'], (string) $keep['source'],
                       (int) $d['ed_cnt'], (int) $keep['ed_cnt']];
        }
    }
    $order = ['高' => 0, '人看' => 1];
    usort($rows, fn($x, $y) => [$order[$x[1]], $x[5]] <=> [$order[$y[1]], $y[5]]);
    return ['rows' => $rows, 'stat' => $stat];
}

/** TSV 標題列(前 7 欄與 merge_duplicate_books.php --pairs 相容:判定/信心/理由/重複id/重複書名/主檔id/主檔書名) */
function isbndup_header(): array
{
    return ['判定(併入/不併/空白)', '信心', '理由', '重複id', '重複書名', '主檔id', '主檔書名', 'ISBN',
            '重複作者', '主檔作者', '重複來源', '主檔來源', '重複版本數', '主檔版本數'];
}
