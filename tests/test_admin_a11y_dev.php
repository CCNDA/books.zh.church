<?php
declare(strict_types=1);
// 後台無障礙的自動檢查（M2-4 無障礙驗收；Asana 1218124616097280）。用法：php tests/test_admin_a11y_dev.php
// 不碰資料庫寫入：每一頁用沒有 Cloudflare 憑證的子程序跑，拿到「無法進入後台」頁，檢查 lang／main／h1。
// 完整的 axe／Lighthouse 掃描要開瀏覽器，在開發站手動跑（結果記在票上）。
$ok = $bad = 0;
function t(string $n, bool $c, string $i = ''): void { global $ok, $bad; if ($c) { $ok++; echo "  ✓ {$n}\n"; } else { $bad++; echo "  ✗ {$n} {$i}\n"; } }
$root = dirname(__DIR__) . '/public/admin';
foreach (['index.php', 'dup.php', 'editions.php', 'reviews.php'] as $f) {
    $html = (string) shell_exec('cd ' . escapeshellarg($root) . ' && php ' . escapeshellarg($f) . ' 2>/dev/null');
    t("{$f} 擋下沒登入的人", str_contains($html, '無法進入後台'), mb_substr($html, 0, 80));
    t("{$f} 擋下頁有 lang", (bool) preg_match('/<html lang="zh-Hant">/', $html));
    t("{$f} 擋下頁有 main＋h1", (bool) preg_match('/<main\b[^>]*>\s*<h1\b/', $html));
}
// 短評頁：按完按鈕重新載入後，焦點要放在結果訊息上（本頁 CSP 不准 script，只能靠 autofocus）
$src = (string) file_get_contents("{$root}/reviews.php");
t('reviews.php 成功訊息 autofocus', (bool) preg_match('/class="flash" role="status" tabindex="-1" autofocus/', $src));
t('reviews.php 錯誤訊息 autofocus', (bool) preg_match('/class="err" role="alert" tabindex="-1" autofocus/', $src));
echo $bad ? "\n{$ok} 過、{$bad} 失敗\n" : "\n全綠：{$ok} 項通過\n";
exit($bad ? 1 : 0);
