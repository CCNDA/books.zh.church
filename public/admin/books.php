<?php
declare(strict_types=1);

/**
 * 後台：書目編修（M2-4；Asana 1218124616097280）。
 *
 * 功能：搜尋書目（編號／網址／書名／作者／出版社／ISBN）、編修書目基本欄位、上下架切換（下架一律 is_published = 0，絕不刪資料）。
 * 安全與版型：沿用 public/admin/reviews.php 與 dup.php（Cloudflare Access JWT、books_admin session、CSRF＋Origin、嚴格 CSP、no-store、無障礙焦點）。
 */

require dirname(__DIR__, 2) . '/app/lib/db.php';
require dirname(__DIR__, 2) . '/app/lib/cf_access.php';
require dirname(__DIR__, 2) . '/app/lib/release.php';
require dirname(__DIR__, 2) . '/app/lib/admin_nav.php';
require dirname(__DIR__, 2) . '/app/lib/admin_books.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

const PAGE_SIZE = 20;
const STATUS_FILTERS = ['all' => '全部', 'published' => '上架中', 'unpublished' => '已下架'];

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
$pdo->exec("SET time_zone = '+08:00'");

$qs = static fn (array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
$q = trim($qs($_GET, 'q'));
$status = isset(STATUS_FILTERS[$qs($_GET, 'status')]) ? $qs($_GET, 'status') : 'all';
$page = max(1, (int) $qs($_GET, 'p'));
$editId = (int) $qs($_GET, 'id');

$categories = admin_book_categories($pdo);
$validCatIds = array_map(static fn (array $c): int => (int) $c['category_id'], $categories);

$errors = [];
$formValues = null;
$postedSeenUpdatedAt = null;
$wasPost = $_SERVER['REQUEST_METHOD'] === 'POST';

// ── 儲存動作（POST → PRG 303）───────────────────────────
if ($wasPost) {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))
        || ($origin !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
        deny_page(400, '表單已過期，請回上一頁重新整理後再按一次');
    }

    $action = $qs($_POST, 'action');
    $postId = (int) $qs($_POST, 'book_id');
    if ($action !== 'save' || $postId <= 0) {
        deny_page(400, '參數不對');
    }

    $editId = $postId;
    $changed = [];
    [$clean, $errors, $postedSeenUpdatedAt] = admin_book_process_post_save(
        $pdo,
        $postId,
        $_POST,
        $validCatIds,
        $me,
        $changed
    );

    if ($errors === []) {
        $okFlag = $changed === [] ? 'noop' : 'saved';
        $redir = '?id=' . $postId . '&ok=' . $okFlag;
        if ($q !== '') {
            $redir .= '&q=' . rawurlencode($q);
        }
        if ($status !== 'all') {
            $redir .= '&status=' . rawurlencode($status);
        }
        if ($page > 1) {
            $redir .= '&p=' . $page;
        }
        header('Location: ' . $redir, true, 303);
        exit;
    }
    $formValues = $clean;
}

// ── 讀取資料 ─────────────────────────────────────────────
$editing = null;
if ($editId > 0) {
    $editing = admin_book_load($pdo, $editId);
    if ($editing === null) {
        $errors[] = "找不到第 {$editId} 本書目。";
    }
}

$list = admin_book_search($pdo, $q, $status, $page, PAGE_SIZE);
$rows = $list['rows'];
$total = $list['total'];
$page = $list['page'];
$pages = $list['pages'];

$flash = null;
if ($qs($_GET, 'ok') === 'saved') {
    $flash = "已儲存書目 #{$editId} 的變更並同步更新搜尋索引。";
} elseif ($qs($_GET, 'ok') === 'noop') {
    $flash = "書目 #{$editId} 沒有欄位變動，未寫入資料庫。";
}

