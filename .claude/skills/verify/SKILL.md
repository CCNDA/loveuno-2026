---
name: verify
description: 新版愛諾園（loveuno-2026）改動的驗收步驟：本機跑測試、測試站逐頁檢查、權限與隱私（IDOR）、XSS、1280／390 截圖、回報範本。審查 PR、發版前第二檢查人驗收、或自己改完要確認沒壞時使用。
---

# 驗證一個改動

給審查者與 AI 助理用：一個 PR 或一次發版，照這份做完、把證據貼到開發票，才算驗過。
技術：Laravel 13（PHP 8.3）＋ MariaDB 10.11，沒有 Node 建置步驟（CSS 直接寫在 `public/css/app.css`）。
規矩以 `CLAUDE.md` 為準，這份只講「怎麼驗」。

## 〇、三條原則

1. **測試站才能動，正式站只 GET。** 送出表單、上傳、送禮、刪除、後台操作，一律只在測試站做。
   公測站與正式站是真會員的資料，只能開頁面看（GET），不送任何 POST／PUT／PATCH／DELETE，也不登入真會員帳號。
2. **測試帳號見開發票，測試站網址見開發票。** 不要把帳號、密碼、主機位址寫進 PR、commit、這份文件或任何公開的地方。
   這個 repo 是公開的。
3. **每一項都要附證據。** 「看過了沒問題」不算。證據是：指令輸出的最後幾行、HTTP 狀態碼、截圖檔名、回讀到的畫面文字。
   做不到的項目寫「未驗」和原因，不要跳過不寫。

## 一、本機跑測試

需要 PHP 8.3（擴充：mbstring、pdo_mysql、intl、gd、exif、zip、sodium）、Composer、一個 MariaDB 10.11。
**不能用 sqlite**：`phpunit.xml` 固定連 MariaDB 的 `loveuno2026_test`。

```
composer install
cp .env.example .env && php artisan key:generate    # 已經有 .env 就跳過
# .env 填 DB_HOST／DB_PORT／DB_USERNAME 等連線值，指向一個可以建 loveuno2026_test 庫的 MariaDB
php artisan config:clear                             # 有 config 快取會連錯庫
VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null php artisan test
```

- 只跑一支：`php artisan test --filter=WallTest`
- 也可以 `composer test`（會先 `config:clear` 再 `php artisan test`）
- MariaDB 不想自己裝：照 `.github/workflows/tests.yml` 的 `services.mariadb` 那段起一個臨時容器，連線值抄那段的假值即可（只給本機測試用）

CI（GitHub Actions「測試」，`.github/workflows/tests.yml`）在每次 push 和對 main 的 PR 跑兩步，本機要過的也是這兩步：

| 步驟 | 指令 |
|---|---|
| 單元＋功能測試 | `php artisan test` |
| beta-sync 回寫結束碼 | `bash tools/test_beta_sync_check_push.sh` |

- CI 沒有跑 lint 或靜態分析。`laravel/pint` 有裝，可以 `vendor/bin/pint --test` 看排版，但**不是合併門檻**，不要因為它順手改一堆沒動到的檔。
- **PR 的「測試」那列是紅的就不能合併。** 看法：PR 頁「測試」→ Details → 展開 `php artisan test`，找 `FAIL` 和第一個 `⨯`。

### 已知的環境問題（都踩過）

