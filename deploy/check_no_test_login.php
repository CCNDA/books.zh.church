<?php
// deploy.sh 用：config 裡有 test_login 鍵（測試站專用登入）就回 1，沒有回 0，讀不了或不是陣列回 2。
// 真的 require 進來判斷，不用 regex，所以單行陣列、$cfg['test_login'] = …、註解都不會誤判。
declare(strict_types=1);
$f = $argv[1] ?? '';
if ($f === '' || !is_file($f)) { fwrite(STDERR, "找不到 config：{$f}\n"); exit(2); }
try { $c = require $f; } catch (Throwable $e) { fwrite(STDERR, '讀 config 出錯：' . $e->getMessage() . "\n"); exit(2); }
if (!is_array($c)) { fwrite(STDERR, "config 沒有回傳陣列\n"); exit(2); }
exit(array_key_exists('test_login', $c) ? 1 : 0);
