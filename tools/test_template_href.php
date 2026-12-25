<?php
declare(strict_types=1);

/**
 * 前台頁面原始 HTML 裡不能有 href="…${…}"、src="…${…}"、action="…${…}"（Asana 1221826502188304）；
 * 不連資料庫、不連網路，CI 每次跑。用法：php tools/test_template_href.php
 * Search Console 2026-12：Google 讀原始 HTML（還沒跑 JS）時，把 <script> 裡樣板字串的
 * href="/?category=${b.category_id}" 當成真網址去爬（/?category=%24%7Bb.category_id%7D 有曝光）。
 * 前端組連結一律用 attr("href", 網址)，屬性名稱和 ${ 不會連在一起出現。
 * 掃 public/ 與 app/ 底下每個 .php／.html／.js（vendor 是第三方原檔，不掃）；整個檔案一起掃，跨行也找得到。
 * data-src 這類 data-* 不是網址屬性，不算。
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

$files = [];
foreach (['public', 'app'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (str_starts_with($rel, 'public/assets/vendor/')) {
            continue;
        }
        if (preg_match('/\.(php|html|js)$/', $rel)) {
            $files[] = $rel;
        }
    }
}
sort($files);

// 屬性名稱前面不是字母、數字、底線、減號（排除 data-src）；值可用雙引號、單引號或不加引號
$re = '/(?<![\w-])(?:href|src|action)\s*=\s*(?:"[^"]*|\'[^\']*|)\$\{/i';
$hits = 0;
foreach ($files as $rel) {
    $s = (string) file_get_contents($root . '/' . $rel);
    preg_match_all($re, $s, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as [$txt, $off]) {
        $hits++;
        $line = substr_count($s, "\n", 0, $off) + 1;
        check(false, "{$rel}:{$line} 屬性值裡有 \${：" . $txt);
    }
}
check($hits === 0, '掃 ' . count($files) . ' 個檔，href／src／action 屬性值裡的 ${ 共 ' . $hits . ' 處');

// 對照組：規則本身抓得到，也不誤抓 data-src
check(preg_match($re, '<a href="/?category=${b.category_id}">') === 1, '對照：href="/?category=${…}" 抓得到');
check(preg_match($re, "<img src='\${esc(u)}'>") === 1, '對照：單引號 src 抓得到');
check(preg_match($re, '<a${attr("href", "/?person=" + id)}>') === 0, '對照：attr("href", …) 寫法不算');
check(preg_match($re, '<article data-src="${src}">') === 0, '對照：data-src 不算');

// 首頁與書目頁一定要在掃描範圍裡（檔名改了要跟著改）
check(in_array('public/index.html', $files, true), '有掃到 public/index.html');
check(in_array('public/book.php', $files, true), '有掃到 public/book.php');

echo PHP_EOL . "通過 {$pass}，失敗 {$fail}" . PHP_EOL;
exit($fail ? 1 : 0);
