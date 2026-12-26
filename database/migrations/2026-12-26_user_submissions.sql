-- 書目網會員補充建檔與書目異常回報＋後台審核（M2-5；Asana 1221810890524224）
-- 相依：2026-11-28_members.sql（members）。DDL：用 sudo ccnda-db-run <本檔> --commit 跑；可重跑（IF NOT EXISTS）。
-- 說明：
--   - submission_type：new_book（補充新書建檔，book_id 建立時為 NULL，核准建草稿時可回填）／book_issue（書目異常回報，book_id 必填）
--   - status：pending（待審核）→ approved（已核准）／rejected（已駁回），狀態機不允許重複審核
--   - 刪帳號時 ON DELETE CASCADE 一併刪除該會員的提報紀錄；書籍合併刪除副檔時 ON DELETE SET NULL 避免外鍵阻擋

CREATE TABLE IF NOT EXISTS user_submissions (
  submission_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  member_id       INT UNSIGNED NOT NULL COMMENT '提交會員（members.member_id）',
  submission_type ENUM('new_book','book_issue') NOT NULL COMMENT '提報類型：new_book 補充建檔／book_issue 書目異常回報',
  book_id         INT UNSIGNED NULL COMMENT '關聯書目（book_issue 必填；new_book 建立時為 NULL，核准建草稿後可回填）',
  payload_json    TEXT NOT NULL COMMENT '結構化提交內容 JSON（經伺服器白名單驗證與清理）',
  status          ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending' COMMENT '審核狀態',
  reviewed_by     VARCHAR(190) NULL COMMENT '審核管理員 email（Cloudflare Access）',
  reviewed_at     DATETIME NULL COMMENT '審核時間（台北時間）',
  review_note     VARCHAR(500) NULL COMMENT '審核備註／駁回原因（顯示給提交會員）',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (submission_id),
  KEY idx_us_status_created (status, created_at),
  KEY idx_us_member_created (member_id, created_at),
  KEY idx_us_book_status (book_id, status),
  KEY idx_us_type_status_created (submission_type, status, created_at),
  CONSTRAINT fk_us_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
  CONSTRAINT fk_us_book   FOREIGN KEY (book_id)   REFERENCES books(book_id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='會員補充建檔與書目異常回報（M2-5）';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-26_user_submissions.sql', NOW(), '會員補充建檔與書目異常回報 user_submissions（M2-5）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
