<?php
declare(strict_types=1);

/**
 * 手機版首頁書卡不能撐出橫向捲動（Asana 1221829584112636 介面改善）。不連資料庫、不連網路，CI 每次跑。
 * 用法：php tools/test_card_overflow.php
 * 2026-12-25 實測：簡介有很長的網址時，手機 390px 寬整頁變 412px。三條規則缺一條就會回來：
 * 書卡 min-width:0、書名／簡介 overflow-wrap:anywhere、手機版 grid 欄位 minmax(0,1fr)（1fr 的最小值是內容寬）。
 */
$css = (string) file_get_contents(dirname(__DIR__) . '/public/index.html');
$pass = 0; $fail = 0;
function ok(bool $c, string $label): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS {$label}\n"; } else { $fail++; echo "  FAIL {$label}\n"; } }

ok((bool) preg_match('/\.book\s*\{[^}]*min-width\s*:\s*0/', $css), '.book 有 min-width:0');
ok((bool) preg_match('/\.bt\s*,\s*\.bsum\s*\{[^}]*overflow-wrap\s*:\s*anywhere/', $css), '.bt、.bsum 有 overflow-wrap:anywhere');
$m = [];
preg_match('/@media\s*\(max-width:\s*640px\)\s*\{(.*?)\n\}/s', $css, $m);
$mobile = $m[1] ?? '';
ok($mobile !== '', '找得到手機版 @media (max-width:640px) 區塊');
ok((bool) preg_match('/\.grid\s*\{[^}]*grid-template-columns\s*:\s*minmax\(\s*0\s*,\s*1fr\s*\)/', $mobile), '手機版 .grid 欄位是 minmax(0,1fr)');
ok(!preg_match('/\.grid\s*\{[^}]*grid-template-columns\s*:\s*1fr\s*[;}]/', $mobile), '手機版沒有留著舊的 grid-template-columns:1fr');

echo "\n通過 {$pass}，失敗 {$fail}\n";
exit($fail === 0 ? 0 : 1);
