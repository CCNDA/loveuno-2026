<?php

// 公開頁的對外文案（Asana 1221726758472964 第 3、5 項：各頁標題描述、OG、JSON-LD、llms.txt）
// ⚠ 這裡的字是 12/22 草稿（寄小秘排熊叔叔決策），熊叔叔還沒定稿：定稿後只改這一檔，程式不用動。
// - title：標題前半，後面自動接「｜愛諾園」；view 自己有 @section('title') 的以 view 為準（各頁原本的標題不動）
// - description：<meta name="description"> 和 og:description；view 自己有 @section('description') 的以 view 為準（公告、見證單篇用內文前段）
// - name：llms.txt 列頁面時用的名字
return [
    'default_description' => '愛諾園：基督徒單身交友，用信仰認識彼此。',

    // 分享預設圖：待熊叔叔決定 1200×630 的圖；沒設就用現有 APP 圖示（跟愛的見證單篇沒照片時一樣）
    'og_image' => env('SEO_OG_IMAGE'),

    'publisher' => '中華基督教網路發展協會',

    'pages' => [
        'home' => [
            'title' => '基督徒單身交友',
            'description' => '愛諾園是中華基督教網路發展協會為單身基督徒提供的交友園地，完全免費。用信仰認識彼此，在安全、溫馨的環境中尋找人生伴侶。',
        ],
        'about' => [
            'name' => '關於愛諾園',
            'description' => '愛諾園由中華基督教網路發展協會提供，是給單身基督徒的免費交友服務；營運費用來自弟兄姊妹的自由奉獻。認識我們成立的原因與期待。',
        ],
        'faq' => [
            'name' => '常見問題',
            'description' => '加入條件、費用、驗證信與手機認證收不到怎麼辦、要不要裝 APP……愛諾園會員最常問的問題都在這裡。',
        ],
        'rules' => [
            'name' => '會員規範',
            'description' => '愛諾園是給基督徒單身朋友的交友園地：會員須年滿 18 歲、資料要真實，請以真誠、尊重的態度和其他會員互動。',
        ],
        'contact' => [
            'description' => '使用愛諾園遇到問題，請填寫聯絡表格，客服人員會用 Email 與您聯絡。',
        ],
        'terms' => [
            'description' => '愛諾園網站服務條款。',
        ],
        'privacy' => [
            'description' => '愛諾園如何收集、使用與保護您的個人資料。',
        ],
        'love-stories.index' => [
            'name' => '愛的見證',
            'description' => '在愛諾園認識、相戀、走入婚姻的弟兄姊妹，分享他們的相遇與見證。',
        ],
        'news.index' => [
            'name' => '站務公告',
            'description' => '愛諾園的站務公告、新功能與活動消息。',
        ],
    ],

    // /llms.txt（給 AI 搜尋看的站台說明，https://llmstxt.org 格式）
    'llms' => [
        'title' => '愛諾園（LoveUno）',
        'summary' => '中華基督教網路發展協會提供的基督徒單身交友網站，完全免費。會員須為單身、年滿 18 歲的基督徒。',
        'pages' => ['about', 'faq', 'rules', 'love-stories.index', 'news.index'],
        'private' => '會員的個人檔案、照片、心情日記、紙條與禮物都只有登入的會員看得到，不在公開頁面上，也不提供給搜尋引擎或 AI 收錄。',
    ],
];