function list_qs(string $q, string $status, int $p = 1): string
{
    $parts = [];
    if ($q !== '') {
        $parts['q'] = $q;
    }
    if ($status !== 'all') {
        $parts['status'] = $status;
    }
    if ($p > 1) {
        $parts['p'] = (string) $p;
    }
    return $parts ? '?' . http_build_query($parts) : '/admin/books.php';
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>書目編修｜屬靈共同書目後台</title>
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
.note{color:var(--ink-soft);font-size:.92rem;margin:0 0 14px}
.flash{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--ok);border-radius:6px;padding:10px 14px;margin-bottom:16px}
.err{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--danger);border-radius:6px;padding:10px 14px;margin-bottom:16px}
.err ul{margin:4px 0 0 18px;padding:0}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:18px 20px;margin-bottom:18px}
.search-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
.search-bar .fg{display:flex;flex-direction:column;gap:4px}
.search-bar input[type=search]{min-width:18em}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.fg{display:flex;flex-direction:column;gap:4px;margin-bottom:12px}
label{font-size:.88rem;color:var(--ink-soft);font-weight:500}
input[type=text],input[type=search],select,textarea{
  font:inherit;font-size:.95rem;padding:8px 10px;border:1px solid var(--ink-soft);
  border-radius:6px;background:var(--card);color:var(--ink);min-height:44px;width:100%
}
textarea{min-height:130px;line-height:1.7;resize:vertical}
button,.btn{
  font:inherit;font-size:.92rem;padding:8px 18px;border-radius:6px;border:1px solid var(--ink-soft);
  background:var(--card);color:var(--ink);cursor:pointer;min-height:44px;
  display:inline-flex;align-items:center;justify-content:center;text-decoration:none
}
button.primary,.btn.primary{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:500}
button.primary:hover,.btn.primary:hover{background:#14617f}
button:hover,.btn:hover{background:var(--paper)}
button:disabled{opacity:.5;cursor:not-allowed}
button.primary:disabled:hover{background:var(--accent)}
fieldset.edit-fields{border:0;margin:0;padding:0}
fieldset.edit-fields:disabled{opacity:.65}
.tag{display:inline-block;font-size:.78rem;padding:1px 10px;border-radius:10px;border:1px solid currentColor;margin-right:6px;white-space:nowrap}
.tag.ok{color:var(--ok)} .tag.danger{color:var(--danger)}
.tbl-wrap{overflow-x:auto}
.tbl-wrap table{min-width:760px}
td.c-title{min-width:12em} td.c-author{min-width:7em} td.c-cat{white-space:nowrap}
.nowrap{white-space:nowrap}
.scroll-hint{display:none;font-size:.82rem;color:var(--ink-soft);margin:0 0 6px}
@media (max-width:800px){.scroll-hint{display:block}}
table{width:100%;border-collapse:collapse;font-size:.92rem}
th,td{padding:10px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
th{color:var(--ink-soft);font-weight:500;white-space:nowrap}
.meta{font-size:.86rem;color:var(--ink-soft);margin:4px 0}
.act{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:14px}
.pager{margin-top:16px;display:flex;flex-wrap:wrap;gap:10px;align-items:center}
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
    <?= admin_nav('books', $me, $pdo) ?>
  </div>
</header>
<!--email_off--><main id="main">
<h2 class="serif" style="font-size:1.2rem;margin:0 0 10px">書目編修</h2>
<p class="note">可搜尋並編修單本書的基本欄位與上下架狀態。下架一律只設為 <code>is_published = 0</code>，絕不刪除資料；上下架異動會同步寫入守門紀錄並受到恢復上架保護，儲存後立即刷新該書搜尋索引。</p>

<?php if ($flash): ?><div class="flash" role="status" tabindex="-1" autofocus><?= e($flash) ?></div><?php endif; ?>
<?php if ($errors): ?>
<div class="err" role="alert" tabindex="-1" autofocus>
  <strong>儲存失敗或查詢有誤：</strong>
  <ul><?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<?php if ($editing !== null):
    $formState = admin_book_build_form_state($editing, $formValues, $postedSeenUpdatedAt, $wasPost);
    $v = $formState['values'];
    $isPub = (int) ($v['is_published'] ?? 1);
    $saveDisabled = $formState['save_disabled'];
    $requireReload = $formState['require_reload'];
    $reloadUrl = '?id=' . (int) $editing['book_id']
        . ($q !== '' ? '&q=' . rawurlencode($q) : '')
        . ($status !== 'all' ? '&status=' . rawurlencode($status) : '')
        . ($page > 1 ? '&p=' . $page : '');
?>
<section class="card" aria-labelledby="edit-heading">
  <h3 id="edit-heading" style="margin:0 0 8px">
    編修書目 #<?= (int) $editing['book_id'] ?>
    <span class="tag <?= (int) $editing['is_published'] === 1 ? 'ok' : 'danger' ?>"><?= (int) $editing['is_published'] === 1 ? '上架中' : '已下架' ?></span>
    <a href="/book/<?= (int) $editing['book_id'] ?>" target="_blank" rel="noopener" class="nowrap" style="font-size:.86rem;font-weight:400">前台書目頁&nbsp;↗</a>
  </h3>
  <p class="meta">來源：<?= e($editing['source'] ?: '—') ?> ・ ISBN13：<?= e($editing['isbn13'] ?: '—') ?> ・ 最後更新：<?= e($editing['updated_at']) ?></p>
  <p class="meta">前台顯示（唯讀）：作者「<?= e($editing['author'] ?: '—') ?>」・譯者「<?= e($editing['translator'] ?: '—') ?>」・出版社「<?= e($editing['publisher'] ?: '—') ?>」・出版日「<?= e($editing['publish_date'] ?: '—') ?>」</p>
  <p class="meta">註：作者／譯者／出版社／出版日由正規化表（<code>book_persons</code>／<code>editions</code>／<code>publishers</code>）優先決定，本頁僅供唯讀檢視（避免只改 <code>books</code> 平面欄造成前台不同步）；正規化資料編修與重複書合併另行處理。</p>

  <form method="post" action="<?= e($reloadUrl) ?>">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="book_id" value="<?= (int) $editing['book_id'] ?>">
    <input type="hidden" name="seen_updated_at" value="<?= e($formState['seen_updated_at']) ?>">

    <fieldset class="edit-fields"<?= $saveDisabled ? ' disabled' : '' ?>>
    <div class="fg">
      <label for="f-title">書名（必填，255 字內）</label>
      <input id="f-title" name="title" type="text" required maxlength="255" value="<?= e($v['title'] ?? '') ?>">
    </div>

    <div class="fg">
      <label for="f-subtitle">副書名（255 字內）</label>
      <input id="f-subtitle" name="subtitle" type="text" maxlength="255" value="<?= e($v['subtitle'] ?? '') ?>">
    </div>

    <div class="grid">
      <div class="fg">
        <label for="f-cat">主分類</label>
        <select id="f-cat" name="category_id">
          <option value="">（未分類）</option>
          <?php foreach ($categories as $c): $cid = (int) $c['category_id']; ?>
            <option value="<?= $cid ?>"<?= ((int) ($v['category_id'] ?? 0) === $cid) ? ' selected' : '' ?>><?= e($c['code'] . ' ' . $c['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="fg">
        <label for="f-lang">語言（50 字內）</label>
        <input id="f-lang" name="language" type="text" maxlength="50" value="<?= e($v['language'] ?? '') ?>">
      </div>
    </div>

    <div class="fg">
      <label for="f-keywords">關鍵字（500 字內）</label>
      <input id="f-keywords" name="keywords" type="text" maxlength="500" value="<?= e($v['keywords'] ?? '') ?>">
    </div>

    <div class="fg">
      <label for="f-summary">書介</label>
      <textarea id="f-summary" name="summary" maxlength="10000"><?= e($v['summary'] ?? '') ?></textarea>
    </div>

    <div class="grid">
      <div class="fg">
        <label for="f-pub">上下架狀態（下架只設 is_published = 0，不刪資料）</label>
        <select id="f-pub" name="is_published">
          <option value="1"<?= $isPub === 1 ? ' selected' : '' ?>>上架中（is_published = 1）</option>
          <option value="0"<?= $isPub === 0 ? ' selected' : '' ?>>已下架（is_published = 0）</option>
        </select>
      </div>
      <div class="fg">
        <label for="f-reason">上下架異動原因（切換上下架時寫入紀錄）</label>
        <select id="f-reason" name="delist_reason">
          <?php $curReason = $qs($_POST, 'delist_reason'); foreach (ADMIN_BOOK_DELIST_REASONS as $r): ?>
            <option value="<?= e($r) ?>"<?= $curReason === $r ? ' selected' : '' ?>><?= e($r) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    </fieldset>

    <?php if ($requireReload): ?>
      <p class="meta" style="color:var(--danger);font-weight:500">因表單版本缺失或已過期，已停用編輯與儲存，避免覆蓋他人修改；請先按「重新載入最新內容」後再編輯。</p>
    <?php endif; ?>

    <div class="act">
      <button type="submit" class="primary"<?= $saveDisabled ? ' disabled' : '' ?>>儲存變更</button>
      <?php if ($errors || $requireReload): ?><a class="btn<?= $requireReload ? ' primary' : '' ?>" href="<?= e($reloadUrl) ?>">重新載入最新內容</a><?php endif; ?>
      <a class="btn" href="<?= e(list_qs($q, $status, $page)) ?>">返回列表</a>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card" aria-label="搜尋書目">
  <form method="get" action="/admin/books.php" class="search-bar">
    <div class="fg">
      <label for="q">書目編號、書目頁網址、書名、作者、出版社或 ISBN</label>
      <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="例如 78386、/book/78386 或關鍵字">
    </div>
    <div class="fg">
      <label for="status">狀態</label>
      <select id="status" name="status">
        <?php foreach (STATUS_FILTERS as $k => $label): ?>
          <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit" class="primary">搜尋</button>
    <?php if ($q !== '' || $status !== 'all'): ?><a class="btn" href="/admin/books.php">清除條件</a><?php endif; ?>
  </form>
</section>

<section class="card" aria-labelledby="list-heading">
  <h3 id="list-heading" style="margin:0 0 10px">書目清單（共 <?= number_format($total) ?> 筆，第 <?= $page ?> / <?= $pages ?> 頁）</h3>
  <?php if (!$rows): ?>
    <p class="meta">查無符合條件的書目。</p>
  <?php else: ?>
  <p class="scroll-hint" id="tbl-hint">表格較寬，可左右捲動看分類、更新時間與「編修」按鈕。</p>
  <div class="tbl-wrap" role="region" aria-labelledby="list-heading" aria-describedby="tbl-hint" tabindex="0">
    <table>
      <thead>
        <tr>
          <th scope="col">編號</th>
          <th scope="col">狀態</th>
          <th scope="col">書名</th>
          <th scope="col">作者</th>
          <th scope="col">出版社</th>
          <th scope="col">分類</th>
          <th scope="col">更新時間</th>
          <th scope="col">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r): $bid = (int) $r['book_id']; ?>
        <tr>
          <td>#<?= $bid ?></td>
          <td><span class="tag <?= (int) $r['is_published'] === 1 ? 'ok' : 'danger' ?>"><?= (int) $r['is_published'] === 1 ? '上架' : '下架' ?></span></td>
          <td class="c-title"><a href="/book/<?= $bid ?>" target="_blank" rel="noopener"><?= e($r['title']) ?></a></td>
          <td class="c-author"><?= e($r['author'] ?: '—') ?></td>
          <td><?= e($r['publisher'] ?: '—') ?></td>
          <td class="c-cat"><?= e($r['category_name'] ?: '未分類') ?></td>
          <td style="white-space:nowrap"><?= e($r['updated_at']) ?></td>
          <td style="white-space:nowrap"><a class="btn" href="?id=<?= $bid ?><?= $q !== '' ? '&amp;q=' . e(rawurlencode($q)) : '' ?><?= $status !== 'all' ? '&amp;status=' . e(rawurlencode($status)) : '' ?><?= $page > 1 ? '&amp;p=' . $page : '' ?>">編修</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <nav class="pager" aria-label="分頁">
    <?php if ($page > 1): ?><a class="btn" href="<?= e(list_qs($q, $status, $page - 1)) ?>">上一頁</a><?php endif; ?>
    <span class="meta">第 <?= $page ?> / <?= $pages ?> 頁</span>
    <?php if ($page < $pages): ?><a class="btn" href="<?= e(list_qs($q, $status, $page + 1)) ?>">下一頁</a><?php endif; ?>
  </nav>
  <?php endif; ?>
  <?php endif; ?>
</section>
</main><!--/email_off-->
<footer><div class="ft"><a href="/changelog.php" target="_blank" rel="noopener"><?= ($v = app_version()) !== '' ? 'v' . e($v) : '版本資訊' ?></a></div></footer>
</body>
</html>
