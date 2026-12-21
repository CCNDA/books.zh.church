<?php
declare(strict_types=1);

/**
 * 頁尾廣告區塊（Asana 1221697650481812；熊哥 2026-12-21 照版位草案做）。
 * 放在 </main> 之後、<footer> 之前：書頁、人物頁、出版社頁（首頁 index.html 是靜態檔，同一段標記直接寫在檔案裡）。
 * 不放：登入、會員頁 me、後台 admin、關於、API 說明、更新紀錄、找不到的頁面。
 * 版位代碼與開關在 public/assets/ads.js 開頭的 CONFIG；區塊預設 hidden，ads.js 跑起來才打開，
 * 所以沒有 JS 或關掉廣告時不會留空框。
 * ads.js 網址帶 ?v=版號：/assets/ 會被 Cloudflare 與瀏覽器快取，不換網址改版到不了讀者（小布 12/21 複測）。
 */
function ads_block(): string
{
    require_once __DIR__ . "/release.php";
    $v = rawurlencode(app_version());
    return '<aside class="ad-foot" data-ads aria-label="廣告" hidden><p class="ad-lbl">廣告</p><div class="ad-row"></div></aside>' . "\n"
        . '<script src="/assets/ads.js?v=' . $v . '"></script>' . "\n";
}
