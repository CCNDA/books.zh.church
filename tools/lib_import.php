<?php
declare(strict_types=1);

/**
 * import.php 的小規則（不連資料庫，tools/test_lib_import.php 單元測試）。
 * 2026-12-24 從 import.php 拆出來：登記表（幣別、購書平台名）、hold 人名不建、
 * 同一商品多列只取最新、沒有中文書名只准 ISBN 合併、出版社欄去掉尾巴的書目欄位。
 */

/**
 * 來源 → 幣別對映(2026-09-01 決議 A,海外五站前置)。
 *
 * 原本是 import 內一行硬編碼三元式:`$source === 'logos' ? 'HKD' : 'TWD'`,
 * 只認得基道一站是港幣、其餘一律台幣。海外站(天道、突破、海天、浸信會=港幣;
 * 麥種=美金)接進來會被整批誤標成台幣,而 formats_prices.currency 一旦寫錯,
 * 書目頁就會把 HK$128 顯示成「TWD 128」——數字對、幣別錯,比缺值更難察覺。
 *
 * 規則:爬蟲輸出的 currency 優先,本表只當 fallback;不做匯率換算,
 * 書目頁直接標示原幣。新增來源務必在此登錄,漏登會靜默落回 TWD。
 * 也是 import.php --source 的白名單。
 */
const SOURCE_CURRENCY = [
    // 台灣
    'campus'     => 'TWD', 'elim'    => 'TWD', 'grace'      => 'TWD',
    'wdbook'     => 'TWD', 'osb'     => 'TWD', 'taosheng'   => 'TWD',
    'cclm'       => 'TWD', 'cosmiccare' => 'TWD', 'mezu'    => 'TWD',
    'twgbr'      => 'TWD', 'pctpress' => 'TWD',
    // 香港
    'logos'      => 'HKD', 'tiendao' => 'HKD', 'rockhouse'  => 'HKD',
    'btproduct'  => 'HKD', 'bappress' => 'HKD',
    // 美國
    'akow'       => 'USD', 'ustiendao' => 'USD',
    // 美國(休士頓證主 cc-us.org,2026-12-24;小霏爬蟲 crawler/cciusa_crawler.py,Asana 1221580746915272)
    'cciusa'     => 'USD',
    // 馬來西亞(衛理書房,砂拉越;既有行為即 MYR 標價但先前落 TWD,一併更正)
    'methodist'  => 'MYR',
    // 新加坡(新加坡證主 cc-sg.org,2026-12)
    'ccsg'       => 'SGD',
    // 新加坡(Tecman 書房,2026-12-24;小霏爬蟲 crawler/tecman_crawler.py,Asana 1221580339963112)
    'tecman'     => 'SGD',
];
const DEFAULT_CURRENCY = 'TWD';

/**
 * 來源 → 購書連結的平台名(links.platform)。漏登 import.php 會當場中止,
 * 寧可不匯也不要產出無名的購書鈕。
 * tecman 要跟 tools/tecman_links.php 的 TECMAN_PLATFORM、app/lib/book_detail.php 的名稱一字不差,
 * 書目頁才會把兩支工具寫的連結排在同一個位置。
 */
const SOURCE_PLATFORM = [
    'campus' => '校園書房', 'logos' => '基道 BookFinder',
    'elim' => '以琳書房', 'grace' => '天恩出版社',
    'wdbook' => '微讀書城', 'methodist' => '衛理書房',
    'osb' => '格子外面', 'taosheng' => '道聲', 'cclm' => '橄欖華宣',
    'cosmiccare' => '宇宙光', 'mezu' => '真哪噠',
    'twgbr' => '福音書房', 'pctpress' => '教會公報社',
    // 海外(2026-09 起,一站一版 v1.11.0～v1.15.0)
    'tiendao' => '天道書樓', 'btproduct' => '突破機構',
    'rockhouse' => '海天書樓', 'bappress' => '浸信會出版社',
    'akow' => '麥種傳道會',
    // 北美(2026-11-10 熊叔叔 TG:當北美購書管道,新書也收)
    'ustiendao' => '天道北美網路書房',
    // 新加坡(2026-12-18 熊叔叔「4家都開」;Asana 1221584442428995)
    'ccsg' => '新加坡證主',
    // 新加坡 Tecman(2026-12-24;與 tecman_links.php TECMAN_PLATFORM 同名)
    'tecman' => 'Tecman 書房(新加坡)',
    // 美國休士頓(2026-12-18 熊叔叔「4家都開」;名稱「地名＋證主」與新加坡證主一致,小芯 12/20;Asana 1221580746915272)
    'cciusa' => '休士頓證主',
];

