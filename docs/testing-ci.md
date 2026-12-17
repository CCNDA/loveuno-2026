# 自動測試與 CI

熊哥 2026-12-03 交辦（Asana 1221115760115444）：每次提交都自動跑測試，不再靠人手動。

## 什麼時候會跑
- 任何分支 push、以及對 main 開的 PR，GitHub Actions 會跑 `.github/workflows/tests.yml`（名稱「測試」）。
- 環境：Ubuntu 24.04、PHP 8.3、MariaDB 10.11（都對齊 vm10）。資料庫是 Actions 臨時起的，跑完就丟。
- 只用 `.env.example` 的空值和臨時產生的 APP_KEY，**不連正式機、不放任何正式憑證**。需要外部服務的地方（S3／R2、推播、簡訊、Turnstile）測試都用假的或關掉。

## 在自己機器上跑
```
composer install
cp .env.example .env && php artisan key:generate   # 已經有 .env 就不用
php artisan config:clear                            # 有 config 快取會連錯庫（TestCase 會擋）
VIEW_COMPILED_PATH=/tmp/views LOG_CHANNEL=null php artisan test
```
- 資料庫一律是 `loveuno2026_test`（phpunit.xml 指定）。`tests/TestCase.php` 會先確認連的是 `_test` 結尾的庫，不是就整個停掉，免得清到 dev 庫。
- 只跑一支：`php artisan test --filter=WallTest`。
- 在測試站主機上跑一定要帶 `VIEW_COMPILED_PATH`、`LOG_CHANNEL=null`，不然測試會寫壞站台的編譯樣板和 log（11/2 整站 500 那次）。

## 加新測試
- 放 `tests/Feature/`（打頁面、跑指令）或 `tests/Unit/`（純函式），檔名 `XxxTest.php`，類別繼承 `Tests\TestCase`。
- 要資料就 `use RefreshDatabase` ＋ factory，不要依賴庫裡現成資料。
- 用到外部服務：`Storage::fake()`、`Mail::fake()`、`Http::fake()`，或在測試裡 `config([...])` 設假值。不要把真金鑰寫進測試或 phpunit.xml。
- 改到中介層、路由、CSRF：測試環境不驗 CSRF，要另外在測試站用 curl 驗一次。

## CI 紅了怎麼看
1. PR 頁下方「測試」那一列 → Details，展開 `php artisan test` 步驟，找 `FAIL` 和第一個 `⨯`。
2. 先在自己機器用 `--filter=那支測試` 重現；本機會過、CI 不過，多半是環境差異（少了 .env 值、時區、檔案路徑、外部服務沒 fake）。
3. 修好再 push，同一個 PR 會自動重跑。紅燈的 PR 不要合併。
