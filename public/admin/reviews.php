<?php
declare(strict_types=1);

/**
 * 後台：被檢舉短評（M2-4 A2／A2b／A3；Asana 1218124616097280）。
 *
 * 熊叔叔 2026-11-27 TG「甲 可以，照這樣開工」：沿用 /admin/（Cloudflare Access＋JWT），先做被檢舉短評。
 * 熊叔叔 2026-12-06（小秘決策佇列轉達）：②乙 同一則被 N 位（設定值，預設 3）不同會員檢舉先自動隱藏，
 *   管理員看過再恢復或下架；隱藏要能一鍵恢復，不真的刪。
 *
 * 分頁：待處理（自動隱藏的排最上面，再依檢舉人數多到少）／已下架／已處理／依編號下架。
 * 動作都走 app/lib/review_reports.php 的 review_admin_action()；版型、登入、CSRF、無障礙寫法照 dup.php。
 */

require dirname(__DIR__, 2) . '/app/lib/db.php';
require dirname(__DIR__, 2) . '/app/lib/cf_access.php';
require dirname(__DIR__, 2) . '/app/lib/release.php';
require dirname(__DIR__, 2) . '/app/lib/admin_nav.php';
require dirname(__DIR__, 2) . '/app/lib/review_reports.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');     // 理由見 index.php（no-referrer 會讓表單 Origin 變 "null"）
header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

const PAGE_SIZE = 20;
const TABS = ['pending' => '待處理', 'hidden' => '已下架', 'done' => '已處理', 'byid' => '依編號下架'];
const ACTION_LABEL = ['hide' => '已下架', 'keep' => '已維持公開', 'restore' => '已恢復公開'];

