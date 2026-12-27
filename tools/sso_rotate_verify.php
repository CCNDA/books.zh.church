<?php
// SSO 換金鑰驗收（Asana 1221842944883776，小布換鑰計畫第 6、9 步）：php tools/sso_rotate_verify.php <token 檔> <aud>
// token 從檔案讀，不從參數也不寫 log；只印 ok/why 與「簽章這關有沒有過」，不印 claims（裡面有 Email）。
// 換前用舊私鑰簽的測試 token（ID 0、Username 空字串）應該是 sig=pass（停在 id）；換後同一張應該是 sig=fail（why=signature）。
// sig 用白名單判（小秘 12/26 自動審查）：twsso_verify 先驗簽章、後驗 iss／exp／iat／aud／id／replay（app/lib/twsso.php），
//   所以只有這些 why 才代表簽章已過；why=signature 才是簽章失敗；format／decode／alg／siglen（token 檔壞了）或其他沒列到的 why 一律 sig=unknown。
// 結束碼跟 sig 一致：0＝pass、1＝fail、3＝unknown、2＝用法錯。
declare(strict_types=1);
require __DIR__ . "/../app/lib/twsso.php";
if ($argc !== 3 || !is_file($argv[1]) || !ctype_digit($argv[2])) { fwrite(STDERR, "用法：php tools/sso_rotate_verify.php <token 檔> <aud>\n"); exit(2); }
$token = trim((string) file_get_contents($argv[1]));
$r = twsso_verify($token, (int) $argv[2], time(), fn() => true);
$why = $r["ok"] ? "ok" : (string) ($r["why"] ?? "?");
$sig = in_array($why, ["ok", "iss", "exp", "iat", "aud", "id", "replay"], true) ? "pass" : ($why === "signature" ? "fail" : "unknown");
echo "ok=", $r["ok"] ? "1" : "0", " why=", $why, " sig=", $sig, PHP_EOL;
exit(["pass" => 0, "fail" => 1, "unknown" => 3][$sig]);
