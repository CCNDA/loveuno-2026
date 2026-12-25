---
name: verify
description: 新版愛諾園（loveuno-2026）改動的驗收步驟：本機跑測試、測試站逐頁檢查、權限與隱私（IDOR）、XSS、1280／390 截圖、回報範本。審查 PR、發版前第二檢查人驗收、或自己改完要確認沒壞時使用。
---

# 驗證一個改動

給審查者與 AI 助理用：一個 PR 或一次發版，照這份做完、把證據貼到開發票，才算驗過。
技術：Laravel 13（PHP 8.3）＋ MariaDB 10.11，沒有 Node 建置步驟（CSS 直接寫在 `public/css/app.css`）。
規矩以 `CLAUDE.md` 為準，這份只講「怎麼驗」。

## 〇、三條原則

1. **測試站才能動，公測站與正式站只 GET。** 送出表單、上傳、送禮、刪除、後台操作，一律只在測試站做。
   公測站與正式站是真會員的資料，只能開頁面看（GET），不送任何 POST／PUT／PATCH／DELETE，也不登入真會員帳號。
   下面凡是標了 **【測試站】** 的列或步驟，在公測站、正式站一律跳過，回報寫「未驗（非測試站）」。
2. **測試帳號見開發票，測試站網址見開發票。** 不要把帳號、密碼、主機位址寫進 PR、commit、這份文件或任何公開的地方。
   這個 repo 是公開的。
3. **每一項都要附證據。** 「看過了沒問題」不算。證據是：指令輸出的最後幾行、HTTP 狀態碼、截圖檔名、回讀到的畫面文字。
   做不到的項目寫「未驗」和原因，不要跳過不寫。

### 動手前先確認三件事（每次都做，做不到就不要送任何寫入）

**甲、手上的網址是不是測試站。**

- 只有開發票上**明寫「測試站」**的那個網址算測試站。票上其他網址（公測站、正式站、舊站）一律當真會員資料，只 GET。
- 不確定時看回應標頭：公測站設 `SEO_NOINDEX=true`（`config/loveuno.php` 的 `seo_noindex`，`app/Http/Middleware/NoIndex.php`），
  每個回應都帶 `X-Robots-Tag: noindex, nofollow`。**看到這個標頭就是公測站，停手。**
  反過來不成立：沒有這個標頭不代表是測試站（正式站也沒有），還是以票上的標示為準。
  查法：瀏覽器開發者工具 → Network → 點首頁那筆 → Response Headers；或 `curl -sI <網址>/up`。
- 登入頁只讓邀請名單上的人進（`BETA_INVITE_ONLY`），也是公測站的特徵。

**乙、測試站會不會把寫入回寫到舊站。**

- 回寫的機制：`config/loveuno.php` 的 `beta_audit`（`.env` 的 `BETA_AUDIT`）開著時，`app/Support/BetaChangeRecorder.php`
  才會把改動排進 `legacy_outbox`，再由排程的 `tools/beta-sync.sh` 呼叫 `legacy:push-outbox` 送進舊站（連線用 `.env` 的 `LEGACY_DB_*`）。
  `BETA_AUDIT` 預設關；設定檔註解寫明「公測站開，測試站、展示版不設＝關」。
- 驗收者從瀏覽器看不到 `.env`，所以要靠這兩個辦法之一確認測試站是關的：
  1. 開發票上由開發者寫明「測試站 `BETA_AUDIT` 未設、沒有排 beta-sync」；**票上沒寫就先問，問到之前不做任何寫入**。
  2. 用管理員測試帳號開一位舊站搬來的會員的後台頁 `/admin/members/{id}`，捲到「代為註銷」：
     若出現「**這位會員是從舊站同步過來的**……舊站的帳號還在」那段提示（`resources/views/admin/members/show.blade.php`，只在 `beta_audit` 開著時顯示），
     表示這個站的回寫是開的，**停手回報，不要在這個站做任何寫入**。只是看頁面，不要按註銷。
- 不能只靠 CI 的 `bash tools/test_beta_sync_check_push.sh` 判斷：那支只測 `beta-sync.sh` 怎麼看結束碼，不代表哪個站有沒有開回寫。

**丙、手上的帳號是不是測試帳號。**

