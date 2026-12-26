<?php
declare(strict_types=1);

/**
 * 後台：會員建議分類修改審核（Asana 1219954691392791；熊叔叔 2026-10-28、2026-12-06 三甲定案）。
 *
 * 權限與安全：沿用 public/admin/reviews.php（Cloudflare Access JWT、books_admin session、CSRF＋Origin、
 * 嚴格 CSP、no-store、PRG 303、無障礙焦點與 44px 按鈕）。
 * 核可時由 cat_suggest_admin_action() 單一交易改寫 books.category_id、補 cat 標籤並鎖定 book_category_locks。
 */

require dirname(__DIR__, 2) . '/app/lib/db.php';
require dirname(__DIR__, 2) . '/app/lib/cf_access.php';
require dirname(__DIR__, 2) . '/app/lib/release.php';
require dirname(__DIR__, 2) . '/app/lib/admin_nav.php';
require dirname(__DIR__, 2) . '/app/lib/category_suggestions.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

const PAGE_SIZE = 20;
const TABS = ['pending' => '待審核', 'approved' => '已核可', 'rejected' => '已駁回'];
const ACTION_LABEL = ['approve' => '已核可並更新分類', 'reject' => '已駁回'];

function e(mixed $s): string
{
    return htmlspecialchars((string) ($s ?? ''), ENT_QUOTES, 'UTF-8');
}

function deny_page(int $code, string $msg): never
{
    http_response_code($code);
    echo '<!DOCTYPE html><html lang="zh-Hant"><meta charset="utf-8"><title>後台</title>'
        . '<main style="font:16px sans-serif;margin:2em"><h1 style="font-size:1.25em">屬靈共同書目後台</h1><p>'
        . e($msg) . '</p></main>';
    exit;
}

// ── 登入（同 reviews.php / dup.php）─────────────────────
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
cat_suggest_tz($pdo);
if (!cat_suggest_table_exists($pdo)) {
    deny_page(503, '找不到 category_suggestions，請先執行 migration 2026-12-26_category_suggestions.sql');
}

$qs = static fn (array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
$tab = isset(TABS[$qs($_GET, 'tab')]) ? $qs($_GET, 'tab') : 'pending';
$error = null;

// ── 動作（POST → PRG 303）───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))
        || ($origin !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
        deny_page(400, '表單已過期，請回上一頁重新整理後再按一次');
    }
    $back = isset(TABS[$qs($_POST, 'back')]) ? $qs($_POST, 'back') : 'pending';
    $action = $qs($_POST, 'action');
    $sid = (int) ($_POST['suggestion_id'] ?? 0);
    if (isset(ACTION_LABEL[$action]) && $sid > 0) {
        $error = cat_suggest_admin_action($pdo, $sid, $action, $me, $qs($_POST, 'note'), $qs($_POST, 'seen') ?: null);
        if ($error === null) {
            header('Location: ?tab=' . $back . '&p=' . max(1, (int) $qs($_POST, 'p')) . '&ok=' . $sid . '&a=' . $action, true, 303);
            exit;
        }
        $tab = $back;
    } else {
        deny_page(400, '參數不對');
    }
}