/**
 * 同一個商品在檔案裡有好幾列、要取最新那列的來源。
 * tecman 爬蟲每個 lastmod 寫一列(key=pid|lastmod,改價、缺貨會多一列)。
 * import.php 以 source_url 判斷「已匯入」,照檔案順序跑會吃到**最舊**那列 → 先在這裡挑最新。
 */
const LATEST_ROW_SOURCES = ['tecman'];

/**
 * 簡體書的購書連結要標「(簡體)」的來源(爬蟲 is_hans=true)。轉繁後同名同 ISBN 會併成一本書,
 * 簡繁兩條連結不標就看不出差別(小布 12/24 審 PR #89 擋 1 加 cciusa)。
 * ★ ccsg 不放:它的 is_hans 是「商品頁文字是簡體」,全站幾乎都是簡體字,繁體版也是 true
 *   (正式庫 539 筆 ccsg 版本 505 筆 true,例「恩典与荣耀(繁体)」),放進來會把繁體版標成簡體。
 */
const HANS_TAG_SOURCES = ['wdbook', 'methodist', 'cciusa'];

/** 購書連結平台名後面的版本標註(含括號);沒有就回空字串。原本寫在 import.php,行為不變只多 cciusa。 */
function buy_variant_tag(string $source, array $raw, bool $isEbook): string
{
    if (!empty($raw['variant_tag'])) {
        // 同 import.php tidy():去頭尾空白;純標籤殘值(「出版社：」)當空
        $t = trim((string) $raw['variant_tag']);
        if (preg_match('/^[^:：]{0,8}[:：]$/u', $t)) $t = '';
        // cciusa 靠「(電子書)」認出哪個版本是電子書，有別的標註也一定要帶
        if ($source === 'cciusa' && $isEbook) return '(電子書)' . ($t === '' ? '' : '(' . $t . ')');
        return '(' . $t . ')';
    }
    if (in_array($source, ['grace', 'cciusa'], true) && $isEbook) {
        return '(電子書)';
    }
    if (in_array($source, HANS_TAG_SOURCES, true) && !empty($raw['is_hans'])) {
        return '(簡體)';
    }
    if ($source === 'akow') {
        return (($raw['script'] ?? '') === 'hans') ? '(簡體)' : '(正體)';
    }
    return '';
}

/**
 * 爬蟲欄位別名 → import.php 認得的名字（2026-12-26 小霏抽查 cciusa：671 本新書出版社、出版日期整批空）。
 * cciusa／ccsg／pbh 爬蟲寫 publisher_raw、pub_date，map_record() 只讀 publisher、publish_date → 整批讀不到。
 * 只在正式欄位沒有值（不存在、null、空字串）時才拿別名補；ustiendao 這種兩個都有的，照舊用 publisher。
 * 原始紀錄不改（books.extra 仍存原樣），只回傳補過的副本給 map_record()。
 */
const IMP_FIELD_ALIASES = [
    'publisher'    => 'publisher_raw',
    'publish_date' => 'pub_date',
];

function imp_field_aliases(array $r): array
{
    foreach (IMP_FIELD_ALIASES as $canon => $alias) {
        $has = isset($r[$canon]) && trim((string) $r[$canon]) !== '';
        if (!$has && isset($r[$alias]) && trim((string) $r[$alias]) !== '') {
            $r[$canon] = $r[$alias];
        }
    }
    return $r;
}