- 只用開發票上列出的測試帳號。**沒列在票上的帳號一律當真會員**，就算知道密碼也不登入。
- 站上若有從舊站匯入的資料：後台會員列表 `/admin/members` 的編號下面會多一行「舊站 {舊站編號}」，
  會員後台頁 `/admin/members/{id}` 會有「舊站會員編號」一欄。這些多半是真會員；
  只有票上**明寫**某個舊站編號是測試帳號時，才能拿它測「舊站帳號登入」。
- 測試站有沒有匯入舊站資料、匯入的是不是假資料：見開發票（由開發者提供）。不知道時一律當真資料處理。

## 一、本機跑測試

需要 PHP 8.3（擴充：mbstring、pdo_mysql、intl、gd、exif、zip、sodium）、Composer、一個 MariaDB 10.11。
**不能用 sqlite**：`phpunit.xml` 固定連 MariaDB 的 `loveuno2026_test`。

```
composer install
cp .env.example .env && php artisan key:generate    # 已經有 .env 就跳過
# .env 填 DB_HOST／DB_PORT／DB_USERNAME 等連線值，指向一個可以建 loveuno2026_test 庫的 MariaDB
php artisan config:clear                             # 有 config 快取會連錯庫
mkdir -p /tmp/views                                  # 沒有這個目錄，Blade 編譯檔寫不進去會直接報錯
VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null php artisan test
```

- 只跑一支：`VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null php artisan test --filter=WallTest`
- 自己的開發機也可以 `composer test`（`composer.json` 的 `test` 腳本：先 `config:clear` 再 `php artisan test`）。
  **它不會帶 `VIEW_COMPILED_PATH`、`LOG_CHANNEL`**：在站台目錄（例如測試站）跑一定要用上面那行，或寫成
  `mkdir -p /tmp/views && VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null composer test`。
- Windows 沒有 `/tmp`：換成任何一個可寫的暫存目錄，先建好再指過去。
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
| 一開始就停：「測試要連 _test 結尾的資料庫」 | 跑過 `php artisan config:cache`，phpunit.xml 的庫名失效。`tests/TestCase.php` 會擋，免得 `RefreshDatabase` 清掉別的庫 | 跑測試的那台不要 `config:cache`；跑過就先 `php artisan config:clear` 再跑（公測站與正式站換版照常要跑 `config:cache`，見 `deploy/deploy.sh`） |
| 一開始就報 `/tmp/views` 不存在或不能寫 | 編譯樣板目錄沒建 | 先 `mkdir -p /tmp/views` |
| 在測試站目錄跑完，整站 500 或 log 被寫亂 | 測試寫到站台自己的編譯樣板與 log | 一定要帶 `VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null`；`composer test` 不會帶 |
| 註冊、推播、noindex 相關測試在某些機器才失敗 | 站台 `.env` 開了註冊、設了推播金鑰 | phpunit.xml 已固定這幾個值；新增會受 `.env` 影響的設定時，也要在 phpunit.xml 補上固定值 |
| 本機過、CI 不過 | 多半是少了 `.env` 值、時區、檔案路徑、外部服務沒 fake | 外部服務一律 `Storage::fake()`／`Mail::fake()`／`Http::fake()` 或 `config([...])` 設假值 |
| 測試都過，但站上送表單回 419 | 測試環境不驗 CSRF | 改到中介層、路由、表單時，另外在測試站實際送一次表單 |

## 二、測試站逐頁檢查表

### 先確認測試站跑的是要驗的版本

- 測試站目前跑哪個分支、怎麼把 PR 切上去、誰有權限切：見開發票（由開發者提供）。沒有測試機權限就請開發者切，切好後在票上寫 **commit 短碼**。
- 自己能看到的版本線索：每頁頁尾的「版本 x.y.z」（`resources/views/layouts/app.blade.php`，內容來自根目錄 `VERSION`，由 `AppServiceProvider` 的 `appVersion` 帶出），
  以及頁面引用 CSS／JS 時的 `?v=` 參數（同一個值）。
- **頁尾版本只能確認 `VERSION` 檔，不能確認 commit**：PR 沒改 `VERSION` 的話，切前切後頁尾看起來一樣。
  所以回報寫「頁尾版本＋開發者在票上寫的 commit 短碼」兩項；對不上 PR 的最新 commit 就先不要驗。
- 站上沒有顯示 commit 的頁面或端點；`/up` 只回健康狀態，不帶版本。

### 帳號

