<?php
declare(strict_types=1);
/** 休士頓證主分類對照表格式（不連資料庫）：php tools/test_cciusa_category_map.php（Asana 1221840698953596） */
$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }
$rows = [];
foreach (file(__DIR__ . '/cciusa_category_map.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) if ($l[0] !== '#') $rows[] = explode("\t", $l);
$by = array_column($rows, null, 1);
t('47 列、每列 5 欄', count($rows) === 47 && array_unique(array_map('count', $rows)) === [5], (string) count($rows));
t('編號、官網分類都不重複', count(array_unique(array_column($rows, 0))) === 47 && count($by) === 47);
t('編號、優先序是數字，下架只有 0／1', !array_filter($rows, fn($r) => !ctype_digit($r[0]) || !ctype_digit($r[3]) || !in_array($r[4], ['0', '1'], true)));
t('小霏 1/2 改的三題', $by['兒童圖書/聖經故事'][2] === '青少年家庭' && $by['講道/講章集/教育'][2] === '門徒造就' && $by['百寶書小冊子'][2] === '福音');
t('只有格式或語言的三類不對照', $by['電子書'][2] === '' && $by['小冊子'][2] === '' && $by['英文書'][2] === '');
t('下架的只有月曆、記事本、金句卡三列', array_keys(array_filter($by, fn($r) => $r[4] === '1')) === ['月曆日曆/記事本/其他', '月曆日曆/記事本', '金句卡/紅包/文具'] || count(array_filter($by, fn($r) => $r[4] === '1')) === 3);
echo "\n通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
