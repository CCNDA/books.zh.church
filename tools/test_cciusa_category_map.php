<?php
declare(strict_types=1);
/** 休士頓證主分類對照表、單獨指定名單的內容（不連資料庫）：php tools/test_cciusa_category_map.php [資料夾]（Asana 1221840698953596） */
$dir = $argv[1] ?? __DIR__;
$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }
function rows(string $f): array { $o = []; foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) if ($l[0] !== '#') $o[] = explode("\t", $l); return $o; }

$rows = rows("$dir/cciusa_category_map.tsv");
$by = array_column($rows, null, 1);
t('47 列、每列 5 欄', count($rows) === 47 && array_values(array_unique(array_map('count', $rows))) === [5], (string) count($rows));
t('編號、官網分類都不重複', count(array_unique(array_column($rows, 0))) === 47 && count($by) === 47);
t('編號、優先序是數字，最後一欄只有 0／1', !array_filter($rows, fn($r) => !ctype_digit($r[0]) || !ctype_digit($r[3]) || !in_array($r[4], ['0', '1'], true)));
t('小霏 1/2 改的三題', $by['兒童圖書/聖經故事'][2] === '青少年家庭' && $by['講道/講章集/教育'][2] === '門徒造就' && $by['百寶書小冊子'][2] === '福音');
t('只有格式或語言的三類不對照', $by['電子書'][2] === '' && $by['小冊子'][2] === '' && $by['英文書'][2] === '');
$flag = array_column(array_filter($rows, fn($r) => $r[4] === '1'), 1, 0);
ksort($flag);
t('可能不是書的剛好是 89、91、181 三類', $flag === [89 => '月曆日曆/記事本/其他', 91 => '金句卡/紅包/文具', 181 => '月曆日曆/記事本'], json_encode($flag, JSON_UNESCAPED_UNICODE));

$fix = rows("$dir/cciusa_book_overrides.tsv");
$f = array_column($fix, null, 0);
$names = array_unique(array_column($rows, 2));
t('單獨指定 16 本、每列 5 欄、書號不重複', count($fix) === 16 && count($f) === 16 && array_values(array_unique(array_map('count', $fix))) === [5], (string) count($fix));
t('都有書名，分類是站內有用到的，最後一欄只有 0／1', !array_filter($fix, fn($r) => !ctype_digit($r[0]) || $r[1] === '' || !in_array($r[2], $names, true) || !in_array($r[3], ['0', '1'], true)));
$want = ['107477' => '靈修', '107485' => '靈修', '107676' => '靈修', '107978' => '靈修', '107483' => '神學', '107484' => '神學', '107491' => '神學', '107675' => '神學', '107960' => '神學', '108035' => '聖經研究', '107490' => '教會復興', '107855' => '青少年家庭', '107856' => '青少年家庭'];
$got = array_map(fn($r) => $r[2], array_filter($f, fn($r) => $r[3] === '0'));
ksort($want); ksort($got);
t('小霏指定的 13 本分類', $got === $want, json_encode($got, JSON_UNESCAPED_UNICODE));
$down = array_map('strval', array_keys(array_filter($f, fn($r) => $r[3] === '1')));
sort($down);
t('下架名單剛好 3 本', $down === ['107419', '107911', '107966'], implode(',', $down));
echo "\n通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
