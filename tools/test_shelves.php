<?php
declare(strict_types=1);

/**
 * 書目網 M2-2 我的書庫單元與整合測試（SQLite :memory:，不碰正式庫；Asana 1218125899197458）。
 * 執行：php tools/test_shelves.php
 */

require_once dirname(__DIR__) . '/app/lib/shelves.php';

$pass = 0;
$fail = 0;

function check(bool $cond, string $name): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
    } else {
        $fail++;
        fwrite(STDERR, "FAIL: {$name}\n");
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('
    CREATE TABLE members (
        member_id INTEGER PRIMARY KEY AUTOINCREMENT,
        sso_id INTEGER NOT NULL UNIQUE,
        name TEXT NOT NULL,
        avatar_url TEXT NULL,
        created_at TEXT NOT NULL,
        last_login_at TEXT NOT NULL,
        shelf_public INTEGER NOT NULL DEFAULT 0,
        shelf_indexable INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE books (
        book_id INTEGER PRIMARY KEY,
        title TEXT NOT NULL,
        author TEXT NULL,
        cover_url TEXT NULL,
        is_published INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE member_books (
        member_id INTEGER NOT NULL,
        book_id INTEGER NOT NULL,
        state TEXT NOT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        PRIMARY KEY (member_id, book_id),
        FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
        FOREIGN KEY (book_id) REFERENCES books(book_id)
    );
');

$pdo->exec("INSERT INTO members (member_id, sso_id, name, avatar_url, created_at, last_login_at) VALUES
    (1, 90001, '小熊讀者', 'https://example.org/a.png', '2026-12-01 10:00:00', '2026-12-24 08:00:00'),
    (2, 90002, '牧師甲', NULL, '2026-12-02 10:00:00', '2026-12-24 08:00:00')");
$pdo->exec("INSERT INTO books (book_id, title, author, cover_url, is_published) VALUES
    (101, '正反不合', '周功和', 'https://img.example.org/101.jpg', 1),
    (102, '認識神', '巴刻', NULL, 1),
    (103, '已下架商品', '無', NULL, 0),
    (201, '主檔書', '作者A', NULL, 1),
    (202, '副檔書', '作者A', NULL, 1)");

// 1. state 驗證：只收三態
check(shelf_valid_state('want') === 'want', 'valid want');
check(shelf_valid_state('reading') === 'reading', 'valid reading');
check(shelf_valid_state('read') === 'read', 'valid read');
check(shelf_valid_state('dropped') === null, 'reject 4th state');
check(shelf_valid_state(123) === null, 'reject non-string state');
$rBad = shelf_set_book_state($pdo, 1, 101, 'favorite');
check(!$rBad['ok'] && $rBad['status'] === 400 && $rBad['code'] === 'bad_state', '4th state returns 400');

// 2. 下架書與不存在的書 → 404
$rUnpub = shelf_set_book_state($pdo, 1, 103, 'want');
check(!$rUnpub['ok'] && $rUnpub['status'] === 404, 'unpublished book rejected 404');
$rNoBook = shelf_set_book_state($pdo, 1, 9999, 'want');
check(!$rNoBook['ok'] && $rNoBook['status'] === 404, 'nonexistent book rejected 404');

// 3. 同一本連按兩次只有一列；want -> reading -> read：updated_at 變、created_at 不變
$t1 = 1766534400; // 2025-12-24 08:00:00+08
$t2 = $t1 + 60;
$t3 = $t1 + 120;
$r1 = shelf_set_book_state($pdo, 1, 101, 'want', $t1);
$r1b = shelf_set_book_state($pdo, 1, 101, 'want', $t1 + 10);
check($r1['ok'] && $r1b['ok'], 'double add succeeds');
check((int) $pdo->query('SELECT COUNT(*) FROM member_books WHERE member_id = 1 AND book_id = 101')->fetchColumn() === 1, 'idempotent single row');
$row1 = $pdo->query('SELECT state, created_at, updated_at FROM member_books WHERE member_id = 1 AND book_id = 101')->fetch(PDO::FETCH_ASSOC);
$r2 = shelf_set_book_state($pdo, 1, 101, 'reading', $t2);
$r3 = shelf_set_book_state($pdo, 1, 101, 'read', $t3);
$row3 = $pdo->query('SELECT state, created_at, updated_at FROM member_books WHERE member_id = 1 AND book_id = 101')->fetch(PDO::FETCH_ASSOC);
check($r2['ok'] && $r3['ok'] && $row3['state'] === 'read', 'state updated to read');
check($row3['created_at'] === $row1['created_at'], 'created_at preserved across transitions');
check($row3['updated_at'] > $row1['updated_at'], 'updated_at advances across transitions');
check(shelf_get_book_state($pdo, 1, 101) === 'read', 'get_book_state returns read');

// 4. 移出書庫真刪；重加是新的一列（created_at 更新）
$rm = shelf_remove_book($pdo, 1, 101);
check($rm['ok'] && $rm['data']['removed'] === true && $rm['data']['state'] === null, 'remove deletes row');
check(shelf_get_book_state($pdo, 1, 101) === null, 'state null after remove');
check((int) $pdo->query('SELECT COUNT(*) FROM member_books WHERE member_id = 1 AND book_id = 101')->fetchColumn() === 0, 'truly deleted from DB');
$t4 = $t1 + 300;
shelf_set_book_state($pdo, 1, 101, 'want', $t4);
$row4 = $pdo->query('SELECT created_at FROM member_books WHERE member_id = 1 AND book_id = 101')->fetch(PDO::FETCH_ASSOC);
check($row4['created_at'] > $row1['created_at'], 're-add creates new row with fresh created_at');

// 5. 書被下架後列表與計數不含它、重新上架後回來
shelf_set_book_state($pdo, 1, 102, 'reading', $t4 + 10);
$cBefore = shelf_counts($pdo, 1);
check($cBefore['total'] === 2 && $cBefore['want'] === 1 && $cBefore['reading'] === 1, 'counts before unpublish');
$pdo->exec('UPDATE books SET is_published = 0 WHERE book_id = 102');
$cHidden = shelf_counts($pdo, 1);
$lHidden = shelf_list_books($pdo, 1, 'reading', 1, 30, true);
check($cHidden['total'] === 1 && $cHidden['reading'] === 0 && $lHidden['items'] === [], 'unpublished book hidden from counts and list');
check(shelf_get_book_state($pdo, 1, 102) === null, 'unpublished book state returns null');
$pdo->exec('UPDATE books SET is_published = 1 WHERE book_id = 102');
$cRestored = shelf_counts($pdo, 1);
check($cRestored['total'] === 2 && $cRestored['reading'] === 1, 'republished book returns automatically');

// 6. 上限 5,000 本（以參數 maxBooks=2 測試邊界：第 3 本回 409，改既有書狀態仍可）
$rFull = shelf_set_book_state($pdo, 1, 201, 'want', $t4 + 20, 2);
check(!$rFull['ok'] && $rFull['status'] === 409 && $rFull['code'] === 'shelf_full', 'exceeding max books returns 409');
$rUpdAtCap = shelf_set_book_state($pdo, 1, 102, 'read', $t4 + 25, 2);
check($rUpdAtCap['ok'] && $rUpdAtCap['data']['state'] === 'read', 'updating existing book still works at cap');

// 7. 公開書庫與搜尋引擎收錄規則（熊哥 12/24 定案：預設不公開；公開時預設允許收錄、會員可取消；0 本空書庫仍 noindex）
check(shelf_public_view($pdo, 2) === null, 'default shelf_public=0 returns null (404)');
check(shelf_public_view($pdo, 99999) === null, 'nonexistent member returns null (404)');
$s2Open = shelf_update_settings($pdo, 2, true); // 不傳 indexable，保留預設 1
check($s2Open['ok'] && $s2Open['data']['public'] === true && $s2Open['data']['indexable'] === true, 'opening public defaults indexable=true');
$pubEmpty = shelf_public_view($pdo, 2);
check($pubEmpty !== null && $pubEmpty['allow_index'] === false, 'public empty shelf (0 books) still forces noindex');
shelf_set_book_state($pdo, 2, 101, 'want', $t4 + 30);
$pubWithBook = shelf_public_view($pdo, 2, 'want');
check($pubWithBook !== null && $pubWithBook['allow_index'] === true, 'public shelf with >=1 book and indexable=true allows indexing');
$pubJson = json_encode($pubWithBook, JSON_UNESCAPED_UNICODE);
check(!str_contains($pubJson, 'sso_id') && !str_contains($pubJson, '90002') && !str_contains($pubJson, 'created_at') && !str_contains($pubJson, 'updated_at'),
    'public shelf view leaks neither sso_id nor timestamps');
$s2NoIdx = shelf_update_settings($pdo, 2, true, false);
check($s2NoIdx['ok'] && $s2NoIdx['data']['public'] === true && $s2NoIdx['data']['indexable'] === false, 'member can disable search engine indexing');
$pubNoIdx = shelf_public_view($pdo, 2, 'want');
check($pubNoIdx !== null && $pubNoIdx['allow_index'] === false, 'public shelf with indexable=false forces noindex');
$s2Close = shelf_update_settings($pdo, 2, false);
check($s2Close['ok'] && $s2Close['data']['public'] === false, 'closing public succeeds');
check(shelf_public_view($pdo, 2) === null, 'closed public shelf returns null (404) again');
$sBad = shelf_update_settings($pdo, 2, 'yes');
check(!$sBad['ok'] && $sBad['status'] === 400, 'non-bool public rejected 400');

// 8. 限流：每小時上限內通過，第 N+1 次被擋，視窗過期後恢復
$rlDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_shelf_rl_' . getmypid() . '_' . mt_rand(1000, 9999);
$rlOk = true;
for ($i = 0; $i < 5; $i++) {
    if (!shelf_rate_limit(77, $rlDir, 10000 + $i, 5)) {
        $rlOk = false;
    }
}
check($rlOk, 'rate limit allows up to limit');
check(shelf_rate_limit(77, $rlDir, 10010, 5) === false, 'rate limit blocks N+1th request');
check(shelf_rate_limit(77, $rlDir, 10000 + SHELF_RATE_WINDOW + 10, 5) === true, 'rate limit recovers after 1h window');
@unlink($rlDir . DIRECTORY_SEPARATOR . 'm_77.json');
@rmdir($rlDir);

// 9. 重複書合併（shelf_merge_book）：只收副檔→搬主檔；主副都有→留 updated_at 較新者與較早 created_at；不留孤兒可安全刪副檔
// 會員 1：只收副檔 202
shelf_set_book_state($pdo, 1, 202, 'want', $t4 + 40);
// 會員 2：主檔 201 較舊（want），副檔 202 較新（read）→ 合併後應為 read 且 created_at 取主檔較早時間
shelf_set_book_state($pdo, 2, 201, 'want', $t4 + 50);
shelf_set_book_state($pdo, 2, 202, 'read', $t4 + 100);
shelf_merge_book($pdo, 201, 202);
check((int) $pdo->query('SELECT COUNT(*) FROM member_books WHERE book_id = 202')->fetchColumn() === 0, 'merge leaves 0 rows on dup book');
check(shelf_get_book_state($pdo, 1, 201) === 'want', 'merge moves dup-only member book to primary');
$m2Merged = $pdo->query('SELECT state, created_at, updated_at FROM member_books WHERE member_id = 2 AND book_id = 201')->fetch(PDO::FETCH_ASSOC);
check($m2Merged['state'] === 'read' && $m2Merged['created_at'] === shelf_now_taipei($t4 + 50) && $m2Merged['updated_at'] === shelf_now_taipei($t4 + 100),
    'merge keeps newer state/updated_at and earliest created_at');
$pdo->exec('DELETE FROM books WHERE book_id = 202'); // FK ON：若沒搬乾淨這裡會拋錯
check(true, 'deleting dup book succeeds under FK after shelf_merge_book');

// 10. 刪帳號時 ON DELETE CASCADE 清空該會員 member_books
$pdo->exec('DELETE FROM members WHERE member_id = 1');
check((int) $pdo->query('SELECT COUNT(*) FROM member_books WHERE member_id = 1')->fetchColumn() === 0, 'deleting member cascades member_books');
check((int) $pdo->query('SELECT COUNT(*) FROM member_books WHERE member_id = 2')->fetchColumn() > 0, 'other member shelf untouched');

// 11. 靜態安全與契約守衛
$apiSrc   = (string) file_get_contents(dirname(__DIR__) . '/public/api/index.php');
$shelfSrc = (string) file_get_contents(dirname(__DIR__) . '/public/shelf.php');
$bookSrc  = (string) file_get_contents(dirname(__DIR__) . '/public/book.php');
$meSrc    = (string) file_get_contents(dirname(__DIR__) . '/public/me.php');
$mergeSrc = (string) file_get_contents(dirname(__DIR__) . '/tools/merge_duplicate_books.php');
$migSrc   = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/2026-12-24_member_books.sql');

check(!str_contains($bookSrc, 'member_session') && !str_contains($bookSrc, 'member_current'),
    'book.php never starts member session in PHP (identical HTML for logged-in & anonymous)');
check(str_contains($bookSrc, '/me/books/') && str_contains($bookSrc, 'aria-expanded') && str_contains($bookSrc, 'Escape'),
    'book.php fetches shelf state via JS with accessible menu');
check(str_contains($apiSrc, "'/me/books'") && str_contains($apiSrc, "'/me/shelf'") && str_contains($apiSrc, '#^/members/(\d+)/books$#'),
    'api/index.php exposes all 6 M2-2 endpoints');
check(str_contains($apiSrc, "header_remove('Access-Control-Allow-Origin')") && str_contains($apiSrc, "header('Cache-Control: no-store')"),
    'api/index.php removes CORS wildcard and sets no-store on private endpoints');
// 只看 get_me_book() 這一支：整份檔案裡別的端點也有同一句，光看整份會誤判成有改到
$meBookFn = preg_match('/^function get_me_book\(.*?^}/ms', $apiSrc, $mm) ? $mm[0] : '';
check(str_contains($meBookFn, "isset(\$_COOKIE[MEMBER_SESSION_NAME])") && !str_contains($apiSrc, "_COOKIE['books_member"),
    'GET /api/me/books/{id} checks MEMBER_SESSION_NAME cookie before starting session');
check(str_contains($shelfSrc, 'rel="canonical"') && str_contains($shelfSrc, 'noindex') && str_contains($shelfSrc, 'member_check_csrf()') && !str_contains($shelfSrc, 'sso_id'),
    'shelf.php handles canonical/noindex/CSRF and never exposes sso_id');
check(str_contains($meSrc, '/shelf.php'), 'me.php links to /shelf.php');
check(str_contains($mergeSrc, 'shelf_merge_book($pdo,') && strpos($mergeSrc, 'shelf_merge_book($pdo,') < strpos($mergeSrc, '$stDelBook->execute'),
    'merge_duplicate_books.php calls shelf_merge_book before deleting dup book');
check(str_contains($migSrc, 'ON DELETE CASCADE') && str_contains($migSrc, 'shelf_public') && str_contains($migSrc, 'shelf_indexable'),
    'migration defines cascade FK, shelf_public, and shelf_indexable');

echo "PASS {$pass} / FAIL {$fail}\n";
exit($fail > 0 ? 1 : 0);
