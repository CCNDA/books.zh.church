<?php
declare(strict_types=1);
/**
 * 人名正規化規則 —— import.php、tools/check_person_names.php、
 * tools/fix_person_names.php **共用同一份**。
 *
 * ════════ 為什麼要獨立成一支 lib ════════
 * 這條規則有三個使用者:
 *   (1) tools/check_person_names.php —— 盤點既有 persons、產對照表給人勾(它是規則的驗證者)
 *   (2) tools/fix_person_names.php   —— 依規則重切既有書的署名
 *   (3) tools/import.php             —— 新抓進來的書套用同一條規則
 * 三邊若各寫一份,**驗過的規則與實際跑的規則會悄悄分家** ——
 * 對照表說「這樣剝」、匯入卻剝成另一樣,而且不會有人發現。
 * 所以規則只有這裡一份,三邊都 require。(先例:lib_isbn.php、lib_title.php)
 *
 * ★ 分隔符與括號的定義也搬進來了(PN_DELIMS / PN_OPEN / PN_CLOSE),
 *   import.php 的 split_delims() 改用這裡的常數 —— 本案已經吃過
 *   「同一組分隔符寫兩份、其中一份的全形分號退化成半形」的虧兩個月。
 *
 * ════════ 契約(與 lib_title.php 相同) ════════
 * 每個函式回 ['clean'=>…, 'stripped'=>[…], 'hold'=>[…]]。
 * **`hold` 非空 → 呼叫端不可採用 clean**,照原值走、列進人工清單。
 * 規則只負責分辨「確定可以剝」與「不確定」,不確定一律交給人。
 *
 * ════════ 四個必須先懂的坑 ════════
 *
 * 1. ★★ **entity 裡的 `;` 本身就是分隔符。**
 *    「古倫神父(Anselm Grün)」爬下來是未解碼的 `Anselm Gr&uuml;n`,
 *    結尾那個半形分號正好是 split_delims() 的分隔符 → 同一位作者被從中間切斷,
 *    散成「古倫神父(Anselm Gr&uuml」與「n)」兩筆,站上顯示成「Anselm Gr&uuml」。
 *    → **decode 一定要排在 split 之前**,順序反了等於沒修。
 *
 * 2. ★★ **「文」「圖」可以是角色詞,也可以是人名的字。**
 *    「文、圖:王小明」被切開後「文」自成一列(person 33420,票上 34 本);
 *    但「陳志文」「文子梁」「李文」裡的「文」是名字。
 *    → 角色詞只在**整列完全等於角色詞**、或**「角色詞+冒號」當前綴**時才處理,
 *      一律完整比對,**絕不用包含比對**。
 *    → 同理,**「文」「圖」「作」「繪」不可以放進字尾剝除清單** ——
 *      「陳志文」會被剝成「陳志」。這是本規則最容易出事的地方。
 *
 * 3. ★ **字尾剝除要長的先試。** 「黃伯和編輯」先試「編輯」才對;
 *    先試「輯」會剝成「黃伯和編」,正好製造出票上那第三筆髒資料。
 *
 * 4. ★ **剝完剩不到 2 字一律 hold。** 「李繪」剝成「李」沒有意義,
 *    而且正是誤傷真名時會出現的形狀。
 *
 * ════════ 全形標點怎麼寫(陷阱 11) ════════
 * 全形字元一律用 \x{FF1B} / "\u{FF1B}" 這種 escape,**不寫字面全形字元**:
 * 字面全形字元會在生成/複製/存檔時退化(「[;;]」曾讓全形分號整整兩個月從未被拆過),
 * 退化後 regex 照樣編譯得過、只是靜默少比對一半,看不出來。
 *
 * ════════ 原值怎麼保留 ════════
 * `book_persons.credit_text` 存封面署名原文(保留排版與全形),
 * `books.extra[來源]` 存整筆爬蟲原始紀錄 → 原值一直在,不必另開 *_raw 欄。
 *
 * 相關:Asana 1218277971470042(本票)、1218279391096310(9/9 結案的程式面)
 */

// ── 分隔符與括號(**全專案唯一一份**,import.php 的 split_delims() 也吃這裡) ──
// ★ 2026-10-21 加全形逗號（票 1219676923286530）：85920「李志秋，張心瑋」被當成一個人。
//   半形逗號仍不在這裡切（「Smith, John」是同一人）；全形逗號後面只剩學位／會銜時黏回前一段，見 PN_COMMA_SUFFIX。
// ★ 2026-12-07 半形逗號與 & ／＆ 另走 pn_split_amp_comma()（Asana 1221230407641116）：
//   有條件才切（公司名、「姓, 名」、夫妻同姓、中英對照都不切），不能放進這個無條件切的清單。
const PN_DELIMS = [';', "\u{FF1B}", "\u{3001}", "\u{FF0C}"];                            // ; ； 、 ，
// 逗號切開後，整段只是學位／會銜／公司字尾 → 不是另一個人，黏回前一段
//（「ROBERT J.FUREY，PH.D.」「Michael Kennedy，S.J.」「Martin G. Abegg, Jr.」）
// 12/7 補 O.P.（道明會）與 II／III／IV（實測「Gabrielle Kelly, O.P.」）
const PN_COMMA_SUFFIX = '/^[\s\x{3000}]*(?:Ph\.?\s?D\.?|Th\.?\s?D\.?|D\.?\s?Min\.?|Ed\.?\s?D\.?|D\.?D\.?|S\.?J\.?|O\.?S\.?B\.?|O\.?P\.?|Jr\.?|Sr\.?|M\.?D\.?|Ltd\.?|Inc\.?|I{2,3}|IV)[\s\x{3000}]*$/iu';
const PN_OPEN   = ['(' => 1, "\u{FF08}" => 1, '[' => 1, "\u{FF3B}" => 1, "\u{3010}" => 1]; // ( （ [ ［ 【
const PN_CLOSE  = [')' => 1, "\u{FF09}" => 1, ']' => 1, "\u{FF3D}" => 1, "\u{3011}" => 1]; // ) ） ] ］ 】

/**
 * 角色詞 → book_persons.role。
 * ★ 這張表**只用於「整列完全等於」與「角色詞+冒號前綴」**兩種情況。
 *   不要拿它去做包含比對,理由見檔頭第 2 點。
 */
const PN_ROLE_WORDS = [
    '文'       => 'author',      '著'   => 'author',      '作'   => 'author',
    '著者'     => 'author',      '作者' => 'author',      '編著' => 'author',
    '合著'     => 'author',      '口述' => 'author',      '撰'   => 'author',
    '編'       => 'editor',      '主編' => 'editor',      '編輯' => 'editor',
    '編者'     => 'editor',      '總編輯' => 'editor',    '責任編輯' => 'editor',
    '校訂'     => 'editor',      '審訂' => 'editor',      '選編' => 'editor',
    '彙編'     => 'editor',      '編撰' => 'editor',      '編寫' => 'editor',
    '譯'       => 'translator',  '譯者' => 'translator',  '翻譯' => 'translator',
    '編譯'     => 'translator',  '譯著' => 'translator',
    '圖'       => 'illustrator', '繪'   => 'illustrator', '繪圖' => 'illustrator',
    '插圖'     => 'illustrator', '插畫' => 'illustrator', '漫畫' => 'illustrator',
    '攝影'     => 'illustrator',
    // Asana 1221191309610784:「繪者：」「原著：」「原文作者：」當標籤時沒被切/剝(原文作者後面是同一位作者的原文名,切成另一人)
    '繪者'     => 'illustrator', '原著' => 'author',      '原文作者' => 'author',
    // Asana 1221191309610784 第二輪:「中文版主編：李耀全」(換行後接,48943)
    '中文版主編' => 'editor',
];

/**
 * 一個詞就代表**兩個角色**的標籤(Asana 1221191309610784 第二輪:「作繪者:潔西莎.貝格利」= 作者兼繪者)。
 * 只在 pn_label_roles() 與 person_is_role_word() 用,效果同「文、圖:王小明」;不進 PN_ROLE_WORDS(那張表一詞一角色)。
 */
const PN_ROLE_COMBOS = [
    '作繪者' => ['author', 'illustrator'],
];

/**
 * 可以當**字尾註記**剝掉的詞。**比角色詞表窄**,而且是刻意的。
 *
 * ★★ **「文」「圖」「作」「繪」不在裡面,不要順手補齊。**
 *    「陳志文」「王大文」「李文」會被剝成「陳志」「王大」「李」;
 *    「繪」也是女性名字用字。這四個字只在「整列就是它」時才當角色詞處理。
 * ★ 長的排前面 —— 比對順序就是這個陣列的順序(見檔頭第 3 點)。
 */
const PN_TAIL_NOTES = [
    // ★★ 複合尾註要排在最前面(2026-10-03 主機實測補上)。
    //    沒有這一批,「伊爾文等著」只會剝掉「著」變成「伊爾文等」、
    //    「威廉．克萊因 等合著」變成「威廉．克萊因 等」、
    //    「榮鳳,保羅合編著」變成「榮鳳,保羅合」—— 查髒資料的工具自己造髒資料。
    // ★ 2026-10-03 第七輪(C 段 339 列全列審出來的):「尹可名撰著」只命中短的「著」
    //   → 變成「尹可名撰」。「撰」不在本表裡,所以第六輪的殘尾檢查也看不到它 ——
    //   補進複合詞,並另立 PN_TAIL_RESIDUE 把這一型的下一個還沒發現的詞攔成 hold。
    // ★ 2026-10-03 第八輪(C 段 337 列整批重跑比對出來的,而且是**已經寫進生產資料**
    //   才被抓到的):「林治平主編著」只命中「編著」→「林治平主」、
    //   「郭榮剛 共同主編」只命中「主編」→「郭榮剛 共同」。又是同一型。
    '共同主編', '共同編著', '共同編譯', '共同編', '共同著', '共同譯',
    '主編著', '主編譯',
    '等人合著', '等人合編', '等人合譯', '合編著', '等合著', '等合編', '等合譯', '等編著', '撰著',
    // ★★ 「和著」「和編」**不可以放進來**(2026-10-03 自己踩過):
    //    它們比「編」長,會先命中 →「黃伯和編」被剝成「黃伯」。
    //    「蔡春曦.蔡黃玉珍 和著」那種前面有空格的,改由「著」+ PN_DANGLING 擋成 hold,
    //    交人工判 —— 寧可不剝,也不可以把人家名字裡的字吃掉。
    // ★ 2026-10-03 第三輪實測補:「李懷光原著」被剝成「李懷光原」、
    //   「侯士庭新編」被剝成「侯士庭新」—— 又是「長的沒排前面」那一條。
    '責任編輯', '總編輯', '等主編', '等著', '等編', '等譯',
    '原文編譯', '總審訂', '原著', '編選', '編註', '新譯', '改寫', '改編', '審校',
    // ★ 2026-12-07 補「合譯」：原本只命中「譯」→「黃淑惠合譯」被剝成「黃淑惠合」
    '編輯', '主編', '編著', '合著', '合編', '合譯', '編譯', '譯著', '編撰', '編寫',
    '校訂', '審訂', '審譯', '選編', '彙編', '口述',
    '著', '編', '譯', '等',
];

/**
 * 剝完之後**不該留在字尾**的角色字 —— 留著就表示原本是個還沒收錄的複合註記詞。
 *
 * ★★ 2026-10-03 第七輪。第六輪的殘尾檢查只比對 PN_TAIL_NOTES,
 *    而「撰」「述」不在那張表裡(它們在 PN_ROLE_WORDS),所以
 *    「尹可名撰著」剝掉「著」剩「尹可名撰」完全沒被攔到,直接產了改名 SQL。
 *
 * ★★ 這張表**只放幾乎不會當人名末字的角色字**。
 *    「文」「圖」「作」絕對不可以放進來 —— C 段實際就有
 *    「佛洛.麥克艾文著」「伍謂文主編」「詹姆斯．拉文 主編」「馮 煒 文 著」,
 *    放進來會把四個真人的名字擋成 hold。寧可漏,不可誤傷。
 */
/**
 * 可能是**名字用字**的角色詞 —— 「陳志文」「圖們江」「王大作」。
 * 只有這幾個需要「字間空白可能只是排版」那道額外防護,見 strip_person_trailing_role()。
 */
const PN_AMBIGUOUS_TAIL = ['文', '圖', '作'];

const PN_TAIL_RESIDUE = ['撰', '述', '輯', '繪', '攝', '主'];
// ★ 第八輪補「主」:「林治平主」是剝一半的殘尾。
//   ★★ 「同」**試過又拿掉**:放進來會把「周文同著 → 周文同」(站上真有這個人)
//      擋成 hold —— 誤傷一個真人,比漏掉一個複合詞嚴重。
//      「郭榮剛 共同主編」改用 PN_TAIL_NOTES 的「共同*」複合詞處理。
//   代價:「中主著 → 中主」會改走 hold 進人工,實測只有這一列。

/**
 * **前面必須有分隔符**才能剝的註記詞。
 *
 * ★★ 2026-10-03 第四輪 —— 剝除詞分布表釣出來的:
 *    「創造科學翻**譯者**」→「創造科學翻」、「傳月刊靈修**作者**」→「傳月刊靈修」、
 *    「胖手收 插畫創**作者**」→「胖手收 插畫創」、「吳小**新編**」→「吳小」。
 *    這些詞的**結尾就是註記詞本身**,直接剝會把名字砍掉一截 ——
 *    和「陳志**文**」不可當字尾剝是同一型,只是藏得更深:混在 2,400 列明細裡看不到,
 *    是分布表的「併入既有列 0%」把它們指出來的
 *    (剝完的名字站上一列都沒有 = 剝出了一個不存在的人)。
 *    → 要求前置分隔符後,「李安琴 譯者」照剝、「創造科學翻譯者」一個字都不動。
 * ★ 「原著」刻意**不在**這裡:「賈禮榮原著」實測 78% 併得進既有列,沒有分隔符也是對的。
 */
const PN_TAIL_NOTES_SPACED = [
    '著者', '作者', '編者', '譯者', '繪者', '新編', '校對',
];

/**
 * 剝完之後**不可以**留在字尾的字:它們是連接詞的半截,不是名字的結尾。
 * ★ 一律要求前面有分隔符才算 —— 「黃伯和」的「和」是名字的字,
 *   「蔡黃玉珍 和」的「和」前面有空格,那才是半截的「和著」。
 *   這條是 lib_title.php 的 TP_DANGLING 同一招:**剝完殘尾不像名字就 hold,
 *   不自作聰明多吃幾個字**。
 */
const PN_DANGLING = '(?:[\s\x{3000}][\x{7B49}\x{5408}\x{548C}\x{8207}\x{53CA}\x{66A8}]'
                  . '|[,\x{FF0C}\x{3001}\x{FF1B};\/\x{FF0F}\\\\\-\x{FF0D}\x{2014}]'
                  // ★ 第四輪補:「田頌恩◎審訂」→「田頌恩◎」、「郭承天..等 編著」→「郭承天..」
                  . '|[\x{25CE}\x{25CB}\x{25CF}\x{2605}\x{2606}\x{25C6}\x{00B7}\x{2027}\x{FF0E}]|\.+)$';

/**
 * 整列就是這些 → **不是人**,不建 persons 列。
 * ★「等」是舊 split_names() 本來就會跳過的(「王小明;等」的那個「等」),
 *   搬規則時差點漏掉 —— 端到端測試抓到的。不要拿掉。
 */
const PN_FILLER_WORDS = ['等', '等人', '其他', '其它', '無', '不詳', 'N/A', 'n/a', '-'];

/** 字尾註記前面允許有的連接字(「梁淑儀 編」「某某・等著」) */
const PN_TAIL_GLUE = '[\s\x{3000}\x{00B7}\x{2022}\x{FF65}\x{30FB}\/\x{FF0F}\\\\]*';

/** 剝完字尾註記後,至少要剩幾個字才敢採用(見檔頭第 4 點) */
const PN_MIN_LEN = 2;

/**
 * 書目尾巴（2026-10-19，Asana 1219613623198535）：有些書房的作者欄後面直接接
 * 「ISBN ： 978…」「書號：978…」「出版：突破」，或整欄就是 ISBN（正式庫 21 個 person）。
 * ★ ISBN 一定要 13 碼（97[89] 開頭、中間可夾空白或連字號）才算；「出版」一定要接冒號——
 *   「台灣教會公報社出版」沒有冒號，那是出版社名，不能剝。
 */
