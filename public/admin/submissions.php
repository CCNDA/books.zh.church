<?php
declare(strict_types=1);

/**
 * 後台：會員提報與異常回報審核（M2-5；Asana 1221810890524224）。
 *
 * 權限、Session、CSRF、CSP、版型、無障礙寫法與 public/admin/reviews.php 完全一致：
 *   - 登入：Cloudflare Access JWT（app/lib/cf_access.php）
 *   - 表單：books_admin session + CSRF token + HTTP_ORIGIN 檢查 + POST→303 PRG
 *   - 分頁：待審核／已核准／已駁回／全部，可再依類型（補充建檔／書目異常回報）篩選
 *   - 展示：payload_json 結構化呈現，全欄位 htmlspecialchars 跳脫、URL 僅輸出 http(s) 防 XSS
 *   - 動作：核准（new_book 可勾選於 books 建立 is_published=0 未公開草稿）／駁回（必填原因）
 */

require dirname(__DIR__, 2) . '/app/lib/db.php';
require dirname(__DIR__, 2) . '/app/lib/cf_access.php';
require dirname(__DIR__, 2) . '/app/lib/release.php';
require dirname(__DIR__, 2) . '/app/lib/admin_nav.php';
require dirname(__DIR__, 2) . '/app/lib/user_submissions.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

const SUB_TABS = [
    'pending'  => '待審核',
    'approved' => '已核准',
    'rejected' => '已駁回',
    'all'      => '全部',
];

function e(mixed $s): string
{
    return htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES, 'UTF-8');
}

/** 只輸出 http(s) 連結，其他（javascript:、data: 等）一律不輸出成可點擊連結。 */
function safe_url(mixed $u): ?string
{
    if (!is_string($u)) {
        return null;
    }
    $res = submission_clean_url($u);
    return ($res['ok'] && $res['url'] !== null) ? $res['url'] : null;
}

function deny_page(int $code, string $msg): never
{
    http_response_code($code);
    echo '<!DOCTYPE html><html lang="zh-Hant"><meta charset="utf-8"><title>後台</title>'
        . '<main style="font:16px sans-serif;margin:2em"><h1 style="font-size:1.25em">屬靈共同書目後台</h1><p>'
        . e($msg) . '</p></main>';
    exit;
}

// ── 登入（同 public/admin/reviews.php）────────────────────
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
if (!submission_table_exists($pdo, 'user_submissions')) {
    deny_page(503, '找不到 user_submissions，請先執行 migration 2026-12-26_user_submissions.sql');
}

$qs = static fn (array $src, string $k): string => is_string($src[$k] ?? null) ? $src[$k] : '';
$status = isset(SUB_TABS[$qs($_GET, 'status')]) ? $qs($_GET, 'status') : 'pending';
$typeRaw = $qs($_GET, 'type');
$typeFilter = isset(SUBMISSION_TYPES[$typeRaw]) ? $typeRaw : null;
$error = null;

// ── 審核動作（POST → 303 PRG）────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))
        || ($origin !== '' && $host !== '' && !in_array($origin, ["https://{$host}", "http://{$host}"], true))) {
        deny_page(400, '表單已過期，請回上一頁重新整理後再按一次');
    }

    $sid = (int) ($_POST['submission_id'] ?? 0);
    $decision = $qs($_POST, 'decision');
    $note = $qs($_POST, 'review_note');
    $createDraft = $qs($_POST, 'create_draft') === '1';

    $backStatus = isset(SUB_TABS[$qs($_POST, 'back_status')]) ? $qs($_POST, 'back_status') : 'pending';
    $backTypeRaw = $qs($_POST, 'back_type');
    $backType = isset(SUBMISSION_TYPES[$backTypeRaw]) ? $backTypeRaw : null;
    $backPage = max(1, (int) $qs($_POST, 'p'));

    if ($sid <= 0 || ($decision !== 'approved' && $decision !== 'rejected')) {
        deny_page(400, '參數不對');
    }

    try {
        $res = submission_review($pdo, $sid, $decision, $me, $note, $createDraft);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('admin/submissions review failed (id=' . $sid . '): ' . $e->getMessage());
        $res = ['ok' => false, 'message' => '審核處理時發生資料庫錯誤，請確認欄位內容或稍後再試'];
    }
    if ($res['ok']) {
        $redir = ['status' => $backStatus, 'p' => (string) $backPage, 'ok' => (string) $sid, 'd' => $decision];
        if ($backType !== null) {
            $redir['type'] = $backType;
        }
        if (!empty($res['data']['draft_created']) && !empty($res['data']['book_id'])) {
            $redir['draft'] = (string) $res['data']['book_id'];
        }
        header('Location: ?' . http_build_query($redir), true, 303);
        exit;
    }

    $error = (string) ($res['message'] ?? '審核處理失敗');
    $status = $backStatus;
    $typeFilter = $backType;
}

