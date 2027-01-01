<?php
declare(strict_types=1);

/**
 * 會員建議分類修改單元／整合與靜態安全測試（不連 MariaDB，使用純函式＋SQLite :memory:）。
 * 用法：php tools/test_category_suggestions.php
 * 對應 Asana 1219954691392791。
 */

$root = dirname(__DIR__);
require_once $root . '/app/lib/category_suggestions.php';

$pass = 0;
$fail = 0;
function check(bool $ok, string $msg): void
{
    global $pass, $fail;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $msg . PHP_EOL;
    $ok ? $pass++ : $fail++;
}

echo "1. 純函式驗證\n";
[$r, $err] = cat_suggest_clean_reason("  談職場倫理\n與工作見證  ");
check($r === '談職場倫理 與工作見證' && $err === null, '理由去頭尾空白與折疊換行');
[$r, $err] = cat_suggest_clean_reason(str_repeat('字', 301));
check($err !== null, '超過 300 字阻擋');
[$r, $err] = cat_suggest_clean_reason(str_repeat('字', 300));
check($err === null && mb_strlen($r, 'UTF-8') === 300, '剛好 300 字放行');
[$n, $nerr] = cat_suggest_clean_note('   ');
check($n === null && $nerr === null, '空白審核備註轉 null');
[$n, $nerr] = cat_suggest_clean_note(str_repeat('備', 256));
check($nerr !== null, '超過 255 字審核備註阻擋');

