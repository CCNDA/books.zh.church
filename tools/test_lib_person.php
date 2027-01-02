<?php
declare(strict_types=1);
/**
 * lib_person.php 的測試案例 —— **防誤傷是重點**。
 *
 * 跑法(主機或任何有 PHP 8.3 + mbstring 的機器):
 *   php tools/test_lib_person.php
 * 全綠才可以把 import.php 上主機。
 */
require_once __DIR__ . '/lib_person.php';

$fail = 0; $pass = 0;
function ok(bool $cond, string $what, string $got = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "  [FAIL] {$what}" . ($got !== '' ? "  實得:{$got}" : '') . "\n";
}

echo "\n== 0. 整段不是人名清單 → 一個人都不建(2026-11-16 開發庫抽查的三個假人) ==\n";
foreach ([
    '帶着謙卑自省的心靈，藉再思哈巴谷書探索在混亂不安、道德淪亡和前景不明朗的世代，「人」特別作成神的子民，應如何從個人生命、社會羣體道德和靈性反省，盼望可以尋回生命和歷史的曙光。',
    '臺裔美籍視覺發展設計師及插畫家¬陳永絃曾於小學任教十年之後，毅然決然辭去教職，回歸她兒時的最愛:插畫。',
    '艾爾雷德、丹尼斯．比利 (Aelred Of Rievaulx，Dennis J',
    '王小明（主編',
    '甲某&#12290;乙某說了一段話&#12290;',                       // 「。」存成 entity
    '丹尼斯．比利 &#40;Aelred Of Rievaulx，Dennis J',           // 「(」存成 entity
] as $raw) {
    $got = pn_split_names($raw);
    ok($got === [], '不建人:' . mb_substr($raw, 0, 20), json_encode(array_column($got, 'name'), JSON_UNESCAPED_UNICODE));
}
// 對照組：真的多人署名、成對括號照樣切
foreach ([
    '艾爾雷德、丹尼斯．比利 (Aelred Of Rievaulx，Dennis J. Billy)' => 2,
    '柏饒齊、Peter H. Davids、F. F. Bruce'                         => 3,
    '劉良淑、魏啟源 譯'                                            => 2,
    '王小明 著。'                                                  => 1,   // 結尾一個句號不算簡介
    '連達傑'                                                       => 1,
] as $raw => $min) {
    $n = count(pn_split_names($raw));
    ok($n >= $min, "照樣切:{$raw}", (string) $n);
}

echo "\n== 1. entity 解碼(必須在 split 之前) ==\n";
$cases = [
    'Anselm Gr&uuml;n'        => 'Anselm Grün',
    '&Ouml;sterreich'         => 'Österreich',
    'A &amp; B'               => 'A & B',
    '&eacute;mile'            => 'émile',
    '&szlig;'                 => 'ß',
    '&#169;'                  => '©',
    '梁家麟'                   => '梁家麟',          // 沒有 & → 原樣
    'Smith & Jones'           => 'Smith & Jones',   // 裸 & 不是 entity
];
foreach ($cases as $in => $want) {
    $got = decode_person_entities($in);
    ok($got === $want, "decode「{$in}」應得「{$want}」", $got);
}
// ★ &semi; 刻意不解碼(解出來是分隔符,會把一個人切成兩個)
ok(decode_person_entities('A&semi;B') === 'A&semi;B', '&semi; 不解碼', decode_person_entities('A&semi;B'));

echo "\n== 2. decode 之後再 split 才救得回來(順序測試) ==\n";
// 模擬 import.php 的順序:decode → 以分隔符切
$raw = '古倫神父(Anselm Gr&uuml;n)';
$wrongOrder = explode(';', $raw);                              // 先切(舊行為)
$rightOrder = explode(';', decode_person_entities($raw));      // 先解碼(新行為)
ok(count($wrongOrder) === 2, '舊順序會把古倫神父切成兩段', (string) count($wrongOrder));
ok(count($rightOrder) === 1, '新順序只剩一段', (string) count($rightOrder));
ok($rightOrder[0] === '古倫神父(Anselm Grün)', '新順序內容正確', $rightOrder[0]);

echo "\n== 3. 角色詞:整列就是角色詞 ==\n";
foreach (['文' => 'author', '圖' => 'illustrator', '譯' => 'translator',
          '著' => 'author', '繪' => 'illustrator', '編' => 'editor',
          '主編' => 'editor', ' 文 ' => 'author'] as $in => $want) {
    ok(person_is_role_word($in) === $want, "「{$in}」應判為 {$want}", var_export(person_is_role_word($in), true));
    $n = normalize_person_name($in);
    ok($n['kind'] === 'role_word' && $n['clean'] === '', "「{$in}」normalize 應為 role_word 且 clean 空", $n['kind'] . '/' . $n['clean']);
}

echo "\n== 4. ★防誤傷:含角色詞字元的真名一個都不准動 ==\n";
$realNames = [
    '文子梁', '金玉梅', '陳志文', '王大文', '李文', '文心蘭', '歐陽文忠',
    '圖登嘉措', '作慕容', '繪里香', '譯迦南',          // 以角色詞開頭的真名
    '梁家麟', '黃伯和', '邁爾', '梁淑儀', '潘秋松',
    'Anselm Grün', 'C. S. Lewis', '托馬斯‧奧登',
];
foreach ($realNames as $n) {
    $r = normalize_person_name($n);
    ok($r['clean'] === $n && $r['kind'] === 'clean' && !$r['hold'],
        "真名「{$n}」不可被改", "clean={$r['clean']} kind={$r['kind']} hold=" . implode('|', $r['hold']));
}

echo "\n== 5. 角色前綴:一定要有冒號才剝 ==\n";
$pfx = [
    '文:王小明'   => ['王小明', 'author'],
    '圖:李小華'   => ['李小華', 'illustrator'],
    '譯:陳大年'   => ['陳大年', 'translator'],
    '文、圖:王小明' => ['王小明', 'author'],
    '文/圖:王小明'  => ['王小明', 'author'],
];
foreach ($pfx as $in => [$wantName, $wantRole]) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $wantName && $r['role'] === $wantRole,
        "「{$in}」應剝成「{$wantName}」/{$wantRole}", "{$r['clean']}/" . var_export($r['role'], true));
}
// 冒號前不是角色詞 → 不剝(而且會被標成整段文字,進人工清單)
$r = normalize_person_name('經文引用:和合本修訂版聖經');
ok($r['kind'] === 'long_text', '「經文引用:…」應判 long_text', $r['kind']);

echo "\n== 6. 字尾註記:票上第三節那六筆要收斂到同一個名字 ==\n";
$tails = [
    '梁家麟著'   => '梁家麟',
    '邁爾著'     => '邁爾',
    '梁淑儀 編'  => '梁淑儀',
    '黃伯和主編' => '黃伯和',
    '黃伯和編'   => '黃伯和',
    '黃伯和編輯' => '黃伯和',
    '潘秋松審訂' => '潘秋松',
    '某某某等'   => '某某某',
    '王小明編著' => '王小明',
    '王小明合著' => '王小明',
];
foreach ($tails as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && !$r['hold'], "「{$in}」應剝成「{$want}」",
        "{$r['clean']} hold=" . implode('|', $r['hold']));
}
// ★ 長的先試:若先試「輯」會得到「黃伯和編」
ok(normalize_person_name('黃伯和編輯')['clean'] === normalize_person_name('黃伯和編')['clean'],
   '編輯/編/主編 三種寫法要收斂到同一個名字');

echo "\n== 7. ★剝完太短一律 hold,不採用 ==\n";
foreach (['李著', '王編', '陳譯', '李等'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」應 hold 且退回原值",
       "clean={$r['clean']} hold=" . implode('|', $r['hold']));
}
// 剝完還是角色詞 → hold
$r = normalize_person_name('著者');
ok($r['kind'] === 'role_word', '「著者」整列就是角色詞', $r['kind']);

echo "\n== 8. 全形分號與 entity 殘骸:標記而不剝字 ==\n";
$r = normalize_person_name("甲\u{FF1B}乙");
ok($r['kind'] === 'fullwidth_semi' && $r['clean'] === "甲\u{FF1B}乙", '全形分號列應標 fullwidth_semi 並退回原值', $r['kind']);
$r = normalize_person_name('古倫神父(Anselm Gr&uuml');
ok($r['kind'] === 'entity', 'entity 殘骸應標 entity', $r['kind']);
$r = normalize_person_name('Anselm Gr&uuml;n');
ok($r['kind'] === 'entity', '完整 entity 也應標 entity', $r['kind']);

echo "\n== 9. 整段文字:只標記,不提供 clean ==\n";
$longs = [
    '序 走在信心之路的你…….IX',
    '經文引用:和合本修訂版聖經(和合本2010上帝版)',
    '凸桑中文聖經協會(代規格:13.6 x 19.6 cm',
    '醫生對我說……',
];
foreach ($longs as $in) {
    $r = normalize_person_name($in);
    ok($r['kind'] === 'long_text' && $r['clean'] === $in && $r['hold'] !== [],
        "「" . mb_substr($in, 0, 12) . "…」應判 long_text 且退回原值", $r['kind']);
}

echo "\n== 10. 異體字:只比對,不轉換 ==\n";
ok(pn_same_variant('托', '託'), '托/託 是異體字');
ok(pn_same_variant('奧', '奥'), '奧/奥 是異體字');
ok(!pn_same_variant('明', '民'), '明/民 不是異體字');
// ★ 簡繁刻意不收:不可以把簡繁當成異體字自動併
ok(!pn_same_variant('聖', '圣'), '★ 簡繁不可視為異體字');
ok(!pn_same_variant('馬', '马'), '★ 簡繁不可視為異體字');

echo "\n== 11. ★regex 裡不可出現字面全形字元(陷阱 11) ==\n";
$src = file_get_contents(__DIR__ . '/lib_person.php');
// 抓出所有 preg_* 的 pattern 字串,檢查有沒有混進字面全形標點
preg_match_all("/preg_[a-z_]+\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $src, $pm);
$bad = [];
foreach ($pm[1] as $pat) {
    if (preg_match('/[\x{3000}-\x{303F}\x{FF00}-\x{FFEF}]/u', $pat, $m)) {
        $bad[] = $pat . '  ←  含字面全形「' . $m[0] . '」(U+' . strtoupper(dechex(mb_ord($m[0], 'UTF-8'))) . ')';
    }
}
ok($bad === [], 'preg 樣式一律用 \\x{} escape,不得寫字面全形字元', implode("\n         ", $bad));

// 同時驗分隔符常數的實際位元組(退化成兩個半形分號就是靠這條抓出來的)
$hex = strtoupper(bin2hex(implode('', PN_DELIMS)));
ok($hex === '3BEFBC9BE38081EFBC8C', 'PN_DELIMS 位元組應為 3B EFBC9B E38081 EFBC8C(; ; 、 ,)', $hex);

echo "\n== 12. pn_split_names 端到端(實際出貨的那條路) ==\n";
$e2e = [
    // 輸入 => [期望人名…]
    '古倫神父(Anselm Gr&uuml;n)'                      => ['古倫神父(Anselm Grün)'],
    '文、圖:王小明'                                    => ['王小明', '王小明'],  // 作者兼繪者 → 兩列
    '文:王小明;圖:李小華'                              => ['王小明', '李小華'],
    "甲\u{FF1B}乙"                                     => ['甲', '乙'],          // ★ 全形分號要拆
    '彭正雄、陳碧凌、Breakazine 創作小組 (彼、桀、onki、gi)'
        => ['彭正雄', '陳碧凌', 'Breakazine 創作小組 (彼、桀、onki、gi)'],     // 括號內不拆
    '梁家麟著;邁爾著'                                  => ['梁家麟', '邁爾'],
    '黃伯和主編、黃伯和編輯'                            => ['黃伯和', '黃伯和'],  // 兩種寫法收斂成同一人
    '陳志文、李文'                                     => ['陳志文', '李文'],    // ★ 真名不可被剝
    '王小明;等'                                        => ['王小明'],
];
foreach ($e2e as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode(', ', $want) . ']', '[' . implode(', ', $got) . ']');
}
// ★ 複合角色標籤:「文、圖:王小明」= 同一人掛兩個角色,不是兩個人,也不是只剩一個角色
$r = pn_split_names('文、圖:王小明');
ok(array_column($r, 'role') === ['author', 'illustrator'], '文、圖:某某 → 同一人掛 author + illustrator',
   implode(',', array_map(fn($x) => (string) $x, array_column($r, 'role'))));
ok(count(array_unique(array_column($r, 'name'))) === 1, '而且是同一個人');
// ★ 但「文:甲;圖:乙」不可以整串套同一組角色(乙不是作者)
$r = pn_split_names('文:甲大年;圖:乙小華');
ok(array_column($r, 'name') === ['甲大年', '乙小華'] && array_column($r, 'role') === ['author', 'illustrator'],
   '不同角色各有其人時不可整串套', implode(',', array_column($r, 'name')) . '|' . implode(',', array_column($r, 'role')));

// 角色提示:「圖:李小華」即使出現在 authors_raw,也要回 illustrator
$r = pn_split_names('文:王小明;圖:李小華');
ok($r[0]['role'] === 'author' && $r[1]['role'] === 'illustrator', '角色提示要跟著署名走',
   var_export(array_column($r, 'role'), true));
// 沒剝到角色詞 → role 為 null(呼叫端沿用欄位角色)
ok(pn_split_names('梁家麟')[0]['role'] === null, '沒剝到角色詞時 role 應為 null');
// credit_text 要是 decode 後的署名原文,不是剝過的名字
$r = pn_split_names('梁家麟著');
ok($r[0]['credit'] === '梁家麟著' && $r[0]['name'] === '梁家麟', 'credit 保留署名原文、name 是剝過的',
   $r[0]['credit'] . '/' . $r[0]['name']);
// 括號不成對 → 退回直接切割,而且要出聲
$warned = [];
$r = pn_split_names('甲(乙;丙', function ($s) use (&$warned) { $warned[] = $s; });
ok($warned !== [], '括號不成對要大聲失敗');

