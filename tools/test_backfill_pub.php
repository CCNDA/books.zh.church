<?php
declare(strict_types=1);
/**
 * backfill_pub_from_extra.php 的取值規則（不連資料庫）：php tools/test_backfill_pub.php
 * 要跟修好後的 import.php map_record() 同一條路（Asana 1221840943266840）。
 */
require __DIR__ . '/backfill_pub_from_extra.php';

$ok = $bad = 0;
function t(string $name, bool $cond, string $info = ''): void { global $ok, $bad; if ($cond) { $ok++; echo "  ✓ $name\n"; } else { $bad++; echo "  ✗ $name $info\n"; } }

$pubMap = ['校園書房' => 1, '福音證主協會' => 2];
[$p, $b, $e] = bf_values(['publisher_raw' => '啟示', 'pub_date' => '2021-07'], $pubMap);
t('cciusa 形狀：publisher_raw／pub_date 讀得到', $p === '啟示' && $e !== null && $b !== null, json_encode([$p, $b, $e], JSON_UNESCAPED_UNICODE));
[$p2, $b2, $e2] = bf_values(['publisher' => '啟示', 'publish_date' => '2021-07'], $pubMap);
t('跟正式欄位名算出來一模一樣', [$p, $b, $e] === [$p2, $b2, $e2]);
[$p] = bf_values(['publisher' => '天道書樓', 'publisher_raw' => 'Tien Dao'], $pubMap);
t('兩個都有用正式欄位', $p === '天道書樓');
[$p] = bf_values(['publisher_raw' => '群言出版社 出版時間 : 2014-01'], $pubMap);
t('出版社尾巴照樣剝', $p === '群言出版社', (string) $p);
[$p] = bf_values(['publisher_raw' => '某個站上沒有的出版社', 'needs_zh_title' => true], $pubMap);
t('needs_zh_title＋站上沒有 → 不掛', $p === null);
[$p] = bf_values(['publisher_raw' => '福音證主協會', 'needs_zh_title' => true], $pubMap);
t('needs_zh_title＋站上有 → 掛', $p === '福音證主協會');
[$p, $b, $e] = bf_values(['title' => 'x'], $pubMap);
t('原始紀錄什麼都沒有 → 全 null', $p === null && $b === null && $e === null);
[$p] = bf_values(['publisher_raw' => '出版社：'], $pubMap);
t('純標籤殘值當空', $p === null);
[$p] = bf_values(['publisher_raw' => str_repeat('長', 150)], $pubMap);
t('截到 100 字', mb_strlen((string) $p) === 100);

// --map 對照表(小霏 12/26 核過的 163 家)
$idName = [1 => '校園書房', 2 => '福音證主協會', 2747 => '香港基督徒學生福音團契（FES）'];
$m = bf_load_map(['基督徒學生福音團契FES' => ['id' => 2747], '漢語聖經' => ['new' => ' 漢語聖經協會 '], '陳達' => ['empty' => true]], $idName);
t('對照表 id → 該出版社名稱', $m['基督徒學生福音團契FES'] === '香港基督徒學生福音團契（FES）');
t('對照表 new → 新建全名(去空白)', $m['漢語聖經'] === '漢語聖經協會');
t('對照表 empty → null', array_key_exists('陳達', $m) && $m['陳達'] === null);
$threw = function (array $j) use ($idName): bool { try { bf_load_map($j, $idName); return false; } catch (InvalidArgumentException $e) { return true; } };
t('對照表 id 不存在 → 停', $threw(['x' => ['id' => 99999]]));
t('對照表 id 是字串 → 停', $threw(['x' => ['id' => '2747']]));
t('對照表兩個鍵 → 停', $threw(['x' => ['id' => 1, 'new' => 'y']]));
t('對照表空 new → 停', $threw(['x' => ['new' => '  ']]));
t('對照表 empty 不是 true → 停', $threw(['x' => ['empty' => 1]]));
t('照表掛既有', bf_resolve_pub('基督徒學生福音團契FES', $m, true, $pubMap) === ['香港基督徒學生福音團契（FES）', false]);
t('照表新建(即使只掛既有)', bf_resolve_pub('漢語聖經', $m, true, $pubMap) === ['漢語聖經協會', false]);
t('照表留空 → 不掛、不算略過', bf_resolve_pub('陳達', $m, true, $pubMap) === [null, false]);
t('表外、站上有同名 → 掛', bf_resolve_pub('校園書房', $m, true, $pubMap) === ['校園書房', false]);
t('表外、站上沒有 → 略過', bf_resolve_pub('新名字', $m, true, $pubMap) === [null, true]);
t('沒有對照表、不限既有 → 原名', bf_resolve_pub('新名字', null, false, $pubMap) === ['新名字', false]);
t('沒有出版社 → null', bf_resolve_pub(null, $m, true, $pubMap) === [null, false]);

// --map 與 --only-existing-publishers 互斥(大沈 12/26):在連資料庫之前就 exit 2,什麼都沒做
$cli = function (string $args): array {
    $out = []; $rc = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/backfill_pub_from_extra.php') . ' ' . $args . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
[$rc, $out] = $cli('--source=cciusa --map=/nonexistent.json --only-existing-publishers');
t('--map＋--only-existing-publishers 一起給 → exit 2', $rc === 2 && strpos($out, '不能一起用') !== false, "rc={$rc} {$out}");
[$rc, $out] = $cli('--source=cciusa --only-existing-publishers --map=/nonexistent.json --commit');
t('順序對調＋--commit 也一樣擋', $rc === 2 && strpos($out, '不能一起用') !== false, "rc={$rc}");

echo "\n通過 {$ok}、失敗 {$bad}\n";
exit($bad ? 1 : 0);