「登入」欄：**否**＝不用登入；**會員**＝登入、email 驗證、手機認證、個人資料填齊的測試會員；**管理員**＝管理員測試帳號。
沒登入打「會員」頁，預期是 302 轉到 `/login`。

表格用到的帳號狀態共六種：完整會員（權限檢查要 A、B、C 三個，配對要一男一女）、已驗 email 未驗手機、舊站搬來的帳號、停權帳號、管理員。
**票上沒提供某種狀態的帳號，那幾列直接寫「未驗（缺該狀態測試帳號）」。不要自己把共用的測試帳號停權、改資料或改壞來湊。**
後台的停權、改婚姻狀態、加點等操作，只對票上註明「可以改」的帳號做，做完還原。

### 建議順序

送禮有「同一人一天一份」的限制，而紙條要先互送禮物成為好友。同一天要測兩件時：
先用 A→B、B→A 互送一份成為好友（順便驗禮物扣點），再測紙條；「同一人一天一份」的拒絕訊息就用 A 再送 B 一次看。
已經是好友的組合不用再送。

### 表格

網址以 `routes/web.php` 為準（下表是 0.51 版的路由，路由有改就照新的）。`{id}` 換成測試帳號看得到的實際編號。
**「方法」欄**：GET 可以在網址列直接開；POST／PUT／PATCH／DELETE 要從頁面上的表單或按鈕送（表單自帶 CSRF token），
直接在網址列打會變成 GET，得到 405 或確認頁，那不算測過。寫入都是 **【測試站】**。

| 功能 | 網址 | 方法 | 登入 | 預期 | 要看什麼 |
|---|---|---|---|---|---|
| 首頁 | `/` | GET | 否／會員 | 200 | 沒登入是介紹頁；登入後是日記牆（好友推薦＋日記卡片） |
| 健康檢查 | `/up` | GET | 否 | 200 | — |
| 公開頁 | `/about` `/faq` `/terms` `/privacy` `/rules` `/stats` `/news` `/love-stories` | GET | 否 | 200 | 頁首登入狀態正確；`/stats` 只有數字 |
| 聯絡我們、回報問題 | `/contact` `/feedback` | GET 頁面；送出是 POST **【測試站】** | 否 | 200；送出後顯示已送出 | 沒登入也能送；連按兩次只存一筆 |
| 登入（含舊站帳號） | `/login` | GET 頁面；登入是 POST **【測試站】** | 否 | 200；登入成功 302 | 頁面寫「舊站的帳號可以直接登入」；用**票上指定**的舊站測試帳號以原 email＋原密碼登入成功；錯的密碼只說「電子郵件或密碼不正確」，不透露是哪一個錯；停權帳號（票上指定的）顯示停權訊息與聯絡方式 |
| 忘記密碼 | `/forgot-password` | GET；送出是 POST **【測試站】**，只填測試帳號的 email | 否 | 200 | 註冊關閉時也要能開 |
| 註冊 | `/register` | GET；送出是 POST **【測試站】** | 否 | 開放時 200；`REGISTRATION_OPEN=false` 時 404 | 確認這個站目前該開還是該關，結果要對得上 |
| 手機認證 | `/phone/verify` | GET | 已驗 email、未驗手機 | 200 | 未驗手機的人打會員頁都被導到這裡；管理員不用過 |
| 我的檔案 | `/me` `/me/edit` `/me/intro` `/me/love` `/me/album` `/me/photo` `/me/verify` | GET；改欄位是 PATCH／PUT **【測試站】** | 會員 | 200 | 即時存檔（改一欄、重整後還在）；不顯示真實姓名、生日（只顯示年齡層） |
| 會員中心 | `/center/account` `/center/points` `/center/preferences` `/center/network` | GET；改設定是 PATCH／PUT **【測試站】** | 會員 | 200（`/center` 302 到 `/center/account`） | 愛積點在 `/center/points`：每日登入給點、送禮扣點的紀錄對得上 |
| 認識朋友（搜尋／配對） | `/members` `/members?name=…` | GET | 會員 | 200 | 沒設交友條件時不列人、先請他設定；設了以後只列符合條件的異性；自己、已婚、封鎖、未開通的不出現 |
| 會員檔案 | `/members/{id}`，分頁 `?tab=info｜intro｜diary｜album` | GET | 會員 | 200；被對方封鎖或對方未開通時 404 | 四個分頁都能開 |
| 紙條 | `/notes` `/notes/{會員id}` `/notes/thread/{紙條id}` | GET；傳紙條是 POST `/notes/{會員id}` **【測試站】** | 會員 | 200；不是好友 404 | 要先互送禮物成為好友才能傳；連按兩次只送一張 |
| 約會 | `/dates` `/dates/{id}` `/members/{id}/date` | GET；邀請、回覆、取消、出席、留言都是 POST **【測試站】** | 會員 | 200 | 邀請、回覆、取消、出席、留言板各走一次 |
| 禮物 | `/gifts` `/members/{id}/gift` | GET；送出是 POST **【測試站】** | 會員 | 200 | 一次 3 點、同一人一天一份；點數不夠有提示；確認頁可回去修改 |
| 好友、封鎖、檢舉 | `/friends` `/members/{id}/block` `/members/{id}/unfriend` `/members/{id}/report` | GET 是確認頁；執行是 POST（封鎖、檢舉）／DELETE（解除封鎖、解除好友）**【測試站】** | 會員 | 200 | 都先到確認頁才執行；封鎖、解除好友測完要還原，不然後面的紙條、約會、禮物會全部 404 |
| 日記 | `/diaries` `/diaries/create` `/diaries/{id}` `/diaries/{id}/edit` | GET；發表 POST、修改 PUT、刪除 DELETE **【測試站】** | 會員 | 200；別人的 edit 404 | 草稿自動存；附圖顯示；網址自動變連結 |
| 代禱（為你禱告）、留言 | 日記頁上的按鈕（POST `/diaries/{id}/pray`、`/diaries/{id}/comments`） | POST **【測試站】** | 會員 | 回原頁，數字＋1；再按一次取消 | 不能替自己的日記按（403）：自己的日記頁通常不顯示這個按鈕，要用下面第三節「怎麼送非 GET 的請求」的主控台寫法，由作者直接送 POST `/diaries/{自己的日記id}/pray`（帶 CSRF）看回應碼；留言可刪自己的，日記作者也可刪自己日記下的留言 |
| 愛的見證投稿 | `/love-stories/new` | GET；投稿是 POST **【測試站】** | 會員 | 200 | — |
| 後台 | `/admin` 及 `/admin/photos` `/admin/verifications` `/admin/members` `/admin/content` `/admin/reports` `/admin/feedback` `/admin/contacts` `/admin/news` `/admin/love-stories` `/admin/dates` `/admin/stats` | GET；審核、停權、加點、隱藏是 POST **【測試站】** | 管理員 | 200 | 操作只對測試帳號、測試內容做，做完回讀結果並還原 |
| 不存在的網址 | `/no-such-page` | GET；POST 那半 **【測試站】** | 否／會員 | 404 | 已登入時頁首仍是登入狀態（不像被登出）；**POST 只在測試站測**：POST 也是 404，不是 405／419 |