echo "\n== 13. ★主機實測回來的真實資料(2026-10-03 第一次 dry-run 抓到的三個缺陷) ==\n";

// ── 13a. entity 誤判:「& + 字母」不是 entity ──────────────────────────
//    第一版用寬鬆樣式盤出 43 列,票上 9/8 量的是 11 —— 對不上就是判準太寬。
foreach (['Corrine L. Carvalho&Paul V. Niskanen', 'CLOUD&TOWNSEND', 'Tony&Tina牧師',
          'BENSON&FRIENDS', 'Gary Ezzo&Ro', '約書亞樂團&HILLSONG Y&F',
          '賴特 & 伯德 (N.T. Wright&Michael F. Bird)'] as $n) {
    ok(person_entity_fragment($n) === null, "「{$n}」只是人名中間一個 & 號,不是 entity",
       (string) person_entity_fragment($n));
    ok(normalize_person_name($n)['kind'] !== 'entity', "「{$n}」不可判成 entity");
}
foreach (['傅堂恩&amp' => '&amp', '古倫神父（Anselm Gr&uuml' => '&uuml',
          '克雷梅爾（Michael Kr&auml' => '&auml', '葛德&bull' => '&bull',
          '葛德‧泰森 (Gerd Thei&szlig' => '&szlig', '安德魯．布查(Andr&eacute' => '&eacute',
          '約格．辛克（J&ouml' => '&ouml'] as $n => $want) {
    ok(person_entity_fragment($n) === $want, "「{$n}」是真的 entity 殘骸", (string) person_entity_fragment($n));
}

// ── 13b. 字尾註記:剝完不可以留下半截連接詞 ────────────────────────────
$tails2 = [
    '伊爾文等著'          => '伊爾文',
    '威廉．克萊因 等合著' => '威廉．克萊因',
    '徐淑貞 等合著'       => '徐淑貞',
    // 12/7 起「榮鳳,保羅合編著」「漆立平&漆哈拿合著」會先切成兩個人（見第 28 節），不再整串剝字尾
    '王正中主編'          => '王正中',
    '唐佑之著'            => '唐佑之',
    '潘秋松審訂'          => '潘秋松',
];
foreach ($tails2 as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && !$r['hold'], "「{$in}」應剝成「{$want}」",
       $r['clean'] . ' hold=' . implode('|', $r['hold']));
}
// ★ 剝完還帶斜線的不給改名(「賴倍偉/張蘭玉」仍是兩個人黏在一起,改成那樣只是換個垃圾)。
//   代價是這類轉進人工清單;`.` 與 `&` 不在守門名單裡 —— 它們在單一署名裡也會出現,
//   而 `/` `\\` `:` 是站方用來分隔「一筆」與「下一筆」的結構符號。這條線是這樣畫的。
$r = normalize_person_name('賴倍偉/張蘭玉合著');
ok($r['hold'] !== [] && $r['clean'] === '賴倍偉/張蘭玉合著', '剝完還帶斜線 → hold,不給改名', $r['clean']);
// 12/7：原本用「漆立平&漆哈拿合著」，現在那串會先切開；改用不切的「David & Claudia Arp著」（夫妻同姓）
ok(normalize_person_name('David & Claudia Arp著')['clean'] === 'David & Claudia Arp', '`&` 不在守門名單裡',
   normalize_person_name('David & Claudia Arp著')['clean']);

// ★★ 「黃伯和」的「和」是名字的字 —— 這就是為什麼「和著」「和編」不可以進字尾清單:
//    它們比「編」長會先命中,「黃伯和編」會被剝成「黃伯」。(2026-10-03 自己踩過一次。)
ok(normalize_person_name('黃伯和主編')['clean'] === '黃伯和', '「黃伯和主編」不可剝成「黃伯」');
ok(normalize_person_name('黃伯和編')['clean'] === '黃伯和', '★「黃伯和編」不可剝成「黃伯」');
ok(normalize_person_name('黃伯和編輯')['clean'] === '黃伯和', '「黃伯和編輯」不可剝成「黃伯」');
// 代價:前面有空格的「… 和著」只能判 hold 交人工 —— 寧可不剝,不可吃掉名字裡的字
$r = normalize_person_name('蔡春曦.蔡黃玉珍 和著');
ok($r['hold'] !== [] && $r['clean'] === '蔡春曦.蔡黃玉珍 和著',
   '「… 和著」剝完殘尾是半截連接詞 → hold 退回原值', $r['clean']);

// ── 13c. 兩個人黏在同一列,沒有分隔符可切 → hold,不可只剝最後一個註記 ──
foreach (['傑克.海福德著 呂妙芬譯', '戈登費依著 顧添祥譯', 'R.C.BRIGGS著 葉約翰譯',
          '邁爾著 鐘越娜譯'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」兩個人黏一起,應 hold 並退回原值",
       $r['clean'] . ' hold=' . implode('|', $r['hold']));
}

echo "\n== 14. ★站方用 \\ 與斜線分隔署名(實測 109 列) ==\n";
$slash = [
    '文：江淑文\圖：陳嘉鈴'           => ['江淑文', '陳嘉鈴'],
    '文:南希．葛絲瑞/圖:珍妮．布雷克' => ['南希．葛絲瑞', '珍妮．布雷克'],
    '文／懶鬼KK；圖／懶鬼漫畫部同事s' => ['懶鬼KK', '懶鬼漫畫部同事s'],
    '文:姜蜜&游紫玲\圖:禧平'          => ['姜蜜', '游紫玲', '禧平'],   // 12/7 起 & 也切（第 28 節）
    '波特/主編'                        => ['波特'],
    '主編：陳廷忠'                     => ['陳廷忠'],
    '文\圖:陳嘉鈴'                     => ['陳嘉鈴', '陳嘉鈴'],   // 複合標籤 → 同一人兩個角色
];
foreach ($slash as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode(', ', $want) . ']', '[' . implode(', ', $got) . ']');
}
// ★★ 斜線不可以無條件當分隔符:「江淑文」的「文」前面不是分隔符,不准腰斬
ok(array_column(pn_split_names('亨利.克勞德/約翰.湯森德'), 'name') === ['亨利.克勞德/約翰.湯森德'],
   '沒有角色詞時斜線不可當分隔符(寧可不拆也不可拆錯)');
ok(array_column(pn_split_names('江淑文'), 'name') === ['江淑文'], '「江淑文」不可被腰斬成「江淑」');
// 角色要跟著標籤走
$r = pn_split_names('文：江淑文\圖：陳嘉鈴');
ok(array_column($r, 'role') === ['author', 'illustrator'], '斜線分隔時角色也要對',
   implode(',', array_map(fn($x) => (string) $x, array_column($r, 'role'))));

echo "\n== 15. 異體字:實測命中的那幾對 ==\n";
foreach ([['恒','恆'], ['托','託'], ['于','於'], ['奥','奧'], ['眞','真'], ['啓','啟'],
          ['杰','傑'], ['昇','升'], ['衛','衞'], ['峰','峯'], ['黃','黄'], ['臺','台']] as [$a, $b]) {
    ok(pn_same_variant($a, $b), "{$a}/{$b} 應判為異體字");
}
foreach ([['常','長'], ['義','文'], ['倪','巴'], ['如','茹'], ['明','民'], ['聖','圣'], ['馬','马']] as [$a, $b]) {
    ok(!pn_same_variant($a, $b), "★ {$a}/{$b} **不是**異體字(可能是錯字或兩個人,要人工)");
}

echo "\n== 16. ★★ 會切成多個人的列,不可以走「改名」那條路 ==\n";
// 2026-10-03 第二輪主機實測抓到的汙染型 bug:
// check_person_names 用的是 normalize_person_name(單一人名),它不會切。
// 「文:江淑文\圖:陳嘉鈴」只剝掉開頭標籤 →「江淑文\圖:陳嘉鈴」被當成新名字去改名,
// **比原本更糟**。這類必須判成 needs_resplit,交 fix_person_names.php 重切。
$multi = [
    '文：江淑文\圖：陳嘉鈴',
    '文：鄭和茵 \ 圖：蔡兆倫',
    '圖/那信 文/贖君',
    '文/吳昭誼 圖/林育如',
    '文:姜蜜&游紫玲\圖:禧平',
    '文:南希．葛絲瑞/圖:珍妮．布雷克',
    '文／避雨，圖／那羊',
    '文/安德蕾．普蘭&圖/馬帝歐．朗彭',
    '圖/劉芳 文/陳進隆',
    '文/吳盈光姊妹 圖/林佳怡姊妹',
    "甲\u{FF1B}乙",
];
// 三種 kind 的處置相同(都走 fix_person_names.php 重切),差別只在標籤哪個比較具體
$resplitKinds = ['needs_resplit', 'fullwidth_semi', 'entity'];
foreach ($multi as $in) {
    $r = normalize_person_name($in);
    ok(in_array($r['kind'], $resplitKinds, true) && $r['clean'] === $in && $r['hold'] !== [],
       "「{$in}」應判成要重切並退回原值", "kind={$r['kind']} clean={$r['clean']}");
    ok(count(pn_split_names($in)) >= 2, "「{$in}」pn_split_names 要切得出 2 個以上", (string) count(pn_split_names($in)));
}
// ★ 單一個人不可以被誤判成要重切
foreach (['文：江淑文', '文、圖:王小明', '梁家麟著', '黃伯和編', '陳志文', '文子梁',
          '亨利.克勞德/約翰.湯森德',
          // 12/7：「漆立平&漆哈拿合著」「邱林川&阮耀啟」移到第 28 節（是兩個人，要重切）；
          // 換成 & ／逗號規則刻意不切的幾種
          'David & Claudia Arp', 'Smith, John', 'Simon & Schuster', 'T&T Clark', '史蒂文&亞里斯.肯瑞克'] as $in) {
    ok(normalize_person_name($in)['kind'] !== 'needs_resplit',
       "「{$in}」不可被判成要重切", normalize_person_name($in)['kind']);
}

echo "\n== 17. 署名在後的角色詞(「巴刻著 趙中輝譯」這一大批) ==\n";
$suffixPairs = [
    '巴刻著 趙中輝譯'      => [['巴刻', 'author'], ['趙中輝', 'translator']],
    '華德.凱瑟著 潘秋松譯' => [['華德.凱瑟', 'author'], ['潘秋松', 'translator']],
    '傑克.海福德著 呂妙芬譯' => [['傑克.海福德', 'author'], ['呂妙芬', 'translator']],
    '陸艾文著/高鳳仙譯'    => [['陸艾文', 'author'], ['高鳳仙', 'translator']],
    '唐諾.古特立著 高以峰等譯' => [['唐諾.古特立', 'author'], ['高以峰', 'translator']],
    '史考基著 呂瑞玉\ 譯'  => [['史考基', 'author'], ['呂瑞玉', 'translator']],
];
foreach ($suffixPairs as $in => $want) {
    $r = pn_split_names($in);
    $got = array_map(fn($x) => [$x['name'], $x['role']], $r);
    ok($got === $want, "切「{$in}」", json_encode($got, JSON_UNESCAPED_UNICODE));
}
// ★★ 「等」不是切點:它的意思是「與其他人」,不是一個署名的結束。
//    「王小明 等 李四」切開會憑空斷定那是兩個人 —— 沒有證據就不切。
ok(count(pn_split_names('王小明 等 李四')) === 1, '★「等」後面有分隔符也不可以當切點',
   json_encode(array_column(pn_split_names('王小明 等 李四'), 'name'), JSON_UNESCAPED_UNICODE));
ok(count(pn_split_names('趙曉彤 等 雷日昇')) === 1, '★ 同上');
// ★ 複合註記的角色要查得到:「等譯」的角色是譯者,不是沿用欄位的 author
$r = pn_split_names('唐諾.古特立著 高以峰等譯');
ok($r[1]['role'] === 'translator', '「高以峰等譯」的角色應為 translator', (string) $r[1]['role']);
ok(normalize_person_name('王小明等編')['role'] === 'editor', '「等編」的角色應為 editor',
   (string) normalize_person_name('王小明等編')['role']);

// ★ 不可誤切:註記詞後面不是分隔符就不是切點
ok(array_column(pn_split_names('黃伯和編輯'), 'name') === ['黃伯和'], '「黃伯和編輯」不可被切開');
ok(array_column(pn_split_names('梁淑儀 編'), 'name') === ['梁淑儀'], '「梁淑儀 編」不可被切開');
ok(array_column(pn_split_names('伊爾文等著'), 'name') === ['伊爾文'], '「伊爾文等著」不可被切開');

echo "\n== 18. 名字後面用空白或連字號掛角色詞 ==\n";
$trailing = [
    '雅樹 文'      => ['雅樹', 'author'],
    '棗田 圖'      => ['棗田', 'illustrator'],
    '游紫玲-文'    => ['游紫玲', 'author'],
    '禧平-圖'      => ['禧平', 'illustrator'],
    '飯嶌玲子 繪'  => ['飯嶌玲子', 'illustrator'],
    '雷日昇 攝影'  => ['雷日昇', 'illustrator'],
];
foreach ($trailing as $in => [$wn, $wr]) {
    $r = pn_split_names($in);
    ok(count($r) === 1 && $r[0]['name'] === $wn && $r[0]['role'] === $wr,
       "「{$in}」→「{$wn}」/{$wr}", json_encode(array_map(fn($x)=>[$x['name'],$x['role']], $r), JSON_UNESCAPED_UNICODE));
}
// ★ 沒有分隔符就不准剝(這是「陳志文」活下來的理由)
foreach (['陳志文', '李文', '文子梁', '金玉梅', '王大文'] as $in) {
    ok(pn_split_names($in)[0]['name'] === $in, "「{$in}」不可被剝");
}

echo "\n== 19. ★第三輪主機實測:三個新誤傷 ==\n";