/**
 * 逐行讀 JSONL。不在 LATEST_ROW_SOURCES 的來源原樣一行一行給(行為跟改之前一樣,不整檔讀進記憶體)。
 * 在清單裡的來源:同一個 source_url 只留 lastmod 最大的那列(同 lastmod 留檔案裡後面那列),
 * 順序照該網址第一次出現的位置;解析不了或沒有 source_url 的行照樣給,交呼叫端算「無效跳過」。
 *
 * @param resource $fh
 * @return Generator<int, string>
 */
function imp_lines($fh, string $source): Generator
{
    if (!in_array($source, LATEST_ROW_SOURCES, true)) {
        while (($line = fgets($fh)) !== false) yield $line;
        return;
    }
    $keep = [];   // 位置 → 行
    $at = [];     // source_url → [位置, lastmod]
    $i = 0;
    while (($line = fgets($fh)) !== false) {
        $pos = $i++;
        $r = json_decode(trim($line), true);
        $u = is_array($r) ? ($r['source_url'] ?? null) : null;
        if (!is_string($u) || $u === '') { $keep[$pos] = $line; continue; }
        $lm = (string) ($r['lastmod'] ?? '');
        if (!isset($at[$u])) {
            $at[$u] = [$pos, $lm];
            $keep[$pos] = $line;
        } elseif (imp_lastmod_cmp($lm, $at[$u][1]) >= 0) {
            $keep[$at[$u][0]] = $line;      // 換成較新的那列,位置不變
            $at[$u][1] = $lm;
        }
    }
    ksort($keep);
    foreach ($keep as $line) yield $line;
}

/**
 * lastmod 比新舊(小布 12/24:字串比會把沒補零的 2026-12-3 判成比 2026-12-20 新,Z 與 +08:00 混用也錯)。
 * 兩邊都解析得了就比時間;有一邊解析不了才退回字串比。
 */
function imp_lastmod_cmp(string $a, string $b): int
{
    $ta = strtotime($a);
    $tb = strtotime($b);
    if ($ta !== false && $tb !== false) return $ta <=> $tb;
    return strcmp($a, $b);
}

/**
 * 沒有中文書名的紀錄(爬蟲標 needs_zh_title:商品名稱是拼音)只准用 ISBN 合併到既有的書。
 * 書名是拼音,開新書會在站上長出一本「HUN YIN DE YI YI」;模糊比對、書名＋出版社也不能用拼音比。
 * $mergeVia:'isbn'(在庫 ISBN 命中)、'infile'(dry-run 同檔內前面那筆新書)才算。
 */
function imp_nozh_skip(array $raw, ?string $mergeVia): bool
{
    if (empty($raw['needs_zh_title'])) return false;
    return !in_array($mergeVia, ['isbn', 'infile'], true);
}

/**
 * 一個切出來的人名要怎麼處理(跟 tools/fix_person_names.php 同一條規則):
 *   'link'      站上已有同名 person → 照掛(不損失資訊)
 *   'create'    建新 person 再掛
 *   'skip_hold' 規則判 hold(照原署名走、沒拆)而且站上沒有同名列 → **不建也不掛**,
 *               原值還在 books.author 與 books.extra[來源],列進人工清單
 * 不這樣做,匯入器會把「編輯:彭培剛法政牧師 出版:宗教教育中心」這種整段建成一個人,
 * 跟 fix_person_names 重切的結果不一致(Asana 1221699693119906)。
 */
function imp_person_plan(array $a, array $personMap, bool $noCreate = false): string
{
    if (isset($personMap[$a['name']])) return 'link';
    if (!empty($a['hold'])) return 'skip_hold';
    // 小布 12/24:沒有中文書名的紀錄(needs_zh_title)用 ISBN 併進中文書時,署名多半也是拼音
    //   (「Tang Chong Rong」)→ 只掛站上已有的同名人,不建新的,免得中文書頁多出拼音作者
    return $noCreate ? 'skip_nozh' : 'create';
}

/**
 * 出版社:needs_zh_title 的紀錄只掛站上已有的同名出版社,沒有就不掛(同上,免得多一家拼音社)。
 * 回傳要用的名稱,null = 不掛。
 */
