<?php
declare(strict_types=1);

/**
 * 人工分類：表上的書，每日分類套用一律不動（Asana 1219443739920971；熊叔叔 2026-12-21 TG 甲）。
 *
 * 起因：同工把 778 本手動搬到「職場工作」，其中 562 本是某家書房的單源書，
 *   隔天 apply_<書房>_categories.php 會照該書房的分類整組取代（$replace），把人工分類改回去。
 * 做法：book_category_locks 表（database/migrations/2026-12-21_book_category_locks.sql）列出人工決定分類的書；
 *   17 支 apply_*_categories.php 遇到表上的書，整段瀏覽分類（刪 cat 標籤、加 cat 標籤、改 books.category_id）都跳過，
 *   各書房原生存證標籤（scheme=logos 等）與下架判斷照舊；classify_categories.php 選書時也排除。
 * ★ 新增會改分類的工具時，也要接這個，否則人工分類會被它蓋掉。
 * ★ 表還不存在（migration 還沒跑）時回空陣列，舊流程照常（同 publish_lock.php）。
 */

function category_locks_table_exists(PDO $pdo): bool
{
    return (bool) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
          WHERE table_schema = DATABASE() AND table_name = 'book_category_locks'"
    )->fetchColumn();
}

/** @return array<int,true> book_id => true */
function category_locks(PDO $pdo): array
{
    if (!category_locks_table_exists($pdo)) {
        return [];
    }
    $ids = $pdo->query('SELECT book_id FROM book_category_locks')->fetchAll(PDO::FETCH_COLUMN);
    return array_fill_keys(array_map('intval', $ids), true);
}

/** SQL 片段：選書時排除人工分類的書。$col 是書號欄（預設 b.book_id）；表不存在時回空字串。 */
function category_lock_exclude_sql(PDO $pdo, string $col = 'b.book_id'): string
{
    return category_locks_table_exists($pdo) ? " AND {$col} NOT IN (SELECT book_id FROM book_category_locks)" : '';
}