// ── 19a. 「原著」「新編」比「著」「編」長,要排在前面,否則「原」「新」會被留下 ──
$compound = [
    '李懷光原著'   => ['李懷光', 'author'],
    '某某某新譯'   => ['某某某', 'translator'],
    '王小明改寫'   => ['王小明', 'author'],
    '王小明審校'   => ['王小明', 'editor'],
];
foreach ($compound as $in => [$wn, $wr]) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $wn && !$r['hold'], "「{$in}」應剝成「{$wn}」", $r['clean'] . ' ' . implode('|', $r['hold']));
}
// ★ 「邱瓊苑新編」不剝:「吳小新編」與「侯士庭新編」在規則上分不出來
//   (一個是「吳小新」+「編」,一個是「侯士庭」+「新編」)→ 交人工,不猜。
ok(array_column(pn_split_names('李懷光原著/邱瓊苑新編'), 'name') === ['李懷光', '邱瓊苑新編'],
   '「原著」照剝,「新編」交人工',
   json_encode(array_column(pn_split_names('李懷光原著/邱瓊苑新編'), 'name'), JSON_UNESCAPED_UNICODE));

// ── 19b. ★★ 註記詞後面接括號 → 那是同一個人的英文名,**不是**下一個人 ──
//    「約珥．薩頓 主編 (Joel Sutton)」被切開會憑空生出一個叫「(Joel Sutton)」的人。
//    這是本輪新加的切法自己造出來的傷,不是舊資料的問題。
foreach (['約珥．薩頓 主編 (Joel Sutton)', '董家驊主編 (12位作者合著)',
          '柏饒齊 著 (Walter C. Kaiser Jr.)'] as $in) {
    ok(count(pn_split_names($in)) === 1, "「{$in}」不可被切開(括號裡是同一人的註記)",
       json_encode(array_column(pn_split_names($in), 'name'), JSON_UNESCAPED_UNICODE));
}
// 但後面不是括號就照切
ok(count(pn_split_names('巴刻著 趙中輝譯')) === 2, '後面不是括號還是要切');

// ── 19c. ★ 剝完的結果若還帶著結構符號(冒號/斜線/反斜線)→ 不是乾淨的人名,一律 hold ──
//    「圖/賽卓．卡利耶羅 編文/道格．莫斯」剝掉開頭的「圖/」之後,
//    剩下的「賽卓．卡利耶羅 編文/道格．莫斯」被當成新名字拿去改名 —— 又是改成垃圾。
foreach (['圖/賽卓．卡利耶羅 編文/道格．莫斯',
          '主編:邱林川&阮耀啟／圖:某某'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] || $r['kind'] === 'needs_resplit',
       "「{$in}」剝完還帶結構符號 → 不可產生改名計畫", "kind={$r['kind']} clean={$r['clean']}");
}
// ★ 但「沒有要改」的列不受影響:本來就含斜線又剝不出東西的,維持原樣不重新分類
$r = normalize_person_name('亨利.克勞德/約翰.湯森德');
ok($r['kind'] === 'clean' && $r['clean'] === '亨利.克勞德/約翰.湯森德',
   '沒有要改的列不因為含斜線就被重新分類', "kind={$r['kind']}");

echo "\n== 20. ★★第四輪:剝除詞分布表抓出來的誤傷 ==\n";
// 這一批全部是「剝壞真名」,不是覆蓋率不足 —— 分布表的「併入既有列比例」把它們釣出來:
// 剝完的名字站上一列都沒有,就是剝出了一個根本不存在的人。

// ── 20a. 「翻譯者」「創作者」的結尾就是註記詞本身(與「陳志文」同型) ──
$glued = [
    '創造科學翻譯者',      // 「翻譯者」不是「翻」+「譯者」
    '傳月刊靈修作者',      // 「靈修作者」
    '胖手收   插畫創作者',  // 「插畫創作者」
    '吳小新編',            // ★「吳小新」是人名,「編」才是註記
    '侯士庭新編',          // ★ 跟上一個在規則上分不出來 → 兩個都交人工
];
foreach ($glued as $in) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $in, "「{$in}」沒有分隔符 → 一個字都不准剝", $r['clean']);
}
// 有分隔符就照剝
foreach (['李安琴 譯者' => '李安琴', '劉怡君 改寫' => '劉怡君', '張晉霖 改編' => '張晉霖',
          '蕭恩松 審校' => '蕭恩松'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」有分隔符 → 剝成「{$want}」",
       normalize_person_name($in)['clean']);
}
// 「原著」不需要分隔符(「賈禮榮原著」實測 78% 併得進既有列)
ok(normalize_person_name('賈禮榮原著')['clean'] === '賈禮榮', '「賈禮榮原著」照剝');

// ── 20b. 更長的註記詞要補進來,否則殘尾是半截 ──
foreach (['錢錕 總審訂' => '錢錕', '保羅．梅爾原文編譯' => '保羅．梅爾'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」→「{$want}」",
       normalize_person_name($in)['clean']);
}

// ── 20c. 剝完殘尾是符號 → hold ──
foreach (['田頌恩◎審訂', '郭承天..等 編著'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」剝完殘尾是符號 → hold", $r['clean']);
}

// ── 20d. 中段署名的分隔符要含頓號與點 ──
$r = normalize_person_name('孫揚光口述.吳淑玲編撰');
ok($r['hold'] !== [] || $r['kind'] === 'needs_resplit',
   '「孫揚光口述.吳淑玲編撰」中段有「口述」→ 兩個人,不可只剝字尾', "kind={$r['kind']} clean={$r['clean']}");
// ★ 但名字裡的點不可誤判成中段署名
ok(normalize_person_name('華德.凱瑟著')['clean'] === '華德.凱瑟', '「華德.凱瑟著」的點在名字裡,照剝');
ok(normalize_person_name('漆立平.漆哈拿編著')['clean'] === '漆立平.漆哈拿', '同上');

echo "\n== 21. ★整段都是角色詞的片段,不是人 ==\n";
// 2026-10-03 第五輪(--resplit-only dry-run 實測):「文/圖」被建成一個叫「文/圖」的 person。
// 原因:剝掉前綴「文/」之後只剩「圖」一個字 → 太短判 hold → 照原值走 → 建人。
// 整段拆開後每一塊都是角色詞,那整段就不是人。
foreach (['文/圖', '文／圖', '文、圖', '圖/文', '著/譯', '編/繪', '文\圖'] as $in) {
    $r = normalize_person_name($in);
    ok($r['kind'] === 'role_word' && $r['clean'] === '',
       "「{$in}」整段都是角色詞 → 不是人", "kind={$r['kind']} clean={$r['clean']}");
    ok(pn_split_names($in) === [], "「{$in}」不該切出任何人", json_encode(array_column(pn_split_names($in), 'name'), JSON_UNESCAPED_UNICODE));
}
// ★ 防誤傷:有一塊不是角色詞就不算
foreach (['文/王小明', '文子梁', '陳志文', '圖們江', '作慕容'] as $in) {
    ok(normalize_person_name($in)['kind'] !== 'role_word', "「{$in}」不可被當成純角色標籤",
       normalize_person_name($in)['kind']);
}

echo "\n== 22. ★第六輪:C 段(直接改名)前 30 列就抓到的兩個 ==\n";

// 22a. 剝掉單字註記後殘尾落在連接字 → hold(不管前面有沒有空白)
//      「曾思瀚&鄧紹光和著」剝掉「著」會剩「…鄧紹光和」——「和著」只剝掉一半。
//      ★ 不能把「和」無條件當殘尾剝掉:「黃伯和主編 → 黃伯和」的「和」是名字的字。
//        兩者在字形上分不開 → **一律 hold**,代價是「黃伯和著」這種也進人工清單。
//        寧可多幾列人工,也不要改出一個不存在的人。
// ★ 只留實測到的那一筆。另外兩個是我自己編的 —— 編出來的資料不該拿來設計規則。
foreach (['曾思瀚&鄧紹光和著'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」剝完殘尾是連接字 → hold", $r['clean']);
}
// ★ 但「和」在**註記詞之前就結束**的照剝(殘尾不是連接字)
// ★★ 這三個是票上要收斂到同一個人的那六筆,新規則一個都不准擋到
ok(normalize_person_name('黃伯和主編')['clean'] === '黃伯和', '「黃伯和主編」照剝');
ok(normalize_person_name('黃伯和編輯')['clean'] === '黃伯和', '「黃伯和編輯」照剝');
ok(normalize_person_name('黃伯和編')['clean'] === '黃伯和', '★「黃伯和編」照剝(沒有多人分隔符)');
ok(normalize_person_name('黃伯和著')['clean'] === '黃伯和', '★「黃伯和著」照剝');

// 22b. 剝完仍以註記詞結尾 → 沒剝乾淨,hold
foreach (['白立德著著', '王小明編編', '李大年譯譯'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」剝完仍以註記詞結尾 → hold", $r['clean']);
}
// ★ 正常的一層註記照剝
foreach (['白立德著' => '白立德', '梁家麟著' => '梁家麟', '黃錫木主編' => '黃錫木'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」→「{$want}」", normalize_person_name($in)['clean']);
}

echo "\n== 23. ★第七輪:C 段 339 列全列審出來的「撰著」 ==\n";

// 23a. 「撰著」是複合註記詞,整個剝掉。
//      沒有這條,只會命中短的「著」→「尹可名撰著」變成「尹可名撰」,又是工具自己造髒資料。
//      ★ 這兩筆是 2026-10-03 C 段實測資料,不是編的。
foreach (['尹可名撰著' => '尹可名', '尹可名 撰著' => '尹可名'] as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && $r['hold'] === [], "「{$in}」→「{$want}」", $r['clean'] . ' hold=' . json_encode($r['hold'], JSON_UNESCAPED_UNICODE));
}
// 23b. 剝完殘尾落在「撰」這種角色字 → 沒剝乾淨,hold(攔住下一個還沒發現的複合詞)
//      PN_TAIL_NOTES 本身沒有「撰」,所以第六輪那條殘尾檢查看不到它 → 另開一張表。
foreach (['王小明撰編', '李大年述著'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」剝完殘尾是角色字 → hold", $r['clean']);
}
// 23c. ★ 防誤傷:殘尾表裡的字當成名字最後一字時絕不可以擋
//      「陳志文」「佛洛.麥克艾文」的「文」、「詹姆斯．拉文」—— C 段實際有這幾列。
foreach (['佛洛.麥克艾文著' => '佛洛.麥克艾文', '詹姆斯．拉文 主編' => '詹姆斯．拉文',
          '伍謂文主編' => '伍謂文', '馮 煒 文 著' => '馮 煒 文'] as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && $r['hold'] === [], "「{$in}」→「{$want}」(名字末字是角色字,不可擋)", $r['clean']);
}

echo "\n== 24. ★第八輪:C 段 337 列整批重跑才抓到的「主編著」「共同主編」 ==\n";

// 24a. 兩筆都是 2026-10-03 已經寫進生產資料才被抓到的實測資料。
//      第七輪我只掃了自己手挑的字集(著編譯撰輯訂校選註繪圖文),沒有「主」→ 漏掉。
foreach (['林治平主編著' => '林治平', '郭榮剛 共同主編' => '郭榮剛',
          '郭榮剛 共同編著' => '郭榮剛'] as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && $r['hold'] === [], "「{$in}」→「{$want}」",
       $r['clean'] . ' hold=' . json_encode($r['hold'], JSON_UNESCAPED_UNICODE));
}
// 24b. 殘尾落在「主」「同」→ hold(攔住下一個還沒收錄的複合詞)
foreach (['王小明主譯'] as $in) {
    $r = normalize_person_name($in);
    ok($r['hold'] !== [] && $r['clean'] === $in, "「{$in}」剝完殘尾是角色字 → hold", $r['clean']);
}
// 24b-2. ★「同」試過又拿掉 —— 它會誤傷真人。「共同*」改用複合詞涵蓋。
foreach (['李大年共同編' => '李大年', '郭榮剛 共同譯' => '郭榮剛'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」→「{$want}」(共同* 用複合詞)",
       normalize_person_name($in)['clean']);
}
foreach (['周文同著' => '周文同', '李漢文著' => '李漢文'] as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && $r['hold'] === [], "★「{$in}」→「{$want}」(名字末字是「同」,不可擋)",
       $r['clean'] . ' hold=' . json_encode($r['hold'], JSON_UNESCAPED_UNICODE));
}
// 24c. ★ 防誤傷:單獨的「主編」「編著」照剝,不可以被新規則擋掉
foreach (['黃錫木主編' => '黃錫木', '劉立意編著' => '劉立意',
          '蔡錦圖 編著' => '蔡錦圖', '吳小新 主編' => '吳小新'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」→「{$want}」照剝",
       normalize_person_name($in)['clean']);
}

echo "\n== 25. ★第九輪:字間加空白的名字,不可以被當成「名字+角色標籤」 ==\n";

// 「馮 煒 文 著」剝掉「著」之後剩「馮 煒 文」—— 規則還想再剝一次「文」變成「馮 煒」。
// 站方把「馮煒文」寫成「馮 煒 文」,每個字之間都有空白,那些空白不是分隔符。
// ★ 這一列目前靠「文 尚未放行」擋著沒出事,但 `文` 是下一批要放行的詞(33 列)。
foreach (['馮 煒 文', '梁 淑 慧', '林 郁'] as $in) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $in, "★「{$in}」整串都是單字+空白,一個字都不准剝", $r['clean']);
}
// ★ 防誤傷:真的是「名字 + 角色標籤」的照剝
foreach (['某某 文' => '某某', '王小明 圖' => '王小明', '飯嶌玲子 繪' => '飯嶌玲子',
          '雷日昇 攝影' => '雷日昇', '李 安 琴 譯' => '李 安 琴'] as $in => $want) {
    ok(normalize_person_name($in)['clean'] === $want, "「{$in}」→「{$want}」照剝",
       normalize_person_name($in)['clean']);
}

echo "\n== 26. 書目尾巴：作者欄夾 ISBN／書號／出版（2026-10-19，正式庫 21 個 person）==\n";

