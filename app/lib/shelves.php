<?php
declare(strict_types=1);

/**
 * 書目網會員書庫（M2-2；Asana 1218125899197458）。
 *
 * 定案規格（熊叔叔 2026-11-27、2026-12-24 TG 裁示）：
 *   - 三態互斥：want（想讀）／reading（在讀）／read（已讀），一位會員對一本書只有一列
 *   - 移出書庫＝真刪該列（沒有第四態）；只收上架中（books.is_published = 1）的書
 *   - 公開粒度：整個書庫一個開關（members.shelf_public，預設 0 不公開；關閉時公開頁與公開 API 一律回 404）
 *   - 搜尋引擎收錄：會員自選（members.shelf_indexable，公開時預設 1 允許收錄、會員可取消改 noindex；0 本空書庫仍給 noindex）
 *   - 書目頁暫不顯示「N 人想讀／已讀」；已讀不記讀完日期
 *   - 書庫上限 5,000 本（超過回 409）；寫入限流每小時 300 次（超過回 429）
 */

const SHELF_STATES = [
    'want'    => '想讀',
    'reading' => '在讀',
    'read'    => '已讀',
];

const SHELF_MAX_BOOKS   = 5000;
const SHELF_PER_PAGE    = 30;
const SHELF_RATE_LIMIT  = 300;
const SHELF_RATE_WINDOW = 3600;

/** 取得目前台北時間（Y-m-d H:i:s），避免 MariaDB／SQLite 時區不一致。 */
function shelf_now_taipei(?int $ts = null): string
{
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    return $dt->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

function shelf_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function shelf_table_exists(PDO $pdo, string $table): bool
{
    if (shelf_is_mysql($pdo)) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
        );
        $st->execute([':t' => $table]);
        return (bool) $st->fetchColumn();
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table','view') AND name = :t");
    $st->execute([':t' => $table]);
    return (bool) $st->fetchColumn();
}

function shelf_valid_state(mixed $state): ?string
{
    if (!is_string($state)) {
        return null;
    }
    $s = trim($state);
    return isset(SHELF_STATES[$s]) ? $s : null;
}

/**
 * 寫入限流：同一會員每小時最多 SHELF_RATE_LIMIT（300）次。
 * 使用檔案鎖記錄滑動視窗時間戳，不需額外資料表；$dir 與 $now 供單元測試注入。
 */
function shelf_rate_limit(int $memberId, ?string $dir = null, ?int $now = null, int $limit = SHELF_RATE_LIMIT): bool
{
    $now = $now ?? time();
    $uidTag = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'u';
    $dir = $dir ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'books_shelf_rl_' . $uidTag);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'm_' . max(0, $memberId) . '.json';
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        return true; // 暫存目錄不可寫時不阻斷正常使用
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return true;
        }
        $raw = stream_get_contents($fh);
        $times = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($times)) {
            $times = [];
        }
        $cutoff = $now - SHELF_RATE_WINDOW;
        $kept = [];
        foreach ($times as $t) {
            if (is_int($t) && $t > $cutoff) {
                $kept[] = $t;
            }
        }
        if (count($kept) >= $limit) {
            return false;
        }
        $kept[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($kept));
        fflush($fh);
        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** 查詢會員對某一本上架書的書庫狀態（不在書庫或書已下架回 null）。 */
function shelf_get_book_state(PDO $pdo, int $memberId, int $bookId): ?string
{
    if ($memberId <= 0 || $bookId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT mb.state
           FROM member_books mb
           JOIN books b ON b.book_id = mb.book_id AND b.is_published = 1
          WHERE mb.member_id = :m AND mb.book_id = :b'
    );
    $st->execute([':m' => $memberId, ':b' => $bookId]);
    $v = $st->fetchColumn();
    return is_string($v) && isset(SHELF_STATES[$v]) ? $v : null;
}

/**
 * 新增或修改書庫狀態（三態互斥，只收上架中的書，超過 SHELF_MAX_BOOKS 回 409）。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,mixed>}
 */