function e(mixed $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function deny_page(int $code, string $msg): never
{
    http_response_code($code);
    // 無障礙驗收（M2-4）：補 lang、main、h1，讀屏才知道語言與這頁在說什麼
    echo '<!DOCTYPE html><html lang="zh-Hant"><meta charset="utf-8"><title>後台</title>'
        . '<main style="font:16px sans-serif;margin:2em"><h1 style="font-size:1.25em">屬靈共同書目後台</h1><p>'
        . e($msg) . '</p></main>';
    exit;
}

/** 從「短評編號」或含 #review-123／?review=123 的網址取出編號。 */
function parse_review_ref(string $s): int
{
    $s = trim($s);
    if (preg_match('/^\d+$/', $s)) {
        return (int) $s;
    }
    return preg_match('/(?:#review-|[?&]review=)(\d+)/', $s, $m) ? (int) $m[1] : 0;
}

// ── 登入（同 dup.php）─────────────────────────────────
$cfg = app_config()['admin'] ?? [];
$why = null;
$user = cf_access_user($cfg, $why);
if ($user === null) {
    deny_page(403, '無法進入後台：' . $why);
}
$me = $user['email'];

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https');
session_name('books_admin');
session_set_cookie_params(['path' => '/admin/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (($_SESSION['email'] ?? '') !== $me) {
    session_regenerate_id(true);
    $_SESSION = ['email' => $me, 'csrf' => bin2hex(random_bytes(32))];
}

$pdo = db();
$pdo->exec("SET time_zone = '+08:00'");
$hasTable = (bool) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'review_reports'"
)->fetchColumn();
if (!$hasTable) {
    deny_page(503, '找不到 review_reports，請先執行 migration 2026-12-06_member_reviews.sql');
}

$qs = fn (array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';   // ?tab[]=x 這種陣列參數一律當空字串
$tab = isset(TABS[$qs($_GET, 'tab')]) ? $qs($_GET, 'tab') : 'pending';
$error = null;
$preview = null;

// ── 動作（POST → 導回，避免重新整理又送一次）──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))
        || ($origin !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
        deny_page(400, '表單已過期，請回上一頁重新整理後再按一次');
    }
    $back = isset(TABS[$qs($_POST, 'back')]) ? $qs($_POST, 'back') : 'pending';
    $action = $qs($_POST, 'action');
    $rid = (int) ($_POST['review_id'] ?? 0);

    if ($action === 'preview') {             // 依編號下架：先預覽，不寫入
        $rid = parse_review_ref($qs($_POST, 'ref'));
        $tab = 'byid';
        if ($rid <= 0) {
            $error = '看不懂這個編號或網址';
        } else {
            $st = $pdo->prepare('SELECT r.*, b.title, m.name AS author_name,
                                   (SELECT COUNT(*) FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NULL) AS open_cnt
                                   FROM member_reviews r
                                   JOIN books b ON b.book_id = r.book_id JOIN members m ON m.member_id = r.member_id WHERE r.review_id = ?');
            $st->execute([$rid]);
            $preview = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $error = $preview ? null : "找不到第 {$rid} 則短評";
        }
    } elseif (isset(ACTION_LABEL[$action]) && $rid > 0) {
        $error = review_admin_action($pdo, $rid, $action, $me, $qs($_POST, 'reason'), $qs($_POST, 'seen') ?: null);   // 舊頁面沒帶 seen 就不比對
        if ($error === null) {
            header('Location: ?tab=' . $back . '&p=' . max(1, (int) $qs($_POST, 'p')) . '&ok=' . $rid . '&a=' . $action, true, 303);
            exit;
        }
        $tab = $back;
    } else {
        deny_page(400, '參數不對');
    }
}

// ── 列表 ─────────────────────────────────
// 分頁條件只寫一次，數字與列表共用（數字才會跟點進去看到的一樣）
$WHERE = [
    'pending' => REVIEW_PENDING_SQL,
    'hidden'  => "r.status = 'hidden' AND NOT (r.hidden_by <=> 'auto')",
    'done'    => 'EXISTS (SELECT 1 FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NOT NULL)
                  AND NOT ' . REVIEW_PENDING_SQL,
];
$counts = $pdo->query(
    "SELECT
       (SELECT COUNT(*) FROM member_reviews r WHERE {$WHERE['pending']}) AS pending,
       (SELECT COUNT(*) FROM member_reviews WHERE status = 'hidden' AND hidden_by = 'auto') AS auto,
       (SELECT COUNT(*) FROM member_reviews r WHERE {$WHERE['hidden']}) AS hidden,
       (SELECT COUNT(*) FROM member_reviews r WHERE {$WHERE['done']}) AS done"
)->fetch(PDO::FETCH_ASSOC);
$pdo->exec('SET SESSION group_concat_max_len = 65535');   // 預設 1024 bytes，幾則長中文補充就會被截斷

$page = max(1, (int) $qs($_GET, 'p'));
$rows = [];
$total = 0;
$sel = "SELECT r.review_id, r.book_id, r.rating, r.body, r.status, r.hidden_by, r.hidden_at, r.hidden_reason, r.created_at,
               b.title, m.name AS author_name,
               (SELECT COUNT(*) FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NULL) AS open_cnt,
               (SELECT COUNT(*) FROM review_reports x WHERE x.review_id = r.review_id) AS all_cnt,
               (SELECT GROUP_CONCAT(CONCAT(x.reason, ':', COALESCE(x.note, '')) ORDER BY x.created_at SEPARATOR '\x1e')
                  FROM review_reports x WHERE x.review_id = r.review_id AND (x.handled_at IS NULL OR :t = 'done')) AS reasons,
               (SELECT MAX(x.handled_at) FROM review_reports x WHERE x.review_id = r.review_id) AS handled_at,
               (SELECT x.handled_by FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NOT NULL ORDER BY x.handled_at DESC LIMIT 1) AS handled_by,
               (SELECT x.result FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NOT NULL ORDER BY x.handled_at DESC LIMIT 1) AS result
          FROM member_reviews r JOIN books b ON b.book_id = r.book_id JOIN members m ON m.member_id = r.member_id";
$where = $WHERE[$tab] ?? null;
$order = [
    'pending' => "(r.hidden_by = 'auto') DESC, open_cnt DESC, r.review_id",
    'hidden'  => 'r.hidden_at DESC',
    'done'    => 'handled_at DESC',
][$tab] ?? null;
if ($where !== null) {
    $total = (int) $pdo->query("SELECT COUNT(*) FROM member_reviews r WHERE {$where}")->fetchColumn();
    $pages = max(1, (int) ceil($total / PAGE_SIZE));
    $page = min($page, $pages);
    $st = $pdo->prepare("{$sel} WHERE {$where} ORDER BY {$order} LIMIT " . PAGE_SIZE . ' OFFSET ' . (($page - 1) * PAGE_SIZE));
    $st->execute([':t' => $tab]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} else {
    $pages = 1;
}

$flash = null;
if ($qs($_GET, 'ok') !== '') {
    $flash = '第 ' . (int) $qs($_GET, 'ok') . ' 則' . (ACTION_LABEL[$qs($_GET, 'a')] ?? '已處理');
}

/** 一則短評的卡片＋按鈕。 */
function review_card(array $r, string $tab, int $page, bool $isPreview = false): void
{
    $rid = (int) $r['review_id'];
    $auto = $r['status'] === 'hidden' && $r['hidden_by'] === REVIEW_AUTO_BY;
    $reasons = [];
    foreach (array_filter(explode("\x1e", (string) ($r['reasons'] ?? ''))) as $x) {
        [$code, $note] = array_pad(explode(':', $x, 2), 2, '');
        $k = (REVIEW_REPORT_REASONS[$code] ?? $code) . ($note !== '' ? '：' . $note : '');
        $reasons[$k] = ($reasons[$k] ?? 0) + 1;   // 同樣的原因＋補充合併，後面標 ×N
    }
    $hid = "rv{$rid}";
    ?>
<section class="card" aria-labelledby="<?= $hid ?>">
  <h3 id="<?= $hid ?>"><a href="/book/<?= (int) $r['book_id'] ?>#review-<?= $rid ?>" target="_blank" rel="noopener"><?= e($r['title']) ?></a>
    <small>短評 #<?= $rid ?>・<?= e($r['author_name']) ?>・<?= str_repeat('★', (int) $r['rating']) . str_repeat('☆', 5 - (int) $r['rating']) ?><span class="sr">（<?= (int) $r['rating'] ?> 星）</span></small></h3>
  <?php if ($auto): ?><p><span class="tag warn">已自動隱藏</span><?= e($r['hidden_reason']) ?>・<?= e($r['hidden_at']) ?>（前台已經看不到，請決定恢復或下架）</p>
  <?php elseif ($r['status'] === 'hidden'): ?><p><span class="tag danger">已下架</span><?= e($r['hidden_reason']) ?>・<?= e($r['hidden_by']) ?>・<?= e($r['hidden_at']) ?></p>
  <?php endif; ?>
  <blockquote><?= nl2br(e($r['body'])) ?></blockquote>
  <?php if (!$isPreview): ?>
  <p class="meta">檢舉 <?= $tab === 'done' ? (int) $r['all_cnt'] : (int) $r['open_cnt'] ?> 人<?= $reasons ? '：' . e(implode('；', array_map(fn ($k, $n) => $n > 1 ? "{$k} ×{$n}" : $k, array_keys($reasons), $reasons))) : '' ?></p>
  <?php if ($tab === 'done' && $r['handled_at']): ?><p class="meta">處理：<?= e($r['result'] === 'hidden' ? '下架' : '維持公開／恢復') ?>・<?= e($r['handled_by']) ?>・<?= e($r['handled_at']) ?></p><?php endif; ?>
  <?php endif; ?>
  <div class="act">
  <?php if ($r['status'] === 'hidden'): ?>
    <form method="post"><?php hidden_fields($rid, $tab, $page, $r['status'] . ':' . (int) $r['open_cnt']); ?><button name="action" value="restore" class="ok">恢復公開</button></form>
  <?php endif; ?>
  <?php if ($r['status'] === 'published' && !$isPreview && (int) $r['open_cnt'] > 0): ?>
    <form method="post"><?php hidden_fields($rid, $tab, $page, $r['status'] . ':' . (int) $r['open_cnt']); ?><button name="action" value="keep">維持公開</button></form>
  <?php endif; ?>
  <?php if ($r['status'] === 'published' || $auto): ?>
    <form method="post" class="hide"><?php hidden_fields($rid, $tab, $page, $r['status'] . ':' . (int) $r['open_cnt']); ?>
      <label for="why<?= $rid ?>">下架原因（必填）</label>
      <input id="why<?= $rid ?>" name="reason" required maxlength="255" autocomplete="off">
      <button name="action" value="hide" class="danger"><?= $auto ? '確認下架' : '下架' ?></button>
    </form>
  <?php endif; ?>
  </div>
</section>
<?php
}

function hidden_fields(int $rid, string $tab, int $page, string $seen): void
{
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="review_id" value="' . $rid . '">'
        . '<input type="hidden" name="back" value="' . e($tab) . '">'
        . '<input type="hidden" name="p" value="' . $page . '">'
        . '<input type="hidden" name="seen" value="' . e($seen) . '">';
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>被檢舉短評｜屬靈共同書目後台</title>
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
/* 色票與版型同 public/admin/dup.php */
:root{
  --paper:#f2f6f9; --card:#ffffff; --ink:#14303c; --ink-soft:#5c7482;
  --gold:#0e6d94; --gold-soft:#f0c04a; --line:#e2e8ee; --accent:#177da8;
  --danger:#b42318; --warn:#b54708; --ok:#067647;
}
*{box-sizing:border-box}
body{margin:0;background:var(--paper);color:var(--ink);
  font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.8}
a{color:var(--gold);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}
header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:1100px;margin:0 auto;padding:20px 20px 14px;
  display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em}
.hd-title a{color:var(--ink);display:inline-flex;align-items:center;gap:.4em;text-decoration:none}
.hd-title small{font-size:.8rem;letter-spacing:.06em;color:var(--ink-soft);font-weight:500}
.brand-logo{height:34px;width:34px;flex:0 0 auto}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
main{max-width:1100px;margin:28px auto 0;padding:0 20px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 14px;border-bottom:1px solid var(--line)}
.tabs a{padding:6px 14px;border:1px solid transparent;border-bottom:none;border-radius:8px 8px 0 0;color:var(--ink-soft);text-decoration:none}
.tabs a.on{background:var(--card);border-color:var(--line);color:var(--ink);font-weight:700;margin-bottom:-1px}
.note{color:var(--ink-soft);font-size:.92rem;margin:0 0 14px}
.flash{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--ok);border-radius:6px;padding:8px 12px;margin-bottom:14px}
.err{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--danger);border-radius:6px;padding:8px 12px;margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin-bottom:18px}
h3{font-size:1.02rem;margin:0 0 6px;line-height:1.5}
h3 small{font-size:.82rem;color:var(--ink-soft);font-weight:400;margin-left:.4em}
blockquote{margin:8px 0;padding:8px 12px;border-left:3px solid var(--line);background:var(--paper);border-radius:4px;overflow-wrap:anywhere}
.meta{font-size:.88rem;color:var(--ink-soft);margin:4px 0}
.tag{display:inline-block;font-size:.76rem;padding:0 9px;border-radius:10px;border:1px solid currentColor;margin:0 8px 2px 0}
.tag.warn{color:var(--warn)} .tag.danger{color:var(--danger)}
.act{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-top:8px}
.act form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.act label{font-size:.85rem;color:var(--ink-soft)}
.act input[name=reason],.byid input{font:inherit;font-size:.9rem;padding:4px 8px;border:1px solid var(--ink-soft);border-radius:6px;min-width:14em}
button{font:inherit;font-size:.9rem;padding:5px 16px;border-radius:6px;border:1px solid var(--ink-soft);background:var(--card);color:var(--ink);cursor:pointer;min-height:44px}
button.ok{border-color:var(--ok);color:var(--ok)} button.danger{border-color:var(--danger);color:var(--danger)}
button:hover{background:var(--paper)}
.pager a,.pager span{margin-right:10px}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
footer{margin-top:64px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:1100px;margin:0 auto;padding:22px 20px;font-size:.82rem;color:var(--ink-soft)}
.skip{position:absolute;left:-9999px;top:8px;z-index:100;background:#14303c;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none}
.skip:focus{left:12px}
:focus-visible,.flash:focus,.err:focus{outline:3px solid #f0c04a;outline-offset:2px}
</style>
</head>
<body>
<a class="skip" href="#main">跳到主要內容</a>
<header>
  <div class="hd-inner">
    <h1 class="hd-title serif"><a href="/admin/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目 <small>後台</small></a></h1>
    <?= admin_nav('reviews', $me, $pdo) ?>
  </div>
</header>
<!--email_off--><main id="main">
<h2 class="serif" style="font-size:1.2rem;margin:0 0 10px">被檢舉短評</h2>
<nav class="tabs" aria-label="短評分頁">
<?php foreach (TABS as $k => $label):
    $n = ['pending' => $counts['pending'], 'hidden' => $counts['hidden'], 'done' => $counts['done'], 'byid' => null][$k]; ?>
  <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($label) ?><?= $n !== null ? '（' . (int) $n . '）' : '' ?></a>
<?php endforeach; ?>
</nav>
<?php // 按完按鈕頁面會重新載入，焦點會回到頁首：把焦點放到結果訊息，鍵盤與讀屏使用者不用從頭找（本頁 CSP 不允許 script，用 autofocus） ?>
<?php if ($flash): ?><div class="flash" role="status" tabindex="-1" autofocus><?= e($flash) ?></div><?php endif; ?>
<?php if ($error): ?><div class="err" role="alert" tabindex="-1" autofocus><?= e($error) ?></div><?php endif; ?>

<?php if ($tab === 'pending'): ?>
<p class="note">同一則被 <?= review_autohide_threshold() ?> 位不同會員檢舉會先<b>自動隱藏</b>（排在最上面，目前 <?= (int) $counts['auto'] ?> 則）：前台看不到，資料還在，按「恢復公開」就回來。
「維持公開」或「恢復」之後，要再有 <?= review_autohide_threshold() ?> 位<b>新的</b>會員檢舉才會再自動隱藏。</p>
<?php elseif ($tab === 'byid'): ?>
<p class="note">沒有人檢舉、但你自己看到要下架的短評：貼短評編號，或書目頁上那則短評的網址（含 #review-編號），先預覽再下架。</p>
<form method="post" class="byid card">
  <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
  <input type="hidden" name="back" value="byid">
  <label for="ref">短評編號或網址</label>
  <input id="ref" name="ref" required autocomplete="off" value="<?= e($_POST['ref'] ?? '') ?>">
  <button name="action" value="preview">預覽</button>
</form>
<?php if ($preview) { review_card($preview + ['open_cnt' => 0, 'all_cnt' => 0, 'reasons' => ''], 'byid', 1, true); } ?>
<?php endif; ?>

<?php if ($where !== null && !$rows): ?><p><?= $tab === 'pending' ? '沒有待處理的檢舉 🎉' : '這一頁沒有資料' ?></p><?php endif; ?>
<?php foreach ($rows as $r) { review_card($r, $tab, $page); } ?>

<?php if ($pages > 1): ?>
<nav class="pager" aria-label="分頁">
  <?php for ($i = 1; $i <= $pages; $i++): ?>
    <?= $i === $page ? '<span aria-current="page">' . $i . '</span>' : '<a href="?tab=' . $tab . '&p=' . $i . '">' . $i . '</a>' ?>
  <?php endfor; ?>
</nav>
<?php endif; ?>
</main><!--/email_off-->
<footer><div class="ft"><a href="/changelog.php" target="_blank" rel="noopener"><?= ($v = app_version()) !== '' ? 'v' . e($v) : '版本資訊' ?></a></div></footer>
</body>
</html>
