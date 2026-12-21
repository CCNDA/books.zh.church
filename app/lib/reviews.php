<?php
declare(strict_types=1);

/**
 * 書目網會員評分與短評（M2-3；Asana 1218125899210184）。
 *
 * 定案規格（熊叔叔 2026-11-19、11-27、12-06 TG 裁示）：
 *   - 五星評分（整數 1～5）＋短評（70～500 字，空白與全形空白／換行不計，禁貼網址，純文字）
 *   - 每位會員每本書限一則（UNIQUE uq_mr_book_member）；已有則改走編輯
 *   - 先發後審（預設 status='published'），公開短評 ≥ 3 則才顯示平均星數（1～2 則只顯示「已有 N 人評分」）
 *   - 按讚實用度（review_helpful：一人一則一次、不能按自己的、可切換）
 *   - 檢舉串接 app/lib/review_reports.php（不向檢舉人透露是否觸發自動隱藏）
 *   - 限流：同一會員每小時新增／編輯 10 次、按實用 60 次、檢舉 10 次
 */

require_once __DIR__ . '/db.php';

const REVIEW_MIN_CHARS = 70;
const REVIEW_MAX_CHARS = 500;
const REVIEW_AVG_THRESHOLD = 3;
const REVIEW_PER_PAGE = 20;
const REVIEW_RATE_WINDOW = 3600;
const REVIEW_RATE_LIMITS = [
    'write'   => 10,
    'helpful' => 60,
    'report'  => 10,
];

/** 取得目前台北時間（Y-m-d H:i:s），避免 MariaDB／SQLite 時區不一致。 */
function review_now_taipei(?int $ts = null): string
{
    $dt = new DateTimeImmutable('@' . ($ts ?? time()));
    return $dt->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
}

function review_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function review_lock_suffix(PDO $pdo): string
{
    return review_is_mysql($pdo) ? ' FOR UPDATE' : '';
}

/** 計算短評有效字數：每個字元算 1，所有空白（含全形空白 U+3000、換行、Tab）不計。 */
function review_char_count(string $body): int
{
    $stripped = preg_replace('/[\s\x{3000}]+/u', '', $body);
    return mb_strlen($stripped ?? '', 'UTF-8');
}

/** 檢查短評是否包含網址（含 http(s)://、www.、常見短網址與裸網域；容許 C.S. Lewis、3.16 節、第 1.5 版、Node.js 等正常文字）。 */
function review_contains_url(string $body): bool
{
    // 全形英數與符號正規化（優先使用 intl NFKC，無 intl 時把 U+FF01–FF5E 轉半形），再把中文句號換成半形句點
    if (class_exists('Normalizer')) {
        $norm = Normalizer::normalize($body, Normalizer::FORM_KC);
        $norm = is_string($norm) ? $norm : $body;
    } else {
        $norm = preg_replace_callback(
            '/[\x{FF01}-\x{FF5E}]/u',
            static fn (array $m): string => chr(mb_ord($m[0], 'UTF-8') - 0xFEE0),
            $body
        ) ?? $body;
    }
    $norm = str_replace('。', '.', $norm);

    if (preg_match('#(?:https?|ftp)://\S+#i', $norm)) {
        return true;
    }
    if (preg_match('#(?<![a-z0-9.\-@])www\.[a-z0-9-]+(?:\.[a-z0-9-]+)+#iu', $norm)) {
        return true;
    }
    // 常見頂級網域裸網址：前後皆用負向邊界，讓中文緊貼網址（例：請看這裡example.com有更多）也能擋下，不誤傷 Node.js／C.S. Lewis
    $tlds = 'com|org|net|edu|gov|mil|int|info|biz|io|co|me|tv|cc|tw|hk|cn|jp|kr|uk|us|ca|au|sg|my|de|fr'
          . '|ly|be|gl|gg|ai|app|dev|site|shop|store|online|xyz|to|ee|church|page|link|news|blog';
    if (preg_match('#(?<![a-z0-9.\-@])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:' . $tlds . ')(?![a-z0-9])#iu', $norm)) {
        return true;
    }
    return false;
}

