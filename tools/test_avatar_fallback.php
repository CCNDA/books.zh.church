<?php
declare(strict_types=1);

/**
 * 會員頭像 fallback 與過濾規則離線測試（不連資料庫、不連網路；Asana 1221829411305081）。
 * 用法：php tools/test_avatar_fallback.php
 */

$root = dirname(__DIR__);
require_once $root . '/app/lib/member.php';

$pass = 0;
$fail = 0;
function check(bool $ok, string $msg): void
{
    global $pass, $fail;
    echo ($ok ? '  PASS ' : '  FAIL ') . $msg . PHP_EOL;
    $ok ? $pass++ : $fail++;
}

// 1. member_clean_avatar：只收合法 https 網址（<= 500 字元）
check(member_clean_avatar('https://imgr2.taiwanbible.com/avatar/s150-test.png') === 'https://imgr2.taiwanbible.com/avatar/s150-test.png',
    '合法 https R2 頭像網址放行');
check(member_clean_avatar('http://example.invalid/a.png') === null, 'http 頭像網址擋下');
check(member_clean_avatar('avatar/test.png') === null, '相對路徑頭像擋下');
check(member_clean_avatar('javascript:alert(1)') === null, 'javascript: 頭像擋下');
check(member_clean_avatar('') === null && member_clean_avatar(null) === null, '空字串／null 回傳 null');
check(member_clean_avatar('https://example.invalid/' . str_repeat('a', 500)) === null, '超過 500 字元擋下');

// 2. member_avatar_initial：首字佔位
check(member_avatar_initial('王小明') === '王', '中文姓名取首字');
check(member_avatar_initial('  Alice') === 'A', '去空白後取首字');
check(member_avatar_initial('') === '會' && member_avatar_initial('   ') === '會' && member_avatar_initial(null) === '會', '空名退回預設「會」');

// 3. member_confirm_login() 確認登入時覆寫 avatar_url（ON DUPLICATE KEY UPDATE）
$memberSrc = (string) file_get_contents($root . '/app/lib/member.php');
check((bool) preg_match('/ON\s+DUPLICATE\s+KEY\s+UPDATE\s+[^\']*avatar_url\s*=\s*VALUES\(avatar_url\)/i', $memberSrc),
    'member_confirm_login() 於重複登入時覆寫 avatar_url');

// 4. me.php 與 login_confirm.php：strict CSP（script-src 'self'，不開 unsafe-inline）、破圖 fallback 與首字佔位
foreach (['public/me.php', 'public/login_confirm.php'] as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    check(str_contains($src, "script-src 'self'") && !preg_match("/script-src[^;]*unsafe-inline/i", $src),
        "{$rel} CSP 維持 script-src 'self'（不開 unsafe-inline）");
    check(str_contains($src, "frame-ancestors 'none'"), "{$rel} CSP 維持 frame-ancestors 'none'");
    check(str_contains($src, 'data-avatar-fallback') && str_contains($src, 'class="ph"') && str_contains($src, '.who [hidden]{display:none}'),
        "{$rel} 具備 data-avatar-fallback、首字佔位 .ph 與 .who [hidden]{display:none}");
    check(str_contains($src, "asset_url('/assets/avatar-fallback.js')"),
        "{$rel} 以 asset_url() 載入 /assets/avatar-fallback.js");
}

// 5. public/assets/avatar-fallback.js：監聽 error 事件＋已失敗圖片（complete && naturalWidth === 0）即時切換
$js = (string) file_get_contents($root . '/public/assets/avatar-fallback.js');
check(str_contains($js, "addEventListener('error'") && str_contains($js, 'naturalWidth === 0') && str_contains($js, 'ph.hidden = false'),
    'avatar-fallback.js 同時處理 error 事件與載入前已 404 的圖片並顯示 .ph');

echo "通過 {$pass}，失敗 {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
