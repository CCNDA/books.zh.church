<?php
declare(strict_types=1);

/**
 * 「書名＋出版社」重複判斷的共用規則(2026-10-14,Asana 1219483419251976)。
 * tools/find_title_publisher_duplicates.php(找既有重複)與 tools/import.php(匯入時就併)共用,
 * 規則只寫在這裡,兩邊才不會各說各話。
 *
 * 起因:沒有 ISBN 的書只靠「書名＋第一作者」比對,各站作者寫法不同
 * (「賴特」/「賴特（N. T. Wright）」/「湯姆．賴特」)就長出三筆同一本書。
 */

/** 正規化:去空白標點符號、轉小寫(與 merge_duplicate_books.php norm()、import.php fuzzy_key() 相同) */
function dm_norm(?string $s): string
{
    return mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) $s), 'UTF-8');
}

/** 書名裡的版次詞(2026-12-07,Asana 1221227925748198)。長的寫在前面:「全新修訂版」不能先被「新版」吃掉。 */
const DM_EDITION_RE = '/(?:全新修訂版|增訂新版|修訂新版|修訂版|增訂版|修訂本|增訂本|新版|再版|二版|三版|典藏版|紀念版|第[一二三四五六七八九十0-9]+版)/u';

/** 版次詞抽出來排到書名最後(只改位置,不刪):
 *  「氧OXYGEN-靈修系列10(修訂版)」與「《氧Oxygen》靈修系列修訂版10」、
 *  「新約導論：…(增訂版)」與「新約導論(增訂版)--…」才比得上。
 *  ★ 不刪掉版次詞:books_dev 試過刪掉,會多併 349 對,其中 167 對兩邊 ISBN 不同(初版併進修訂版)。
 *  只改位置多併 13 對,逐一看過都是同一本(評估:NAS DD-code\books.zh.church\review\20261207-title-edition-norm)。 */
function dm_title_edition_last(?string $s): string
{
    $s = (string) $s;
    if (!preg_match_all(DM_EDITION_RE, $s, $m)) {
        return $s;
    }
    $eds = $m[0];
    sort($eds, SORT_STRING);
    return preg_replace(DM_EDITION_RE, '', $s) . implode('', $eds);
}

/** 書名比對鍵:先去空白標點、轉小寫,再把版次詞移到最後
 *  (順序不能反:「修 訂版」中間有空白時,先移會比不到,原本相同的兩個鍵反而變不同——小布 12/7 審查) */
function dm_title_key(?string $s): string
{
    return dm_title_edition_last(dm_norm($s));
}

/** 第一作者(分隔符與 merge_duplicate_books.php first_author() 相同) */
function dm_first_author(?string $raw): string
{
    $p = preg_split('/[;' . "\u{FF1B}\u{3001}" . '\/]/u', (string) $raw);
    return dm_norm(preg_replace('/\s*等$/u', '', trim($p[0] ?? '')));
}

/** 第一作者去掉括號內容(多半是英文原名:「賴特（N. T. Wright）」→「賴特」) */
function dm_author_core(?string $raw): string
{
    $p = preg_split('/[;' . "\u{FF1B}\u{3001}" . '\/]/u', (string) $raw);
    return dm_norm(preg_replace(['/[（(][^（）()]*[）)]/u', '/\s*等$/u'], '', trim($p[0] ?? '')));
}

/** 一邊空白,或一邊包含另一邊(較短的至少 2 字,避免單字誤中) */
function dm_compatible(string $a, string $b): bool
{
    if ($a === '' || $b === '') return true;
    if ($a === $b) return true;
    [$s, $l] = mb_strlen($a) <= mb_strlen($b) ? [$a, $b] : [$b, $a];
    return mb_strlen($s) >= 2 && str_contains($l, $s);
}

/** 作者相容:原寫法或去括號後,任一種相容就算 */
function dm_authors_match(?string $rawA, ?string $rawB): bool
{
    return dm_compatible(dm_first_author($rawA), dm_first_author($rawB))
        || dm_compatible(dm_author_core($rawA), dm_author_core($rawB));
}

/**
 * 一欄作者拆成「每位作者 → 他的各種寫法」(2026-11-24,Asana 1220592217365786)。
 * 寫法:原樣正規化、去括號後、括號裡的(多半是英文原名);太短(< 2 字)的不算,避免單字誤中。
 * 身分詞(主編、編著、譯者…)先去掉,不然「張三（主編）」「李四（主編）」會因為括號裡都是「主編」被當成同一位(小布 11/24 審查)。
 * 例:「John R. Kohlenberger、王正中（譯）」→ [[johnrkohlenberger], [王正中譯, 王正中, 譯→丟掉]]
 * @return array<int, string[]>
 */
