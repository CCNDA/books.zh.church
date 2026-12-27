<?php
// 複製為 config/app.local.php 後填入實際值(app.local.php 已在 .gitignore)
return [
    'app' => [
        'url'   => 'https://books.zh.church',
        'debug_magic_link' => 0, // 開發測試時設 1,API 才會回傳 magic_link
    ],
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'books',
        'user'    => 'DB_USER',
        'pass'    => 'DB_PASS',
        'charset' => 'utf8mb4',
    ],
    'api' => [
        'write_key' => 'X_API_KEY_FOR_WRITE_ENDPOINTS',
    ],
    'admin' => [
        // 後台 /admin/（app/lib/cf_access.php）：Cloudflare Access 保護，PHP 再驗 JWT。
        // access_team：Zero Trust 團隊網域；access_aud：Access 應用程式的 Application Audience (AUD) Tag（可多個）。
        // 任何一項沒填 → 後台一律 403（不放行）。certs_file 只給開發站測試用，正式站不要設。
        'access_team'  => 'TEAM.cloudflareaccess.com',
        'access_aud'   => ['ACCESS_APP_AUD_TAG'],
        'email_domain' => 'ccnda.org',
        'emails'       => [], // 空陣列＝整個網域都可以；要限定特定人就列 email
    ],
    'reviews' => [
        // 短評檢舉（app/lib/review_reports.php；熊叔叔 2026-12-06 ②乙）：同一則被幾位不同會員檢舉就先自動隱藏。
        // 熊叔叔之後可能會調；沒設或小於 1 就用 3。
        'autohide_threshold' => 3,
    ],
    'r2' => [
        // Cloudflare R2(S3 相容)— 書籍封面儲存,公開網址 + 上傳憑證
        'access_key_id'     => 'R2_ACCESS_KEY_ID',
        'secret_access_key' => 'R2_SECRET_ACCESS_KEY',
        'endpoint'          => 'https://<account_id>.r2.cloudflarestorage.com',
        'bucket'            => 'BUCKET_NAME',
        'public_url'        => 'https://imgr2.example.net',
        'prefix'            => 'books/',
    ],
    'discord' => [
        // 版本更新公告(tools/notify_discord.php)。到 Discord 頻道
        // 設定 → 整合 → 建立 Webhook 取得網址;此檔已在 .gitignore
        'webhook_url' => 'https://discord.com/api/webhooks/...',
        'username'    => '屬靈共同書目',
    ],
    'aws' => [
        'region'        => 'ap-northeast-1',
        'ses_from'      => 'support@ccnda.org',
        'ses_from_name' => 'CCNDA Support',
        'ses_reply_to'  => 'support@ccnda.org',
        // 若只有 SMTP 資訊,填 smtp 區塊即可(免 API Key,系統優先走 SMTP)
        'smtp' => [
            'host'       => 'email-smtp.ap-northeast-1.amazonaws.com',
            'port'       => 587,
            'encryption' => 'tls',
            'username'   => 'SES_SMTP_USERNAME',
            'password'   => 'SES_SMTP_PASSWORD',
        ],
    ],
    'daily_report' => [
        // 每日新品摘要信(tools/send_daily_report.php)的收件人;空陣列＝不寄
        'to' => [],
    ],
    'alert' => [
        // 【警報】信(tools/send_alert.php)的收件人;空陣列或沒寫＝用 daily_report.to。
        // 兩個都是空的就不寄警報(daily_new.sh 會記 [警告]);關掉摘要信又要收警報,這裡要填
        'to' => [],
    ],
    // 'test_login' => [
    //     // ★ 只給測試站（test-books.ps194.net）驗收用，正式機一律不要有這一段（deploy.sh 看到就停）。
    //     // 不經台灣聖經網 SSO 的測試會員登入（public/test_login.php；設計見 app/lib/test_login.php 檔頭）。
    //     // 全部成立才開：enabled 嚴格 true、資料庫是 books_dev、Host 在 hosts、Cloudflare Access 驗過且身分在 identities。
    //     'enabled'    => true,
    //     'audit_file' => '/srv/dev/books-test-login/audit.jsonl',    // 稽核 log（沒設就不開）
    //     'hosts'      => ['test-books.ps194.net'],
    //     'identities' => ['someone@example.org', 'service:<Cloudflare 服務權杖 Client ID>'],
    //     'accounts'   => [                                           // sso_id 只收 900000100～900000199 保留號碼
    //         'A' => ['sso_id' => 900000101, 'name' => '書目網驗收測試A'],
    //         'B' => ['sso_id' => 900000102, 'name' => '書目網驗收測試B'],
    //     ],
    // ],
];
