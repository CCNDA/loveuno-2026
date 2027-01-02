<?php

return [
    // 對外連結：Nien Chen 2023-12-23 在 Figma（Index2、menu、Register）留的轉址短網址，轉到正確網址、帶 loveuno 來源追蹤（熊叔叔 2026-11-05 TG）
    // 2026-11-30 熊叔叔 TG：短網址都換成正式網址（小芯逐一展開；utm 參數照原短網址保留）
    'links' => [
        'devote' => 'https://www.ccnda.org/devote?utm_source=loveuno&utm_medium=loveuno&utm_campaign=loveuno&utm_id=loveuno',      // 協會奉獻頁
        'ccnda' => 'https://www.ccnda.org/?utm_source=loveuno&utm_medium=loveuno&utm_campaign=loveuno&utm_id=loveuno',       // 網路發展協會
        'church' => 'https://church.oursweb.net/',      // 教會名錄
        'books' => 'https://books.zh.church/?utm_source=loveuno&utm_medium=loveuno&utm_campaign=loveuno',       // 屬靈共同書目（熊叔叔 2026-12-01：頁尾的 Oursweb 拿掉、換成這個）
        'taiwanbible' => 'https://taiwanbible.com/web/first.jsp', // 台灣聖經網
        'facebook' => 'https://www.facebook.com/100064814103255',
        'line' => 'https://page.line.me/qxj8321b',        // LINE 官方帳號
        'telegram' => 'https://t.me/ccnda',
        'google_review' => 'https://www.google.com/search?q=%E4%B8%AD%E8%8F%AF%E5%9F%BA%E7%9D%A3%E6%95%99%E7%B6%B2%E8%B7%AF%E7%99%BC%E5%B1%95%E5%8D%94%E6%9C%83&ludocid=8520962989889011800#lrd=0x3442a99eac48e7bd:0x76408ab17c95c058,3', // 設計稿的星星：協會 Google 評論
        'instagram' => 'https://www.instagram.com/ccndaorg/',     // Nien Chen「少了 IG 和 Messenger」（熊叔叔 11/5「要加，都是用協會的」）
        'messenger' => 'https://m.me/100064814103255',
    ],

    // 舊站照片的公開網址（舊站 R2_PUBLIC_URL；熊叔叔 11/22 選甲：新版直接用 R2 原檔、不搬）。只讀，見 App\Support\PhotoStore
    'legacy_photo_url' => env('LEGACY_PHOTO_URL', ''),
    // 縮圖快取（storage/app/thumbs）總量上限，MB；thumbs:prune 每天砍到這個數以下（公測站磁碟小，2026-12-03）
    'thumb_cache_mb' => (int) env('LOVEUNO_THUMB_CACHE_MB', 500),
    // 頁面上的照片直接給 R2 網址（PhotoUrl）；設 false 全部回到站內路由（12/15 會議三-11）
    'photo_direct' => (bool) env('LOVEUNO_PHOTO_DIRECT', true),

    // 開放註冊。11/8 會員大會是展示版，不開放；年底正式開放時才打開（熊叔叔 10/29：預計年底）
    // 新會員開通後的歡迎紙條由哪個帳號傳（協會帳號的 users.id；沒設就不傳）。2026-12-21
    'welcome_sender_id' => (int) env('LOVEUNO_WELCOME_SENDER_ID', 0),

    'registration_open' => (bool) env('REGISTRATION_OPEN', false),

    // 公測邀請制（熊叔叔 11/16 選乙；Asana 1220564012971609）：開著時只有名單上的人（users.beta_invited_at）和管理員能登入
    // 名單用 php artisan beta:invite 管理。測試站、展示版不設＝關
    'beta_invite_only' => (bool) env('BETA_INVITE_ONLY', false),

    // 公測停寫開關（熊叔叔 11/17 選甲；Asana 1220586286066431）：開著時只能看、不能寫（登入登出除外）
    // 改 .env 後 php artisan config:clear（有 config:cache 就重跑 config:cache）
    'beta_readonly' => (bool) env('BETA_READONLY', false),
    // 維護頁預計開放時間（Asana 1221801241608096）：ISO 8601 帶時區，例 2027-01-01T15:00:00+08:00；沒設或格式不對就不顯示
    // 切換手冊：artisan down 之前設好再 config:cache；開站後拿掉
    'maint_until' => env('LOVEUNO_MAINT_UNTIL'),
    // 公測站整站 noindex（小秘 12/21 SEO 檢查；Asana 1221726758472964）：公測站設 true；正式站、測試站不設＝關
    'seo_noindex' => (bool) env('SEO_NOINDEX', false),
    // 每日登入固定給幾點：只有測試用（phpunit.xml 設 1，餘額才算得準）；正式、公測站不設，照 Points::DAILY_LOGIN_RANGE 隨機 1～3
    'points_login_fixed' => env('LOVEUNO_POINTS_LOGIN_FIXED') === null ? null : (int) env('LOVEUNO_POINTS_LOGIN_FIXED'),

    // 公測寫入紀錄＋回寫待送清單（熊叔叔 11/17 選甲、11/18 選乙）：公測站開，測試站、展示版不設＝關
    'beta_audit' => (bool) env('BETA_AUDIT', false),
    // 寫入紀錄只留幾天（存整筆欄位，含 email、手機；小布 11/21 審查 🟡6）。每天 03:40 php artisan beta:prune-audits
    'beta_audit_keep_days' => (int) env('BETA_AUDIT_KEEP_DAYS', 60),

    // 會員自己註銷帳號（熊叔叔 11/22 TG 選丙：公測期間先關掉，正式上線前再決定舊站帳號怎麼處理）
    // 公測站 .env 設 ACCOUNT_DELETE_ENABLED=false；其他站不設＝開
    'account_delete_enabled' => (bool) env('ACCOUNT_DELETE_ENABLED', true),

    // 簡訊（手機認證）：log＝只寫進 laravel.log（測試站）；twsms＝台灣簡訊（正式站，熊叔叔 10/29「沿用」舊站帳號）
    // 🔴 正式站一定要設 twsms：log 模式會把認證碼寫進記錄檔
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'twsms_username' => env('TWSMS_USERNAME'),
        'twsms_password' => env('TWSMS_PASSWORD'),
    ],

    // Web Push 的 VAPID 金鑰（php artisan push:vapid 產生、寫進 .env；沒有就不送推播）
    'push' => [
        'public_key' => env('VAPID_PUBLIC_KEY', ''),
        'private_key' => env('VAPID_PRIVATE_KEY', ''),
    ],

    // 會員收不到簡訊等問題要寫信來的地方（熊叔叔 10/29「愛諾園有愛諾園的專屬信箱 support@loveuno.com」）
    // 愛的見證照片自動找臉：Python（裝了 opencv）和 face_focus.py 的路徑；任一個不存在就不找（用預設焦點）
    'face' => [
        'python' => env('LOVEUNO_FACE_PYTHON', '/opt/loveuno-face/venv/bin/python'),
        'script' => env('LOVEUNO_FACE_SCRIPT', '/opt/loveuno-face/face_focus.py'),
    ],

    // 名錄公開的機構清單（每天同步教會，自我介紹選教會用；熊叔叔 11/6 決定 #11 甲）
    'directory_churches_url' => env('DIRECTORY_CHURCHES_URL', 'https://church.oursweb.net/data/church.json'),

    // 聯絡我們的「我不是機器人」（Cloudflare Turnstile）：兩個都有值才檢查。Secret 不進 git、不經過信／TG
    'turnstile' => [
        'site' => env('TURNSTILE_SITE_KEY', ''),
        'secret' => env('TURNSTILE_SECRET', ''),
    ],

    'contact_email' => env('LOVEUNO_CONTACT_EMAIL', 'support@loveuno.com'),

    // 手機認證暫停用的開關（平常 true）。false：填號碼、輸入認證碼、後台手動通過都先停，畫面請會員寫信。
    // 退回 2.5.0 以前的版本時一定要先關：舊版查不到新寫法的重複號碼。改了要跑 config:cache。
    'phone_verify_open' => (bool) env('LOVEUNO_PHONE_VERIFY_OPEN', true),

    // 久未登入三段（members:inactive-stages，每天 04:30）：半年寄信、一年寄信並藏起來、兩年藏起來。
    // 預設關：公測期間舊站排程還在跑，兩邊都開會重複寄信；新站取代舊站那天才打開（熊叔叔 2026-12-07 TG 甲；Asana 1221086075491638）
    // 每天上限照舊站（熊叔叔 2026-12-17 TG 甲）：半年 7、一年 10、兩年 33
    'inactive_stages' => [
        'enabled' => (bool) env('LOVEUNO_INACTIVE_STAGES_ENABLED', false),
        'limits' => [1 => 7, 2 => 10, 3 => 33],
    ],

    // 收不到手機認證碼的人，把會員編號傳簡訊到這支協會手機，由同工人工驗證（熊叔叔 2026-12-01）。
    // 號碼是協會官網聯絡頁上公開的那一支。改這裡之後公測站要跑 config:cache。
    'help_sms_number' => env('LOVEUNO_HELP_SMS_NUMBER', '0981-454-265'),

    // 連不上 WhatsApp 的國家：人工認證那一頁不放 WhatsApp，改請會員傳簡訊或寫信
    'no_whatsapp_countries' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOVEUNO_NO_WHATSAPP_COUNTRIES', '86'))))),

    // 手機認證會寄簡訊的國碼；不在這裡的國家填完號碼不寄簡訊，直接請會員用 WhatsApp 或寫信，由同工人工認證。
    // 簡訊商開通新的國家，就把國碼加進 .env 的 LOVEUNO_SMS_COUNTRIES（整串都要寫），不用改程式；改完要跑 config:cache。
    // 德國、法國、澳門、紐西蘭近 90 天幾乎沒有人收得到，先不寄（2027-01-02）。
    'sms_countries' => array_values(array_filter(array_map('trim', explode(',', (string) env('LOVEUNO_SMS_COUNTRIES', '886,852,86,65,60,81,82,63,62,66,84,91,1,61,44'))))),

    // 廣告位（partials/ad-slot，300x250）接 Google Ad Manager（熊叔叔 2026-12-01；版位語法小秘 12/1 從 Ad Manager 回讀）。
    // enabled 沒開：第一個版位放協會的奉獻支持、其他不顯示，也不會載入 Google 的 script。
    // units 的順序＝頁面上由上到下。2026-12-07 起手機版日記牆每 10 篇再插一格（第一個），同一個版位會在同一頁出現好幾次，
    // 靠不同的 div id 區分（右欄 div-gpt-ad-LoveunoA、牆裡 div-gpt-ad-feed1…）。改這裡之後公測站要跑 config:cache。
    'gam' => [
        'enabled' => (bool) env('LOVEUNO_GAM_ENABLED', false),
        'network' => env('LOVEUNO_GAM_NETWORK', '1002710'),
        'units' => ['LoveunoA', 'LoveunoB'],
    ],
];