function imp_pub_name(?string $name, array $pubMap, bool $noCreate): ?string
{
    if ($name === null || $name === '') return null;
    if ($noCreate && !isset($pubMap[$name])) return null;
    return $name;
}

/**
 * 出版社欄去掉黏在後面的書目欄位(2026-12-24 小霏查出 63 家,全部來自 methodist):
 *   「群言出版社 出版時間 : 2014-01」「上智文化事業 ISBN ： 9789866036972」
 *   「華夏出版社 副標題 : … 原作名 : …」→ 只留前面的出版社名。
 * 判準(寧可漏,不可誤傷):標籤是下面這幾個、後面接冒號(全形半形、∶ 都算)。
 *   「志德印刷」這種名字本身帶「印刷」的沒有冒號,不動。剝完剩不到 2 字就不剝。
 * 12/24 小布審清理 SQL 補(Asana 1221799352428616):
 *   - 標籤前的空白改成可有可無(「平安基金會出版日期：2018-06-01」)
 *   - 補 出版日／書號／產品編號／發行者(與 PR #80 衛理爬蟲 _DETAIL_SPLIT 一致)、裝訂
 *   - 「出 版日期」字間斷開也算;「裝訂」後面接「／」也算(「華文出版社 裝訂／」)
 * 12/24 小布審 PR #80 補:標籤清單改成和衛理爬蟲 _DETAIL_SPLIT 完全同一份(含簡體、作者/譯者等欄位標籤、
 *   出品方/叢書名/丛书名/出版年份);ISBN 不分大小寫、可接 -13/13/10;冒號多收 U+FE55「﹕」。
 *   貨號/货号(正式庫 5382「浸信會出版社貨號：B11R125分類：…」,不收的話只剝到分類、留下貨號)。
 *   小布審 be2e3d5:標籤前沒空白時不收 出版社／出版／初版;剝完留下沒配對的「(」「（」就不剝;
 *   「裝訂／」簡繁都收、字間可空白(與爬蟲對齊)。
 *   「定 價」「出 版社」這種字間斷開的只有「出版日期」收(其他沒有實例,寧可漏)。
 * @return array{0:?string, 1:bool}  [清好的名稱, 有沒有剝]
 */
const IMP_PUB_TAIL_LABELS = [
    // 與 PR #80 crawler/methodist_crawler.py _DETAIL_SPLIT 同一份(兩邊測試都用 tools/pub_tail_labels.txt 互驗)
    '作者', '譯者', '译者', '出版日期', '出版時間', '出版时间', '初版日期', '初版', '出版年月', '出版年份', '出版年', '出版日',
    '出版社', '出品方', '頁數', '页数', '尺寸', '開度', '开度', '排版方式', '語言', '语言', '裝訂方式', '装订方式',
    '印刷方式', '印刷時間', '印刷时间', '印刷日期', '包裝', '包装', '裝幀', '装帧', '裝訂', '装订', '分類', '分类',
    'ISBN', '書號', '书号', '原作名', '副標題', '副标题', '書系', '书系', '叢書名', '丛书名', '叢書', '丛书',
    '定價', '定价', '產品編號', '产品编号', '發行者', '发行者', '貨號', '货号', '出版',
];

// 這三個標籤前面一定要有空白才剝(小布 12/24 審 be2e3d5 建議 1)
const IMP_PUB_TAIL_NEED_SPACE = ['出版社', '出版', '初版'];

