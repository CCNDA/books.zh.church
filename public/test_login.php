<?php
declare(strict_types=1);
// 測試站專用會員登入（驗收用，不經台灣聖經網 SSO）。開啟條件與安全設計見 app/lib/test_login.php 檔頭。
// 條件不全一律 404，跟這個檔不存在一樣；正式站（books.zh.church）寫死不開。
require_once dirname(__DIR__) . '/app/lib/test_login.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$why = null;
$gate = test_login_gate(app_config(), $why);
if ($gate === null) {
    $cfgAudit = (string) ((app_config()['test_login']['audit_file'] ?? ''));
    if (($why ?? '') !== 'disabled' && $cfgAudit !== '') {
        test_login_audit($cfgAudit, ['ev' => 'gate-deny', 'why' => (string) $why, 'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? '')]);
    }
    http_response_code(404);
    echo 'Not Found';
    exit;
}
$audit = (string) $gate['cfg']['audit_file'];
$identity = (string) $gate['identity'];
member_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $key = is_string($_POST['account'] ?? null) ? $_POST['account'] : '';   // account[]=x 這種陣列當成沒填，不噴 Warning
    $fail = static function (string $why, int $code) use ($audit, $identity, $key): void {
        test_login_audit($audit, ['ev' => 'fail', 'why' => $why, 'identity' => $identity, 'account' => $key]);
        http_response_code($code);
        echo $code === 429 ? '嘗試太多次，請 10 分鐘後再試' : '表單過期或來源不對，請重新整理再試一次';
        exit;
    };
    if (!test_login_rate_ok($identity, time(), dirname($audit))) $fail('rate', 429);   // 限流檔放稽核 log 同一個專屬目錄，不靠 /tmp
    if (!test_login_same_origin()) $fail('origin', 400);
    if (!member_check_csrf()) $fail('csrf', 400);
    $acct = $gate['accounts'][$key] ?? null;
    if ($acct === null) $fail('account-not-allowed', 400);
    $id = test_login_as($acct);
    test_login_audit($audit, ['ev' => 'login', 'identity' => $identity, 'account' => $key, 'member_id' => $id]);
    header('Location: /me.php', true, 303);
    exit;
}
$csrf = (string) ($_SESSION['csrf'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>測試站專用登入｜屬靈共同書目</title>
<style>body{margin:0;background:#f2f6f9;color:#14303c;font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.7}main{max-width:560px;margin:60px auto;padding:0 20px}
.warn{background:#fff4d6;border:1px solid #c9a227;border-radius:8px;padding:10px 14px}form{margin:12px 0}button{font:inherit;padding:10px 22px;border-radius:8px;border:1px solid #0e6d94;background:#0e6d94;color:#fff;cursor:pointer;min-height:44px}
button:focus-visible{outline:3px solid #14303c;outline-offset:2px}a{color:#0e6d94}</style>
</head>
<body><main>
<h1 style="font-size:1.3rem">測試站專用登入（驗收用）</h1>
<p class="warn">這是測試站才有的登入，不經台灣聖經網，只能登入下面的測試會員。正式站沒有這個頁面。</p>
<p>你目前的 Cloudflare 身分：<?= member_e($identity) ?></p>
<?php foreach ($gate['accounts'] as $k => $a): ?>
<form method="post" action="/test_login.php">
<input type="hidden" name="csrf" value="<?= member_e($csrf) ?>">
<input type="hidden" name="account" value="<?= member_e($k) ?>">
<button type="submit">用「<?= member_e($a['name']) ?>」登入</button>
</form>
<?php endforeach; ?>
<p><a href="/">回書目瀏覽</a></p>
</main></body>
</html>