// 整段只有 ISBN → filler（不是人）
foreach (['9789864001682', 'ISBN 9789626735206', 'ISBN：9789888642106', '書號：9789811438141', '978-986-400-168-2'] as $in) {
    $r = normalize_person_name($in);
    ok($r['kind'] === 'filler' && $r['clean'] === '', "「{$in}」整段是 ISBN → filler", $r['kind'] . '/' . $r['clean']);
}
// 人名＋書目尾巴 → 切掉尾巴、記成 tail_note
foreach (['唐澄暐 ISBN ： 9789865524272'           => '唐澄暐',
          '陳恩明 ISBN ： 9789888562442 出版：突破' => '陳恩明',
          '辛西亞·湯白斯 ISBN ： 9787510857294'     => '辛西亞·湯白斯',
          '王小明 出版：校園'                        => '王小明'] as $in => $want) {
    $r = normalize_person_name($in);
    ok($r['clean'] === $want && $r['kind'] === 'tail_note', "「{$in}」→「{$want}」（tail_note）", $r['kind'] . '/' . $r['clean']);
}
// 「梁家麟著 ISBN：978…」：原本的規則在「著」後面切成兩段 → needs_resplit（走重切、不改名）；
//   重切後「梁家麟著」照舊剝成「梁家麟」，「ISBN：978…」那段是 filler 被丟掉
$r = normalize_person_name('梁家麟著 ISBN：9789622083837');
ok($r['kind'] === 'needs_resplit', '「梁家麟著 ISBN：978…」走重切（不在這裡改名）', $r['kind'] . '/' . $r['clean']);
$parts = array_column(pn_split_names('梁家麟著 ISBN：9789622083837'), 'name');
ok($parts === ['梁家麟'], '「梁家麟著 ISBN：978…」重切後只剩梁家麟', implode('｜', $parts));
// 多人擠一列：仍然走重切，不在這裡改名
$r = normalize_person_name('李志秋，張心瑋合著 書號：9789811438141');
ok($r['kind'] === 'needs_resplit', '「李志秋，張心瑋合著 書號：978…」仍判 needs_resplit（走重切、不可改名）', $r['kind']);
$parts = array_column(pn_split_names('李志秋，張心瑋合著 書號：9789811438141'), 'name');
ok(!preg_grep('/97[89]\d{10}|書號/u', $parts), '重切後不會再出現含 ISBN／書號的人名', implode('｜', $parts));
$parts = array_column(pn_split_names('9789864001682、文亮'), 'name');
ok($parts === ['文亮'], '「9789864001682、文亮」切完只剩文亮', implode('｜', $parts));
// ★ 防誤傷：不是書目尾巴的照舊
foreach (['台灣教會公報社出版', '王出版', '978', '張978', '李小華 9789'] as $in) {
    $r = normalize_person_name($in);
    ok(pn_cut_biblio_tail($in) === null && !pn_is_isbn_only($in), "「{$in}」不是書目尾巴，不切", $r['kind'] . '/' . $r['clean']);
}

echo "\n== 27. 全形逗號是分隔符（2026-10-21，票 1219676923286530；85920「李志秋，張心瑋」）==\n";
$cases = [
    "李志秋\u{FF0C}張心瑋"                            => ['李志秋', '張心瑋'],
    "吉姆．懷爾德\u{FF0C}米榭爾．亨德力克"             => ['吉姆．懷爾德', '米榭爾．亨德力克'],
    "宮本顯二\u{FF0C} 宮本禮子"                        => ['宮本顯二', '宮本禮子'],          // 逗號後多一個空白
    "C.S. 路易斯 著\u{FF0C}鄧軍海 譯"                  => ['C.S. 路易斯', '鄧軍海'],
    "孔毅（Roger I. Kung）\u{FF0C}"                    => ['孔毅（Roger I. Kung）'],        // 結尾多一個逗號
    // ★ 括號裡的逗號不切（英文名「姓，名」）
    "吳國傑 \u{FF08}Ng\u{FF0C} Nathan K. K.\u{FF09}"   => ["吳國傑 \u{FF08}Ng\u{FF0C} Nathan K. K.\u{FF09}"],
    // ★ 學位／會銜不是另一個人
    "ROBERT J.FUREY\u{FF0C}PH.D."                      => ["ROBERT J.FUREY\u{FF0C}PH.D."],
    "Michael Kennedy\u{FF0C} S.J."                     => ["Michael Kennedy\u{FF0C} S.J."],
    // ★ 半形逗號仍不切
    'Smith, John'                                      => ['Smith, John'],
    // ★ 黏回只限全形逗號；其他分隔符照舊切（審查 10/21 指出）
    "李四\u{FF1B}Jr."                                   => ['李四', 'Jr.'],
    // ★ 字尾在第一段不黏；字尾只黏最近的前一個人
    "Jr.\u{FF0C}李四"                                   => ['Jr.', '李四'],
    "王大明\u{FF0C}Smith\u{FF0C}Jr."                    => ['王大明', "Smith\u{FF0C}Jr."],
    "Smith\u{FF0C}PhD"                                  => ["Smith\u{FF0C}PhD"],
    // ★ 審查 10/21 補：神學／教牧學位也是字尾
    "Jane Doe\u{FF0C}Th.D."                             => ["Jane Doe\u{FF0C}Th.D."],
    "王大明\u{FF0C}D.Min."                               => ["王大明\u{FF0C}D.Min."],
];
foreach ($cases as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode('｜', $want) . ']', '[' . implode('｜', $got) . ']');
}

echo "\n== 28. & ／＆ 與半形逗號（2026-12-07，Asana 1221230407641116；books_dev 實測 724＋978 列）==\n";
// 每一類都有「要切」與「不可切」兩面。不可切的一律整串照舊（不切、不 hold）。
$cases = [
    // ── A. 中文多人用 & ──
    '屈偉豪&屈黎懿堅'                         => ['屈偉豪', '屈黎懿堅'],
    '黃元林 &龐自堅&魯瑞娟'                   => ['黃元林', '龐自堅', '魯瑞娟'],
    "唐‧克萊默\u{FF06}雪倫‧克萊默"            => ['唐‧克萊默', '雪倫‧克萊默'],          // 全形 ＆
    '路易‧記里歐\文&尼可拉‧安德森\圖'         => ['路易‧記里歐', '尼可拉‧安德森'],
    //    ★ 夫妻同姓：前一段只有名、後一段才帶姓 → 切開會生出只有名字的人，不切
    '史蒂文&亞里斯.肯瑞克'                    => ['史蒂文&亞里斯.肯瑞克'],
    "茱迪\u{FF06}傑克．柏斯衛"                => ["茱迪\u{FF06}傑克．柏斯衛"],
    // ── B. 英文多人用 & ──
    'David P. Gushee & Glen H. Stassen'       => ['David P. Gushee', 'Glen H. Stassen'],
    'DR.HENRY CLOUD & DR.JOHN TOWNS'          => ['DR.HENRY CLOUD', 'DR.JOHN TOWNS'],
    'Corrine L. Carvalho&Paul V. Niskanen'    => ['Corrine L. Carvalho', 'Paul V. Niskanen'],
    //    ★ 夫妻同姓（英文）、兩段都只有一個字 → 不切
    'David & Claudia Arp'                     => ['David & Claudia Arp'],
    'CLOUD&TOWNSEND'                          => ['CLOUD&TOWNSEND'],
    // ── C. ★ 機構名、縮寫 → 不切 ──
    'Simon & Schuster'                        => ['Simon & Schuster'],
    'Milk & Honey Worship'                    => ['Milk & Honey Worship'],
    'T&T Clark'                               => ['T&T Clark'],
    'B&H Publishing Group'                    => ['B&H Publishing Group'],
    'RTF Publishing Co., Ltd'                 => ['RTF Publishing Co., Ltd'],
    //    姓 Church 不是教會（books_dev #28605）
    'Jacqueline Crawford, Caroline Jayne Church' => ['Jacqueline Crawford', 'Caroline Jayne Church'],
    '約書亞樂團&HILLSONG Y&F'                 => ['約書亞樂團&HILLSONG Y&F'],
    // ── D. 中文多人用半形逗號 ──
    '傅子萱, 林少軒'                          => ['傅子萱', '林少軒'],
    '(美)杜布森,許惠珺'                       => ['(美)杜布森', '許惠珺'],
    '傅士德主編,周學信'                       => ['傅士德', '周學信'],
    //    12/7 審查 b：「蘿樂」不是以常見姓氏開頭 → 整串不切（原本這條期望切開）
    '傅士德主編,蘿樂'                         => ['傅士德主編,蘿樂'],
    //    ★ 夫妻同姓、中英對照、一段文字 → 不切
    '貝瑞, 蘿莉‧伯恩'                         => ['貝瑞, 蘿莉‧伯恩'],
    '巴杜法尼,Martin H. Padovani'             => ['巴杜法尼,Martin H. Padovani'],
    '加拿大和美國生活的永絃喜愛用鮮明的色彩,並將她跨文化的生活經歷融入其動畫和插圖'
        => ['加拿大和美國生活的永絃喜愛用鮮明的色彩,並將她跨文化的生活經歷融入其動畫和插圖'],
    // ── E. 英文串列用半形逗號 ──
    'G. K. Beale, Mitchell Kim'               => ['G. K. Beale', 'Mitchell Kim'],
    'Bernie Curwen, Stephen Palmer & Peter Ruddell' => ['Bernie Curwen', 'Stephen Palmer', 'Peter Ruddell'],
    'Martin G. Abegg, Jr., Peter Flint, Eugene Ulrich' => ['Martin G. Abegg, Jr.', 'Peter Flint', 'Eugene Ulrich'],
    'W. D. Davies, and Dale C. Allison, Jr.'  => ['W. D. Davies', 'Dale C. Allison, Jr.'],
    'Thomas J. Nettles, and others'           => ['Thomas J. Nettles'],
    'I.Howard Marshall, A.R.Millard, J. I. Packer et al' => ['I.Howard Marshall', 'A.R.Millard', 'J. I. Packer'],
    // ── F. ★ 英文「姓, 名」、學位、被逗號切斷的縮寫、括號裡的 → 不切 ──
    'Smith, John'                             => ['Smith, John'],
    'Lewis, C. S.'                            => ['Lewis, C. S.'],
    'Michael Kennedy, S.J.'                   => ['Michael Kennedy, S.J.'],
    'Gabrielle Kelly, O.P.'                   => ['Gabrielle Kelly, O.P.'],
    'John R, W. Stott'                        => ['John R, W. Stott'],
    'Ehud Ben Zvi, Maxine Hancock and Richard Beinert' => ['Ehud Ben Zvi, Maxine Hancock and Richard Beinert'],
    '卜勒遜 (Larson, Bob)'                    => ['卜勒遜 (Larson, Bob)'],
    '(Barbara R. Rossing & Louise Lawson Johnson)' => ['(Barbara R. Rossing & Louise Lawson Johnson)'],
    '海波斯夫婦 (Bill & Lynne Hybels)'        => ['海波斯夫婦 (Bill & Lynne Hybels)'],
    //    ★ 夫妻（寫了「夫婦」、或括號裡英文是「名 & 名 姓」）、一句說明 → 不切
    "麥海士\u{FF06}邦妮夫婦\u{FF08}Mahesh & Bonnie Chavda\u{FF09}" => ["麥海士\u{FF06}邦妮夫婦\u{FF08}Mahesh & Bonnie Chavda\u{FF09}"],
    "羅以斯 & 瑪莉迪亞士\u{FF08}Royce & Marie Dias\u{FF09}"         => ["羅以斯 & 瑪莉迪亞士\u{FF08}Royce & Marie Dias\u{FF09}"],
    'Page H. Kelley, revised by Timothy G. Crawford'                => ['Page H. Kelley, revised by Timothy G. Crawford'],
    //    結尾的「(Editors)」是整串的角色，不黏在最後一個人身上
    'Barbara Friberg, Timothy Friberg  (Editors)'                   => ['Barbara Friberg', 'Timothy Friberg'],
    // ── G. HTML 實體先解碼再切；&amp; 結尾的 ; 不可以當分隔符 ──
    'A. B. Simpson &amp; C. D. Jones'         => ['A. B. Simpson', 'C. D. Jones'],
    '屈偉豪&amp;屈黎懿堅'                     => ['屈偉豪', '屈黎懿堅'],
    'Simon &amp; Schuster'                    => ['Simon & Schuster'],
    // ── H. 原本整串剝字尾的，現在先切再剝 ──
    '漆立平&漆哈拿合著'                       => ['漆立平', '漆哈拿'],
    //    12/7 審查 b：「保羅」不是以常見姓氏開頭 → 改回不切（整串剝字尾，跟 main 一樣）
    '榮鳳,保羅合編著'                         => ['榮鳳,保羅'],
];
foreach ($cases as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode('｜', $want) . ']', '[' . implode('｜', $got) . ']');
}
// 角色要跟著整串走：開頭的角色標籤、結尾的「合譯」類，每個人都要有
$r = pn_split_names('主編:邱林川&阮耀啟');
ok(array_column($r, 'name') === ['邱林川', '阮耀啟'] && array_column($r, 'role') === ['editor', 'editor'],
   '「主編:甲&乙」兩個人都是 editor',
   json_encode(array_map(fn($x) => [$x['name'], $x['role']], $r), JSON_UNESCAPED_UNICODE));
// ★ 後面那段自己有標籤（就算是不認得的「繪者/」）→ 不可以再套前面的標籤（books_dev #21535 曾變成「編譯:繪者/孟特洛」）
//   （12/7 審查 b 之後「繪者/…」不以姓氏開頭、整串不切了，改用同型的「文字/」標籤測）
$r = pn_split_names('編譯/林牧野,何美玲&文字/孟特洛');
ok(!in_array('編譯:文字/孟特洛', array_column($r, 'name'), true) && array_slice(array_column($r, 'name'), 0, 2) === ['林牧野', '何美玲'],
   '已有標籤的段不再套前面的標籤', json_encode(array_column($r, 'name'), JSON_UNESCAPED_UNICODE));
ok(array_column(pn_split_names('Daniel W. Bloesch, James H. Burtness (trans.)'), 'name') === ['Daniel W. Bloesch', 'James H. Burtness'],
   '結尾的 (trans.) 不黏在人名上');