/**
 * 驗證評分與短評本文。
 * 成功回傳 ['ok'=>true, 'rating'=>int, 'body'=>string, 'chars'=>int]；
 * 失敗回傳 ['ok'=>false, 'code'=>string, 'message'=>string]。
 */
function review_validate_input(mixed $rating, mixed $body): array
{
    if (!is_int($rating) || $rating < 1 || $rating > 5) {
        return ['ok' => false, 'code' => 'bad_rating', 'message' => '評分必須為 1 到 5 的整數'];
    }
    if (!is_string($body)) {
        return ['ok' => false, 'code' => 'bad_body', 'message' => '請輸入短評內容'];
    }
    $clean = trim(str_replace(["\r\n", "\r"], "\n", $body));
    $chars = review_char_count($clean);
    if ($chars < REVIEW_MIN_CHARS) {
        return [
            'ok'      => false,
            'code'    => 'body_too_short',
            'message' => sprintf('短評至少需 %d 字（不含空白，目前 %d 字）', REVIEW_MIN_CHARS, $chars),
        ];
    }
    if ($chars > REVIEW_MAX_CHARS) {
        return [
            'ok'      => false,
            'code'    => 'body_too_long',
            'message' => sprintf('短評上限 %d 字（不含空白，目前 %d 字）', REVIEW_MAX_CHARS, $chars),
        ];
    }
    if (review_contains_url($clean)) {
        return ['ok' => false, 'code' => 'url_not_allowed', 'message' => '短評不可包含網址'];
    }
    return ['ok' => true, 'rating' => $rating, 'body' => $clean, 'chars' => $chars];
}

/**
 * 會員每小時滑動視窗限流（檔案鎖實作，不需額外資料表）。
 * 回傳 true＝允許（並記入本次）；false＝超過上限。
 */
function review_rate_limit(int $memberId, string $action, ?string $dir = null, ?int $now = null, ?int $limit = null): bool
{
    $limit ??= REVIEW_RATE_LIMITS[$action] ?? 10;
    $now ??= time();
    $dir ??= sys_get_temp_dir() . '/books_review_rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $safeAction = preg_replace('/[^a-z_]/', '', $action);
    $path = rtrim($dir, '/\\') . "/m{$memberId}_{$safeAction}.json";
    $fp = @fopen($path, 'c+');
    if (!$fp) {
        // 暫存目錄不可寫時不阻斷正常功能，留錯誤紀錄
        error_log('[reviews] rate limit file open failed: ' . $path);
        return true;
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            return true;
        }
        $raw = stream_get_contents($fp);
        $ts = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($ts)) {
            $ts = [];
        }
        $cutoff = $now - REVIEW_RATE_WINDOW;
        $ts = array_values(array_filter($ts, static fn ($t): bool => is_int($t) && $t > $cutoff && $t <= $now + 60));
        if (count($ts) >= $limit) {
            return false;
        }
        $ts[] = $now;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($ts));
        fflush($fp);
        return true;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * 查詢單書公開短評與平均分摘要。
 * 書不存在或未上架回傳 null。
 */