const PN_BIBLIO_LABEL = '(?:ISBN|書號|书号)';
const PN_ISBN13       = '97[89](?:[\s\x{3000}\-]?\d){10}';

/** 整段只有 ISBN（可帶「ISBN／書號：」標籤）→ 不是人 */
function pn_is_isbn_only(string $s): bool
{
    return (bool) preg_match('/^(?:' . PN_BIBLIO_LABEL . '[\s\x{3000}]*[:\x{FF1A}]?[\s\x{3000}]*)?'
        . PN_ISBN13 . '$/u', trim($s));
}

/**
 * 切掉書目尾巴。回傳 [前面的人名, 切掉的尾巴]；沒有書目尾巴回 null。
 * 只在前面還有字時才切（整段都是書目資料的交給 pn_is_isbn_only）。
 */
function pn_cut_biblio_tail(string $s): ?array
{
    $s = trim($s);
    $res = [
        '/^(.+?)[\s\x{3000}]*(' . PN_BIBLIO_LABEL . '[\s\x{3000}]*[:\x{FF1A}]?[\s\x{3000}]*' . PN_ISBN13 . '.*)$/u',
        '/^(.+?)[\s\x{3000}]+(出版[\s\x{3000}]*[:\x{FF1A}].*)$/u',
        // Asana 1221191309610784:「出版社：」是標籤,可能緊黏人名(「楊淑智出版社： 希望之聲」)
        '/^(.+?)[\s\x{3000}]*(出版社[\s\x{3000}]*[:\x{FF1A}].*)$/u',
    ];
    foreach ($res as $re) {
        if (preg_match($re, $s, $m) && trim($m[1]) !== '') return [trim($m[1]), trim($m[2])];
    }
    return null;
}

/** persons.name 超過這個字數就當「疑似整段文字」,一律人工看 */
const PN_LONG_LEN = 25;

// ──────────────────────────────────────────────────────────────────────────
// 一、HTML entity 解碼(**必須排在 split 之前**)
// ──────────────────────────────────────────────────────────────────────────

/**
 * 解碼署名字串裡的 HTML entity。
 *
 * ★ 呼叫時機:**split_delims() 之前**。entity 結尾的 `;` 就是分隔符,
 *   先切再解碼等於沒修(檔頭第 1 點)。
 *
 * ★ `&semi;`(HTML5 的分號 entity)刻意**不解碼** —— 解出來是個 `;`,
 *   下一步就會被當成分隔符,等於把一個人切成兩個。原樣留著讓它進人工清單。
 *   實務上人名不會有 `&semi;`,寫這一行是為了講明「這裡不是漏掉」。
 */
function decode_person_entities(?string $s): string
{
    $s = (string) $s;
    if ($s === '' || strpos($s, '&') === false) return $s;

    $guard = "\x01PN_SEMI\x02";
    $s = str_ireplace('&semi;', $guard, $s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return str_replace($guard, '&semi;', $s);
}

/** 所有合法的 HTML entity 名稱(由 PHP 自己的表建,不是手列的) */
function pn_entity_names(): array
{
    static $names = null;
    if ($names !== null) return $names;
    $names = [];
    foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_HTML5, 'UTF-8') as $ent) {
        $names[trim($ent, '&;')] = true;
    }
    return $names;
}

/**
 * 字串裡還有沒有沒解掉的 entity。
 *
 * ★ 結尾的 `;` 可有可無,是為了抓**被分隔符切斷的殘骸**
 *   —— `Anselm Gr&uuml` 正是分號被當成分隔符吃掉後留下的半截。
 *
 * ★★ 但「& + 字母」**不等於 entity**。2026-10-03 主機實測:用那個寬鬆樣式盤出 43 列,
 *    其中三十列是「Corrine L. Carvalho&Paul V. Niskanen」「CLOUD&TOWNSEND」
 *    「Tony&Tina牧師」這種**兩個人名中間一個 & 號**,根本沒有 entity。
 *    票上 9/8 量的是 11 筆 —— 數字對不上就是判準太寬。
 *    → 沒有分號的殘骸,**名稱必須真的在 HTML entity 表裡**才算。
 *    (有分號的本來就會被 decode 掉,走到這裡還留著的才是真殘骸。)
 */
function person_entity_fragment(?string $s): ?string
{
    $s = (string) $s;
    if (!preg_match_all('/&(#\d{1,6};?|#x[0-9a-fA-F]{1,6};?|[a-zA-Z][a-zA-Z0-9]{1,30};?)/u', $s, $ms)) {
        return null;
    }
    $valid = pn_entity_names();
    foreach ($ms[1] as $i => $body) {
        if ($body[0] === '#') return $ms[0][$i];              // 數值型一律算
        $name = rtrim($body, ';');
        if (isset($valid[$name])) return $ms[0][$i];
    }
    return null;
}

// ──────────────────────────────────────────────────────────────────────────
// 二、角色詞與字尾註記
// ──────────────────────────────────────────────────────────────────────────

/**
 * 判斷「整列就是一個角色詞」(票上 person 33420「文」、33594「圖」、35736「譯」…)。
 * ★ 完整比對,不是包含比對。
 *
 * @return string|null 對應的 role,不是角色詞則回 null
 */