const DM_ROLE = '(?:總編輯|編委會|主編|編著|編譯|譯者|作者|繪者|繪圖|校閱|審訂|編輯|編|著|譯|繪|撰)';

/** 去掉身分詞:只剩身分詞的括號整個拿掉,結尾的身分詞也拿掉(「王正中 譯」→「王正中」) */
function dm_strip_role(string $s): string
{
    $s = preg_replace('/[（(]\s*(?:' . DM_ROLE . '[\s、,，\/]*)+[）)]/u', '', $s);
    return trim(preg_replace('/[\s:：]*(?:' . DM_ROLE . ')+\s*$/u', '', $s));
}

function dm_author_parts(?string $raw): array
{
    $out = [];
    foreach (preg_split('/[;,' . "\u{FF1B}\u{FF0C}\u{3001}" . '\/]/u', (string) $raw) as $p) {
        $p = dm_strip_role(trim(preg_replace('/\s*等$/u', '', $p)));
        if ($p === '') continue;
        $v = [dm_norm($p), dm_norm(dm_strip_role(preg_replace('/[（(][^（）()]*[）)]/u', '', $p)))];
        if (preg_match_all('/[（(]([^（）()]*)[）)]/u', $p, $m)) {
            foreach ($m[1] as $x) $v[] = dm_norm(dm_strip_role($x));
        }
        $v = array_values(array_unique(array_filter($v, fn($x) => mb_strlen($x) >= 2)));
        if ($v) $out[] = $v;
    }
    return $out;
}

/**
 * 作者集合包含:一邊的每一位作者,都能在另一邊找到(任一寫法相同、或較長的包含較短的)就算相容。
 * 起因:主檔作者欄會累積別名(「John R. Kohlenberger、王正中」),第一作者比對就對不到「王正中」(小霏 11/17)。
 */
function dm_author_sets_match(?string $rawA, ?string $rawB): bool
{
    $A = dm_author_parts($rawA);
    $B = dm_author_parts($rawB);
    if (!$A || !$B) return false;
    $covered = function (array $X, array $Y): bool {
        $all = array_merge(...$Y);
        foreach ($X as $variants) {
            $hit = false;
            foreach ($variants as $v) {
                foreach ($all as $w) {
                    if (dm_compatible($v, $w)) { $hit = true; break 2; }
                }
            }
            if (!$hit) return false;
        }
        return true;
    };
    return $covered($A, $B) || $covered($B, $A);
}

/**
 * 判一對書的等級:'高'(可以合併)/'待判'(留給人)/'不併'。
 * $setMatch=true(只有 find_title_publisher_duplicates.php 用):第一作者對不上時,再看作者集合包含(dm_author_sets_match)。
 * import.php 的自動合併不開(放寬自動併要另外決定)。
 * - 兩邊都沒作者 → 待判(《聖經》這類書誤併就是災難)
 * - 作者不相容 → 不併
 * - 同一家書房各上一筆 → 待判(多半是平裝/精裝、套書分冊、電子書等不同商品)
 * @param string[] $srcsA @param string[] $srcsB 兩本書各自的版本來源
 * @return array{0: string, 1: string} [等級, 理由]
 */
function dm_judge(?string $authorA, ?string $authorB, array $srcsA, array $srcsB, bool $setMatch = false): array
{
    $a = dm_first_author($authorA);
    $b = dm_first_author($authorB);
    if ($a === '' && $b === '') return ['待判', '兩邊都沒有作者'];
    $bySet = false;
    if (!dm_authors_match($authorA, $authorB)) {
        if (!$setMatch || !dm_author_sets_match($authorA, $authorB)) return ['不併', '作者不同'];
        $bySet = true;
    }
    if (array_intersect($srcsA, $srcsB)) return ['待判', '同一家書房上了兩筆(可能是不同版本或商品)'];
    if ($bySet) return ['高', '一邊的作者都在另一邊的作者欄裡(主檔累積別名)'];
    return ['高', $a === $b ? '作者相同' : ($a === '' || $b === '' ? '一邊沒有作者' : '作者寫法不同但互相包含')];
}