echo "2. SQLite :memory: 端到端交易測試（送出／防重複／限流／核可改分類鎖定／駁回重提／樂觀鎖）\n";
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "  (跳過 SQLite 測試：此 PHP 未啟用 pdo_sqlite)\n";
} else {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("
        CREATE TABLE categories (
            category_id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE books (
            book_id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            author TEXT NULL,
            category_id INTEGER NULL,
            is_published INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE members (
            member_id INTEGER PRIMARY KEY AUTOINCREMENT,
            sso_id INTEGER NOT NULL UNIQUE,
            name TEXT NOT NULL
        );
        CREATE TABLE subjects (
            subject_id INTEGER PRIMARY KEY AUTOINCREMENT,
            scheme TEXT NOT NULL,
            code TEXT NOT NULL,
            label TEXT NOT NULL,
            UNIQUE(scheme, code, label)
        );
        CREATE TABLE book_subjects (
            book_id INTEGER NOT NULL,
            subject_id INTEGER NOT NULL,
            weight INTEGER NOT NULL DEFAULT 1,
            PRIMARY KEY (book_id, subject_id)
        );
        CREATE TABLE book_category_locks (
            book_id INTEGER PRIMARY KEY,
            category_id INTEGER NOT NULL,
            reason TEXT NOT NULL DEFAULT '',
            locked_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        );
        CREATE TABLE category_suggestions (
            suggestion_id INTEGER PRIMARY KEY AUTOINCREMENT,
            book_id INTEGER NOT NULL REFERENCES books(book_id),
            member_id INTEGER NOT NULL REFERENCES members(member_id) ON DELETE CASCADE,
            current_category_id INTEGER NULL,
            suggested_category_id INTEGER NOT NULL REFERENCES categories(category_id),
            reason TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'pending',
            pending_flag INTEGER NULL DEFAULT 1,
            reviewed_by TEXT NULL,
            reviewed_at TEXT NULL,
            review_note TEXT NULL,
            created_at TEXT NOT NULL,
            UNIQUE (book_id, member_id, pending_flag)
        );
    ");
    $pdo->exec("
        INSERT INTO categories (category_id, code, name, sort_order) VALUES
          (1, 'A', '聖經研讀', 1),
          (2, 'U', '職場工作', 2),
          (3, 'B', '靈修禱告', 3);
        INSERT INTO books (book_id, title, author, category_id, is_published) VALUES
          (100, '工作與呼召', '作者甲', 1, 1),
          (101, '已下架測試書', '作者乙', 1, 0),
          (102, '禱告操練', '作者丙', 1, 1);
        INSERT INTO members (member_id, sso_id, name) VALUES
          (10, 1001, '會員甲'),
          (11, 1002, '會員乙');
    ");

    check(cat_suggest_table_exists($pdo), '偵測 category_suggestions 表存在');

    // 陰性對照：下架書／不存在書／同分類／不存在分類
    $res = cat_suggest_submit($pdo, 101, 10, 2, '測試');
    check(!$res['ok'] && $res['error'] === 'not_found', '已下架書不收建議');
    $res = cat_suggest_submit($pdo, 999, 10, 2, '測試');
    check(!$res['ok'] && $res['error'] === 'not_found', '不存在的書不收建議');
    $res = cat_suggest_submit($pdo, 100, 10, 1, '測試');
    check(!$res['ok'] && $res['error'] === 'same_category', '與目前分類相同時阻擋');
    $res = cat_suggest_submit($pdo, 100, 10, 99, '測試');
    check(!$res['ok'] && $res['error'] === 'bad_category', '不存在分類阻擋');

    // 正常送出
    $res = cat_suggest_submit($pdo, 100, 10, 2, '本書專談職場倫理');
    check($res['ok'] && $res['suggestion_id'] === 1 && $res['suggested_category_name'] === '職場工作', '會員甲正常送出建議 #1');

    // 同一人同書不可重複待審
    $dup = cat_suggest_submit($pdo, 100, 10, 3, '再提一次');
    check(!$dup['ok'] && $dup['error'] === 'duplicate_pending', '同一會員對同一本書重複待審阻擋');

    // 查會員待審狀態
    $pend = cat_suggest_member_pending($pdo, 100, 10);
    check($pend !== null && $pend['suggestion_id'] === 1 && $pend['suggested_category_name'] === '職場工作', '讀回會員待審建議');

    // 會員乙也提同書同目標分類（應在核可 #1 時一併結案）
    $res2 = cat_suggest_submit($pdo, 100, 11, 2, '我也覺得是職場類');
    check($res2['ok'] && $res2['suggestion_id'] === 2, '會員乙同書同目標建議 #2 送出');

    // 樂觀鎖陰性對照（seen 不符不動作）
    $staleErr = cat_suggest_admin_action($pdo, 1, 'approve', 'admin@ccnda.org', '', 'pending:999');
    check($staleErr !== null, '過期 seen 樂觀鎖攔截');

    // 核可 #1：改 books.category_id、補 cat 標籤、寫入 book_category_locks、#2 同步 approved
    $err = cat_suggest_admin_action($pdo, 1, 'approve', 'admin@ccnda.org', '確認屬職場類', 'pending:1');
    check($err === null, '管理員核可建議 #1 成功');

    $newCat = (int) $pdo->query('SELECT category_id FROM books WHERE book_id = 100')->fetchColumn();
    check($newCat === 2, 'books.category_id 已更新為 2（職場工作）');

    $lockCat = (int) $pdo->query('SELECT category_id FROM book_category_locks WHERE book_id = 100')->fetchColumn();
    check($lockCat === 2, 'book_category_locks 已鎖定為分類 2');

    $bsCnt = (int) $pdo->query(
        "SELECT COUNT(*) FROM book_subjects bs JOIN subjects s ON s.subject_id = bs.subject_id
          WHERE bs.book_id = 100 AND s.scheme = 'cat' AND s.code = 'U' AND s.label = '職場工作'"
    )->fetchColumn();
    check($bsCnt === 1, 'book_subjects 已同步寫入 cat 職場工作標籤');

    $s2 = $pdo->query('SELECT status, pending_flag, review_note FROM category_suggestions WHERE suggestion_id = 2')->fetch(PDO::FETCH_ASSOC);
    check($s2['status'] === 'approved' && $s2['pending_flag'] === null, '同書同目標待審建議 #2 一併核可且清空 pending_flag');

    // 已處理不可重核
    $again = cat_suggest_admin_action($pdo, 1, 'reject', 'admin@ccnda.org');
    check($again !== null, '已結案建議不可再次審核');

    // 駁回流程：不動書目分類，且清空 pending_flag 後會員可重新送出
    $res3 = cat_suggest_submit($pdo, 102, 10, 2, '試提職場');
    check($res3['ok'], '書 #102 送出建議 #3');
    $rejErr = cat_suggest_admin_action($pdo, (int) $res3['suggestion_id'], 'reject', 'admin@ccnda.org', '內容以禱告為主', 'pending:1');
    check($rejErr === null, '管理員駁回建議 #3 成功');
    $cat102 = (int) $pdo->query('SELECT category_id FROM books WHERE book_id = 102')->fetchColumn();
    check($cat102 === 1, '駁回後 books.category_id 維持原分類 1');
    $res4 = cat_suggest_submit($pdo, 102, 10, 3, '改建議靈修禱告');
    check($res4['ok'], '駁回後會員可對同書提出新建議（pending_flag 已釋放）');

    // 每小時限流測試（CAT_SUGGEST_HOURLY_LIMIT）
    for ($b = 200; $b < 200 + CAT_SUGGEST_HOURLY_LIMIT; $b++) {
        $pdo->prepare('INSERT INTO books (book_id, title, category_id, is_published) VALUES (?, ?, 1, 1)')
            ->execute([$b, "限流書{$b}"]);
    }
    $hitLimit = false;
    for ($b = 200; $b < 200 + CAT_SUGGEST_HOURLY_LIMIT; $b++) {
        $rl = cat_suggest_submit($pdo, $b, 10, 2, '');
        if (!$rl['ok'] && $rl['error'] === 'rate_limited') {
            $hitLimit = true;
            break;
        }
    }
    check($hitLimit, '超過每小時上限（' . CAT_SUGGEST_HOURLY_LIMIT . ' 筆）觸發 rate_limited');

    // 合併重複書搬移測試（含同會員雙 pending 衝突、單方 pending、既有歷史列、刪副檔外鍵通過）
    $pdo->exec("
        INSERT INTO books (book_id, title, author, category_id, is_published) VALUES
          (300, '合併主檔書', '作者丁', 1, 1),
          (301, '合併副檔書', '作者丁', 1, 1);
        INSERT INTO members (member_id, sso_id, name) VALUES
          (12, 1003, '會員丙'),
          (13, 1004, '會員丁');
    ");
    // 會員丙：主檔 #300 與副檔 #301 皆有待審（合併時副檔應先結案成 rejected + pending_flag=NULL 再搬）
    $mPrim = cat_suggest_submit($pdo, 300, 12, 2, '主檔建議職場');
    $mDup  = cat_suggest_submit($pdo, 301, 12, 3, '副檔建議靈修');
    // 會員丁：只有副檔 #301 有待審（合併後應維持 pending 並搬到主檔 #300）
    $mOnlyDup = cat_suggest_submit($pdo, 301, 13, 2, '僅副檔待審');
    // 會員丙：副檔 #301 另有一筆已結案歷史紀錄（pending_flag=NULL，應直接隨搬移保留）
    $pdo->exec(
        "INSERT INTO category_suggestions
            (book_id, member_id, current_category_id, suggested_category_id, reason, status, pending_flag, reviewed_by, reviewed_at, review_note, created_at)
         VALUES (301, 12, 1, 2, '先前歷史建議', 'rejected', NULL, 'admin@ccnda.org', datetime('now', '+8 hours'), '先前已駁回', datetime('now', '+8 hours'))"
    );
    $histId = (int) $pdo->lastInsertId();
    check($mPrim['ok'] && $mDup['ok'] && $mOnlyDup['ok'], '重複書合併測試前置建議建立成功');

    // 陰性對照：搬移前直接刪副檔書應撞外鍵失敗
    $fkBlocked = false;
    try {
        $pdo->exec('DELETE FROM books WHERE book_id = 301');
    } catch (PDOException $e) {
        $fkBlocked = true;
    }
    check($fkBlocked, '未搬移前刪除副檔書會被 fk_cs_book 攔截');

    // 執行合併搬移並刪除副檔書
    $movedCnt = cat_suggest_merge_book($pdo, 300, 301);
    check($movedCnt === 3, 'cat_suggest_merge_book 回傳搬移筆數為 3');

    $delOk = false;
    try {
        $pdo->exec('DELETE FROM books WHERE book_id = 301');
        $delOk = true;
    } catch (PDOException $e) {
        $delOk = false;
    }
    check($delOk, '搬移後刪除副檔書 #301 成功通過外鍵檢查');

    $leftDup = (int) $pdo->query('SELECT COUNT(*) FROM category_suggestions WHERE book_id = 301')->fetchColumn();
    check($leftDup === 0, '副檔書 #301 已無殘留分類建議列');

    $rowPrim = $pdo->query('SELECT book_id, status, pending_flag FROM category_suggestions WHERE suggestion_id = ' . (int) $mPrim['suggestion_id'])->fetch(PDO::FETCH_ASSOC);
    check((int) $rowPrim['book_id'] === 300 && $rowPrim['status'] === 'pending' && (int) $rowPrim['pending_flag'] === 1, '主檔原待審建議維持 pending');

    $rowDupClosed = $pdo->query('SELECT book_id, status, pending_flag, reviewed_by, review_note FROM category_suggestions WHERE suggestion_id = ' . (int) $mDup['suggestion_id'])->fetch(PDO::FETCH_ASSOC);
    check(
        (int) $rowDupClosed['book_id'] === 300
        && $rowDupClosed['status'] === 'rejected'
        && $rowDupClosed['pending_flag'] === null
        && $rowDupClosed['reviewed_by'] === 'system:merge'
        && str_contains((string) $rowDupClosed['review_note'], '重複書合併'),
        '同會員衝突的副檔待審已先結案為 rejected、清空 pending_flag 並標註重複書合併後搬至主檔'
    );

    $rowOnlyDup = $pdo->query('SELECT book_id, status, pending_flag FROM category_suggestions WHERE suggestion_id = ' . (int) $mOnlyDup['suggestion_id'])->fetch(PDO::FETCH_ASSOC);
    check((int) $rowOnlyDup['book_id'] === 300 && $rowOnlyDup['status'] === 'pending' && (int) $rowOnlyDup['pending_flag'] === 1, '僅副檔有待審的會員建議維持 pending 並搬至主檔');

    $rowHist = $pdo->query('SELECT book_id, status, pending_flag, review_note FROM category_suggestions WHERE suggestion_id = ' . $histId)->fetch(PDO::FETCH_ASSOC);
    check((int) $rowHist['book_id'] === 300 && $rowHist['status'] === 'rejected' && $rowHist['pending_flag'] === null && $rowHist['review_note'] === '先前已駁回', '副檔歷史已結案紀錄完整搬至主檔且不改動原審核備註');

    // 邊界：同書號或無效書號不動作
    check(cat_suggest_merge_book($pdo, 300, 300) === 0 && cat_suggest_merge_book($pdo, 0, 300) === 0, '同書號或無效書號呼叫 cat_suggest_merge_book 安全回傳 0');
}

echo "3. 靜態安全守衛檢查\n";
$adminSrc = (string) file_get_contents($root . '/public/admin/category_suggestions.php');
check(str_contains($adminSrc, 'cf_access_user('), '後台頁走 cf_access_user() 驗證');
check(str_contains($adminSrc, "session_name('books_admin')"), '後台頁沿用 books_admin session');
check(str_contains($adminSrc, 'hash_equals(') && str_contains($adminSrc, 'HTTP_ORIGIN'), '後台頁檢查 CSRF 與 Origin');
check(str_contains($adminSrc, 'Cache-Control: no-store'), '後台頁帶 no-store');
check(str_contains($adminSrc, '<!--email_off-->'), '後台頁含 email_off 防 Cloudflare 混淆');

$jsSrc = (string) file_get_contents($root . '/public/assets/category_suggest.js');
check(!preg_match('/\.\s*(?:innerHTML|outerHTML)\b/', $jsSrc), '前台 category_suggest.js 不使用 .innerHTML／.outerHTML');
check(str_contains($jsSrc, 'X-CSRF-Token') && str_contains($jsSrc, 'same-origin'), '前台 POST 帶 CSRF 與 same-origin');

$apiSrc = (string) file_get_contents($root . '/public/api/index.php');
check(str_contains($apiSrc, 'category-suggestion') && str_contains($apiSrc, 'category-suggestions'), 'API 掛載 GET/POST 分類建議端點');

$bookSrc = (string) file_get_contents($root . '/public/book.php');
check(str_contains($bookSrc, "asset_url('/assets/category_suggest.js')"), 'book.php 以 asset_url() 載入 category_suggest.js');

$mergeSrc = (string) file_get_contents($root . '/tools/merge_duplicate_books.php');
check(
    str_contains($mergeSrc, 'cat_suggest_table_exists(') && str_contains($mergeSrc, 'cat_suggest_merge_book('),
    'tools/merge_duplicate_books.php 具表存在檢查並於刪副檔前呼叫 cat_suggest_merge_book()'
);

echo "\n通過 {$pass}、失敗 {$fail}\n";
exit($fail === 0 ? 0 : 1);