function person_is_role_word(?string $s): ?string
{
    $s = (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', (string) $s);
    // Asana 1221191309610784 第二輪:「作繪者:」整列只有標籤也不是人(回第一個角色)
    return PN_ROLE_WORDS[$s] ?? PN_ROLE_COMBOS[$s][0] ?? null;
}

/**
 * 整段拆開後**每一塊都是角色詞** → 這段根本不是人。
 *
 * ★ 2026-10-03 第五輪(`--resplit-only` dry-run 實測)抓到:
 *   「文/圖」被建成一個叫「文/圖」的 person。
 *   路徑是:剝掉前綴「文/」之後只剩「圖」一個字 → 太短判 hold → 照原值走 → 建人。
 *   hold 是對的(剝完只剩一個字本來就不該採用),錯在**沒有人問過「這整段是不是人」**。
 * ★ 防誤傷靠的還是同一招:**有一塊不是角色詞就不算**。
 *   「文/王小明」「文子梁」「圖們江」一個都碰不到。
 */
function pn_is_all_role_words(string $s): bool
{
    $parts = preg_split('/[\/\x{FF0F}\\\\\x{3001}\x{FF1B};,\x{FF0C}&\x{FF06}:\x{FF1A}\s\x{3000}]+/u',
                        $s, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts || count($parts) < 2) return false;      // 單一塊交給 person_is_role_word()
    foreach ($parts as $p) {
        if (!isset(PN_ROLE_WORDS[$p]) && !in_array($p, PN_FILLER_WORDS, true)) return false;
    }
    return true;
}

/** 把「文、圖」「文/圖」這種複合標籤拆開;每一段都是角色詞才回 role 陣列,否則回 null */
function pn_label_roles(string $label): ?array
{
    $label = (string) preg_replace('/[\s\x{3000}]+/u', '', $label);
    if ($label === '') return null;
    $parts = preg_split('/[\/\x{FF0F}\\\\\x{3001}\x{FF1B};,\x{FF0C}&\x{FF06}]/u', $label, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return null;
    $roles = [];
    foreach ($parts as $p) {
        // Asana 1221191309610784 第二輪:「作繪者」一詞兩角色
        if (isset(PN_ROLE_COMBOS[$p])) { array_push($roles, ...PN_ROLE_COMBOS[$p]); continue; }
        if (!isset(PN_ROLE_WORDS[$p])) return null;   // 有一段不是角色詞 → 整個不算
        $roles[] = PN_ROLE_WORDS[$p];
    }
    return $roles;
}

/**
 * 比對「角色標籤 + 分隔 + 其餘」。
 *
 * ★★ 斜線在這份資料裡是**兩種角色**,順序因此不能顛倒:
 *    (a) 標籤內的連接號 ——「文/圖:王小明」的斜線連接兩個角色詞
 *    (b) 代替冒號 ——「文／懶鬼KK」的斜線就是冒號
 *    所以**先試冒號**(此時標籤內允許有斜線,(a) 才成立),
 *    沒有冒號再試斜線當冒號((b))。順序反了「文/圖:王小明」會被切成「圖:王小明」。
 *
 * @return array{0:string,1:string,2:string}|null [全部, 標籤, 其餘]
 */
function pn_match_role_label(string $s): ?array
{
    // (a) 冒號當分隔;標籤內可含斜線與反斜線
    if (preg_match('/^([^:\x{FF1A}]{1,12})[:\x{FF1A}][ \t\x{3000}]*(.+)$/u', $s, $m)) return $m;
    // (b) 沒有冒號 → 斜線代冒號;此時標籤內不可再有斜線
    if (preg_match('/^([^:\x{FF1A}\/\x{FF0F}]{1,12})[\/\x{FF0F}][ \t\x{3000}]*(.+)$/u', $s, $m)) return $m;
    return null;
}

/**
 * 剝掉「角色:姓名」的角色前綴。
 * ★ **一定要有冒號**(半形或全形)才動,且冒號前要完全等於角色詞 ——
 *   否則「文子梁」「文心蘭」會被當成「文:子梁」。
 * ★ 冒號後用 `[ \t\x{3000}]*` 不用 `\s*`:`\s*` 會吃掉換行、把下一行誤當人名(陷阱 11)。
 *
 * @return array{clean:string, role:?string, stripped:string[], hold:string[]}
 */
function strip_person_role_prefix(?string $raw): array
{
    $s   = trim((string) $raw);
    $out = ['clean' => $s, 'role' => null, 'stripped' => [], 'hold' => []];
    if ($s === '') return $out;

    if (($m = pn_match_role_label($s)) === null) {
        return $out;
    }
    $roles = pn_label_roles($m[1]);
    if ($roles === null) return $out;

    $rest = trim($m[2]);
    if (mb_strlen($rest, 'UTF-8') < PN_MIN_LEN) {
        $out['hold'][] = '角色前綴「' . trim($m[1]) . '」剝完只剩 ' . mb_strlen($rest, 'UTF-8') . ' 字';
        return $out;
    }
    $out['clean']    = $rest;
    $out['role']     = $roles[0];
    $out['stripped'] = [trim($m[1]) . ':'];
    return $out;
}

/**
 * 剝掉字尾註記(「梁家麟著」→「梁家麟」、「黃伯和編輯」→「黃伯和」)。
 *
 * ★ 長的先試(PN_TAIL_NOTES 的順序就是比對順序)。
 * ★ 剝完 < PN_MIN_LEN 字 → hold,不採用。
 * ★ 剝完若本身還是角色詞(「著者」剝成「著」)→ hold,
 *   這代表這一列根本沒有人名,該走角色詞那條路。
 *
 * @return array{clean:string, role:?string, stripped:string[], hold:string[]}
 */
function strip_person_tail_note(?string $raw): array
{
    $s   = trim((string) $raw);
    $out = ['clean' => $s, 'role' => null, 'stripped' => [], 'hold' => []];
    if ($s === '') return $out;

    // ★ 中段還有另一個署名 → 這一列是兩個人黏在一起,剝字尾救不了。
    //   「傑克.海福德著 呂妙芬譯」只剝掉最後的「譯」會得到
    //   「傑克.海福德著 呂妙芬」—— 比原本更糟。沒有分隔符可切,只能交給人。
    if (($mid = pn_mid_credit($s)) !== null) {
        $out['hold'][] = '中段還有署名「' . $mid . '」→ 兩個以上的人黏在同一列,要人工拆';
        return $out;
    }

    // ★★ PN_TAIL_NOTES_SPACED 的詞黏在字尾、前面又沒有分隔符 → **一律 hold**,
    //    而且**不可以往下掉到比較短的詞**。
    //    「吳小新編」與「侯士庭新編」在規則上無法分辨(一個是「吳小新」+「編」,
    //    一個是「侯士庭」+「新編」)—— 掉到「編」會剝出「侯士庭新」這種不存在的人。
    //    分不出來就交人工,這是本檔從頭到尾的那條線。
    foreach (PN_TAIL_NOTES_SPACED as $note) {
        if (preg_match('/' . preg_quote($note, '/') . '$/u', $s)
            && !preg_match('/' . str_replace(']*', ']+', PN_TAIL_GLUE) . preg_quote($note, '/') . '$/u', $s)) {
            $out['hold'][] = '字尾「' . $note . '」前面沒有分隔符,分不出它是註記還是名字的字,要人工看';
            return $out;
        }
    }

    // 主清單不需要前置分隔符;PN_TAIL_NOTES_SPACED 那批**一定要有**(見該常數的說明)。
    $glue = [];
    foreach (PN_TAIL_NOTES        as $note) $glue[$note] = PN_TAIL_GLUE;
    foreach (PN_TAIL_NOTES_SPACED as $note) $glue[$note] = str_replace(']*', ']+', PN_TAIL_GLUE);

    foreach ($glue as $note => $g) {
        $re = '/' . $g . preg_quote($note, '/') . '$/u';
        if (!preg_match($re, $s, $m)) continue;

        $cand = (string) preg_replace('/[\s\x{3000}]+$/u', '', (string) preg_replace($re, '', $s));
        if ($cand === '') {
            return $out;      // 整列就是註記本身 → 交給角色詞那條路,這裡不動
        }
        if (mb_strlen($cand, 'UTF-8') < PN_MIN_LEN) {
            $out['hold'][] = '字尾「' . $note . '」剝完只剩 ' . mb_strlen($cand, 'UTF-8') . ' 字,不敢剝';
            return $out;
        }
        if (person_is_role_word($cand) !== null) {
            $out['hold'][] = '字尾「' . $note . '」剝完剩「' . $cand . '」,本身還是角色詞';
            return $out;
        }
        if (preg_match('/' . PN_DANGLING . '/u', $cand)) {
            $out['hold'][] = '字尾「' . $note . '」剝完殘尾「'
                           . mb_substr($cand, -3, 3, 'UTF-8') . '」不像名字結尾,要人工看';
            return $out;
        }
        // ★★ 2026-10-03 第六輪(C 段前 30 列就抓到):剝掉**單字**註記後,
        //    殘尾若落在連接字 → hold,**不管前面有沒有空白**。
        //    「曾思瀚&鄧紹光和著」剝掉「著」會剩「…鄧紹光和」——「和著」只剝掉一半。
        //    ★ 不能把「和」無條件剝掉:「黃伯和主編 → 黃伯和」的「和」是名字的字,
        //      兩者在字形上分不開。所以**一律 hold**,代價是「黃伯和著」這種也進人工清單。
        //      寧可多幾列人工,也不要改出一個不存在的人。
        //    ★ 只限單字註記:「黃伯和主編」剝的是兩字的「主編」,不受影響。
        //    ★★ 只有在剩下的字串**還含多人分隔符**時才算 —— 那才是「合著/和著」說得通的情境。
        //       「黃伯和編」剩「黃伯和」沒有分隔符 → 照剝(票上那六筆要收斂到同一個人,
        //       這條不能擋到它)。兩種寫法在字形上分不開,只能靠這個旁證。
        if (mb_strlen($note, 'UTF-8') === 1
            && preg_match('/[&\x{FF06}.\x{FF0E}\x{3001},\x{FF0C}\/\x{FF0F}]/u', $cand)
            && preg_match('/[\x{548C}\x{5408}\x{8207}\x{53CA}\x{66A8}\x{7B49}]$/u', $cand)) {
            $out['hold'][] = '字尾「' . $note . '」剝完殘尾「'
                           . mb_substr($cand, -1, 1, 'UTF-8') . '」是連接字的一半,要人工看';
            return $out;
        }
        // ★★ 剝完**仍以註記詞結尾** → 根本沒剝乾淨(「白立德著著」→「白立德著」)。
        //    重複剝到底看似更聰明,但那是猜;留給人看比較誠實,而且實測只有個位數。
        //    ★ 第七輪再補 PN_TAIL_RESIDUE:「撰」「述」不在 PN_TAIL_NOTES 裡,
        //      「尹可名撰著」就是這樣漏出去變成「尹可名撰」的。
        foreach (array_merge(PN_TAIL_NOTES, PN_TAIL_RESIDUE) as $again) {
            if (preg_match('/' . preg_quote($again, '/') . '$/u', $cand)) {
                $out['hold'][] = '字尾「' . $note . '」剝完仍以「' . $again . '」結尾,沒剝乾淨,要人工看';
                return $out;
            }
        }
        $out['clean']    = $cand;
        $out['role']     = pn_note_role($note);
        $out['stripped'] = [trim($m[0])];
        return $out;
    }
    return $out;
}

/**
 * 註記詞 → role。複合註記(「等譯」「等合著」「合編著」)查不到時,
 * 退而查它的字尾一到兩個字 ——「等譯」的角色就是「譯」。
 * ★ 不這樣做,「唐諾.古特立著 高以峰等譯」切出來的高以峰會掉角色,
 *   靜默變成 author(沿用欄位),而他是譯者。
 */
function pn_note_role(string $note): ?string
{
    return PN_ROLE_WORDS[$note]
        ?? PN_ROLE_WORDS[mb_substr($note, -2, 2, 'UTF-8')]
        ?? PN_ROLE_WORDS[mb_substr($note, -1, 1, 'UTF-8')]
        ?? null;
}

/**
 * 字串**中段**(不是結尾)是不是還有一個角色註記,後面又接著別的字。
 * 「傑克.海福德著 呂妙芬譯」的「著 」就是;「黃伯和編輯」的「編」後面接「輯」不是。
 *
 * @return string|null 命中的註記詞
 */
function pn_mid_credit(string $s): ?string
{
    foreach (PN_TAIL_NOTES as $note) {
        // 註記詞 + 分隔符 + 還有東西 → 中段署名
        // ★ 第四輪補 `.`/`．`/`、`:「孫揚光口述.吳淑玲編撰」的點是兩筆署名之間的分隔。
        //   不會誤判「華德.凱瑟著」—— 那個點不在註記詞後面,而在名字中間。
        $re = '/' . preg_quote($note, '/') . '[\s\x{3000}\x{FF0F}\/\\\\.\x{FF0E}\x{3001}]+\S/u';
        if (preg_match($re, $s)) return $note;
    }
    return null;
}

// ──────────────────────────────────────────────────────────────────────────
// 三、整段文字偵測(只標記,絕不自動改)
// ──────────────────────────────────────────────────────────────────────────

/**
 * 這一列像不像「來源端欄位錯位,整段文字被當成人名」。
 * 票上第五節那一類:作者簡介整段、「序 走在信心之路的你…….IX」、
 * 「經文引用:和合本修訂版聖經(和合本2010上帝版)」、
 * 「凸桑中文聖經協會(代規格:13.6 x 19.6 cm」。
 *
 * ★ 一律只回理由,**不提供 clean** —— 這類要人看,沒有安全的自動解。
 *
 * @return string[] 命中的理由(空陣列 = 看起來是正常人名)
 */
function person_long_text_flags(?string $raw): array
{
    $s = trim((string) $raw);
    if ($s === '') return [];
    $flags = [];
    $len   = mb_strlen($s, 'UTF-8');

    if ($len > PN_LONG_LEN) $flags[] = "長度 {$len} 字";
    if (preg_match('/[\x{3002}\x{FF01}\x{FF1F}]|\.{3}|\x{2026}/u', $s)) $flags[] = '含句末標點或刪節號';
    if (preg_match_all('/[,\x{FF0C}]/u', $s) >= 2) $flags[] = '含兩個以上逗號';

    // 括號不成對 → 來源端就被切斷了(票上 47608 那一筆)
    $open = PN_OPEN; $close = PN_CLOSE; $depth = 0;
    foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
        if (isset($open[$ch]))  $depth++;
        if (isset($close[$ch])) $depth--;
    }
    if ($depth !== 0) $flags[] = '括號不成對';

    // 冒號前不是角色詞的標籤(「經文引用:…」「代規格:…」)
    if (preg_match('/^([^:\x{FF1A}]{1,8})[:\x{FF1A}]/u', $s, $m) && pn_label_roles($m[1]) === null) {
        $flags[] = '冒號前「' . trim($m[1]) . '」不是角色詞';
    }
    // 尺寸、頁數這類規格殘留
    if (preg_match('/\d+(\.\d+)?\s*(cm|mm|公分|頁|元|\x{00D7})/iu', $s)) $flags[] = '含規格數字';

    return $flags;
}

// ──────────────────────────────────────────────────────────────────────────
// 四、異體字(只用於**找出候選**,絕不拿來改寫資料)
// ──────────────────────────────────────────────────────────────────────────

/**
 * 繁體圈內的異體字對(同一個字的不同寫法)。
 *
 * ★★ **刻意不含簡繁對應。** 專案鐵律:判定簡繁只做標記與比對,絕不做字形轉換
 *    (繁體來源套 s2tw 會把「后位→後位」「米母干→米母乾」改壞)。
 *    這張表只在 check_person_names.php 裡當「這一對差的是不是異體字」的**信心指標**,
 *    **不會寫回任何欄位**,合併與否一律由人裁示。
 * ★ 候選本身不靠這張表產生 —— 候選是用「同長度、只差一個字」的通配鍵分群出來的,
 *   所以表裡沒收到的異體字也找得到,只是排在後面、標「未知差異」。
 *
 * key = 較常見的寫法,value = 其他寫法。
 */
const PN_VARIANTS = [
    '托' => ['託'], '啟' => ['啓'], '峰' => ['峯'], '群' => ['羣'],
    '為' => ['爲'], '秘' => ['祕'], '裡' => ['裏'], '傑' => ['杰'],
    '奧' => ['奥'], '內' => ['内'], '真' => ['眞'], '溫' => ['温'],
    '衛' => ['衞'], '卻' => ['却'], '查' => ['査'], '恆' => ['恒'],
    '郎' => ['郞'], '吳' => ['吴'], '黃' => ['黄'], '俞' => ['兪'],
    '褚' => ['禇'], '昇' => ['升'], '於' => ['于'], '絕' => ['絶'],
    '麼' => ['麽'], '瑯' => ['琅'], '冰' => ['氷'], '戶' => ['户'],
    '污' => ['汙'], '緣' => ['縁'], '每' => ['毎'], '叟' => ['叜'],
    '臺' => ['台'],   // 2026-10-03 實測命中:臺灣福音書房編輯部 vs 台灣福音書房編輯部
];

/** 字 → 正規寫法(由 PN_VARIANTS 反查建表) */
function pn_variant_canon_map(): array
{
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    foreach (PN_VARIANTS as $canon => $alts) {
        $map[$canon] = $canon;
        foreach ($alts as $a) $map[$a] = $canon;
    }
    return $map;
}

/** 兩個字是不是同一個字的異體寫法 */
function pn_same_variant(string $a, string $b): bool
{
    if ($a === $b) return true;
    $m = pn_variant_canon_map();
    return isset($m[$a], $m[$b]) && $m[$a] === $m[$b];
}

// ──────────────────────────────────────────────────────────────────────────
// 五、總入口
// ──────────────────────────────────────────────────────────────────────────

/**
 * 對**單一個已經切好的人名**跑全部規則。
 *
 * ★ 注意這裡**不做切割** —— 切割是 pn_split_names() 的事,
 *   而 decode 必須排在切割之前(見檔頭第 1 點)。
 *
 * kind 的意思:
 *   clean          看起來正常,沒動
 *   role_prefix    剝掉了「角色:」前綴
 *   tail_note      剝掉了字尾註記
 *   role_word      **整列就是角色詞,根本不是人** → clean 為空,關聯該移除
 *   filler         整列是填充詞(「等」「其他」)→ 同上,不是人
 *   needs_resplit  **這一列其實是好幾個人** → 要重切,絕不可改名
 *   fullwidth_semi 含全形分號 = 多人擠在同一列 → 要重切,不是剝字
 *   entity         有 entity 殘骸 = 被分隔符切斷的半截 → 要重新 decode 再切
 *   long_text      疑似整段文字 → 人工
 *
 * @return array{clean:string, role:?string, stripped:string[], hold:string[], kind:string}
 */
function normalize_person_name(?string $raw): array
{
    $orig = trim((string) $raw);
    $out  = ['clean' => $orig, 'role' => null, 'stripped' => [], 'hold' => [], 'kind' => 'clean'];
    if ($orig === '') return $out;

    // (a-1) 整段拆開後每一塊都是角色詞(「文/圖」「文、圖」「著/譯」)→ **根本不是人**。
    //       這個結論比「要重切」更明確,所以排在最前面:重切出來也是空的,
    //       但標成 role_word 可以直接進刪除清單,不必繞一圈。
    if (pn_is_all_role_words($orig)) {
        $out['kind']     = 'role_word';
        $out['clean']    = '';
        $out['stripped'] = [$orig];
        return $out;
    }

    // (a0) ★★ 這一列其實是好幾個人 → 要**重切**,不是剝字。
    //      2026-10-03 第二輪主機實測抓到的汙染型 bug:check_person_names 用的是這支
    //      (單一人名),它不會切 →「文:江淑文\圖:陳嘉鈴」只剝掉開頭標籤,
    //      剩下的「江淑文\圖:陳嘉鈴」被當成新名字拿去改名,**比原本更糟**。
    //      判斷條件描述的是「發生了什麼事」(同一條切割管線會切出多段),
    //      不是「資料長什麼樣」(含某個字元)—— 共用檔守則。
    // ★ 全形分號這個標籤比較具體(票上 9/8 實測 56 列,check 工具拿它當基準值),
    //   所以排在一般的 needs_resplit 之前 —— 兩者的處置一樣,都走重切。
    if (mb_strpos($orig, "\u{FF1B}", 0, 'UTF-8') !== false) {
        $out['kind']   = 'fullwidth_semi';
        $out['hold'][] = '含全形分號,是多人擠在同一列 → 走 fix_person_names.php 重切';
        return $out;
    }
    $nSeg = count(pn_segments($orig)['segs']);
    if ($nSeg > 1) {
        $out['kind']   = 'needs_resplit';
        $out['hold'][] = '這一列會切成 ' . $nSeg . ' 個人 → 走 fix_person_names.php 重切,不可改名';
        return $out;
    }

    // (b) entity 殘骸 → 同上,是被切斷的半截,剝字沒有用
    if (($e = person_entity_fragment($orig)) !== null) {
        $out['kind']   = 'entity';
        $out['hold'][] = 'HTML entity 殘骸「' . $e . '」→ 走 fix_person_names.php 重新 decode 再切';
        return $out;
    }
    // (b-2) 2026-10-19 書目尾巴（Asana 1219613623198535）
    //   排在「一列多人要重切」之後：「李志秋，張心瑋合著 書號：978…」會先走重切，
    //   切出來的「書號：978…」那一段再進這裡，被判成 filler。
    //   整段只有 ISBN → filler（不是人，check_person_names 會列進刪除清單）；
    //   人名後面黏書目尾巴 → 切掉後**剩下的人名照原本的規則再跑一次**，種類記成 tail_note
    //   （check_person_names 會找同名的既有列併過去，找不到才改名）。
    if (pn_is_isbn_only($orig)) {
        $out['kind']     = 'filler';
        $out['clean']    = '';
        $out['stripped'] = [$orig];
        return $out;
    }
    if (($cut = pn_cut_biblio_tail($orig)) !== null) {
        [$prefix, $tail] = $cut;
        $inner = normalize_person_name($prefix);
        $inner['stripped'] = array_merge($inner['stripped'], [$tail]);
        if ($inner['kind'] === 'clean' && !$inner['hold']) $inner['kind'] = 'tail_note';
        return $inner;
    }
    // (c-0) 整列是填充詞(「等」「其他」…)→ 不是人
    if (in_array(preg_replace('/[\s\x{3000}]+/u', '', $orig), PN_FILLER_WORDS, true)) {
        $out['kind']     = 'filler';
        $out['clean']    = '';
        $out['stripped'] = [$orig];
        return $out;
    }
    // (c) 整列就是角色詞 → clean 為空,代表「這一列不是人」
    //     Asana 1221191309610784:只有標籤沒有人名(「譯者：」)也算,先去掉結尾冒號再比
    if (($r = person_is_role_word(preg_replace('/[:\x{FF1A}]$/u', '', $orig))) !== null) {
        $out['kind']     = 'role_word';
        $out['clean']    = '';
        $out['role']     = $r;
        $out['stripped'] = [$orig];
        return $out;
    }
    // (d) 疑似整段文字 → 只標記,不剝
    if ($flags = person_long_text_flags($orig)) {
        $out['kind'] = 'long_text';
        $out['hold'] = $flags;
        return $out;
    }
    // (e) 角色前綴
    $p = strip_person_role_prefix($orig);
    if ($p['hold']) {
        $out['kind'] = 'role_prefix';
        $out['hold'] = $p['hold'];
        return $out;
    }
    $cur   = $p['clean'];
    $kind  = $p['stripped'] ? 'role_prefix' : 'clean';
    $role  = $p['role'];
    $strip = $p['stripped'];

    // (f0) 名字後面用明確分隔符掛的角色詞(「雅樹 文」「游紫玲-文」)
    $w = strip_person_trailing_role($cur);
    if ($w['stripped']) {
        $cur   = $w['clean'];
        $kind  = 'tail_note';
        $role  = $role ?? $w['role'];
        $strip = array_merge($strip, $w['stripped']);
    }

    // (f) 字尾註記
    $t = strip_person_tail_note($cur);
    if ($t['hold']) {
        $out['kind'] = 'tail_note';
        $out['hold'] = $t['hold'];
        return $out;
    }
    if ($t['stripped']) {
        $cur   = $t['clean'];
        $kind  = 'tail_note';
        $role  = $role ?? $t['role'];
        $strip = array_merge($strip, $t['stripped']);
    }

    // ★ 收尾防線:**只在真的剝了東西時**才要求結果乾淨。
    //   「圖/賽卓．卡利耶羅 編文/道格．莫斯」剝掉開頭的「圖/」之後,剩下的還帶著
    //   「編文/道格．莫斯」—— 那不是一個人的名字,拿去改名就是改成垃圾。
    //   人名不會含冒號、斜線或反斜線,那些是結構符號。
    //   ★ 沒有要改的列不受這條影響(本來就含斜線又剝不出東西的維持原樣),
    //     否則會把幾千列本來分類正確的資料重新歸類,動到不該動的地方。
    if ($strip && preg_match('/[:\x{FF1A}\/\x{FF0F}\\\\]/u', $cur)) {
        $out['kind']   = $kind;
        $out['hold'][] = '剝完仍含結構符號(冒號/斜線/反斜線):「' . $cur . '」→ 不是乾淨的人名,要人工看';
        return $out;
    }

    $out['clean']    = $cur;
    $out['role']     = $role;
    $out['stripped'] = $strip;
    $out['kind']     = $kind;
    return $out;
}

// ──────────────────────────────────────────────────────────────────────────
// 六、切割(decode → 括號感知切割 → 逐段正規化)
//
// ★ 這一段原本長在 import.php 裡。搬過來是因為 tools/fix_person_names.php
//   必須用**一模一樣**的切法重切既有資料 —— 兩邊切法只要差一點,
//   修復工具就會補出一批跟匯入器不一致的 persons,而且沒有人會發現。
//   import.php 的 split_delims()/split_names() 現在只是套上 tidy()/cap() 的薄殼。
// ──────────────────────────────────────────────────────────────────────────

/**
 * 括號感知的分隔符切割:括號內的分隔符不切。
 *
 * 實例(突破機構 pid 29152561,book_id 105019):
 *   「彭正雄、陳碧凌、Breakazine 創作小組 (彼、桀、onki、gi)」
 * 不感知括號會拆成六個 person,其中「Breakazine 創作小組 (彼」是殘缺髒資料。
 * 括號內的並列是同一個署名的內部結構,不是多位作者。
 * 多值鐵律的兩面:既不可漏拆,也不可過度拆分。
 *
 * @param callable|null $warn 括號不成對時的回報管道(null = 不出聲)
 */
function pn_split_delims(string $s, ?callable $warn = null): array
{
    $delims = PN_DELIMS;
    $open   = PN_OPEN;
    $close  = PN_CLOSE;

    $depth = 0;
    $buf   = '';
    $out   = [];
    $seps  = [];   // $seps[$i] = 切開第 $i 段與第 $i+1 段的那個分隔符
    foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
        if (isset($open[$ch]))  { $depth++;                    $buf .= $ch; continue; }
        if (isset($close[$ch])) { $depth = max(0, $depth - 1); $buf .= $ch; continue; }
        if ($depth === 0 && in_array($ch, $delims, true)) { $out[] = $buf; $seps[] = $ch; $buf = ''; continue; }
        $buf .= $ch;
    }
    // 括號不成對(來源資料本來就殘缺)→ 大聲失敗並退回直接切割,
    // 不讓未閉合的括號把整段後半吞成一個人名。
    if ($depth !== 0) {
        if ($warn) $warn($s);
        return explode(';', str_replace($delims, ';', $s));
    }
    $out[] = $buf;
    // 學位／會銜字尾黏回前一段 —— **只限全形逗號切出來的**（2026-10-21 才加進分隔符的就是它）；
    // 「李四；Jr.」「A、Inc」照舊切，不改寫原本的分隔符
    $merged = [];
    foreach ($out as $i => $seg) {
        if ($merged !== [] && ($seps[$i - 1] ?? '') === "\u{FF0C}" && preg_match(PN_COMMA_SUFFIX, $seg)) {
            $merged[count($merged) - 1] .= "\u{FF0C}" . $seg;
            continue;
        }
        $merged[] = $seg;
    }
    // 頓號串裡有一段整段是機構簡稱(「王大明、華神、李小華」)→ 跟 & 那條一樣整串不切(小布 12/7,見 PN_ORG_SHORT)
    // 小布 12/7 第四次審查:& 與頓號混用(「王大明、李小華&華神」)→ 每一段再用 & 切開看
    // 小布 ef91e0e 審查:& 與全形逗號／全形分號／半形分號混用(「王大明；李小華&華神」「王大明，李小華&華神」
    //   「王大明;李小華&華神」)也一樣整串不切,跟半形逗號(pn_split_amp_comma 一起切 , 與 &)的結果一致。
    //   ★ 這三種分隔符只看**含 & 的段**:「王大明；華神」「王大明;華神」這種沒有 & 的照舊切(既有規則,不擴大)
    if (count($merged) > 1) {
        $dun = in_array("\u{3001}", $seps, true);
        $fw  = in_array("\u{FF0C}", $seps, true) || in_array("\u{FF1B}", $seps, true) || in_array(';', $seps, true);
        foreach ($merged as $seg) {
            if (!$dun && !($fw && preg_match('/[&\x{FF06}]/u', $seg))) continue;
            if (pn_has_org_short_piece($seg, '/[&\x{FF06}]/u')) return [$s];
        }
    }
    return $merged;
}

