<?php
declare(strict_types=1);

/**
 * 短評檢舉與後台處理（M2-4；Asana 1218124616097280）。
 *
 * 熊叔叔 2026-12-06（小秘決策佇列轉達）：
 *   ① 只有登入會員能檢舉（限次數、擋同一人重複）。
 *   ② 同一則短評被 REVIEW_AUTOHIDE_THRESHOLD（設定值，預設 3）位不同會員檢舉 → 先自動隱藏；
 *      只藏不刪，管理員看過再恢復或下架，恢復要一鍵。
 *   ③ 每天巡檢看待處理數，有就 TG；自動隱藏的分開列（review_reports_summary()）。
 *
 * 「待處理」＝有 handled_at IS NULL 的檢舉。管理員處理（下架／維持公開／恢復）時，
 * 把這則的未處理檢舉全部寫成已處理，所以之後要再有門檻數的「新」檢舉人才會再自動隱藏。
 */

require_once __DIR__ . '/db.php';

const REVIEW_REPORT_REASONS = ['ad' => '廣告', 'abuse' => '人身攻擊', 'off_topic' => '與本書無關', 'other' => '其他'];
const REVIEW_AUTO_BY = 'auto';

/** 待處理＝有未處理檢舉，或還在自動隱藏（檢舉人刪帳號、檢舉跟著被刪，也不能讓它從後台消失）。r＝member_reviews。 */
const REVIEW_PENDING_SQL = "(EXISTS (SELECT 1 FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NULL)
                              OR (r.status = 'hidden' AND r.hidden_by = 'auto'))";

/**
 * 時間一律用台北時間寫入（同 public/admin/*.php 的 SET time_zone）。檢舉 API 與命令列工具沒有先設，
 * 不在這裡設的話，hidden_at／handled_at 會混著 UTC 與台北時間（12/6 實測統計印出 UTC 才發現）。
 */
function review_tz(PDO $pdo): void
{
    $pdo->exec("SET time_zone = '+08:00'");
}

function review_autohide_threshold(): int
{
    $n = (int) (app_config()['reviews']['autohide_threshold'] ?? 3);
    return $n >= 1 ? $n : 3;
}

/**
 * 會員檢舉一則短評。回傳 ['ok'=>bool, 'error'=>?string, 'counted'=>bool, 'auto_hidden'=>bool]。
 * error：not_found／own／hidden／bad_reason／note_too_long。
 * 同一人第二次檢舉同一則：ok=true、counted=false（不多算，也不告訴他）。
 */
