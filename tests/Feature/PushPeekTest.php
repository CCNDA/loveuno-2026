<?php

namespace Tests\Feature;

use App\Models\Friendship;
use App\Models\Profile;
use App\Models\User;
use App\Support\Points;
use App\Support\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

// 推播內容不靠登入（熊叔叔 12/21 TG「消息要完整一點 不用內容但要知道是什麼訊息」）：
// 主畫面 App 的登入過期時 /push/summary 回 401，手機只能顯示備用文字；sw.js 改用這台裝置的推播 endpoint 問 /push/peek
class PushPeekTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $file = tempnam(sys_get_temp_dir(), 'env');
        Artisan::call('push:vapid', ['--env-file' => $file]);
        $env = file_get_contents($file);
        unlink($file);
        preg_match('/^VAPID_PUBLIC_KEY=(.+)$/m', $env, $pub);
        preg_match('/^VAPID_PRIVATE_KEY=(.+)$/m', $env, $priv);
        config(['loveuno.push.public_key' => $pub[1], 'loveuno.push.private_key' => $priv[1]]);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
        Notification::fake();
    }

    private function endpoint(string $tag): string
    {
        return 'https://fcm.googleapis.com/fcm/send/device-' . $tag;
    }

    private function member(string $name, string $device, string $gender = '女'): User
    {
        $u = User::factory()->create(['name' => $name]);
        Profile::create(['user_id' => $u->id, 'gender' => $gender, 'birth_year' => 1990]);
        Points::daily($u, 'daily_login');
        Points::award($u, 'test', 'seed', 50, '測試');
        $this->actingAs($u)->postJson('/push/subscribe', ['endpoint' => $this->endpoint($device), 'keys' => ['p256dh' => 'p', 'auth' => 'a']])->assertOk();

        return $u->fresh();
    }

    // 模擬 service worker：沒有登入、沒有 session
    private function peek(mixed $endpoint): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->postJson('/push/peek', ['endpoint' => $endpoint]);
    }

    public function test_peek_without_login_returns_who_did_what(): void
    {
        $a = $this->member('小明', 'a', '男');
        $b = $this->member('小華', 'b');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '祕密標題', 'body' => '祕密內文']);

        $r = $this->peek($this->endpoint('b'))->assertOk();
        $this->assertGuest();
        $this->assertSame('小明 傳了一張紙條給您', $r->json('title'));
        $this->assertSame('', $r->json('body'));
        $this->assertStringContainsString('/notes/thread/', $r->json('url'));
        $this->assertStringNotContainsString('祕密', $r->getContent());

        // 跟登入問的 summary 一模一樣
        $this->assertSame($this->actingAs($b)->getJson('/push/summary')->json(), $r->json());
    }

    public function test_peek_falls_back_to_counts_when_cached_text_expired(): void
    {
        $a = $this->member('小明', 'a', '男');
        $b = $this->member('小華', 'b');
        Friendship::raise($a, $b, 1);
        $this->actingAs($a)->post("/notes/{$b->id}", ['title' => '標題', 'body' => '內文']);
        Cache::forget(WebPush::lastKey($b->id));

        $this->assertSame('您有 1 封新紙條', $this->peek($this->endpoint('b'))->assertOk()->json('title'));
    }

    public function test_peek_unknown_or_bad_endpoint_is_404(): void
    {
        $this->member('小華', 'b');
        foreach (['https://fcm.googleapis.com/fcm/send/nobody', '', null, ['x'], str_repeat('a', 1001)] as $bad) {
            $this->peek($bad)->assertNotFound()->assertJsonMissingPath('title');
        }
    }

    public function test_peek_stops_after_unsubscribe(): void
    {
        $b = $this->member('小華', 'b');
        $this->peek($this->endpoint('b'))->assertOk();
        $this->actingAs($b)->postJson('/push/unsubscribe', ['endpoint' => $this->endpoint('b')])->assertOk();
        $this->peek($this->endpoint('b'))->assertNotFound();
    }

    public function test_peek_follows_device_to_new_account(): void
    {
        $a = $this->member('小明', 'shared', '男');
        $b = $this->member('小華', 'shared'); // 同一台裝置換人登入：訂閱換到小華
        $c = $this->member('小強', 'c', '男');
        Friendship::raise($c, $a, 1);
        Friendship::raise($c, $b, 1);
        $this->actingAs($c)->post("/notes/{$a->id}", ['title' => '給小明', 'body' => '內文']);
        $this->assertSame('您有新的消息', $this->peek($this->endpoint('shared'))->assertOk()->json('title')); // 小華沒有新東西：不會看到小明的

        $this->actingAs($c)->post("/notes/{$b->id}", ['title' => '給小華', 'body' => '內文']);
        $this->assertSame('小強 傳了一張紙條給您', $this->peek($this->endpoint('shared'))->json('title'));
    }

    public function test_peek_ignores_suspended_or_deleted_account(): void
    {
        $b = $this->member('小華', 'b');
        $this->peek($this->endpoint('b'))->assertOk();
        $b->forceFill(['suspended_at' => now()])->save();
        $this->peek($this->endpoint('b'))->assertNotFound();
        $b->forceFill(['suspended_at' => null, 'deleted_at' => now()])->save();
        $this->peek($this->endpoint('b'))->assertNotFound();
        $b->forceFill(['deleted_at' => null])->save();
        $this->peek($this->endpoint('b'))->assertOk();
    }

    public function test_summary_still_needs_login(): void
    {
        $this->member('小華', 'b');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson('/push/summary')->assertUnauthorized();
    }

    public function test_peek_works_while_beta_readonly(): void
    {
        $this->member('小華', 'b');
        config(['loveuno.beta_readonly' => true]);
        $this->peek($this->endpoint('b'))->assertOk()->assertJsonPath('title', '您有新的消息');
    }

    // 小雙 12/21 審查：peek 不在 web 群組，不開 session、不發 cookie（正式站 SESSION_DRIVER=database，不然每次推播寫一列）
    public function test_peek_is_stateless_and_not_cached(): void
    {
        $this->member('小華', 'b');
        $ok = $this->peek($this->endpoint('b'))->assertOk();
        $ok->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        $this->assertStringContainsString('no-store', (string) $ok->headers->get('Cache-Control'));
        $miss = $this->peek($this->endpoint('nobody'))->assertNotFound();
        $miss->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        $this->assertSame(['throttle:60,1,push-peek'], $this->app['router']->getRoutes()->getByName('push.peek')->gatherMiddleware(), '不在 web 群組');
    }

    public function test_peek_ignores_account_outside_beta_invites(): void
    {
        $u = $this->member('小華', 'b');
        config(['loveuno.beta_invite_only' => true]);
        $this->peek($this->endpoint('b'))->assertNotFound();
        $u->forceFill(['beta_invited_at' => now()])->save();
        $this->peek($this->endpoint('b'))->assertOk();
    }

    // 小雙 12/21 審查：A 在裝置開推播 → 登入過期重登（新 session 不記得）→ 登出，這台的訂閱也要刪
    public function test_logout_drops_this_device_even_from_older_login(): void
    {
        $u = $this->member('小華', 'a');
        $v = $this->member('小明', 'v');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($u)->post('/logout', ['push_endpoint' => $this->endpoint('a')])->assertRedirect();
        $this->peek($this->endpoint('a'))->assertNotFound();
        // 別人的裝置帶來也刪不掉
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($u)->post('/logout', ['push_endpoint' => $this->endpoint('v')])->assertRedirect();
        $this->peek($this->endpoint('v'))->assertOk();
        $this->assertStringContainsString('push_endpoint', file_get_contents(public_path('js/sw-update.js')));
    }

    // 小雙 12/21 審查：改密碼＝其他裝置登出，其他裝置的推播也停；這次登入開的留著
    public function test_password_change_drops_other_devices(): void
    {
        $u = $this->member('小華', 'lost');
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($u)->postJson('/push/subscribe', ['endpoint' => $this->endpoint('here'), 'keys' => ['p256dh' => 'p', 'auth' => 'a']])->assertOk();
        $this->actingAs($u)->put('/center/password', [
            'current_password' => 'password',
            'password' => 'NewPassw0rd-1221',
            'password_confirmation' => 'NewPassw0rd-1221',
        ])->assertRedirect(route('center.account'));
        $this->peek($this->endpoint('lost'))->assertNotFound();
        $this->peek($this->endpoint('here'))->assertOk();
    }

    public function test_peek_is_throttled(): void
    {
        $this->member('小華', 'b');
        for ($i = 0; $i < 60; $i++) {
            $this->peek('https://fcm.googleapis.com/fcm/send/guess-' . $i)->assertNotFound();
        }
        $this->peek($this->endpoint('b'))->assertStatus(429);
    }

    public function test_service_worker_asks_peek_first_then_summary_and_takes_over(): void
    {
        $sw = file_get_contents(public_path('sw.js'));
        $peek = strpos($sw, "fetch('/push/peek'");
        $summary = strpos($sw, "fetch('/push/summary'");
        $this->assertNotFalse($peek);
        $this->assertNotFalse($summary);
        $this->assertLessThan($summary, $peek, '先用 endpoint 問，問不到才用登入問');
        $this->assertStringContainsString("credentials: 'omit'", $sw);
        $this->assertStringContainsString('skipWaiting()', $sw);
        $this->assertStringContainsString('clients.claim()', $sw);
    }

    public function test_layout_checks_for_new_service_worker(): void
    {
        $u = $this->member('小華', 'b');
        $this->actingAs($u)->get('/center/account')->assertOk()->assertSee('js/sw-update.js', false);
        $this->assertStringContainsString('getRegistration', file_get_contents(public_path('js/sw-update.js')));
        $this->assertStringNotContainsString('.register(', file_get_contents(public_path('js/sw-update.js')), '只更新已註冊的，不幫人註冊');
    }
}
