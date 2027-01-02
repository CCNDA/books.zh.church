<?php
declare(strict_types=1);
// 確認登入：台灣聖經網回來後，本人按「確認登入」（POST 帶本站隨機碼）才登入（M2-1；小布 12/15 登入 CSRF 審查）
require dirname(__DIR__) . '/app/lib/member.php';
require_once dirname(__DIR__) . '/app/lib/release.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
// 自己送防框架標頭，不只靠 nginx 全站標頭（location 一加 add_header 就會悄悄失效；小布 12/16 建議 2）
header("Content-Security-Policy: default-src 'none'; script-src 'self'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');
member_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    $nonce = $_POST['nonce'] ?? '';
    if (!is_string($nonce)) $nonce = '';
    if ($act === 'confirm' && member_confirm_login($nonce, time()) !== null) {
        $r = member_safe_return($_SESSION['login_return'] ?? '/');
        unset($_SESSION['login_return']);
        header('Location: ' . $r, true, 303);
        exit;
    }
    unset($_SESSION['sso_confirm'], $_SESSION['login_return']);
    header('Location: /', true, 303);
    exit;
}

$p = $_SESSION['sso_confirm'] ?? null;
if (!is_array($p) || (int) ($p['exp'] ?? 0) < time()) {
    unset($_SESSION['sso_confirm']);
    http_response_code(400);
    $p = null;
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>確認登入｜屬靈共同書目</title>
<style>body{margin:0;background:#f2f6f9;color:#14303c;font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.7}main{max-width:560px;margin:80px auto;padding:0 20px;text-align:center}a{color:#0e6d94}
.who{display:flex;align-items:center;justify-content:center;gap:12px;margin:20px 0}.who img,.who .ph{width:56px;height:56px;border-radius:50%;object-fit:cover;background:#2f8fb8;color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.4rem}.who [hidden]{display:none}
.who b{font-size:1.15rem}form{display:inline-block;margin:6px}button{font:inherit;padding:10px 22px;border-radius:8px;border:1px solid #0e6d94;cursor:pointer;min-height:44px}
.ok{background:#0e6d94;color:#fff}.no{background:#fff;color:#0e6d94}</style>
</head>
<body><main>
<?php if ($p === null): ?>
<h1 style="font-size:1.3rem">登入沒有成功</h1>
<p>確認頁停留太久，或已經按過了。請再試一次。</p>
<p><a href="/login.php">重新登入</a>　・　<a href="/">回書目瀏覽</a></p>
<?php else: ?>
<h1 style="font-size:1.3rem">要用這個台灣聖經網帳號登入嗎？</h1>
<div class="who">
<?php $initial = member_avatar_initial((string) $p['name']); ?>
<?php if (!empty($p['avatar'])): ?><img src="<?= member_e((string) $p['avatar']) ?>" alt="" data-avatar-fallback><div class="ph" aria-hidden="true" hidden><?= member_e($initial) ?></div><?php else: ?><div class="ph" aria-hidden="true"><?= member_e($initial) ?></div><?php endif; ?>
<b><?= member_e((string) $p['name']) ?></b>
</div>
<p>如果這不是你的帳號，或你剛才沒有按「會員登入」，請按「不是我」。</p>
<form method="post" action="/login_confirm.php"><input type="hidden" name="nonce" value="<?= member_e((string) $p['nonce']) ?>"><input type="hidden" name="act" value="confirm"><button type="submit" class="ok">確認登入</button></form>
<form method="post" action="/login_confirm.php"><input type="hidden" name="act" value="cancel"><button type="submit" class="no">不是我</button></form>
<?php endif; ?>
</main>
<script src="<?= member_e(asset_url('/assets/avatar-fallback.js')) ?>" defer></script>
</body>
</html>