$r = pn_split_names('屈貝琴&黃淑惠合譯');
ok(array_column($r, 'name') === ['屈貝琴', '黃淑惠'] && array_column($r, 'role') === ['translator', 'translator'],
   '「甲&乙合譯」兩個人都是 translator',
   json_encode(array_map(fn($x) => [$x['name'], $x['role']], $r), JSON_UNESCAPED_UNICODE));
// 「合譯」本身也要整個剝掉（原本只剝「譯」，剩「黃淑惠合」）
ok(normalize_person_name('黃淑惠合譯')['clean'] === '黃淑惠', '「黃淑惠合譯」→「黃淑惠」', normalize_person_name('黃淑惠合譯')['clean']);
// 會切開的列，check_person_names 要判成要重切（不可走改名）；不切的維持原分類
foreach (['邱林川&阮耀啟', '傅子萱, 林少軒', 'G. K. Beale, Mitchell Kim'] as $in) {
    ok(normalize_person_name($in)['kind'] === 'needs_resplit', "「{$in}」應判成 needs_resplit",
       normalize_person_name($in)['kind']);
}
// 全形逗號的學位字尾黏回照舊；新加的 O.P. 也適用
ok(array_column(pn_split_names("Gabrielle Kelly\u{FF0C}O.P."), 'name') === ["Gabrielle Kelly\u{FF0C}O.P."],
   '全形逗號後的 O.P. 黏回前一段');

echo "\n== 29. 括號裡的原文名依序配回每一個人（2026-12-07，Asana 1221230407641116 第二步）==\n";
$cases = [
    // ── 配得上：括號外 N 人、括號裡剛好 N 個英文全名 ──
    "斯托得 & 康納利 \u{FF08}John Stott & Douglas Connelly\u{FF09}"
        => ["斯托得 \u{FF08}John Stott\u{FF09}", "康納利 \u{FF08}Douglas Connelly\u{FF09}"],
    '艾爾雷德、丹尼斯．比利 (Aelred Of Rievaulx，Dennis J. Billy)'                 // 「、」切法的同一型
        => ['艾爾雷德 (Aelred Of Rievaulx)', '丹尼斯．比利 (Dennis J. Billy)'],
    '亨利．克勞德, 約翰．湯森德 (Henry Cloud/John Townsend)'
        => ['亨利．克勞德 (Henry Cloud)', '約翰．湯森德 (John Townsend)'],
    '弗雷德．喀達克&戴爾．金史密斯&喬依．金史密斯合著 (Fred Craddock ,Dale Goldsmith, Joy Goldsmith)'
        => ['弗雷德．喀達克 (Fred Craddock)', '戴爾．金史密斯 (Dale Goldsmith)', '喬依．金史密斯 (Joy Goldsmith)'],
    //    配上了，但加上括號超過 25 字 → normalize 照舊判 long_text 交人工（字尾「合著」留著，跟改前一樣是 hold）
    '戴爾．金史密斯&喬依．金史密斯合著 (Dale Goldsmith, Joy V. Goldsmith)'
        => ['戴爾．金史密斯 (Dale Goldsmith)', '喬依．金史密斯 (Joy V. Goldsmith)合著'],
    '柯維、某某 (Stephen R. Covey, Dale C. Allison, Jr.)'                          // 學位黏回前一個名字
        => ['柯維 (Stephen R. Covey)', '某某 (Dale C. Allison, Jr.)'],
    // ── 配不上：數量不同、括號裡是中文、「姓, 名」、不是名字 → 維持現狀 ──
    //    12/7 審查擋項 2：配不上 → 整串不切交人工（原本這條把整個括號鎖在最後一人身上，是錯的期望）
    '古倫神父&吳信如合著 (Anselm Grün)'          => ['古倫神父&吳信如合著 (Anselm Grün)'],
    '彭正雄、陳碧凌、Breakazine 創作小組 (彼、桀、onki、gi)'
        => ['彭正雄', '陳碧凌', 'Breakazine 創作小組 (彼、桀、onki、gi)'],
    '甲大年、乙小華 (Lin, Chi-Ping)'             => ['甲大年', '乙小華 (Lin, Chi-Ping)'],
    "安迪‧史坦利\u{FF08}Andy Stanley\u{FF09}&藍恩‧瓊斯\u{FF08}Lane Jones\u{FF09}"   // 每個人已經各有括號
        => ["安迪‧史坦利\u{FF08}Andy Stanley\u{FF09}", "藍恩‧瓊斯\u{FF08}Lane Jones\u{FF09}"],
    '甲大年、乙小華 (Edited by John Smith, Mary Jones)' => ['甲大年', '乙小華 (Edited by John Smith, Mary Jones)'],
];
foreach ($cases as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode('｜', $want) . ']', '[' . implode('｜', $got) . ']');
}
// 字尾註記移到括號後面之後，角色照樣剝得到、不會被判成兩人黏一列
$r = pn_split_names('甲大年 & 乙小華合著 (John Smith & Mary Jones)');
ok(array_column($r, 'name') === ['甲大年 (John Smith)', '乙小華 (Mary Jones)'] && $r[1]['role'] === 'author' && !$r[1]['hold']
   && $r[0]['role'] === 'author',   // 12/7 擋項 1：結尾「合著」也給第一個人
   '「乙小華合著 (…)」→「乙小華 (Mary Jones)」、角色 author、沒有 hold',
   json_encode(array_map(fn($x) => [$x['name'], $x['role'], $x['hold']], $r), JSON_UNESCAPED_UNICODE));

echo "\n== 30. 小布 12/7 審查（PR #41）：兩個擋項＋建議 a～c ==\n";
$roleOf = fn(string $in) => array_map(fn($x) => [$x['name'], $x['role']], pn_split_names($in));
// ── 擋項 1：結尾角色字給每一個人（前面都沒有角色時）──
$roleCases = [
    '邱林川&阮耀啟 主編'   => [['邱林川', 'editor'], ['阮耀啟', 'editor']],
    '王如君 & 郭梅瑛編譯'  => [['王如君', 'translator'], ['郭梅瑛', 'translator']],
    '周偉豪&廖暉清等著'    => [['周偉豪', 'author'], ['廖暉清', 'author']],
    '劉良淑、魏啟源 譯'    => [['劉良淑', 'translator'], ['魏啟源', 'translator']],   // 「、」切法同一條
    'Barbara Friberg, Timothy Friberg  (Editors)' => [['Barbara Friberg', 'editor'], ['Timothy Friberg', 'editor']],
    'Daniel W. Bloesch, James H. Burtness (trans.)' => [['Daniel W. Bloesch', 'translator'], ['James H. Burtness', 'translator']],
    // 反例：前面已經有自己的角色 → 不動；結尾沒有角色 → 都是 null
    '巴刻著 趙中輝譯'      => [['巴刻', 'author'], ['趙中輝', 'translator']],
    '梁家麟&周學信'        => [['梁家麟', null], ['周學信', null]],
    '陳大年&李小華 (譯)'   => [['陳大年', 'translator'], ['李小華', 'translator']],   // 括號只是角色 → 給每個人
    //    長英文名＋(eds.)：角色用提示給，不接字串（接了會超過 25 字被判 long_text）
    'Kenneth L. Barker, John R. Kohlenberger III (eds.)' => [['Kenneth L. Barker', 'editor'], ['John R. Kohlenberger III', 'editor']],
];
foreach ($roleCases as $in => $want) {
    ok($roleOf($in) === $want, "「{$in}」角色", json_encode($roleOf($in), JSON_UNESCAPED_UNICODE));
}
$cases = [
    // ── 擋項 2：括號配不上 → 整串不切；配得上照切（用常見姓氏開頭的名字，確定是括號規則擋的，不是姓氏規則）──
    '陳大年&李小華 (Smith, John)'                 => ['陳大年&李小華 (Smith, John)'],
    '陳大年&李小華 (John Smith)'                  => ['陳大年&李小華 (John Smith)'],
    '陳大年&李小華 (John Smith, Mary Jones)'      => ['陳大年 (John Smith)', '李小華 (Mary Jones)'],
    '陳大年&李小華 (譯)'                          => ['陳大年', '李小華'],                    // 括號只是角色，不算原文名
    // ── 建議 a：括號裡 N 個不同姓的英文全名 → 中文看起來像夫妻同姓也照切 ──
    '艾蓋瑞&羅勃．貝南合著 (Gary Ezzo, Robert Bucknam)' => ['艾蓋瑞 (Gary Ezzo)', '羅勃．貝南 (Robert Bucknam)'],
    //    同姓 → 照舊擋（真的夫妻）
    '史蒂文&亞里斯.肯瑞克 (Stephen Kendrick, Alex Kendrick)' => ['史蒂文&亞里斯.肯瑞克 (Stephen Kendrick, Alex Kendrick)'],
    // ── 建議 b：沒有間隔點的中文段要以常見姓氏開頭 ──
    '歐陽子&司馬中原'      => ['歐陽子', '司馬中原'],                                         // 複姓
    '溫德&賀思德'          => ['溫德', '賀思德'],
    '亨利˙克勞德 & 約翰˙湯森德' => ['亨利˙克勞德', '約翰˙湯森德'],                       // ˙ 也算間隔點
    '三缺一劇團, 魏雋展, 唐芝妍' => ['三缺一劇團, 魏雋展, 唐芝妍'],                       // 劇團是機構
    // ── 建議 c：括號也認 [ ] 與【 】──
    "斯托得 & 康納利 \u{3010}John Stott & Douglas Connelly\u{3011}"
        => ["斯托得 \u{3010}John Stott\u{3011}", "康納利 \u{3010}Douglas Connelly\u{3011}"],
    '甲大年、乙小華 [John Smith, Mary Jones]'      => ['甲大年 [John Smith]', '乙小華 [Mary Jones]'],
    "陳大年&李小華 \u{3010}Smith, John\u{3011}"    => ["陳大年&李小華 \u{3010}Smith, John\u{3011}"],
];
foreach ($cases as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode('｜', $want) . ']', '[' . implode('｜', $got) . ']');
}
// 建議 b 反例：只有名字、機構簡稱 → 整串不切（只算人數，名字可能被剝字尾）
foreach (['桑蒂&傑夫', '約翰&瑪莉', '天恩&橄欖', '天道&校園', '浸宣&證主', '華神&校友會',
          '台灣聖經公會&香港聖經公會', '榮鳳,保羅合編著'] as $in) {
    ok(count(pn_split_names($in)) === 1, "「{$in}」不可切開", json_encode(array_column(pn_split_names($in), 'name'), JSON_UNESCAPED_UNICODE));
}
ok(pn_starts_with_surname('歐陽子') && pn_starts_with_surname('陳志文') && pn_starts_with_surname('桑蒂'),
   '姓氏清單：歐陽、陳、桑都在');
ok(!pn_starts_with_surname('天恩') && !pn_starts_with_surname('保羅') && !pn_starts_with_surname('台灣聖經公會'),
   '姓氏清單：天、保、台不在');

echo "\n== 31. 跨站比對用的第一作者去掉括號內容（2026-12-07，check_fuzzy_impact 拆開的「戈登．費依」那組）==\n";
// 與 import.php fuzzy_key() 同一條正規化
$fk = fn(string $t, ?string $a) => ($t && $a) ? mb_strtolower((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $t), 'UTF-8')
        . '|' . mb_strtolower((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) pn_fuzzy_author($a)), 'UTF-8') : null;
ok($fk('如何閱讀聖經', '戈登．費依 (Gordon D.Fee)') === $fk('如何閱讀聖經', '戈登．費依'),
   '「戈登．費依 (Gordon D.Fee)」要對得上「戈登．費依」');
foreach ([
    '戈登．費依 (Gordon D.Fee)'        => '戈登．費依',
    "斯托得 \u{FF08}John Stott\u{FF09}" => '斯托得',
    "斯托得 \u{3010}John Stott\u{3011}" => '斯托得',
    '甲大年 [John Smith]'               => '甲大年',
    "王小明 \u{FF3B}Ed.\u{FF3D}"        => '王小明',
    '(美)杜布森'                         => '杜布森',
    // 沒括號的照舊
    '梁家麟'                             => '梁家麟',
    'C. S. Lewis'                        => 'C. S. Lewis',
    // 整個名字都在括號裡 → 照原值（去掉會變空字串）
    '(Barbara R. Rossing & Louise Lawson Johnson)' => '(Barbara R. Rossing & Louise Lawson Johnson)',
] as $in => $want) {
    ok(pn_fuzzy_author($in) === $want, "比對用第一作者「{$in}」→「{$want}」", (string) pn_fuzzy_author($in));
}
ok(pn_fuzzy_author(null) === null, 'null 照舊是 null');
// 不同人不可以因為去括號就對上
ok($fk('書', '戈登．費依 (Gordon D.Fee)') !== $fk('書', '道格拉思．史督華德'), '去括號後不同人照樣對不上');
// import.php 真的有用這一支（import.php 是腳本，不能 require，只能看原始碼）
$imp = (string) file_get_contents(__DIR__ . '/import.php');
ok((bool) preg_match('/function fuzzy_key\([^)]*\)[^{]*\{[^}]*pn_fuzzy_author\(\$firstAuthor\)/s', $imp),
   'import.php 的 fuzzy_key() 先過 pn_fuzzy_author()');

