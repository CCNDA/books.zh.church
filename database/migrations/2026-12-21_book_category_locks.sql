-- 書目網「人工分類」表（Asana 1219443739920971；熊叔叔 2026-12-21 TG 甲）
-- 表上的書，每日分類套用（17 支 apply_*_categories.php、classify_categories.php）都不改它的瀏覽分類。
-- DDL，要用 sudo ccnda-db-run <本檔> --commit 跑（試跑帳號沒有 DDL 權限）；可重跑。
-- 不設外鍵：書被合併刪掉時，鎖定列留著也不影響（套用腳本只看書號在不在表上）。
-- 撤銷：DELETE FROM book_category_locks WHERE book_id IN (…)；整個不要了請熊叔叔 DROP TABLE（db-run 沒有 DROP 權限）。
CREATE TABLE IF NOT EXISTS book_category_locks (
  book_id     INT UNSIGNED NOT NULL,
  category_id INT UNSIGNED NOT NULL COMMENT '人工決定的主分類（categories.category_id）',
  reason      VARCHAR(200) NOT NULL DEFAULT '' COMMENT '為什麼人工分類',
  locked_by   VARCHAR(40)  NOT NULL DEFAULT '' COMMENT '誰決定的',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (book_id),
  KEY idx_category (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='人工分類：每日分類套用跳過這些書';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-21_book_category_locks.sql', NOW(), '人工分類表 book_category_locks（每日分類套用跳過）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