function imp_clean_publisher(?string $s): array
{
    if ($s === null) return [null, false];
    // 長的排前面;只有「出版日期」字間允許空白(「出 版日期」,同 PR #80 爬蟲),其他照字面
    $list = IMP_PUB_TAIL_LABELS;
    usort($list, fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    $re = fn($l) => $l === '出版日期' ? '出[\s\x{3000}]*版[\s\x{3000}]*日[\s\x{3000}]*期'
        : ($l === 'ISBN' ? '(?i:ISBN)(?:-?1[03])?' : preg_quote($l, '/'));
    $colon = '[\s\x{3000}]*[:\x{FF1A}\x{2236}\x{FE55}]';
    $bind = '[裝装][\s\x{3000}]*[訂订][\s\x{3000}]*\x{FF0F}';   // 「裝訂／」「装订／」,字間可空白(同 PR #80 爬蟲)
    $all = implode('|', array_map($re, $list));
    // 標籤前沒有空白時不收 出版社／出版／初版:社名本身常以這幾個字結尾(「道聲出版社：台北」「主流出版：主流」)
    $tight = implode('|', array_map($re, array_values(array_diff($list, IMP_PUB_TAIL_NEED_SPACE))));
    $tail = '(?:[\s\x{3000}]+(?:(?:' . $all . ')' . $colon . '|' . $bind . ')|(?:' . $tight . ')' . $colon . '|' . $bind . ')';
    if (!preg_match('/^(.*?\S)' . $tail . '/u', $s, $m)) {
        return [$s, false];
    }
    $clean = preg_replace('/[\s\x{3000}]+$/u', '', $m[1]);
    if (mb_strlen($clean, 'UTF-8') < 2) return [$s, false];
    // 剝完留下沒配對的括號 → 標籤在括號裡(「天道書樓(分類：神學)」),不剝
    if (substr_count($clean, '(') > substr_count($clean, ')')
        || mb_substr_count($clean, '（', 'UTF-8') > mb_substr_count($clean, '）', 'UTF-8')) return [$s, false];
    return [$clean, true];
}

/**
 * 這筆是不是電子書（價格記 ebook、購書鈕標「(電子書)」、可跟紙本同名合併）。
 * 天恩、微讀看爬蟲的 is_ebook；休士頓證主沒有這欄，看官網分類「電子書」
 * （2026-12-26 匯入的 10 筆全標成紙本，Asana 1221842255831721）。
 */
function imp_is_ebook(string $source, array $raw): bool
{
    if ($source === 'cciusa') return in_array('電子書', (array) ($raw['cat_names'] ?? []), true);
    return in_array($source, ['grace', 'wdbook'], true) && !empty($raw['is_ebook']);
}

/**
 * 同一家店同一本書會開兩個商品網址（ISBN 10 碼、13 碼、打錯字）的來源：匯入前要先看是不是已經有了。
 * 起因：2026-12-26 匯入 cciusa，同書同 ISBN 出現 28 組兩個版本。
 */
const DEDUP_EDITION_SOURCES = ['cciusa'];

/** 同來源「同一個 ISBN、同一類（電子書／簡體紙本／繁體紙本）」的鍵；沒有 ISBN 就不比。 */
function imp_edition_key(?string $isbn13, bool $isEbook, bool $isHans): ?string
{
    // 電子書不分繁簡：購書鈕只標「(電子書)」，從站上的資料看不出繁簡；分了會漏擋，不分頂多多列一筆給人看
    return $isbn13 ? $isbn13 . '|' . ($isEbook ? 'e' : ($isHans ? 's' : 't')) : null;
}

/**
 * 回 'store'＝這個貨號已經掛在站上的版本（含合併過來的）→ 略過；
 *    'isbn' ＝貨號是新的，但同 ISBN、同類型已有版本 → 先不匯，列出來給人看；
 *    null   ＝可以匯。
 * 不自動合併：28 組裡有 8 組同 ISBN 同類型，內容卻不同（例「書」和「書＋CD」，頁數還一樣）。
 * @param array<string,int> $stores 貨號 → 版本編號
 * @param array<string,int> $keys   imp_edition_key → 版本編號
 * @param list<string>      $allow  人看過、確定要另開版本的貨號（--allow-same-isbn）
 */
function imp_dup_edition(array $stores, array $keys, ?string $store, ?string $key, array $allow = []): ?string
{
    if ($store !== null && isset($stores[$store])) return 'store';
    if ($key !== null && isset($keys[$key]) && !($store !== null && in_array($store, $allow, true))) return 'isbn';
    return null;
}