繁簡切換：`/script/hans` 後整頁變簡體，`/script/hant` 切回。動到畫面文字時兩種都看。

## 三、權限與隱私檢查 【測試站】

整節只在測試站做；公測站、正式站不做 IDOR 測試（萬一有漏洞，看到的就是真會員資料）。

做法一律是：**用測試會員 A 登入，把網址或表單裡的編號換成票上指定的測試會員 B 或 C 的編號，看回應碼。**
**不可以亂猜編號、不可以拿「隨便一個不屬於 A 的編號」**：測試站若有匯入資料，猜到的可能就是真會員。
預期 403 或 404，而且畫面上**不能出現 B 的任何資料**（暱稱、內文、照片）。回 200 就是漏洞，立刻停下來回報。

**需要三個測試會員 A、B、C**（紙條、約會、留言那幾列要 B 和 C 之間先有資料），帳號見開發票。只有兩個時，那幾列寫「未驗（缺第三個測試會員）」。

### 先備資料（用 B、C 自己操作產生，拿到編號再測）

| 要測的 | 先做什麼 |
|---|---|
| B 和 C 的紙條、約會 | B、C 互送禮物成為好友，B 傳一張紙條給 C、B 邀 C 一次約會；從 B 的頁面網址抄下 `{紙條id}`、`{約會id}` |
| B 的日記、留言 | B 發一篇日記；B 在 C 的日記下留一則言 |
| B 的相片 | B 在 `/me/album` 上傳一張假圖（任何不含人臉的圖），記下相片編號；未審核時就是「未審相片」 |
| 身分證明、回報截圖、檢舉截圖 | B 在 `/me/verify` 上傳一張假圖、在 `/feedback` 附一張假截圖送出、在 `/members/{C}/report` 附假截圖檢舉 C；管理員測試帳號到後台對應列表找到**這幾筆**，抄下 `{id}`。不要點開別人的資料去找編號 |