echo "\n== 32. 小布 12/7 審查（PR #41 e398a0e）：國籍標籤、簡體姓氏、機構簡稱、比對鍵撞號 ==\n";
// ── 1. 開頭的國籍／朝代標籤不可以讓括號人數檢查與原文名配對被跳過 ──
$cases = [
    '(美)王大年&李小華 (John Smith & Mary Jones)'  => ['(美)王大年 (John Smith)', '李小華 (Mary Jones)'],
    '[美]王大年&李小華 (John Smith & Mary Jones)'  => ['[美]王大年 (John Smith)', '李小華 (Mary Jones)'],
    "\u{3014}英\u{3015}王大年&李小華 (John Smith & Mary Jones)" => ["\u{3014}英\u{3015}王大年 (John Smith)", '李小華 (Mary Jones)'],
    "\u{3010}韓\u{3011}王大年&李小華 (John Smith & Mary Jones)" => ["\u{3010}韓\u{3011}王大年 (John Smith)", '李小華 (Mary Jones)'],
    '王大年&(美)李小華 (John Smith & Mary Jones)'  => ['王大年 (John Smith)', '(美)李小華 (Mary Jones)'],
    // 合著接在括號後面：人數對得上 → 照配，每個人都是作者
    '(美)王大年&李小華 (John Smith & Mary Jones)合著' => ['(美)王大年 (John Smith)', '李小華 (Mary Jones)'],
    '王大年&李小華 (John Smith & Mary Jones)合著'     => ['王大年 (John Smith)', '李小華 (Mary Jones)'],
    // 人數對不上 → 整串不切（不可以把括號整包黏在最後一個人、也不可以掉人）
    '(美)王大年&李小華 (John Smith)'                => ['(美)王大年&李小華 (John Smith)'],
    '(美)王大年&李小華 (John Smith)合著'            => ['(美)王大年&李小華 (John Smith)'],   // 一整列（只剝掉合著）
    '王大年&李小華 (John Smith)合著'                => ['王大年&李小華 (John Smith)'],
    // 括號後面不是字尾註記 → 不算結尾括號，照舊（不切）
    '王大年&李小華 (John Smith & Mary Jones)等人編輯部' => ['王大年&李小華 (John Smith & Mary Jones)等人編輯部'],
];
foreach ($cases as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "切「{$in}」應得 [" . implode('｜', $want) . ']', '[' . implode('｜', $got) . ']');
}
$r = pn_split_names('(美)王大年&李小華 (John Smith & Mary Jones)合著');
ok(count($r) === 2 && $r[0]['role'] === 'author' && $r[1]['role'] === 'author' && !$r[0]['hold'] && !$r[1]['hold'],
   '「…(John Smith & Mary Jones)合著」兩個人都是作者、都不 hold', json_encode($r, JSON_UNESCAPED_UNICODE));
ok(pn_lead_tag('(美)王大年') === ['(美)', '王大年'] && pn_lead_tag("\u{3014}英\u{3015} 王大年") === ["\u{3014}英\u{3015} ", '王大年'],
   '國籍標籤認得 (美) 與〔英〕');
ok(pn_lead_tag('(John Smith)王大年') === ['', '(John Smith)王大年'] && pn_lead_tag('(美國人)王大年') === ['', '(美國人)王大年'],
   '英文括號、三個字的括號不算國籍標籤');

// ── 2. 簡體姓氏由繁體表程式轉出（不手寫）──
$got = array_column(pn_split_names('许志伟&韩大卫'), 'name');
ok($got === ['许志伟', '韩大卫'], '「许志伟&韩大卫」要切開', '[' . implode('｜', $got) . ']');
foreach (mb_str_split('许韩万温庄纪华时闫齐') as $c) {
    ok(pn_starts_with_surname($c . '大年'), "簡體姓「{$c}」在姓氏清單");
}
ok(pn_starts_with_surname('欧阳子') && pn_starts_with_surname('诸葛亮') && pn_starts_with_surname('尉迟恭'), '簡體複姓欧阳、诸葛、尉迟');
ok(count(pn_split_names('约翰&玛莉')) === 1 && !pn_starts_with_surname('约翰'), '簡體只有名字的「约翰&玛莉」照舊不切');
$gen = pn_gen_simp_surnames();
if ($gen === null) {
    echo "  (這台沒有 PHP intl，略過簡體姓氏表重算比對；CI 有裝 intl 會跑)\n";
} else {
    ok($gen['single'] === PN_SURNAMES_SINGLE_SIMP, 'PN_SURNAMES_SINGLE_SIMP 跟 Transliterator 轉出來的一樣（不可手改）', $gen['single']);
    ok($gen['double'] === PN_SURNAMES_DOUBLE_SIMP, 'PN_SURNAMES_DOUBLE_SIMP 跟 Transliterator 轉出來的一樣（不可手改）', implode(',', $gen['double']));
    ok(($gen['org'] ?? null) === PN_ORG_SHORT_SIMP, 'PN_ORG_SHORT_SIMP 跟 Transliterator 轉出來的一樣（不可手改）', implode(',', (array) ($gen['org'] ?? [])));
}

// ── 3. 以姓氏字開頭的機構簡稱 ──
foreach (['宣道&文藝', '高點&文藝', '華神&文藝', '證主&宣道', '宣道會&文藝社', '宣道出版社&文藝'] as $in) {
    ok(count(pn_split_names($in)) === 1, "「{$in}」是機構，不可切開", json_encode(array_column(pn_split_names($in), 'name'), JSON_UNESCAPED_UNICODE));
}
// 小布 12/7 第二次審查：任一段整段是機構簡稱就不切，不論其他段長度
foreach (['華神&李小華', '宣道&李小華', '李小華&天道', '华神&李小华', '宣道&李小华', '王大明、華神、李小華', '王大明、华神、李小華'] as $in) {
    ok(count(pn_split_names($in)) === 1, "「{$in}」有一段是機構簡稱，不可切開", json_encode(array_column(pn_split_names($in), 'name'), JSON_UNESCAPED_UNICODE));
}
// 反例：不是整段等於機構簡稱的人名照切
foreach (['王明&李華' => ['王明', '李華'], '高明&文華' => ['高明', '文華'], '高明&文杰' => ['高明', '文杰'],
          '溫德&賀思德' => ['溫德', '賀思德'], '宣道華&李小華' => ['宣道華', '李小華'],
          '王大明、李小華' => ['王大明', '李小華'], '王大明；華神' => ['王大明', '華神']] as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "「{$in}」是人名，照切", '[' . implode('｜', $got) . ']');
}

// ── 4. 比對鍵去括號後撞號 ──
foreach ([
    '約翰 (John Piper)' => '約翰',
    '約 (John Piper)'   => '約 (John Piper)',       // 去掉剩一個字 → 照原值
    '編者 (John Smith)' => '編者 (John Smith)',     // 只剩角色字 → 照原值
    '譯 (John Smith)'   => '譯 (John Smith)',
] as $in => $want) {
    ok(pn_fuzzy_author($in) === $want, "比對用第一作者「{$in}」→「{$want}」", (string) pn_fuzzy_author($in));
}
ok(pn_fuzzy_paren_conflict('約翰 (John Piper)', '約翰 (John Stott)'), '「約翰 (John Piper)」vs「約翰 (John Stott)」是衝突');
ok(pn_fuzzy_paren_conflict("約翰 \u{FF08}John Piper\u{FF09}", '約翰 [John Stott]'), '全形括號、方括號也認');
ok(!pn_fuzzy_paren_conflict('約翰 (John Piper)', '約翰'), '只有一邊有英文名 → 不算衝突（戈登．費依那組要照合）');
ok(!pn_fuzzy_paren_conflict('戈登．費依 (Gordon D.Fee)', '戈登．費依 (Gordon D. Fee)'), '英文名只差空白、標點 → 不算衝突');
ok(!pn_fuzzy_paren_conflict('畢德生（Eugene H. Peterson）', '畢德生 (EugenePeterson)'), '只差中間名縮寫與空白 → 不算衝突（books_dev wdbook↔pctpress 實例）');
// 小布 12/7 第二次審查：逐字比（姓完全一樣；名一樣或一方縮寫；中間名縮寫不看；只有連寫才整串比）
foreach ([
    ['John Smith', 'John Smithson'], ['Douglas Moo', 'Douglas Mooney'], ['Mary Smith', 'Mary Smith-Jones'],
    ['Chen Ming', 'Chen Mingyang'], ['Jo', 'John Owen'], ['John Piper', 'John Pipers Smith'], ['John Piper', 'Jon Stott'],
    ['John Piper', 'Jane Piper'],
] as [$x, $y]) {
    ok(pn_fuzzy_paren_conflict("約翰 ({$x})", "約翰 ({$y})"), "「{$x}」vs「{$y}」不是同一人 → 衝突");
}
foreach ([
    ['Eugene H. Peterson', 'EugenePeterson'], ['Peterson, Eugene', 'Eugene Peterson'], ['Peterson, Eugene H.', 'Eugene Peterson'],
    ['Gordon D.Fee', 'Gordon D. Fee'], ['J. Smith', 'John Smith'], ['John A. Smith', 'John Smith'],
    ['Martin G. Abegg, Jr.', 'Martin Abegg'], ['John Smith & Mary Jones', 'J. Smith, Mary Jones'],
] as [$x, $y]) {
    ok(!pn_fuzzy_paren_conflict("約翰 ({$x})", "約翰 ({$y})"), "「{$x}」vs「{$y}」是同一人 → 不衝突");
}
ok(pn_fuzzy_paren_conflict('約翰 (John Smith & Mary Jones)', '約翰 (John Smith)'), '括號裡人數不一樣 → 衝突');
// 小布 12/7 第三次審查：頭銜、Jr./III、角色字、et al.、and 黏著別人、完整中間名不同 —— 這 10 組都是不同人
foreach ([
    ['John Smith Jr.', 'John Doe Jr.'], ['John Smith III', 'John Brown III'], ['Dr. Mary Smith', 'Dr. John Smith'],
    ['Rev. John Stott', 'Rev. James Stott'], ['John Smith et al.', 'John Doe et al.'],
    ['John Smith and Mary Jones', 'John Doe and Peter Jones'], ['John Smith, editor', 'Mary Smith, editor'],
    ['John Smith, ed.', 'Mary Smith, ed.'], ['edited by John Smith', 'edited by Mary Smith'],
    ['John Henry Smith', 'John Paul Smith'],
] as [$x, $y]) {
    ok(!pn_latin_same_person($x, $y), "「{$x}」vs「{$y}」不是同一人");
    ok(pn_fuzzy_paren_conflict("約翰 ({$x})", "約翰 ({$y})"), "括號「{$x}」vs「{$y}」→ 衝突");
}
// 洗掉頭銜、角色字之後是同一人的照算同一人
foreach ([
    ['J. Smith', 'John Smith'], ['Smith, John, Jr.', 'John Smith'], ['Eugene H. Peterson', 'EugenePeterson'],
    ['Dr. John Smith', 'John Smith'], ['John Smith, editor', 'John Smith'], ['edited by John Stott', 'Rev. John R. W. Stott'],
    ['John Henry Smith', 'John H. Smith'], ['John Henry Smith', 'John Smith'], ['John Smith III', 'John Smith'],
] as [$x, $y]) {
    ok(pn_latin_same_person($x, $y), "「{$x}」vs「{$y}」是同一人");
}
ok(!pn_fuzzy_paren_conflict('約翰 (John Smith and Mary Jones)', '約翰 (john smith and mary jones)'), '括號內容一模一樣（只差大小寫）→ 不算衝突');
ok(pn_latin_name_clean('John Smith and Mary Jones') === null && pn_latin_name_clean('John Smith et al. and X') === null,
   '洗完還黏著 and → null');
ok(!pn_fuzzy_paren_conflict('(美)約翰', '(英)約翰') && !pn_fuzzy_paren_conflict(null, '約翰 (John Stott)'), '中文括號、null 不算衝突');
ok((bool) preg_match('/isset\(\$fuzzyMap\[\$fk\]\)\s*&&\s*!pn_fuzzy_paren_conflict\(/', $imp),
   'import.php 模糊合併前先擋 pn_fuzzy_paren_conflict()');
ok(str_contains($imp, '$fuzzyWho[$fk] = $m[') && str_contains($imp, '$fuzzyWho[$k] = $first'),
   'import.php 每次寫 $fuzzyMap 都同步記第一作者（$fuzzyWho）');

// 小布 12/7 第四次審查（擋 21acf31）：輩分 Jr./Sr./II/III/IV、稱謂 Mr./Mrs./Ms./Miss 不可直接刪掉
// ★ 這一段只呼叫 21acf31 就有的函式（pn_latin_same_person／pn_fuzzy_paren_conflict／pn_split_names），
//   不引用新常數、新函式 —— 拿到舊版也能跑完，陰性對照才數得出確切失敗數
foreach ([
    ['Martin Luther King Jr.', 'Martin Luther King Sr.'], ['Martin Luther King, Jr.', 'Martin Luther King, Sr.'],
    ['King, Martin Luther, Jr.', 'King, Martin Luther, Sr.'],
    ['John Smith II', 'John Smith III'], ['Henry IV', 'Henry III'], ['Henry VIII', 'Henry VII'],
    ['Mrs. Howard Taylor', 'Howard Taylor'], ['Mrs. C. H. Spurgeon', 'C. H. Spurgeon'],
    ['Mr. Smith', 'Mrs. Smith'], ['Mr. John Smith', 'Mrs. John Smith'], ['Ms. Jane Smith', 'Mr. Jane Smith'],
    ['Miss Jane Smith', 'Mrs. Jane Smith'], ['Miss J. Smith', 'Mr. J. Smith'],
    ['JOHN SMITH JR', 'John Smith Sr.'], ['john smith jr', 'JOHN SMITH III'], ['MRS JOHN SMITH', 'John Smith'],
    ['Smith, Mrs. John', 'John Smith'], ['mr john smith', 'MISS JOHN SMITH'],
    ['Dr. Smith', 'Rev. Smith'], ['Smith', 'Prof. Smith'],
    ['Ed Smith', 'Ed Smithson'], ['John Bishop', 'John Pastor'], ['John Witherspoon', 'John Spoon'],
    ['Smith & Sons', 'Smith'],
] as [$x, $y]) {
    ok(!pn_latin_same_person($x, $y), "（第四次）「{$x}」vs「{$y}」不是同一人");
    ok(pn_fuzzy_paren_conflict("約翰 ({$x})", "約翰 ({$y})"), "（第四次）括號「{$x}」vs「{$y}」→ 衝突");
}
foreach ([
    ['J. Smith', 'John Smith'], ['Smith, John, Jr.', 'John Smith'], ['Eugene H. Peterson', 'EugenePeterson'],
    ['Dr. John Smith', 'John Smith'], ['edited by John Stott', 'Rev. John R. W. Stott'],
    ['Martin Luther King Jr.', 'Martin Luther King, Jr.'], ['JOHN SMITH JR', 'John Smith, Jr.'], ['John Smith JR.', 'John Smith'],
    ['Mrs. Howard Taylor', 'Mrs. H. Taylor'], ['Ms. Jane Smith', 'Miss Jane Smith'], ['Mr. John Smith', 'John Smith'],
    ['Ed Smith', 'Ed Smith'], ['Ed Smith', 'E. Smith'], ['John Bishop', 'J. Bishop'], ['Bishop, John', 'John Bishop'],
    ['Prof. John Pastor', 'John Pastor'], ['John Witherspoon', 'J. Witherspoon'], ['Sir John Smith', 'John Smith'],
    ['Henry VIII Tudor', 'Henry VIII Tudor'],
] as [$x, $y]) {
    ok(pn_latin_same_person($x, $y), "（第四次）「{$x}」vs「{$y}」是同一人");
}
// & 與頓號混用：其中一段是機構簡稱 → 整串不切
foreach (['王大明&李小華、華神', '王大明、李小華&華神', '華神、王大明&李小華', '王大明＆李小華、宣道'] as $in) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === [$in], "（第四次）「{$in}」含機構簡稱 → 整串不切", '[' . implode('｜', $got) . ']');
}
foreach (['王大明&李小華、陳小明' => ['王大明', '李小華', '陳小明'], '王大明、李小華&陳小明' => ['王大明', '李小華', '陳小明']] as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "（第四次）「{$in}」都是人名 → 照切", '[' . implode('｜', $got) . ']');
}