$page = max(1, (int) $qs($_GET, 'p'));
$list = submission_list_admin($pdo, $status, $typeFilter, $page, SUBMISSION_PER_PAGE);
$counts = $list['counts'];
$rows = $list['items'];
$page = $list['page'];
$pages = $list['pages'];

$flash = null;
if ($qs($_GET, 'ok') !== '') {
    $okId = (int) $qs($_GET, 'ok');
    $okDec = $qs($_GET, 'd');
    $okDraft = (int) $qs($_GET, 'draft');
    $label = $okDec === 'approved' ? '已核准' : ($okDec === 'rejected' ? '已駁回' : '已處理');
    $flash = "第 {$okId} 筆提報{$label}" . ($okDraft > 0 ? "（已建立未公開草稿書 #{$okDraft}）" : '');
}

$buildUrl = static function (string $st, ?string $tp, int $p = 1): string {
    $q = ['status' => $st];
    if ($tp !== null) {
        $q['type'] = $tp;
    }
    if ($p > 1) {
        $q['p'] = (string) $p;
    }
    return '?' . http_build_query($q);
};

/** 輸出結構化欄位列（安全跳脫，網址經 safe_url 驗證才輸出連結）。 */
function payload_row(string $label, mixed $val, bool $isUrl = false, bool $multiline = false): void
{
    if (!is_scalar($val) || (string) $val === '') {
        return;
    }
    echo '<dt>' . e($label) . '</dt><dd>';
    if ($isUrl) {
        $u = safe_url($val);
        if ($u !== null) {
            echo '<a href="' . e($u) . '" target="_blank" rel="noopener noreferrer">' . e($u) . ' ↗</a>';
        } else {
            echo '<span class="bad-url">' . e($val) . '（非 http/https 網址，已停用連結）</span>';
        }
    } elseif ($multiline) {
        echo '<div class="pre">' . nl2br(e($val)) . '</div>';
    } else {
        echo e($val);
    }
    echo '</dd>';
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>提報審核｜屬靈共同書目後台</title>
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
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.8}
a{color:var(--gold);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:3px;text-decoration-color:rgba(14,109,148,.4)}
.serif{font-family:"Noto Serif TC","PMingLiU",serif}
header{border-bottom:3px double var(--gold-soft);background:var(--card)}
.hd-inner{max-width:1100px;margin:0 auto;padding:20px 20px 14px;display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap}
.hd-title{margin:0;font-size:1.35rem;letter-spacing:.12em}
.hd-title a{color:var(--ink);display:inline-flex;align-items:center;gap:.4em;text-decoration:none}
.hd-title small{font-size:.8rem;letter-spacing:.06em;color:var(--ink-soft);font-weight:500}
.brand-logo{height:34px;width:34px;flex:0 0 auto}
.hd-nav{font-size:.88rem;color:var(--ink-soft)}
main{max-width:1100px;margin:28px auto 0;padding:0 20px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 12px;border-bottom:1px solid var(--line)}
.tabs a{padding:6px 14px;border:1px solid transparent;border-bottom:none;border-radius:8px 8px 0 0;color:var(--ink-soft);text-decoration:none}
.tabs a.on{background:var(--card);border-color:var(--line);color:var(--ink);font-weight:700;margin-bottom:-1px}
.filters{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px;font-size:.88rem;align-items:center}
.filters a{padding:4px 12px;border-radius:999px;border:1px solid var(--line);background:var(--card);color:var(--ink-soft);text-decoration:none}
.filters a.on{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:500}
.note{color:var(--ink-soft);font-size:.92rem;margin:0 0 14px}
.flash{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--ok);border-radius:6px;padding:8px 12px;margin-bottom:14px}
.err{background:var(--card);border:1px solid var(--line);border-left:4px solid var(--danger);border-radius:6px;padding:8px 12px;margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin-bottom:18px}
h3{font-size:1.02rem;margin:0 0 8px;line-height:1.5;display:flex;flex-wrap:wrap;align-items:center;gap:6px}
h3 small{font-size:.82rem;color:var(--ink-soft);font-weight:400}
.tag{display:inline-block;font-size:.76rem;padding:0 9px;border-radius:10px;border:1px solid currentColor}
.tag.pending{color:var(--warn)}
.tag.approved{color:var(--ok)}
.tag.rejected{color:var(--danger)}
.tag.type{color:var(--gold)}
dl{display:grid;grid-template-columns:120px 1fr;gap:4px 14px;margin:10px 0;font-size:.92rem}
dt{color:var(--ink-soft);font-weight:500}
dd{margin:0;overflow-wrap:anywhere}
.pre{background:var(--paper);border-left:3px solid var(--line);padding:8px 12px;border-radius:4px;overflow-wrap:anywhere}
.bad-url{color:var(--danger)}
.meta{font-size:.88rem;color:var(--ink-soft);margin:8px 0 0;padding-top:8px;border-top:1px dashed var(--line)}
.act-box{margin-top:12px;padding-top:12px;border-top:1px solid var(--line);display:grid;grid-template-columns:1fr 1fr;gap:14px}
.act-form{background:var(--paper);border:1px solid var(--line);border-radius:8px;padding:12px;display:flex;flex-direction:column;gap:8px;margin:0}
.act-form label{font-size:.85rem;color:var(--ink-soft);font-weight:500}
.act-form input[type=text]{font:inherit;font-size:.9rem;padding:6px 9px;border:1px solid #b5c6d1;border-radius:6px;background:#fff;color:var(--ink);width:100%}
.chk{display:flex;align-items:flex-start;gap:6px;font-size:.85rem;color:var(--ink);font-weight:400;cursor:pointer}
.chk input{margin-top:4px}
button{font:inherit;font-size:.9rem;padding:5px 16px;border-radius:6px;border:1px solid var(--ink-soft);background:var(--card);color:var(--ink);cursor:pointer;min-height:44px;align-self:flex-start}
button.ok{border-color:var(--ok);color:var(--ok)}
button.danger{border-color:var(--danger);color:var(--danger)}
button:hover{background:#fff}
.pager a,.pager span{margin-right:10px}
footer{margin-top:64px;border-top:1px solid var(--line);background:var(--card)}
.ft{max-width:1100px;margin:0 auto;padding:22px 20px;font-size:.82rem;color:var(--ink-soft)}
.skip{position:absolute;left:-9999px;top:8px;z-index:100;background:#14303c;color:#fff;padding:8px 14px;border-radius:6px;text-decoration:none}
.skip:focus{left:12px}
:focus-visible,.flash:focus,.err:focus{outline:3px solid #f0c04a;outline-offset:2px}
@media (max-width:720px){
  .act-box{grid-template-columns:1fr}
  dl{grid-template-columns:1fr;gap:2px 0}
  dt{margin-top:6px}
}
</style>
</head>
<body>
<a class="skip" href="#main">跳到主要內容</a>
<header>
  <div class="hd-inner">
    <h1 class="hd-title serif"><a href="/admin/"><img class="brand-logo" src="/assets/logo-books.svg" alt="" aria-hidden="true">屬靈共同書目 <small>後台</small></a></h1>
    <?= admin_nav('submissions', $me, $pdo) ?>
  </div>
</header>

<!--email_off--><main id="main">
<h2 class="serif" style="font-size:1.2rem;margin:0 0 10px">會員提報與書目異常審核</h2>

<nav class="tabs" aria-label="審核狀態分頁">
<?php foreach (SUB_TABS as $k => $label): ?>
  <a href="<?= e($buildUrl($k, $typeFilter, 1)) ?>" class="<?= $status === $k ? 'on' : '' ?>"<?= $status === $k ? ' aria-current="page"' : '' ?>><?= e($label) ?>（<?= (int) $counts[$k] ?>）</a>
<?php endforeach; ?>
</nav>

<nav class="filters" aria-label="提報類型篩選">
  <span>類型：</span>
  <a href="<?= e($buildUrl($status, null, 1)) ?>" class="<?= $typeFilter === null ? 'on' : '' ?>">全部</a>
  <?php foreach (SUBMISSION_TYPES as $tk => $tlabel): ?>
  <a href="<?= e($buildUrl($status, $tk, 1)) ?>" class="<?= $typeFilter === $tk ? 'on' : '' ?>"><?= e($tlabel) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($flash): ?><div class="flash" role="status" tabindex="-1" autofocus><?= e($flash) ?></div><?php endif; ?>
<?php if ($error): ?><div class="err" role="alert" tabindex="-1" autofocus><?= e($error) ?></div><?php endif; ?>

<p class="note">所有提報皆須經管理員人工審核，僅「待審核」案件可核准或駁回（防止重複審核）。新書建檔核准時可選擇建立 <code>is_published=0</code> 未公開草稿，待後續補齊欄位再上架；審核備註會顯示於會員的提報紀錄中。</p>

<?php if (!$rows): ?>
<p><?= $status === 'pending' ? '目前沒有待審核的提報 🎉' : '這一頁沒有符合條件的資料' ?></p>
<?php endif; ?>

<?php foreach ($rows as $r):
    $sid = (int) $r['submission_id'];
    $tp = $r['submission_type'];
    $st = $r['status'];
    $p = $r['payload'];
    $hid = "sub{$sid}";
?>
<section class="card" aria-labelledby="<?= $hid ?>">
  <h3 id="<?= $hid ?>">
    <span>#<?= $sid ?></span>
    <span class="tag type"><?= e(SUBMISSION_TYPES[$tp] ?? $tp) ?></span>
    <span class="tag <?= e($st) ?>"><?= e(SUBMISSION_STATUSES[$st] ?? $st) ?></span>
    <small>提交者：<?= e($r['member_name']) ?>（#<?= (int) $r['member_id'] ?>）・<?= e($r['created_at']) ?></small>
  </h3>

  <dl>
    <?php if ($r['book_id'] !== null): ?>
    <dt>關聯書目</dt>
    <dd>
      <?php if ((int) $r['book_is_published'] === 1): ?>
        <a href="/book/<?= (int) $r['book_id'] ?>" target="_blank" rel="noopener">#<?= (int) $r['book_id'] ?>《<?= e($r['book_title'] ?? '') ?>》↗</a>
      <?php else: ?>
        #<?= (int) $r['book_id'] ?><?= $r['book_title'] !== null ? '《' . e($r['book_title']) . '》' : '' ?> <span class="tag">未公開／草稿</span>
      <?php endif; ?>
    </dd>
    <?php endif; ?>

    <?php if (!empty($r['existing_draft_book'])): ?>
    <dt>草稿重複提醒</dt>
    <dd><span class="tag pending">⚠ 已有同 ISBN 未公開草稿 #<?= (int) $r['existing_draft_book']['book_id'] ?>《<?= e($r['existing_draft_book']['title']) ?>》</span></dd>
    <?php endif; ?>

    <?php if ($tp === 'new_book'):
        payload_row('書名', $p['title'] ?? null);
        payload_row('副書名', $p['subtitle'] ?? null);
        payload_row('原文書名', $p['original_title'] ?? null);
        payload_row('作者', $p['author'] ?? null);
        payload_row('譯者', $p['translator'] ?? null);
        payload_row('出版社', $p['publisher'] ?? null);
        payload_row('出版日期', $p['publish_date'] ?? null);
        $isbnDisp = array_filter([
            !empty($p['isbn13']) ? 'ISBN-13: ' . $p['isbn13'] : null,
            !empty($p['isbn10']) ? 'ISBN-10: ' . $p['isbn10'] : null,
        ]);
        payload_row('ISBN', $isbnDisp ? implode(' / ', $isbnDisp) : ($p['isbn'] ?? null));
        payload_row('語言', $p['language'] ?? null);
        payload_row('裝訂', $p['binding'] ?? null);
        payload_row('頁數', isset($p['page_count']) && $p['page_count'] !== null ? ((string) $p['page_count'] . ' 頁') : null);
        payload_row('參考網址', $p['source_url'] ?? null, true);
        payload_row('封面網址', $p['cover_url'] ?? null, true);
        payload_row('內容簡介', $p['summary'] ?? null, false, true);
        payload_row('會員補充說明', $p['note'] ?? null, false, true);
    else:
        $itCode = (string) ($p['issue_type'] ?? '');
        payload_row('異常類型', SUBMISSION_ISSUE_TYPES[$itCode] ?? $itCode);
        payload_row('涉及欄位', $p['field_name'] ?? null);
        payload_row('問題說明', $p['description'] ?? null, false, true);
        payload_row('建議更正', $p['suggested_value'] ?? null, false, true);
        payload_row('參考網址', $p['reference_url'] ?? null, true);
    endif; ?>
  </dl>

  <?php if ($st !== 'pending'): ?>
  <p class="meta">
    審核結果：<strong><?= e(SUBMISSION_STATUSES[$st] ?? $st) ?></strong>
    ・審核人：<?= e($r['reviewed_by'] ?? '—') ?>
    ・時間：<?= e($r['reviewed_at'] ?? '—') ?>
    <?php if ($r['review_note'] !== null && $r['review_note'] !== ''): ?>
      <br>審核備註：<?= nl2br(e($r['review_note'])) ?>
    <?php endif; ?>
  </p>
  <?php else: ?>
  <div class="act-box">
    <form method="post" class="act-form">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="submission_id" value="<?= $sid ?>">
      <input type="hidden" name="back_status" value="<?= e($status) ?>">
      <input type="hidden" name="back_type" value="<?= e($typeFilter ?? '') ?>">
      <input type="hidden" name="p" value="<?= $page ?>">
      <label for="okNote<?= $sid ?>">核准備註（選填，將顯示給提交會員）</label>
      <input type="text" id="okNote<?= $sid ?>" name="review_note" maxlength="500" autocomplete="off" placeholder="例如：已收錄處理，謝謝協助">
      <?php if ($tp === 'new_book'): ?>
      <label class="chk">
        <input type="checkbox" name="create_draft" value="1">
        <span>同時於 <code>books</code> 建立未公開草稿（<code>is_published=0</code>，不自動公開）</span>
      </label>
      <?php endif; ?>
      <button type="submit" name="decision" value="approved" class="ok">核准</button>
    </form>

    <form method="post" class="act-form">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="submission_id" value="<?= $sid ?>">
      <input type="hidden" name="back_status" value="<?= e($status) ?>">
      <input type="hidden" name="back_type" value="<?= e($typeFilter ?? '') ?>">
      <input type="hidden" name="p" value="<?= $page ?>">
      <label for="rejNote<?= $sid ?>">駁回原因（必填，將顯示給提交會員）</label>
      <input type="text" id="rejNote<?= $sid ?>" name="review_note" required maxlength="500" autocomplete="off" placeholder="請簡述退回原因（例如：站上已收錄、資料不足、非書籍）">
      <button type="submit" name="decision" value="rejected" class="danger">駁回</button>
    </form>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<?php if ($pages > 1): ?>
<nav class="pager" aria-label="分頁">
  <?php for ($i = 1; $i <= $pages; $i++): ?>
    <?= $i === $page ? '<span aria-current="page">' . $i . '</span>' : '<a href="' . e($buildUrl($status, $typeFilter, $i)) . '">' . $i . '</a>' ?>
  <?php endfor; ?>
</nav>
<?php endif; ?>
</main><!--/email_off-->

<footer><div class="ft"><a href="/changelog.php" target="_blank" rel="noopener"><?= ($v = app_version()) !== '' ? 'v' . e($v) : '版本資訊' ?></a></div></footer>
</body>
</html>