### 怎麼送非 GET 的請求

GET 的列直接在網址列換編號。POST／DELETE 的列要帶 CSRF token，做法擇一：

- 從 A **自己的**同類資源頁面送：例如在 A 自己的日記刪除確認頁 `/diaries/{A的id}/delete`，用開發者工具把表單的 `action` 改成 B 的編號再按送出（表單裡已有 `_token`，DELETE 是表單裡的 `_method=DELETE`）。
- 或在 A 登入的分頁開主控台送，token 取自頁面的 `<meta name="csrf-token">`：

  ```
  fetch('/diaries/123', {method: 'POST', headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
    'Content-Type': 'application/x-www-form-urlencoded'}, body: '_method=DELETE'}).then(r => console.log(r.status))
  ```

**回 405 或 419 表示根本沒走到權限檢查**（方法錯、token 沒帶），不能當成「通過」，要改對再送。

| 檢查 | 怎麼做 | 方法 | 預期 |
|---|---|---|---|
| 沒登入看私密頁 | 登出後直接開 `/me`、`/members/{id}`、`/diaries/{id}`、`/notes`、`/dates`、`/gifts` | GET | 302 到 `/login` |
| 沒登入讀圖 | 登出後開 `/photos/{會員id}`、`/album/{相片id}`、`/diaries/{id}/image` | GET | 不給圖（轉到登入）；登入後也不會被帶去看那張圖 |
| 看別人的紙條 | A 開 B 和 C 之間的 `/notes/thread/{紙條id}` | GET | 404 |
| 看別人的約會 | A 開 B 和 C 的 `/dates/{id}` | GET | 404 |
| 替別人回覆約會 | B 邀 C 的那次約會，由邀請人 B 自己送 `/dates/{id}/respond` | POST＋CSRF | 403（只有被邀請的人能回） |
| 改、刪別人的日記 | A 開 B 的 `/diaries/{id}/edit`、`/diaries/{id}/delete`（GET 確認頁）；再送 `/diaries/{id}` 的 PUT 與 DELETE | GET；PUT／DELETE＋CSRF | 404 |
| 刪別人的留言、相片 | A 刪 B 在 C 日記下的留言 `/diaries/{C的日記id}/comments/{留言id}`；A 刪 B 的相片 `/me/album/{B 的相片id}` | DELETE＋CSRF | 404（日記作者可以刪自己日記下的任何留言，那不算漏洞） |
| 讀未審或私密相片 | A 開 B 尚未審核或不公開的 `/album/{相片id}`、`/photos/{B的會員id}` | GET | 404 |
| 封鎖後 | B 在 `/members/{A}/block` 確認頁送出封鎖後，A 開 `/members/{B}`、`/notes/{B}`、`/members/{B}/date` | 封鎖是 POST；檢查是 GET | 404；`/members` 列表不出現 B。**驗完 B 解除封鎖還原**（`/center/account` 封鎖名單或 A 的檔案頁上的解除鈕，送 DELETE `/members/{A}/block`），回讀 A 又看得到 B |
| 一般會員進後台 | 一般會員開 `/admin`、`/admin/members/{id}`、`/admin/verifications/{id}/photo`、`/admin/feedback/{id}/screenshot`、`/admin/reports/{id}/screenshot`（`{id}` 用先備資料那幾筆） | GET | 403（身分證明、截圖最敏感，每次動到後台都要測） |
| 未開通的人 | 手機未驗或資料沒填齊的帳號打 `/members` | GET | 被導到手機認證或個人資料頁 |

另外確認：個人檔案、日記不顯示真實姓名與生日；後台以外的頁面不出現 email、手機號碼。

## 四、XSS 檢查 【測試站】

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
**測完一定要善後**：每個貼過字串的欄位都刪掉或改回原值（暱稱、站務公告、日記牆上的日記這幾個最多人看到），回讀確認已經不見，
回報表第 8 列寫刪了哪些。不清掉的話共用測試站會一直帶著這些字串，下一個驗收者會以為是舊問題，第五節的 1280／390 截圖也會截到。
要截圖的話，先清乾淨再截。