| 現象 | 原因 | 處理 |
|---|---|---|
| 一開始就停：「測試要連 _test 結尾的資料庫」 | 跑過 `php artisan config:cache`，phpunit.xml 的庫名失效。`tests/TestCase.php` 會擋，免得 `RefreshDatabase` 清掉別的庫 | `php artisan config:clear` 再跑。**任何環境都不要跑 `config:cache`** |
| 在測試站目錄跑完，整站 500 或 log 被寫亂 | 測試寫到站台自己的編譯樣板與 log | 一定要帶 `VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null` |
| 註冊、推播、noindex 相關測試在某些機器才失敗 | 站台 `.env` 開了註冊、設了推播金鑰 | phpunit.xml 已固定這幾個值；新增會受 `.env` 影響的設定時，也要在 phpunit.xml 補上固定值 |
| 本機過、CI 不過 | 多半是少了 `.env` 值、時區、檔案路徑、外部服務沒 fake | 外部服務一律 `Storage::fake()`／`Mail::fake()`／`Http::fake()` 或 `config([...])` 設假值 |
| 測試都過，但站上送表單回 419 | 測試環境不驗 CSRF | 改到中介層、路由、表單時，另外在測試站實際送一次表單 |

## 二、測試站逐頁檢查表

只列跟這次改動有關的頁，加上「首頁、登入、會員中心」三頁冒煙檢查。
網址以 `routes/web.php` 為準（下表是 0.51 版的路由，路由有改就照新的）。`{id}` 換成測試帳號看得到的實際編號。

「登入」欄：**否**＝不用登入；**會員**＝登入、email 驗證、手機認證、個人資料填齊的測試會員；**管理員**＝管理員測試帳號。
沒登入打「會員」頁，預期是 302 轉到 `/login`。

| 功能 | 網址 | 登入 | 預期 | 要看什麼 |
|---|---|---|---|---|
| 首頁 | `/` | 否／會員 | 200 | 沒登入是介紹頁；登入後是日記牆（好友推薦＋日記卡片） |
| 健康檢查 | `/up` | 否 | 200 | — |
| 公開頁 | `/about` `/faq` `/terms` `/privacy` `/rules` `/stats` `/news` `/love-stories` | 否 | 200 | 頁首登入狀態正確；`/stats` 只有數字 |
| 聯絡我們、回報問題 | `/contact` `/feedback` | 否 | 200；送出後顯示已送出 | 沒登入也能送；連按兩次只存一筆 |
| 登入（含舊站帳號） | `/login` | 否 | 200；登入成功 302 | 頁面寫「舊站的帳號可以直接登入」；用舊站搬來的測試帳號以原 email＋原密碼登入成功；錯的密碼只說「電子郵件或密碼不正確」，不透露是哪一個錯；停權帳號顯示停權訊息與聯絡方式 |
| 忘記密碼 | `/forgot-password` | 否 | 200 | 註冊關閉時也要能開 |
| 註冊 | `/register` | 否 | 開放時 200；`REGISTRATION_OPEN=false` 時 404 | 確認這個站目前該開還是該關，結果要對得上 |
| 手機認證 | `/phone/verify` | 已驗 email、未驗手機 | 200 | 未驗手機的人打會員頁都被導到這裡；管理員不用過 |
| 我的檔案 | `/me` `/me/edit` `/me/intro` `/me/love` `/me/album` `/me/photo` `/me/verify` | 會員 | 200 | 即時存檔（改一欄、重整後還在）；不顯示真實姓名、生日（只顯示年齡層） |
| 會員中心 | `/center/account` `/center/points` `/center/preferences` `/center/network` | 會員 | 200（`/center` 302 到 `/center/account`） | 愛積點在 `/center/points`：每日登入給點、送禮扣點的紀錄對得上 |
| 認識朋友（搜尋／配對） | `/members` `/members?name=…` | 會員 | 200 | 沒設交友條件時不列人、先請他設定；設了以後只列符合條件的異性；自己、已婚、封鎖、未開通的不出現 |
| 會員檔案 | `/members/{id}`，分頁 `?tab=info｜intro｜diary｜album` | 會員 | 200；被對方封鎖或對方未開通時 404 | 四個分頁都能開 |
| 紙條 | `/notes` `/notes/{會員id}` `/notes/thread/{紙條id}` | 會員 | 200；不是好友 404 | 要先互送禮物成為好友才能傳；連按兩次只送一張 |
| 約會 | `/dates` `/dates/{id}` `/members/{id}/date` | 會員 | 200 | 邀請、回覆、取消、出席、留言板各走一次（測試站） |
| 禮物 | `/gifts` `/members/{id}/gift` | 會員 | 200 | 一次 3 點、同一人一天一份；點數不夠有提示；確認頁可回去修改 |
| 好友、封鎖、檢舉 | `/friends` `/members/{id}/block` `/members/{id}/unfriend` `/members/{id}/report` | 會員 | 200 | 都先到確認頁才執行 |
| 日記 | `/diaries` `/diaries/create` `/diaries/{id}` `/diaries/{id}/edit` | 會員 | 200；別人的 edit 404 | 草稿自動存；附圖顯示；網址自動變連結 |
| 代禱（為你禱告）、留言 | 日記頁上的按鈕（POST `/diaries/{id}/pray`、`/diaries/{id}/comments`） | 會員 | 回原頁，數字＋1；再按一次取消 | 不能替自己的日記按（403）；留言可刪自己的，日記作者也可刪自己日記下的留言 |
| 愛的見證投稿 | `/love-stories/new` | 會員 | 200 | — |
| 後台（只在測試站） | `/admin` 及 `/admin/photos` `/admin/verifications` `/admin/members` `/admin/content` `/admin/reports` `/admin/feedback` `/admin/contacts` `/admin/news` `/admin/love-stories` `/admin/dates` `/admin/stats` | 管理員 | 200 | 審核、停權、加點、隱藏內容等操作只在測試站做，做完回讀結果 |
| 不存在的網址 | `/no-such-page` | 否／會員 | 404 | 已登入時頁首仍是登入狀態（不像被登出）；POST 也是 404，不是 405／419 |