// ── 統計與列表 ──────────────────────────────────────────
$counts = $pdo->query(
    "SELECT
       SUM(status = 'pending')  AS pending,
       SUM(status = 'approved') AS approved,
       SUM(status = 'rejected') AS rejected
     FROM category_suggestions"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$page = max(1, (int) $qs($_GET, 'p'));
$total = (int) ($counts[$tab] ?? 0);
$pages = max(1, (int) ceil($total / PAGE_SIZE));
$page = min($page, $pages);

$order = $tab === 'pending' ? 's.created_at ASC, s.suggestion_id ASC' : 's.reviewed_at DESC, s.suggestion_id DESC';
$st = $pdo->prepare(
    "SELECT s.suggestion_id, s.book_id, s.member_id, s.current_category_id, s.suggested_category_id,
            s.reason, s.status, s.reviewed_by, s.reviewed_at, s.review_note, s.created_at,
            b.title AS book_title, b.author AS book_author, b.category_id AS live_category_id, b.is_published,
            c_live.name AS live_category_name,
            c_snap.name AS snap_category_name,
            c_sug.name  AS suggested_category_name,
            m.name      AS member_name,
            (SELECT COUNT(*) FROM category_suggestions x
              WHERE x.book_id = s.book_id AND x.suggested_category_id = s.suggested_category_id AND x.status = 'pending') AS same_pending_cnt
       FROM category_suggestions s
       JOIN books b ON b.book_id = s.book_id
       JOIN categories c_sug ON c_sug.category_id = s.suggested_category_id
       JOIN members m ON m.member_id = s.member_id
       LEFT JOIN categories c_live ON c_live.category_id = b.category_id
       LEFT JOIN categories c_snap ON c_snap.category_id = s.current_category_id
      WHERE s.status = ?
      ORDER BY {$order}
      LIMIT " . PAGE_SIZE . ' OFFSET ' . (($page - 1) * PAGE_SIZE)
);
$st->execute([$tab]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$flash = null;
if ($qs($_GET, 'ok') !== '') {
    $flash = '第 ' . (int) $qs($_GET, 'ok') . ' 筆分類建議' . (ACTION_LABEL[$qs($_GET, 'a')] ?? '已處理');
}

function hidden_fields(int $sid, string $tab, int $page, string $seen): void
{
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="suggestion_id" value="' . $sid . '">'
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
<title>分類修改建議｜屬靈共同書目後台</title>
<link rel="icon" type="image/svg+xml" href="/assets/logo-books.svg">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32x32.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+TC:wght@500;700&family=Noto+Sans+TC:wght@400;500;700&display=swap" rel="stylesheet">
<style>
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
.change-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:6px 0}
.pill{display:inline-block;font-size:.84rem;padding:2px 10px;border-radius:999px;border:1px solid var(--line);background:var(--paper)}
.pill.target{border-color:var(--gold);color:var(--gold);background:rgba(14,109,148,.07);font-weight:700}
.tag{display:inline-block;font-size:.76rem;padding:0 9px;border-radius:10px;border:1px solid currentColor;margin:0 6px 2px 0}
.tag.warn{color:var(--warn)} .tag.ok{color:var(--ok)} .tag.danger{color:var(--danger)}
blockquote{margin:8px 0;padding:8px 12px;border-left:3px solid var(--line);background:var(--paper);border-radius:4px;overflow-wrap:anywhere}
.meta{font-size:.88rem;color:var(--ink-soft);margin:4px 0}
.act{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-top:10px}
.act form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
.act label{font-size:.85rem;color:var(--ink-soft)}
.act input[name=note]{font:inherit;font-size:.9rem;padding:4px 8px;border:1px solid var(--ink-soft);border-radius:6px;min-width:14em}
button{font:inherit;font-size:.9rem;padding:5px 16px;border-radius:6px;border:1px solid var(--ink-soft);background:var(--card);color:var(--ink);cursor:pointer;min-height:44px}
button.ok{border-color:var(--ok);color:var(--ok)} button.danger{border-color:var(--danger);color:var(--danger)}
button:hover{background:var(--paper)}
.pager{margin:18px 0}.pager a,.pager span{margin-right:10px}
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
    <?= admin_nav('category_suggestions', $me, $pdo) ?>
  </div>
</header>
<!--email_off--><main id="main">
  <h2 class="serif" style="margin:0 0 10px">會員分類修改建議</h2>
  <p class="note">會員於書目頁送出的分類修正建議；核可後會直接更新書目主分類、補上分類標籤並寫入人工分類鎖定（避免每日自動分類蓋回），同書同目標分類的其他待審建議會一併結案。</p>
  <nav class="tabs" aria-label="審核分頁">
    <?php foreach (TABS as $k => $lbl): ?>
      <a href="?tab=<?= e($k) ?>" class="<?= $tab === $k ? 'on' : '' ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= e($lbl) ?>（<?= (int) ($counts[$k] ?? 0) ?>）</a>
    <?php endforeach; ?>
  </nav>
  <?php if ($flash): ?><div class="flash" role="status" tabindex="-1"><?= e($flash) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="err" role="alert" tabindex="-1"><?= e($error) ?></div><?php endif; ?>

  <?php if (!$rows): ?>
    <p class="note">目前「<?= e(TABS[$tab]) ?>」沒有項目。</p>
  <?php endif; ?>

  <?php foreach ($rows as $r):
    $sid = (int) $r['suggestion_id'];
    $liveCatId = $r['live_category_id'] !== null ? (int) $r['live_category_id'] : null;
    $snapCatId = $r['current_category_id'] !== null ? (int) $r['current_category_id'] : null;
    $drifted = ($tab === 'pending' && $liveCatId !== $snapCatId);
    $seenVal = $r['status'] . ':' . ($liveCatId !== null ? (string) $liveCatId : 'null');
    $hid = "cs{$sid}";
  ?>
  <section class="card" aria-labelledby="<?= $hid ?>">
    <h3 id="<?= $hid ?>">
      <a href="/book/<?= (int) $r['book_id'] ?>" target="_blank" rel="noopener"><?= e($r['book_title']) ?></a>
      <small>建議 #<?= $sid ?>・書號 #<?= (int) $r['book_id'] ?><?= $r['book_author'] ? '・' . e($r['book_author']) : '' ?></small>
    </h3>
    <div class="change-row">
      <span class="pill">目前：<?= e($r['live_category_name'] ?? '未分類') ?></span>
      <span aria-hidden="true">→</span>
      <span class="pill target">建議改為：<?= e($r['suggested_category_name']) ?></span>
      <?php if ($tab === 'pending' && (int) $r['same_pending_cnt'] > 1): ?>
        <span class="tag ok">同目標待審 <?= (int) $r['same_pending_cnt'] ?> 人</span>
      <?php endif; ?>
      <?php if ($drifted): ?>
        <span class="tag warn">送出後原分類已變動（原為 <?= e($r['snap_category_name'] ?? '未分類') ?>）</span>
      <?php endif; ?>
      <?php if ((int) $r['is_published'] !== 1): ?>
        <span class="tag danger">此書目前為已下架狀態</span>
      <?php endif; ?>
    </div>
    <?php if (trim((string) $r['reason']) !== ''): ?>
      <blockquote><?= nl2br(e($r['reason'])) ?></blockquote>
    <?php endif; ?>
    <p class="meta">提案會員：<?= e($r['member_name']) ?>・時間：<?= e($r['created_at']) ?></p>
    <?php if ($tab !== 'pending' && $r['reviewed_at']): ?>
      <p class="meta">審核結果：<?= e($r['status'] === 'approved' ? '已核可' : '已駁回') ?>・<?= e($r['reviewed_by']) ?>・<?= e($r['reviewed_at']) ?><?= $r['review_note'] ? '・備註：' . e($r['review_note']) : '' ?></p>
    <?php endif; ?>
    <?php if ($tab === 'pending'): ?>
      <div class="act">
        <form method="post">
          <?php hidden_fields($sid, $tab, $page, $seenVal); ?>
          <label for="oknote<?= $sid ?>">備註（選填）</label>
          <input id="oknote<?= $sid ?>" name="note" maxlength="255" autocomplete="off">
          <button name="action" value="approve" class="ok">✓ 核可並改分類</button>
        </form>
        <form method="post">
          <?php hidden_fields($sid, $tab, $page, $seenVal); ?>
          <label for="rejnote<?= $sid ?>">駁回原因（選填）</label>
          <input id="rejnote<?= $sid ?>" name="note" maxlength="255" autocomplete="off">
          <button name="action" value="reject" class="danger">✕ 駁回</button>
        </form>
      </div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="分頁">
      <?php if ($page > 1): ?><a href="?tab=<?= e($tab) ?>&p=<?= $page - 1 ?>">← 上一頁</a><?php endif; ?>
      <span>第 <?= $page ?> / <?= $pages ?> 頁（共 <?= $total ?> 筆）</span>
      <?php if ($page < $pages): ?><a href="?tab=<?= e($tab) ?>&p=<?= $page + 1 ?>">下一頁 →</a><?php endif; ?>
    </nav>
  <?php endif; ?>
</main><!--/email_off-->
<footer><div class="ft">屬靈共同書目後台・<?= e(app_version() !== '' ? 'v' . app_version() : '') ?></div></footer>
</body>
</html>