// 小布 ef91e0e 審查：& 與全形逗號／全形分號混用，其中一段是機構簡稱 → 跟頓號、半形逗號一樣整串不切
foreach (['王大明；李小華&華神', '王大明，李小華&華神', '王大明；李小華＆華神', '華神&李小華；王大明', '王大明，宣道&李小華',
          '王大明,李小華&華神'] as $in) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === [$in], "（ef91e0e）「{$in}」含機構簡稱 → 整串不切", '[' . implode('｜', $got) . ']');
}
// 直接呼叫 pn_split_amp_comma：段裡的全形逗號／分號也要切開看機構簡稱
foreach (['王大明&李小華，華神', '王大明&李小華；華神'] as $in) {
    $got = pn_split_amp_comma($in);
    ok($got === [$in], "（ef91e0e）pn_split_amp_comma「{$in}」含機構簡稱 → 不切", '[' . implode('｜', $got) . ']');
}
// 反例：都是人名照切；沒有 & 的全形分號／逗號照舊切（既有行為不變）
foreach (['王大明；李小華&陳小明' => ['王大明', '李小華', '陳小明'], '王大明，李小華&陳小明' => ['王大明', '李小華', '陳小明'],
          '王大明；華神' => ['王大明', '華神'], '王大明，華神' => ['王大明', '華神'],
          '王大明,李小華&陳小明' => ['王大明', '李小華', '陳小明'], '王大明;李小華' => ['王大明', '李小華']] as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "（ef91e0e）「{$in}」→ 照舊切", '[' . implode('｜', $got) . ']');
}

// 半形分號與 & 混用：跟全形分號一樣，含機構簡稱就整串不切
foreach (['王大明;李小華&華神', '王大明;李小華＆華神', '華神&李小華;王大明', '王大明; 宣道&李小華'] as $in) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === [$in], "（ef91e0e 半形分號）「{$in}」含機構簡稱 → 整串不切", '[' . implode('｜', $got) . ']');
}
$in = '王大明&李小華;華神';
$got = pn_split_amp_comma($in);
ok($got === [$in], "（ef91e0e 半形分號）pn_split_amp_comma「{$in}」含機構簡稱 → 不切", '[' . implode('｜', $got) . ']');
// 反例：半形分號串都是人名、或沒有 & → 照舊切
foreach (['王大明;李小華&陳小明' => ['王大明', '李小華', '陳小明'], '王大明;華神' => ['王大明', '華神'],
          '王大明;李小華;陳小明' => ['王大明', '李小華', '陳小明']] as $in => $want) {
    $got = array_column(pn_split_names($in), 'name');
    ok($got === $want, "（ef91e0e 半形分號）「{$in}」→ 照舊切", '[' . implode('｜', $got) . ']');
}

echo "\n== 角色標籤缺口（Asana 1221191309610784；小芯 12/5 實跑、正式站 12/16 盤點 67 筆） ==\n";
// [原字串, 期望人名（依序）, 期望角色（依序，null＝不檢查）]
$labelCases = [
    // 1 「繪者：」在中間（全形空白後面）要切
    ["寇紹恩\u{3000}繪者： Pingi（林立平）", ['寇紹恩', 'Pingi（林立平）'], [null, 'illustrator']],
    // 2 開頭就是「繪者：」→ 剝掉，角色是繪者（正式站 5 筆被掛在 translator）
    ['繪者：王小明', ['王小明'], ['illustrator']],
    // 3 「原著：」當前綴要剝
    ['原著：露意莎.梅.奧爾柯特', ['露意莎.梅.奧爾柯特'], ['author']],
    // 4 切完不留直線符號
    ['薄玉珍 | 譯者：肖濤', ['薄玉珍', '肖濤'], [null, 'translator']],
];
foreach ($labelCases as [$in, $wantNames, $wantRoles]) {
    $got = pn_split_names($in);
    $names = array_column($got, 'name');
    ok($names === $wantNames, "切「{$in}」應得 [" . implode('｜', $wantNames) . ']', '[' . implode('｜', $names) . ']');
    foreach ($wantRoles as $i => $r) {
        if ($r === null) continue;
        ok(($got[$i]['role'] ?? null) === $r, "「{$in}」第 " . ($i + 1) . " 人角色應為 {$r}", var_export($got[$i]['role'] ?? null, true));
    }
}
// 5 「原文作者：」不能黏在人名裡；後面的譯者照切
//   ★ 「吉姆．歌珥」與「James W. Goll」是同一人（原文名），要拆成兩人還是併成「吉姆．歌珥（James W. Goll）」，留待審查決定，這裡只測缺陷本身
$got = pn_split_names("吉姆．歌珥\u{3000}原文作者： James W. Goll\u{3000}譯者： 劉如菁");
ok(!array_filter(array_column($got, 'name'), fn($n) => mb_strpos($n, '原文作者') !== false),
   '「原文作者：」不可留在人名裡', '[' . implode('｜', array_column($got, 'name')) . ']');
ok(in_array(['劉如菁', 'translator'], array_map(fn($r) => [$r['name'], $r['role']], $got), true), '劉如菁 應為譯者');
// 6 「出版社：」以後整段丟掉，前面的譯者照切
$got = pn_split_names('提摩太‧凱勒&凱西‧凱勒 (Timothy Keller&Kathy Keller)譯者： 楊淑智出版社： 希望之聲');
ok(!array_filter(array_column($got, 'name'), fn($n) => mb_strpos($n, '出版社') !== false),
   '「出版社：」以後不可留在人名裡', '[' . implode('｜', array_column($got, 'name')) . ']');
ok(in_array(['楊淑智', 'translator'], array_map(fn($r) => [$r['name'], $r['role']], $got), true), '楊淑智 應為譯者',
   '[' . implode('｜', array_map(fn($r) => $r['name'] . '/' . var_export($r['role'], true), $got)) . ']');
// 7 只有角色標籤、沒有人名 → 不建人（正式站 #53799「譯者：」）
$got = pn_split_names('譯者：');
ok($got === [], '「譯者：」不可建成人', '[' . implode('｜', array_column($got, 'name')) . ']');

echo "\n== 角色標籤缺口 第二輪（正式站 70 筆實跑後剩下的形狀） ==\n";
$labelCases2 = [
    // 8 標籤緊黏英文字母（正式站 43417、43457）
    ['Ed Silvoso譯者： 連皓晴', ['Ed Silvoso', '連皓晴'], [null, 'translator']],
    // 9 全形直線當分隔（48214）
    ['拿添．勒沙｜譯者：區可茵', ['拿添．勒沙', '區可茵'], [null, 'translator']],
    // 10 標籤包在括號裡（53210、49075）
    ['黃安榮（編者：李芷晴）', ['黃安榮', '李芷晴'], [null, 'editor']],
    ["溫慧汶\n（繪圖：吳景霖）", ['溫慧汶', '吳景霖'], [null, 'illustrator']],
    // 11 換行後接「中文版主編：」（48943）
    ["蒙加里（Gary Moon）\n中文版主編：李耀全", ['蒙加里（Gary Moon）', '李耀全'], [null, 'editor']],
];
foreach ($labelCases2 as [$in, $wantNames, $wantRoles]) {
    $got = pn_split_names($in);
    $names = array_column($got, 'name');
    ok($names === $wantNames, "切「{$in}」應得 [" . implode('｜', $wantNames) . ']', '[' . implode('｜', $names) . ']');
    foreach ($wantRoles as $i => $r) {
        if ($r === null) continue;
        ok(($got[$i]['role'] ?? null) === $r, "「{$in}」第 " . ($i + 1) . " 人角色應為 {$r}", var_export($got[$i]['role'] ?? null, true));
    }
}
// 12 「作繪者:」＝作者兼繪者，同一人掛兩個角色（45523）
$got = pn_split_names('作繪者:潔西莎.貝格利');
ok(array_values(array_unique(array_column($got, 'name'))) === ['潔西莎.貝格利'], '「作繪者:」只剩人名',
   '[' . implode('｜', array_column($got, 'name')) . ']');
$roles = array_column($got, 'role'); sort($roles);
ok($roles === ['author', 'illustrator'], '「作繪者:」應掛作者＋繪者', '[' . implode('｜', array_map(fn($r) => var_export($r, true), $roles)) . ']');
// 防誤傷：中間的直線／括號不是標籤時不能切
// （括號裡沒有冒號＝不是標籤；中間的直線後面沒接角色詞＝不切。期望值是 12/16 修改前的實際行為）
foreach (['王小明｜李四' => ['王小明｜李四'], '吳國傑（主編）' => ['吳國傑（主編）'], '王小明（Wang）' => ['王小明（Wang）']] as $in => $want) {
    $names = array_column(pn_split_names($in), 'name');
    ok($names === $want, "防誤傷：「{$in}」應維持 [" . implode('｜', $want) . ']', '[' . implode('｜', $names) . ']');
}

echo "\n== 33. 小布 12/18 審查（PR #63 aa5fb93）：原文作者併入前一位作者、作繪者在中間也要切 ==\n";
// 擋項 1：「原文作者：」後面的原文名併進前一位作者，寫成「中文名（原文名）」（同「蒙加里（Gary Moon）」）
$rows = fn($in) => array_map(fn($r) => [$r['name'], $r['role']], pn_split_names($in));
$names = fn($in) => array_column(pn_split_names($in), 'name');
$got = $names("吉姆．歌珥\u{3000}原文作者： James W. Goll\u{3000}譯者： 劉如菁");
ok($got === ['吉姆．歌珥（James W. Goll）', '劉如菁'], '原文作者併入前一位作者（全形空白寫法）', '[' . implode('｜', $got) . ']');
ok(in_array(['劉如菁', 'translator'], $rows("吉姆．歌珥\u{3000}原文作者： James W. Goll\u{3000}譯者： 劉如菁"), true), '併完後面的譯者照舊是 translator');
$got = $names('黃安榮（原文作者：James W. Goll）');
ok($got === ['黃安榮（James W. Goll）'], '原文作者併入前一位作者（括號寫法）', '[' . implode('｜', $got) . ']');
//   前面沒有可併的人 → 單獨成列、角色 author
$got = $rows('原文作者：James W. Goll');
ok($got === [['James W. Goll', 'author']], '前面沒有人 → 原文名單獨成列', json_encode($got, JSON_UNESCAPED_UNICODE));
//   前面是譯者（不是作者）→ 不可以併到譯者身上
$got = $names("譯者：李四\u{3000}原文作者： James W. Goll");
ok($got === ['李四', 'James W. Goll'], '前面是譯者 → 不併、原文名單獨成列', '[' . implode('｜', $got) . ']');
// 擋項 2：「作繪者」在字串中間也要切，而且兩個角色都要掛上
foreach (["王小明\u{3000}作繪者:李四", '王小明、作繪者：李四'] as $in) {
    $got = $rows($in);
    ok($got === [['王小明', null], ['李四', 'author'], ['李四', 'illustrator']], "「{$in}」→ 李四作者兼繪者",
       json_encode($got, JSON_UNESCAPED_UNICODE));
}

// ─────────────────────────────────────────────────────────────
echo "\n== 34. 小霏 12/20 看 PR #63 dry-run（正式庫 12/20 副本）：原文名一對一、credit 只留中文、(文)(圖)、轉碼錯誤、同人兩列 ==\n";
$pn = fn (string $raw) => array_map(fn ($o) => $o['name'] . '|' . ($o['role'] ?? '-'), pn_split_names($raw));
$cr = fn (string $raw) => array_map(fn ($o) => $o['credit'], pn_split_names($raw));

// 1. 原文名數量 = 前面作者數量 → 照順序一對一併（#41935、#42046 原本全併到最後一位）
$got = $pn('馬克．尉克勒, 崔洛逖．尉克勒．卡耶姆 原文作者： Mark Virkler, Charity Virkler Kayemb 譯者： 高倢');
ok($got === ['馬克．尉克勒（Mark Virkler）|-', '崔洛逖．尉克勒．卡耶姆（Charity Virkler Kayemb）|-', '高倢|translator'],
   '#41935 兩位作者兩個原文名照順序配', json_encode($got, JSON_UNESCAPED_UNICODE));
$got = $pn("卜睿納, 蒲理查 原文作者： Bob Briner , Ray Pritchard\n譯者： 劉如菁");
ok($got === ['卜睿納（Bob Briner）|-', '蒲理查（Ray Pritchard）|-', '劉如菁|translator'],
   '#42046 兩位作者兩個原文名照順序配', json_encode($got, JSON_UNESCAPED_UNICODE));