繁簡切換：`/script/hans` 後整頁變簡體，`/script/hant` 切回。動到畫面文字時兩種都看。

## 三、權限與隱私檢查

做法一律是：**用測試會員 A 登入，把網址裡的編號換成會員 B 的（或隨便一個不屬於 A 的編號），看回應碼。**
預期 403 或 404，而且畫面上**不能出現 B 的任何資料**（暱稱、內文、照片）。回 200 就是漏洞，立刻停下來回報。
需要兩個以上測試會員，帳號見開發票。

| 檢查 | 怎麼做 | 預期 |
|---|---|---|
| 沒登入看私密頁 | 登出後直接開 `/me`、`/members/{id}`、`/diaries/{id}`、`/notes`、`/dates`、`/gifts` | 302 到 `/login` |
| 沒登入讀圖 | 登出後開 `/photos/{id}`、`/album/{id}`、`/diaries/{id}/image` | 不給圖（轉到登入）；登入後也不會被帶去看那張圖 |
| 看別人的紙條 | A 開 B 和 C 之間的 `/notes/thread/{紙條id}` | 404 |
| 看別人的約會 | A 開 B 和 C 的 `/dates/{id}` | 404 |
| 替別人回覆約會 | 約會的邀請人自己送 `respond` | 403（只有被邀請的人能回） |
| 改、刪別人的日記 | A 開 B 的 `/diaries/{id}/edit`、`/diaries/{id}/delete` | 404 |
| 刪別人的留言、相片 | A 刪 B 在 C 的日記下的留言，或 `/me/album/{B 的相片id}` | 404（日記作者可以刪自己日記下的任何留言，那不算漏洞） |
| 讀未審或私密相片 | A 開 B 尚未審核或不公開的 `/album/{id}`、`/photos/{id}` | 404 |
| 封鎖後 | B 封鎖 A 後，A 開 `/members/{B}`、`/notes/{B}`、`/members/{B}/date` | 404；`/members` 列表不出現 B |
| 一般會員進後台 | 一般會員開 `/admin`、`/admin/members/{id}`、`/admin/verifications/{id}/photo`、`/admin/feedback/{id}/screenshot`、`/admin/reports/{id}/screenshot` | 403（身分證明、截圖最敏感，每次動到後台都要測） |
| 未開通的人 | 手機未驗或資料沒填齊的帳號打 `/members` | 被導到手機認證或個人資料頁 |