function review_list_for_book(
    PDO $pdo,
    int $bookId,
    string $sort = 'helpful',
    int $page = 1,
    int $perPage = REVIEW_PER_PAGE,
    ?int $viewerId = null
): ?array {
    $stBook = $pdo->prepare('SELECT book_id FROM books WHERE book_id = ? AND is_published = 1');
    $stBook->execute([$bookId]);
    if (!$stBook->fetchColumn()) {
        return null;
    }

    $sort = $sort === 'new' ? 'new' : 'helpful';
    $page = max(1, $page);
    $perPage = min(50, max(1, $perPage));
    $offset = ($page - 1) * $perPage;

    // 摘要統計（僅計入 published）
    $stSum = $pdo->prepare(
        "SELECT COUNT(*) AS cnt, AVG(rating) AS avg_rating,
                SUM(CASE WHEN rating = 5 THEN 1 ELSE 0 END) AS r5,
                SUM(CASE WHEN rating = 4 THEN 1 ELSE 0 END) AS r4,
                SUM(CASE WHEN rating = 3 THEN 1 ELSE 0 END) AS r3,
                SUM(CASE WHEN rating = 2 THEN 1 ELSE 0 END) AS r2,
                SUM(CASE WHEN rating = 1 THEN 1 ELSE 0 END) AS r1
           FROM member_reviews
          WHERE book_id = ? AND status = 'published'"
    );
    $stSum->execute([$bookId]);
    $sum = $stSum->fetch(PDO::FETCH_ASSOC) ?: [];
    $total = (int) ($sum['cnt'] ?? 0);
    $avg = ($total >= REVIEW_AVG_THRESHOLD && $sum['avg_rating'] !== null)
        ? round((float) $sum['avg_rating'], 1)
        : null;

    $orderSql = $sort === 'new'
        ? 'r.created_at DESC, r.review_id DESC'
        : 'r.helpful_cnt DESC, r.created_at DESC, r.review_id DESC';

    $stList = $pdo->prepare(
        "SELECT r.review_id, r.book_id, r.member_id, r.rating, r.body, r.helpful_cnt,
                r.created_at, r.updated_at, m.name AS member_name, m.avatar_url
           FROM member_reviews r
           JOIN members m ON m.member_id = r.member_id
          WHERE r.book_id = :bid AND r.status = 'published'
          ORDER BY {$orderSql}
          LIMIT :lim OFFSET :off"
    );
    $stList->bindValue(':bid', $bookId, PDO::PARAM_INT);
    $stList->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stList->bindValue(':off', $offset, PDO::PARAM_INT);
    $stList->execute();
    $rows = $stList->fetchAll(PDO::FETCH_ASSOC);

    $helpfulSet = [];
    if ($viewerId !== null && $rows) {
        $ids = array_map(static fn (array $r): int => (int) $r['review_id'], $rows);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stH = $pdo->prepare("SELECT review_id FROM review_helpful WHERE member_id = ? AND review_id IN ({$ph})");
        $stH->execute(array_merge([$viewerId], $ids));
        foreach ($stH->fetchAll(PDO::FETCH_COLUMN) as $hid) {
            $helpfulSet[(int) $hid] = true;
        }
    }

    $items = array_map(static function (array $r) use ($viewerId, $helpfulSet): array {
        $rid = (int) $r['review_id'];
        $mid = (int) $r['member_id'];
        return [
            'review_id'     => $rid,
            'book_id'       => (int) $r['book_id'],
            'member_id'     => $mid,
            'member_name'   => (string) $r['member_name'],
            'avatar_url'    => $r['avatar_url'] !== null ? (string) $r['avatar_url'] : null,
            'rating'        => (int) $r['rating'],
            'body'          => (string) $r['body'],
            'helpful_cnt'   => (int) $r['helpful_cnt'],
            'helpful_by_me' => isset($helpfulSet[$rid]),
            'is_mine'       => $viewerId !== null && $mid === $viewerId,
            'created_at'    => (string) $r['created_at'],
            'updated_at'    => (string) $r['updated_at'],
        ];
    }, $rows);

    $myReview = null;
    if ($viewerId !== null) {
        $stMine = $pdo->prepare(
            'SELECT review_id, book_id, rating, body, status, helpful_cnt, created_at, updated_at, hidden_at
               FROM member_reviews
              WHERE book_id = ? AND member_id = ?'
        );
        $stMine->execute([$bookId, $viewerId]);
        $mr = $stMine->fetch(PDO::FETCH_ASSOC);
        if ($mr) {
            $myReview = [
                'review_id'   => (int) $mr['review_id'],
                'book_id'     => (int) $mr['book_id'],
                'rating'      => (int) $mr['rating'],
                'body'        => (string) $mr['body'],
                'status'      => (string) $mr['status'],
                'helpful_cnt' => (int) $mr['helpful_cnt'],
                'created_at'  => (string) $mr['created_at'],
                'updated_at'  => (string) $mr['updated_at'],
                'hidden_at'   => $mr['hidden_at'] !== null ? (string) $mr['hidden_at'] : null,
            ];
        }
    }

    return [
        'book_id'          => $bookId,
        'sort'             => $sort,
        'page'             => $page,
        'per_page'         => $perPage,
        'total_pages'      => $total > 0 ? (int) ceil($total / $perPage) : 1,
        'review_count'     => $total,
        'rating_avg'       => $avg,
        'rating_threshold' => REVIEW_AVG_THRESHOLD,
        'rating_dist'      => [
            '5' => (int) ($sum['r5'] ?? 0),
            '4' => (int) ($sum['r4'] ?? 0),
            '3' => (int) ($sum['r3'] ?? 0),
            '2' => (int) ($sum['r2'] ?? 0),
            '1' => (int) ($sum['r1'] ?? 0),
        ],
        'my_review'        => $myReview,
        'items'            => $items,
    ];
}

