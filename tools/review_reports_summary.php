<?php
declare(strict_types=1);
/**
 * 被檢舉短評每日統計（M2-4 A6；熊叔叔 2026-12-06 ③甲：每天巡檢看待處理數，有就 TG，自動隱藏的分開列）。
 * 唯讀。小芯巡檢在 vm10 跑這支，有待處理才由小芯那台傳 TG（TG 權杖不放正式機）。
 *
 * 用法：php tools/review_reports_summary.php           → 一段給人看的文字；0 則時不印任何東西
 *       php tools/review_reports_summary.php --json    → {"pending":N,"auto_hidden":[…]}
 */
require dirname(__DIR__) . "/app/lib/review_reports.php";

$s = review_reports_summary(db());
if (in_array("--json", $argv, true)) {
    echo json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}
if ($s["pending"] === 0 && $s["auto_hidden"] === []) {
    exit(0);
}
$base = rtrim((string) (app_config()["app"]["url"] ?? "https://books.zh.church"), "/");
echo "書目網被檢舉短評：待處理 {$s["pending"]} 則", PHP_EOL;
if ($s["auto_hidden"]) {
    echo "其中已自動隱藏 " . count($s["auto_hidden"]) . " 則（前台已看不到，請決定恢復或下架）：", PHP_EOL;
    foreach ($s["auto_hidden"] as $a) {
        echo "・《{$a["title"]}》短評 #{$a["review_id"]}（{$a["reporters"]} 人檢舉，{$a["hidden_at"]}）", PHP_EOL;
    }
}
echo "後台：{$base}/admin/reviews.php", PHP_EOL;
