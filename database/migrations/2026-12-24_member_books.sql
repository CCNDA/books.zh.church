-- 書目網會員書庫（M2-2；Asana 1218125899197458；熊叔叔 2026-11-27、2026-12-24 TG 定案）
-- DDL，要用 sudo ccnda-db-run <本檔> --commit 跑（試跑帳號沒有 DDL 權限）；可重跑。
-- 相依：2026-11-28_members.sql（members）。
-- 規格：
--   - 三態互斥：want（想讀）／reading（在讀）／read（已讀），一位會員對一本書只有一列
--   - 公開設定：整庫開關 members.shelf_public（預設 0 不公開），以及會員自選是否允許搜尋引擎收錄
--     members.shelf_indexable（預設 1，公開時原則開放收錄、會員可取消改 noindex；0 本空書庫仍給 noindex）
--   - 刪帳號時 ON DELETE CASCADE 一起刪；books 不設 ON DELETE CASCADE（書不真刪，重複合併由 merge_duplicate_books.php 搬移）

CREATE TABLE IF NOT EXISTS member_books (
  member_id  INT UNSIGNED NOT NULL,
  book_id    INT UNSIGNED NOT NULL,
  state      ENUM('want','reading','read') NOT NULL COMMENT '想讀／在讀／已讀',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '第一次加入書庫',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '最後一次改狀態',
  PRIMARY KEY (member_id, book_id),
  KEY idx_mb_member_state (member_id, state, updated_at),
  KEY idx_mb_book (book_id),
  CONSTRAINT fk_mb_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
  CONSTRAINT fk_mb_book   FOREIGN KEY (book_id)   REFERENCES books(book_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='會員書庫（M2-2）';

ALTER TABLE members
  ADD COLUMN IF NOT EXISTS shelf_public TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '書庫公開：0 不公開（預設）、1 公開',
  ADD COLUMN IF NOT EXISTS shelf_indexable TINYINT(1) NOT NULL DEFAULT 1
    COMMENT '公開書庫允許搜尋引擎收錄：1 允許（公開時預設）、0 noindex（僅限有連結者）';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-24_member_books.sql', NOW(), '會員書庫 member_books＋members.shelf_public／shelf_indexable（M2-2）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