/** 查詢會員自己寫過的所有短評（含 published／pending／hidden，不外露後台處理人 email）。 */
function review_list_for_member(PDO $pdo, int $memberId, int $page = 1, int $perPage = REVIEW_PER_PAGE): array
{
    $page = max(1, $page);
    $perPage = min(50, max(1, $perPage));
    $offset = ($page - 1) * $perPage;

    $stCnt = $pdo->prepare('SELECT COUNT(*) FROM member_reviews WHERE member_id = ?');
    $stCnt->execute([$memberId]);
    $total = (int) $stCnt->fetchColumn();

    $st = $pdo->prepare(
        'SELECT r.review_id, r.book_id, r.rating, r.body, r.status, r.helpful_cnt,
                r.created_at, r.updated_at, r.hidden_at, b.title AS book_title, b.cover_url
           FROM member_reviews r
           JOIN books b ON b.book_id = r.book_id
          WHERE r.member_id = :mid
          ORDER BY r.created_at DESC, r.review_id DESC
          LIMIT :lim OFFSET :off'
    );
    $st->bindValue(':mid', $memberId, PDO::PARAM_INT);
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', $offset, PDO::PARAM_INT);
    $st->execute();

    $items = array_map(static fn (array $r): array => [
        'review_id'   => (int) $r['review_id'],
        'book_id'     => (int) $r['book_id'],
        'book_title'  => (string) $r['book_title'],
        'cover_url'   => $r['cover_url'] !== null ? (string) $r['cover_url'] : null,
        'rating'      => (int) $r['rating'],
        'body'        => (string) $r['body'],
        'status'      => (string) $r['status'],
        'helpful_cnt' => (int) $r['helpful_cnt'],
        'created_at'  => (string) $r['created_at'],
        'updated_at'  => (string) $r['updated_at'],
        'hidden_at'   => $r['hidden_at'] !== null ? (string) $r['hidden_at'] : null,
    ], $st->fetchAll(PDO::FETCH_ASSOC));

    return [
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
        'items'       => $items,
    ];
}

/** 新增一則短評（每人每書一則，重複回 409）。 */
function review_create(PDO $pdo, int $bookId, int $memberId, mixed $rating, mixed $body): array
{
    $v = review_validate_input($rating, $body);
    if (!$v['ok']) {
        return ['ok' => false, 'status' => 400, 'code' => $v['code'], 'message' => $v['message']];
    }

    $stBook = $pdo->prepare('SELECT book_id FROM books WHERE book_id = ? AND is_published = 1');
    $stBook->execute([$bookId]);
    if (!$stBook->fetchColumn()) {
        return ['ok' => false, 'status' => 404, 'code' => 'book_not_found', 'message' => '找不到此書'];
    }

    $now = review_now_taipei();
    try {
        $st = $pdo->prepare(
            "INSERT INTO member_reviews (book_id, member_id, rating, body, status, helpful_cnt, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'published', 0, ?, ?)"
        );
        $st->execute([$bookId, $memberId, $v['rating'], $v['body'], $now, $now]);
        $rid = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'status' => 409, 'code' => 'already_reviewed', 'message' => '您已評過這本書，請改用編輯功能'];
        }
        throw $e;
    }

    return [
        'ok'     => true,
        'status' => 201,
        'data'   => [
            'review_id'   => $rid,
            'book_id'     => $bookId,
            'member_id'   => $memberId,
            'rating'      => $v['rating'],
            'body'        => $v['body'],
            'status'      => 'published',
            'helpful_cnt' => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ],
    ];
}

