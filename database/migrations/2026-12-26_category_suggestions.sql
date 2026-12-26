-- 書目網：會員建議分類修改（Asana 1219954691392791；熊叔叔 2026-10-28、2026-12-06 三甲定案）
-- 規則：只有登入會員可提建議（每人每書至多一筆待審）→ 進後台待審 → 管理員核可才直接改 books.category_id，
--       並同步補 book_subjects（scheme='cat'）與寫入 book_category_locks（避免隔天自動分類覆寫）。
-- 相依：2026-11-28_members.sql（members）、2026-12-21_book_category_locks.sql（book_category_locks，選用）。
-- DDL：用 sudo ccnda-db-run database/migrations/2026-12-26_category_suggestions.sql --commit 跑；可重跑（IF NOT EXISTS）。
-- 刪會員 → 其建議紀錄一併刪除（ON DELETE CASCADE）；書不實刪（fk_cs_book 不寫 ON DELETE CASCADE，同 member_reviews）。

CREATE TABLE IF NOT EXISTS category_suggestions (
  suggestion_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  book_id               INT UNSIGNED NOT NULL,
  member_id             INT UNSIGNED NOT NULL COMMENT '提出建議的登入會員',
  current_category_id   INT UNSIGNED NULL COMMENT '送出當下該書的原分類快照（供後台核對是否已變動）',
  suggested_category_id INT UNSIGNED NOT NULL COMMENT '建議改為的目標分類（categories.category_id）',
  reason                VARCHAR(300) NOT NULL DEFAULT '' COMMENT '會員補充說明（選填，300 字內）',
  status                ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  pending_flag          TINYINT UNSIGNED NULL DEFAULT 1 COMMENT '待審為 1、已結案改 NULL，搭配唯一鍵保證每人每書至多一筆待審',
  reviewed_by           VARCHAR(190) NULL COMMENT '審核管理員 email（Cloudflare Access）',
  reviewed_at           DATETIME NULL,
  review_note           VARCHAR(255) NULL COMMENT '管理員備註或駁回原因',
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (suggestion_id),
  UNIQUE KEY uq_cs_book_member_pending (book_id, member_id, pending_flag),
  KEY idx_cs_status_created (status, created_at),
  KEY idx_cs_book_status (book_id, status),
  KEY idx_cs_member_created (member_id, created_at),
  CONSTRAINT fk_cs_book          FOREIGN KEY (book_id)               REFERENCES books(book_id),
  CONSTRAINT fk_cs_member        FOREIGN KEY (member_id)             REFERENCES members(member_id) ON DELETE CASCADE,
  CONSTRAINT fk_cs_suggested_cat FOREIGN KEY (suggested_category_id) REFERENCES categories(category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='會員建議分類修改（後台管理員審核後更新分類並鎖定人工分類）';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-26_category_suggestions.sql', NOW(), '會員建議分類修改表 category_suggestions（Asana 1219954691392791）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