/**
 * 整串署名開頭的**複合角色標籤**(「文、圖:王小明」的「文、圖:」)。
 *
 * ★ 為什麼要在切割之前處理:「文、圖:王小明」的「、」同時是角色標籤的連接號**和**
 *   人名分隔符。先切就會得到「文」(自成一列的角色詞,票上第二節那 34 本)
 *   與「圖:王小明」—— 人救回來了,但「文」那個角色憑空消失,
 *   王小明只剩繪者、不是作者。
 *
 * ★ 只有在**剩下的部分不再出現任何「角色詞:」**時才套用。
 *   「文:甲;圖:乙」的剩餘是「甲;圖:乙」,裡面還有「圖:」——
 *   這種整串套同一組角色會把乙也標成作者,所以退回去走逐段處理(那條路本來就對)。
 *
 * @return array{roles:string[], rest:string}|null
 */
function pn_strip_leading_role_label(string $s): ?array
{
    if (($m = pn_match_role_label($s)) === null) return null;
    $roles = pn_label_roles($m[1]);
    if ($roles === null || count($roles) < 2) return null;     // 單一角色走逐段那條路就夠了
    $rest = trim($m[2]);
    // 剩餘還有「角色詞:」→ 整串不是同一組角色,退回逐段處理
    foreach (preg_split('/[' . "\x{3001}" . '\x{FF1B};]/u', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $seg) {
        if (preg_match('/^([^:\x{FF1A}]{1,8})[:\x{FF1A}]/u', trim($seg), $mm)
            && pn_label_roles($mm[1]) !== null) {
            return null;
        }
    }
    return ['roles' => array_values(array_unique($roles)), 'rest' => $rest];
}

/** 角色詞的 regex 選項(長的排前面,否則「總編輯」會先被「編」吃掉) */
function pn_role_alt(): string
{
    static $alt = null;
    if ($alt !== null) return $alt;
    $words = array_keys(PN_ROLE_WORDS);
    usort($words, fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    $alt = implode('|', array_map(fn($w) => preg_quote($w, '/'), $words));
    return $alt;
}

/**
 * 切點用的角色詞選項:PN_ROLE_WORDS 再加 PN_ROLE_COMBOS(長的排前面)。
 * 小布 12/18 審查 PR #63:「王小明　作繪者:李四」沒被切 —— 切點 regex 只認一詞一角色的表。
 * ★ 只給 pn_split_role_boundaries() 用;字尾剝角色(strip_person_trailing_role)仍用 pn_role_alt(),
 *   那邊只回得出一個角色,「某某 作繪者」剝了會掉一個角色,維持不剝。
 */
function pn_role_alt_split(): string
{
    static $alt = null;
    if ($alt !== null) return $alt;
    $words = [...array_keys(PN_ROLE_WORDS), ...array_keys(PN_ROLE_COMBOS)];
    usort($words, fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    $alt = implode('|', array_map(fn($w) => preg_quote($w, '/'), $words));
    return $alt;
}

/**
 * 在「角色詞 + 冒號或斜線」的邊界再切一刀。
 *
 * ★ 為什麼需要(2026-10-03 主機實測):站方用 `\`、`/`、`／` 當人名分隔符,
 *   「文:江淑文\圖:陳嘉鈴」「文:南希．葛絲瑞/圖:珍妮．布雷克」這種寫法有 109 列。
 *   這些字元**不能**無條件當分隔符 ——「亨利.克勞德/約翰.湯森德」是兩個人沒錯,
 *   但「文／懶鬼KK」的斜線卻是代替冒號的。**無法從字元本身判斷**。
 *
 * ★ 所以只切在一個可以證明的位置:**角色詞緊接冒號或斜線,而且它前面是開頭或分隔符**。
 *   這條件下切點必定是一個新署名的開頭。
 *   「江淑文／圖:陳」的「文」前面是「淑」不是分隔符 → 不切(名字不會被腰斬)。
 */
function pn_split_role_boundaries(string $s): array
{
    // 角色詞前面允許的分隔符(2026-10-03 第二輪實測補上 `,` 與 `&`:
    //「文／避雨,圖／那羊」「文/安德蕾．普蘭&圖/馬帝歐．朗彭」)
    // Asana 1221191309610784 補右括號:「…(Kathy Keller)譯者： 楊淑智」
    // Asana 1221191309610784 第二輪補直線 | ｜(「拿添．勒沙｜譯者：區可茵」);
    //   前面是拉丁字母也可切(「Ed Silvoso譯者： 連皓晴」),但只限「角色詞+冒號」,斜線不算
    // Asana 1221191309610784 第二輪:括號裡整段是「角色詞+冒號+人名」(「黃安榮（編者：李芷晴）」)
    //   → 去掉外層括號、前面補空白當切點。括號裡沒有冒號的(「吳國傑（主編）」「王小明（Wang）」)不動
    $s = (string) preg_replace('/[(\x{FF08}\[\x{FF3B}\x{3010}][\s\x{3000}]*((?:' . pn_role_alt_split()
        . ')[:\x{FF1A}][^()\x{FF08}\x{FF09}\[\]\x{FF3B}\x{FF3D}\x{3010}\x{3011}]+?)[\s\x{3000}]*[)\x{FF09}\]\x{FF3D}\x{3011}]/u', ' $1', $s);
    $re = '/(?=(?:^|(?<=[;\x{FF1B}\x{3001}\\\\\/\x{FF0F}\s\x{3000},\x{FF0C}&\x{FF06})\x{FF09}\]\x{FF3D}\x{3011}|\x{FF5C}]))(?:' . pn_role_alt_split()
        . ')[:\x{FF1A}\/\x{FF0F}]|(?<=[A-Za-z])(?:' . pn_role_alt_split() . ')[:\x{FF1A}])/u';
    $parts = preg_split($re, $s, -1, PREG_SPLIT_NO_EMPTY);
    return $parts === false || !$parts ? [$s] : $parts;
}

/** 切出來的片段,頭尾的分隔符殘渣要去掉(「文:江淑文\」的那個反斜線) */
function pn_trim_segment(string $s): string
{
    // Asana 1221191309610784 補直線 | ｜:「薄玉珍 | 譯者：肖濤」切完留「薄玉珍 |」
    return (string) preg_replace(
        '/^[\s\x{3000},\x{FF0C}\x{3001};\x{FF1B}\/\x{FF0F}\\\\&\x{FF06}|\x{FF5C}]+|[\s\x{3000},\x{FF0C}\x{3001};\x{FF1B}\/\x{FF0F}\\\\&\x{FF06}|\x{FF5C}]+$/u',
        '', $s);
}

/** 字尾註記的 regex 選項(長的先,且**排除「等」** —— 它不單獨當切點) */
function pn_tail_alt(): string
{
    static $alt = null;
    if ($alt !== null) return $alt;
    $words = array_values(array_filter(PN_TAIL_NOTES, fn($w) => $w !== '等'));
    $alt = implode('|', array_map(fn($w) => preg_quote($w, '/'), $words));
    return $alt;
}

/**
 * 署名寫在人名**後面**時的切點:「巴刻著 趙中輝譯」「陸艾文著/高鳳仙譯」。
 *
 * ★ 2026-10-03 實測:這一型在 long_text 裡有好幾百列,而且角色是現成的 ——
 *   切開之後作者與譯者各自歸位,不必猜。
 * ★ 切點條件很窄:**註記詞後面必須緊接分隔符,而且後面還有字**。
 *   「黃伯和編輯」的「編」後面是「輯」→ 不切;「梁淑儀 編」的「編」在結尾 → 不切。
 *   這和「陳志文」活下來是同一個理由:**沒有分隔符就不是切點**。
 */
function pn_split_suffix_credits(string $s): array
{
    // ★★ 後面若是左括號就**不切**:「約珥．薩頓 主編 (Joel Sutton)」的括號裡
    //    是同一個人的英文名,切開會憑空生出一個叫「(Joel Sutton)」的人。
    //    (這是本切法自己會造的傷,不是舊資料的問題 —— 2026-10-03 第三輪抓到。)
    $sep  = '[\s\x{3000}\/\x{FF0F}\\\\]';
    $open = '[(\x{FF08}\[\x{FF3B}\x{3010}]';
    $re   = '/(?:' . pn_tail_alt() . ')(?=' . $sep . '+(?!' . $open . ')\S)/u';
    if (!preg_match_all($re, $s, $m, PREG_OFFSET_CAPTURE)) return [$s];
    $out  = [];
    $prev = 0;
    foreach ($m[0] as [$txt, $off]) {
        $end   = $off + strlen($txt);
        $out[] = substr($s, $prev, $end - $prev);
        $prev  = $end;
    }
    $out[] = substr($s, $prev);
    $out = array_values(array_filter(array_map('trim', $out), fn($x) => $x !== ''));
    return $out ?: [$s];
}

/**
 * 名字後面用**明確的分隔符**掛一個角色詞:「雅樹 文」「游紫玲-文」「飯嶌玲子 繪」「雷日昇 攝影」。
 *
 * ★ 這裡可以用完整的角色詞表(含「文」「圖」「繪」),因為**分隔符是必要條件** ——
 *   「陳志文」「李文」「文子梁」沒有分隔符,一個都碰不到。
 *   這是本檔唯一讓「文」出現在字尾處理裡的地方,條件放寬一個字都不行。
 */
function strip_person_trailing_role(?string $raw): array
{
    $s   = trim((string) $raw);
    $out = ['clean' => $s, 'role' => null, 'stripped' => [], 'hold' => []];
    if ($s === '') return $out;

    $re = '/^(.{2,}?)[\s\x{3000}\-\x{FF0D}\/\x{FF0F}\\\\]+(' . pn_role_alt() . ')$/u';
    if (!preg_match($re, $s, $m)) return $out;

    $cand = trim($m[1]);
    if (mb_strlen($cand, 'UTF-8') < PN_MIN_LEN || person_is_role_word($cand) !== null) {
        return $out;
    }
    // ★★ 2026-10-03 第九輪:站方常把名字寫成「馮 煒 文」(每個字之間都加空白)。
    //    那些空白**不是分隔符**,是排版 —— 可是這條規則的前提就是「空白=分隔符」,
    //    於是「馮 煒 文」被剝成「馮 煒」,砍掉人家名字的最後一個字。
    //    只對「文」「圖」「作」這三個**本來就可能是名字用字**的詞設防:
    //    剩下的部分如果整串都是「單字+空白」,就不剝。
    //    ★ 「某某 文」「王小明 圖」照剝(剩下的不是單字串);
    //      「李 安 琴 譯」也照剝(「譯」不在這三個字裡,它不會是名字的最後一字)。
    if (in_array($m[2], PN_AMBIGUOUS_TAIL, true)) {
        $segs = preg_split('/[\s\x{3000}]+/u', $cand, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $allSingle = count($segs) >= 2;
        foreach ($segs as $sg) { if (mb_strlen($sg, 'UTF-8') !== 1) { $allSingle = false; break; } }
        if ($allSingle) {
            $out['hold'][] = '「' . $cand . ' ' . $m[2] . '」整串是單字加空白的寫法,'
                           . '那個空白可能只是排版不是分隔符,要人工看';
            return $out;
        }
    }
    $out['clean']    = $cand;
    $out['role']     = PN_ROLE_WORDS[$m[2]] ?? null;
    $out['stripped'] = [$m[2]];
    return $out;
}

// ──────────────────────────────────────────────────────────────────────────
// 七、& ／＆ 與半形逗號(2026-12-07,Asana 1221230407641116)
//
// books_dev 實測:persons.name 含 & 或 ＆ 的 724 列、含半形逗號的 978 列,
// 絕大多數是「甲&乙」「傅子萱, 林少軒」「G. K. Beale, Mitchell Kim」這種多人擠一列。
// 但這兩個符號不能像 PN_DELIMS 那樣無條件切 —— 下面幾種切了就是造假人:
//   - 機構名:「Milk & Honey Worship」「約書亞樂團&HILLSONG Y&F」「RTF Publishing Co., Ltd」
//   - 縮寫:「T&T」「B&H」「AT&T」(& 兩邊緊貼、有一邊只有一兩個字母)
//   - 英文「姓, 名」:「Smith, John」「Larson, Bob」(有一段只有一個字)
//   - 夫妻同姓:「David & Claudia Arp」「史蒂文&亞里斯.肯瑞克」「貝瑞, 蘿莉‧伯恩」
//     (前一段只有名、後一段才帶姓 → 切開會生出一個只有名字的人)
//   - 中英對照:「巴杜法尼,Martin H. Padovani」(常是同一人的兩種寫法)
//   - 簡介段落:有句號、冒號、數字,或一段太長
// ★ 原則和本檔其他切法一樣:**只在證明得了的地方切,證明不了就整段照舊**(不切、不 hold,
//   跟改版前完全一樣),由人工清單處理。寧可少切,不可切錯。
// ──────────────────────────────────────────────────────────────────────────

/** 署名裡出現這些字 → 是機構／團體,裡面的 & 與逗號不是人名分隔符 */
const PN_ORG_WORDS = '/\b(?:Press|Publish\w*|Books?|Co|Company|Corp\w*|Inc|Ltd|LLC|Worship|Ministr\w*|Music|Media|Group|Associates|Band|Records|Foundation|Society|Fellowship|Team|Studio|University|College)\b'
                   . '|出版|書房|書局|書店|公司|樂團|樂隊|團契|教會|協會|基金會|事工|中心|機構|學會|工作室|編輯部|團隊|小組|敬拜|大學|學院|公會|校友會|神學院|校園|劇團|宣道會|浸信會|福音會|聖經會|文藝社/iu';

/** 名字中間的間隔點(「亞里斯.肯瑞克」「蘿莉‧伯恩」) */
const PN_NAME_DOT = '[.\x{FF0E}\x{2027}\x{00B7}\x{30FB}\x{2022}\x{FF65}\x{02D9}]';   // 12/7 補 ˙(U+02D9,「亨利˙克勞德」)

/** 整段是「等人」意思的英文尾巴 → 不是人,丟掉 */
const PN_LATIN_FILLER = '/^(?:and\s+)?(?:others|other\s+contributors)\b.*$|^et\.?\s*al\.?$|^etc\.?$/iu';

/**
 * 常見姓氏(繁體單姓約 390 個)。小布 12/7 審查 b:
 * 沒有間隔點的中文段要以這些姓開頭才切 —— 擋「桑蒂&傑夫」「約翰&瑪莉」(只有名字)
 * 與「天恩&橄欖」「浸宣&證主」「華神&校友會」這類機構簡稱。
 * ★ 刻意不收「台」「臺」「香」「天」「保」:實測都是機構或名字開頭(台灣聖經公會、天道、保羅)。
 * ★ 只寫繁體。簡體寫法由程式轉出來(PN_SURNAMES_*_SIMP),不手寫 —— 手寫版漏了许韩万温庄纪华时齐(小布 12/7)。
 */
const PN_SURNAMES_TRAD =
      '王李張劉陳楊黃趙吳周徐孫馬朱胡郭何高林羅鄭梁謝宋唐許韓馮鄧曹彭曾蕭田董袁潘于蔣蔡余杜葉程蘇魏呂丁任沈姚盧姜崔鍾鐘譚陸汪范金石廖賈夏韋付方白鄒孟熊秦邱江尹薛閻段雷侯龍史陶黎賀顧毛郝龔邵萬錢嚴覃武戴莫孔向湯常溫康施文牛樊葛邢安齊易喬伍龐顏倪莊聶章魯岳翟殷詹申歐耿關蘭焦俞左柳甘祝包寧甯尚符舒阮柯紀梅童凌畢單季裴霍涂塗成苗谷盛曲翁冉駱藍路游辛靳管柴蒙鮑華喻祁蒲房滕屈饒解牟艾尤陽時穆農司卓古吉繆簡車項連麥褚婁竇戚岑景黨宮費卜冷晏席衛米柏宗瞿桂全佟應臧閔苟鄔邊卞姬師仇欒隋商刁沙榮巫寇桑郎甄叢仲虞敖鞏明佘池查麻苑遲鄺官封談匡鞠惠荊樂冀郁胥南班儲栗燕楚鄢勞諶奚皮粟冼藺樓盤滿聞位厲區郜闞花權強帥屠豆朴蓋練廉禹井祖漆巴豐支卿國狄平計索宣晉相初門雲容敬來扈晁芮都普闕浦戈伏鹿薄邸雍辜羊烏母裘亓修邰赫杭況宿鮮印逯隆茹諸戰慕危亢嵇湛賓戎勾茅利於居揭干尉斯元束檀衣信展陰昝智幸奉衡富堯傅洪賴粘鄞範';
const PN_SURNAMES_DOUBLE_TRAD = ['歐陽', '司馬', '諸葛', '上官', '東方', '皇甫', '尉遲', '公孫', '慕容', '長孫', '夏侯', '軒轅',
                                 '令狐', '司徒', '澹臺', '宇文', '鮮于', '申屠', '端木', '張簡', '范姜', '張廖'];
/**
 * 簡體寫法:**由 pn_gen_simp_surnames() 用 PHP intl 的 Transliterator(Traditional-Simplified)轉出來**,
 * 結果貼在這裡(正式站不一定裝 intl,執行時不依賴它)。改了上面的繁體表就重新產生:
 *   php -r 'require "tools/lib_person.php"; var_export(pn_gen_simp_surnames());'
 * test_lib_person.php 在有 intl 的環境(CI 有裝)會重算一次比對,對不上就失敗 —— 手改這兩行會被抓到。
 */
const PN_SURNAMES_SINGLE_SIMP = '张刘陈杨黄赵吴孙马罗郑谢许韩冯邓萧蒋叶苏吕卢钟谭陆贾韦邹阎龙贺顾龚万钱严汤温齐乔庞颜庄聂鲁欧关兰宁纪毕单骆蓝鲍华饶阳时农缪简车项连麦娄窦党宫费卫应闵邬边师栾荣丛巩迟邝谈荆乐储劳谌蔺楼盘满闻厉区阚权强帅盖练丰国计晋门云来阙乌况鲜诸战宾阴尧赖';
const PN_SURNAMES_DOUBLE_SIMP = ['欧阳', '司马', '诸葛', '东方', '尉迟', '公孙', '长孙', '轩辕', '澹台', '鲜于', '张简', '张廖'];
/** 轉換表轉不出來的通行異體(Transliterator 把「閻」轉成「阎」,大陸常見寫法「闫」轉不到)—— 小對照表,只收這種 */
const PN_SURNAMES_SIMP_VARIANTS = '闫';

const PN_SURNAMES_SINGLE = PN_SURNAMES_TRAD . PN_SURNAMES_SINGLE_SIMP . PN_SURNAMES_SIMP_VARIANTS;
const PN_SURNAMES_DOUBLE = [...PN_SURNAMES_DOUBLE_TRAD, ...PN_SURNAMES_DOUBLE_SIMP];

/**
 * 由繁體姓氏表、機構簡稱表轉出簡體(只回跟繁體不同的)。需要 PHP intl;沒有 intl 回 null。
 * @return array{single:string, double:string[], org:string[]}|null
 */
function pn_gen_simp_surnames(): ?array
{
    if (!class_exists('Transliterator')) return null;
    $tr = Transliterator::create('Traditional-Simplified');
    if ($tr === null) return null;
    $single = '';
    foreach (mb_str_split((string) $tr->transliterate(PN_SURNAMES_TRAD), 1, 'UTF-8') as $c) {
        if (mb_strpos(PN_SURNAMES_TRAD, $c, 0, 'UTF-8') === false && mb_strpos($single, $c, 0, 'UTF-8') === false) $single .= $c;
    }
    $double = [];
    foreach (PN_SURNAMES_DOUBLE_TRAD as $d) {
        $s = (string) $tr->transliterate($d);
        if (!in_array($s, PN_SURNAMES_DOUBLE_TRAD, true) && !in_array($s, $double, true)) $double[] = $s;
    }
    $org = [];
    foreach (PN_ORG_SHORT_TRAD as $d) {
        $s = (string) $tr->transliterate($d);
        if (!in_array($s, PN_ORG_SHORT_TRAD, true) && !in_array($s, $org, true)) $org[] = $s;
    }
    return ['single' => $single, 'double' => $double, 'org' => $org];
}

/** 這一段中文(沒有間隔點)是不是以常見姓氏開頭 */
function pn_starts_with_surname(string $b): bool
{
    $b = (string) preg_replace('/^[\s\x{3000}]+/u', '', $b);
    if (in_array(mb_substr($b, 0, 2, 'UTF-8'), PN_SURNAMES_DOUBLE, true)) return true;
    $c = mb_substr($b, 0, 1, 'UTF-8');
    return $c !== '' && mb_strpos(PN_SURNAMES_SINGLE, $c, 0, 'UTF-8') !== false;
}

/**
 * 機構常見簡稱(小布 12/7:「宣道&文藝」「高點&文藝」「華神&文藝」以姓氏字開頭還是被切)。
 * 任一段**整段就等於**表上的字就整串不切(小布 12/7 第二次審查:「華神&李小華」「宣道&李小華」也不切);
 * 只比整段,「高明&文杰」「宣道華&李小華」這種人名照切。
 */
const PN_ORG_SHORT_TRAD = ['宣道', '高點', '華神', '天道', '證主', '道聲', '基道', '突破', '中主', '校園', '浸宣', '天恩', '橄欖',
                           '文藝', '福音', '真理', '聖經', '學園', '以琳', '台福', '光啟', '中華', '衛理', '浸信', '長老', '信義',
                           '建道', '播道', '台神', '中神', '道風', '漢語', '協同'];
/** 簡體寫法:pn_gen_simp_surnames()['org'] 轉出來貼上(同上,測試會重算比對,不可手改) */
const PN_ORG_SHORT_SIMP = ['高点', '华神', '证主', '道声', '校园', '橄榄', '文艺', '圣经', '学园', '光启', '中华', '卫理', '长老', '信义', '道风', '汉语', '协同'];
const PN_ORG_SHORT = [...PN_ORG_SHORT_TRAD, ...PN_ORG_SHORT_SIMP];

/**
 * 開頭的國籍／朝代標籤「(美)」「[英]」「〔韓〕」「【宋】」(括號裡一到兩個漢字):回 [標籤(含後面空白), 其餘]。
 * 沒有標籤回 ['', 原字串]。小布 12/7:標籤的括號讓「其他段也有括號」的檢查誤判,原文名配對與人數檢查都被跳過。
 */
function pn_lead_tag(string $s): array
{
    if (preg_match('/^([\s\x{3000}]*[(\x{FF08}\[\x{FF3B}\x{3014}\x{3010}]\p{Han}{1,2}[)\x{FF09}\]\x{FF3D}\x{3015}\x{3011}][\s\x{3000}]*)(.+)$/us', $s, $m)) {
        return [$m[1], $m[2]];
    }
    return ['', $s];
}

/**
 * 一段結尾的括號:回 [括號前, 空白, 左括號, 括號內, 右括號, 括號後的字尾註記];不是以括號結尾回 null。
 * 認 ( （ [ ［ 【(小布 12/7 審查 c)。
 * 括號後面只准跟字尾註記(「(John Smith & Mary Jones)合著」,PN_TAIL_NOTES 裡的字),
 * 跟別的字就不算結尾括號(小布 12/7:合著接在括號後面時,人數檢查被跳過)。
 */
function pn_trailing_paren(string $seg): ?array
{
    $br = '()\x{FF08}\x{FF09}\[\]\x{FF3B}\x{FF3D}\x{3010}\x{3011}';
    if (!preg_match('/^([^' . $br . ']+?)([\s\x{3000}]*)([(\x{FF08}\[\x{FF3B}\x{3010}])([^' . $br . ']+)([)\x{FF09}\]\x{FF3D}\x{3011}])([^' . $br . ']*)$/u',
                    $seg, $m)) {
        return null;
    }
    $tail = (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $m[6]);
    if ($tail !== '' && !in_array($tail, PN_TAIL_NOTES, true)) return null;
    return [$m[1], $m[2], $m[3], $m[4], $m[5], $tail];
}

/** 括號內容只是角色(「（編著）」「(譯)」)→ 不是原文名 */
function pn_paren_is_role(string $inner): bool
{
    $t = (string) preg_replace('/[\s\x{3000}]+/u', '', $inner);
    return $t !== '' && (pn_label_roles($t) !== null || in_array($t, PN_TAIL_NOTES, true));
}

/** 括號內容看起來是英文名(有英文字母、沒有中日韓文字) */
function pn_paren_is_latin(string $inner): bool
{
    return (bool) preg_match('/[A-Za-z]/', $inner)
        && !preg_match('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $inner);
}

/**
 * 括號裡切成英文全名(以 & ＆ , ， / ／ 、 ; ；切;「, Jr.」黏回前一個)。
 * 只要有一個不是英文全名(至少兩個字、沒有中文、沒有 by／edited／and)就回 null。
 */
function pn_paren_names(string $inner): ?array
{
    $names = [];
    foreach (preg_split('/[&\x{FF06},\x{FF0C}\/\x{FF0F}\x{3001};\x{FF1B}]/u', $inner) ?: [] as $p) {
        $t = (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $p);
        if ($names && preg_match(PN_COMMA_SUFFIX, $t)) { $names[count($names) - 1] .= ', ' . $t; continue; }
        if ($t === '') continue;
        $names[] = (string) preg_replace('/^(?:and|with)\s+(?=\pL)/iu', '', $t);
    }
    if (!$names) return null;
    foreach ($names as $nm) {
        if (preg_match('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $nm)) return null;
        $tok = array_filter(preg_split('/[\s\x{3000}.\x{FF0E},]+/u', $nm, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                            fn($w) => (bool) preg_match('/\pL/u', $w));
        if (count($tok) < 2 || mb_strlen($nm, 'UTF-8') > 40) return null;
        if (preg_match('/\s(?:and|with)\s|\b(?:by|revised|edited|translated|eds?\.?|editors?)\b/iu', $nm)) return null;
    }
    return $names;
}

/** 英文全名的姓(最後一個字;「, Jr.」之前) */
function pn_latin_surname(string $nm): string
{
    $nm = (string) preg_replace('/,.*$/u', '', $nm);
    $tok = preg_split('/[\s\x{3000}.\x{FF0E}]+/u', trim($nm), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return mb_strtolower((string) end($tok), 'UTF-8');
}

/** 拿掉成對括號裡的東西,只看括號外(「卜安迪 (John Stott & Andrew T. Le Peau)」) */
function pn_outside_parens(string $s): string
{
    $re = '/[(\x{FF08}\[\x{FF3B}\x{3010}][^()\x{FF08}\x{FF09}\[\]\x{FF3B}\x{FF3D}\x{3010}\x{3011}]*[)\x{FF09}\]\x{FF3D}\x{3011}]/u';
    for ($i = 0; $i < 5; $i++) {
        $t = (string) preg_replace($re, ' ', $s);
        if ($t === $s) break;
        $s = $t;
    }
    return trim($s);
}

/**
 * 跨站模糊比對用的第一作者:去掉括號內容(( ) （ ） [ ] ［ ］ 【 】)。
 * import.php 的 fuzzy_key() 與 tools/check_fuzzy_impact.php 都吃這一支,不各寫一份。
 * ★ 2026-12-07(Asana 1221230407641116):括號原文名配對讓 pctpress 的第一作者變成
 *   「戈登．費依 (Gordon D.Fee)」,跟 campus 的「戈登．費依」比不中(books_dev 實測拆開 1 組)。
 *   原文名、國籍「(美)」這類括號註記不是比對的重點,去掉再比。
 * ★ 整個名字都在括號裡(「(Barbara R. Rossing & …)」)→ 去掉會變空字串,照原值比。
 * ★ 只用在比對鍵,不改寫進 persons.name 的值。
 */
function pn_fuzzy_author(?string $name): ?string
{
    if ($name === null) return null;
    $t = pn_outside_parens($name);
    // 小布 12/7:去掉括號後剩不到兩個字(「約 (John Piper)」)或只剩角色字(「編者 (John Smith)」)
    // → 剩下的東西認不出是誰,不同書會撞在一起;照原值比
    $core = (string) preg_replace('/[\s\x{3000}\p{P}\p{S}]+/u', '', $t);
    if (mb_strlen($core, 'UTF-8') < 2 || person_is_role_word($core) !== null || in_array($core, PN_TAIL_NOTES, true)) {
        return $name;
    }
    return $t;
}

/**
 * 同一本書同角色已經掛著的人,用來擋「同一人換個寫法再掛一次」(Asana 1221842905370390)。
 * 12/26 cciusa 併進既有書時,署名「倪柝聲 (Watchman Nee)」在站上沒有一字不差的列 → 新建一個人再掛上去,
 * 書頁就出現「倪柝聲 (Watchman Nee)、倪柝聲」(正式庫 1,001 本)。
 * 比對鍵:pn_fuzzy_author() 拿掉括號原文名(剩不到兩個字照原值),再拿掉空白與各種間隔號(．‧.・·),不分大小寫。
 * 只在同一本書、同一角色裡比,不拿來跨書認人(同名不同人的風險留給人工)。
 * import.php(併進既有書)與 fix_person_names.php(從 extra 各來源重切補掛)共用。
 */
function pn_person_key(string $name): string
{
    $t = (string) pn_fuzzy_author($name);
    $t = (string) preg_replace('/[\s\x{3000}.\x{FF0E}\x{2027}\x{30FB}\x{00B7}\x{FF65}\x{2022}]+/u', '', $t);
    return mb_strtolower($t, 'UTF-8');
}

/** $existing:這本書這個角色已掛的人名(persons.name)。有同一人 → true(不要再建、再掛) */
function pn_dup_on_book(string $name, array $existing): bool
{
    $k = pn_person_key($name);
    if ($k === '') return false;
    foreach ($existing as $e) {
        if ($e !== null && $e !== $name && pn_person_key((string) $e) === $k) return true;
    }
    return false;
}

/**
 * 從要補的清單拿掉「同書同角色已有同一人」的寫法(Asana 1221842905370390)。
 * $cur:"name\trole" => person_id(已掛);$want:"name\trole" => [...](重切結果);$missing ⊂ $want。
 * 已掛的有同一人 → 不補;都沒掛 → 同一人的幾個寫法只留最短的(一樣長取字典序小的),其他不補。
 */
function pn_drop_same_person(array $missing, array $cur, array $want): array
{
    $byRole = [];
    foreach (array_keys($cur) as $k) { [$n, $r] = explode("\t", $k, 2); $byRole[$r]['cur'][] = $n; }
    foreach ($want as $v) { $byRole[$v['role']]['want'][] = $v['name']; }
    $out = [];
    foreach ($missing as $k => $v) {
        $r = $v['role'];
        if (pn_dup_on_book($v['name'], $byRole[$r]['cur'] ?? [])) continue;
        $key = pn_person_key($v['name']);
        $better = false;
        foreach ($byRole[$r]['want'] ?? [] as $o) {
            if ($o === $v['name'] || pn_person_key($o) !== $key) continue;
            $lo = mb_strlen($o, 'UTF-8'); $lv = mb_strlen($v['name'], 'UTF-8');
            if ($lo < $lv || ($lo === $lv && strcmp($o, $v['name']) < 0)) { $better = true; break; }
        }
        if ($better) continue;
        $out[$k] = $v;
    }
    return $out;
}

/** 名字裡括號中的英文(原文名),每個括號一筆原字串;沒有回 [] */
function pn_fuzzy_paren_latin(?string $name): array
{
    if ($name === null || !preg_match_all('/[(\x{FF08}\[\x{FF3B}\x{3010}]([^()\x{FF08}\x{FF09}\[\]\x{FF3B}\x{FF3D}\x{3010}\x{3011}]*)[)\x{FF09}\]\x{FF3D}\x{3011}]/u', $name, $mm)) {
        return [];
    }
    return array_values(array_filter(array_map('trim', $mm[1]), 'pn_paren_is_latin'));
}

/** 英文名前面的頭銜(比對前拿掉;不分辨是誰) */
const PN_LATIN_TITLES = '(?:Dr|Rev|Revd|Prof|Fr|Sir|Dame|Bishop|Pastor|Rabbi|Sr|Br)';
/**
 * 稱謂(小布 12/7 第四次審查):Mr./Mrs./Ms./Miss **分得出是誰**(夫妻、父女),不可以直接刪掉 →
 * 抽出來記成標記,pn_latin_same_person() 再比。不分大小寫、點可有可無。開頭的 Sr. 是 Sister,照舊算頭銜。
 */
const PN_LATIN_HONORIFIC = '(Mrs|Ms|Miss|Mr)';
/**
 * 輩分(同上):Jr./Sr./II/III/IV… 分得出父子 → 抽出來記成標記。不分大小寫、點可有可無,
 * 前面可以是空白或逗號(「King, Jr.」)。單一字母 I／V／X 不算(會跟名字縮寫、Malcolm X 撞)。
 */
const PN_LATIN_GENERATION = '(Jr|Sr|II|III|IV|VI|VII|VIII|IX)';

/**
 * 比對前把英文名洗乾淨(小布 12/7 第三、四次審查):
 *   開頭的「edited by」「translated by」、頭銜(Dr. Rev. Prof. Fr. Sir…)→ 刪掉;
 *   開頭的稱謂(Mr. Mrs. Ms. Miss)→ 拿掉並記進 $marks['hon'](小寫、不帶點);
 *   結尾的「, editor」「ed.」「eds.」「trans.」「et al.」→ 刪掉;
 *   結尾的輩分(Jr./Sr./II/III/IV…,有沒有逗號都一樣)→ 拿掉並記進 $marks['gen']。
 * $marks 只補空的欄位(同一個名字洗兩次,第一次記到的不會被蓋掉)。
 * 洗完還有 and／with／&／et al. → 是好幾個人黏在一起,回 null(呼叫端當成「不是同一人」)。
 */
function pn_latin_name_clean(string $nm, ?array &$marks = null): ?string
{
    $marks ??= [];
    $marks += ['gen' => null, 'hon' => null];
    $t = trim((string) preg_replace('/[\s\x{3000}]+/u', ' ', $nm));
    for ($k = 0; $k < 6; $k++) {
        $prev = $t;
        $t = (string) preg_replace('/^(?:(?:edited|translated|compiled|revised|introduced)\s+by|eds?\.?\s+by|trans\.?\s+by)\s+/iu', '', $t);
        if (preg_match('/^' . PN_LATIN_HONORIFIC . '\.?\s+/iu', $t, $mh)) {
            $marks['hon'] ??= strtolower($mh[1]);
            $t = substr($t, strlen($mh[0]));
        }
        $t = (string) preg_replace('/^' . PN_LATIN_TITLES . '\.?\s+/iu', '', $t);
        $t = (string) preg_replace('/[\s,]*\bet\.?\s*al\.?$/iu', '', $t);
        $t = (string) preg_replace('/[\s,;]*\(?\b(?:editors?|eds?\.|edited|trans\.|translators?|translated|compilers?|comp\.)\)?\.?$/iu', '', $t);
        if (preg_match('/[\s,]+' . PN_LATIN_GENERATION . '\.?$/iu', $t, $mg)) {
            $marks['gen'] ??= strtolower($mg[1]);
            $t = substr($t, 0, -strlen($mg[0]));
        }
        $t = trim($t, " \t,;");
        if ($t === $prev) break;
    }
    if ($t === '' || preg_match('/\s(?:and|with)\s|[&\x{FF06}]|\bet\.?\s*al\b/iu', $t)) return null;
    return $t;
}

/**
 * 一個英文名 → 小寫字的陣列(名…姓);黏著好幾個人、洗不乾淨回 []。
 * 「Peterson, Eugene」先轉成「Eugene Peterson」;「, Jr.」「, III」這類尾巴拿掉;
 * 點與空白都是字的分界,連字號留在字裡(「Smith-Jones」是一個姓)。
 */
function pn_latin_name_tokens(string $nm): array
{
    return pn_latin_name_parse($nm)['tok'];
}

/**
 * 同 pn_latin_name_tokens(),另外帶回洗名字時抽出來的標記:
 *   ['tok' => [...], 'gen' => 輩分(jr／sr／ii／iii…)或 null, 'hon' => 稱謂(mr／mrs／ms／miss)或 null]
 */
function pn_latin_name_parse(string $nm): array
{
    $marks = ['gen' => null, 'hon' => null];
    $nm = pn_latin_name_clean($nm, $marks);
    if ($nm === null) return ['tok' => []] + $marks;
    $parts = array_map('trim', explode(',', $nm));
    while (count($parts) > 1 && preg_match(PN_COMMA_SUFFIX, end($parts))) {
        $p = array_pop($parts);
        if (preg_match('/^' . PN_LATIN_GENERATION . '\.?$/iu', $p, $mg)) $marks['gen'] ??= strtolower($mg[1]);
    }
    if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') $nm = $parts[1] . ' ' . $parts[0];   // 姓, 名
    else $nm = implode(' ', $parts);
    $nm = (string) pn_latin_name_clean($nm, $marks);   // 轉完順序後頭銜可能跑到前面(「Smith, Dr. John」「Smith, Mrs. John」)
    $tok = [];
    foreach (preg_split('/[\s\x{3000}.\x{FF0E}]+/u', $nm, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        $w = mb_strtolower((string) preg_replace('/[^\pL\-]+/u', '', $w), 'UTF-8');
        $w = trim($w, '-');
        if ($w !== '') $tok[] = $w;
    }
    return ['tok' => $tok] + $marks;
}

/**
 * 輩分／稱謂標記衝突 → 一定不是同一人(小布 12/7 第四次審查):
 *   - 兩邊都有輩分而且不一樣(King Jr. vs King Sr.、Smith II vs III、Henry IV vs III);一邊有一邊沒有 → 不看
 *   - 只有一邊是 Mrs.(Mrs. Howard Taylor vs Howard Taylor:前者是太太)
 *   - Mr. 對上 Mrs.／Ms.／Miss(Mr. Smith vs Ms. Smith)
 */
function pn_latin_marks_conflict(array $pa, array $pb): bool
{
    if ($pa['gen'] !== null && $pb['gen'] !== null && $pa['gen'] !== $pb['gen']) return true;
    $ha = $pa['hon']; $hb = $pb['hon'];
    if (($ha === 'mrs') !== ($hb === 'mrs')) return true;
    $female = ['mrs' => 1, 'ms' => 1, 'miss' => 1];
    if (($ha === 'mr' && isset($female[$hb ?? ''])) || ($hb === 'mr' && isset($female[$ha ?? '']))) return true;
    return false;
}

/**
 * 兩個英文名是不是同一人(小布 12/7 第二、三次審查:逐字比,不用子序列)。
 *   - 先洗掉頭銜、角色字、et al.、Jr./III(pn_latin_name_clean);洗完還黏著 and／with／& → 不是同一人
 *   - 姓(最後一個字)要完全一樣:John Smith ≠ John Smithson、Mary Smith ≠ Mary Smith-Jones、Chen Ming ≠ Chen Mingyang
 *   - 名(第一個字)一樣,或一方是縮寫且首字母一樣
 *   - 中間名:同一個位置兩邊都是完整的字而且不一樣 → 不是同一人(John Henry Smith ≠ John Paul Smith);
 *     有一方是縮寫、或一方沒有中間名 → 不看
 *   - 只有一方整串連寫沒有空白(「EugenePeterson」)才退回整串字母比:等於另一方「名+姓」或全部字連起來
 *     (「Jo」≠「John Owen」)
 *   - 小布 12/7 第四次審查:輩分、稱謂不丟掉,抽成標記比(pn_latin_marks_conflict);
 *     兩邊洗完都只剩一個字(只有姓:Dr. Smith vs Rev. Smith、Henry IV vs Henry III)→ 認不出是誰,一律不是同一人
 */
function pn_latin_same_person(string $a, string $b): bool
{
    $pa = pn_latin_name_parse($a);
    $pb = pn_latin_name_parse($b);
    $ta = $pa['tok'];
    $tb = $pb['tok'];
    if (!$ta || !$tb) return false;
    if (pn_latin_marks_conflict($pa, $pb)) return false;
    if (count($ta) === 1 && count($tb) === 1) return false;
    if ($ta === $tb) return true;
    if (count($ta) === 1 || count($tb) === 1) {
        [$one, $many] = count($ta) === 1 ? [$ta[0], $tb] : [$tb[0], $ta];
        $one = str_replace('-', '', $one);
        $full = str_replace('-', '', implode('', $many));
        $fl   = str_replace('-', '', $many[0] . end($many));
        return $one === $full || $one === $fl;
    }
    if (end($ta) !== end($tb)) return false;
    $fa = $ta[0]; $fb = $tb[0];
    if ($fa !== $fb) {
        $ia = mb_strlen($fa, 'UTF-8') === 1; $ib = mb_strlen($fb, 'UTF-8') === 1;
        if (!(($ia || $ib) && mb_substr($fa, 0, 1, 'UTF-8') === mb_substr($fb, 0, 1, 'UTF-8'))) return false;
    }
    $ma = array_slice($ta, 1, -1);
    $mb = array_slice($tb, 1, -1);
    for ($i = 0; $i < min(count($ma), count($mb)); $i++) {
        if (mb_strlen($ma[$i], 'UTF-8') > 1 && mb_strlen($mb[$i], 'UTF-8') > 1 && $ma[$i] !== $mb[$i]) return false;
    }
    return true;
}

/**
 * 兩個第一作者去括號後比對鍵一樣,但**兩邊括號裡都有英文名、而且不是同一個人** → 不可自動合併。
 * 小布 12/7:「約翰 (John Piper)」與「約翰 (John Stott)」去掉括號都是「約翰」。
 * 只有一邊有英文名(「戈登．費依」vs「戈登．費依 (Gordon D.Fee)」)→ 不算衝突,照常合併。
 * 同一人的判斷見 pn_latin_same_person()(「Eugene H. Peterson」vs「EugenePeterson」,books_dev wdbook↔pctpress
 * 實例,要算同一人)。括號裡好幾個人(「John Smith & Mary Jones」)→ 人數一樣、依序每一對都是同一人才不算衝突。
 */
function pn_fuzzy_paren_conflict(?string $a, ?string $b): bool
{
    $pa = pn_fuzzy_paren_latin($a);
    $pb = pn_fuzzy_paren_latin($b);
    if (!$pa || !$pb) return false;
    // 兩邊括號內容只差大小寫、空白、標點 → 同一串,不算衝突(就算裡面黏著 and 也是同一串)
    $flat = fn(array $p) => mb_strtolower((string) preg_replace('/[^\pL]+/u', '', implode('', $p)), 'UTF-8');
    if ($flat($pa) === $flat($pb)) return false;
    $na = pn_paren_names(implode(' & ', $pa)) ?? $pa;
    $nb = pn_paren_names(implode(' & ', $pb)) ?? $pb;
    if (count($na) !== count($nb)) return true;
    foreach ($na as $i => $x) {
        if (!pn_latin_same_person($x, $nb[$i])) return true;
    }
    return false;
}

/**
 * 一段字用 $splitRe 再切開後,有沒有哪一小段**整段**就是常見機構簡稱(PN_ORG_SHORT,不看空白)。
 * 頓號那條用 & 切、& 那條用頓號切 —— 兩種分隔符混用時,機構簡稱不會躲在另一種分隔符後面。
 */
function pn_has_org_short_piece(string $seg, string $splitRe): bool
{
    foreach (preg_split($splitRe, $seg) ?: [$seg] as $piece) {
        if (in_array((string) preg_replace('/[\s\x{3000}]+/u', '', $piece), PN_ORG_SHORT, true)) return true;
    }
    return false;
}

/** & 兩邊緊貼英文字、而且有一邊不超過兩個字母 → 縮寫(T&T、B&H、AT&T、Y&F),不是分隔符 */
function pn_is_abbrev_amp(array $chars, int $i): bool
{
    $l = 0; for ($k = $i - 1; $k >= 0 && preg_match('/^[A-Za-z]$/', $chars[$k]); $k--) $l++;
    $r = 0; for ($k = $i + 1; $k < count($chars) && preg_match('/^[A-Za-z]$/', $chars[$k]); $k++) $r++;
    return $l > 0 && $r > 0 && ($l <= 2 || $r <= 2);
}

/**
 * 在括號外的 & ／＆ ／半形逗號切人 —— **只有每一段都像一個完整人名時才切**,否則回 [$s] 原樣。
 * 檢查項目見上方說明;任何一項不過就整段不切。
 */
function pn_split_amp_comma(string $s, ?string &$groupRole = null): array
{
    $groupRole = null;
    if (!preg_match('/[&,\x{FF06}]/u', $s)) return [$s];

    // 1. 括號外切開(括號裡的不切:「(Lin, Chi-Ping)」「(John & Carol Arnott)」)
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $parts = []; $seps = []; $buf = ''; $depth = 0;
    foreach ($chars as $i => $ch) {
        if (isset(PN_OPEN[$ch]))  { $depth++;                    $buf .= $ch; continue; }
        if (isset(PN_CLOSE[$ch])) { $depth = max(0, $depth - 1); $buf .= $ch; continue; }
        if ($depth === 0 && ($ch === '&' || $ch === "\u{FF06}" || $ch === ',')
            && !($ch === '&' && pn_is_abbrev_amp($chars, $i))) {
            $parts[] = $buf; $seps[] = $ch; $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $parts[] = $buf;
    if ($depth !== 0 || count($parts) < 2) return [$s];
    if (preg_match(PN_ORG_WORDS, $s)) return [$s];
    // 夫妻檔寫在一起(「麥海士＆邦妮夫婦（Mahesh & Bonnie Chavda）」)→ 不切
    if (preg_match('/夫婦|夫妻|伉儷/u', $s)) return [$s];
    // 括號裡的英文是夫妻同姓寫法(「羅以斯 & 瑪莉迪亞士（Royce & Marie Dias）」)→ 外面那串也是同一對,不切
    if (preg_match('/[(\x{FF08}][\s\x{3000}]*\pL+[\s\x{3000}]*[&\x{FF06}][\s\x{3000}]*\pL+[\s\x{3000}]+\pL+[\s\x{3000}]*[)\x{FF09}]/u', $s)) return [$s];

    // 2. 學位／會銜黏回前一段(「Martin G. Abegg, Jr.」);「and others」「et al.」丟掉;
    //    英文串列最後一個人前面的「and」「with」去掉(「W. D. Davies, and Dale C. Allison」)
    $segs = []; $dropped = false; $groupTail = null;
    foreach ($parts as $k => $p) {
        $t = (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $p);
        if ($k > 0 && $segs && $seps[$k - 1] === ',' && preg_match(PN_COMMA_SUFFIX, pn_outside_parens($t))) {
            $segs[count($segs) - 1] .= ',' . $p;
            continue;
        }
        if ($t === '') continue;
        if (preg_match(PN_LATIN_FILLER, $t)) { $dropped = true; continue; }
        $t = (string) preg_replace('/^(?:and|with)\s+(?=\pL)/iu', '', $t);
        // 最後一個人後面的「(Editors)」「(general eds.)」「(trans.)」是角色,不是這個人名字的一部分
        //    → 角色給**每一個人**(小布 12/7 擋項 1):(Editors) → 主編、(trans.) → 譯,第 4 步再接回每一段後面
        if (preg_match('/[\s\x{3000}]*[(\x{FF08}](?:general\s+)?(eds?\.?|editors?|edited|trans\.?|translators?)[)\x{FF09}]$/iu', $t, $mr)) {
            $t = substr($t, 0, -strlen($mr[0]));
            $groupTail = preg_match('/^trans/i', $mr[1]) ? 'translator' : 'editor';
            $dropped = true;
        }
        $t = (string) preg_replace('/\s+et\.?\s*al\.?$/iu', '', $t, -1, $n);
        if ($n) $dropped = true;
        $segs[] = trim($t);
    }
    if (!$segs || (count($segs) === 1 && !$dropped)) return [$s];

    // 2b. 最後一段結尾的括號若是英文名(原文名對照),要**剛好配得上每一個人**才切(小布 12/7 擋項 2):
    //     「古倫神父&吳信如合著 (Anselm Grün)」「甲&乙 (Smith, John)」配不上 → 整串不切、交人工,
    //     不可以把整個括號黏在最後一個人身上。括號只是角色(「（編著）」)不算。
    //     開頭的國籍／朝代標籤「(美)」「〔英〕」不算括號(小布 12/7:被它擋掉,人數檢查整個跳過)
    $pairable = false;
    [$lastTag, $lastRest] = pn_lead_tag($segs[count($segs) - 1]);
    $lastP = pn_trailing_paren($lastRest);
    $othersParen = false;
    for ($i = 0; $i < count($segs) - 1; $i++) {
        if (preg_match('/[(\x{FF08}\[\x{FF3B}\x{3010}]/u', pn_lead_tag($segs[$i])[1])) $othersParen = true;
    }
    if (count($segs) >= 2 && $lastP !== null && !$othersParen && $lastP[5] === '' && pn_paren_is_role($lastP[3])) {
        // 括號只是角色(「甲&乙 (譯)」)→ 角色給每一個人,跟 (Editors) 同一條路
        $segs[count($segs) - 1] = $lastTag . rtrim($lastP[0]);
        $rt = (string) preg_replace('/[\s\x{3000}]+/u', '', $lastP[3]);
        $groupTail = pn_label_roles($rt)[0] ?? pn_note_role($rt);
    } elseif (count($segs) >= 2 && $lastP !== null && !$othersParen && pn_paren_is_latin($lastP[3])) {
        $pn = pn_paren_names($lastP[3]);
        if ($pn === null || count($pn) !== count($segs)) return [$s];
        // 審查 a:括號裡 N 個英文全名、姓都不一樣 → 是 N 個不同的人,夫妻同姓與姓氏檢查都不用再擋
        $pairable = count(array_unique(array_map('pn_latin_surname', $pn))) === count($pn);
    }

    // 3. 每一段都要像一個人名
    $han = false; $latin = false; $bare = [];
    foreach ($segs as $i => $seg) {
        $b = pn_outside_parens(pn_lead_tag($seg)[1]);
        // 開頭的角色標籤(「文:馬克白」)不算進名字
        if (($m = pn_match_role_label($b)) !== null && pn_label_roles($m[1]) !== null) $b = trim($m[2]);
        $bare[$i] = $b;
        // 句末標點、冒號、書名號、數字 → 是一段文字,不是人名
        if (preg_match('/[\x{3002}\x{FF01}\x{FF1F}!?:\x{FF1A}\x{300A}\x{300B}\x{25CE}\d]/u', $b)) return [$s];
        if (preg_match('/[\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $b)) {
            $len = mb_strlen((string) preg_replace('/[\s\x{3000}]+/u', '', $b), 'UTF-8');
            if ($len < PN_MIN_LEN || $len > 15) return [$s];
            // 審查 b:沒有間隔點的中文段要以常見姓氏開頭(擋只有名字的「桑蒂&傑夫」、機構簡稱「天恩&橄欖」)
            if (!$pairable && !preg_match('/' . PN_NAME_DOT . '/u', $b) && !pn_starts_with_surname($b)) return [$s];
            $han = true;
        } elseif (preg_match('/\pL/u', $b)) {
            // 英文:每一段至少兩個字(擋「Smith, John」「David & Claudia Arp」)
            $tok = array_filter(preg_split('/[\s\x{3000}.\x{FF0E}\x{00B7}\x{2027},]+/u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                                fn($w) => (bool) preg_match('/\pL/u', $w));
            if (count($tok) < 2 || mb_strlen($b, 'UTF-8') > 40) return [$s];
            // 段中還有 and／with → 還黏著別人;「revised by」「edited by」→ 是一句說明。切了都不乾淨
            if (preg_match('/\s(?:and|with)\s|\b(?:by|revised|edited|translated|foreword|introduction|illustrated)\b/iu', $b)) return [$s];
            // 結尾是沒有點的單一字母 → 縮寫被逗號切斷(「John R, W. Stott」)
            if (preg_match('/(?:^|\s)\pL$/u', $b)) return [$s];
            $latin = true;
        } else {
            return [$s];
        }
    }
    // 中英混在同一串:常是同一人的中英對照(「巴杜法尼,Martin H. Padovani」)
    if ($han && $latin) return [$s];
    // 機構簡稱(小布 12/7「宣道&文藝」「華神&李小華」):任一段**整段**就是常見機構簡稱 → 不切,不論其他段多長
    // 小布 12/7 第四次審查:& 與頓號混用(「王大明&李小華、華神」)→ 每一段再用頓號切開看
    // 小布 ef91e0e 審查:全形逗號／全形分號／半形分號也當分隔符一起切開看(單獨呼叫本函式、沒先過 pn_split_delims 時)
    foreach ($bare as $b) {
        if (pn_has_org_short_piece($b, '/[\x{3001}\x{FF0C}\x{FF1B};]/u')) return [$s];
    }
    // 夫妻同姓:前一段沒有間隔點、後一段有 →「史蒂文&亞里斯.肯瑞克」「貝瑞, 蘿莉‧伯恩」
    $dotted = '/[^\s.\x{FF0E}\x{2027}\x{00B7}\x{30FB}\x{2022}\x{FF65}]' . PN_NAME_DOT . '[^\s.\x{FF0E}\x{2027}\x{00B7}\x{30FB}\x{2022}\x{FF65}]/u';
    if ($han && !$pairable) {
        for ($i = 0; $i + 1 < count($segs); $i++) {
            if (!preg_match($dotted, $bare[$i]) && preg_match($dotted, $bare[$i + 1])) return [$s];
        }
    }

    // 4. 角色跟著整串走:開頭的角色標籤每個人都要有;結尾的角色字由 pn_share_tail_role() 統一處理
    if (($m = pn_match_role_label($segs[0])) !== null && pn_label_roles($m[1]) !== null) {
        for ($i = 1; $i < count($segs); $i++) {
            // 這一段自己已經有「某某:」「某某/」(就算不是認得的角色詞,如「繪者/孟特洛」)→ 不加
            if (pn_match_role_label($segs[$i]) === null) $segs[$i] = trim($m[1]) . ':' . $segs[$i];
        }
    }
    // (Editors)／(trans.)／(譯) 這類整串的角色:不接字串(接上去會讓長英文名超過 25 字被判 long_text),
    // 改用角色提示交給 pn_segments() → pn_split_names(),每一個人都拿到
    $groupRole = $groupTail;
    return $segs;
}

/**
 * 切段管線(decode → 複合標籤 → 分隔符 → 角色詞邊界 → & 與半形逗號 → 後置署名),**不做正規化**。
 * normalize_person_name() 用它判斷「這一列其實是好幾個人」,
 * pn_split_names() 用它取得要逐段處理的片段 —— 兩邊同一條,不會分家。
 */
function pn_segments(?string $raw, ?callable $warn = null): array
{
    $raw = trim(decode_person_entities($raw));
    if ($raw === '') return ['segs' => [], 'roles' => null, 'hints' => []];

    $roles = null;
    if (($lead = pn_strip_leading_role_label($raw)) !== null) {
        $roles = $lead['roles'];
        $raw   = $lead['rest'];
    }
    $segs = []; $hints = [];   // $hints[$i] = 第 $i 段的角色提示(整串的「(Editors)」「(譯)」),沒有就 null
    foreach (pn_split_delims($raw, $warn) as $p) {
        foreach (pn_split_role_boundaries($p) as $q) {
            foreach (pn_split_amp_comma($q, $gRole) as $q2) {
                foreach (pn_split_suffix_credits($q2) as $r) {
                    $r = pn_trim_segment(trim($r));
                    if ($r !== '') { $segs[] = $r; $hints[] = $gRole; }
                }
            }
        }
    }
    // 下面兩步都是一段換一段(段數不變),$hints 的位置照舊對得上
    $segs = pn_pair_paren_names($segs);
    if ($roles === null) $segs = pn_share_tail_role($segs);
    return ['segs' => $segs, 'roles' => $roles, 'hints' => $hints];
}

/**
 * 結尾的角色字給每一個人(小布 12/7 擋項 1)。
 *
 * 「邱林川&阮耀啟 主編」切開後只有阮耀啟剝到「主編」,邱林川的角色是 null ——
 * 呼叫端(fix_person_names／import)會把 null 補成欄位角色 author,邱林川就變成作者。
 * ★ 只在**最後一段帶角色、前面每一段都乾淨沒有角色**時才給(「巴刻著 趙中輝譯」前面已有角色 → 不動)。
 *   作法是把最後一段剝掉的字尾原樣接到前面每一段,再交給 normalize 剝 —— 剝出來的名字
 *   必須跟原本一樣、角色必須跟最後一段一樣,否則整批還原(不半套)。
 */
function pn_share_tail_role(array $segs): array
{
    $n = count($segs);
    if ($n < 2) return $segs;
    $last = $segs[$n - 1];
    $nl = normalize_person_name($last);
    if ($nl['hold'] || $nl['role'] === null || $nl['kind'] !== 'tail_note' || $nl['clean'] === ''
        || strncmp($last, $nl['clean'], strlen($nl['clean'])) !== 0) {
        return $segs;
    }
    $tail = substr($last, strlen($nl['clean']));
    if (trim($tail) === '') return $segs;
    $out = $segs;
    for ($i = 0; $i < $n - 1; $i++) {
        $e = normalize_person_name($segs[$i]);
        if ($e['hold'] || $e['role'] !== null || $e['kind'] !== 'clean') return $segs;
        $out[$i] = rtrim($segs[$i]) . $tail;
        $chk = normalize_person_name($out[$i]);
        if ($chk['hold'] || $chk['clean'] !== $e['clean'] || $chk['role'] !== $nl['role']) return $segs;
    }
    return $out;
}

/**
 * 括號裡的原文名依序配回每一個人(2026-12-07,Asana 1221230407641116 第二步)。
 *
 * 「斯托得 & 康納利 （John Stott & Douglas Connelly）」切開後,括號整包黏在最後一個人身上:
 * 「康納利 （John Stott & Douglas Connelly）」—— 康納利多了一個不是他的英文名,斯托得一個都沒有。
 * 「、」切法也一樣(「艾爾雷德、丹尼斯．比利 (Aelred Of Rievaulx，Dennis J. Billy)」)。
 *
 * ★ 只在證明得了的時候配:
 *   - 只有**最後一段**結尾有括號、其他段都沒有括號
 *   - 括號裡切得出**剛好 N 個**英文全名(N = 人數,每個至少兩個字、沒有中文)
 *   數量對不上(「古倫神父&吳信如合著 (Anselm Grün)」)、括號裡是中文或「姓, 名」→ 原樣不動,不猜。
 * ★ 名字後面的字尾註記(「喬依．金史密斯合著」)要移到括號後面:「某某合著 (X)」會被判成兩人黏一列,
 *   「某某 (X)合著」才剝得掉 —— 只在 normalize 確定剝得乾淨時才移,其餘照原字串接括號。
 */
function pn_pair_paren_names(array $segs): array
{
    $n = count($segs);
    if ($n < 2) return $segs;
    $open = '[(\x{FF08}\[\x{FF3B}\x{3010}]';
    // 開頭的國籍／朝代標籤「(美)」「〔英〕」先拿掉再看、配完再接回去(小布 12/7)
    $tags = []; $rest = [];
    foreach ($segs as $i => $seg) [$tags[$i], $rest[$i]] = pn_lead_tag($seg);
    for ($i = 0; $i < $n - 1; $i++) {
        if (preg_match('/' . $open . '/u', $rest[$i])) return $segs;
    }
    // 括號認 ( （ [ ［ 【(小布 12/7 審查 c);括號後可以跟字尾註記「合著」
    if (($tp = pn_trailing_paren($rest[$n - 1])) === null) return $segs;
    [$lastBare, $gap, $po, $inner, $pc, $groupTail] = $tp;
    // 括號裡切成英文名;學位／會銜黏回前一個(「Dale C. Allison, Jr.」)
    $names = pn_paren_names($inner);
    if ($names === null || count($names) !== $n) return $segs;

    $gap = $gap === '' ? '' : ' ';
    $out = [];
    foreach ($rest as $i => $seg) {
        $bare = $i === $n - 1 ? trim($lastBare) : $seg;
        $tail = '';
        $nn = normalize_person_name($bare);
        if (!$nn['hold'] && $nn['kind'] === 'tail_note' && $nn['clean'] !== ''
            && strncmp($bare, $nn['clean'], strlen($nn['clean'])) === 0) {
            $tail = ltrim(substr($bare, strlen($nn['clean'])));
            $bare = $nn['clean'];
        }
        // 括號後面的「合著」是整串的,每個人都接;自己名字後面又有註記 → 兩個註記不猜怎麼合,整串不動
        if ($groupTail !== '') {
            if ($tail !== '') return $segs;
            $tail = $groupTail;
        }
        $out[] = $tags[$i] . rtrim($bare) . $gap . $po . $names[$i] . $pc . $tail;
    }
    return $out;
}

/**
 * 署名字串 → 人名陣列。**不做截斷**(截斷是呼叫端對照欄寬的事)。
 *
 * 順序是這支的重點,不可調換:
 *   1. decode entity —— entity 結尾的 `;` 是分隔符,先切就來不及了
 *   2. 括號感知切割
 *   3. 逐段 normalize_person_name()
 *
 * @return array<int, array{name:string, credit:string, role:?string, kind:string, hold:string[]}>
 *   name   要寫進 persons.name 的值(hold 時 = 原值)
 *   credit 署名原文(已 decode)
 *   role   角色改寫提示;null = 沒剝到角色詞,沿用呼叫端欄位本身的角色
 *   kind   見 normalize_person_name() 的說明
 *   hold   非空 = 規則不敢動這一段,已退回原值,要列進人工清單
 */
/**
 * 整段原始署名「看起來不是人名清單」：來源欄位抓錯（整段簡介、作者介紹）或被截斷。
 * 2026-11-16 開發庫 --resplit-only 抽查：mezu 的 authors_raw 是整句簡介、elim 的 illustrators_raw 是繪者生平、
 * bappress 的 authors_raw 截在「(… Dennis J」→ 切出「社會羣體道德和靈性反省」「毅然決然辭去教職」「Dennis J」三個假人。
 * 判準只用「人名清單不會有」的形狀，避免誤擋真的多人署名：
 *   - 含句號「。」或「¬」（抓取時的換行殘骸）
 *   - 括號不成對（半形或全形，開的比關的多＝被截斷）
 */
function pn_raw_not_names(string $raw): ?string
{
    // 小布 11/16：短的署名結尾帶一個句號（「王小明 著。」）是抓取時把句尾帶進來，不算簡介 → 先去掉結尾的「。」再看。
    // 只限 30 字以內：mezu 那段簡介只有結尾一個「。」，長句不能放過（開發庫實例 #38332）
    if (mb_strlen($raw) <= 30) $raw = preg_replace('/\x{3002}+\s*$/u', '', $raw);
    if (mb_strpos($raw, '。') !== false) return '含句號「。」，像一段簡介';
    if (mb_strpos($raw, '¬') !== false) return '含「¬」，像抓取時的換行殘骸';
    $open  = substr_count($raw, '(') + mb_substr_count($raw, '（');
    $close = substr_count($raw, ')') + mb_substr_count($raw, '）');
    if ($open > $close) return '括號沒有關起來，像被截斷';
    return null;
}

function pn_split_names(?string $raw, ?callable $warn = null): array
{
    // modify by Claude 2026.11.16 -- Asana 1219716935005910：整段不是人名清單就一個人都不建
    // 小布 11/16：先 decode 再判斷（來源把「。」括號存成 &#12290;／&#40; 時才看得到）；只拿來判斷，後面照舊傳原 $raw
    if ($raw !== null && ($why = pn_raw_not_names(decode_person_entities($raw))) !== null) {
        if ($warn) $warn("整段不建人（{$why}）：" . mb_substr($raw, 0, 40));
        return [];
    }
    // ★ 複合角色標籤要在切割之前剝(「文、圖:王小明」的「、」是連接號不是分隔符),
    //   decode 也要在切割之前(entity 結尾的 `;` 就是分隔符)—— 順序在 pn_segments() 裡。
    ['segs' => $segs, 'roles' => $leadRoles, 'hints' => $hints] = pn_segments($raw, $warn);

    $out = [];
    // 小霏 12/20 定（PR #63 dry-run 後）：「原文作者：」後面有幾個原文名，就要跟**緊接在前面、連續的作者段**一樣多才照順序一對一併；
    //   數量不同就整段不併：中文名照建、原文名那幾段跳過（#41935、#42046 原本全併到最後一位作者身上）。
    //   前面沒有作者（或前面是譯者等其他角色）→ 照舊單獨成列（作者）。
    $authRun = [];   // 緊接在前面、連續的作者段：每段一個 [段號, 它在 $out 裡的列號們]
    $skipTo = -1;
    foreach ($segs as $i => $p) {
        if ($i <= $skipTo) continue;
        if (($orig = pn_orig_author_seg($p)) !== null) {
            $origs = [$orig];
            $j = $i;
            $run = ($authRun && end($authRun)[0] === $i - 1) ? $authRun : [];
            // 小雙 12/20 擋項二 2：頓號／全形逗號／分號先被 pn_split_delims 切開，「原文作者：」不會複製到後段
            //   （「…原文作者： Mark Virkler、Charity Kayemb」的第二位變成沒標籤的拉丁名段）→ 前面有作者時，緊接的純拉丁名段也算原文名
            while (isset($segs[$j + 1])) {
                if (($o2 = pn_orig_author_seg($segs[$j + 1])) !== null) { $origs[] = $o2; $j++; continue; }
                if ($run && pn_is_latin_name_seg($segs[$j + 1])) { $origs[] = trim($segs[$j + 1]); $j++; continue; }
                break;
            }
            if ($run) {
                $skipTo = $j;
                if (count($run) === count($origs)) {
                    foreach ($run as $t => $seg) {
                        foreach ($seg[1] as $k) {
                            // 小雙 12/20 擋項二 1：併入前照 normalize 的守衛檢查（書目尾巴、結構符號、括號、長度），不過就不併、只留中文名
                            $merged = pn_merge_orig_name($out[$k]['name'], $origs[$t]);
                            if ($merged !== null) {
                                $out[$k]['name'] = $merged;
                            } elseif ($warn) {
                                $warn('原文名不併（' . $origs[$t] . '）：' . $out[$k]['name']);
                            }
                        }
                    }
                } elseif ($warn) {
                    $warn('原文名 ' . count($origs) . ' 位、前面作者 ' . count($run) . ' 位，對不起來，原文名不併也不建：' . implode('、', $origs));
                }
                $authRun = [];
                continue;
            }
        }
        $credit0 = $p;
        // 小霏 12/20：名字後面的「(文)」「(圖)」是角色標記，不是名字的一部分（#46259「林翠君(圖)」被建成作者、又跟繪者那列重複）
        $mark = null;
        if (preg_match('/^(.*\S)[ \t\x{3000}]*[(\x{FF08}][ \t\x{3000}]*(文|圖)[ \t\x{3000}]*[)\x{FF09}]$/u', $p, $mm)) {
            $p = $mm[1];
            $mark = PN_MARK_ROLES[$mm[2]];
        }
        $n = normalize_person_name($p);
        // 整段就是角色詞(「文、圖:王小明」切開後自成一列的那個「文」)→ 不是人,不建列
        if ($n['kind'] === 'role_word' || $n['kind'] === 'filler') continue;
        // hold = 規則不敢動 → 照原值走,**絕不半套**
        $name = $n['hold'] ? $p : $n['clean'];
        if ($name === '') continue;
        // 小霏 12/20：來源轉碼錯誤（#81512「文：酗硉寣A」= Big5 轉錯）→ 不建這個假人，列進人工清單
        if (!$n['hold'] && pn_looks_mojibake($name)) {
            $n['hold'] = ['疑似轉碼錯誤（中文後面黏一個大寫英文字母）'];
            $name = $p;
        }
        // 小雙 12/20：hold 了就整段照原值（含「(文)」），角色不給、credit 也是原字串 —— 絕不半套
        if ($n['hold']) {
            $name = $credit0;
            $mark = null;
        }
        $label = (!$n['hold'] && $n['kind'] === 'role_prefix') ? pn_match_role_label($p) : null;
        // 小布 12/18 審查 PR #63 擋項 2:段落自己的標籤是一詞兩角色(「作繪者：李四」)→ 每個角色一列,
        //   同開頭複合標籤($leadRoles)那條路;strip_person_role_prefix() 只回得出第一個角色
        $segRoles = null;
        if ($label !== null && ($lr = pn_label_roles($label[1])) !== null && count($lr) > 1) {
            $segRoles = array_values(array_unique($lr));
        }
        // 複合角色標籤:同一個人要掛在每一個角色上(「文、圖:王小明」= 作者兼繪者)。
        // book_persons 的 UNIQUE 是 (book_id, person_id, role),多一列正是要的結果。
        $roles = $n['hold'] ? [null] : ($mark !== null ? [$mark] : ($leadRoles ?? $segRoles ?? [$n['role'] ?? $hints[$i] ?? null]));
        $rows = [];
        foreach ($roles as $role) {
            $rows[] = count($out);
            $out[] = [
                'name'   => $name,
                // 小霏 12/20：credit 只放中文署名，英文原文名的括號拿掉（原文名已經在人名欄的括號裡，兩邊都放會重複）
                'credit' => $n['hold'] ? $credit0 : pn_credit_drop_latin($credit0),
                'role'   => $role,
                'kind'   => $n['kind'],
                'hold'   => $n['hold'],
            ];
        }
        $isAuthor = !$n['hold'] && !array_diff($roles, [null, 'author']);
        if ($isAuthor) {
            if ($authRun && end($authRun)[0] === $i - 1) $authRun[] = [$i, $rows];
            else $authRun = [[$i, $rows]];
        } else {
            $authRun = [];
        }
    }
    return $out;
}

/** 沒有角色標籤、整段是拉丁字母人名（「Charity Kayemb」「James W. Goll」）；有中日韓字、冒號、斜線、數字的都不算 */
function pn_is_latin_name_seg(string $seg): bool
{
    $s = trim($seg, " \t\u{3000}");
    return $s !== '' && pn_match_role_label($s) === null
        && (bool) preg_match("/^[A-Za-z][A-Za-z .'\-\x{2027}\x{00B7}\x{FF0E}]*$/u", $s);
}

/**
 * 原文名併進中文名的括號裡（小雙 12/20 擋項二 1）。不合格回 null（不併，中文名照舊）：
 * - 原文名先剪掉黏著的書目尾巴（「James W. Goll出版社： 校園書房出版社」→「James W. Goll」）
 * - 原文名裡有冒號、斜線、反斜線、括號，或結尾是標點 → 不併
 * - 中文名已經有英文原文名括號（「王小明（John Wang）」）→ 不再加一次
 * - 原文名或中文名其實是兩個人（有「&」「＆」「and」，例 #46292「賽斯 & 蘿倫達爾」）→ 不併
 * - 原文名自己要能通過 normalize_person_name()（不 hold、也不會被改寫）。
 *   長度只看原文名本身：中文名＋括號原文名本來就會超過 25 字（#41935「崔洛逖．尉克勒．卡耶姆（Charity Virkler Kayemb）」小霏 12/20 確認要併）
 */
function pn_merge_orig_name(string $name, string $orig): ?string
{
    $orig = trim($orig, " \t\u{3000}");
    if (($cut = pn_cut_biblio_tail($orig)) !== null) $orig = $cut[0];
    if ($orig === '' || preg_match('/[:\x{FF1A}\/\x{FF0F}\\\\()\x{FF08}\x{FF09}]/u', $orig)
        || preg_match('/[\x{3002}\x{FF01}\x{FF1F}\x{FF1B};,\x{FF0C}\x{3001}.]$/u', $orig)) {
        return null;
    }
    if (preg_match_all('/[(\x{FF08}]([^()\x{FF08}\x{FF09}]*)[)\x{FF09}]/u', $name, $ps)) {
        foreach ($ps[1] as $inner) if (pn_paren_is_latin($inner)) return null;
    }
    if (preg_match('/[&\x{FF06}]|\band\b/iu', $orig . ' ' . $name)) return null;
    $n = normalize_person_name($orig);
    if ($n['hold'] || $n['clean'] !== $orig) return null;
    return $name . "\u{FF08}" . $orig . "\u{FF09}";
}

/** 名字後面的角色標記「(文)」「(圖)」（小霏 12/20） */
const PN_MARK_ROLES = ['文' => 'author', '圖' => 'illustrator'];

/** 「原文作者：X」這一段（被 hold 了也認得出來）→ 回原文名 X；不是就回 null */
function pn_orig_author_seg(string $seg): ?string
{
    $m = pn_match_role_label($seg);
    if ($m === null || trim($m[1]) !== '原文作者') return null;
    $nm = trim($m[2], " \t\u{3000}");
    return $nm === '' ? null : $nm;
}

/** credit 只留中文署名：拿掉英文原文名的括號（「桑蒂．菲德翰（Shaunti Feldhahn）」→「桑蒂．菲德翰」；角色括號「(譯)」不動） */
function pn_credit_drop_latin(string $credit): string
{
    $out = preg_replace_callback('/[ \t\x{3000}]*[(\x{FF08}]([^()\x{FF08}\x{FF09}]*)[)\x{FF09}]/u',
        fn ($m) => pn_paren_is_latin($m[1]) ? '' : $m[0], $credit);
    $out = trim((string) $out, " \t\u{3000}");
    return $out === '' ? $credit : $out;
}

/**
 * 疑似來源轉碼錯誤：兩個以上中文字後面直接黏一個大寫英文字母就結束（Big5 轉錯常見，例「酗硉寣A」）。
 * 只有一個中文字的（「阿Q」「老K」「小V」）是真的筆名，不算（小雙 12/20；正式庫副本 36,550 人兩種規則都是 5 筆、同一批）。
 */
function pn_looks_mojibake(string $name): bool
{
    return (bool) preg_match('/[\x{3400}-\x{9FFF}]{2,}[A-Z]$/u', $name);
}

/**
 * 把 pn_split_names() 切出來的一個人放進這本書的 $want（key 是 "name\trole"）。
 * explicit＝「原文有標角色」，給 pn_drop_unlabeled_dupes() 判斷用（小雙 12/20 PR #63 v3 擋項一）：
 *   - 這一段自己有角色標籤（「主編：」「(圖)」），或這個欄位本身就是分好角色的（譯者／繪者／主編欄）→ 有標
 *   - 同一人同角色在前面的來源已經標過 → 一直算有標：後面來源沒標，不能把它洗回沒標（#42157 溫德作者列就是這樣被當成重複拿掉）
 *
 * @param array{name:string, role:?string, credit:string, hold:array} $a
 */
function pn_want_add(array $want, array $a, string $fieldRole, bool $fieldLabeled): array
{
    $r = $a['role'] ?? $fieldRole;
    $k = $a['name'] . "\t" . $r;
    $want[$k] = ['name' => $a['name'], 'role' => $r,
                 'credit' => $a['credit'], 'hold' => (bool) $a['hold'],
                 'explicit' => $a['role'] !== null || $fieldLabeled || !empty($want[$k]['explicit'])];
    return $want;
}

/**
 * 同一本書、同一個人在不同來源寫法不一樣、角色也不一樣（小霏 12/20 #69254：logos「貝內爾」當作者、
 * tiendao「主編：貝內爾（David Benner）」當主編）→ 只留原文有標角色的那一列。
 * 只在「名字不一樣、去掉英文原文名括號後一樣」時才拿掉：名字完全相同的兩個角色是真的兼兩職（「Emily Rand 繪者：Emily Rand」），不動。
 *
 * @param array<string, array{name:string, role:?string, explicit?:bool, hold?:bool}> $want  key 是 "name\trole"
 * @return array<string, array>
 */
function pn_drop_unlabeled_dupes(array $want): array
{
    $byBase = [];
    foreach ($want as $k => $w) {
        if (!empty($w['hold'])) continue;
        $byBase[pn_credit_drop_latin($w['name'])][] = $k;
    }
    foreach ($byBase as $keys) {
        if (count($keys) < 2) continue;
        // 這個人「原文有標」的角色；沒標的那列角色不在裡面、名字又是另一種寫法，才拿掉
        $labeled = [];
        foreach ($keys as $e) if (!empty($want[$e]['explicit'])) $labeled[$want[$e]['role']][] = $want[$e]['name'];
        if (!$labeled) continue;
        foreach ($keys as $k) {
            if (!empty($want[$k]['explicit']) || isset($labeled[$want[$k]['role']])) continue;
            $otherName = false;
            foreach ($labeled as $names) foreach ($names as $nm) if ($nm !== $want[$k]['name']) $otherName = true;
            if ($otherName) unset($want[$k]);
        }
    }
    return $want;
}

/**
 * 把作者 $drop 併進 $keep 的轉址 SQL（兩句，各一行），接在 DELETE FROM persons 後面跑。表在 2027-01-02_person_redirects.sql。
 * 1. 記 $drop → $keep：$drop 真的不在、$keep 還在、而且 $drop 還沒有轉址才寫。
 *    同一個人可能出現在兩對裡，書跟著第一對走，第二對不可以把轉址蓋掉。
 * 2. 上一句成立時，把之前指向 $drop 的改指 $keep（不留轉址鏈）。
 * 只用在「一位併進一位」；拆成兩位以上、或不是人名直接刪的不寫。還原某次合併時，那筆轉址要一起刪。
 */
function pn_redirect_sql(int $drop, int $keep): string
{
    if ($drop <= 0 || $keep <= 0 || $drop === $keep) {
        throw new InvalidArgumentException("作者轉址編號不對：{$drop} → {$keep}");
    }
    return "INSERT INTO person_redirects (old_person_id, new_person_id, reason)"
         . " SELECT {$drop}, k.person_id, 'merge' FROM persons k WHERE k.person_id = {$keep}"
         . " AND NOT EXISTS (SELECT 1 FROM persons d WHERE d.person_id = {$drop})"
         . " AND NOT EXISTS (SELECT 1 FROM person_redirects x WHERE x.old_person_id = {$drop});\n"
         . "UPDATE person_redirects r JOIN person_redirects x ON x.old_person_id = {$drop} AND x.new_person_id = {$keep}"
         . " SET r.new_person_id = {$keep} WHERE r.new_person_id = {$drop};\n";
}
