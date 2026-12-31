<?php
declare(strict_types=1);

/**
 * 後台四頁共用的導覽列（M2-4 A4；Asana 1218124616097280）。
 * 只加連結、不動各頁原本的功能。短評後面帶待處理數；review_reports 還沒建（migration 還沒跑）時不顯示數字、也不報錯，
 * 這樣其他三頁在短評上線前一樣能用。
 */

const ADMIN_NAV = [
    'index'                => ['/admin/', '書目審核'],
    'books'                => ['/admin/books.php', '書目編修'],
    'dup'                  => ['/admin/dup.php', '重複書複核'],
    'editions'             => ['/admin/editions.php', '簡繁對照確認'],
    'reviews'              => ['/admin/reviews.php', '短評'],
    'category_suggestions' => ['/admin/category_suggestions.php', '分類建議'],
];

function admin_nav_pending(PDO $pdo): ?int
{
    try {
        $has = (bool) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'review_reports'"
        )->fetchColumn();
        return $has ? (int) $pdo->query('SELECT COUNT(DISTINCT review_id) FROM review_reports WHERE handled_at IS NULL')->fetchColumn() : null;
    } catch (Throwable) {
        return null;
    }
}

function admin_nav_cat_suggest_pending(PDO $pdo): ?int
{
    try {
        $has = (bool) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'category_suggestions'"
        )->fetchColumn();
        return $has ? (int) $pdo->query("SELECT COUNT(*) FROM category_suggestions WHERE status = 'pending'")->fetchColumn() : null;
    } catch (Throwable) {
        return null;
    }
}

/** 輸出 <nav>；$current 是 ADMIN_NAV 的鍵。 */
function admin_nav(string $current, string $me, PDO $pdo): string
{
    $esc = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $pending = admin_nav_pending($pdo);
    $catPending = admin_nav_cat_suggest_pending($pdo);
    $links = [];
    foreach (ADMIN_NAV as $key => [$href, $label]) {
        if ($key === 'reviews' && $pending !== null) {
            $label .= "（{$pending}）";
        } elseif ($key === 'category_suggestions' && $catPending !== null) {
            $label .= "（{$catPending}）";
        }
        $links[] = '<a href="' . $esc($href) . '"' . ($key === $current ? ' aria-current="page"' : '') . '>' . $esc($label) . '</a>';
    }
    $links[] = '<a href="/" target="_blank" rel="noopener">回前台 ↗</a>';
    // email_off：Cloudflare「Email 位址混淆」會把登入帳號改成 [email protected]（小布 12/10 複測抓到），整段請它不要改
    return '<!--email_off--><nav class="hd-nav" aria-label="後台頁面">' . implode(' ・ ', $links) . ' ・ ' . $esc($me) . '</nav><!--/email_off-->';
}