/** 編輯自己的短評（hidden 狀態不可編輯）。 */
function review_update(PDO $pdo, int $reviewId, int $memberId, mixed $rating, mixed $body): array
{
    $v = review_validate_input($rating, $body);
    if (!$v['ok']) {
        return ['ok' => false, 'status' => 400, 'code' => $v['code'], 'message' => $v['message']];
    }

    $now = review_now_taipei();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT book_id, member_id, status, helpful_cnt, created_at FROM member_reviews WHERE review_id = ?' . review_lock_suffix($pdo));
        $st->execute([$reviewId]);
        $rv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rv) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到這則短評'];
        }
        if ((int) $rv['member_id'] !== $memberId) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 403, 'code' => 'forbidden', 'message' => '只能編輯自己的短評'];
        }
        if ($rv['status'] === 'hidden') {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 403, 'code' => 'review_hidden', 'message' => '此短評已下架，無法編輯'];
        }
        $pdo->prepare('UPDATE member_reviews SET rating = ?, body = ?, updated_at = ? WHERE review_id = ?')
            ->execute([$v['rating'], $v['body'], $now, $reviewId]);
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
            'review_id'   => $reviewId,
            'book_id'     => (int) $rv['book_id'],
            'member_id'   => $memberId,
            'rating'      => $v['rating'],
            'body'        => $v['body'],
            'status'      => (string) $rv['status'],
            'helpful_cnt' => (int) $rv['helpful_cnt'],
            'created_at'  => (string) $rv['created_at'],
            'updated_at'  => $now,
        ],
    ];
}

/** 刪除自己的短評（ON DELETE CASCADE 會連帶清除按讚與檢舉）。 */
function review_delete(PDO $pdo, int $reviewId, int $memberId): array
{
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT member_id FROM member_reviews WHERE review_id = ?' . review_lock_suffix($pdo));
        $st->execute([$reviewId]);
        $owner = $st->fetchColumn();
        if ($owner === false) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到這則短評'];
        }
        if ((int) $owner !== $memberId) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 403, 'code' => 'forbidden', 'message' => '只能刪除自己的短評'];
        }
        $pdo->prepare('DELETE FROM member_reviews WHERE review_id = ? AND member_id = ?')->execute([$reviewId, $memberId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'status' => 200, 'data' => ['ok' => true, 'review_id' => $reviewId]];
}

/** 切換「實用」按讚（一人一則一次、不能按自己的；交易內重算 helpful_cnt 確保一致）。 */
function review_toggle_helpful(PDO $pdo, int $reviewId, int $memberId): array
{
    $now = review_now_taipei();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT member_id, status FROM member_reviews WHERE review_id = ?' . review_lock_suffix($pdo));
        $st->execute([$reviewId]);
        $rv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rv || $rv['status'] !== 'published') {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 404, 'code' => 'not_found', 'message' => '找不到這則短評'];
        }
        if ((int) $rv['member_id'] === $memberId) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 403, 'code' => 'own_review', 'message' => '不能按自己短評的實用'];
        }

        $chk = $pdo->prepare('SELECT 1 FROM review_helpful WHERE review_id = ? AND member_id = ?');
        $chk->execute([$reviewId, $memberId]);
        if ($chk->fetchColumn() !== false) {
            $pdo->prepare('DELETE FROM review_helpful WHERE review_id = ? AND member_id = ?')->execute([$reviewId, $memberId]);
            $helpful = false;
        } else {
            $pdo->prepare('INSERT INTO review_helpful (review_id, member_id, created_at) VALUES (?, ?, ?)')->execute([$reviewId, $memberId, $now]);
            $helpful = true;
        }

        $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM review_helpful WHERE review_id = ?');
        $cntStmt->execute([$reviewId]);
        $cnt = (int) $cntStmt->fetchColumn();

        $pdo->prepare('UPDATE member_reviews SET helpful_cnt = ? WHERE review_id = ?')->execute([$cnt, $reviewId]);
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
            'review_id'   => $reviewId,
            'helpful'     => $helpful,
            'helpful_cnt' => $cnt,
        ],
    ];
}
