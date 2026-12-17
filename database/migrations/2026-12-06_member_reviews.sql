-- 書目網會員短評＋按實用＋檢舉（M2-3／M2-4；Asana 1218125899210184、1218124616097280）
-- 規格：docs/m2-3-ratings-reviews-draft.md 第 1 節（4dc7189）、docs/m2-4-admin-mvp.md A1／A2／A2b（01c02b2）
-- 熊叔叔決定：11/19 短評直接公開、事後檢舉下架；12/6 ①只有登入會員能檢舉 ②3 位不同會員檢舉先自動隱藏（門檻是設定值）
-- 相依：2026-11-28_members.sql（members）。DDL：用 sudo ccnda-db-run <本檔> --commit 跑；可重跑（IF NOT EXISTS）。
-- 刪會員 → 他的短評、按讚、檢舉一起刪（ON DELETE CASCADE）；刪短評 → 那則的按讚、檢舉一起刪。

CREATE TABLE IF NOT EXISTS member_reviews (
  review_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  book_id       INT UNSIGNED NOT NULL,
  member_id     INT UNSIGNED NOT NULL,
  rating        TINYINT UNSIGNED NOT NULL COMMENT '1～5',
  body          TEXT NOT NULL COMMENT '短評本文；字數在伺服器端檢查（空白不算，≥ 70）',
  status        ENUM('pending','published','hidden') NOT NULL DEFAULT 'published',
  helpful_cnt   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '冗餘計數，以 review_helpful 為準',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  hidden_by     VARCHAR(190) NULL COMMENT '下架的人（後台 email）；auto＝滿門檻自動隱藏',
  hidden_at     DATETIME NULL,
  hidden_reason VARCHAR(255) NULL,
  PRIMARY KEY (review_id),
  UNIQUE KEY uq_mr_book_member (book_id, member_id),
  KEY idx_mr_book_status (book_id, status, helpful_cnt),
  KEY idx_mr_member (member_id),
  CONSTRAINT fk_mr_book   FOREIGN KEY (book_id)   REFERENCES books(book_id),   -- 故意不寫 ON DELETE：書不實刪（下架＝is_published），有短評的書被誤刪會被擋下
  CONSTRAINT fk_mr_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE,
  CONSTRAINT ck_mr_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='會員短評（每人每書一則）';

CREATE TABLE IF NOT EXISTS review_helpful (
  review_id  INT UNSIGNED NOT NULL,
  member_id  INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (review_id, member_id),
  CONSTRAINT fk_rh_review FOREIGN KEY (review_id) REFERENCES member_reviews(review_id) ON DELETE CASCADE,
  CONSTRAINT fk_rh_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短評按實用（一人一則一次）';

CREATE TABLE IF NOT EXISTS review_reports (
  report_id  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  review_id  INT UNSIGNED NOT NULL,
  member_id  INT UNSIGNED NOT NULL COMMENT '檢舉人（登入會員）',
  reason     ENUM('ad','abuse','off_topic','other') NOT NULL COMMENT '廣告／人身攻擊／與本書無關／其他',
  note       VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  handled_at DATETIME NULL,
  handled_by VARCHAR(190) NULL,
  result     ENUM('kept','hidden') NULL COMMENT 'NULL＝待處理',
  PRIMARY KEY (report_id),
  UNIQUE KEY uq_rr_review_member (review_id, member_id),
  KEY idx_rr_pending (handled_at, review_id),
  CONSTRAINT fk_rr_review FOREIGN KEY (review_id) REFERENCES member_reviews(review_id) ON DELETE CASCADE,
  CONSTRAINT fk_rr_member FOREIGN KEY (member_id) REFERENCES members(member_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='短評檢舉（一人一則一次）';

INSERT INTO schema_migrations (version, applied_at, note) VALUES
  ('2026-12-06_member_reviews.sql', NOW(), '會員短評 member_reviews＋按實用 review_helpful＋檢舉 review_reports（M2-3／M2-4）')
ON DUPLICATE KEY UPDATE note = VALUES(note);