另外確認：個人檔案、日記不顯示真實姓名與生日；後台以外的頁面不出現 email、手機號碼。

## 四、XSS 檢查

只在測試站做。把下面每一組字串貼進**這次改動碰到的輸入欄位**，存檔後到所有會顯示它的頁面看（自己的頁、別人看到的頁、日記牆、通知、後台）。

```
<script>alert('xss1')</script>
"><img src=x onerror=alert('xss2')>
'><svg onload=alert('xss3')>
javascript:alert('xss4')
https://example.com/"onmouseover="alert('xss5')
https://example.com/<img src=x onerror=alert('xss6')>
[lu:char-x" onerror="alert('xss7')]
{{ 7*7 }} @php echo 1; @endphp
```

常見要測的欄位：暱稱、一句話介紹與自我介紹、日記標題與內文、日記留言、紙條、約會留言板、愛的見證、回報問題、聯絡我們（後台看）、後台會員備註與站務公告。

通過的標準（三項都要）：

1. **沒有跳出任何 alert 視窗**；瀏覽器主控台沒有因此報錯。
2. **畫面上看到的是原字**：`<script>` 就顯示成文字 `<script>`，不是被吃掉、也不是變成空白。
3. **檢查 DOM**：開發者工具搜尋 `onerror`、`onload`、`onmouseover`、`javascript:`，只能出現在文字節點裡（已轉成 `&lt;`、`&quot;`），不能變成真的屬性或 `href`。
   日記內文會自動把網址變連結：連結的 `href` 只能是 `http://` 或 `https://` 開頭，引號後面的字不能跑進屬性。

程式面順便看一眼：`git diff` 裡新加的 `{!! !!}`（不轉義輸出）。現有的都是 `nl2br(e(...))` 或 `LuEmoji` 先轉義再處理，新加的也必須先轉義；
規矩是輸出到 HTML 一律 `{{ }}`，要換行用 `nl2br(e(...))`。

## 五、截圖

動到畫面的改動，每一頁截兩張：

- **寬 1280**（桌機）
- **寬 390**（手機）

要看：沒有橫向捲軸、文字沒有被切掉、按鈕點得到、底部導覽不擋內容、焦點外框看得到（按 Tab 走一遍）。
檔名寫頁面與寬度，例如 `diaries-show-1280.png`、`diaries-show-390.png`。截圖附在開發票上，**不要 commit 進 repo**，
也不要截到真會員的資料（測試站用測試帳號）。
跟原始設計不同的地方，記到 `docs/design-deviations.md`。

## 六、回報範本

貼在開發票（或 PR）上。每一列都要有證據，沒做的寫「未驗」和原因。

```
驗收：<PR 編號／分支>  commit <短碼>  版本 <VERSION 內容>
驗收人：<名字>  時間：<YYYY-MM-DD HH:MM（台灣時間）>  站：測試站
```

| # | 項目 | 結果 | 證據 |
|---|---|---|---|
| 1 | 本機 `php artisan test` | 通過／失敗 | `Tests: N passed (M assertions)` 那行 |
| 2 | CI「測試」 | 綠／紅 | Actions 那次執行的連結 |
| 3 | 逐頁檢查（列頁面） | 通過／失敗 | 每頁的狀態碼＋看到的關鍵文字 |
| 4 | 權限與隱私（列做了哪幾項） | 通過／失敗 | 每項的網址（編號可遮）＋回應碼 |
| 5 | XSS（列測了哪些欄位） | 通過／失敗 | 沒有 alert＋DOM 搜尋結果 |
| 6 | 截圖 1280／390 | 已附／未驗 | 檔名 |
| 7 | 正式站（只 GET） | 通過／未驗 | 開了哪些頁、狀態碼 |

結論一行：**可以合併／退回**，退回時一條一行寫要改什麼。
