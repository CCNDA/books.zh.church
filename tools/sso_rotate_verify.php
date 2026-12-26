<?php
// SSO 換金鑰驗收（Asana 1221842944883776，小布換鑰計畫第 6、9 步）：php tools/sso_rotate_verify.php <token 檔> <aud>
// token 從檔案讀，不從參數也不寫 log；只印 ok/why 與「簽章這關有沒有過」，不印 claims（裡面有 Email）。
// 換前用舊私鑰簽的測試 token（ID 0、Username 空字串）應該是 sig=pass（停在 id／username）；換後同一張應該是 why=signature。
declare(strict_types=1);
require __DIR__ . '/../app/lib/twsso.php';
if ($argc !== 3 || !is_file($argv[1]) || !ctype_digit($argv[2])) { fwrite(STDERR, "用法：php tools/sso_rotate_verify.php <token 檔> <aud>\n"); exit(2); }
$token = trim((string) file_get_contents($argv[1]));
$r = twsso_verify($token, (int) $argv[2], time(), fn() => true);
$pre = ['format', 'decode', 'alg', 'siglen', 'signature'];
$why = $r['ok'] ? 'ok' : (string) ($r['why'] ?? '?');
echo 'ok=', $r['ok'] ? '1' : '0', ' why=', $why, ' sig=', in_array($why, $pre, true) ? 'fail' : 'pass', PHP_EOL;
exit($r['ok'] ? 0 : 1);