function review_report(PDO $pdo, int $reviewId, int $memberId, string $reason, ?string $note, ?int $threshold = null): array
{
    $threshold ??= review_autohide_threshold();
    $res = ['ok' => false, 'error' => null, 'counted' => false, 'auto_hidden' => false];
    if (!isset(REVIEW_REPORT_REASONS[$reason])) {
        return ['error' => 'bad_reason'] + $res;
    }
    $note = $note === null ? null : trim($note);
    if ($note !== null && mb_strlen($note) > 200) {
        return ['error' => 'note_too_long'] + $res;
    }
    if ($note === '') {
        $note = null;
    }

    review_tz($pdo);
    $pdo->beginTransaction();
    try {
        // 鎖住這則短評：兩人同時檢舉時，數人數與自動隱藏只會有一個人做到
        $st = $pdo->prepare('SELECT member_id, status FROM member_reviews WHERE review_id = ? FOR UPDATE');
        $st->execute([$reviewId]);
        $rv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rv) {
            $pdo->rollBack();
            return ['error' => 'not_found'] + $res;
        }
        if ((int) $rv['member_id'] === $memberId) {
            $pdo->rollBack();
            return ['error' => 'own'] + $res;
        }
        if ($rv['status'] !== 'published') {
            $pdo->rollBack();
            return ['error' => 'hidden'] + $res;
        }
        // 不用 INSERT IGNORE：IGNORE 也會吞掉外鍵錯誤（會員不存在），變成「成功但沒存」。重複只靠 UNIQUE 擋，影響 0 列＝這人已經檢舉過
        $ins = $pdo->prepare('INSERT INTO review_reports (review_id, member_id, reason, note) VALUES (?, ?, ?, ?)
                                ON DUPLICATE KEY UPDATE review_id = review_id');
        $ins->execute([$reviewId, $memberId, $reason, $note]);
        $res['counted'] = $ins->rowCount() === 1;

        if ($res['counted']) {
            // 鎖定讀取：一定讀到最新已提交的檢舉，不受 REPEATABLE READ 快照建立時間影響
            $cnt = $pdo->prepare('SELECT COUNT(DISTINCT member_id) FROM review_reports WHERE review_id = ? AND handled_at IS NULL LOCK IN SHARE MODE');
            $cnt->execute([$reviewId]);
            $n = (int) $cnt->fetchColumn();
            if ($n >= $threshold) {
                $up = $pdo->prepare("UPDATE member_reviews SET status = 'hidden', hidden_by = ?, hidden_at = NOW(), hidden_reason = ?
                                      WHERE review_id = ? AND status = 'published'");
                $up->execute([REVIEW_AUTO_BY, "自動隱藏：{$n} 位會員檢舉", $reviewId]);
                $res['auto_hidden'] = $up->rowCount() === 1;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {   // commit 失敗或伺服器已回滾（死結）時，別讓 rollBack 的例外蓋掉真正的錯
            $pdo->rollBack();
        }
        throw $e;
    }
    $res['ok'] = true;
    return $res;
}

/** 把這則的未處理檢舉寫成已處理。 */
function review_reports_close(PDO $pdo, int $reviewId, string $by, string $result): void
{
    $st = $pdo->prepare('UPDATE review_reports SET handled_at = NOW(), handled_by = ?, result = ? WHERE review_id = ? AND handled_at IS NULL');
    $st->execute([$by, $result, $reviewId]);
}

/**
 * 後台動作。$action：hide（下架，必填原因；自動隱藏的按「確認下架」也走這裡）／keep（維持公開）／restore（恢復）。
 * $seen：後台頁面當時看到的「狀態:未處理檢舉數」（例 published:3）；給了就比對，不同代表頁面過期（新檢舉或同事已處理），不動。
 * 回傳 null＝成功，否則錯誤訊息（中文，給後台顯示）。
 */
function review_admin_action(PDO $pdo, int $reviewId, string $action, string $by, string $reason = '', ?string $seen = null): ?string
{
    $reason = trim($reason);
    review_tz($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT status, hidden_by FROM member_reviews WHERE review_id = ? FOR UPDATE');
        $st->execute([$reviewId]);
        $rv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rv) {
            $pdo->rollBack();
            return "找不到第 {$reviewId} 則短評";
        }
        if ($seen !== null) {
            $oc = $pdo->prepare('SELECT COUNT(*) FROM review_reports WHERE review_id = ? AND handled_at IS NULL');
            $oc->execute([$reviewId]);
            if ($seen !== $rv['status'] . ':' . (int) $oc->fetchColumn()) {
                $pdo->rollBack();
                return "第 {$reviewId} 則在你看的時候有變動（新的檢舉，或別人已經處理），沒有動它；請看一下最新狀態再按";
            }
        }
        switch ($action) {
            case 'hide':
                if ($reason === '') {
                    $pdo->rollBack();
                    return '下架要填原因';
                }
                if (mb_strlen($reason) > 255) {
                    $pdo->rollBack();
                    return '原因太長（255 字內）';
                }
                // 已經是管理員下架的不重寫（保留第一次的人與時間）；自動隱藏的改成管理員確認
                if ($rv['status'] !== 'hidden' || $rv['hidden_by'] === REVIEW_AUTO_BY) {
                    $pdo->prepare("UPDATE member_reviews SET status = 'hidden', hidden_by = ?, hidden_at = NOW(), hidden_reason = ? WHERE review_id = ?")
                        ->execute([$by, $reason, $reviewId]);
                }
                review_reports_close($pdo, $reviewId, $by, 'hidden');
                break;
            case 'keep':
                if ($rv['status'] !== 'published') {
                    $pdo->rollBack();
                    return '這則已經不是公開狀態；要讓它回來請按「恢復」';
                }
                review_reports_close($pdo, $reviewId, $by, 'kept');
                break;
            case 'restore':
                if ($rv['status'] !== 'hidden') {
                    $pdo->rollBack();
                    return '這則沒有被隱藏';
                }
                $pdo->prepare("UPDATE member_reviews SET status = 'published', hidden_by = NULL, hidden_at = NULL, hidden_reason = NULL WHERE review_id = ?")
                    ->execute([$reviewId]);
                review_reports_close($pdo, $reviewId, $by, 'kept');
                break;
            default:
                $pdo->rollBack();
                return '不認得的動作';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {   // commit 失敗或伺服器已回滾（死結）時，別讓 rollBack 的例外蓋掉真正的錯
            $pdo->rollBack();
        }
        throw $e;
    }
    return null;
}

/**
 * 每日通知用（熊叔叔 12/6 ③）：待處理則數，自動隱藏的分開列。唯讀。
 * @return array{pending:int, auto_hidden:list<array{review_id:int, book_id:int, title:string, reporters:int, hidden_at:string}>}
 */
function review_reports_summary(PDO $pdo): array
{
    review_tz($pdo);
    $pending = (int) $pdo->query('SELECT COUNT(*) FROM member_reviews r WHERE ' . REVIEW_PENDING_SQL)->fetchColumn();
    $rows = $pdo->query(
        "SELECT r.review_id, r.book_id, b.title, r.hidden_at,
                (SELECT COUNT(DISTINCT x.member_id) FROM review_reports x WHERE x.review_id = r.review_id AND x.handled_at IS NULL) AS reporters
           FROM member_reviews r JOIN books b ON b.book_id = r.book_id
          WHERE r.status = 'hidden' AND r.hidden_by = '" . REVIEW_AUTO_BY . "'
          ORDER BY r.hidden_at"
    )->fetchAll(PDO::FETCH_ASSOC);
    $auto = array_map(fn ($r) => [
        'review_id' => (int) $r['review_id'], 'book_id' => (int) $r['book_id'], 'title' => (string) $r['title'],
        'reporters' => (int) $r['reporters'], 'hidden_at' => (string) $r['hidden_at'],
    ], $rows);
    return ['pending' => $pending, 'auto_hidden' => $auto];
}
