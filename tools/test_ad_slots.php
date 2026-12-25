<?php
declare(strict_types=1);

/**
 * 頁尾廣告位置與設定（Asana 1221697650481812）；不連資料庫、不連網路，CI 每次跑。
 * 用法：php tools/test_ad_slots.php
 * 1. 書頁、人物／出版社頁（entity_page）、首頁各一個廣告區塊，位置在 </main> 之後、<footer> 之前（首頁還要在分頁之後）
 * 2. 登入、會員、後台、關於、API 說明、更新紀錄、API 程式：一個都沒有
 * 3. ads.js 的版位代碼、setConfig（singleRequest／collapseDiv／lazyLoad）、收起邏輯；區塊預設 hidden
 * 4. nginx CSP 分流：放廣告的頁面放行 GPT（frame-src https:），其餘維持嚴格版；都沒有放寬 object-src／frame-ancestors／base-uri
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
function check(bool $ok, string $msg): void
{
    global $pass, $fail;
    echo ($ok ? '  PASS ' : '  FAIL ') . $msg . PHP_EOL;
    $ok ? $pass++ : $fail++;
}
function src(string $rel): string
{
    global $root;
    $s = @file_get_contents($root . '/' . $rel);
    if ($s === false) {
        echo "  FAIL 讀不到 $rel" . PHP_EOL;
        exit(1);
    }
    return $s;
}

require $root . '/app/lib/ads.php';
$block = ads_block();
check(substr_count($block, 'data-ads') === 1, 'ads_block() 只有一個區塊');
check((bool) preg_match('/<aside[^>]*\bdata-ads\b[^>]*\bhidden\b/', $block), '區塊預設 hidden（沒有 JS 不留空框）');
check(str_contains($block, 'aria-label="廣告"'), '區塊有 aria-label「廣告」');
$ver = trim((string) file_get_contents($root . '/VERSION'));
check(str_contains($block, '<script src="/assets/ads.js?v=' . $ver . '"></script>'), "區塊後面載 /assets/ads.js?v={$ver}（換版換網址，不吃舊快取）");

// 1. 該有的頁面：一個區塊、在 </main> 之後 <footer> 之前
$withAds = [
    'public/book.php' => 'ads_block()',
    'app/lib/entity_page.php' => 'ads_block()',
    'public/index.html' => 'data-ads',
];
foreach ($withAds as $rel => $marker) {
    $s = src($rel);
    $n = substr_count($s, $marker);
    check($n === 1, "{$rel} 有一個廣告區塊（{$n}）");
    $at = strpos($s, $marker);
    $main = strrpos($s, '</main>');
    $foot = strpos($s, '<footer>');
    check($at !== false && $main !== false && $foot !== false && $at > $main && $at < $foot, "$rel 區塊在 </main> 之後、<footer> 之前");
}
$idx = src('public/index.html');
$pager = strpos($idx, 'id="pager"');
check($pager !== false && strpos($idx, 'data-ads') > $pager, 'index.html 區塊在分頁之後（不插在結果中間）');
check(str_contains($idx, '<script src="/assets/ads.js?v=' . $ver . '"></script>'), "index.html 載 /assets/ads.js?v={$ver}（要等於 VERSION）");
// index.html 的靜態標記要跟 ads_block() 一樣
$aside = substr($block, 0, strpos($block, '</aside>') + 8);
check(str_contains($idx, $aside), 'index.html 的區塊標記跟 ads_block() 相同');
// 找不到書／人物時不放：輸出要包在有資料的條件裡
check((bool) preg_match('/if \(\$book\) \{[^}]*ads_block\(\)/', src('public/book.php')), 'book.php 只在有書時放（找不到的頁面不放）');
check((bool) preg_match('/if \(\$ok\) \{[^}]*ads_block\(\)/', src('app/lib/entity_page.php')), 'entity_page 只在有資料且非超頁時放');

// 2. 不放的頁面
$noAds = ['public/login.php', 'public/login_confirm.php', 'public/me.php', 'public/about.html', 'public/api.html', 'public/changelog.php', 'public/sso_callback.php'];
foreach (glob($root . '/public/admin/*.php') ?: [] as $f) {
    $noAds[] = substr($f, strlen($root) + 1);
}
foreach (glob($root . '/public/api/*.php') ?: [] as $f) {
    $noAds[] = substr($f, strlen($root) + 1);
}
foreach ($noAds as $rel) {
    if (!is_file($root . '/' . $rel)) {
        continue;
    }
    $s = src($rel);
    check(!str_contains($s, 'ads_block') && !str_contains($s, 'data-ads') && !str_contains($s, 'ads.js'), "$rel 沒有廣告");
}
check(count($noAds) >= 8, '不放廣告的頁面清單有掃到（' . count($noAds) . ' 個）');

// 3. ads.js 設定
$js = src('public/assets/ads.js');
check(str_contains($js, "network: '1002710'"), 'ads.js 網路代碼 1002710');
foreach (['books_pc_300x250', 'books_pc_300x250_b', 'books_m_300x250'] as $u) {
    check(str_contains($js, "'$u'"), "ads.js 有版位 $u");
}
check(str_contains($js, "collapseDiv: 'ON_NO_FILL'"), 'ads.js 沒填滿收起空框（collapseDiv ON_NO_FILL）');
check((bool) preg_match('/lazyLoad: \{ fetchMarginPercent/', $js), 'ads.js 延遲載入（lazyLoad）');
check(str_contains($js, 'singleRequest: true'), 'ads.js 一次要齊（singleRequest，同官網）');
check(!preg_match('/pubads\.(enableSingleRequest|collapseEmptyDivs|enableLazyLoad)\(/', $js), 'ads.js 沒用已不建議的舊寫法');
check(str_contains($js, 'min-height:'), 'ads.js 預留高度（min-height）');
check(str_contains($js, 's.onerror = collapse;'), 'ads.js gpt.js 載不到（廣告阻擋、連不上）就收起');
check(str_contains($js, 'if (!defined) { collapse(); return; }'), 'ads.js 一個版位都沒定義成功就收起');
check(str_contains($js, 'if (!filled) { collapse(); seen.disconnect(); }'), 'ads.js 一直在畫面裡一段時間都沒有廣告才收起');
check(str_contains($js, 'clearTimeout(giveUp)'), 'ads.js 離開畫面就取消保險計時（首頁書目載入後區塊被推下去不會誤收）');
check(str_contains($js, "'https://securepubads.g.doubleclick.net/tag/js/gpt.js'"), 'ads.js 載官方 gpt.js');

// 4. nginx CSP：map $uri $books_csp 分流——放廣告的頁面走放寬版，其餘維持嚴格版（小雙 12/21 審查）
$conf = src('deploy/nginx-books.conf');
check(str_contains($conf, 'add_header Content-Security-Policy $books_csp always;'), 'server 層 CSP 用 $books_csp');
check(substr_count($conf, 'add_header Content-Security-Policy') === 1, 'CSP 只有一處 add_header（不被 location 蓋掉）');
check((bool) preg_match('/map \$uri \$books_csp \{\n(.*?)\n\}/s', $conf, $mm), 'nginx 有 map $uri $books_csp');
$default = '';
$rules = [];
foreach (explode("\n", $mm[1] ?? '') as $line) {
    if (preg_match('/^\s*default "([^"]+)";\s*$/', $line, $x)) {
        $default = $x[1];
    } elseif (preg_match('/^\s*~(\S+) "([^"]+)";\s*$/', $line, $x)) {
        $rules[] = [$x[1], $x[2]];
    }
}
check($default !== '' && count($rules) >= 1, 'map 有 default 與放寬規則（' . count($rules) . ' 條）');
$cspFor = function (string $uri) use ($default, $rules): string {
    foreach ($rules as [$re, $csp]) {
        if (preg_match('#' . $re . '#', $uri)) {
            return $csp;
        }
    }
    return $default;
};
$relaxed = fn (string $csp): bool => str_contains($csp, 'frame-src https:') && (bool) preg_match('/script-src [^;]*https:(;|\s)/', $csp);
// 放廣告的頁面（$uri 是內部轉址後的路徑）
foreach (['/', '/index.html', '/book.php', '/book/105876', '/category.php', '/person.php', '/publisher.php'] as $u) {
    check($relaxed($cspFor($u)), "{$u} 走放寬版 CSP（GPT 能載）");
}
// 沒廣告的頁面：嚴格版
foreach (['/login.php', '/login_confirm.php', '/sso_callback.php', '/me.php', '/admin/index.php', '/admin/', '/api/books/1', '/api.html', '/about.html', '/changelog.php', '/index.php', '/book.php.bak', '/xbook.php', '/assets/ads.js'] as $u) {
    $c = $cspFor($u);
    check(!$relaxed($c) && str_contains($c, "frame-src 'none'") && !preg_match('/script-src [^;]*https:(;|\s)/', $c), "{$u} 走嚴格版 CSP");
}
foreach (array_merge([$default], array_column($rules, 1)) as $i => $csp) {
    check(str_contains($csp, "object-src 'none'") && str_contains($csp, "frame-ancestors 'none'") && str_contains($csp, "base-uri 'self'") && str_contains($csp, "form-action 'self'"), "CSP 第 {$i} 組仍有 object-src／frame-ancestors／base-uri／form-action");
    check(!preg_match("/script-src [^;]*(\\*|http:)(\\s|;|$)/", $csp), "CSP 第 {$i} 組 script-src 沒有放 * 或 http:");
}

echo "通過 {$pass}，失敗 {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