// 對照：數量對不起來 → 原文名整段不併也不建，中文名照建
$got = $pn('王小明, 李四 原文作者： John Wang');
ok($got === ['王小明|-', '李四|-'], '兩位作者一個原文名：不併、原文名不建', json_encode($got, JSON_UNESCAPED_UNICODE));
$got = $pn('王小明 原文作者： John Wang, Mary Lee 譯者： 張三');
ok($got === ['王小明|-', '張三|translator'], '一位作者兩個原文名：不併、原文名不建', json_encode($got, JSON_UNESCAPED_UNICODE));
// 對照：前面是譯者（不是作者）→ 照舊單獨成列
$got = $pn('譯者： 張三 原文作者： John Wang');
ok(in_array('John Wang|author', $got, true) && in_array('張三|translator', $got, true), '前面是譯者：原文作者照舊單獨成列', json_encode($got, JSON_UNESCAPED_UNICODE));
// 一位對一位（小布 12/18 那條）不變
ok($pn('吉姆．歌珥　原文作者： James W. Goll　譯者： 劉如菁') === ['吉姆．歌珥（James W. Goll）|-', '劉如菁|translator'], '一位對一位照舊併');

// 2. credit 只放中文名（不含原文名、不含「原文作者：」）
ok($cr('吉姆．歌珥　原文作者： James W. Goll　譯者： 劉如菁')[0] === '吉姆．歌珥', '併入列 credit 只有中文名');
$got = $cr('桑蒂．菲德翰（Shaunti Feldhahn） , 傑夫．菲德翰（Jeff Feldhahn）');
ok($got === ['桑蒂．菲德翰', '傑夫．菲德翰'], '#45958 原本就寫「中文（English）」的 credit 也只留中文', json_encode($got, JSON_UNESCAPED_UNICODE));
ok($cr('主編：貝內爾（David Benner）')[0] === '主編：貝內爾', '#69254 credit 拿掉英文括號、角色標籤留著');
ok(pn_credit_drop_latin('王小明（譯）') === '王小明（譯）', '角色括號不是原文名，不拿掉');
ok(pn_credit_drop_latin('Gary Moon') === 'Gary Moon', '整串英文沒有括號 → 不動');

// 5. (文)/(圖) 是角色標記（#46259）
$got = $pn('蘇緋雲(文),林翠君(圖)');
ok($got === ['蘇緋雲|author', '林翠君|illustrator'], '#46259 (文)(圖) 拿掉、各掛一個角色', json_encode($got, JSON_UNESCAPED_UNICODE));
ok($pn('王小明（圖）') === ['王小明|illustrator'], '全形括號也算');
ok($pn('文心蘭') === ['文心蘭|-'], '名字裡的「文」不動');

// 4. 轉碼錯誤不建人（#81512「文：酗硉寣A」；正式庫 12/20 掃到 9 筆都是這種）
$r = pn_split_names('文：酗硉寣A圖：薛慧瑩');
ok($r[0]['hold'] !== [] && $r[1]['name'] === '薛慧瑩' && $r[1]['role'] === 'illustrator', '#81512 亂碼那段 hold、繪者照建', json_encode($r, JSON_UNESCAPED_UNICODE));
ok(pn_looks_mojibake('程秘M') && pn_looks_mojibake('蘇克.趙鬫X'), '中文黏一個大寫字母結尾 → 疑似轉碼錯誤');
ok(!pn_looks_mojibake('懶鬼漫畫部同事s') && !pn_looks_mojibake('懶鬼KK') && !pn_looks_mojibake('王小明'), '小寫、兩個字母、純中文都不算');

// 6. 同一本書同一人兩種寫法、兩個角色（#69254）→ 只留原文有標角色的那一列
$w = [
    "貝內爾\tauthor"                  => ['name' => '貝內爾', 'role' => 'author', 'explicit' => false, 'hold' => false],
    "貝內爾（David Benner）\teditor"   => ['name' => '貝內爾（David Benner）', 'role' => 'editor', 'explicit' => true, 'hold' => false],
    "克萊布\tauthor"                  => ['name' => '克萊布', 'role' => 'author', 'explicit' => false, 'hold' => false],
];
ok(array_keys(pn_drop_unlabeled_dupes($w)) === ["貝內爾（David Benner）\teditor", "克萊布\tauthor"], '#69254 沒標角色的「貝內爾」拿掉，主編那列留著');
// 對照：名字完全一樣的兩個角色是真的兼兩職（「Emily Rand 繪者：Emily Rand」）→ 不動
$w = [
    "Emily Rand\tauthor"      => ['name' => 'Emily Rand', 'role' => 'author', 'explicit' => false, 'hold' => false],
    "Emily Rand\tillustrator" => ['name' => 'Emily Rand', 'role' => 'illustrator', 'explicit' => true, 'hold' => false],
];
ok(count(pn_drop_unlabeled_dupes($w)) === 2, '同名兩個角色（作者兼繪者）兩列都留');
// 對照：兩邊都沒標角色 → 不動（不知道哪個對）
$w = [
    "史考特\tauthor"                => ['name' => '史考特', 'role' => 'author', 'explicit' => false, 'hold' => false],
    "史考特（Scott Aniol）\teditor" => ['name' => '史考特（Scott Aniol）', 'role' => 'editor', 'explicit' => false, 'hold' => false],
];
ok(count(pn_drop_unlabeled_dupes($w)) === 2, '兩邊都沒標角色 → 都留');
// 對照：沒標的那列角色，原文也有標過（某來源「溫德著」＝作者）→ 留著，只拿掉原文沒標過的角色
$w = [
    "溫德（Ralph D. Winter）\tauthor" => ['name' => '溫德（Ralph D. Winter）', 'role' => 'author', 'explicit' => false, 'hold' => false],
    "溫德\tauthor"                  => ['name' => '溫德', 'role' => 'author', 'explicit' => true, 'hold' => false],
    "溫德\teditor"                  => ['name' => '溫德', 'role' => 'editor', 'explicit' => true, 'hold' => false],
];
ok(count(pn_drop_unlabeled_dupes($w)) === 3, '原文也標過作者 → 沒標的作者列留著');

echo "\n== 35. 小雙 12/20 跨模型審 PR #63 v3（9ccbcf2）：兩個擋項＋兩個非擋項 ==\n";
$names = fn ($raw) => array_map(fn ($a) => $a['name'], pn_split_names($raw));
// 擋項一 1：跨來源覆寫 explicit（#42157）。前一個來源「溫德&賀斯德著」標過作者，後一個來源沒標 → 還是算有標
$w = [];
foreach (pn_split_names('溫德著') as $a) $w = pn_want_add($w, $a, 'author', false);
foreach (pn_split_names('溫德') as $a) $w = pn_want_add($w, $a, 'author', false);
ok($w["溫德\tauthor"]['explicit'] === true, '前面來源標過作者，後面來源沒標，explicit 不會被洗回 false');
foreach (pn_split_names('溫德（Ralph D. Winter）') as $a) $w = pn_want_add($w, $a, 'author', false);
foreach (pn_split_names('主編：溫德') as $a) $w = pn_want_add($w, $a, 'author', false);
ok(isset(pn_drop_unlabeled_dupes($w)["溫德（Ralph D. Winter）\tauthor"]), '#42157 溫德（Ralph D. Winter）作者列留著（作者原文標過）');
// 對照：反過來的順序（先沒標、後標）也一樣
$w2 = [];
foreach (pn_split_names('溫德') as $a) $w2 = pn_want_add($w2, $a, 'author', false);
foreach (pn_split_names('溫德著') as $a) $w2 = pn_want_add($w2, $a, 'author', false);
ok($w2["溫德\tauthor"]['explicit'] === true, '先沒標、後標 → 有標');
// 擋項一 2：繪者欄本身就是角色欄，沒寫「繪者：」也算有標
$w = [];
foreach (pn_split_names('王小明著') as $a) $w = pn_want_add($w, $a, 'author', false);
foreach (pn_split_names('王小明（John Wang）') as $a) $w = pn_want_add($w, $a, 'illustrator', true);
$kept = pn_drop_unlabeled_dupes($w);
ok(isset($kept["王小明\tauthor"], $kept["王小明（John Wang）\tillustrator"]), '小雙反例：作者欄「王小明著」＋繪者欄「王小明（John Wang）」→ 兩列都留');
// 對照：作者欄沒標的那列，照舊可以被拿掉（#69254 的規則不變）
$w = [];
foreach (pn_split_names('貝內爾') as $a) $w = pn_want_add($w, $a, 'author', false);
foreach (pn_split_names('主編：貝內爾（David Benner）') as $a) $w = pn_want_add($w, $a, 'author', false);
ok(array_keys(pn_drop_unlabeled_dupes($w)) === ["貝內爾（David Benner）\teditor"], '#69254 作者欄沒標的「貝內爾」照舊拿掉');

// 擋項二 1：原文名併入要過守衛
ok($names('吉姆．歌珥 原文作者： James W. Goll出版社： 校園書房出版社') === ['吉姆．歌珥（James W. Goll）'], '原文名黏著書目尾巴：剪掉尾巴再併');
ok($names('王小明（John Wang） 原文作者： John Wang') === ['王小明（John Wang）'], '已經有英文括號就不再加一次');
ok($names('賽斯 & 蘿倫達爾 原文作者： Seth & Lauren Dahl') === ['賽斯 & 蘿倫達爾'], '#46292 併完超過長度 → 不併，只留中文名（不建 29 字的名字）');
ok($names('王小明 原文作者： John/Wang') === ['王小明'], '原文名有斜線 → 不併');
ok(pn_merge_orig_name('王小明', '(John Wang') === null && pn_merge_orig_name('王小明', 'John Wang)') === null, '原文名括號不成對 → 不併（整段層級的括號檢查擋不到時的第二道）');
ok(pn_merge_orig_name('王小明', 'John Wang.') === null, '原文名結尾是標點 → 不併');
ok(pn_merge_orig_name('王小明', 'John and Mary Wang') === null, '原文名是兩個人（and）→ 不併');
ok(pn_merge_orig_name('崔洛逖．尉克勒．卡耶姆', 'Charity Virkler Kayemb') === '崔洛逖．尉克勒．卡耶姆（Charity Virkler Kayemb）', '#41935 併完超過 25 字照樣併（長度只看原文名）');
// 擋項二 2：頓號／全形逗號／分號分隔的原文名
ok($names('馬克．尉克勒、崔洛逖 原文作者： Mark Virkler、Charity Kayemb') === ['馬克．尉克勒（Mark Virkler）', '崔洛逖（Charity Kayemb）'], '頓號分隔：兩位都配上，第二位不會變成獨立作者');
ok($names('馬克．尉克勒，崔洛逖 原文作者： Mark Virkler，Charity Kayemb') === ['馬克．尉克勒（Mark Virkler）', '崔洛逖（Charity Kayemb）'], '全形逗號分隔也一樣');
ok($names('馬克．尉克勒、崔洛逖 原文作者： Mark Virkler、Charity Kayemb、Peter Pan') === ['馬克．尉克勒', '崔洛逖'], '數量對不起來 → 原文名整組不併也不建');
// 對照：前面沒有作者時，後面的拉丁名照舊是獨立的人（不能被當成原文名吃掉）
ok($names('譯者：林小美、John Wang') === ['林小美', 'John Wang'], '前面不是作者：拉丁名照舊是獨立的人');
ok($names('John Smith、Mary Lee') === ['John Smith', 'Mary Lee'], '一般英文名單不受影響');

// 非擋項 1：一個中文字＋大寫字母是真筆名，不 hold
ok(pn_split_names('阿Q')[0]['hold'] === [], '「阿Q」不算轉碼錯誤');
ok(pn_split_names('老K')[0]['hold'] === [], '「老K」不算轉碼錯誤');
ok(pn_split_names('酗硉寣A')[0]['hold'] !== [], '「酗硉寣A」照舊 hold');
// 非擋項 2：hold 時整段照原值（含 (文)），角色不給
$h = pn_split_names('酗硉寣A(文)')[0];
ok($h['name'] === '酗硉寣A(文)' && $h['role'] === null && $h['credit'] === '酗硉寣A(文)' && $h['hold'] !== [], 'hold 時名字、credit 都是原字串，角色 null');
$h2 = pn_split_names('文：酗硉寣A')[0];
ok($h2['role'] === null && $h2['hold'] !== [], '開頭有角色標籤（文：）但 hold → 角色還是 null（#81512 形狀）', json_encode($h2, JSON_UNESCAPED_UNICODE));
$ok2 = pn_split_names('林翠君(圖)')[0];
ok($ok2['name'] === '林翠君' && $ok2['role'] === 'illustrator', '對照：沒 hold 的 (圖) 照舊轉成繪者');

// 合併作者時的舊網址轉址 SQL
$rs = explode("\n", rtrim(pn_redirect_sql(41741, 21094)));
ok(count($rs) === 2 && $rs[0] === 'UPDATE person_redirects SET new_person_id = 21094 WHERE new_person_id = 41741;', '先把指向被併者的舊轉址改指保留的那位（不留鏈）', $rs[0]);
ok(str_starts_with($rs[1], "INSERT INTO person_redirects (old_person_id, new_person_id, reason) VALUES (41741, 21094, 'merge') ON DUPLICATE KEY UPDATE"), '再記 舊 → 保留', $rs[1]);
foreach ([[5, 5], [0, 5], [5, 0]] as [$a, $b]) {
    try { pn_redirect_sql($a, $b); $threw = false; } catch (InvalidArgumentException $ex) { $threw = true; }
    ok($threw, "編號不對（{$a} → {$b}）就丟例外，不產 SQL");
}

echo "\n────────────────────────────\n";
echo ($fail === 0 ? "全綠:{$pass} 項通過\n" : "**{$fail} 項失敗**(通過 {$pass})\n");
exit($fail === 0 ? 0 : 1);
