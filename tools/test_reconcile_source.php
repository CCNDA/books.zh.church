<?php
declare(strict_types=1);
// tools/lib_reconcile.php 的比對規則（不連資料庫、不連網路）。用法：php tools/test_reconcile_source.php（全過 exit 0）
require __DIR__ . '/lib_reconcile.php';

$fails = 0;
function ok(string $name, bool $cond): void { global $fails; $fails += $cond ? 0 : 1; echo ($cond ? 'OK  ' : 'NG  ') . $name . "\n"; }
function jsonl(array $rows): string { $p = tempnam(sys_get_temp_dir(), 'rc'); file_put_contents($p, implode("\n", array_map(fn($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows)) . "\n"); return $p; }

// 網址 → 站方鍵
ok('以琳 gid', reconcile_url_key('elim', 'https://www.elimbookstore.com.tw/shop.php?html=showgoods&gid=26209') === '26209');
ok('以琳 gid 不在第一個參數也取得到', reconcile_url_key('elim', 'https://www.elimbookstore.com.tw/shop.php?gid=7&html=showgoods') === '7');
ok('以琳 沒有 gid → null', reconcile_url_key('elim', 'https://www.elimbookstore.com.tw/') === null);
ok('以琳 不吃 xgid=', reconcile_url_key('elim', 'https://www.elimbookstore.com.tw/shop.php?xgid=5') === null);
ok('天恩 最後一段、小寫', reconcile_url_key('grace', 'https://graceph.com/product/01YC2605/') === '01yc2605');
ok('天恩 中文網址解碼', reconcile_url_key('grace', 'https://graceph.com/product/%E6%84%9B%E4%B9%8B%E8%AA%9E365/') === '愛之語365');
ok('天恩 沒有路徑 → null', reconcile_url_key('grace', 'https://graceph.com/') === null);
$threw = false;
try { reconcile_url_key('nosuch', 'x'); } catch (InvalidArgumentException $e) { $threw = str_contains($e->getMessage(), 'nosuch'); }
ok('不認得的站 → 例外、訊息帶站名', $threw);

// 讀清單
$meta = ['_meta' => ['site' => 'grace', 'complete' => true, 'count' => 2, 'generated_at' => '2026-12-13T00:00:00+00:00']];
[$rows, $m, $err] = reconcile_read_list('grace', jsonl([$meta, ['key' => 'ABC', 'alt' => ['SKU1', ''], 'name' => '書', 'cats' => ['神學']], ['key' => 'def']]));
ok('清單：2 列、0 錯', count($rows) === 2 && !$err);
ok('清單：key 與 alt 轉小寫、空 alt 丟掉', isset($rows['abc']) && $rows['abc']['alt'] === ['sku1']);
[, , $err] = reconcile_read_list('grace', jsonl([['key' => 'a']]));
ok('沒有 _meta → 錯', (bool) $err);
[, , $err] = reconcile_read_list('elim', jsonl([$meta, ['key' => 'a'], ['key' => 'b']]));
ok('站名不符 → 錯', (bool) array_filter($err, fn($e) => str_contains($e, '站名')));
$bad = $meta; $bad['_meta']['complete'] = false;
[, , $err] = reconcile_read_list('grace', jsonl([$bad, ['key' => 'a'], ['key' => 'b']]));
ok('不完整 → 錯', (bool) array_filter($err, fn($e) => str_contains($e, '不完整')));
[, , $err] = reconcile_read_list('grace', jsonl([$meta, ['key' => 'a']]));
ok('筆數對不上 → 錯', (bool) array_filter($err, fn($e) => str_contains($e, '宣稱')));
[, , $err] = reconcile_read_list('grace', '/nonexistent/x.jsonl');
ok('檔案不存在 → 錯', (bool) $err);

// 比對
$rows = [
    'a' => ['alt' => [], 'name' => '', 'cats' => []],          // 連結有
    'b' => ['alt' => ['s-b'], 'name' => '', 'cats' => []],     // 只有 STORE 對到 alt
    'c' => ['alt' => [], 'name' => '', 'cats' => []],          // STORE 對到 key（以琳 STORE＝gid）
    'd' => ['alt' => ['s-d'], 'name' => '漏', 'cats' => []],   // 都沒有 → 漏抓
];
$r = reconcile_diff($rows, ['a' => true, 'x' => true, 's-b' => true], ['c' => true, 'zz' => true]);
ok('比對：漏 1（d）', array_keys($r['missing']) === ['d']);
ok('比對：兩邊都有 3', $r['matched'] === 3);
ok('比對：庫裡有站上沒有只算連結鍵、不含已對到的 alt', $r['extra'] === ['x']);
ok('空清單 → 0 漏', reconcile_diff([], ['a' => true], [])['missing'] === []);

// 摘要行
$l = reconcile_summary_line('elim', 14852, 213, 5, 1.0, 8, []);
ok('摘要：正常不帶警告', !str_starts_with($l, '[警告]') && str_contains($l, '1.43%'));
ok('摘要：超過門檻 → 警告', str_starts_with(reconcile_summary_line('elim', 100, 6, 5, 1.0, 8, []), '[警告]'));
ok('摘要：清單太舊 → 警告', str_contains(reconcile_summary_line('grace', 100, 0, 5, 9.5, 8, []), '天沒更新'));
ok('摘要：不知道產生時間 → 警告', str_starts_with(reconcile_summary_line('grace', 100, 0, 5, null, 8, []), '[警告]'));
ok('摘要：清單有錯 → 警告並帶原因', str_contains(reconcile_summary_line('grace', 100, 0, 5, 1.0, 8, ['清單標示不完整']), '清單標示不完整'));
ok('摘要：空清單 → 警告（不可以當 0%）', str_starts_with(reconcile_summary_line('grace', 0, 0, 5, 1.0, 8, []), '[警告]'));

echo $fails ? "\n$fails 個失敗\n" : "\n全部通過\n";
exit($fails ? 1 : 0);
