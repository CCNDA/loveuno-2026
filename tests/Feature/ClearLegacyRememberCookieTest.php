<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

// 開站清舊站「記住我」明碼 cookie（熊叔叔 12/27 裁示甲；小秘 1a2b71adad49e004 第 4 點）
// 舊站 member/login.php 勾「記住我」時 setcookie('cookieemail'／'cookiepassword', 明碼, 60 天)：
// 沒給 path／domain → 只屬於當時的主機（loveuno.com 或 www.loveuno.com）、path 是 /（登入表單在根目錄 index.php）。
// 新站接手 loveuno.com 後，瀏覽器每次請求還會把明碼密碼送上來：帶著就回過期的 Set-Cookie 清掉。
class ClearLegacyRememberCookieTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY = ['cookieemail' => 'a@example.com', 'cookiepassword' => 'plain-pw'];

    /** @return array<string, Cookie> */
    private function clearedLegacy($response): array
    {
        $out = [];
        foreach ($response->headers->getCookies() as $c) {
            if (in_array($c->getName(), ['cookieemail', 'cookiepassword'], true)) {
                $out[$c->getName()] = $c;
            }
        }

        return $out;
    }

    public function test_legacy_cookies_are_expired_with_same_path_and_no_domain(): void
    {
        $res = $this->withUnencryptedCookies(self::LEGACY)->get('/login');
        $res->assertOk();
        $got = $this->clearedLegacy($res);
        $this->assertEqualsCanonicalizing(['cookieemail', 'cookiepassword'], array_keys($got));
        foreach ($got as $c) {
            $this->assertTrue($c->isCleared(), $c->getName().' 要是過期的');
            $this->assertSame('/', $c->getPath(), '要跟舊站同一個 path 才清得掉');
            $this->assertNull($c->getDomain(), '舊站沒給 domain（只屬於主機）：清的時候也不能給，不然是另一顆 cookie');
            $this->assertNull($c->getValue());
        }
    }

    public function test_only_one_legacy_cookie_clears_that_one(): void
    {
        $got = $this->clearedLegacy($this->withUnencryptedCookies(['cookiepassword' => 'plain-pw'])->get('/login'));
        $this->assertSame(['cookiepassword'], array_keys($got));
    }

    public function test_also_on_404_and_routes_outside_web_group(): void
    {
        // 舊站網址（新站沒有這條路由 → 404）
        $this->assertCount(2, $this->clearedLegacy($this->withUnencryptedCookies(self::LEGACY)->get('/index.php?member=login')));
        // web 群組外面（/up 健康檢查）
        $this->assertCount(2, $this->clearedLegacy($this->withUnencryptedCookies(self::LEGACY)->get('/up')));
    }

    public function test_no_legacy_cookie_no_extra_set_cookie(): void
    {
        $this->assertSame([], $this->clearedLegacy($this->get('/login')));
    }

    public function test_plaintext_password_never_reaches_the_app(): void
    {
        // EncryptCookies 解不開舊站明碼 cookie → 設成 null；這兩個名字不能加進 encryptCookies except
        Route::middleware('web')->get('/_legacy_cookie_probe', fn (Request $r) => response((string) $r->cookie('cookiepassword')));
        $res = $this->withUnencryptedCookies(['cookiepassword' => 'plain-pw'])->get('/_legacy_cookie_probe');
        $res->assertOk();
        $this->assertSame('', $res->getContent());
    }
}