function shelf_set_book_state(
    PDO $pdo,
    int $memberId,
    int $bookId,
    mixed $rawState,
    ?int $ts = null,
    int $maxBooks = SHELF_MAX_BOOKS
): array {
    $state = shelf_valid_state($rawState);
    if ($state === null) {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_state', 'message' => '狀態只能為 want（想讀）、reading（在讀）或 read（已讀）'];
    }
    if ($bookId <= 0) {
        return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到這本書'];
    }

    $now = shelf_now_taipei($ts);
    $lock = shelf_is_mysql($pdo) ? ' FOR UPDATE' : '';

    $pdo->beginTransaction();
    try {
        $chkBook = $pdo->prepare('SELECT 1 FROM books WHERE book_id = :b AND is_published = 1');
        $chkBook->execute([':b' => $bookId]);
        if ($chkBook->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到這本書或書籍已下架'];
        }

        // 鎖會員列避免併發寫入突破 5,000 本上限
        $lockM = $pdo->prepare('SELECT member_id FROM members WHERE member_id = :m' . $lock);
        $lockM->execute([':m' => $memberId]);
        if ($lockM->fetchColumn() === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 401, 'code' => 'unauthorized', 'message' => '請先登入會員'];
        }

        $ex = $pdo->prepare('SELECT state FROM member_books WHERE member_id = :m AND book_id = :b');
        $ex->execute([':m' => $memberId, ':b' => $bookId]);
        $existing = $ex->fetchColumn();

        if ($existing !== false) {
            $upd = $pdo->prepare('UPDATE member_books SET state = :s, updated_at = :u WHERE member_id = :m AND book_id = :b');
            $upd->execute([':s' => $state, ':u' => $now, ':m' => $memberId, ':b' => $bookId]);
        } else {
            $cntSt = $pdo->prepare('SELECT COUNT(*) FROM member_books WHERE member_id = :m');
            $cntSt->execute([':m' => $memberId]);
            if ((int) $cntSt->fetchColumn() >= $maxBooks) {
                $pdo->rollBack();
                return ['ok' => false, 'status' => 409, 'code' => 'shelf_full', 'message' => '書庫最多可收藏 ' . number_format($maxBooks) . ' 本書'];
            }
            $ins = $pdo->prepare(
                'INSERT INTO member_books (member_id, book_id, state, created_at, updated_at)
                 VALUES (:m, :b, :s, :c, :u)'
            );
            $ins->execute([':m' => $memberId, ':b' => $bookId, ':s' => $state, ':c' => $now, ':u' => $now]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'ok'     => true,
        'status' => 200,
        'data'   => [
            'book_id' => $bookId,
            'state'   => $state,
            'label'   => SHELF_STATES[$state],
        ],
    ];
}

/** 移出書庫（真刪該列，沒有第四態）。 */
function shelf_remove_book(PDO $pdo, int $memberId, int $bookId): array
{
    if ($bookId <= 0) {
        return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到這本書'];
    }
    $st = $pdo->prepare('DELETE FROM member_books WHERE member_id = :m AND book_id = :b');
    $st->execute([':m' => $memberId, ':b' => $bookId]);
    return [
        'ok'     => true,
        'status' => 200,
        'data'   => [
            'book_id' => $bookId,
            'state'   => null,
            'removed' => $st->rowCount() > 0,
        ],
    ];
}

/** 計算三態上架中書數（已下架書留在資料中但不計入）。 */
function shelf_counts(PDO $pdo, int $memberId): array
{
    $counts = ['want' => 0, 'reading' => 0, 'read' => 0, 'total' => 0];
    $st = $pdo->prepare(
        'SELECT mb.state, COUNT(*) AS cnt
           FROM member_books mb
           JOIN books b ON b.book_id = mb.book_id AND b.is_published = 1
          WHERE mb.member_id = :m
          GROUP BY mb.state'
    );
    $st->execute([':m' => $memberId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string) $r['state'];
        if (isset($counts[$k])) {
            $counts[$k] = (int) $r['cnt'];
            $counts['total'] += (int) $r['cnt'];
        }
    }
    return $counts;
}

/** 取得單一狀態分頁書單（只含上架中的書；公開模式不回傳時間戳）。 */
function shelf_list_books(
    PDO $pdo,
    int $memberId,
    string $state,
    int $page = 1,
    int $perPage = SHELF_PER_PAGE,
    bool $includeTimestamps = true
): array {
    $state = shelf_valid_state($state) ?? 'want';
    $perPage = max(1, min(100, $perPage));
    $counts = shelf_counts($pdo, $memberId);
    $total = $counts[$state];
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;

    $hasView = shelf_table_exists($pdo, 'v_book_list');
    if ($hasView) {
        $sql = 'SELECT mb.book_id, mb.state, mb.created_at, mb.updated_at,
                       b.title,
                       COALESCE(v.author, b.author) AS author,
                       COALESCE(v.cover_url, b.cover_url) AS cover_url
                  FROM member_books mb
                  JOIN books b ON b.book_id = mb.book_id AND b.is_published = 1
                  LEFT JOIN v_book_list v ON v.book_id = b.book_id
                 WHERE mb.member_id = :m AND mb.state = :s
                 ORDER BY mb.updated_at DESC, mb.book_id DESC
                 LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;
    } else {
        $sql = 'SELECT mb.book_id, mb.state, mb.created_at, mb.updated_at,
                       b.title, b.author, b.cover_url
                  FROM member_books mb
                  JOIN books b ON b.book_id = mb.book_id AND b.is_published = 1
                 WHERE mb.member_id = :m AND mb.state = :s
                 ORDER BY mb.updated_at DESC, mb.book_id DESC
                 LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;
    }

    $st = $pdo->prepare($sql);
    $st->execute([':m' => $memberId, ':s' => $state]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $item = [
            'book_id'   => (int) $r['book_id'],
            'title'     => (string) $r['title'],
            'author'    => $r['author'] !== null && $r['author'] !== '' ? (string) $r['author'] : null,
            'cover_url' => $r['cover_url'] !== null && $r['cover_url'] !== '' ? (string) $r['cover_url'] : null,
            'state'     => (string) $r['state'],
        ];
        if ($includeTimestamps) {
            $item['created_at'] = (string) $r['created_at'];
            $item['updated_at'] = (string) $r['updated_at'];
        }
        $items[] = $item;
    }

    return [
        'state'    => $state,
        'page'     => $page,
        'per_page' => $perPage,
        'total'    => $total,
        'pages'    => $pages,
        'counts'   => $counts,
        'items'    => $items,
    ];
}

/** 讀取會員書庫設定（不含 sso_id）。 */
function shelf_get_settings(PDO $pdo, int $memberId): ?array
{
    if ($memberId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT member_id, name, avatar_url, shelf_public, shelf_indexable FROM members WHERE member_id = :id'
    );
    $st->execute([':id' => $memberId]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) {
        return null;
    }
    return [
        'member_id'  => (int) $m['member_id'],
        'name'       => (string) $m['name'],
        'avatar_url' => $m['avatar_url'] !== null && $m['avatar_url'] !== '' ? (string) $m['avatar_url'] : null,
        'public'     => (int) $m['shelf_public'] === 1,
        'indexable'  => (int) $m['shelf_indexable'] === 1,
    ];
}

/**
 * 更新會員書庫公開與收錄設定。
 *
 * @return array{ok:bool,status:int,code?:string,message?:string,data?:array<string,bool>}
 */
function shelf_update_settings(PDO $pdo, int $memberId, mixed $public, mixed $indexable = null): array
{
    if (!is_bool($public)) {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_input', 'message' => 'public 必須為布林值'];
    }
    if ($indexable !== null && !is_bool($indexable)) {
        return ['ok' => false, 'status' => 400, 'code' => 'bad_input', 'message' => 'indexable 必須為布林值'];
    }

    if ($indexable === null) {
        $st = $pdo->prepare('UPDATE members SET shelf_public = :p WHERE member_id = :id');
        $st->execute([':p' => $public ? 1 : 0, ':id' => $memberId]);
    } else {
        $st = $pdo->prepare('UPDATE members SET shelf_public = :p, shelf_indexable = :i WHERE member_id = :id');
        $st->execute([':p' => $public ? 1 : 0, ':i' => $indexable ? 1 : 0, ':id' => $memberId]);
    }

    $cur = shelf_get_settings($pdo, $memberId);
    if (!$cur) {
        return ['ok' => false, 'status' => 401, 'code' => 'unauthorized', 'message' => '請先登入會員'];
    }
    return [
        'ok'     => true,
        'status' => 200,
        'data'   => [
            'public'    => $cur['public'],
            'indexable' => $cur['indexable'],
        ],
    ];
}

/**
 * 取得公開書庫資料；未公開或會員不存在一律回 null（呼叫端回 404，不洩漏會員是否存在）。
 * 不回傳 sso_id 與任何加入／更新時間。
 */
function shelf_public_view(PDO $pdo, int $memberId, string $state = 'want', int $page = 1, int $perPage = SHELF_PER_PAGE): ?array
{
    $settings = shelf_get_settings($pdo, $memberId);
    if (!$settings || !$settings['public']) {
        return null;
    }
    $list = shelf_list_books($pdo, $memberId, $state, $page, $perPage, false);
    $allowIndex = $settings['public'] && $settings['indexable'] && $list['counts']['total'] > 0;

    return [
        'member' => [
            'member_id'  => $settings['member_id'],
            'name'       => $settings['name'],
            'avatar_url' => $settings['avatar_url'],
        ],
        'allow_index' => $allowIndex,
        'state'       => $list['state'],
        'page'        => $list['page'],
        'per_page'    => $list['per_page'],
        'total'       => $list['total'],
        'pages'       => $list['pages'],
        'counts'      => $list['counts'],
        'items'       => $list['items'],
    ];
}

/**
 * 合併重複書時搬移 member_books（由 tools/merge_duplicate_books.php 在刪副檔前呼叫）。
 * 同一會員同時收藏主檔與副檔時：留 updated_at 較新的 state 與 updated_at，並保留較早的 created_at；最後刪副檔列。
 */
function shelf_merge_book(PDO $pdo, int $primaryBookId, int $dupBookId): void
{
    if ($primaryBookId <= 0 || $dupBookId <= 0 || $primaryBookId === $dupBookId) {
        return;
    }
    $stDup = $pdo->prepare(
        'SELECT member_id, state, created_at, updated_at FROM member_books WHERE book_id = :d'
    );
    $stDup->execute([':d' => $dupBookId]);
    $dupRows = $stDup->fetchAll(PDO::FETCH_ASSOC);
    if (!$dupRows) {
        return;
    }

    $stPrim = $pdo->prepare(
        'SELECT state, created_at, updated_at FROM member_books WHERE member_id = :m AND book_id = :p'
    );
    $stMove = $pdo->prepare(
        'UPDATE member_books SET book_id = :p WHERE member_id = :m AND book_id = :d'
    );
    $stUpd = $pdo->prepare(
        'UPDATE member_books SET state = :s, created_at = :c, updated_at = :u WHERE member_id = :m AND book_id = :p'
    );
    $stDel = $pdo->prepare(
        'DELETE FROM member_books WHERE member_id = :m AND book_id = :d'
    );

    foreach ($dupRows as $dr) {
        $mid = (int) $dr['member_id'];
        $stPrim->execute([':m' => $mid, ':p' => $primaryBookId]);
        $pr = $stPrim->fetch(PDO::FETCH_ASSOC);
        if (!$pr) {
            $stMove->execute([':p' => $primaryBookId, ':m' => $mid, ':d' => $dupBookId]);
            continue;
        }
        $earliestCreated = ((string) $dr['created_at'] < (string) $pr['created_at'])
            ? (string) $dr['created_at']
            : (string) $pr['created_at'];
        if ((string) $dr['updated_at'] > (string) $pr['updated_at']) {
            $stUpd->execute([
                ':s' => (string) $dr['state'],
                ':c' => $earliestCreated,
                ':u' => (string) $dr['updated_at'],
                ':m' => $mid,
                ':p' => $primaryBookId,
            ]);
        } elseif ($earliestCreated !== (string) $pr['created_at']) {
            $stUpd->execute([
                ':s' => (string) $pr['state'],
                ':c' => $earliestCreated,
                ':u' => (string) $pr['updated_at'],
                ':m' => $mid,
                ':p' => $primaryBookId,
            ]);
        }
        $stDel->execute([':m' => $mid, ':d' => $dupBookId]);
    }
}
