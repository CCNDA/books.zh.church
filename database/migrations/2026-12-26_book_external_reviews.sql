-- 書目網各地讀書心得與影片（M3-1；母票 Asana 1221671980210643；規格票 1220695769004271）
-- 定案規格（熊叔叔 2026-12-19 晚 TG 第二批 #65「三題照建議」：一甲、二甲、三甲）：
--   - 版權（一甲）：只放標題＋來源名稱＋連結＋一兩句簡介（≤ 100 字）；影片用 YouTube 官方嵌入，不摘錄原文。
--   - 來源（二甲）：書目頁人工提報，後台審核通過才顯示；本會自家內容由小秘批次掛上。
--   - 規則：同一正規化 URL 不可重複（url_hash 唯一鍵）；影片只收合法 YouTube 網址並存 11 碼 video_id。
-- DDL：用 sudo ccnda-db-run <本檔> --commit 跑；可重跑（IF NOT EXISTS ＋ ON DUPLICATE KEY UPDATE）。
-- 回退與恢復 SOP：見同目錄 2026-12-26_book_external_reviews_rollback.sql（先停用所有寫入者並以 information_schema.innodb_trx 確認無在途／閒置未提交交易 → 設 umask 077 於受限私有目錄 mysqldump 備份 → 於隔離庫還原並依主鍵逐筆比對全部 16 欄位一致 → 刪表與移除 schema_migrations 登記；備份保存上限 30 天後依儲存環境規範安全清除）。
-- books 外鍵故意不寫 ON DELETE CASCADE：書不實刪（下架＝is_published），有收錄心得的書被誤刪會被擋下；
-- 重複書合併時由 ext_review_merge_book() 搬移至主檔。

CREATE TABLE IF NOT EXISTS book_external_reviews (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  book_id       INT UNSIGNED NOT NULL,
  type          ENUM('article','video') NOT NULL COMMENT '類型：article（文章心得）／video（YouTube 影片）',
  title         VARCHAR(200) NOT NULL COMMENT '文章或影片標題',
  source_name   VARCHAR(100) NOT NULL COMMENT '來源名稱（部落格、媒體、教會或頻道名）',
  url           VARCHAR(500) NOT NULL COMMENT '正規化後原始連結（文章限公開 http/https；影片統一為 YouTube watch 連結）',
  url_hash      CHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL COMMENT 'SHA-256(正規化 url)，防止同連結重複提報',
  video_id      VARCHAR(16) CHARACTER SET ascii COLLATE ascii_general_ci NULL COMMENT 'YouTube 11 碼影片 ID（僅 type=video 有值，嚴格白名單 [A-Za-z0-9_-]{11}）',
  summary       VARCHAR(100) NULL COMMENT '一兩句簡介（≤ 100 字，不摘錄原文；提報時可留空由後台補寫）',
  submitted_by  VARCHAR(190) NULL COMMENT '提報人識別（例：member:123、guest:暱稱、或同工 email）',
  status        ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending' COMMENT '審核狀態：待審／已核准／已退回',
  reviewed_by   VARCHAR(190) NULL COMMENT '審核人（後台 @ccnda.org email）',
  reviewed_at   DATETIME NULL COMMENT '審核時間（核准或退回時間，台北時間）',
  reject_reason VARCHAR(255) NULL COMMENT '退回原因（status=rejected 時必填）',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '提報時間（台北時間）',
  approved_at   DATETIME NULL COMMENT '核准上架時間（僅 status=approved 有值）',
  PRIMARY KEY (id),
  UNIQUE KEY uq_ber_url_hash (url_hash),
  KEY idx_ber_book_status (book_id, status, approved_at),
  KEY idx_ber_status_created (status, created_at),
  CONSTRAINT fk_ber_book FOREIGN KEY (book_id) REFERENCES books(book_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='各地讀書心得與影片（M3）';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-26_book_external_reviews.sql', NOW(), '各地讀書心得與影片 book_external_reviews（M3-1）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
