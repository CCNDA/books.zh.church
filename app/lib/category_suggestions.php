<?php
declare(strict_types=1);

/**
 * 會員建議分類修改（Asana 1219954691392791；熊叔叔 2026-10-28、2026-12-06 三甲定案）。
 *
 * 流程：
 *   1. 只有登入會員可以送出建議（每人每書至多一筆 pending，每小時上限 20 筆）。
 *   2. 建議進後台 /admin/category_suggestions.php 待審清單。
 *   3. 管理員核可時，在單一交易內同步：
 *      - 更新 books.category_id
 *      - 補上 subjects(scheme='cat') 與 book_subjects（保留既有標籤，同 2026-12-24_workplace_category.sql）
 *      - 若 book_category_locks 表已存在，寫入人工分類鎖定，避免每日自動分類蓋回
 *      - 將本筆（及同書、同目標分類的其他待審建議）標記 approved、pending_flag = NULL
 *   4. 駁回時標記 rejected、pending_flag = NULL，不動書目分類（會員日後若仍有依據可再提新建議）。
 */

require_once __DIR__ . '/db.php';

const CAT_SUGGEST_REASON_MAX = 300;
const CAT_SUGGEST_NOTE_MAX = 255;
const CAT_SUGGEST_HOURLY_LIMIT = 20;

function cat_suggest_is_sqlite(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
}

function cat_suggest_tz(PDO $pdo): void
{
    if (!cat_suggest_is_sqlite($pdo)) {
        $pdo->exec("SET time_zone = '+08:00'");
    }
}

function cat_suggest_now_sql(PDO $pdo): string
{
    return cat_suggest_is_sqlite($pdo) ? "datetime('now', '+8 hours')" : 'NOW()';
}

