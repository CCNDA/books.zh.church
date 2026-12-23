<?php
declare(strict_types=1);

/**
 * /assets/ 的 js、css 網址都要帶 ?v=版號（Asana 1221701937942686）；不連資料庫、不連網路，CI 每次跑。
 * 用法：php tools/test_asset_version.php
 * /assets/ 會被 Cloudflare 與瀏覽器快取（lang.js max-age 14400），網址不換，改版後讀者還拿舊檔。
 * 1. public/ 與 app/ 底下每個 .php／.html／.js／.css，整個檔案一起掃（標籤跨行也找得到），
 *    每一處 "/assets/….js|css" 都要：
 *    - PHP：寫成 asset_url('/assets/…')（版號由 VERSION 來）
 *    - 靜態 .html：寫死 ?v=<VERSION>，要跟 VERSION 一樣（換版要一起改）
 *    - 自站 .js 動態載入：寫成 withV("/assets/…")（沿用本檔網址上的 ?v=）
 * 2. 引用的檔案真的存在
 * 3. asset_url() 輸出 /assets/x.js?v=<VERSION>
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

$ver = trim((string) @file_get_contents($root . '/VERSION'));
check((bool) preg_match('/^\d+\.\d+\.\d+$/', $ver), "VERSION 讀得到（{$ver}）");

require $root . '/app/lib/release.php';
check(asset_url('/assets/lang.js') === '/assets/lang.js?v=' . $ver, 'asset_url(\'/assets/lang.js\') = /assets/lang.js?v=' . $ver);

// 1. 掃檔（vendor 是第三方原檔，不掃）
$files = [];
foreach (['public', 'app'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (str_starts_with($rel, 'public/assets/vendor/')) {
            continue;
        }
        if (preg_match('/\.(php|html|js|css)$/', $rel)) {
            $files[] = $rel;
        }
    }
}
sort($files);

$seen = [];
$total = 0;
foreach ($files as $rel) {
    $s = (string) file_get_contents($root . '/' . $rel);
    $ext = pathinfo($rel, PATHINFO_EXTENSION);
    // 前面是引號、= 或 (（屬性值、字串、url()）才算引用；註解裡的「public/assets/ads.js」這類說明不算
    preg_match_all('#(?<=["\'=(])/assets/[\w./-]+\.(?:js|css)(?![\w])#', $s, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as [$url, $off]) {
        $total++;
        $seen[$rel] = ($seen[$rel] ?? 0) + 1;
        $line = substr_count($s, "\n", 0, $off) + 1;
        $pre = substr($s, max(0, $off - 40), $off - max(0, $off - 40));
        $post = substr($s, $off + strlen($url), 40);
        if ($ext === 'php') {
            $ok = (bool) preg_match('/asset_url\(\s*["\']$/', $pre);
            check($ok, "{$rel}:{$line} {$url} 用 asset_url()");
        } elseif ($ext === 'js' && preg_match('/withV\(\s*["\']$/', $pre)) {
            check(true, "{$rel}:{$line} {$url} 用 withV()（動態載入）");
        } else {
            $ok = (bool) preg_match('/^\?v=' . preg_quote($ver, '/') . '(?![\w.])/', $post);
            check($ok, "{$rel}:{$line} {$url} 帶 ?v={$ver}" . ($ok ? '' : '（現在是「' . strtok($post . ' ', "\"' >") . '」）'));
        }
        check(is_file($root . '/public' . $url), "{$rel}:{$line} {$url} 檔案存在");
    }
}

// 掃描器自己有沒有看到該看的地方（少一個就是掃壞了，不是全對）
$expect = ['public/book.php', 'public/changelog.php', 'app/lib/entity_page.php', 'app/lib/ads.php',
    'public/index.html', 'public/about.html', 'public/api.html', 'public/assets/lang.js'];
foreach ($expect as $rel) {
    check(($seen[$rel] ?? 0) >= 1, "有掃到 {$rel} 的 /assets/ 引用（" . ($seen[$rel] ?? 0) . '）');
}
check($total >= 9, "共掃到 {$total} 處 /assets/ js、css 引用（" . count($files) . ' 個檔）');

// 3. lang.js 的 withV 真的讀自己網址上的 ?v=
$lang = (string) file_get_contents($root . '/public/assets/lang.js');
check(str_contains($lang, 'document.currentScript') && str_contains($lang, '/[?&]v=([^&#]+)/'), 'lang.js 從自己網址讀 ?v=（document.currentScript）');

echo "通過 {$pass}，失敗 {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
