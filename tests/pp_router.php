<?php
// php -S 用的路由：模擬 deploy/nginx-books.conf 的短網址 rewrite（/person/N → person.php?id=N，REQUEST_URI 保持原樣）。
// 2026-12-29 小芯（Asana 1221869054782067）：作者／出版社／分類頁直接打 .php 會 301 到短網址，測試要走短網址才看得到內容。
// 用法：php -S 127.0.0.1:PORT -t public tests/pp_router.php
$path = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (preg_match("#^/(book|category|person|publisher)/(\d+)$#", $path, $m)) {
    $_GET["id"] = $m[2];
    chdir(__DIR__ . "/../public");
    require __DIR__ . "/../public/" . $m[1] . ".php";
    return true;
}
return false;