function cat_suggest_table_exists(PDO $pdo, string $table = 'category_suggestions'): bool
{
    if (!preg_match('/^[a-z0-9_]+$/', $table)) {
        return false;
    }
    try {
        if (cat_suggest_is_sqlite($pdo)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $st->execute([$table]);
            return (bool) $st->fetchColumn();
        }
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

/** 清理會員填寫的建議理由（移除控制字元、折疊換行、檢查 300 字上限）。@return array{0:string,1:?string} */
function cat_suggest_clean_reason(?string $s): array
{
    $v = trim((string) ($s ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $v) ?? $v;
    $v = preg_replace('/\R+/u', ' ', $v) ?? $v;
    $v = trim($v);
    if (mb_strlen($v, 'UTF-8') > CAT_SUGGEST_REASON_MAX) {
        return [$v, '建議說明請控制在 ' . CAT_SUGGEST_REASON_MAX . ' 字以內'];
    }
    return [$v, null];
}

/** 清理管理員審核備註（255 字內）。@return array{0:?string,1:?string} */
function cat_suggest_clean_note(?string $s): array
{
    $v = trim((string) ($s ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $v) ?? $v;
    $v = preg_replace('/\R+/u', ' ', $v) ?? $v;
    $v = trim($v);
    if ($v === '') {
        return [null, null];
    }
    if (mb_strlen($v, 'UTF-8') > CAT_SUGGEST_NOTE_MAX) {
        return [$v, '審核備註太長（' . CAT_SUGGEST_NOTE_MAX . ' 字內）'];
    }
    return [$v, null];
}

/** @return list<array{category_id:int, code:string, name:string}> */
function cat_suggest_categories(PDO $pdo): array
{
    $rows = $pdo->query('SELECT category_id, code, name FROM categories ORDER BY sort_order, code')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn (array $r): array => [
        'category_id' => (int) $r['category_id'],
        'code'        => (string) $r['code'],
        'name'        => (string) $r['name'],
    ], $rows);
}

/** 查詢登入會員對這本書的待審建議（若無回 null）。 */
function cat_suggest_member_pending(PDO $pdo, int $bookId, int $memberId): ?array
{
    $st = $pdo->prepare(
        "SELECT s.suggestion_id, s.suggested_category_id, c.name AS suggested_category_name, s.reason, s.created_at
           FROM category_suggestions s
           JOIN categories c ON c.category_id = s.suggested_category_id
          WHERE s.book_id = ? AND s.member_id = ? AND s.status = 'pending'
          ORDER BY s.suggestion_id DESC
          LIMIT 1"
    );
    $st->execute([$bookId, $memberId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    return [
        'suggestion_id'           => (int) $row['suggestion_id'],
        'suggested_category_id'   => (int) $row['suggested_category_id'],
        'suggested_category_name' => (string) $row['suggested_category_name'],
        'reason'                  => (string) $row['reason'],
        'created_at'              => (string) $row['created_at'],
    ];
}

/**
 * 會員送出分類修改建議。
 * 回傳 ['ok'=>bool, 'error'=>?string, 'message'=>?string, 'suggestion_id'=>?int, 'suggested_category_name'=>?string]。
 * error：not_found / bad_category / same_category / reason_too_long / duplicate_pending / rate_limited。
 */
function cat_suggest_submit(PDO $pdo, int $bookId, int $memberId, int $suggestedCategoryId, ?string $reason = ''): array
{
    $base = ['ok' => false, 'error' => null, 'message' => null, 'suggestion_id' => null, 'suggested_category_name' => null];
    if ($bookId <= 0) {
        return ['error' => 'not_found', 'message' => '找不到這本書'] + $base;
    }
    if ($suggestedCategoryId <= 0) {
        return ['error' => 'bad_category', 'message' => '請選擇建議改為的分類'] + $base;
    }
    [$cleanReason, $reasonErr] = cat_suggest_clean_reason($reason);
    if ($reasonErr !== null) {
        return ['error' => 'reason_too_long', 'message' => $reasonErr] + $base;
    }

    cat_suggest_tz($pdo);
    $isSqlite = cat_suggest_is_sqlite($pdo);
    $forUpdate = $isSqlite ? '' : ' FOR UPDATE';
    $nowSql = cat_suggest_now_sql($pdo);
    $hourAgoSql = $isSqlite ? "datetime('now', '+8 hours', '-1 hour')" : 'DATE_SUB(NOW(), INTERVAL 1 HOUR)';

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT book_id, category_id, is_published FROM books WHERE book_id = ?{$forUpdate}");
        $st->execute([$bookId]);
        $book = $st->fetch(PDO::FETCH_ASSOC);
        if (!$book || (int) $book['is_published'] !== 1) {
            $pdo->rollBack();
            return ['error' => 'not_found', 'message' => '找不到這本書，或此書已下架'] + $base;
        }

        $cst = $pdo->prepare('SELECT category_id, name FROM categories WHERE category_id = ?');
        $cst->execute([$suggestedCategoryId]);
        $cat = $cst->fetch(PDO::FETCH_ASSOC);
        if (!$cat) {
            $pdo->rollBack();
            return ['error' => 'bad_category', 'message' => '找不到所選的分類'] + $base;
        }

        $curCatId = $book['category_id'] !== null ? (int) $book['category_id'] : null;
        if ($curCatId !== null && $curCatId === $suggestedCategoryId) {
            $pdo->rollBack();
            return ['error' => 'same_category', 'message' => '這本書目前已經是這個分類'] + $base;
        }

        $dup = $pdo->prepare("SELECT suggestion_id FROM category_suggestions WHERE book_id = ? AND member_id = ? AND status = 'pending' LIMIT 1");
        $dup->execute([$bookId, $memberId]);
        if ($dup->fetchColumn()) {
            $pdo->rollBack();
            return ['error' => 'duplicate_pending', 'message' => '您已為這本書送出分類修改建議，目前待管理員審核中'] + $base;
        }

        $rc = $pdo->prepare("SELECT COUNT(*) FROM category_suggestions WHERE member_id = ? AND created_at >= {$hourAgoSql}");
        $rc->execute([$memberId]);
        if ((int) $rc->fetchColumn() >= CAT_SUGGEST_HOURLY_LIMIT) {
            $pdo->rollBack();
            return ['error' => 'rate_limited', 'message' => '送出太頻繁了，請稍後再試（每小時上限 ' . CAT_SUGGEST_HOURLY_LIMIT . ' 筆）'] + $base;
        }

        $ins = $pdo->prepare(
            "INSERT INTO category_suggestions
                (book_id, member_id, current_category_id, suggested_category_id, reason, status, pending_flag, created_at)
             VALUES (?, ?, ?, ?, ?, 'pending', 1, {$nowSql})"
        );
        try {
            $ins->execute([$bookId, $memberId, $curCatId, $suggestedCategoryId, $cleanReason]);
        } catch (PDOException $e) {
            // 並發撞唯一鍵 uq_cs_book_member_pending（SQLSTATE 23000）
            if ((string) $e->getCode() === '23000') {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['error' => 'duplicate_pending', 'message' => '您已為這本書送出分類修改建議，目前待管理員審核中'] + $base;
            }
            throw $e;
        }

        $sid = (int) $pdo->lastInsertId();
        $pdo->commit();
        return [
            'ok'                      => true,
            'error'                   => null,
            'message'                 => null,
            'suggestion_id'           => $sid,
            'suggested_category_name' => (string) $cat['name'],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * 後台管理員審核分類修改建議。
 * $action：approve（核可並改分類＋補 cat 標籤＋寫入人工分類鎖定）／reject（駁回不動分類）。
 * $seen：後台畫面載入時看到的「狀態:目前分類ID」（例 pending:12 或 pending:null），不符代表頁面過期，不動。
 * 回傳 null＝成功，否則中文錯誤訊息。
 */
function cat_suggest_admin_action(
    PDO $pdo,
    int $suggestionId,
    string $action,
    string $adminEmail,
    ?string $note = '',
    ?string $seen = null
): ?string {
    if ($suggestionId <= 0) {
        return '參數不對';
    }
    if (!in_array($action, ['approve', 'reject'], true)) {
        return '不認得的動作';
    }
    [$cleanNote, $noteErr] = cat_suggest_clean_note($note);
    if ($noteErr !== null) {
        return $noteErr;
    }

    cat_suggest_tz($pdo);
    $isSqlite = cat_suggest_is_sqlite($pdo);
    $forUpdate = $isSqlite ? '' : ' FOR UPDATE';
    $nowSql = cat_suggest_now_sql($pdo);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM category_suggestions WHERE suggestion_id = ?{$forUpdate}");
        $st->execute([$suggestionId]);
        $sug = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sug) {
            $pdo->rollBack();
            return "找不到第 {$suggestionId} 筆分類建議";
        }

        $bookId = (int) $sug['book_id'];
        $bst = $pdo->prepare("SELECT book_id, category_id, is_published FROM books WHERE book_id = ?{$forUpdate}");
        $bst->execute([$bookId]);
        $book = $bst->fetch(PDO::FETCH_ASSOC);
        if (!$book) {
            $pdo->rollBack();
            return "找不到書目 #{$bookId}";
        }

        $curBookCat = $book['category_id'] !== null ? (string) ((int) $book['category_id']) : 'null';
        if ($seen !== null && $seen !== ($sug['status'] . ':' . $curBookCat)) {
            $pdo->rollBack();
            return "第 {$suggestionId} 筆或該書分類在你檢視期間已有變動，沒有動它；請重新確認最新狀態後再按";
        }
        if ($sug['status'] !== 'pending') {
            $pdo->rollBack();
            return "第 {$suggestionId} 筆已經處理過了（目前狀態：{$sug['status']}）";
        }

        if ($action === 'reject') {
            $up = $pdo->prepare(
                "UPDATE category_suggestions
                    SET status = 'rejected', pending_flag = NULL, reviewed_by = ?, reviewed_at = {$nowSql}, review_note = ?
                  WHERE suggestion_id = ? AND status = 'pending'"
            );
            $up->execute([$adminEmail, $cleanNote, $suggestionId]);
            $pdo->commit();
            return null;
        }

        // approve：先確認目標分類仍存在
        $targetCatId = (int) $sug['suggested_category_id'];
        $cst = $pdo->prepare('SELECT category_id, code, name FROM categories WHERE category_id = ?');
        $cst->execute([$targetCatId]);
        $cat = $cst->fetch(PDO::FETCH_ASSOC);
        if (!$cat) {
            $pdo->rollBack();
            return "目標分類 #{$targetCatId} 已不存在，無法核可";
        }

        // 1. 直接更新書目主分類
        $pdo->prepare('UPDATE books SET category_id = ? WHERE book_id = ?')
            ->execute([$targetCatId, $bookId]);

        // 2. 同步補 subjects(scheme='cat') 與 book_subjects（保留既有標籤，同 workplace_category.sql）
        if (cat_suggest_table_exists($pdo, 'subjects') && cat_suggest_table_exists($pdo, 'book_subjects')) {
            $findSub = $pdo->prepare("SELECT subject_id FROM subjects WHERE scheme = 'cat' AND code = ? AND label = ? LIMIT 1");
            $findSub->execute([(string) $cat['code'], (string) $cat['name']]);
            $subId = $findSub->fetchColumn();
            if (!$subId) {
                if ($isSqlite) {
                    $pdo->prepare("INSERT OR IGNORE INTO subjects (scheme, code, label) VALUES ('cat', ?, ?)")
                        ->execute([(string) $cat['code'], (string) $cat['name']]);
                    $findSub->execute([(string) $cat['code'], (string) $cat['name']]);
                    $subId = $findSub->fetchColumn();
                } else {
                    $pdo->prepare(
                        "INSERT INTO subjects (scheme, code, label) VALUES ('cat', ?, ?)
                         ON DUPLICATE KEY UPDATE subject_id = LAST_INSERT_ID(subject_id)"
                    )->execute([(string) $cat['code'], (string) $cat['name']]);
                    $subId = (int) $pdo->lastInsertId();
                }
            }
            if ($subId) {
                if ($isSqlite) {
                    $pdo->prepare(
                        'INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (?, ?, 10)
                         ON CONFLICT(book_id, subject_id) DO UPDATE SET weight = 10'
                    )->execute([$bookId, (int) $subId]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO book_subjects (book_id, subject_id, weight) VALUES (?, ?, 10)
                         ON DUPLICATE KEY UPDATE weight = 10'
                    )->execute([$bookId, (int) $subId]);
                }
            }
        }

        // 3. 寫入人工分類鎖定（book_category_locks 表存在才寫，避免每日自動分類覆寫）
        if (cat_suggest_table_exists($pdo, 'book_category_locks')) {
            $lockReason = mb_substr("會員分類建議 #{$suggestionId} 核可（" . (string) $cat['name'] . '）', 0, 200, 'UTF-8');
            $lockedBy = mb_substr($adminEmail, 0, 40, 'UTF-8');
            if ($isSqlite) {
                $pdo->prepare(
                    "INSERT INTO book_category_locks (book_id, category_id, reason, locked_by, created_at)
                     VALUES (?, ?, ?, ?, {$nowSql})
                     ON CONFLICT(book_id) DO UPDATE SET category_id = excluded.category_id, reason = excluded.reason, locked_by = excluded.locked_by"
                )->execute([$bookId, $targetCatId, $lockReason, $lockedBy]);
            } else {
                $pdo->prepare(
                    "INSERT INTO book_category_locks (book_id, category_id, reason, locked_by, created_at)
                     VALUES (?, ?, ?, ?, {$nowSql})
                     ON DUPLICATE KEY UPDATE category_id = VALUES(category_id), reason = VALUES(reason), locked_by = VALUES(locked_by)"
                )->execute([$bookId, $targetCatId, $lockReason, $lockedBy]);
            }
        }

        // 4. 標記本筆核可，並將同書、同目標分類的其他待審建議一併結案
        $pdo->prepare(
            "UPDATE category_suggestions
                SET status = 'approved', pending_flag = NULL, reviewed_by = ?, reviewed_at = {$nowSql}, review_note = ?
              WHERE suggestion_id = ? AND status = 'pending'"
        )->execute([$adminEmail, $cleanNote, $suggestionId]);

        $autoNote = mb_substr("隨建議 #{$suggestionId} 一併核可", 0, CAT_SUGGEST_NOTE_MAX, 'UTF-8');
        $pdo->prepare(
            "UPDATE category_suggestions
                SET status = 'approved', pending_flag = NULL, reviewed_by = ?, reviewed_at = {$nowSql}, review_note = ?
              WHERE book_id = ? AND suggested_category_id = ? AND status = 'pending' AND suggestion_id <> ?"
        )->execute([$adminEmail, $autoNote, $bookId, $targetCatId, $suggestionId]);

        $pdo->commit();
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * 合併重複書時搬移副檔的分類修改建議到主檔（供 tools/merge_duplicate_books.php 在刪副檔前呼叫）。
 * 同一會員兩本皆有待審（pending_flag IS NOT NULL）時，先把副檔那筆結案成 rejected、pending_flag = NULL、
 * 備註「重複書合併」，避免撞 uq_cs_book_member_pending 唯一鍵，再整批改指主檔 book_id，避免刪副檔撞 fk_cs_book。
 * 不自行開交易（由呼叫端 merge_duplicate_books.php 的交易包住）。
 *
 * @return int 搬移至主檔的建議筆數（含已先結案的衝突列）
 */
function cat_suggest_merge_book(PDO $pdo, int $primaryBookId, int $dupBookId): int
{
    if ($primaryBookId <= 0 || $dupBookId <= 0 || $primaryBookId === $dupBookId) {
        return 0;
    }

    $stDup = $pdo->prepare(
        'SELECT suggestion_id, member_id FROM category_suggestions WHERE book_id = ? AND pending_flag IS NOT NULL'
    );
    $stDup->execute([$dupBookId]);
    $dupPending = $stDup->fetchAll(PDO::FETCH_ASSOC);

    if ($dupPending !== []) {
        $stPrim = $pdo->prepare(
            'SELECT DISTINCT member_id FROM category_suggestions WHERE book_id = ? AND pending_flag IS NOT NULL'
        );
        $stPrim->execute([$primaryBookId]);
        $primMembers = array_map('intval', $stPrim->fetchAll(PDO::FETCH_COLUMN));

        if ($primMembers !== []) {
            $primSet = array_fill_keys($primMembers, true);
            $conflictIds = [];
            foreach ($dupPending as $row) {
                if (isset($primSet[(int) $row['member_id']])) {
                    $conflictIds[] = (int) $row['suggestion_id'];
                }
            }
            if ($conflictIds !== []) {
                cat_suggest_tz($pdo);
                $nowSql = cat_suggest_now_sql($pdo);
                $mergeNote = mb_substr("重複書合併（併入 #{$primaryBookId}，主檔已有待審建議）", 0, CAT_SUGGEST_NOTE_MAX, 'UTF-8');
                $stClose = $pdo->prepare(
                    "UPDATE category_suggestions
                        SET status = 'rejected', pending_flag = NULL, reviewed_by = 'system:merge', reviewed_at = {$nowSql}, review_note = ?
                      WHERE suggestion_id = ? AND pending_flag IS NOT NULL"
                );
                foreach ($conflictIds as $cid) {
                    $stClose->execute([$mergeNote, $cid]);
                }
            }
        }
    }

    $stMove = $pdo->prepare('UPDATE category_suggestions SET book_id = ? WHERE book_id = ?');
    $stMove->execute([$primaryBookId, $dupBookId]);
    return $stMove->rowCount();
}