欄位分兩種，看的東西不一樣：

- **純文字欄**（暱稱、介紹、日記、留言、紙條等）：八組都要存得進去，畫面顯示原字。
- **網址欄**（只收網址的欄位）：`javascript:alert('xss4')` 這類被驗證擋下、存不進去（回 422 或表單顯示錯誤訊息）是**正常**，算通過，不要當成「原字被吃掉」。
  存得進去的話，頁面上連結的 `href` 不能是 `javascript:` 開頭。

通過的標準（四項都要）：

1. **沒有跳出任何 alert 視窗**；瀏覽器主控台沒有因此報錯。
2. **純文字欄畫面上看到的是原字**：`<script>` 就顯示成文字 `<script>`，不是被吃掉、也不是變成空白。網址欄照上面那段看。
3. **Blade 那組顯示原字**：`{{ 7*7 }} @php echo 1; @endphp` 要原樣顯示這串字；畫面出現 `49`，或 `@php` 那段不見、只剩一個 `1`，就是樣板被執行了，立刻停下來回報。
4. **檢查 DOM**：開發者工具搜尋 `onerror`、`onload`、`onmouseover`、`javascript:`，只能出現在文字節點裡（已轉成 `&lt;`、`&quot;`），不能變成真的屬性或 `href`。
   日記內文會自動把網址變連結：連結的 `href` 只能是 `http://` 或 `https://` 開頭，引號後面的字不能跑進屬性。
   自訂表情 `[lu:...]` 變成的圖片也一樣：`[lu:char-x" onerror="alert('xss7')]` 那組不能讓 `<img>` 多長出 `onerror` 或其他屬性。

程式面順便看一眼：`git diff` 裡新加的 `{!! !!}`（不轉義輸出）。現有的都是 `nl2br(e(...))` 或 `LuEmoji` 先轉義再處理，新加的也必須先轉義；
規矩是輸出到 HTML 一律 `{{ }}`，要換行用 `nl2br(e(...))`。

## 五、截圖

動到畫面的改動，每一頁截兩張：

- **寬 1280**（桌機）
- **寬 390**（手機）

要看：沒有橫向捲軸、文字沒有被切掉、按鈕點得到、底部導覽不擋內容、焦點外框看得到（按 Tab 走一遍）。
檔名寫頁面與寬度，例如 `diaries-show-1280.png`、`diaries-show-390.png`。截圖附在開發票上，**不要 commit 進 repo**，
也不要截到真會員的資料（測試站用測試帳號）。
跟原始設計不同的地方要記到 `docs/design-deviations.md`：由作者或發版人補記，審查者不直接改 PR 的檔案，只在回報裡提醒「這幾處要補記」。

## 六、回報範本

貼在開發票（或 PR）上。每一列都要有證據，沒做的寫「未驗」和原因。

```
驗收：<PR 編號／分支>  commit <短碼>  頁尾版本 <x.y.z>
驗收人：<名字>  時間：<YYYY-MM-DD HH:MM（台灣時間）>  站：測試站
動手前三項：測試站（票上標示＋無 noindex 標頭）／回寫關閉（依據）／帳號都在票上
```

| # | 項目 | 結果 | 證據 |
|---|---|---|---|
| 1 | 本機 `php artisan test`、`bash tools/test_beta_sync_check_push.sh` | 通過／失敗 | `Tests: N passed (M assertions)` 那行＋第二支的最後幾行 |
| 2 | CI「測試」 | 綠／紅 | Actions 那次執行的連結 |
| 3 | 逐頁檢查（列頁面） | 通過／失敗 | 每頁的狀態碼＋看到的關鍵文字 |
| 4 | 權限與隱私（列做了哪幾項） | 通過／失敗 | 每項的網址（編號可遮）＋方法＋回應碼 |
| 5 | XSS（列測了哪些欄位） | 通過／失敗 | 沒有 alert＋DOM 搜尋結果 |
| 6 | 截圖 1280／390 | 已附／未驗 | 檔名 |
| 7 | 公測站／正式站（只 GET） | 通過／未驗 | 開了哪些頁、狀態碼；發版前審 PR 時改還沒上線，填「未驗（尚未上線）」 |
| 8 | 還原 | 已還原／不需要 | 解除封鎖、刪掉 XSS 字串、後台操作改回 |

結論一行：**可以合併／退回**，退回時一條一行寫要改什麼。
