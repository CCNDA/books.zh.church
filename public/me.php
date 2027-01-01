<?php
declare(strict_types=1);
// 我的帳號：暱稱、頭像、我的書庫、我的提報與異常回報、我的短評、登出、刪除帳號（M2-1／M2-2／M2-3／M2-5）。登出、刪除都只收 POST＋CSRF。
require_once dirname(__DIR__) . '/app/lib/member.php';
require_once dirname(__DIR__) . '/app/lib/release.php';
require_once dirname(__DIR__) . '/app/lib/shelves.php';
require_once dirname(__DIR__) . '/app/lib/reviews.php';
require_once dirname(__DIR__) . '/app/lib/user_submissions.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
member_session();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!member_check_csrf()) {
        http_response_code(400);
        echo '表單過期了，請重新整理再試一次';
        exit;
    }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'logout') {
        member_logout();
        header('Location: /', true, 303);
        exit;
    }
    if ($act === 'delete') {
        $m = member_current();
        if ($m && ($_POST['confirm'] ?? '') === 'yes') {
            member_delete((int) $m['member_id']);
            header('Location: /?deleted=1', true, 303);
            exit;
        }
        header('Location: /me.php?need_confirm=1', true, 303);
        exit;
    }
    header('Location: /me.php', true, 303);
    exit;
}

