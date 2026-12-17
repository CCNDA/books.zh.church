<?php
declare(strict_types=1);

/**
 * ISBN 撞號分組與判斷規則(2026-12-17,Asana 1221500958585605;小霏 R-faye-1215-01)
 * 純函式,不連資料庫:find_isbn_duplicates.php 用,test_find_isbn_duplicates.php 測。
 *
 * 規則(12/15 回小霏信講好的):
 *   - 一組 = 上架書(is_published=1)裡 isbn13 相同的 2 本以上
 *   - 組內有兩本來自同一個來源(books.source 相同)→ 整組「同來源」排除、不併
 *     (12/10 副本 33 組全是 logos:假號、同書不同裝訂、繁簡版,ISBN 不能當同一本的證據)
 *   - 主檔:有 isbn(撞號組都有)→ 版本多 → book_id 小(與 merge_duplicate_books.php 模式一相同)
 *   - 每一本重複書對主檔比書名,信心:
 *       書名相同            (去空白標點、轉小寫後相同)           → 高
 *       去括號後相同        (再拿掉各種括號和括號裡的字)         → 高
 *       一方包含另一方      (正規化或去括號後,短的 ≥ 2 字)     → 高
 *       書名不同                                                 → 人看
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

/**
 * 比兩個書名 → [信心, 理由]
 * @return array{0:string,1:string}  信心是「高」或「人看」
 */
function isbndup_title_match(?string $a, ?string $b): array
{
    $na = dm_norm($a);
    $nb = dm_norm($b);
    if ($na !== '' && $na === $nb) return ['高', '書名相同'];
    $sa = isbndup_strip_brackets($a);
    $sb = isbndup_strip_brackets($b);
    if ($sa !== '' && $sa === $sb) return ['高', '去括號後相同'];
    foreach ([[$na, $nb], [$sa, $sb]] as [$x, $y]) {
        if ($x === '' || $y === '') continue;
        $short = mb_strlen($x) <= mb_strlen($y) ? $x : $y;
        $long  = $short === $x ? $y : $x;
        if (mb_strlen($short) >= 2 && mb_strpos($long, $short) !== false) return ['高', '一方包含另一方'];
    }
    return ['人看', '書名不同'];
}

/**
 * 把書分成撞號組並判斷。
 * @param array<int,array{book_id:int|string,title:?string,author:?string,isbn13:?string,source:?string,ed_cnt:int|string}> $books 上架書
 * @return array{rows:list<array>,stat:array<string,int>}
 *   rows:每一本重複書一列(欄位順序同 TSV,見 isbndup_header())
 *   stat:groups 撞號組、g2/g3plus 組大小、same_source 同來源排除組、cross 跨來源組、
 *        書名相同／去括號後相同／一方包含另一方／書名不同 逐筆、高／人看 逐筆
 */
function isbndup_build(array $books): array
{
    $by = [];
    foreach ($books as $b) {
        $isbn = trim((string) ($b['isbn13'] ?? ''));
        if ($isbn === '') continue;
        $by[$isbn][] = $b;
    }
    $stat = ['groups' => 0, 'g2' => 0, 'g3plus' => 0, 'same_source' => 0, 'same_source_books' => 0, 'cross' => 0,
             '書名相同' => 0, '去括號後相同' => 0, '一方包含另一方' => 0, '書名不同' => 0, '高' => 0, '人看' => 0];
    $rows = [];
    ksort($by, SORT_STRING);
    foreach ($by as $isbn => $g) {
        if (count($g) < 2) continue;
        $stat['groups']++;
        $stat[count($g) === 2 ? 'g2' : 'g3plus']++;
        $srcs = array_map(fn($b) => (string) ($b['source'] ?? ''), $g);
        if (count(array_unique($srcs)) < count($srcs)) {
            $stat['same_source']++;
            $stat['same_source_books'] += count($g);
            continue;
        }
        $stat['cross']++;
        usort($g, fn($x, $y) => [-(int) $x['ed_cnt'], (int) $x['book_id']] <=> [-(int) $y['ed_cnt'], (int) $y['book_id']]);
        $keep = array_shift($g);
        foreach ($g as $d) {
            [$level, $why] = isbndup_title_match($d['title'], $keep['title']);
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