$m = member_current();
if (!$m) {
    header('Location: /login.php?r=' . rawurlencode('/me.php'), true, 302);
    exit;
}
$csrf = (string) $_SESSION['csrf'];
$myReviews = [];
try {
    $myReviews = review_list_for_member(db(), (int) $m['member_id'], 1, 20)['items'];
} catch (Throwable $ex) {
    $myReviews = []; // 資料表尚未建立時不影響帳號頁
}
$shelfCounts = null;
try {
    if (shelf_table_exists(db(), 'member_books')) {
        $shelfCounts = shelf_counts(db(), (int) $m['member_id']);
    }
} catch (Throwable $ex) {
    $shelfCounts = null;
}
$subCounts = null;
try {
    if (submission_table_exists(db(), 'user_submissions')) {
        $subCounts = submission_list_for_member(db(), (int) $m['member_id'], 1, 1)['counts'];
    }
} catch (Throwable $ex) {
    $subCounts = null;
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>我的帳號｜屬靈共同書目</title>
<style>
:root{--paper:#f2f6f9;--card:#fff;--ink:#14303c;--ink-soft:#5c7482;--gold:#0e6d94;--line:#e2e8ee;--accent:#177da8;--danger:#b42318}
*{box-sizing:border-box}
body{margin:0;background:var(--paper);color:var(--ink);font-family:"Noto Sans TC","Microsoft JhengHei",sans-serif;line-height:1.7}
main{max-width:640px;margin:40px auto;padding:0 20px}
a{color:var(--gold)}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:20px 22px;margin-top:16px}
.who{display:flex;align-items:center;gap:14px}
.who img,.who .ph{width:56px;height:56px;border-radius:50%;object-fit:cover;background:#2f8fb8;color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.4rem}
.who [hidden]{display:none}
h1{font-size:1.4rem;margin:0}
.note{color:var(--ink-soft);font-size:.9rem}
button{font:inherit;padding:8px 18px;border-radius:8px;cursor:pointer;border:1px solid var(--accent);background:var(--accent);color:#fff}
button.danger{background:#fff;color:var(--danger);border-color:var(--danger)}
label{display:block;margin:10px 0}
:focus-visible{outline:3px solid #f0c04a;outline-offset:2px}
.warn{color:var(--danger)}
.rv-item{padding:12px 0;border-bottom:1px dashed var(--line)}
.rv-item:last-child{border-bottom:0}
.rv-stars{color:#d98a00}
.rv-badge{display:inline-block;padding:1px 7px;border-radius:10px;font-size:.78rem;margin-left:6px}
.rv-badge.pub{background:#e6f4ea;color:#137333}
.rv-badge.hidden{background:#fce8e6;color:#b42318}
.rv-badge.pending{background:#fef7e0;color:#8a4500}
.rv-body{margin:6px 0 0;white-space:pre-wrap;word-break:break-word;font-size:.92rem}
</style>
</head>
<body>
<main>
<p><a href="/">← 回書目瀏覽</a></p>
<section class="card who" aria-label="我的資料">
  <?php $initial = member_avatar_initial((string) $m['name']); ?>
  <?php if ($m['avatar_url']): ?><img src="<?= member_e($m['avatar_url']) ?>" alt="" data-avatar-fallback><div class="ph" aria-hidden="true" hidden><?= member_e($initial) ?></div><?php else: ?><div class="ph" aria-hidden="true"><?= member_e($initial) ?></div><?php endif; ?>
  <div><h1><?= member_e($m['name']) ?></h1><div class="note">用台灣聖經網帳號登入。暱稱和頭像跟著台灣聖經網，下次登入時更新。</div></div>
</section>
<section class="card" aria-labelledby="hShelf">
  <h2 id="hShelf" style="font-size:1.05rem;margin:0 0 6px">我的書庫</h2>
  <?php if ($shelfCounts !== null): ?>
  <p class="note" style="margin:0 0 10px">共 <?= (int) $shelfCounts['total'] ?> 本（想讀 <?= (int) $shelfCounts['want'] ?>・在讀 <?= (int) $shelfCounts['reading'] ?>・已讀 <?= (int) $shelfCounts['read'] ?>）</p>
  <?php else: ?>
  <p class="note" style="margin:0 0 10px">管理你的想讀、在讀、已讀書單與公開設定。</p>
  <?php endif; ?>
  <p style="margin:0"><a href="/shelf.php">前往我的書庫 →</a></p>
</section>
<section class="card" aria-labelledby="hSub">
  <h2 id="hSub" style="font-size:1.05rem;margin:0 0 6px">我的提報與異常回報</h2>
  <?php if ($subCounts !== null): ?>
  <p class="note" style="margin:0 0 10px">共 <?= (int) $subCounts['total'] ?> 筆（待審核 <?= (int) $subCounts['pending'] ?>・已核准 <?= (int) $subCounts['approved'] ?>・已駁回 <?= (int) $subCounts['rejected'] ?>）</p>
  <?php else: ?>
  <p class="note" style="margin:0 0 10px">協助補充站上缺少的屬靈書籍，或回報書目資料錯誤與連結異常。</p>
  <?php endif; ?>
  <p style="margin:0"><a href="/submit.php">補充新書／查看我的提報紀錄 →</a> ・ <a href="/submit.php?type=book_issue">回報書目異常</a></p>
</section>
<section class="card" aria-labelledby="hPriv">
  <h2 id="hPriv" style="font-size:1.05rem;margin:0 0 6px">本站存了什麼</h2>
  <p class="note" style="margin:0">只存台灣聖經網給的會員編號、暱稱、頭像網址，以及第一次和最近一次登入時間；不存 Email、不存密碼。</p>
</section>
<section class="card" aria-labelledby="hRev">
  <h2 id="hRev" style="font-size:1.05rem;margin:0 0 8px">我的短評（<?= count($myReviews) ?>）</h2>
  <?php if (!$myReviews): ?>
  <p class="note" style="margin:0">目前還沒有發表短評。瀏覽任一本書即可給予五星評分並撰寫 70–500 字短評。</p>
  <?php else: ?>
  <?php foreach ($myReviews as $rv):
      $stLabel = $rv['status'] === 'hidden' ? '已隱藏' : ($rv['status'] === 'pending' ? '審核中' : '公開中');
      $stCls = $rv['status'] === 'hidden' ? 'hidden' : ($rv['status'] === 'pending' ? 'pending' : 'pub');
      $stars = str_repeat('★', $rv['rating']) . str_repeat('☆', 5 - $rv['rating']);
  ?>
  <div class="rv-item">
    <div><a href="/book/<?= (int) $rv['book_id'] ?>"><?= member_e($rv['book_title']) ?></a><span class="rv-badge <?= $stCls ?>"><?= $stLabel ?></span></div>
    <div class="note"><span class="rv-stars" aria-label="<?= (int) $rv['rating'] ?> 顆星"><?= $stars ?></span>・實用 <?= (int) $rv['helpful_cnt'] ?>・<?= member_e(substr($rv['created_at'], 0, 10)) ?></div>
    <p class="rv-body"><?= member_e($rv['body']) ?></p>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</section>
<section class="card">
  <form method="post" action="/me.php"><input type="hidden" name="csrf" value="<?= member_e($csrf) ?>"><input type="hidden" name="act" value="logout"><button type="submit">登出</button></form>
</section>
<section class="card" aria-labelledby="hDel">
  <h2 id="hDel" style="font-size:1.05rem;margin:0 0 6px">刪除帳號</h2>
  <p class="note" style="margin:0">刪除後，你在本站的資料（之後的「我的書庫」、評分、短評與提報紀錄）會一起刪掉，無法復原。台灣聖經網的帳號不受影響。</p>
  <?php if (isset($_GET['need_confirm'])): ?><p class="warn" role="alert">要先勾選「我確定要刪除」。</p><?php endif; ?>
  <form method="post" action="/me.php">
    <input type="hidden" name="csrf" value="<?= member_e($csrf) ?>"><input type="hidden" name="act" value="delete">
    <label><input type="checkbox" name="confirm" value="yes"> 我確定要刪除</label>
    <button type="submit" class="danger">刪除我的帳號</button>
  </form>
</section>
</main>
<script src="<?= member_e(asset_url('/assets/avatar-fallback.js')) ?>" defer></script>
</body>
</html>
